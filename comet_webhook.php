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
// authenticated requests only meet a separate, generous flood ceiling (600/min). Both fail open when Redis is down. Wrong attempts are logged
// (at most one row per IP per minute).
require_once __DIR__ . '/includes/redis_guards.php';
$comet_ip = getIP();
// IT-RT3-COMET-BLOCK: once an address has used up its 30 wrong guesses a minute, a CORRECT secret from it is refused too (same 429), otherwise
// the first non-429 answer after the budget is spent would reveal the right guess. The failure counter is read (not hit) so a legitimate
// burst of events, which never touches it, is unaffected. Fails open when Redis is down, like the limiter.
$comet_blocked = false;
if (rivetRedisGuardsOn()) {
    try {
        $comet_redis = rivetRedisProvider()->client();
        if ($comet_redis) {
            $comet_fails = $comet_redis->get(rivetRedisKeyPrefix() . 'rl:comet_ip:' . $comet_ip);
            $comet_blocked = $comet_fails !== null && (int) $comet_fails >= 30;
        }
    } catch (\Throwable $e) {
        $comet_blocked = false;
    }
}
$comet_secret_ok = !$comet_blocked && !empty($config_comet_webhook_secret) && hash_equals((string) $config_comet_webhook_secret, (string) $received);
if (!$comet_secret_ok) {
    if (!rivetRateLimit('comet_ip:' . $comet_ip, 30, 60)['allowed']) {
        http_response_code(429);
        header('Retry-After: 60');
        echo json_encode(['error' => 'Too many requests']);
        exit;
    }
    if (rivetRateLimit('comet_fail_log:' . $comet_ip, 1, 60)['allowed']) {
        logApp('Webhook', 'warning', 'Comet webhook: wrong or missing X-Comet-Secret from ' . $comet_ip);
    }
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}
if (!rivetRateLimit('comet_ok:' . $comet_ip, 600, 60)['allowed']) {
    http_response_code(429);
    header('Retry-After: 60');
    echo json_encode(['error' => 'Too many requests']);
    exit;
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
