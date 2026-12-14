<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT13 lane A: portal password reset with Redis down and the local counter unable to count (store full): the DATABASE-counted per-account ceiling still holds: an account whose
 * reset token was stamped less than 2 minutes ago gets no second mail / token replacement. Real client/login_reset.php, scratch DB. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC', config_proxy_hops = 1, config_smtp_host = 'smtp.r13.test', config_client_portal_enable = 1 WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'owner@r13reset.test'");
mysqli_query($m, "INSERT INTO users SET user_name='R13 Owner', user_email='owner@r13reset.test', user_type=2, user_status=1, user_auth_method='local', user_password='x'");
$uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO contacts SET contact_name='R13 Owner', contact_email='owner@r13reset.test', contact_user_id=$uid, contact_client_id=0");
$cid = (int) mysqli_insert_id($m);
[$web] = itrtStartServer('', ['RIVETIT_REDIS_PORT' => '1', 'RIVETIT_RL_LOCAL_DIR' => $base], $root);
$post = fn(string $ip) => itrtHttp("http://127.0.0.1:$web/client/login_reset.php", 'POST', http_build_query(['password_reset_email_request' => 1, 'email' => 'owner@r13reset.test']), ["X-Forwarded-For: $ip"]);
$tok = fn() => (string) mysqli_fetch_row(mysqli_query($m, "SELECT COALESCE(user_password_reset_token,'') FROM users WHERE user_id = $uid"))[0];
$post('203.0.113.31'); sleep(1);
$t1 = $tok();
itrtOk($t1 !== '', 'A1: the first request stamps a reset token');
// a different source (fresh slice) asks again at once: the database ceiling refuses to replace the token / mail again
$post('198.51.100.32'); sleep(1);
itrtOk($tok() === $t1, 'A2: a second request within 2 minutes (another source) does not replace the token (the DB ceiling)');
mysqli_query($m, "UPDATE users SET user_password_reset_token_expire = NOW() + INTERVAL 50 MINUTE WHERE user_id = $uid");
$post('192.0.2.33'); sleep(1);
itrtOk($tok() !== $t1, 'A3: after the 2 minutes the next request is served again');
$src = (string) file_get_contents($root . '/client/login_reset.php');
itrtOk(str_contains($src, 'reset_just_sent'), 'A4 (static): the ceiling reads the token expiry the last mail stamped');
mysqli_query($m, "DELETE FROM contacts WHERE contact_id = $cid"); mysqli_query($m, "DELETE FROM users WHERE user_id = $uid");
itrtDone();
