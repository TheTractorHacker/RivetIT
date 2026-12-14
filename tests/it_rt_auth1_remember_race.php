<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT-IT-AUTH-1: remember-me rotation is one atomic UPDATE; N parallel requests carrying one cookie yield exactly one session.
 * Runs the REAL includes/auth_check.php behind php -S (12 workers) against a scratch DB. */
if (getenv('ITRT_CHILD') === '1') {
    $mysqli = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', getenv('DSC_DB'), 0, getenv('DSC_SOCK') ?: null);
    $GLOBALS['mysqli'] = $mysqli;
    function randomString(int $length = 16): string { return substr(bin2hex(random_bytes($length)), 0, $length); }
    session_start();
    require getenv('ITRT_ROOT') . '/includes/auth_check.php';
    echo 'LOGGED:' . (int) ($_SESSION['user_id'] ?? 0);
    exit;
}
$root = dirname(__DIR__);
$m = itrtDb();
mysqli_query($m, "DELETE FROM remember_tokens"); mysqli_query($m, "DELETE FROM users WHERE user_email = 'rm1@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='rm1', user_email='rm1@example.test', user_type=1, user_status=1, user_password='x', user_role_id=1");
$uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$raw = bin2hex(random_bytes(32));
mysqli_query($m, "INSERT INTO remember_tokens SET remember_token_token='" . hash('sha256', $raw) . "', remember_token_user_id=$uid");
[$port] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root]);
$reqs = [];
for ($i = 0; $i < 24; $i++) { $reqs[] = ['url' => "http://127.0.0.1:$port/", 'headers' => ["Cookie: rememberme=$raw"]]; }
$res = itrtParallel($reqs);
$won = count(array_filter($res, fn($r) => str_contains($r['body'], 'LOGGED:' . $uid)));
itrtOk($won === 1, "24 parallel requests with one remember-me cookie produce exactly one session (got $won)");
$new = mysqli_fetch_row(mysqli_query($m, "SELECT remember_token_token FROM remember_tokens WHERE remember_token_user_id=$uid"));
itrtOk($new && $new[0] !== hash('sha256', $raw), 'the stored token was rotated');
$again = itrtHttp("http://127.0.0.1:$port/", 'GET', null, ["Cookie: rememberme=$raw"]);
itrtOk(!str_contains($again['body'], 'LOGGED:'), 'sequential reuse of the old cookie is still refused');
mysqli_query($m, "DELETE FROM remember_tokens WHERE remember_token_user_id=$uid"); mysqli_query($m, "DELETE FROM users WHERE user_id=$uid");
itrtDone();
