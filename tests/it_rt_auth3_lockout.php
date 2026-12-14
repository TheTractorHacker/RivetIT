<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT-IT-AUTH-3: a stranger cannot lock a named user out. Web sign-in throttle (rivetLoginThrottle, private Redis) and the mobile API
 * lockout (real api/v1/auth.php behind php -S) are scoped to (account, address); an address that has signed in before is exempt from the
 * account-wide ceiling. Brute force from one address is still stopped. Scratch DB + own redis-server only. */
class ItrtVaultStub { public static function enabled($m) { return false; } }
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
        if ($a === 'Success (API)' && intval($session_user_id) > 0) { require_once getenv('ITRT_ROOT') . '/includes/redis_guards.php'; rivetRecognisedRemember(intval($session_user_id), (string) $session_ip); }   // what the real logAction() does at a successful sign-in
    }
    function decryptSetting(string $c, string $ctx = 'generic', ?callable $p = null): string { return $c; }
    function encryptSetting(string $c, string $ctx = 'generic'): string { return $c; }
    class_alias('ItrtVaultStub', 'ITFlow\\Crypto\\VaultV3');
    function vaultLoginMasterKey(...$a) { return ''; }
    function sanitizeInput($v) { return addslashes((string) $v); }
    require $DOCUMENT_ROOT . '/api/v1/auth.php';
    exit;
}
$root = dirname(__DIR__);
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0 WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'vic@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='vic', user_email='vic@example.test', user_type=1, user_status=1, user_role_id=1, user_password='" . password_hash('Correct-Horse-1!', PASSWORD_DEFAULT) . "'");
$uid = (int) mysqli_insert_id($m);
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $uid");
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x', log_ip='10.0.0.9', log_user_id=$uid");
itrtSeedRecognition($m);   // IT-RT11: the recognition table is what the lookup reads

// ---- A: web sign-in throttle ----
$sock = stream_socket_server('tcp://127.0.0.1:0'); $rport = (int) explode(':', (string) stream_socket_get_name($sock, false))[1]; fclose($sock);
$rproc = proc_open(['redis-server', '--port', (string) $rport, '--save', '', '--appendonly', 'no', '--bind', '127.0.0.1'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($rproc): void { @proc_terminate($rproc); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $rport); $i++) { usleep(100000); }
foreach (['RIVETIT_REDIS_HOST' => '127.0.0.1', 'RIVETIT_REDIS_PORT' => (string) $rport] as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; }
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
$GLOBALS['mysqli'] = $m;
require_once $root . '/includes/redis_guards.php';
if (rivetRedisGuardsOn()) {
    $att = '203.0.113.5';
    $r = []; for ($i = 0; $i < 11; $i++) { $r[] = rivetLoginThrottle('vic@example.test', $att); }
    itrtOk($r[9] === 0 && $r[10] > 0, 'web: the attacker address is stopped after 10 attempts (brute force still limited)');
    itrtOk(rivetLoginThrottle('vic@example.test', '203.0.113.77') === 0, 'web: the real user from another address is NOT locked out by those attempts');
    itrtOk(rivetLoginThrottle('vic@example.test', '10.0.0.9') === 0, 'web: the real user from the usual address is not locked out');
    // spread guessing: many addresses, one attempt each, pushes the account bucket over its ceiling
    for ($i = 1; $i <= 70; $i++) { rivetLoginThrottle('vic@example.test', '198.51.100.' . $i); }
    itrtOk(rivetLoginThrottle('vic@example.test', '192.0.2.200') > 0, 'web: spread guessing over many addresses hits the account-wide ceiling for an unknown address');
    itrtOk(rivetLoginThrottle('vic@example.test', '10.0.0.9') === 0, 'web: an address that signed in before is exempt from the account-wide ceiling');
} else {
    echo "SKIP  web throttle: RivetCore redis module not available\n";
}
@proc_terminate($rproc);

// ---- B: mobile API ----
[$port] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'RIVETIT_REDIS_PORT' => '1']);
$login = fn(string $ip, string $pw) => itrtHttp("http://127.0.0.1:$port/auth.php", 'POST', json_encode(['username' => 'vic@example.test', 'password' => $pw]), ['Content-Type: application/json', "X-Test-Ip: $ip"]);
$codes = []; for ($i = 0; $i < 7; $i++) { $codes[] = $login('203.0.113.5', 'wrong-' . $i)['code']; }
itrtOk($codes === [401, 401, 401, 401, 401, 429, 429], 'api: the attacker address is locked after 5 failures (' . implode(',', $codes) . ')');
itrtOk($login('203.0.113.77', 'Correct-Horse-1!')['code'] === 200, 'api: the real user from another address can still sign in');
// spread guessing: 25 failures from 25 addresses locks the account for UNKNOWN addresses only
for ($i = 1; $i <= 25; $i++) { $login('198.51.100.' . $i, 'wrong'); }
$r201 = $login('192.0.2.201', 'Correct-Horse-1!');
itrtOk(in_array($r201['code'], [401, 429], true) && !str_contains($r201['body'], 'token'), 'api: spread guessing hits the account-wide ceiling for an unknown address (IT-RT6: a silent 401, even for the right password; got ' . $r201['code'] . ')');
itrtOk($login('203.0.113.77', 'Correct-Horse-1!')['code'] === 200, 'api: an address that signed in before is exempt from it');
mysqli_query($m, "DELETE FROM users WHERE user_id = $uid"); mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $uid"); mysqli_query($m, "DELETE FROM api_tokens WHERE token_user_id = $uid");
itrtDone();
