<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT2 (round 2) auth lockout fixes, no Redis involved (RIVETIT_REDIS_PORT is unreachable, so every Redis guard is fail-open here):
 *  - mobile/employee API sign-in failures are 'API Login' rows, so the web sign-in page's address lockout (login.php counts 'Login' rows) never sees them;
 *    API rows are stamped in the company zone, whatever the database server's own zone is;
 *  - the per-account ceilings are database-backed: 60 failed passwords / 10 failed second-factor codes per 5 minutes (web + API together), with a real window;
 *  - the unindexed scans of `logs` are bounded to the newest rows (rivetLogsFloorId);
 *  - an unknown name gets the same per-address 429 as a known one. Real api/v1/auth.php behind php -S, scratch DB only. */
class ItrtVaultStub2 { public static function enabled($m) { return false; } }
if (getenv('ITRT_CHILD') === '1') {
    define('FROM_API', 1); $DOCUMENT_ROOT = getenv('ITRT_ROOT'); $method = $_SERVER['REQUEST_METHOD'];
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', getenv('DSC_DB'), 0, getenv('DSC_SOCK') ?: null);
    $GLOBALS['mysqli'] = $mysqli; $config_settings_enc_key = str_repeat('k', 32); $config_enable_setup = 0;
    require_once $DOCUMENT_ROOT . '/vendor/autoload.php';
    function api_error(int $c, string $m) { http_response_code($c); echo json_encode(['error' => $m]); exit; }
    function api_response(int $c, $d) { http_response_code($c); echo json_encode($d); exit; }
    function getIP() { return $_SERVER['HTTP_X_TEST_IP'] ?? '127.0.0.1'; }
    function logAction($type, $action, $description, $client_id = 0, $entity_id = 0) {
        global $mysqli, $session_ip, $session_user_id;
        $t = mysqli_real_escape_string($mysqli, (string) $type); $a = mysqli_real_escape_string($mysqli, (string) $action); $d = mysqli_real_escape_string($mysqli, (string) $description);
        mysqli_query($mysqli, "INSERT INTO logs SET log_type='$t', log_action='$a', log_description='$d', log_ip='" . mysqli_real_escape_string($mysqli, (string) $session_ip) . "', log_user_id=" . intval($session_user_id) . ", log_client_id=" . intval($client_id) . ", log_entity_id=" . intval($entity_id));
    }
    function decryptSetting(string $c, string $ctx = 'generic', ?callable $p = null): string { return $c; }
    function encryptSetting(string $c, string $ctx = 'generic'): string { return $c; }
    class_alias('ItrtVaultStub2', 'ITFlow\\Crypto\\VaultV3');
    function vaultLoginMasterKey(...$a) { return ''; }
    function sanitizeInput($v) { return addslashes((string) $v); }
    require $DOCUMENT_ROOT . '/api/v1/auth.php';
    exit;
}
$root = dirname(__DIR__);
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC' WHERE company_id = 1");
// the database server runs in another zone than the company: the API used to stamp its rows in the server zone
mysqli_query($m, "SET GLOBAL time_zone = '-06:00'");
register_shutdown_function(static function () use ($m): void { mysqli_query($m, "SET GLOBAL time_zone = 'SYSTEM'"); });
$mk = function (string $email, ?string $totp = null) use ($m): int {
    mysqli_query($m, "DELETE FROM users WHERE user_email = '$email'");
    $tk = $totp === null ? 'NULL' : "'$totp'";
    mysqli_query($m, "INSERT INTO users SET user_name='" . explode('@', $email)[0] . "', user_email='$email', user_type=1, user_status=1, user_role_id=1, user_token=$tk, user_password='" . password_hash('Correct-Horse-1!', PASSWORD_DEFAULT) . "'");
    $id = (int) mysqli_insert_id($m);
    mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $id");
    return $id;
};
$a = $mk('a@example.test'); $b = $mk('b@example.test'); $c = $mk('c@example.test'); $t = $mk('t@example.test', 'JBSWY3DPEHPK3PXP');
mysqli_query($m, "DELETE FROM logs WHERE log_type IN ('Login','API Login') AND log_ip LIKE '203.0.113.%'");
[$port] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'RIVETIT_REDIS_PORT' => '1']);
$login = fn(string $user, string $ip, string $pw = 'wrong', ?string $code = null) => itrtHttp("http://127.0.0.1:$port/auth.php", 'POST', json_encode(['username' => $user, 'password' => $pw] + ($code === null ? [] : ['totp_code' => $code])), ['Content-Type: application/json', "X-Test-Ip: $ip"]);

