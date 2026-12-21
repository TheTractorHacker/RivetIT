<?php
// POST /api/v1/oauth/token  (grant_type=client_credentials, application/x-www-form-urlencoded)
//
// Public route (no Bearer yet), like `auth`: routed from index.php above the Bearer parsing. Returns a signed 10 minute access token for an
// integration client (Administration > API Keys). Every authentication failure is the same 401 invalid_client; each is audited
// (without the secret) and counted against a per-IP and per-client throttle read from the audit log, so the throttle cannot be lifted by
// taking Redis away. Credentials are accepted in the form body or an HTTP Basic header, never in the query string.
defined('FROM_API') || require __DIR__ . '/includes/direct_call.php';

use ITFlow\Integration\ApiResponse;
use ITFlow\Integration\IntegrationAuth;

if ($sub !== 'token' || count($segments) !== 2) {
    ApiResponse::error(404, 'not_found', 'Not found.');
}
if ($method !== 'POST') {
    ApiResponse::error(405, 'method_not_allowed', 'Use POST.', ['Allow' => 'POST']);
}

$oauth_ip = (string) getIP();   // the raw address: audit rows and the allowed-IP check keep it
// IT-RT6: every throttle below is keyed on the address BUCKET (an IPv6 client owns its whole /64), or one address per request inside a /64 dodged them all.
$oauth_bucket = rivetAddressBucket($oauth_ip);
$oauth_ctype = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
if ($oauth_ctype !== 'application/x-www-form-urlencoded') {
    ApiResponse::error(400, 'invalid_request', 'Send application/x-www-form-urlencoded with grant_type, client_id and client_secret.');
}

$oauth_grant = (string) ($_POST['grant_type'] ?? '');
$oauth_client = isset($_POST['client_id']) ? (string) $_POST['client_id'] : '';
$oauth_secret = isset($_POST['client_secret']) ? (string) $_POST['client_secret'] : '';
$oauth_basic = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($oauth_client === '' && preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)$/i', $oauth_basic, $bm) === 1) {
    $decoded = base64_decode($bm[1], true);
    if ($decoded !== false && str_contains($decoded, ':')) {
        [$oauth_client, $oauth_secret] = explode(':', $decoded, 2);
        $oauth_client = rawurldecode($oauth_client);
        $oauth_secret = rawurldecode($oauth_secret);
    }
}
if (strlen($oauth_client) > 64 || strlen($oauth_secret) > 256) {
    $oauth_client = $oauth_secret = '';   // never feed oversized input to the hash functions
}

// Throttle first: a flood of bad guesses is refused before any password hashing.
// IT-RT9: there is NO install-wide bucket in this chain. 'oauth_all' (600 per minute, spent by any form-encoded POST before grant_type or the client was looked at) let
// 20 addresses, with no credentials at all, lock every integration client out of the token endpoint, with no log row. Anonymous traffic is bounded per address
// bucket (30 per minute here, and the database-counted refusals below, which hold without Redis) and per client + address; a client that authenticates is
// bounded by its own issuance budget further down, which nobody else can spend.
$oauth_known = $oauth_client !== '' ? mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT client_id, client_allowed_ips FROM integration_clients WHERE client_uid = '" . mysqli_real_escape_string($mysqli, $oauth_client) . "'")) : null;
$oauth_cid = $oauth_known ? (int) $oauth_known['client_id'] : 0;
// IT-RT9: a request from an address on the client's own allow-list is throttled on that exact address; the shared bucket (a /64) is spent by strangers in it
$oauth_listed = $oauth_cid > 0 && IntegrationAuth::listedAddress((string) ($oauth_known['client_allowed_ips'] ?? ''), $oauth_ip);
if ($oauth_listed) {
    $oauth_bucket = $oauth_ip;
}
// IT-RT9: the failure counters below do not depend on the audit rows: rivetLogRoom() suppresses the row once its ceiling is reached (and with Redis down the DB count was
// then the only brake besides the per-minute counters), so every failed authentication also bumps a counter of its own (Redis, else the local slot file)
if ((!$oauth_listed && IntegrationAuth::recentFailures($mysqli, $oauth_bucket, null) >= 20)
    || rivetRateLimitSpent('oauth-fail:' . $oauth_bucket, 20, 600)
    || ($oauth_cid > 0 && rivetRateLimitSpent('oauth-fail-cl:' . substr(hash('sha256', $oauth_cid . '|' . $oauth_bucket), 0, 24), 8, 600))
    || (!$oauth_listed && $oauth_cid > 0 && IntegrationAuth::recentFailures($mysqli, $oauth_bucket, $oauth_cid) >= 8)
    || !api_rate_limit('oauth_ip:' . $oauth_bucket, 30, 60, false, true)   // IT-RT8: a local counter takes over when Redis is down
    || !api_rate_limit('oauth_client:' . substr(hash('sha256', $oauth_client . '|' . $oauth_bucket), 0, 32), 10, 60, false, true)) {
    ApiResponse::error(429, 'rate_limited', 'Too many token requests. Try again later.', ['Retry-After' => '60']);
}

