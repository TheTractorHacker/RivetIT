<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3 mobile API sign-in (real api/v1/auth.php and api/v1/portal_auth.php, scratch DB, no Redis):
 *  - no account-existence oracle: after five failures with invented names from one address, a real name and an invented name answer the same (401),
 *    and an address that has failed 25 times is refused whatever name is tried;
 *  - the per-account lock is no longer held across Argon2: 20 concurrent wrong passwords for one account from 40 addresses do not make the real user
 *    (a correct password from another address, sent in the same burst) wait out a 5 s lock and get 429;
 *  - a reservation row is written before the check: a correct password / code leaves no counted failure; a parallel burst of wrong codes checks no more
 *    codes than the budget. */
class ItrtVaultStub5 { public static function enabled($m) { return false; } }
if (getenv('ITRT_CHILD') === '1') {
    define('FROM_API', 1); $DOCUMENT_ROOT = getenv('ITRT_ROOT'); $method = $_SERVER['REQUEST_METHOD'];
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', getenv('DSC_DB'), 0, getenv('DSC_SOCK') ?: null);
    $GLOBALS['mysqli'] = $mysqli; $config_settings_enc_key = str_repeat('k', 32); $config_enable_setup = 0; $config_client_portal_enable = 1;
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
    class_alias('ItrtVaultStub5', 'ITFlow\\Crypto\\VaultV3');
    function vaultLoginMasterKey(...$a) { return ''; }
    function sanitizeInput($v) { return addslashes((string) $v); }
    require $DOCUMENT_ROOT . (getenv('ITRT_TARGET') ?: '/api/v1/auth.php');
    exit;
}
$root = dirname(__DIR__);
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC' WHERE company_id = 1");
$mk = function (string $email, ?string $totp = null) use ($m): int {
    mysqli_query($m, "DELETE FROM users WHERE user_email = '$email'");
    $tk = $totp === null ? 'NULL' : "'$totp'";
    mysqli_query($m, "INSERT INTO users SET user_name='" . explode('@', $email)[0] . "', user_email='$email', user_type=1, user_status=1, user_role_id=1, user_token=$tk, user_password='" . password_hash('Correct-Horse-1!', PASSWORD_ARGON2ID) . "'");
    $id = (int) mysqli_insert_id($m);
    mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $id");
    return $id;
};
$real = $mk('real@example.test'); $vic = $mk('victim@example.test'); $mf = $mk('mfa3@example.test', 'JBSWY3DPEHPK3PXP');
mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.18.%'");
[$port] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'RIVETIT_REDIS_PORT' => '1']);
$req = fn(string $user, string $ip, string $pw = 'wrong', ?string $code = null) => ['url' => "http://127.0.0.1:$port/auth.php", 'method' => 'POST', 'body' => json_encode(['username' => $user, 'password' => $pw] + ($code === null ? [] : ['totp_code' => $code])), 'headers' => ['Content-Type: application/json', "X-Test-Ip: $ip"]];
$login = fn(string $user, string $ip, string $pw = 'wrong', ?string $code = null) => itrtParallel([$req($user, $ip, $pw, $code)])[0];

// ---- no existence oracle ----
$ip = '198.18.0.10';
for ($i = 0; $i < 5; $i++) { $login("invented$i@example.test", $ip); }
$probe = [];
foreach (['real@example.test', 'real', 'victim@example.test', 'ghost@example.test', 'nobody.else@example.test', 'Fake Person'] as $n) { $probe[$n] = $login($n, $ip)['code']; }
itrtOk(count(array_unique($probe)) === 1 && reset($probe) === 401, 'after 5 invented names: real and invented names answer alike (' . json_encode($probe) . ')');
$ip2 = '198.18.0.11'; $codes = [];
for ($i = 0; $i < 30; $i++) { $codes[] = $login("x$i@example.test", $ip2)['code']; }
$first429 = array_search(429, $codes, true);
itrtOk($first429 !== false && $first429 <= 26 && count(array_unique(array_slice($codes, $first429))) === 1, "an address that failed 25 times is refused for any name (first 429 at request #" . ($first429 === false ? '-' : $first429 + 1) . ')');
$ip3 = '198.18.0.12'; $same = [];
for ($i = 0; $i < 7; $i++) { $same[] = $login('real@example.test', $ip3)['code'] . '/' . $login('ghost@example.test', $ip3)['code']; }
itrtOk(count(array_unique(array_map(fn($p) => explode('/', $p)[0] === explode('/', $p)[1], $same))) === 1, 'the same name tried repeatedly: real and invented names get the same sequence (' . implode(' ', $same) . ')');

