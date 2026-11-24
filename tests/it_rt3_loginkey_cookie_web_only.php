<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3: the post-sign-out pass cookie (rivet_lk) opens the web passkey endpoints only. The mobile / API sign-in (api/v1/auth.php) wants the key itself:
 * a holder of a pass used to be able to start passkey sign-in and password sign-in there without the key. Real api/v1/auth.php (child) and the real
 * passkey_auth_begin.php over php -S, scratch DB/config. */
class ItrtVaultStub6 { public static function enabled($m) { return false; } }
if (getenv('ITRT_CHILD') === '1') {
    define('FROM_API', 1); $DOCUMENT_ROOT = getenv('ITRT_ROOT'); $method = $_SERVER['REQUEST_METHOD'];
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', getenv('DSC_DB'), 0, getenv('DSC_SOCK') ?: null);
    $GLOBALS['mysqli'] = $mysqli; $config_settings_enc_key = str_repeat('k', 32); $config_enable_setup = 0;
    require_once $DOCUMENT_ROOT . '/vendor/autoload.php';
    function api_error(int $c, string $m) { http_response_code($c); echo json_encode(['error' => $m]); exit; }
    function api_response(int $c, $d) { http_response_code($c); echo json_encode($d); exit; }
    function getIP() { return '127.0.0.1'; }
    function logAction(...$a) {}
    function decryptSetting(string $c, string $ctx = 'generic', ?callable $p = null): string { return $c; }
    function encryptSetting(string $c, string $ctx = 'generic'): string { return $c; }
    class_alias('ItrtVaultStub6', 'ITFlow\\Crypto\\VaultV3');
    function vaultLoginMasterKey(...$a) { return ''; }
    function sanitizeInput($v) { return addslashes((string) $v); }
    require $DOCUMENT_ROOT . '/api/v1/auth.php';
    exit;
}
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
require_once $root . '/config.php'; $GLOBALS['config_settings_enc_key'] = $config_settings_enc_key;
require_once $root . '/includes/security_policy.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 1, config_login_key_secret = 'S3cretKey' WHERE company_id = 1");
$ck = 'Cookie: rivet_lk=' . urlencode(secLoginKeyPassValue('S3cretKey'));   // MACed with the web install's key (config.php)
$GLOBALS['config_settings_enc_key'] = str_repeat('k', 32);   // the API child's key
$ckApi = 'Cookie: rivet_lk=' . urlencode(secLoginKeyPassValue('S3cretKey'));
$GLOBALS['config_settings_enc_key'] = $config_settings_enc_key;
[$web] = itrtStartServer('', [], $root);
[$api] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'RIVETIT_REDIS_PORT' => '1']);
itrtOk(itrtHttp("http://127.0.0.1:$web/passkey_auth_begin.php", 'POST', '', [$ck])['code'] === 200, 'web passkey begin: the pass cookie opens it');
itrtOk(itrtHttp("http://127.0.0.1:$web/passkey_auth_begin.php", 'POST', '', [])['code'] === 403, 'web passkey begin: no key, no cookie: refused');
// the web request re-wraps the stored secret; the API child stubs decryptSetting(), so put the plain value back
mysqli_query($m, "UPDATE settings SET config_login_key_secret = 'S3cretKey' WHERE company_id = 1");
itrtOk(itrtHttp("http://127.0.0.1:$api/auth.php", 'GET', null, [$ckApi])['code'] === 401, 'API passkey begin: the pass cookie alone is refused (401)');
itrtOk(itrtHttp("http://127.0.0.1:$api/auth.php", 'GET', null, ['X-Login-Key: S3cretKey'])['code'] === 200, 'API passkey begin: the key itself still works');
itrtOk(itrtHttp("http://127.0.0.1:$api/auth.php", 'POST', json_encode(['username' => 'x@example.test', 'password' => 'y']), [$ckApi, 'Content-Type: application/json'])['code'] === 401, 'API password sign-in: the pass cookie alone is refused (401, before any password is looked at)');
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_login_key_secret = NULL WHERE company_id = 1");
itrtDone();
