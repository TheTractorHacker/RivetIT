<?php
/* Department Portal OpenID Connect authorization-code client. */

require_once __DIR__ . '/../vendor/autoload.php';

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

function portalOidcIssuerValid(string $issuer): bool
{
    $parts = parse_url($issuer);
    return is_array($parts)
        && ($parts['scheme'] ?? '') === 'https'
        && !empty($parts['host'])
        && !isset($parts['user']) && !isset($parts['pass'])
        && !isset($parts['query']) && !isset($parts['fragment']);
}

function portalOidcEndpointValid(string $endpoint, string $issuer): bool
{
    if (!portalOidcIssuerValid($issuer)) {
        return false;
    }
    $a = parse_url($issuer);
    $b = parse_url($endpoint);
    return is_array($b)
        && ($b['scheme'] ?? '') === 'https'
        && strcasecmp((string) ($b['host'] ?? ''), (string) $a['host']) === 0
        && ($b['port'] ?? 443) === ($a['port'] ?? 443)
        && !isset($b['user']) && !isset($b['pass']) && !isset($b['fragment']);
}

/*
 * IT-DS-179: every outbound request of the OpenID Connect client (discovery, JWKS, token, userinfo) goes to a vetted address. The host is resolved
 * here, every address must be public (no loopback, private, link-local, carrier-grade NAT, metadata or reserved range, IPv4-mapped IPv6 included),
 * and the connection is PINNED to the vetted address(es) with CURLOPT_RESOLVE, so a second DNS answer cannot redirect it. Redirects are never followed.
 * An internal identity provider is allowed only when an administrator listed its exact host in the platform setting 'oidc_private_hosts_allow'
 * (Administration > Identity provider; one host per line or comma-separated); it is still pinned.
 */
function portalOidcIpIsPublic(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    $packed = inet_pton($ip);
    if ($packed !== false && strlen($packed) === 16) {
        // IPv4-mapped (::ffff:a.b.c.d), IPv4-compatible and NAT64 (64:ff9b::/96): judge the embedded IPv4 address
        if (substr($packed, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff" || substr($packed, 0, 12) === str_repeat("\0", 12) || substr($packed, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
            return portalOidcIpIsPublic(inet_ntop(substr($packed, 12)) ?: '0.0.0.0');
        }
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return false;
    }
    if ($packed !== false && strlen($packed) === 4) {
        $n = unpack('N', $packed)[1];
        foreach ([[0x64400000, 0xFFC00000], [0xC0000000, 0xFFFFFF00], [0xC6120000, 0xFFFE0000], [0xA9FE0000, 0xFFFF0000]] as [$net, $mask]) {   // 100.64/10, 192.0.0/24, 198.18/15, 169.254/16
            if (($n & $mask) === $net) {
                return false;
            }
        }
    }

    return true;
}

/** Addresses of a host. A stub can be set for tests: $GLOBALS['portal_oidc_resolver'] = fn (string $host): array => [...]. @return list<string> */
function portalOidcResolve(string $host): array
{
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return [$host];
    }
    if (isset($GLOBALS['portal_oidc_resolver']) && is_callable($GLOBALS['portal_oidc_resolver'])) {
        return array_values(array_map('strval', (array) $GLOBALS['portal_oidc_resolver']($host)));
    }
    $ips = [];
    foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $r) {
        if (!empty($r['ip'])) {
            $ips[] = $r['ip'];
        } elseif (!empty($r['ipv6'])) {
            $ips[] = $r['ipv6'];
        }
    }

    return array_values(array_unique($ips));
}

/** Hosts an administrator allowed to be internal (the platform setting). @return list<string> */
function portalOidcAllowedPrivateHosts(): array
{
    $db = $GLOBALS['mysqli'] ?? null;
    if (!isset($GLOBALS['portal_oidc_allow_override']) && !($db instanceof mysqli)) {
        return [];
    }
    $raw = $GLOBALS['portal_oidc_allow_override'] ?? \ITFlow\Platform\PlatformSettings::get($db, 'oidc_private_hosts_allow', '');

    return array_values(array_filter(array_map(static fn ($h) => strtolower(trim($h)), preg_split('/[\s,]+/', (string) $raw) ?: [])));
}

/**
 * The addresses the connection to $host may use, or an exception. @return list<string>
 */