if ($oauth_grant !== 'client_credentials') {
    ApiResponse::error(400, 'unsupported_grant_type', 'grant_type must be client_credentials.');
}

$oauth_auth = $oauth_client !== '' && $oauth_secret !== '' ? IntegrationAuth::authenticate($mysqli, $oauth_client, $oauth_secret, $oauth_ip) : null;
if ($oauth_auth === null) {
    rivetRateLimit('oauth-fail:' . $oauth_bucket, 1000, 600, false, true);
    if ($oauth_cid > 0) {
        rivetRateLimit('oauth-fail-cl:' . substr(hash('sha256', $oauth_cid . '|' . $oauth_bucket), 0, 24), 1000, 600, false, true);
    }
    // IT-RT6: room-limited like the other refusal rows (per bucket, and a global ceiling), so a flood cannot write a log row per request.
    // IT-RT14: these rows ARE the database-counted brake behind the local counters (recentFailures() above, the only limit left when Redis is down and a source has filled its own
    // counter slice), so the all-addresses ceiling is 4000 per 10 minutes, not 400: 20 buckets at 20 failures each used to spend it and switch the brake off for everybody else
    // (a single source then ran unlimited bcrypt checks). The per-bucket cap of 25 still bounds one source; 4000 rows is about 200 buckets all guessing at once.
    if (rivetLogRoom($mysqli, 'Integration Token', 'Failed', $oauth_ip, 25, 600, null, 4000)) {
        IntegrationAuth::audit($mysqli, 'Integration Token', 'Failed', 'Token request refused (invalid client credentials, revoked or expired client or secret, or IP not allowed)', $oauth_cid, $oauth_ip);
    }
    ApiResponse::error(401, 'invalid_client', 'Client authentication failed.');
}
[$oauth_row, $oauth_secret_id] = $oauth_auth;
// IT-RT9: the only shared budget is the client's OWN, spent after its secret verified (120 tokens a minute is far above the one-per-ten-minutes a client needs).
if (!api_rate_limit('oauth_issue:' . (int) $oauth_row['client_id'], 120, 60, false, true)) {
    ApiResponse::error(429, 'rate_limited', 'Too many token requests. Try again later.', ['Retry-After' => '60']);
}

// The 'sso' capability (OpenID Connect sign-in, #55) is not an API scope: it is never granted or accepted here, so a client that only signs people in cannot mint an API token.
$oauth_granted = array_values(array_intersect(IntegrationAuth::parseScopes((string) $oauth_row['client_scopes']), IntegrationAuth::apiScopes()));
$oauth_asked = isset($_POST['scope']) && trim((string) $_POST['scope']) !== ''
    ? preg_split('/\s+/', trim((string) $_POST['scope']), -1, PREG_SPLIT_NO_EMPTY) : $oauth_granted;
foreach ($oauth_asked as $s) {
    if (!in_array($s, $oauth_granted, true)) {
        IntegrationAuth::audit($mysqli, 'Integration Token', 'Failed', 'Token request asked for a scope the client does not hold', (int) $oauth_row['client_id'], $oauth_ip);
        ApiResponse::error(400, 'invalid_scope', 'The client is not allowed one of the requested scopes.');
    }
}
if ($oauth_asked === []) {
    ApiResponse::error(400, 'invalid_scope', 'The client has no scopes.');
}

$oauth_token = IntegrationAuth::issueToken($mysqli, $oauth_row, $oauth_secret_id, array_values(array_unique($oauth_asked)), $oauth_ip);
// Issued tokens are not audited one by one (a token every 10 minutes per client would bury the log); client_last_used_at and the
// integration_tokens rows record the use, and every refusal above is audited.
header('Pragma: no-cache');
ApiResponse::json(200, $oauth_token);
