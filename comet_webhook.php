<?php
// Comet Backup webhook receiver
// Configure in Comet Server: Admin → Server Settings → Webhooks
//   URL: https://itflow.foleyit.com/comet_webhook.php
//   Events: Job Completed (SEVT_JOB_COMPLETED = 4201)
//   Custom Header: X-Comet-Secret: <your webhook secret>

ob_start();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/includes/load_global_settings.php';
require_once __DIR__ . '/includes/comet.php';
ob_end_clean();

header('Content-Type: application/json');

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Verify secret header. Fail closed: an unconfigured secret must reject every
// request rather than treat "no secret set" as "no auth required" - this is a
// public, unauthenticated-by-default endpoint otherwise.
$received = $_SERVER['HTTP_X_COMET_SECRET'] ?? '';
// IT-RMM-6 / IT-RT2: the secret is compared FIRST. Only wrong-secret attempts count against the per-IP guess limit (30/min, answered 429 with
// Retry-After once exceeded), so a legitimate burst of job events from the Comet server is never throttled by it and no job result is lost;
// authenticated requests only meet a separate, generous flood ceiling (600/min). The counters fail open when Redis is down (IT-RT14: the database count below then decides). Wrong attempts are logged
// (at most one row per IP per minute).
require_once __DIR__ . '/includes/redis_guards.php';
$comet_ip = getIP();
// IT-RT15: every guess counter is keyed on the address BUCKET (an IPv6 /64), not the exact address: a client rotating interface ids inside its /64 had one fresh 30-guess budget per
// address, with Redis answering as well as without.
$comet_bucket = rivetAddressBucket((string) $comet_ip);
// IT-RT3-COMET-BLOCK: once an address has used up its 30 wrong guesses a minute, a CORRECT secret from it is refused too (same 429), otherwise
// the first non-429 answer after the budget is spent would reveal the right guess. The failure counter is read (not hit) so a legitimate
// burst of events, which never touches it, is unaffected. Fails open when Redis is down, like the limiter.
$comet_blocked = false;
$comet_redis_answered = false;
if (rivetRedisGuardsOn()) {
    try {
        $comet_redis = rivetRedisProvider()->client();
        if ($comet_redis) {
            $comet_redis_answered = true;
            $comet_fails = $comet_redis->get(rivetRedisKeyPrefix() . 'rl:comet_ip:' . $comet_bucket);
            $comet_blocked = $comet_fails !== null && (int) $comet_fails >= 30;
        }
    } catch (\Throwable $e) {
        $comet_blocked = false;
    }
}
// IT-RT14: with Redis off or down the brake is the DATABASE: every wrong-secret attempt (up to 30 per address bucket per 10 minutes) is a 'Comet Webhook'/'Failed' log row, and an
// address that has written 30 of them is refused (a correct secret too, as above) until they age out. The local counter below fails open when it cannot count (its slice is full),
// so it was the only limit left on guessing X-Comet-Secret.
// IT-RT15: ALWAYS counted in the database as well (it was skipped whenever Redis answered): the block is the OR of the Redis counter and the database count.
if (function_exists('rivetRecentLogRows') && rivetRecentLogRows($mysqli, 'Comet Webhook', 'Failed', (string) $comet_ip, 600) >= 30) {
    $comet_blocked = true;
}
// IT-RT16: two things the bucket-wide brake got wrong. (1) It could be blinded: the failure rows are written within an all-addresses room of 3000 per 10 minutes, so once fresh address
// buckets had spent it nothing was counted for the next one. Now, while 3000 'Failed' rows exist across all addresses (the room is spent), an address that is NOT a known sender is
// refused BEFORE its secret is compared (no guess, no oracle) until they age out. (2) It could be turned on the real server: 30 wrong secrets from a neighbour in the Comet server's /64 (or
// behind its NAT) refused the server's correct deliveries too. An EXACT address that has delivered a correct secret before ('Accepted' row in the last 7 days, one row per address per day)
// is a known sender: its correct secret is answered whatever its neighbours did. A known sender's WRONG secret is still counted and refused like anybody's.
$comet_known_sender = function_exists('rivetLogRowCount') && rivetLogRowCount($mysqli, 'Comet Webhook', 'Accepted', 'Webhook accepted from ' . (string) $comet_ip, 604800) > 0;
$comet_flood = function_exists('rivetLogTypeCount') && rivetLogTypeCount($mysqli, 'Comet Webhook', 'Failed', 600) >= 3000;
$comet_secret_match = !empty($config_comet_webhook_secret) && hash_equals((string) $config_comet_webhook_secret, (string) $received);
if ($comet_known_sender && $comet_secret_match) {
    $comet_blocked = false;
} elseif ($comet_flood) {
    $comet_blocked = true;
}
$comet_secret_ok = !$comet_blocked && $comet_secret_match;
if (!$comet_secret_ok) {
    if ($comet_blocked || !rivetRateLimit('comet_ip:' . $comet_bucket, 30, 60, false, true)['allowed']) {
        http_response_code(429);
        header('Retry-After: ' . ($comet_blocked ? '600' : '60'));
        echo json_encode(['error' => 'Too many requests']);
        exit;
    }
    // IT-RT14: the failure row is the database count above; room-limited per address bucket (30 per 10 minutes) and across all addresses (3000), and the application-log warning
    // is written for the FIRST failure of the window only (it was one row per request whenever the local counter could not count)
    $comet_first = rivetRecentLogRows($mysqli, 'Comet Webhook', 'Failed', (string) $comet_ip, 600) === 0;
    if (rivetLogRoom($mysqli, 'Comet Webhook', 'Failed', (string) $comet_ip, 30, 600, null, 3000)) {
        \ITFlow\Integration\IntegrationAuth::audit($mysqli, 'Comet Webhook', 'Failed', 'Wrong or missing X-Comet-Secret', 0, (string) $comet_ip);
    }
    if ($comet_first && rivetRateLimit('comet_fail_log:' . $comet_bucket, 1, 60, false, true)['allowed']) {
        logApp('Webhook', 'warning', 'Comet webhook: wrong or missing X-Comet-Secret from ' . $comet_ip);
    }
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}
if (!rivetRateLimit('comet_ok:' . $comet_bucket, 600, 60)['allowed']) {
    http_response_code(429);
    header('Retry-After: 60');
    echo json_encode(['error' => 'Too many requests']);
    exit;
}
// IT-RT16: remember this exact address as a known sender (one row per address per day; only a correct secret gets here)
if (!$comet_known_sender || rivetLogRowCount($mysqli, 'Comet Webhook', 'Accepted', 'Webhook accepted from ' . (string) $comet_ip, 86400) === 0) {
    \ITFlow\Integration\IntegrationAuth::audit($mysqli, 'Comet Webhook', 'Accepted', 'Webhook accepted from ' . (string) $comet_ip, 0, (string) $comet_ip);
}

