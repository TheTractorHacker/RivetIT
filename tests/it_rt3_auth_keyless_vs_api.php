<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3: web sign-in failures that never presented the hidden login key must not be pinned on the account, and the mobile API's own ceiling counts
 * only 'API Login' rows: 27 keyless web POSTs from 3 addresses used to lock a key-holding mobile sign-in from a new network (429).
 * Real login.php (php -S on the scratch config) and the real api/v1/auth.php (same child pattern as it_rt2_auth_lockout). Scratch DB only. */
class ItrtVaultStub3 { public static function enabled($m) { return false; } }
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
    class_alias('ItrtVaultStub3', 'ITFlow\\Crypto\\VaultV3');
    function vaultLoginMasterKey(...$a) { return ''; }
    function sanitizeInput($v) { return addslashes((string) $v); }
    require $DOCUMENT_ROOT . '/api/v1/auth.php';
    exit;
}
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 1, config_login_key_secret = 'S3cretKey', config_timezone = 'UTC', config_proxy_hops = 1 WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'kl@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='kl', user_email='kl@example.test', user_type=1, user_status=1, user_role_id=3, user_password='" . password_hash('Correct-Horse-1!', PASSWORD_DEFAULT) . "'");
$uid = (int) mysqli_insert_id($m);
mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '203.0.113.%'");
[$web] = itrtStartServer('', [], $root);
[$api] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'RIVETIT_REDIS_PORT' => '1']);
$post = fn(string $ip, string $key = '') => itrtHttp("http://127.0.0.1:$web/login.php" . ($key !== '' ? "?key=$key" : ''), 'POST', http_build_query(['login' => 1, 'email' => 'kl@example.test', 'password' => 'wrong-guess']), ["X-Forwarded-For: $ip"]);
$reqs = [];
foreach (['203.0.113.10', '203.0.113.11', '203.0.113.12'] as $ip) { for ($i = 0; $i < 9; $i++) { $reqs[] = ['url' => "http://127.0.0.1:$web/login.php", 'method' => 'POST', 'body' => http_build_query(['login' => 1, 'email' => 'kl@example.test', 'password' => 'wrong-guess']), 'headers' => ["X-Forwarded-For: $ip"]]; } }
$codes = array_count_values(array_column(itrtParallel($reqs), 'code'));
$withId = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='Failed' AND log_ip LIKE '203.0.113.1_' AND log_user_id = $uid"))[0];
$rows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='Failed' AND log_ip LIKE '203.0.113.1_'"))[0];
itrtOk($rows >= 9 && $withId === 0, "27 keyless web POSTs (" . json_encode($codes) . ") wrote $rows 'Login/Failed' rows, $withId carrying the account id");
// the web request lazily re-wraps the stored key; the API child here stubs decryptSetting(), so put the plain value back
$apiLogin = function (string $ip, string $pw) use ($m, $api) { mysqli_query($m, "UPDATE settings SET config_login_key_secret = 'S3cretKey' WHERE company_id = 1"); return itrtHttp("http://127.0.0.1:$api/auth.php", 'POST', json_encode(['username' => 'kl@example.test', 'password' => $pw]), ['Content-Type: application/json', "X-Test-Ip: $ip", 'X-Login-Key: S3cretKey']); };
$r = $apiLogin('203.0.113.50', 'Correct-Horse-1!');
itrtOk($r['code'] === 200, 'key-holding mobile sign-in from a new network still works after the keyless flood (HTTP ' . $r['code'] . ')');
// keyed web failures still count for the web (they did pass the key) but do not fill the API's own ceiling
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $uid");
for ($i = 0; $i < 30; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='x', log_ip='203.0.113." . (100 + $i % 3) . "', log_user_id=$uid"); }
$r = $apiLogin('203.0.113.51', 'Correct-Horse-1!');
itrtOk($r['code'] === 200, '30 keyed web failures do not lock the mobile API (separate counters), HTTP ' . $r['code']);
// IT-RT5: the password step has no account-keyed ceiling (it was an existence oracle); 25 failures for the typed identifier still lock a new address
for ($i = 0; $i < 25; $i++) { $apiLogin('203.0.113.' . (150 + $i), 'wrong-password-' . $i); }   // 25 real wrong passwords for the typed identifier, one per address
$r = $apiLogin('203.0.113.52', 'Correct-Horse-1!');
itrtOk(in_array($r['code'], [401, 429], true) && !str_contains($r['body'] ?? '', 'token'), "the API's own 25 failures for the account still lock a new address (IT-RT8: a silent 401 or, once the address ceiling is reached, the same 429 an invented name gets; HTTP " . $r['code'] . ')');
mysqli_query($m, "DELETE FROM users WHERE user_id = $uid"); mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '203.0.113.%'");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_login_key_secret = NULL WHERE company_id = 1");
itrtDone();
