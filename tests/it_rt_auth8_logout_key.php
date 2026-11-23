<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT-IT-AUTH-8: sign-out never puts the login key in the redirect URL; a short-lived HttpOnly cookie (MAC under the key) lets login.php
 * show the hidden form instead. Real post/logout.php (shim) and the real login.php over php -S on a scratch DB (config.php -> scratch). */
if (getenv('ITRT_CHILD') === '1') {
    $root = getenv('ITRT_ROOT');
    $mysqli = mysqli_connect(null, getenv('DSC_USER'), getenv('DSC_PASS'), getenv('DSC_DB'), 0, getenv('DSC_SOCK'));
    function logAction(...$a) {}
    session_start();
    $session_name = 'x'; $session_user_id = 0; $config_login_key_required = 1; $config_login_key_secret = 'S3cretKey';
    $_GET['logout'] = 1;
    require $root . '/post/logout.php';
    exit;
}
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
require_once $root . '/includes/security_policy.php';
[$p1] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root]);
$r = itrtHttp("http://127.0.0.1:$p1/");
preg_match('/^Location: (.*)$/mi', $r['headers'], $loc);
itrtOk(!empty($loc[1]) && !str_contains($loc[1], 'S3cretKey') && !str_contains($loc[1], 'key='), 'logout redirect carries no key: ' . trim($loc[1] ?? '?'));
preg_match('/Set-Cookie: rivet_lk=([^;]+)/i', $r['headers'], $ck);
itrtOk(!empty($ck[1]) && stripos($r['headers'], 'rivet_lk') !== false && preg_match('/rivet_lk=[^\n]*HttpOnly/i', $r['headers']) === 1, 'a short-lived HttpOnly pass cookie is set');
itrtOk(!empty($ck[1]) && !str_contains(urldecode($ck[1]), 'S3cretKey'), 'the cookie does not contain the key');
mysqli_query($m, "UPDATE settings SET config_login_key_required = 1, config_login_key_secret = 'S3cretKey' WHERE company_id = 1");
[$p2] = itrtStartServer('', [], $root);
$page = fn(array $h, string $q = '') => itrtHttp("http://127.0.0.1:$p2/login.php$q", 'GET', null, $h)['body'];
itrtOk(str_contains($page([]), 'Department Email'), 'control: no key, no cookie -> the department form only');
itrtOk(str_contains($page(['Cookie: rivet_lk=' . urlencode(secLoginKeyPassValue('S3cretKey'))]), 'placeholder="Email"'), 'a valid pass cookie unlocks the sign-in form without ?key=');
itrtOk(str_contains($page(['Cookie: rivet_lk=' . urlencode(secLoginKeyPassValue('WrongKey'))]), 'Department Email'), 'a cookie made with another key does not');
itrtOk(str_contains($page(['Cookie: rivet_lk=' . urlencode(secLoginKeyPassValue('S3cretKey', time() - 5))]), 'Department Email'), 'an expired cookie does not');
itrtOk(str_contains($page([], '?key=S3cretKey'), 'placeholder="Email"'), '?key= still works');
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_login_key_secret = NULL WHERE company_id = 1");
itrtDone();
