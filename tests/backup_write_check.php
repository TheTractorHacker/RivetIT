<?php
/*
 * A backup that cannot be written (full disk) fails instead of leaving a cut dump that counts as good: no file, older backups kept, the run
 * recorded as failed. SCRATCH database; config.php must point at it.
 */
require_once __DIR__ . '/support/test_bootstrap.php';
if (getenv('RIVETIT_TEST_DB') !== '1' || !preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "scratch DB only\n"); exit(2); }
$root = dirname(__DIR__);
define('FROM_POST_HANDLER', true);
chdir("$root/admin");
require "$root/config.php";
require "$root/functions.php";
require "$root/vendor/autoload.php";
require "$root/admin/post/backup.php";
$fail = 0; $ok = function (bool $c, string $n) use (&$fail) { echo ($c ? 'PASS  ' : 'FAIL  ') . $n . "\n"; $fail += $c ? 0 : 1; };

$good = tempnam(sys_get_temp_dir(), 'dumpok_');
dump_database_streaming($mysqli, $good);
$ok(str_ends_with(rtrim((string) file_get_contents($good)), 'COMMIT;'), 'a writable file gets the whole dump');
unlink($good);
$threw = '';
try { @dump_database_streaming($mysqli, '/dev/full'); } catch (BackupWriteFailed $e) { $threw = $e->getMessage(); }
$ok(str_contains($threw, 'could not be written'), 'a file that takes no more bytes fails the dump, with the reason');
$mysqli->query('COMMIT');

$tmp = sys_get_temp_dir() . '/bk-' . bin2hex(random_bytes(4)); mkdir("$tmp/out", 0700, true);
$ok(backup_space_problem(1000, 1000, $tmp, "$tmp/out", fn () => 1e12) === '', 'plenty of room: no objection');
$ok(str_contains(backup_space_problem(500000000, 500000000, $tmp, "$tmp/out", fn () => 100.0), 'Not enough free disk space'), 'too little room is refused');
$ok(backup_space_problem(1000, 1000, $tmp, "$tmp/out", fn () => false) === '', 'a server that will not say how much is free is not refused');

$mk = function (string $file, string $sql) use ($tmp): string { $z = new ZipArchive(); $z->open("$tmp/$file", ZipArchive::CREATE); $z->addFromString('db.sql', $sql); $z->addFromString('version.txt', 'v'); $z->close(); return "$tmp/$file"; };
$whole = "SET AUTOCOMMIT = 0;\n" . str_repeat("INSERT INTO `t` VALUES (1);\n", 20000) . "COMMIT;\n";
$ok(backup_zip_problem($mk('a.zip', $whole)) === '', 'a whole zip passes');
$ok(str_contains(backup_zip_problem($mk('b.zip', substr($whole, 0, -40))), 'end line'), 'a dump without its end line does not');
$ok(str_contains(backup_zip_problem("$tmp/a.zip", ['db.sql', 'uploads.zip']), 'lacks uploads.zip'), 'nor a zip that lacks a file');
$cut = $mk('c.zip', $whole); file_put_contents($cut, substr((string) file_get_contents($cut), 0, (int) (filesize($cut) / 2)));
$ok(backup_zip_problem($cut) !== '', 'nor a cut zip');

// the estimate leaves out the tables whose rows are not dumped
$size = fn (string $where) => (int) $mysqli->query("SELECT COALESCE(SUM(data_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE() $where")->fetch_row()[0];
[$dbBytes] = backup_source_bytes($mysqli, "$tmp/out");
$ok($dbBytes === $size("AND table_name <> 'device_metric_samples'") && $size("AND table_name = 'device_metric_samples'") > 0 && $dbBytes < $size(''), 'raw telemetry is not counted');

$old = "$tmp/out/.itflow_20200102030405_auto.partial"; $fresh = "$tmp/out/.itflow_20200102030406_manual.partial"; $other = "$tmp/out/.other.partial";
foreach ([$old, $fresh, $other] as $f) { file_put_contents($f, 'x'); } touch($old, time() - 2 * 86400); touch($other, time() - 2 * 86400);
backup_remove_stale_partials("$tmp/out");
$ok(!file_exists($old) && file_exists($fresh) && file_exists($other), 'a partial file a killed run left is removed; a running one and other files are not');
unlink($fresh); unlink($other);

$GLOBALS['config_backup_passphrase'] = 'pass-for-the-test-1234';
if (empty($GLOBALS['config_settings_enc_key'])) { $GLOBALS['config_settings_enc_key'] = bin2hex(random_bytes(16)); }
file_put_contents("$tmp/out/itflow_20200101000000_auto.zip", 'an older good backup');
$GLOBALS['backup_free_space'] = fn () => 10.0;
$threw = '';
try { build_backup($mysqli, 'manual', "$tmp/out"); } catch (BackupWriteFailed $e) { $threw = $e->getMessage(); }
$left = array_values(array_diff(scandir("$tmp/out"), ['.', '..']));
$ok(str_contains($threw, 'Not enough free disk space') && $left === ['itflow_20200101000000_auto.zip'], 'refused for space: nothing new on disk, the older backup untouched');
$run = $mysqli->query('SELECT run_ok, run_error FROM backup_runs ORDER BY run_id DESC LIMIT 1')->fetch_assoc();
$ok($run && (int) $run['run_ok'] === 0 && str_contains((string) $run['run_error'], 'Not enough free disk space'), 'the run is recorded as failed, with the reason');
unset($GLOBALS['backup_free_space']);
$r = build_backup($mysqli, 'manual', "$tmp/out");
$ok(is_file($r['path']) && (glob("$tmp/out/.*.partial*") ?: []) === [] && backup_zip_problem($r['path']) === '', 'with room, the backup is made under its final name and no partial file stays');
// the cron jobs build without CURRENT_DATABASE_VERSION: version.txt takes the version from the settings table
$want = (string) $mysqli->query('SELECT config_current_database_version FROM settings WHERE company_id = 1')->fetch_row()[0];
$z = new ZipArchive(); $z->open($r['path']); $z->setPassword($GLOBALS['config_backup_passphrase']);
$ok($want !== '' && !defined('CURRENT_DATABASE_VERSION') && str_contains((string) $z->getFromName('version.txt'), "DB Version: $want\n"), 'version.txt names the database version without the constant');
$z->close();
shell_exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
