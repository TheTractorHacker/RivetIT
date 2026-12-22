<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../deploy/lib/sql_restore.php';   // used by the dump functions eval'd below
/*
 * IT-RT14 (admin/post/backup.php), BEFORE: RIVETIT_RT14_OLD_BACKUP=<02be8df52 backup.php>.
 *  part 1 (pure, no database): prune_backups() counts only restorable zips toward retention (a "<zip>.unrestorable" marker), recent refused zips are kept for inspection
 *  part 2 (needs DSC_SOCK under /tmp, DSC_DB containing 'scratch', DSC_USER, DSC_PASS; run by it_rt14_backup_dump.sh): the in-app dump round-trips a table AND a column whose
 *         name holds a backtick (the INSERT column list doubled nothing before), and backup_dump_restorable() gets the server's schemas and the own schema's name
 */
define('APP_NAME', 'RivetIT');
$srcFile = getenv('RIVETIT_RT14_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php');
$src = (string) file_get_contents($srcFile);
$root = dirname(__DIR__);
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
preg_match('/function prune_backups\(.*?\n}\n/s', $src, $pm) || exit("FAIL prune_backups not found\n");
eval($pm[0]);
$d = sys_get_temp_dir() . '/rt14prune_' . bin2hex(random_bytes(4)); mkdir($d, 0700);
register_shutdown_function(static function () use ($d): void { foreach (glob($d . '/*') ?: [] as $f) { @unlink($f); } @rmdir($d); });
// 6 zips, newest first: n6 n5 n4 are refused (marker), n3 n2 n1 are good; retain 2
$t = time() - 1000;
foreach (['n1', 'n2', 'n3', 'n4', 'n5', 'n6'] as $i => $n) {
    $f = "$d/itflow_2026010100000{$i}_auto.zip"; file_put_contents($f, 'x'); touch($f, $t + $i * 10);
    if ($i >= 3) { touch($f . '.unrestorable'); }
}
prune_backups($d, 2);
$left = array_map('basename', glob($d . '/itflow_*.zip') ?: []); sort($left);
$ok($left === ['itflow_20260101000001_auto.zip', 'itflow_20260101000002_auto.zip', 'itflow_20260101000005_auto.zip'],
    'retain 2: the two newest RESTORABLE zips survive three newer refused ones, only the newest refused one is kept (IT-RT16: at most half the retention count, at least one) (' . implode(',', array_map(fn ($x) => substr($x, 14, 8), $left)) . ')');
$ok(!is_file("$d/itflow_20260101000003_auto.zip.unrestorable") || is_file("$d/itflow_20260101000003_auto.zip"), 'no orphan marker next to a deleted zip');
$ok(count(glob($d . '/*.unrestorable') ?: []) === count(array_filter($left, fn ($x) => is_file("$d/$x.unrestorable"))), 'markers exist only for kept zips');
$sock = (string) getenv('DSC_SOCK'); $db = (string) getenv('DSC_DB'); $u = (string) getenv('DSC_USER'); $pw = (string) getenv('DSC_PASS');
if ($sock === '' || !str_starts_with($sock, '/tmp/') || !str_contains($db, 'scratch')) { echo "SKIP: part 2 skipped (no private scratch server)\n"; echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1); }
$a = strpos($src, 'function fwrite_ln('); $b = strpos($src, 'function zip_uploads(');
eval(substr($src, $a, $b - $a));
preg_match('/function backup_dump_restorable\(.*?\n}\n/s', $src, $rm) || exit("FAIL backup_dump_restorable not found\n");
eval(str_replace("dirname(__DIR__, 2)", var_export($root, true), $rm[0]));
mysqli_report(MYSQLI_REPORT_OFF);
$m = new mysqli('localhost', $u, $pw, $db, 0, $sock); $m->set_charset('utf8mb4');
$m->query('DROP TABLE IF EXISTS `we``ird`');
$m->query("CREATE TABLE `we``ird` (`id` int PRIMARY KEY, `c``ol` varchar(20))");
if ($m->error) { echo 'create: ' . $m->error . "\n"; exit(2); }
$m->query("INSERT INTO `we``ird` VALUES (1, 'a'), (2, 'b')");
$out = sys_get_temp_dir() . '/rt14_bt_' . bin2hex(random_bytes(3)) . '.sql'; register_shutdown_function(static function () use ($out): void { @unlink($out); });
dump_database_streaming($m, $out);
$sql = (string) file_get_contents($out);
$ok(str_contains($sql, 'INSERT INTO `we``ird` (`id`, `c``ol`) VALUES'), 'the INSERT doubles the backtick in the table and the column name');
$ok(backup_dump_restorable($m, $out) === null, 'backup_dump_restorable() passes the dump (own schema + server schemas handed to the checker)');
$m->query('DROP TABLE `we``ird`');
$rc = 0; $o = [];
// IT-RT15: restore a copy without DEFINER clauses: the shipped views carry the DEFINER of whoever loaded db.sql, which need not be DSC_USER
$out2 = $out . '.nodef'; register_shutdown_function(static function () use ($out2): void { @unlink($out2); });
file_put_contents($out2, preg_replace('/DEFINER\s*=\s*(`[^`]*`|\'[^\']*\'|\w+)@(`[^`]*`|\'[^\']*\'|[\w%.]+)/', '', $sql));
exec('mariadb -S ' . escapeshellarg($sock) . ' -u' . escapeshellarg($u) . ' -p' . escapeshellarg($pw) . ' ' . escapeshellarg($db) . ' < ' . escapeshellarg($out2) . ' 2>&1', $o, $rc);
$n = $m->query('SELECT COUNT(*) FROM `we``ird`') ? (int) $m->query('SELECT COUNT(*) FROM `we``ird`')->fetch_row()[0] : -1;
$ok($rc === 0 && $n === 2, "the dump restores on the server (rc=$rc rows=$n " . substr(implode(' ', $o), 0, 120) . ')');
$m->query('DROP TABLE IF EXISTS `we``ird`');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