// ---- A: API failures do not feed the web address lockout; one clock ----
$ip = '203.0.113.50';
foreach (['a', 'b', 'c'] as $n) { for ($i = 0; $i < 5; $i++) { $login("$n@example.test", $ip); } }
for ($i = 0; $i < 5; $i++) { $login("nobody$i@example.test", $ip); }   // unknown names
$web = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(log_id) FROM logs WHERE log_ip = '$ip' AND log_type = 'Login' AND log_action IN ('Failed', 'MFA Failed') AND log_created_at > (NOW() - INTERVAL 10 MINUTE)"))[0];
$api = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(log_id) FROM logs WHERE log_ip = '$ip' AND log_type = 'API Login' AND log_action = 'Failed'"))[0];
itrtOk($web === 0 && $api >= 15, "15+ failed API sign-ins ($api 'API Login' rows) leave the web lockout count at $web (login.php's query)");
$skew = (int) mysqli_fetch_row(mysqli_query($m, "SELECT MAX(ABS(TIMESTAMPDIFF(SECOND, log_created_at, UTC_TIMESTAMP()))) FROM logs WHERE log_ip = '$ip' AND log_type = 'API Login'"))[0];
itrtOk($skew < 120, "API rows are stamped in the company zone although the database server runs at -06:00 (max skew {$skew}s)");
itrtOk($login('a@example.test', $ip)['code'] === 429, 'the per-address API lock for that account still holds (429)');
// an unknown name behaves like a known one: 5 failures, then 429
$codes = []; for ($i = 0; $i < 7; $i++) { $codes[] = $login('ghost@example.test', '203.0.113.51')['code']; }
itrtOk($codes === [401, 401, 401, 401, 401, 429, 429], 'unknown name: 401 x5 then 429, like a real account (' . implode(',', $codes) . ')');

