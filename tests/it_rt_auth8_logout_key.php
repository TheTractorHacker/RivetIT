<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT-IT-AUTH-8: sign-out never puts the login key in the redirect URL; a short-lived HttpOnly cookie (MAC under the key) lets login.php
 * show the hidden form instead. Real post/logout.php (shim) and the real login.php over php -S on a scratch DB (config.php -> scratch). */
if (getenv('ITRT_CHILD') === '1') {
    $root = getenv('ITRT_ROOT');
    require_once $root . '/config.php'; require_once $root . '/functions.php';   // $mysqli + the scratch settings key
    session_start();
    // IT-RT2-AUTH-8: the sign-out needs the session's CSRF token; the pass cookie only goes to a session that presented the key
    $_SESSION['csrf_token'] = 'tok'; $_SESSION['login_key_presented'] = ($_GET['lkp'] ?? '1') === '1';
    $session_name = 'x'; $session_user_id = 0; $config_login_key_required = 1; $config_login_key_secret = 'S3cretKey';
    require $root . '/post/logout.php';
    exit;
}
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
require_once $root . '/config.php';
$GLOBALS['config_settings_enc_key'] = $config_settings_enc_key;   // the server-only secret the pass cookie is keyed with
require_once $root . '/includes/security_policy.php';
[$p1] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root]);
$r = itrtHttp("http://127.0.0.1:$p1/?logout&csrf_token=tok");
preg_match('/^Location: (.*)$/mi', $r['headers'], $loc);
itrtOk(!empty($loc[1]) && !str_contains($loc[1], 'S3cretKey') && !str_contains($loc[1], 'key='), 'logout redirect carries no key: ' . trim($loc[1] ?? '?'));
preg_match('/Set-Cookie: rivet_lk=([^;]+)/i', $r['headers'], $ck);
itrtOk(!empty($ck[1]) && stripos($r['headers'], 'rivet_lk') !== false && preg_match('/rivet_lk=[^\n]*HttpOnly/i', $r['headers']) === 1, 'a short-lived HttpOnly pass cookie is set');
itrtOk(!empty($ck[1]) && !str_contains(urldecode($ck[1]), 'S3cretKey'), 'the cookie does not contain the key');
$old = hash_hmac('sha256', 'rivetit-login-key-pass:' . explode('.', urldecode($ck[1]))[0], 'S3cretKey');
itrtOk(!str_contains(urldecode($ck[1]), $old), 'IT-RT2-AUTH-8: the MAC is not keyed with the login key (the low-entropy key cannot be brute-forced offline from the cookie)');
// IT-RT2-AUTH-8: CSRF on sign-out, and the pass only for a session that presented the key
$bare = itrtHttp("http://127.0.0.1:$p1/?logout");
itrtOk($bare['code'] === 200 && str_contains($bare['body'], 'name=csrf_token') && !preg_match('/^Location:/mi', $bare['headers']) && stripos($bare['headers'], 'rivet_lk') === false, 'a bare GET ?logout (no token) signs nobody out: it shows a one-button confirmation');
$bad = itrtHttp("http://127.0.0.1:$p1/?logout&csrf_token=nope");
itrtOk($bad['code'] === 200 && !preg_match('/^Location:/mi', $bad['headers']), 'a wrong token does not sign out either');
$post = itrtHttp("http://127.0.0.1:$p1/", 'POST', http_build_query(['logout' => 1, 'csrf_token' => 'tok']));
itrtOk($post['code'] === 302 && stripos($post['headers'], 'rivet_lk') !== false, 'POST logout with the token signs out');
$nopass = itrtHttp("http://127.0.0.1:$p1/?logout&csrf_token=tok&lkp=0");
itrtOk($nopass['code'] === 302 && stripos($nopass['headers'], 'rivet_lk') === false, 'a session that never presented the key (remember-me, a login that did not need it) gets no pass cookie');
mysqli_query($m, "UPDATE settings SET config_login_key_required = 1, config_login_key_secret = 'S3cretKey' WHERE company_id = 1");
[$p2] = itrtStartServer('', [], $root);
$page = fn(array $h, string $q = '') => itrtHttp("http://127.0.0.1:$p2/login.php$q", 'GET', null, $h)['body'];
itrtOk(str_contains($page([]), 'Department Email'), 'control: no key, no cookie -> the department form only');
itrtOk(str_contains($page(['Cookie: rivet_lk=' . urlencode(secLoginKeyPassValue('S3cretKey'))]), 'placeholder="Email"'), 'a valid pass cookie unlocks the sign-in form without ?key=');
itrtOk(str_contains($page(['Cookie: rivet_lk=' . urlencode(secLoginKeyPassValue('WrongKey'))]), 'Department Email'), 'a cookie made with another key does not');
itrtOk(str_contains($page(['Cookie: rivet_lk=' . urlencode(secLoginKeyPassValue('S3cretKey', time() - 5))]), 'Department Email'), 'an expired cookie does not');
itrtOk(str_contains($page([], '?key=S3cretKey'), 'placeholder="Email"'), '?key= still works');
$hdr = itrtHttp("http://127.0.0.1:$p2/login.php", 'GET', null, ['Cookie: rivet_lk=' . urlencode(secLoginKeyPassValue('S3cretKey'))])['headers'];
itrtOk(stripos($hdr, 'Set-Cookie: rivet_lk') === false, 'IT-RT2-AUTH-8: login.php no longer re-issues (slides) the pass');
itrtOk(!secLoginKeyPassValid('S3cretKey', secLoginKeyPassValue('S3cretKey', time() + 86400)), 'a pass with a far-future expiry is refused (fixed lifetime)');
// IT-RT2: passkey sign-in works on the post-sign-out page (no ?key= in the URL, only the pass cookie)
$pk = fn(array $h) => itrtHttp("http://127.0.0.1:$p2/passkey_auth_begin.php", 'POST', '', $h);
itrtOk($pk([])['code'] === 403, 'passkey begin without the key or a pass is refused');
itrtOk($pk(['Cookie: rivet_lk=' . urlencode(secLoginKeyPassValue('S3cretKey'))])['code'] === 200, 'passkey begin with the pass cookie is accepted (the passkey button works after sign-out)');
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_login_key_secret = NULL WHERE company_id = 1");
itrtDone();
