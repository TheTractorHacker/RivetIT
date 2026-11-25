<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT13 (admin/post/backup.php): EXTRACT(... FROM col) / TRIM(... FROM col) are not table references in the view dependency order. No database. BEFORE: RIVETIT_RT13_OLD_BACKUP=<23cd440bc backup.php>. */
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$src = (string) file_get_contents(getenv('RIVETIT_RT13_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php'));
preg_match('/function backup_view_sql_skeleton\(.*?\n}\n/s', $src, $m2) && eval($m2[0]);
preg_match('/function backup_rename_extract_trim_from\(.*?\n}\n/s', $src, $m3) && eval($m3[0]);   // IT-RT14 (absent in older sources)
preg_match('/function backup_order_views\(.*?\n}\n/s', $src, $mm) || exit("FAIL backup_order_views not found\n");
eval($mm[0]);
$pos = static fn (array $o, string $v): int => (int) array_search($v, $o, true);
// a_v has a COLUMN named b_v inside EXTRACT (a false edge a_v -> b_v before); b_v really reads FROM a_v
foreach (['extract(year from `zz_t`.`b_v`)', 'extract(year from `b_v`)', "trim(both ' ' from `zz_t`.`b_v`)", "trim(leading concat(`a`,'x') from `zz_t`.`b_v`)", 'trim(`zz_t`.`b_v`)'] as $e) {
    $views = ['a_v' => "CREATE VIEW `a_v` AS select $e AS `y` from `zz_t`", 'b_v' => 'CREATE VIEW `b_v` AS select `a_v`.`y` AS `y` from `a_v`'];
    $o = backup_order_views($views);
    $ok($pos($o, 'a_v') < $pos($o, 'b_v'), "$e: a_v is created before b_v (" . implode(',', $o) . ')');
    $o = backup_order_views(array_reverse($views, true));
    $ok($pos($o, 'a_v') < $pos($o, 'b_v'), '   same with the listing reversed (' . implode(',', $o) . ')');
}
// the real FROM / JOIN dependencies are still found
$o = backup_order_views(['c_v' => 'CREATE VIEW `c_v` AS select extract(year from `d_v`.`z`) AS `y` from `d_v`', 'd_v' => 'CREATE VIEW `d_v` AS select 1 AS `z` from `zz_t`']);
$ok($pos($o, 'd_v') < $pos($o, 'c_v'), 'a real FROM dependency next to an EXTRACT is kept (' . implode(',', $o) . ')');
$o = backup_order_views(['e_v' => 'CREATE VIEW `e_v` AS select 1 AS `z` from `zz_t` join `f_v`', 'f_v' => 'CREATE VIEW `f_v` AS select 1 AS `z` from `zz_t`']);
$ok($pos($o, 'f_v') < $pos($o, 'e_v'), 'a real JOIN dependency is kept (' . implode(',', $o) . ')');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
