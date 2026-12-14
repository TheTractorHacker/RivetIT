<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT12 lane C: host-only mail installs (host set, provider empty) send since IT-RT11; the unsent backlog older than 48 h is cancelled (not delivered months late), a fresh
 * row and a provider install's old row are left alone; the settings page shows the install as Standard SMTP. Scratch DB, no Redis, nothing is sent. */
$root = dirname(__DIR__);
$m = itrtDb();
$cron = (string) file_get_contents($root . '/cron/mail_queue.php');
// the guarded block, taken from the cron source
if (!preg_match('/if \(empty\(\$config_smtp_provider\) && !empty\(\$config_smtp_host\)\) \{\n    (mysqli_query\(\$mysqli, "UPDATE email_queue SET [^\n]*\);)/', $cron, $mm)) { echo "FAIL  block not found\n"; exit(1); }
require_once $root . '/src/Mail/MailQueuePolicy.php';
preg_match('/^mysqli_query\(\$mysqli, "(.*)"\);$/', $mm[1], $q2);
$stmt = str_replace('" . MailQueuePolicy::PERMANENT . "', (string) \ITFlow\Mail\MailQueuePolicy::PERMANENT, $q2[1] ?? '');
mysqli_query($m, "DELETE FROM email_queue WHERE email_recipient LIKE '%@r12mq.test'");
$ins = fn(string $who, string $age) => mysqli_query($m, "INSERT INTO email_queue SET email_recipient='$who@r12mq.test', email_recipient_name='x', email_from='a@b.c', email_from_name='x', email_subject='s', email_content='b', email_status=0, email_queued_at = NOW() - INTERVAL $age");
$ins('old', '200 DAY'); $ins('mid', '47 HOUR'); $ins('new', '1 MINUTE'); $ins('edge', '49 HOUR');
$st = fn(string $w) => (int) mysqli_fetch_row(mysqli_query($m, "SELECT email_status FROM email_queue WHERE email_recipient='$w@r12mq.test'"))[0];
itrtOk(str_starts_with($stmt, 'UPDATE email_queue'), 'M0: statement extracted: ' . substr($stmt, 0, 60));
$r = mysqli_query($m, $stmt);
itrtOk($r === true && $st('old') === 2 && $st('edge') === 2 && $st('mid') === 0 && $st('new') === 0, 'M1: 200-day and 49-hour rows cancelled (status 2), 47-hour and fresh rows stay queued (' . $st('old') . $st('edge') . $st('mid') . $st('new') . ')');
itrtOk(str_contains($cron, 'if (empty($config_smtp_provider) && !empty($config_smtp_host)) {') && strpos($cron, 'older than 48 hours') < strpos($cron, 'SELECT * FROM email_queue WHERE email_status = 0'), 'M2: the cancel runs only for host-only installs and before the send query');
$ui = (string) file_get_contents($root . '/admin/settings_mail.php');
itrtOk(preg_match("/if \(empty\(\\\$config_smtp_provider\) && !empty\(\\\$config_smtp_host\)\) \{\s*\\\$config_smtp_provider = 'standard_smtp';/", $ui) === 1, 'M3: settings page treats host-only as Standard SMTP (badge, selected option)');
mysqli_query($m, "DELETE FROM email_queue WHERE email_recipient LIKE '%@r12mq.test'");
itrtDone();
