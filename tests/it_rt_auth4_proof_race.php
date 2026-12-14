<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT-IT-AUTH-4: the account-proof throttle on PUT /api/v1/me (and the biometric key enrolment) is serialised per user: 40 parallel wrong
 * passwords verify at most 5 (they used to verify 11+). Runs the REAL api/v1/me.php behind php -S (12 workers) against a scratch DB. */
if (getenv('ITRT_CHILD') === '1') {
    define('FROM_API', 1);
    $DOCUMENT_ROOT = getenv('ITRT_ROOT');
    $method = $_SERVER['REQUEST_METHOD'];
    $mysqli = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', getenv('DSC_DB'), 0, getenv('DSC_SOCK') ?: null);
    $GLOBALS['mysqli'] = $mysqli;
    mysqli_report(MYSQLI_REPORT_OFF);
    require_once $DOCUMENT_ROOT . '/vendor/autoload.php';
    function api_error(int $c, string $m) { http_response_code($c); echo json_encode(['error' => $m]); exit; }
    function api_response(int $c, $d) { http_response_code($c); echo json_encode($d); exit; }
    require_once $DOCUMENT_ROOT . '/api/v1/includes/api_ratelimit.php';
    function randomString(int $l = 16): string { return substr(bin2hex(random_bytes($l)), 0, $l); }
    function userRevokeBearerCredentials(...$a) {}
    function getIP() { return '203.0.113.9'; }   // IT-RT13: api/v1/me.php passes the caller's address to userRevokeBearerCredentials (index.php sets $session_ip in production)
    function logAction(...$a) {}
    $api_user_id = (int) $_GET['uid']; $session_name = 'T';
    require $DOCUMENT_ROOT . '/api/v1/me.php';
    exit;
}
$root = dirname(__DIR__);
$m = itrtDb();
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('pf1@example.test','pf2@example.test')");
mysqli_query($m, "DELETE FROM audit_events WHERE event_type IN ('auth.api_account_proof','vault.api_stepup_key_enrol')");
foreach ([1, 2] as $n) {
    mysqli_query($m, "INSERT INTO users SET user_name='pf$n', user_email='pf$n@example.test', user_type=1, user_status=1, user_role_id=1, user_password='" . password_hash('Right-Pass-1!', PASSWORD_DEFAULT) . "'");
    $uid[$n] = (int) mysqli_insert_id($m);
}
[$port] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root]);
$put = fn(int $u, int $i) => ['url' => "http://127.0.0.1:$port/?uid=$u", 'method' => 'PUT', 'headers' => ['Content-Type: application/json'],
    'body' => json_encode(['name' => 'pf1', 'email' => 'pf1@example.test', 'current_password' => "wrong-$i", 'new_password' => 'New-Passw0rd-xyz!'])];
$res = itrtParallel(array_map(fn($i) => $put($uid[1], $i), range(1, 40)));
$codes = array_count_values(array_column($res, 'code'));
$denied = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM audit_events WHERE event_type='auth.api_account_proof' AND action='denied' AND actor_user_id={$uid[1]}"))[0];
echo "  codes: " . json_encode($codes) . "  password checks recorded: $denied\n";
itrtOk($denied <= 5, "40 parallel wrong passwords on PUT /me are checked at most 5 times (checked $denied)");
itrtOk(($codes[401] ?? 0) <= 5 && ($codes[429] ?? 0) >= 30, 'the rest are answered 429');
// the correct password still works for a different user and for the owner after the window is not needed: another user is unaffected
$ok2 = itrtHttp("http://127.0.0.1:$port/?uid={$uid[2]}", 'PUT', json_encode(['name' => 'pf2', 'email' => 'pf2@example.test', 'current_password' => 'Right-Pass-1!', 'new_password' => 'Another-Passw0rd-xyz!']), ['Content-Type: application/json']);
itrtOk($ok2['code'] === 200, 'another user with the right password is not affected (HTTP ' . $ok2['code'] . ')');
// biometric key enrolment path
$pem = "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE\n-----END PUBLIC KEY-----";
$bio = fn(int $i) => ['url' => "http://127.0.0.1:$port/?uid={$uid[1]}", 'method' => 'PUT', 'headers' => ['Content-Type: application/json'], 'body' => json_encode(['device_public_key_pem' => $pem, 'current_password' => "bad-$i"])];
$res = itrtParallel(array_map($bio, range(1, 40)));
$bd = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM audit_events WHERE event_type='vault.api_stepup_key_enrol' AND action='denied' AND actor_user_id={$uid[1]}"))[0];
itrtOk($bd <= 5, "40 parallel wrong passwords on the biometric enrolment are checked at most 5 times (checked $bd)");
mysqli_query($m, "DELETE FROM users WHERE user_id IN ({$uid[1]},{$uid[2]})");
mysqli_query($m, "DELETE FROM audit_events WHERE event_type IN ('auth.api_account_proof','vault.api_stepup_key_enrol')");
itrtDone();
