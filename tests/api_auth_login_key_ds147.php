<?php
declare(strict_types=1);
/* IT-DS-147: api/v1/auth.php honours the login key on PASSWORD login and on PASSKEY begin/complete, answers like a failed login without it, and
 * fails closed when the settings are not loaded. Runs the REAL api/v1/auth.php behind php -S with a shim, against a scratch DB.
 * Scratch DB only: DSC_SOCK DSC_DB (contains 'scratch') [DSC_USER=root] */
$db = getenv('DSC_DB') ?: ''; if (!str_contains($db, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(1); }
class Ds147VaultStub { public static function enabled($m) { return false; } }
if (getenv('IT147_CHILD') === '1') {   // ---- the shim served by php -S
    define('FROM_API', 1); $DOCUMENT_ROOT = getenv('IT147_ROOT'); $method = $_SERVER['REQUEST_METHOD'];
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', getenv('DSC_DB'), 0, getenv('DSC_SOCK') ?: null);
    $config_settings_enc_key = str_repeat('k', 32); $config_enable_setup = 0;
    function api_error(int $c, string $m) { http_response_code($c); echo json_encode(['error' => $m]); exit; }
    function api_response(int $c, $d) { http_response_code($c); echo json_encode($d); exit; }
    if (getenv('IT147_NO_SETTINGS') === '1' && isset($_GET['nosettings'])) { $GLOBALS['mysqli'] = null; }
    $GLOBALS['mysqli'] = $GLOBALS['mysqli'] ?? $mysqli;
    // functions.php pulls in vendor/ (not needed here): stand-ins for the few helpers the login path calls
    function logAction(...$a) {}
    function getIP() { return '127.0.0.1'; }
    function decryptSetting(string $c, string $ctx = 'generic', ?callable $p = null): string { return $c; }
    function encryptSetting(string $c, string $ctx = 'generic'): string { return $c; }
    class_alias('Ds147VaultStub', 'ITFlow\\Crypto\\VaultV3');
    function vaultLoginMasterKey(...$a) { return ''; }
    function instanceDek(...$a) { return ''; }
    function wrapForToken(...$a) { return ''; }
    function sanitizeInput($v) { return addslashes((string) $v); }
    require $DOCUMENT_ROOT . '/api/v1/auth.php';
    exit;
}
mysqli_report(MYSQLI_REPORT_OFF);
$root = dirname(__DIR__); $sock = getenv('DSC_SOCK') ?: '';
$m = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $db, 0, $sock ?: null);
$sql = (string) file_get_contents($root . '/db.sql');
foreach (['settings', 'users', 'api_tokens', 'logs', 'security_settings', 'user_sessions', 'user_passkeys', 'user_roles', 'user_settings', 'totp_replay_steps', 'remember_tokens'] as $t) {
    mysqli_query($m, "DROP TABLE IF EXISTS `$t`");
    if (!preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $t . '` \(.*?\n\)[^;]*;/s', $sql, $x) || !mysqli_query($m, $x[0])) { fwrite(STDERR, "schema $t: " . mysqli_error($m) . "\n"); exit(1); }
}
mysqli_query($m, "SET SESSION sql_mode=''");
mysqli_query($m, "INSERT INTO settings SET company_id = 1, config_current_database_version = '2.6.237', config_login_key_required = 1, config_login_key_secret = 'S3cretKey'");
mysqli_query($m, "INSERT INTO users SET user_name = 'agent1', user_email = 'a1@example.test', user_type = 1, user_status = 1, user_password = '" . password_hash('Correct-Horse-1!', PASSWORD_DEFAULT) . "', user_role_id = 1");
$port = random_int(20000, 40000);
$env = ['IT147_CHILD' => '1', 'IT147_ROOT' => $root, 'DSC_DB' => $db, 'DSC_SOCK' => $sock, 'DSC_USER' => getenv('DSC_USER') ?: 'root', 'PATH' => getenv('PATH')];
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __FILE__], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $root, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
$call = function (string $verb, array $body, array $headers = [], string $qs = '') use ($port): array {
    $ctx = stream_context_create(['http' => ['method' => $verb, 'header' => implode("\r\n", array_merge(['Content-Type: application/json'], $headers)), 'content' => json_encode($body), 'ignore_errors' => true, 'timeout' => 20]]);
    $r = (string) @file_get_contents("http://127.0.0.1:$port/auth.php$qs", false, $ctx);
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $mm);
    return [(int) ($mm[1] ?? 0), json_decode($r, true) ?: []];
};
$fails = 0; $ok = function (bool $c, string $msg) use (&$fails) { echo ($c ? 'PASS  ' : 'FAIL  ') . $msg . "\n"; if (!$c) { $fails++; } };
$login = ['username' => 'agent1', 'password' => 'Correct-Horse-1!'];
[$c, $b] = $call('POST', $login); $bad = $call('POST', ['username' => 'agent1', 'password' => 'wrong']);
$ok($c === 401 && $b === $bad[1], 'password login: correct password WITHOUT the key answers exactly like a wrong password (401, same body)');
[$c] = $call('POST', $login, ['X-Login-Key: nope']); $ok($c === 401, 'password login: wrong key refused');
[$c, $b] = $call('POST', $login, ['X-Login-Key: S3cretKey']); $ok($c === 200 && !empty($b['token'] ?? $b['data']['token'] ?? null), 'password login: right key (header) signs in');
[$c, $b] = $call('POST', $login + ['login_key' => 'S3cretKey']); $ok($c === 200, 'password login: right key in the body signs in');
[$c] = $call('GET', [], [], ''); $ok($c === 401, 'passkey begin without the key refused');
[$c] = $call('GET', [], ['X-Login-Key: S3cretKey']); $ok($c === 200, 'passkey begin with the key allowed');
[$c] = $call('POST', ['passkey_response' => ['x' => 1], 'challenge_token' => 'abc']); $ok($c === 401, 'passkey complete without the key refused before the challenge is looked at');
mysqli_query($m, 'UPDATE settings SET config_login_key_required = 0');
[$c] = $call('POST', $login); $ok($c === 200, 'key not required: password login works without it');
// settings row missing => the check cannot read the setting: fail closed
mysqli_query($m, 'DELETE FROM settings');
[$c] = $call('POST', $login); $ok($c !== 200, 'settings unreadable: password login does not succeed (fails closed)');
proc_terminate($proc);
exit($fails ? 1 : 0);
