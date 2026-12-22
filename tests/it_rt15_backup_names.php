<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../deploy/lib/sql_restore.php';   // used by the dump functions eval'd below
/*
 * IT-RT15 (admin/post/backup.php, src/Recovery/BackupStatus.php). BEFORE: RIVETIT_RT15_OLD_BACKUP=<7a4c2fd03 backup.php>.
 *  pure: backup_rename_extract_trim_from() is linear when a backtick name holds "trim(" (it scanned to the end of the text for every such name);
 *  part 2 (needs DSC_SOCK under /tmp, DSC_DB containing 'scratch', DSC_USER, DSC_PASS; run by it_rt15_backup_names.sh): a view, trigger, procedure and function whose
 *  NAME holds a backtick no longer abort the in-app dump, and the dump restores; newestGoodAge() ignores an archive with an .unrestorable marker.
 */
define('APP_NAME', 'RivetIT');
$srcFile = getenv('RIVETIT_RT15_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php');
$src = (string) file_get_contents($srcFile);
$root = dirname(__DIR__);
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$a = strpos($src, 'function fwrite_ln('); $b = strpos($src, 'function zip_uploads(');
eval(substr($src, $a, $b - $a));
$mk = function (int $n): string { $names = ''; for ($i = 0; $i < $n; $i++) { $names .= "`c{$i} trim(` AS `x{$i}`, "; } return 'select ' . $names . ' trim(BOTH \' \' FROM `a`) from t'; };
$text = $mk(2000);
$r = backup_rename_extract_trim_from($text);
$ok(str_contains($r, 'kw_from') || str_contains($r, 'KW_FROM') || $r !== $text, 'the real TRIM(... FROM ...) is still renamed');
// IT-RT17: an absolute time limit cannot tell linear from quadratic at this size; compare how the time GROWS: 8x the input must cost far less than 64x the time (linear ~8x, quadratic ~64x)
$best = function (string $q): float { $b = INF; for ($k = 0; $k < 3; $k++) { $t0 = microtime(true); backup_rename_extract_trim_from($q); $b = min($b, microtime(true) - $t0); } return max($b, 0.0005); };
$t1 = $best($mk(1000)); $t8 = $best($mk(8000));
$ok($t8 / $t1 < 24.0, 'backtick names holding "trim(" are skipped in linear time: 1000 names ' . round($t1, 4) . 's, 8000 names ' . round($t8, 4) . 's (ratio ' . round($t8 / $t1, 1) . ', limit 24)');
$sock = (string) getenv('DSC_SOCK'); $db = (string) getenv('DSC_DB'); $u = (string) getenv('DSC_USER'); $pw = (string) getenv('DSC_PASS');
if ($sock === '' || !str_starts_with($sock, '/tmp/') || !str_contains($db, 'scratch')) { echo "SKIP: part 2 skipped (no private scratch server)\n"; echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1); }
preg_match('/function backup_dump_restorable\(.*?\n}\n/s', $src, $rm) || exit("FAIL backup_dump_restorable not found\n");
eval(str_replace("dirname(__DIR__, 2)", var_export($root, true), $rm[0]));
require_once $root . '/src/Recovery/BackupStatus.php';
mysqli_report(MYSQLI_REPORT_OFF);
$m = new mysqli('localhost', $u, $pw, $db, 0, $sock); $m->set_charset('utf8mb4');
foreach (['DROP VIEW IF EXISTS `v``w`', 'DROP TRIGGER IF EXISTS `tr``g`', 'DROP PROCEDURE IF EXISTS `pr``c`', 'DROP FUNCTION IF EXISTS `fn``c`', 'DROP TABLE IF EXISTS `t15`'] as $q) { $m->query($q); }
$m->query('CREATE TABLE `t15` (`id` int PRIMARY KEY, `a` int) ENGINE=InnoDB');
$m->query('CREATE VIEW `v``w` AS SELECT `id` FROM `t15`');
$m->query('CREATE TRIGGER `tr``g` BEFORE INSERT ON `t15` FOR EACH ROW SET NEW.a = 1');
$m->query('CREATE PROCEDURE `pr``c`() SELECT 1');
$m->query('CREATE FUNCTION `fn``c`() RETURNS INT DETERMINISTIC RETURN 1');
if ($m->error) { echo 'create: ' . $m->error . "\n"; exit(2); }
$m->query('INSERT INTO `t15` (`id`) VALUES (1), (2)');
$out = sys_get_temp_dir() . '/rt15_bt_' . bin2hex(random_bytes(3)) . '.sql'; register_shutdown_function(static function () use ($out): void { @unlink($out); });
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$threw = null;
try { dump_database_streaming($m, $out); } catch (\Throwable $e) { $threw = $e->getMessage(); }
mysqli_report(MYSQLI_REPORT_OFF);
$ok($threw === null, 'the in-app dump completes with backtick names on a view, trigger, procedure and function' . ($threw !== null ? ' (' . substr($threw, 0, 100) . ')' : ''));
if ($threw !== null) { echo "FAILED: $fail\n"; exit(1); }
$sql = (string) file_get_contents($out);
$ok(str_contains($sql, 'DROP VIEW IF EXISTS `v``w`;') && str_contains($sql, 'DROP TRIGGER IF EXISTS `tr``g`;') && str_contains($sql, 'DROP PROCEDURE IF EXISTS `pr``c`;') && str_contains($sql, 'DROP FUNCTION IF EXISTS `fn``c`;'), 'every DROP doubles the backtick');
$why = backup_dump_restorable($m, $out);
$ok($why === null, 'the restore check passes the dump' . ($why !== null ? ' (' . substr($why, 0, 160) . ')' : ''));
foreach (['DROP VIEW `v``w`', 'DROP TRIGGER `tr``g`', 'DROP PROCEDURE `pr``c`', 'DROP FUNCTION `fn``c`', 'DROP TABLE `t15`'] as $q) { $m->query($q); }
$rc = 0; $o = [];
// IT-RT17: the DEFINER clauses name the account that took the dump; this restore runs as the scratch user without SUPER, so they are stripped from a COPY (as the restore drill does), which also makes the test independent of the account / run order
$out2 = $out . '.nodef'; register_shutdown_function(static function () use ($out2): void { @unlink($out2); });
file_put_contents($out2, preg_replace('/\\sDEFINER\\s*=\\s*(`(?:[^`]|``)*`|\\S+?)@(`(?:[^`]|``)*`|\\S+?)(?=\\s)/', '', $sql));
exec('mariadb -S ' . escapeshellarg($sock) . ' -u' . escapeshellarg($u) . ' -p' . escapeshellarg($pw) . ' ' . escapeshellarg($db) . ' < ' . escapeshellarg($out2) . ' 2>&1', $o, $rc);
$n = $m->query('SELECT COUNT(*) FROM `v``w`') ? (int) $m->query('SELECT COUNT(*) FROM `v``w`')->fetch_row()[0] : -1;
$ok($rc === 0 && $n === 2, "the dump restores (rc=$rc view rows=$n " . substr(implode(' ', $o), 0, 120) . ')');
foreach (['DROP VIEW IF EXISTS `v``w`', 'DROP TRIGGER IF EXISTS `tr``g`', 'DROP PROCEDURE IF EXISTS `pr``c`', 'DROP FUNCTION IF EXISTS `fn``c`', 'DROP TABLE IF EXISTS `t15`'] as $q) { $m->query($q); }
// IT-RT17: a dump that throws midway leaves the request session in the zone it had (it used to stay in UTC, inside the snapshot)
class RT17ThrowingMysqli extends mysqli { public function query(string $q, int $m = MYSQLI_STORE_RESULT): mysqli_result|bool { if (str_contains($q, 'FROM `t15`') && str_starts_with($q, 'SELECT')) { throw new RuntimeException('simulated'); } return parent::query($q, $m); } }
$m->query('CREATE TABLE `t15` (`id` int PRIMARY KEY, `a` int) ENGINE=InnoDB');
$tm = new RT17ThrowingMysqli('localhost', $u, $pw, $db, 0, $sock); $tm->set_charset('utf8mb4'); $tm->query("SET SESSION time_zone = '+05:00'");
$out3 = sys_get_temp_dir() . '/rt17_tz_' . bin2hex(random_bytes(3)) . '.sql'; register_shutdown_function(static function () use ($out3): void { @unlink($out3); });
$threw3 = false; try { dump_database_streaming($tm, $out3); } catch (\Throwable $e) { $threw3 = true; }
$tzNow = $tm->query('SELECT @@session.time_zone')->fetch_row()[0];
$ok($threw3 && $tzNow === '+05:00', 'a dump that throws midway restores the request session time zone (' . var_export($tzNow, true) . ')');
$m->query('DROP TABLE IF EXISTS `t15`');
// stale watcher: a fresh archive with a marker is not a good backup
$d = sys_get_temp_dir() . '/rt15st_' . bin2hex(random_bytes(4)); mkdir($d, 0700);
register_shutdown_function(static function () use ($d): void { foreach (glob($d . '/*') ?: [] as $f) { @unlink($f); } @rmdir($d); });
file_put_contents("$d/itflow_20260101000001_auto.zip", 'x'); touch("$d/itflow_20260101000001_auto.zip", time() - 5 * 86400);
file_put_contents("$d/itflow_20260101000002_auto.zip", 'x'); file_put_contents("$d/itflow_20260101000002_auto.zip.unrestorable", 'x');
file_put_contents("$d/backup-db-1.tar.gz.enc", 'x'); file_put_contents("$d/backup-db-1.tar.gz.enc.unrestorable", 'x');
$age = \ITFlow\Recovery\BackupStatus::newestGoodAge($m, $d);
$ok($age !== null && $age > 4 * 86400, 'newestGoodAge() skips the zip and the CLI archive marked unrestorable (age ' . var_export($age, true) . ')');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