$raw_body = file_get_contents('php://input', false, null, 0, 1048577);
if ($raw_body === false || strlen($raw_body) > 1048576) {
    http_response_code(413);
    echo json_encode(['error' => 'Payload too large']);
    exit;
}
$body = json_decode($raw_body, true);
if (!$body) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

$event_type = intval($body['Type'] ?? 0);

// We only care about job completed events
if ($event_type !== COMET_SEVT_JOB_COMPLETED) {
    echo json_encode(['ok' => true, 'note' => 'Event type ignored']);
    exit;
}

$job = $body['Data'] ?? null;
if (!$job || !is_array($job)) {
    echo json_encode(['ok' => true, 'note' => 'No job data']);
    exit;
}

$username = $job['Username'] ?? '';

$result   = comet_process_job($job);
$dev_name = $result['device_name'] ?? 'Unknown Device';

if ($result['action'] === 'ticket_created') {
    logApp('Comet', 'info', "Webhook: backup failure ticket #{$result['ticket_id']} created for $dev_name ($username)");
} elseif ($result['action'] === 'ticket_resolved') {
    logApp('Comet', 'info', "Webhook: backup recovered for $dev_name — ticket #{$result['ticket_id']} resolved");
}

echo json_encode(array_merge(['ok' => true], $result));
