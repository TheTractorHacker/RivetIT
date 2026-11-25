<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 (admin/post/backup.php): the EXTRACT/TRIM FROM rename is a linear scan, not a recursive regex: a TRIM/EXTRACT argument of any size keeps its view dependency edges.
 * No database. BEFORE: RIVETIT_RT14_OLD_BACKUP=<02be8df52 backup.php>: the 20 KB argument cases FAIL (preg_replace returned NULL on the JIT stack limit, cast to an empty text). */
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$src = (string) file_get_contents(getenv('RIVETIT_RT14_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php'));
preg_match('/function backup_view_sql_skeleton\(.*?\n}\n/s', $src, $m2) && eval($m2[0]);
preg_match('/function backup_rename_extract_trim_from\(.*?\n}\n/s', $src, $m3) && eval($m3[0]);
preg_match('/function backup_order_views\(.*?\n}\n/s', $src, $mm) || exit("FAIL backup_order_views not found\n");
eval($mm[0]);
$pos = static fn (array $o, string $v): int => (int) array_search($v, $o, true);
foreach ([100, 1000, 3000, 20000] as $n) {
    $big = 'concat(' . implode(',', array_fill(0, $n, '`zz_t`.`a`')) . ')';
    foreach (["trim($big)", "trim(both ' ' from $big)", "extract(year from $big)"] as $e) {
        // a_v reads FROM e_v through a big TRIM/EXTRACT; "a_v" sorts before "e_v", so only a kept dependency edge puts e_v first
        $views = ['a_v' => "CREATE VIEW `a_v` AS select $e AS `y` from `e_v`", 'e_v' => 'CREATE VIEW `e_v` AS select 1 AS `a` from `zz_t`'];
        $o = backup_order_views($views);
        $ok($pos($o, 'e_v') < $pos($o, 'a_v'), substr($e, 0, 30) . "... ($n args, " . strlen($e) . ' bytes): e_v before a_v (' . implode(',', $o) . ')');
    }
}
// the keyword rename itself (only where the source has the function)
if (function_exists('backup_rename_extract_trim_from')) {
    $ok(backup_rename_extract_trim_from("select extract(year from `b`) from `v`") === 'select extract(year kw_from `b`) from `v`', 'EXTRACT FROM renamed, the table FROM kept');
    $ok(backup_rename_extract_trim_from("select trim(both ' ' from trim(`x` from `b`)) from `v`") === "select trim(both ' ' kw_from trim(`x` kw_from `b`)) from `v`", 'nested TRIM: both renamed');
    $ok(backup_rename_extract_trim_from('select `from`, trim(`from`) from `v`') === 'select `from`, trim(`from`) from `v`', 'a `from` name is not the keyword');
    $ok(backup_rename_extract_trim_from('select (select 1 from `t`) from `v`') === 'select (select 1 from `t`) from `v`', 'a sub-select FROM is untouched');
    $ok(backup_rename_extract_trim_from('select trim((select 1 from `t`)) from `v`') === 'select trim((select 1 from `t`)) from `v`', 'a sub-select FROM inside TRIM( ( ... ) ) is untouched');
}
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
