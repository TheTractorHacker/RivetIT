<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3: the passkey failure rows (mobile API and web) were written BEFORE the connection was set to the company zone, so they carried the database
 * server's clock: with a database east of UTC the row counted toward the lockouts for hours. Both writers now run in the company zone, and the web passkey
 * sign-in marks the session as having passed the login key (so sign-out hands back the pass cookie). Real api/v1/auth.php (child) and the real
 * passkey_auth_begin/complete.php over php -S, scratch DB. The database server is set to +05:00 and the company to UTC. */
class ItrtVaultStub4 { public static function enabled($m) { return false; } }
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
    class_alias('ItrtVaultStub4', 'ITFlow\\Crypto\\VaultV3');
    function vaultLoginMasterKey(...$a) { return ''; }
    function sanitizeInput($v) { return addslashes((string) $v); }
    require $DOCUMENT_ROOT . '/api/v1/auth.php';
    exit;
}
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
require_once $root . '/includes/webauthn.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC', config_proxy_hops = 1 WHERE company_id = 1");
mysqli_query($m, "SET GLOBAL time_zone = '+05:00'");
register_shutdown_function(static function () use ($m): void { mysqli_query($m, "SET GLOBAL time_zone = 'SYSTEM'"); });
mysqli_query($m, "DELETE FROM users WHERE user_email = 'pk@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='pk', user_email='pk@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);
mysqli_query($m, "DELETE FROM user_passkeys WHERE passkey_user_id = $u");
mysqli_query($m, "INSERT INTO user_passkeys SET passkey_user_id = $u, passkey_credential_id = 'cred-pk-1', passkey_public_key = 'x', passkey_sign_count = 0, passkey_name = 'k'");
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $u");
$handle = wa_b64u_encode(pack('N', $u));
[$api] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'RIVETIT_REDIS_PORT' => '1']);
$tokenRow = function () use ($m): string { $t = bin2hex(random_bytes(16)); mysqli_query($m, "INSERT INTO api_passkey_challenges (challenge_token, challenge_b64u) VALUES ('$t', 'AAAA')"); return $t; };
$apiPk = fn() => itrtHttp("http://127.0.0.1:$api/auth.php", 'POST', json_encode(['challenge_token' => $tokenRow(), 'passkey_response' => ['id' => 'cred-pk-1', 'response' => ['userHandle' => $handle, 'clientDataJSON' => 'e30', 'authenticatorData' => 'AAAA', 'signature' => 'AAAA']]]), ['Content-Type: application/json', 'X-Test-Ip: 203.0.113.60']);
$r = $apiPk();
$skew = fn(string $where) => (int) mysqli_fetch_row(mysqli_query($m, "SELECT COALESCE(MAX(ABS(TIMESTAMPDIFF(SECOND, log_created_at, UTC_TIMESTAMP()))), -1) FROM logs WHERE $where"))[0];
itrtOk($r['code'] === 401, 'mobile passkey with a bad assertion is refused (401), HTTP ' . $r['code']);
$s = $skew("log_user_id = $u AND log_type = 'API Login' AND log_action = 'Failed'");
itrtOk($s >= 0 && $s < 120, "mobile passkey failure row is stamped in the company zone although the database runs at +05:00 (skew {$s}s)");
for ($i = 0; $i < 5; $i++) { $apiPk(); }
$r = itrtHttp("http://127.0.0.1:$api/auth.php", 'POST', json_encode(['username' => 'pk@example.test', 'password' => 'x']), ['Content-Type: application/json', 'X-Test-Ip: 203.0.113.60']);
itrtOk($r['code'] === 429, 'the 5 failed passkey rows count as FRESH failures for the per-address lock (429 now; with a +05:00 stamp they would sit 5 hours in the future)');
mysqli_query($m, "UPDATE logs SET log_created_at = log_created_at - INTERVAL 20 MINUTE WHERE log_user_id = $u");
$r = itrtHttp("http://127.0.0.1:$api/auth.php", 'POST', json_encode(['username' => 'pk@example.test', 'password' => 'x']), ['Content-Type: application/json', 'X-Test-Ip: 203.0.113.60']);
itrtOk($r['code'] === 401, '20 minutes later the lock is gone (401, not 429)');
// web passkey: begin, then a bad completion from the same session
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0 WHERE company_id = 1");
[$web] = itrtStartServer('', ['PHP_CLI_SERVER_WORKERS' => '4'], $root);
$b = itrtHttp("http://127.0.0.1:$web/passkey_auth_begin.php", 'POST', '', []);
preg_match_all('/^Set-Cookie: ([^=]+=[^;]+)/mi', $b['headers'], $cm);
$ck = implode('; ', $cm[1] ?? []);
$c = itrtHttp("http://127.0.0.1:$web/passkey_auth_complete.php", 'POST', json_encode(['id' => 'cred-pk-1', 'response' => ['userHandle' => $handle, 'clientDataJSON' => 'e30', 'authenticatorData' => 'AAAA', 'signature' => 'AAAA']]), ["Cookie: $ck", 'X-Forwarded-For: 203.0.113.61', 'Content-Type: application/json']);
itrtOk(str_contains($c['body'], 'Authentication failed'), 'web passkey with a bad assertion fails cleanly: ' . trim($c['body']));
$s = $skew("log_user_id = $u AND log_type = 'Login' AND log_action = 'Failed'");
itrtOk($s >= 0 && $s < 120, "web passkey failure row is stamped in the company zone (skew {$s}s)");
$ip = (string) mysqli_fetch_row(mysqli_query($m, "SELECT COALESCE(MAX(log_ip),'') FROM logs WHERE log_user_id = $u AND log_type = 'Login' AND log_action = 'Failed'"))[0];
itrtOk($ip === '203.0.113.61', "web passkey failure row carries the client address ('$ip')");
mysqli_query($m, "DELETE FROM user_passkeys WHERE passkey_user_id = $u"); mysqli_query($m, "DELETE FROM users WHERE user_id = $u"); mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $u OR log_ip LIKE '203.0.113.%'");
// a passkey sign-in on a key-required install marks the session so sign-out hands back the pass cookie (the success path needs a real authenticator, so this is a source check)
$src = (string) file_get_contents($root . '/passkey_auth_complete.php');
itrtOk(preg_match('/if \(!empty\(\$config_login_key_required\)\) \{\s*\$_SESSION\[\'login_key_presented\'\] = true;/', $src) === 1 && strpos($src, "login_key_presented") > strpos($src, "secLoginKeyAllowsWeb(secLoginKeyFromRequest())"), 'passkey_auth_complete.php sets login_key_presented after the key gate, only when a key is required');
itrtDone();