// ---- B: DB-backed per-account counters (no Redis) ----
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
$ins = function (int $uid, string $type, string $action, string $ip, int $n, string $age = '0 SECOND') use ($m): void {
    for ($i = 0; $i < $n; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='$type', log_action='$action', log_description='x', log_ip='$ip', log_user_id=$uid, log_created_at = NOW() - INTERVAL $age"); }
};
mysqli_query($m, "DELETE FROM logs WHERE log_user_id IN ($a,$b,$c,$t)");
$ins($b, 'Login', 'Success', '10.0.0.9', 1); itrtSeedRecognition($m);   // IT-RT11: the recognition table is what the lookup reads
$ins($b, 'Login', 'Failed', '198.51.100.1', 30); $ins($b, 'API Login', 'Failed', '198.51.100.2', 29);
itrtOk(rivetLoginThrottle('b@example.test', '192.0.2.10') === 0, 'web password: 30 web failures and 29 API failures in 5 minutes are still under the 60 ceiling (IT-RT8: the API rows do not count towards the web password budget)');
$ins($b, 'Login', 'Failed', '198.51.100.3', 30);   // IT-RT8: the web PASSWORD budget counts web rows only (the API rows above no longer count): 60 web rows now
itrtOk(rivetLoginThrottle('b@example.test', '192.0.2.10') > 0, 'web password: the 60th web failure makes the account-wide ceiling bite with Redis down (DB counter)');
itrtOk(rivetLoginThrottle('b@example.test', '10.0.0.9') === 0, 'web password: an address that signed in before is exempt');
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $b AND log_action = 'Failed'");
$ins($b, 'Login', 'Failed', '198.51.100.1', 70, '20 MINUTE');
itrtOk(rivetLoginThrottle('b@example.test', '192.0.2.10') === 0, 'a failure older than the 5-minute window no longer counts (real window)');
$ins($c, 'Login', 'MFA Failed', '198.51.100.7', 5); $ins($c, 'API Login', 'MFA Failed', '198.51.100.8', 4);
itrtOk(rivetLoginThrottle('mfa:c@example.test', '192.0.2.11') === 0, 'web MFA: 9 failed codes are under the tight 10 ceiling');
$ins($c, 'API Login', 'MFA Failed', '198.51.100.9', 1);
itrtOk(rivetLoginThrottle('mfa:c@example.test', '192.0.2.11') > 0, 'web MFA: the 10th failed code (web + API together) closes the account to unknown addresses, no Redis needed');
itrtOk(rivetLoginThrottle('pmfa:c@example.test', '192.0.2.11') > 0, 'department portal MFA uses the same tight budget');
itrtOk(rivetLoginThrottle('c@example.test', '192.0.2.11') === 0, 'the MFA failures do not lock the password step');
$ins($c, 'Login', 'Success', '10.0.0.8', 1); itrtSeedRecognition($m);
itrtOk(rivetLoginThrottle('mfa:c@example.test', '10.0.0.8') === 0, 'a recognised address is exempt on the MFA step too (the mfa: prefix is stripped before the check)');

// ---- C: API second-factor ceiling and a decaying password ceiling ----
for ($i = 0; $i < 10; $i++) { $login('t@example.test', "203.0.113." . (100 + $i), 'Correct-Horse-1!', '000000'); }
$mf = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_user_id = $t AND log_type='API Login' AND log_action='MFA Failed'"))[0];
itrtOk($mf === 10, "wrong codes are 'API Login / MFA Failed' rows ($mf)");
$r = $login('t@example.test', '203.0.113.120', 'Correct-Horse-1!', '000000');
itrtOk($r['code'] === 429, 'api MFA: the 11th wrong code from a new address is refused before the code is checked (429, tight 10 budget)');
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x', log_ip='203.0.113.121', log_user_id=$t");
itrtSeedRecognition($m);
itrtOk($login('t@example.test', '203.0.113.121', 'Correct-Horse-1!', '000000')['code'] === 401, 'api MFA: a recognised address still gets the normal 401');
// password ceiling: 25 failures spaced across addresses, then they age out
for ($i = 1; $i <= 25; $i++) { $login('a@example.test', '198.51.100.' . (100 + $i)); }
$r222 = $login('a@example.test', '192.0.2.222', 'Correct-Horse-1!');
itrtOk(in_array($r222['code'], [401, 429], true) && !str_contains((string) $r222['body'], 'token'), 'api password: 25 failures from 25 addresses lock unknown addresses (IT-RT6/8: a 401 or 429, never a token, even for the right password)');
mysqli_query($m, "UPDATE logs SET log_created_at = NOW() - INTERVAL 6 MINUTE WHERE log_user_id = $a AND log_type = 'API Login'");
itrtOk($login('a@example.test', '192.0.2.222', 'Correct-Horse-1!')['code'] === 200, 'api password: the lock lifts once the failures leave the 5-minute window (no never-decaying counter)');
itrtOk(rivetLogsFloorId($m, 5) === max(0, (int) mysqli_fetch_row(mysqli_query($m, 'SELECT MAX(log_id) FROM logs'))[0] - 5), 'rivetLogsFloorId bounds the scan to the newest rows');
$plan = mysqli_fetch_all(mysqli_query($m, "EXPLAIN SELECT COUNT(*) FROM logs WHERE log_id > " . rivetLogsFloorId($m, 3) . " AND log_type='API Login' AND log_user_id=1"), MYSQLI_ASSOC);
itrtOk(($plan[0]['type'] ?? '') === 'range', 'the bounded query is a primary-key range scan, not ALL (' . ($plan[0]['type'] ?? '?') . ')');
mysqli_query($m, "DELETE FROM users WHERE user_id IN ($a,$b,$c,$t)"); mysqli_query($m, "DELETE FROM logs WHERE log_user_id IN ($a,$b,$c,$t,0)"); mysqli_query($m, "DELETE FROM api_tokens WHERE token_user_id IN ($a,$b,$c,$t)");
itrtDone();