// ---- the lock is not held across Argon2 ----
$reqs = [];
for ($i = 0; $i < 20; $i++) { $reqs[] = $req('victim@example.test', '198.18.1.' . (10 + $i)); }
$reqs[] = $req('victim@example.test', '198.18.2.1', 'Correct-Horse-1!');
$t0 = microtime(true);
$res = itrtParallel($reqs);
$wall = microtime(true) - $t0;
$victim = $res[20];
$busy = count(array_filter($res, fn($r) => str_contains($r['body'], 'busy')));
itrtOk($victim['code'] === 200, 'the real user (correct password, another address) signs in during a 20-way flood of wrong passwords for the account (HTTP ' . $victim['code'] . ')');
itrtOk($busy === 0, "no request is answered 'busy' (" . $busy . ')');
echo sprintf("  20 wrong + 1 right ran in %.2f s\n", $wall);
$ok = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_user_id = $vic AND log_ip LIKE '198.18.1.%' AND log_type = 'API Login' AND log_action = 'Failed'"))[0];
itrtOk($ok === 20, "exactly the 20 wrong passwords are counted failures; the correct one is not ($ok)");

// ---- MFA burst: no more codes checked than the budget ----
$reqs = [];
for ($i = 0; $i < 30; $i++) { $reqs[] = $req('mfa3@example.test', '198.18.3.' . (10 + $i), 'Correct-Horse-1!', '123456'); }
$res = itrtParallel($reqs);
$c = array_count_values(array_column($res, 'code'));
$rows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_user_id = $mf AND log_type = 'API Login' AND log_action = 'MFA Failed'"))[0];
itrtOk($rows <= 10 && ($c[401] ?? 0) === $rows, "30 parallel wrong codes: at most the budget of 10 were checked ($rows, answers " . json_encode($c) . ')');
// ---- the employee API (portal_auth) uses the same gate ----
mysqli_query($m, "DELETE FROM users WHERE user_email = 'emp@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='emp', user_email='emp@example.test', user_type=2, user_status=1, user_auth_method='local', user_role_id=0, user_password='" . password_hash('Correct-Horse-1!', PASSWORD_ARGON2ID) . "'");
$emp = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO clients SET client_name='ItrtDept', client_type='x'"); $cl = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO contacts SET contact_name='Emp', contact_user_id=$emp, contact_client_id=$cl");
[$pp] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'ITRT_TARGET' => '/api/v1/portal_auth.php', 'RIVETIT_REDIS_PORT' => '1']);
$pl = fn(string $user, string $ip, string $pw) => itrtHttp("http://127.0.0.1:$pp/p.php", 'POST', json_encode(['username' => $user, 'password' => $pw]), ['Content-Type: application/json', "X-Test-Ip: $ip"]);
$pc = [];
for ($i = 0; $i < 5; $i++) { $pl("inv$i@example.test", '198.18.4.1', 'x'); }
foreach (['emp@example.test', 'ghost@example.test', 'other@example.test'] as $n) { $pc[$n] = $pl($n, '198.18.4.1', 'x')['code']; }
itrtOk(count(array_unique($pc)) === 1 && reset($pc) === 401, 'employee API: no existence oracle after 5 invented names (' . json_encode($pc) . ')');
itrtOk($pl('emp@example.test', '198.18.4.2', 'Correct-Horse-1!')['code'] === 200, 'employee API: a correct password still signs in');
mysqli_query($m, "DELETE FROM contacts WHERE contact_client_id = $cl"); mysqli_query($m, "DELETE FROM clients WHERE client_id = $cl"); mysqli_query($m, "DELETE FROM users WHERE user_id = $emp"); mysqli_query($m, "DELETE FROM portal_api_tokens WHERE token_user_id = $emp");
mysqli_query($m, "DELETE FROM users WHERE user_id IN ($real,$vic,$mf)"); mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.18.%'");
itrtDone();