function portalOidcVetHost(string $host): array
{
    $host = strtolower(trim($host, '[]'));
    $ips = portalOidcResolve($host);
    if (!$ips) {
        throw new RuntimeException('The identity provider host could not be resolved.');
    }
    $allowed = in_array($host, portalOidcAllowedPrivateHosts(), true);
    $good = [];
    foreach ($ips as $ip) {
        if ($allowed ? filter_var($ip, FILTER_VALIDATE_IP) !== false : portalOidcIpIsPublic($ip)) {
            $good[] = $ip;
        }
    }
    if (!$good || (!$allowed && count($good) !== count($ips))) {
        // all-or-nothing: a name that also answers with an internal address is refused, not "filtered"
        throw new RuntimeException('The identity provider host resolves to an address that is not allowed (internal addresses need an administrator allow-list entry).');
    }

    return $good;
}

/** Discovery document and JWKS are cached briefly: no outbound request per anonymous GET. 10 minutes. */
const PORTAL_OIDC_CACHE_TTL = 600;

function portalOidcCacheGet(string $url): ?array
{
    $db = $GLOBALS['mysqli'] ?? null;
    if (!($db instanceof mysqli)) {
        return null;
    }
    $raw = \ITFlow\Platform\PlatformSettings::get($db, 'oidc_cache_' . substr(sha1($url), 0, 30), '');
    $e = $raw === '' ? null : json_decode($raw, true);
    if (is_array($e) && isset($e['t'], $e['d']) && is_array($e['d']) && (int) $e['t'] > time() - PORTAL_OIDC_CACHE_TTL) {
        return $e['d'];
    }

    return null;
}

function portalOidcCachePut(string $url, array $data): void
{
    $db = $GLOBALS['mysqli'] ?? null;
    if ($db instanceof mysqli) {
        \ITFlow\Platform\PlatformSettings::set($db, 'oidc_cache_' . substr(sha1($url), 0, 30), (string) json_encode(['t' => time(), 'd' => $data]));
    }
}

/** A GET of a public document (discovery, JWKS) through the cache. $fresh skips the cache read (the admin save, a retry after an unknown key). */
function portalOidcCachedGet(string $url, bool $fresh = false): array
{
    if (!$fresh && ($hit = portalOidcCacheGet($url)) !== null) {
        return $hit;
    }
    $doc = portalOidcHttp($url);
    portalOidcCachePut($url, $doc);

    return $doc;
}

/** The provider's signing keys (cached 10 minutes; $fresh refetches, e.g. when a token names a key that is not in the cached set). */
function portalOidcJwks(string $jwksUri, bool $fresh = false): array
{
    return portalOidcCachedGet($jwksUri, $fresh);
}

function portalOidcHttp(string $url, ?array $post = null, ?string $bearer = null, ?array $basic = null): array
{
    $u = parse_url($url);
    if (!is_array($u) || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['user']) || isset($u['pass'])) {
        throw new RuntimeException('The identity provider address is not a plain https address.');
    }
    $vetted = portalOidcVetHost((string) $u['host']);   // IT-DS-179
    $pinHost = strtolower(trim((string) $u['host'], '[]'));
    $pinPort = (int) ($u['port'] ?? 443);
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($bearer !== null) {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }
    if ($basic !== null) {
        $headers[] = 'Authorization: Basic ' . base64_encode(rawurlencode($basic[0]) . ':' . rawurlencode($basic[1]));
    }
    if ($post !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => 0,
    ]);
    if (filter_var($pinHost, FILTER_VALIDATE_IP) === false) {
        // pin the connection to the vetted addresses (no second DNS lookup can move it)
        curl_setopt($ch, CURLOPT_RESOLVE, [$pinHost . ':' . $pinPort . ':' . implode(',', array_map(static fn ($ip) => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $vetted))]);
    }
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post, '', '&', PHP_QUERY_RFC3986));
    }
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false || $status !== 200 || strlen($body) > 262144) {
        // Endpoint path, HTTP status and the standard OAuth error code only; never the body, URL query or credentials.
        $path = (string) parse_url($url, PHP_URL_PATH);
        $code = '';
        if (is_string($body)) {
            $decoded = json_decode($body, true, 8);
            if (is_array($decoded) && is_string($decoded['error'] ?? null) && preg_match('/^[a-z_]{1,40}$/', $decoded['error'])) {
                $code = ' ' . $decoded['error'];
            }
        }
        throw new RuntimeException('The identity provider did not return a valid response from ' . $path
            . ' (' . ($body === false ? 'no response, ' . curl_errno($ch) : 'HTTP ' . $status) . $code . ').');
    }
    $json = json_decode($body, true, 16);
    if (!is_array($json)) {
        throw new RuntimeException('The identity provider returned invalid JSON.');
    }
    return $json;
}

