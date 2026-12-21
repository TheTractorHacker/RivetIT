<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// The ClamAV numbers: a mix of all five groups. php tests/it_sec_clamav_count_test.php (add a scratch database as for the other Security tests to check the query).
$root = dirname(__DIR__);
require_once $root . '/includes/security_status.php';
if (!function_exists('rmmH')) { function rmmH($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); } }
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail) { echo ($c ? '  ok   ' : '  FAIL ') . "$l\n"; $fail += $c ? 0 : 1; };
$ok(rivetSecClamavBucket(true, '1.5.2', 'ok', true) === 'healthy', 'installed and healthy');
$ok(rivetSecClamavBucket(true, '1.5.2', 'degraded', true) === 'problem', 'installed with a problem');
$ok(rivetSecClamavBucket(true, '1.5.2', 'ok', true, 259200) === 'healthy' && rivetSecClamavBucket(true, '1.5.2', 'ok', true, 259201) === 'problem', 'signatures over 3 days old are a problem');
$line = rivetSecClamavLine(['total' => 2, 'installed' => 1, 'healthy' => 1, 'problem' => 0, 'missing' => 1, 'unchecked' => 0, 'update' => 0], false);
$ok(str_contains($line, '1 healthy · 1 not installed') && !str_contains($line, '\\u{'), 'the groups are separated by a dot, not an escape code');
$ok(rivetSecClamavBucket(true, null, 'unknown', true) === 'missing', 'answered, not installed');
$ok(rivetSecClamavBucket(false, null, null, true) === 'unchecked', 'never checked');
$ok(rivetSecClamavBucket(false, null, null, false) === 'update', 'agent needs an update');
$row = static fn (bool $reported, ?string $v, bool $status, bool $scan) => rivetSecClamavRow(['reported' => $reported, 'version' => $v, 'health' => 'ok', 'sig_age' => 10], ['status' => $status, 'scan' => $scan]);
$ok($row(true, null, true, true) === ['state' => 'missing', 'check' => true, 'scan' => false], 'not installed: check, no scan');
$ok($row(false, null, false, false) === ['state' => 'update', 'check' => false, 'scan' => false], 'agent too old: neither check nor scan');
$ok($row(true, '1.5.2', true, true) === ['state' => 'healthy', 'check' => true, 'scan' => true] && $row(true, '1.5.2', true, false)['scan'] === false, 'scan needs ClamAV and a scanning agent');
$ok(array_keys(RIVET_SEC_CLAMAV_STATES) === ['healthy', 'problem', 'missing', 'unchecked', 'update'], 'the filter offers the same five groups');
require_once $root . '/includes/security_roles_guard.php';
$ok(rivetSecApiStatusCheck('POST', ['clamav', 'devices', '5', 'status']) && !rivetSecApiStatusCheck('GET', ['clamav', 'devices', '5', 'status']) && !rivetSecApiStatusCheck('POST', ['clamav', 'devices', '5', 'scan']), 'the status check route is recognised');
if (getenv('RIVETIT_TEST_DB') === '1') {
    $name = (string) getenv('RIVETIT_TEST_DB_NAME');
    if (!str_contains($name, 'scratch') && !str_starts_with($name, 'scr_')) { fwrite(STDERR, "Refusing: the test database name must be a scratch one.\n"); exit(2); }
    $db = mysqli_connect('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $name);
    $c = 990002;
    foreach (['endpoint_agent_devices', 'security_device_state'] as $t) { mysqli_query($db, "DELETE FROM $t WHERE client_id = $c"); }
    mysqli_query($db, 'DELETE FROM rmm_device_state WHERE device_id BETWEEN 990001 AND 990005');
    for ($i = 1; $i <= 5; $i++) { mysqli_query($db, "INSERT INTO endpoint_agent_devices (device_id, install_id, client_id, hostname) VALUES (" . (990000 + $i) . ", UUID(), $c, 'h$i')"); }
    mysqli_query($db, "INSERT INTO security_device_state (client_id, device_id, provider, installed_version, service_health, last_seen, updated_at) VALUES
        ($c, 990001, 'clamav', '1.5.2', 'ok', NOW(), NOW()), ($c, 990002, 'clamav', '1.5.2', 'degraded', NOW(), NOW()), ($c, 990003, 'clamav', NULL, 'unknown', NOW(), NOW())");
    foreach ([990001, 990002, 990003, 990004] as $d) { mysqli_query($db, "INSERT INTO rmm_device_state (device_id, capabilities_json) VALUES ($d, '[\"clamav:status\"]')"); }
    $b = rivetSecClamavBreakdown($db, [$c]);
    $ok($b === ['total' => 5, 'installed' => 2, 'healthy' => 1, 'problem' => 1, 'missing' => 1, 'unchecked' => 1, 'update' => 1], 'one computer in each group: ' . json_encode($b));
    foreach (['endpoint_agent_devices', 'security_device_state'] as $t) { mysqli_query($db, "DELETE FROM $t WHERE client_id = $c"); }
    mysqli_query($db, 'DELETE FROM rmm_device_state WHERE device_id BETWEEN 990001 AND 990005');
} else {
    echo "  skip database check\n";
}
exit($fail ? 1 : 0);
