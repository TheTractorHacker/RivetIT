<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * The configuration management permission rule over HTTP (REST API). Needs a scratch database and a server of this checkout pointed at it:
 *   RIVETIT_TEST_URL=http://127.0.0.1:PORT RIVETIT_TEST_DB_NAME=scr_... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/it_sec_api_gate_test.php
 * It adds users, a role and tokens to that database and removes the tokens afterwards. Never point it at a real one.
 */
$url = rtrim((string) getenv('RIVETIT_TEST_URL'), '/');
$name = (string) getenv('RIVETIT_TEST_DB_NAME');
if ($url === '') { echo "skip: set RIVETIT_TEST_URL and a scratch database\n"; exit(0); }
if (!str_contains($name, 'scratch') && !str_starts_with($name, 'scr_')) { fwrite(STDERR, "Refusing: the test database name must be a scratch one.\n"); exit(2); }
$db = mysqli_connect('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $name);
$pass = 0; $fail = 0;
$ok = function (bool $c, string $l) use (&$pass, &$fail) { if ($c) { $pass++; echo "  ok   $l\n"; } else { $fail++; echo "  FAIL $l\n"; } };
$q = static function (string $sql) use ($db) { $r = mysqli_query($db, $sql); if ($r === false) { fwrite(STDERR, mysqli_error($db) . "\n"); exit(2); } return $r; };

$q('UPDATE settings SET config_rmm_approve_scripts_lvl3 = 1 WHERE company_id = 1');
$adminRole = (int) mysqli_fetch_row($q('SELECT role_id FROM user_roles WHERE role_is_admin = 1 ORDER BY role_id LIMIT 1'))[0];
$role = static function (string $label, int $scripts) use ($q, $db): int {
    $q("INSERT INTO user_roles SET role_name = '$label', role_description = 'test', role_is_admin = 0");
    $id = (int) mysqli_insert_id($db);
    foreach (['module_client' => 2, 'module_support' => 2, 'module_rmm' => 2, 'module_rmm_scripts' => $scripts] as $module => $level) {
        $q("INSERT INTO user_role_permissions (user_role_id, module_id, user_role_permission_level) SELECT $id, module_id, $level FROM modules WHERE module_name = '$module'");
    }
    return $id;
};
$roles = ['admin' => $adminRole, 'manager' => $role('t-manager', 3), 'technician' => $role('t-tech', 2)];
$tokens = [];
foreach ($roles as $who => $rid) {
    $q("INSERT INTO users SET user_name = 't-$who', user_email = 't-$who-" . bin2hex(random_bytes(4)) . "@example.invalid', user_password = 'x', user_type = 1, user_status = 1, user_role_id = $rid");
    $uid = (int) mysqli_insert_id($db);
    $tokens[$who] = bin2hex(random_bytes(24));
    $q("INSERT INTO api_tokens SET token_user_id = $uid, token_hash = '" . hash('sha256', $tokens[$who]) . "', token_created_at = NOW(), token_last_used_at = NOW()");
}
$call = static function (string $who, string $method, string $path) use ($url, &$tokens): array {
    $ctx = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 20,
        'header' => "Authorization: Bearer {$tokens[$who]}\r\nContent-Type: application/json\r\nX-Forwarded-Proto: https\r\n", 'content' => $method === 'GET' ? '' : '{"client_id":1}']]);
    $body = (string) file_get_contents($url . $path, false, $ctx);
    preg_match('/ (\d{3}) /', (string) ($http_response_header[0] ?? ''), $m);
    return [(int) ($m[1] ?? 0), $body];
};
$gate = 'needs an administrator or a manager';
foreach (['GET' => '/api/v1/endpoint_devices/security_config/profiles', 'POST' => '/api/v1/endpoint_devices/security_config/profiles', 'DELETE' => '/api/v1/endpoint_devices/security_config/profiles/999999', 'PUT' => '/api/v1/endpoint_devices/security_config/approval_policy'] as $method => $path) {
    [$code, $body] = $call('technician', $method, $path);
    $ok($code === 403 && str_contains($body, $gate), "technician $method is refused");
    foreach (['manager', 'admin'] as $who) {
        [$code, $body] = $call($who, $method, $path);
        $ok($code > 0 && $code !== 401 && !str_contains($body, $gate), "$who $method passes the rule (HTTP $code)");
    }
}
// ClamAV status check: read-only remote management is refused, a level 2 technician is not.
$roles['reader'] = $role('t-reader', 0);
$q('UPDATE user_role_permissions SET user_role_permission_level = 1 WHERE user_role_id = ' . $roles['reader'] . " AND module_id = (SELECT module_id FROM modules WHERE module_name = 'module_rmm')");
$q("INSERT INTO users SET user_name = 't-reader', user_email = 't-reader-" . bin2hex(random_bytes(4)) . "@example.invalid', user_password = 'x', user_type = 1, user_status = 1, user_role_id = {$roles['reader']}");
$uid = (int) mysqli_insert_id($db);
$tokens['reader'] = bin2hex(random_bytes(24));
$q("INSERT INTO api_tokens SET token_user_id = $uid, token_hash = '" . hash('sha256', $tokens['reader']) . "', token_created_at = NOW(), token_last_used_at = NOW()");
$path = '/api/v1/endpoint_devices/clamav/devices/1/status';
[$code, $body] = $call('reader', 'POST', $path);
$ok($code === 403 && str_contains($body, 'read-only remote management'), "read-only user cannot queue a status check (HTTP $code)");
[$code, $body] = $call('technician', 'POST', $path);
$ok($code > 0 && !str_contains($body, 'read-only remote management'), "a level 2 technician passes the rule (HTTP $code)");

$q("DELETE FROM api_tokens WHERE token_hash IN ('" . implode("','", array_map(static fn (string $t): string => hash('sha256', $t), $tokens)) . "')");
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
