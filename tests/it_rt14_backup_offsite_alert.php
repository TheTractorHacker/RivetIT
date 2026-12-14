<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT14: BackupStatus::recordExternal() raises backup.offsite_failed for a failed off-site copy whatever ok is (a run whose dump the check refused is ok=0, and its off-site
 * copy can fail too). Needs DSC_SOCK under /tmp + DSC_DB containing 'scratch' (run by it_rt14_backup_offsite_alert.sh). BEFORE: RIVETIT_RT14_OLD_STATUS=<02be8df52 BackupStatus.php>.
 */
$sock = (string) getenv('DSC_SOCK'); $db = (string) getenv('DSC_DB'); $u = (string) getenv('DSC_USER'); $pw = (string) getenv('DSC_PASS');
if ($sock === '' || !str_starts_with($sock, '/tmp/') || !str_contains($db, 'scratch')) { echo "SKIP: needs the private scratch server\n"; exit(77); }
mysqli_report(MYSQLI_REPORT_OFF);
$m = new mysqli('localhost', $u, $pw, $db, 0, $sock);
$sql = (string) file_get_contents(__DIR__ . '/../db.sql');
foreach (['backup_runs', 'recovery_alerts'] as $t) {
    preg_match('/CREATE TABLE IF NOT EXISTS `' . $t . '` \(.*?\) ENGINE=[^;]*;/s', $sql, $mm) || exit("FAIL no DDL for $t\n");
    $m->query('DROP TABLE IF EXISTS `' . $t . '`');
    $m->query($mm[0]) || exit("FAIL create $t: " . $m->error . "\n");
}
$old = getenv('RIVETIT_RT14_OLD_STATUS');
require_once __DIR__ . '/../src/Recovery/RecoverySettings.php';
require_once __DIR__ . '/../src/Recovery/RecoveryAlerts.php';
require_once $old ?: (__DIR__ . '/../src/Recovery/BackupStatus.php');
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$cnt = static fn (string $k): int => (int) $m->query("SELECT COUNT(*) FROM recovery_alerts WHERE alert_key = '$k'")->fetch_row()[0];
\ITFlow\Recovery\BackupStatus::recordExternal($m, 'cli', time() - 5, ['ok' => false, 'error' => 'the backup was written, but its database dump would be refused by the restore tools: x', 'file' => 'backup-1.enc', 'offsite' => 'failed: s3 unreachable']);
$ok($cnt('backup.failed') === 1, 'the refused dump raised backup.failed');
$ok($cnt('backup.offsite_failed') === 1, 'the failed off-site copy of that run raised backup.offsite_failed');
$m->query('DELETE FROM recovery_alerts');
\ITFlow\Recovery\BackupStatus::recordExternal($m, 'cli', time() - 5, ['ok' => true, 'file' => 'backup-2.enc', 'offsite' => 'ok: copied']);
$ok($cnt('backup.offsite_failed') === 0 && $cnt('backup.failed') === 0, 'a good run with a good off-site copy raises nothing');
\ITFlow\Recovery\BackupStatus::recordExternal($m, 'cli', time() - 5, ['ok' => true, 'file' => 'backup-3.enc', 'offsite' => 'failed: x']);
$ok($cnt('backup.offsite_failed') === 1, 'a good run with a failed off-site copy still alerts (unchanged)');
$m->query('DROP TABLE backup_runs'); $m->query('DROP TABLE recovery_alerts');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
