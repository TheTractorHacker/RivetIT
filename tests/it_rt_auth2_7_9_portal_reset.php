<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT-IT-AUTH-2 / -7 / -9 on the REAL client/login_reset.php (php -S, 12 workers, scratch DB; needs config.php pointing at it):
 *  2: a reset link is single-use under parallel POSTs and expires after an hour;
 *  7: the token write / log / mail-queue work happens after the answer (same answer for known and unknown addresses);
 *  9: the page does not adopt a browser-chosen session id (strict mode), and the SSO entry points set strict mode before session_start. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "UPDATE settings SET config_smtp_host = 'smtp.invalid.test', config_client_portal_enable = 1 WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'pr1@example.test'"); mysqli_query($m, "DELETE FROM contacts WHERE contact_email = 'pr1@example.test'");
mysqli_query($m, "INSERT INTO clients SET client_name = 'ItrtCo'"); $cid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO users SET user_name='pr1', user_email='pr1@example.test', user_type=2, user_status=1, user_auth_method='local', user_password='" . password_hash('Old-Passw0rd-1!', PASSWORD_DEFAULT) . "'"); $uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO contacts SET contact_name='PR One', contact_email='pr1@example.test', contact_client_id=$cid, contact_user_id=$uid");
[$port] = itrtStartServer('', [], $root);   // docroot = worktree: the real page is served
$url = "http://127.0.0.1:$port/client/login_reset.php";
$tok = fn() => mysqli_fetch_assoc(mysqli_query($m, "SELECT user_password_reset_token t, user_password_reset_token_expire e, (user_password_reset_token_expire > NOW()) AS live FROM users WHERE user_id = $uid"));

// 7 + 2 (issue): request a link for a known and an unknown address
$known = itrtHttp($url, 'POST', http_build_query(['password_reset_email_request' => 1, 'email' => 'pr1@example.test']));
$unknown = itrtHttp($url, 'POST', http_build_query(['password_reset_email_request' => 1, 'email' => 'nobody-here@example.test']));
$norm = fn(string $b) => preg_replace('/\s+/', ' ', preg_replace('/name="csrf[^"]*" value="[^"]*"/', '', $b));
itrtOk($known['code'] === 200 && $unknown['code'] === 200 && $norm($known['body']) === $norm($unknown['body']), 'known and unknown addresses get the same page (HTTP ' . $known['code'] . '/' . $unknown['code'] . ')');
for ($i = 0, $t = null; $i < 30; $i++) { $t = $tok(); if ($t['t']) { break; } usleep(100000); }
itrtOk(!empty($t['t']) && (int) $t['live'] === 1, '7: the token is written by the deferred job');
$secs = (int) mysqli_fetch_row(mysqli_query($m, "SELECT TIMESTAMPDIFF(MINUTE, NOW(), user_password_reset_token_expire) FROM users WHERE user_id = $uid"))[0];
itrtOk($secs >= 55 && $secs <= 61, "2: the link expires in about an hour ($secs min)");
$src = (string) file_get_contents("$root/client/login_reset.php");
itrtOk(str_contains($src, 'register_shutdown_function') && str_contains($src, 'fastcgi_finish_request'), '7: the per-account work runs after the answer is finished (fastcgi_finish_request in a shutdown function)');

// 2: single use under parallel POSTs
$raw = bin2hex(random_bytes(16));
$setTok = function (string $minutes) use ($m, $uid, $raw) { mysqli_query($m, "UPDATE users SET user_password_reset_token = '" . hash('sha256', $raw) . "', user_password_reset_token_expire = NOW() + INTERVAL $minutes MINUTE WHERE user_id = $uid"); };
$setTok('30');
$reqs = [];
for ($i = 0; $i < 10; $i++) { $reqs[] = ['url' => $url, 'method' => 'POST', 'body' => http_build_query(['password_reset_set_password' => 1, 'new_password' => "New-Reset-Pass-$i-Zq!", 'email' => 'pr1@example.test', 'token' => $raw, 'client' => $cid])]; }
$res = itrtParallel($reqs);
$succ = count(array_filter($res, fn($r) => $r['code'] === 302));
itrtOk($succ === 1, "2: 10 parallel POSTs with one link change the password exactly once (got $succ)");
itrtOk($tok()['t'] === null, '2: the token is gone afterwards');
// expired link
$setTok('-5');
$r = itrtHttp($url, 'POST', http_build_query(['password_reset_set_password' => 1, 'new_password' => 'Expired-Link-Pass-9!', 'email' => 'pr1@example.test', 'token' => $raw, 'client' => $cid]));
itrtOk($r['code'] !== 302, '2: an expired link is refused on POST');
$g = itrtHttp($url . '?' . http_build_query(['token' => $raw, 'email' => 'pr1@example.test', 'client' => $cid]));
itrtOk(!str_contains($g['body'], 'name="new_password"'), '2: an expired link shows no password form');
$setTok('30');
$g = itrtHttp($url . '?' . http_build_query(['token' => $raw, 'email' => 'pr1@example.test', 'client' => $cid]));
itrtOk(str_contains($g['body'], 'name="new_password"'), '2: a live link shows the form');

// 9
$fixed = 'atk' . bin2hex(random_bytes(14));   // a fresh id each run: a session file with that id must not exist
$r = itrtHttp($url, 'GET', null, ["Cookie: PHPSESSID=$fixed"]);
preg_match('/Set-Cookie: PHPSESSID=([^;]+)/i', $r['headers'], $mm);
itrtOk(!empty($mm[1]) && $mm[1] !== $fixed, '9: a browser-chosen session id is not adopted (a new id is issued)');
foreach (['client/login_oidc.php', 'client/login_odoo.php', 'client/login_microsoft.php', 'client/login_reset.php'] as $f) {
    $s = (string) file_get_contents("$root/$f");
    $p1 = strpos($s, "ini_set('session.use_strict_mode', '1')"); $p2 = strpos($s, 'session_start()');
    itrtOk($p1 !== false && $p2 !== false && $p1 < $p2, "9: $f sets strict mode before session_start()");
}
mysqli_query($m, "DELETE FROM contacts WHERE contact_user_id=$uid"); mysqli_query($m, "DELETE FROM users WHERE user_id=$uid"); mysqli_query($m, "DELETE FROM clients WHERE client_id=$cid");
itrtDone();
