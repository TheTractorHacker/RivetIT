<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT16: prune_backups() keeps at most max(1, retain/2) refused zips (a run of refused backups held up to 2x the retention); backup_delete removes the marker.
 * BEFORE: RIVETIT_RT16_OLD_BACKUP=<0b52d29a0 backup.php>. Pure PHP, no database. */
define('APP_NAME', 'RivetIT');
$srcFile = getenv('RIVETIT_RT16_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php');
$src = (string) file_get_contents($srcFile);
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
preg_match('/function prune_backups\(.*?\n}\n/s', $src, $pm) || exit("FAIL prune_backups not found\n");
eval($pm[0]);
$d = sys_get_temp_dir() . '/rt16prune_' . bin2hex(random_bytes(4)); mkdir($d, 0700);
register_shutdown_function(static function () use ($d): void { foreach (glob($d . '/*') ?: [] as $f) { @unlink($f); } @rmdir($d); });
$t = time() - 1000;
for ($i = 0; $i < 10; $i++) { $f = "$d/itflow_2026010100000{$i}_auto.zip"; file_put_contents($f, 'x'); touch($f, $t + $i * 10); if ($i >= 2) { touch($f . '.unrestorable'); } }
prune_backups($d, 4);   // 8 newest are refused, 2 restorable
$refused = count(glob($d . '/itflow_*.zip.unrestorable') ?: []);
$ok($refused <= 2, "retain 4 with a run of refused zips keeps at most 2 refused zips (kept $refused; before: 4)");
$ok(count(glob($d . '/itflow_*.zip') ?: []) >= 2 && is_file("$d/itflow_20260101000000_auto.zip") && is_file("$d/itflow_20260101000001_auto.zip"), 'both restorable zips survive');
$ok(preg_match('/backup_delete.*?@unlink\(\$path\);\s*@unlink\(\$path \. \'\.unrestorable\'\)/s', $src) === 1, 'backup_delete removes the marker with the zip');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
