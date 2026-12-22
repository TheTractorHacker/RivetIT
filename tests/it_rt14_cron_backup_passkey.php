<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT14 lane C.
 *  K  the scheduled auto-backup treats a dump the restore tools would refuse: an error + a "would be refused" notice, never "Auto-backup saved"
 *  P  passkey_auth_complete.php new-device notice: RAW recipient name is stored as typed (recipient_name_raw), the from-name is not un-escaped, and an OAuth-provider mailbox sends too
 * Scratch DB (config.php must say 'scratch'). RT14_BASE_ROOT=<older checkout> runs the same checks against it for the BEFORE. */
define('FROM_API', 1);
$root = getenv('RT14_BASE_ROOT') ?: dirname(__DIR__);
$cfgRoot = dirname(__DIR__);
if (!is_file("$cfgRoot/config.php") || !str_contains((string) file_get_contents("$cfgRoot/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }

// K: the inline auto-backup block (source level: cron.php is a script) - the 'restorable' branch sits between build_backup and the notice
// The block lives in the runner both cron scripts share; a BEFORE checkout has it inline in cron.php.
$shared = is_file($root . '/includes/auto_backup.php');
$cron = (string) file_get_contents($root . ($shared ? '/includes/auto_backup.php' : '/cron/cron.php'));
$a = strpos($cron, "build_backup(\$mysqli, 'auto', \$backup_dir)"); $b = $shared ? strlen($cron) : strpos($cron, "cronSectionFailed('auto-backup'");
$blk = ($a !== false && $b !== false) ? substr($cron, $a, $b - $a) : '';
itrtOk($blk !== '', 'K0: the inline auto-backup block was found');
itrtOk(str_contains($blk, "empty(\$result['restorable'])") && str_contains($blk, 'would be refused when you restore it'), "K1: a restorable=false result is announced as 'written, but its dump would be refused'");
$pos = strpos($blk, 'Auto-backup saved'); $posChk = strpos($blk, "empty(\$result['restorable'])");
itrtOk($pos !== false && $posChk !== false && $posChk < $pos && preg_match("/else \{\s*logApp\('Backup', 'info', \"Auto-backup completed[^\n]*\n\s*appNotify\('Backup', \"Auto-backup saved/", $blk) === 1, "K2: 'Auto-backup completed/saved' is only in the restorable branch");
itrtOk(str_contains($blk, "logApp('Backup', 'error', \"Auto-backup {\$result['name']} would be refused"), 'K3: an error is logged for the refused dump');
// behavioural: run the block with stubs for both outcomes
$run = function (bool $restorable) use ($blk): array {
    $log = []; $notes = [];
    $logApp = function (...$x) use (&$log) { $log[] = implode('|', array_map('strval', $x)); };
    $appNotify = function (...$x) use (&$notes) { $notes[] = (string) $x[1]; };
    $a = strpos($blk, 'if ($result !== null) {'); $e = strpos($blk, "\n        }\n", (int) strpos($blk, 'auto-backup built'));
    $code = substr($blk, $a, $e - $a + strlen("\n        }\n"));
    $code = str_replace(['logApp(', 'appNotify(', 'prune_backups('], ['$logApp(', '$appNotify(', '$pruneStub('], $code);
    $code = str_replace(['backup_upload_to_s3(', '\\ITFlow\\Recovery\\RecoveryAlerts::clear($mysqli, \'backup.refused\');'], ['$uploadStub(', ''], $code);
    $code = str_replace('\\ITFlow\\Recovery\\OffsiteStatus::offText(', '$offStub(', $code);
    $uploadStub = fn () => null; $offStub = fn () => 'off-site copy is off'; $caller = 'cron';
    $result = ['name' => 'itflow_x.zip', 'path' => '/nonexistent/itflow_x.zip', 'restorable' => $restorable, 'restorable_reason' => 'line 9: CONVERT_TZ'];
    $pruneStub = function () {}; $backup_dir = '/nonexistent'; $config_backup_retain_count = 3;
    ob_start();
    try { eval($code); } catch (\Throwable $e) { $log[] = 'EVAL-ERROR ' . $e->getMessage(); }
    $out = ob_get_clean();
    return [$log, $notes, $out];
};
[$l, $n, $o] = $run(false);
itrtOk($l !== [] && !str_contains(implode(' ', $n), 'Auto-backup saved') && str_contains(implode(' ', $n), 'would be refused') && str_contains($l[0], 'error') && str_contains($o, 'WOULD BE REFUSED'), 'K4: refused dump -> error log + "would be refused" notice + marked heartbeat (' . substr(implode(' / ', array_merge($l, $n)), 0, 140) . ')');
[$l, $n, $o] = $run(true);
itrtOk(str_contains(implode(' ', $n), 'Auto-backup saved') && !str_contains($o, 'REFUSED') && !str_contains(implode(' ', $l), 'EVAL-ERROR'), 'K5: a restorable dump still says "Auto-backup saved" (' . substr(implode(' / ', array_merge($l, $n)), 0, 100) . ')');

// P: the passkey notice, the real literal and the real mail queue
$m = itrtDb(); $GLOBALS['mysqli'] = $m; $mysqli = $m;
require_once $cfgRoot . '/vendor/autoload.php';
require_once $cfgRoot . '/functions.php';
$pk = (string) file_get_contents($root . '/passkey_auth_complete.php');
preg_match('/\$data = \[\[.*?\n        \]\];/s', $pk, $mm);
itrtOk(($mm[0] ?? '') !== '', 'P0: the notice literal was found');
itrtOk(preg_match('/if \(\$ip_prev === 0 && \$ua_prev === 0 && \(!empty\(\$config_smtp_host\) \|\| !empty\(\$config_smtp_provider\)\)\)/', $pk) === 1, 'P1: an OAuth-provider mailbox (host empty) gets the new-device notice too');
mysqli_query($m, "DELETE FROM email_queue WHERE email_recipient = 'rt14pk@r14c.test'");
$userRow = ['user_name' => "DOMAIN\\nina O'Neil", 'user_email' => 'rt14pk@r14c.test'];
$config_mail_from_email = 'from@r14c.test'; $config_mail_from_name = "Ops\\rack 'Desk";
$rawName = $userRow['user_name']; $rawUa = 'UA'; $_SERVER['HTTP_USER_AGENT'] = 'UA'; $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
eval($mm[0]);
addToMailQueue($data);
$row = mysqli_fetch_assoc(mysqli_query($m, "SELECT email_recipient_name, email_from_name, email_content FROM email_queue WHERE email_recipient = 'rt14pk@r14c.test' ORDER BY email_id DESC LIMIT 1")) ?: [];
itrtOk(($row['email_recipient_name'] ?? '') === "DOMAIN\\nina O'Neil", 'P2: the recipient name is stored as typed (got ' . json_encode($row['email_recipient_name'] ?? null) . ')');
itrtOk(($row['email_from_name'] ?? '') === "Ops\\rack 'Desk", 'P3: the sender name is stored as configured (got ' . json_encode($row['email_from_name'] ?? null) . ')');
itrtOk(str_contains((string) ($row['email_content'] ?? ''), 'DOMAIN\nina O&#039;Neil'), 'P4: the body shows the name escaped once');
mysqli_query($m, "DELETE FROM email_queue WHERE email_recipient = 'rt14pk@r14c.test'");
itrtDone();