function portalOidcDiscovery(string $issuer, bool $fresh = false): array
{
    if (!portalOidcIssuerValid($issuer)) {
        throw new RuntimeException('Invalid identity provider issuer.');
    }
    // cached 10 minutes (IT-DS-179); the document is validated after every read, cached or not
    $document = portalOidcCachedGet(rtrim($issuer, '/') . '/.well-known/openid-configuration', $fresh);
    if (($document['issuer'] ?? null) !== $issuer) {
        throw new RuntimeException('Identity provider issuer mismatch.');
    }
    foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint'] as $key) {
        if (!is_string($document[$key] ?? null) || !portalOidcEndpointValid($document[$key], $issuer)) {
            throw new RuntimeException('Identity provider endpoint is invalid.');
        }
    }
    return $document;
}

function portalOidcTokenAuthMethod(array $document): string
{
    $methods = $document['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];
    if (!is_array($methods)) {
        throw new RuntimeException('Invalid token authentication metadata.');
    }
    if (in_array('client_secret_basic', $methods, true)) {
        return 'client_secret_basic';
    }
    if (in_array('client_secret_post', $methods, true)) {
        return 'client_secret_post';
    }
    throw new RuntimeException('The provider does not support a confidential client secret.');
}

function portalOidcBase64Url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function portalOidcValidateToken(string $idToken, array $keys, string $issuer, string $clientId, string $nonce, string $accessToken): string
{
    $pieces = explode('.', $idToken);
    if (count($pieces) !== 3 || strlen($idToken) > 32768) {
        throw new RuntimeException('Invalid identity token.');
    }
    $encodedHeader = base64_decode(strtr($pieces[0], '-_', '+/'), true);
    $header = is_string($encodedHeader) ? json_decode($encodedHeader, true) : null;
    $alg = is_array($header) ? ($header['alg'] ?? null) : null;
    if (!in_array($alg, ['RS256', 'ES256'], true)) {
        throw new RuntimeException('Unsupported identity token signature.');
    }
    $claims = JWT::decode($idToken, JWK::parseKeySet($keys, $alg));
    if (($claims->iss ?? null) !== $issuer || !is_string($claims->sub ?? null)
        || $claims->sub === '' || strlen($claims->sub) > 255) {
        throw new RuntimeException('Identity token issuer or subject mismatch.');
    }
    $exp = $claims->exp ?? null;
    $iat = $claims->iat ?? null;
    if (!(is_int($exp) || (is_float($exp) && is_finite($exp)))
        || !(is_int($iat) || (is_float($iat) && is_finite($iat)))
        || $exp <= time() || $iat > time() + 60 || $iat >= $exp) {
        throw new RuntimeException('Identity token lifetime is invalid.');
    }
    $audiences = is_array($claims->aud ?? null) ? $claims->aud : [$claims->aud ?? null];
    // No additional trusted ID-token audiences are configured for this client.
    if (count($audiences) !== 1 || $audiences[0] !== $clientId
        || (isset($claims->azp) && $claims->azp !== $clientId)
        || !is_string($claims->nonce ?? null)
        || !hash_equals($nonce, $claims->nonce)) {
        throw new RuntimeException('Identity token audience or browser binding mismatch.');
    }
    if (isset($claims->at_hash)) {
        $expected = portalOidcBase64Url(substr(hash('sha256', $accessToken, true), 0, 16));
        if (!is_string($claims->at_hash) || !hash_equals($expected, $claims->at_hash)) {
            throw new RuntimeException('Identity token access-token binding mismatch.');
        }
    }
    return $claims->sub;
}

function portalOidcEligibleAccount(mysqli $mysqli, string $issuer, string $subject): ?array
{
    $sql = "SELECT users.user_id, users.user_email, contacts.contact_id, contacts.contact_client_id
        FROM users
        INNER JOIN contacts ON contacts.contact_user_id = users.user_id
        INNER JOIN clients ON clients.client_id = contacts.contact_client_id
        WHERE users.user_oidc_issuer = ? AND users.user_oidc_subject = ? AND users.user_auth_method = 'oidc'
          AND users.user_type = 2 AND users.user_status = 1 AND users.user_archived_at IS NULL
          AND contacts.contact_archived_at IS NULL AND clients.client_archived_at IS NULL
        LIMIT 2";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('ss', $issuer, $subject);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    return count($rows) === 1 ? $rows[0] : null;
}

/*
 * First sign-in linking (optional, admin-enabled). Only a login already set to OpenID Connect with no subject
 * stored yet is eligible, only on a provider-verified email that matches exactly one such login, and the
 * subject is claimed with a single conditional UPDATE so two racing sign-ins cannot both link.
 * Returns the account row like portalOidcEligibleAccount(), or null.
 */
function portalOidcLinkByVerifiedEmail(mysqli $mysqli, string $issuer, string $subject, array $userinfo, ?string &$why = null, bool $requireVerified = true): ?array
{
    $email = $userinfo['email'] ?? null;
    if (!is_string($email) || $email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $why = 'provider_sent_no_valid_email';
        return null;
    }
    if ($requireVerified && ($userinfo['email_verified'] ?? null) !== true) {
        $why = 'email_verified_is_' . (array_key_exists('email_verified', $userinfo) ? gettype($userinfo['email_verified']) : 'missing');
        return null;
    }
    $sql = "SELECT users.user_id, users.user_email, contacts.contact_id, contacts.contact_client_id
        FROM users
        INNER JOIN contacts ON contacts.contact_user_id = users.user_id
        INNER JOIN clients ON clients.client_id = contacts.contact_client_id
        WHERE users.user_auth_method = 'oidc' AND (users.user_oidc_subject IS NULL OR users.user_oidc_subject = '')
          AND LOWER(users.user_email) = LOWER(?)
          AND users.user_type = 2 AND users.user_status = 1 AND users.user_archived_at IS NULL
          AND contacts.contact_archived_at IS NULL AND clients.client_archived_at IS NULL
        LIMIT 2";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if (count($rows) !== 1) {
        $why = count($rows) === 0 ? 'no_blank_oidc_login_with_that_email' : 'more_than_one_login_with_that_email';
        return null;
    }
    $userId = (int) $rows[0]['user_id'];
    try {
        $claim = $mysqli->prepare("UPDATE users SET user_oidc_issuer = ?, user_oidc_subject = ?
            WHERE user_id = ? AND user_auth_method = 'oidc' AND (user_oidc_subject IS NULL OR user_oidc_subject = '')");
        $claim->bind_param('ssi', $issuer, $subject, $userId);
        $claim->execute();
    } catch (mysqli_sql_exception $e) {
        $why = 'subject_already_linked_elsewhere';
        return null;
    }
    if ($claim->affected_rows !== 1) {
        $why = 'login_already_linked';
        return null;
    }
    return $rows[0];
}

/*
 * Agent (staff) sign-in with company SSO. An agent can use it only when an administrator linked their account to this
 * issuer + subject (users.user_sso_*), the account is active, and the role is not an administrator role: administrators
 * always keep local sign-in so a provider outage or misconfiguration cannot lock everyone out.
 */
function agentOidcEligibleAccount(mysqli $mysqli, string $issuer, string $subject): ?array
{
    $sql = "SELECT users.user_id, users.user_name, users.user_email, users.user_token,
            COALESCE(user_settings.user_config_force_mfa, 0) AS force_mfa
        FROM users
        LEFT JOIN user_settings ON user_settings.user_id = users.user_id
        LEFT JOIN user_roles ON user_roles.role_id = users.user_role_id
        WHERE users.user_sso_issuer = ? AND users.user_sso_subject = ? AND users.user_type = 1
          AND users.user_status = 1 AND users.user_archived_at IS NULL
          AND COALESCE(user_roles.role_is_admin, 0) = 0
        LIMIT 2";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('ss', $issuer, $subject);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    return count($rows) === 1 ? $rows[0] : null;
}

/*
 * Finishes an agent sign-in after the provider identity was verified. Never returns.
 * - The provider is the first factor only. An agent who has local two-factor still enters their code: the existing
 *   code step on login.php is reused, with no password-derived vault key in the pending state.
 * - The credential vault stays locked after SSO (no key is derived from an external identity). agent/credentials.php
 *   already tells the agent to sign in with their password or a passkey to unlock it.
 */
function agentOidcSignIn(array $account): void
{
    global $mysqli, $session_user_id, $session_ip, $session_user_agent, $config_base_url, $config_app_name,
        $config_smtp_host, $config_smtp_provider, $config_mail_from_email, $config_mail_from_name;

    $user_id = (int) $account['user_id'];
    $user_name = sanitizeInput((string) $account['user_name']);
    $user_email = sanitizeInput((string) $account['user_email']);
    $session_user_id = $user_id;
    $session_ip = sanitizeInput(getIP());
    $session_user_agent = sanitizeInput($_SERVER['HTTP_USER_AGENT'] ?? '');

    // Drop any department/pending state from this browser, and fix the session id, before anything is trusted.
    foreach (['client_logged_in', 'client_id', 'contact_id', 'pending_dual_login', 'pending_mfa_login', 'pending_portal_mfa', 'portal_oidc_pending'] as $k) {
        unset($_SESSION[$k]);
    }

    if (!empty($account['user_token'])) {
        session_regenerate_id(true);
        $_SESSION['pending_mfa_login'] = [
            'email'            => $user_email,
            'agent_user_id'    => $user_id,
            'agent_master_key' => null,
            'token'            => bin2hex(random_bytes(32)),
            'created'          => time(),
            'sso'              => true,
        ];
        logAction('Login', 'SSO Verified', "$user_name verified by company SSO; local two-factor code required", 0, $user_id);
        header('Location: /login.php?sso_mfa=1', true, 303);
        exit;
    }

    // New-device notice, same rule as a password or passkey sign-in.
    $ip_prev = intval(mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT(log_id) AS c FROM logs
        WHERE log_type = 'Login' AND log_action IN ('Success','Success (API)') AND log_ip = '$session_ip' AND log_user_id = $user_id"))['c'] ?? 0);
    $ua_prev = intval(mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT(log_id) AS c FROM logs
        WHERE log_type = 'Login' AND log_action IN ('Success','Success (API)') AND log_user_agent = '$session_user_agent' AND log_user_id = $user_id"))['c'] ?? 0);
    if ((!empty($config_smtp_host) || !empty($config_smtp_provider)) && $ip_prev === 0 && $ua_prev === 0) {
        addToMailQueue([[
            'from' => $config_mail_from_email, 'from_name' => $config_mail_from_name,
            'recipient' => $user_email, 'recipient_name' => $user_name,
            'subject' => "$config_app_name new login for $user_name",
            'body' => "Hi $user_name, <br><br>A recent successful company SSO login to your $config_app_name account was considered a little unusual. If this was you, you can safely ignore this email. If it was not, please change your password and contact your administrator.<br><br>IP Address: $session_ip<br>User Agent: $session_user_agent",
        ]]);
    }

    logAction('Login', 'Success', "$user_name successfully logged in via company SSO", 0, $user_id);
    \ITFlow\Audit\AuditService::record('auth.login_success', $user_id, 'user', $user_id, 'success', "$user_name logged in via company SSO", ['ip' => $session_ip]);

    $_SESSION['user_id']      = $user_id;
    $_SESSION['csrf_token']   = randomString(32);
    $_SESSION['logged']       = true;
    $_SESSION['user_type']    = 1;
    $_SESSION['login_method'] = 'oidc';
    $_SESSION['agent_auth_time'] = time();   // see login.php: the SSO provider asks for a fresh sign-in once this is old
    $_SESSION['agent_amr']       = 'fed';
    session_regenerate_id(true);

    $start = (string) (mysqli_fetch_assoc(mysqli_query($mysqli, 'SELECT config_start_page FROM settings WHERE company_id = 1 LIMIT 1'))['config_start_page'] ?? 'dashboard.php');
    if ((int) $account['force_mfa'] === 1 && empty($account['user_token'])) {
        $start = 'user/mfa_enforcement.php';
    } elseif (function_exists('itflow_limited_home_url_for_user') && ($limited = itflow_limited_home_url_for_user($user_id)) !== null) {
        $start = substr($limited, strlen('/agent/'));
    }
    require_once __DIR__ . '/../vendor/autoload.php';
    $oidc_resume = \ITFlow\Oidc\PortalResume::agentResumeUrl($mysqli, $_COOKIE, (int) $user_id);
    header('Location: ' . ($oidc_resume ?? '/agent/' . ltrim($start, '/')), true, 303);
    exit;
}
