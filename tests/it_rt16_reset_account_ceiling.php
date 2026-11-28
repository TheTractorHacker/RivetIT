<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT16 lane A: the portal reset's per-account cap (3 per 15 minutes) was a counter per SOURCE with Redis down, so N addresses sent 3N mails to one account. The database now counts the mails sent
 * to the account (keyed on its stored address, so a different spelling of the e-mail does not dodge it). Real client/login_reset.php, scratch DB, Redis off. The 2-minute stamp is cleared
 * between requests so only the 15-minute cap decides. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC', config_proxy_hops = 1, config_smtp_host = 'smtp.r16.test', config_client_portal_enable = 1 WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'Owner@r16reset.test'");
mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%r16reset.test%'");
mysqli_query($m, "INSERT INTO users SET user_name='R16 Owner', user_email='Owner@r16reset.test', user_type=2, user_status=1, user_auth_method='local', user_password='x'");
$uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO contacts SET contact_name='R16 Owner', contact_email='Owner@r16reset.test', contact_user_id=$uid, contact_client_id=0");
$cid = (int) mysqli_insert_id($m);
[$web] = itrtStartServer('', ['RIVETIT_REDIS_PORT' => '1', 'RIVETIT_RL_LOCAL_DIR' => $base], $root);
$spell = ['Owner@r16reset.test', 'owner@r16reset.test', 'OWNER@R16RESET.TEST', 'owner@r16reset.test', 'Owner@r16reset.test', 'owner@r16reset.test'];
foreach ($spell as $i => $typed) {
    itrtHttp("http://127.0.0.1:$web/client/login_reset.php", 'POST', http_build_query(['password_reset_email_request' => 1, 'email' => $typed]), ['X-Forwarded-For: 198.18.16.' . (10 + $i), 'Content-Type: application/x-www-form-urlencoded']);
    usleep(700000);
    mysqli_query($m, "UPDATE users SET user_password_reset_token_expire = NULL WHERE user_id = $uid");   // only the 15-minute cap may stop the next one
}
$sent = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_description LIKE 'Sent a portal password reset e-mail for %r16reset.test.'"))[0];
itrtOk($sent === 3, "A1: six requests from six sources (three spellings of the address) send exactly THREE reset mails ($sent)");
$queued = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM email_queue WHERE email_recipient LIKE '%r16reset.test'"))[0];
itrtOk($queued === 3, "A2: and three mails are queued ($queued)");
mysqli_query($m, "DELETE FROM contacts WHERE contact_id = $cid"); mysqli_query($m, "DELETE FROM users WHERE user_id = $uid"); mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%r16reset.test%'"); mysqli_query($m, "DELETE FROM email_queue WHERE email_recipient LIKE '%r16reset.test'");
itrtDone();
