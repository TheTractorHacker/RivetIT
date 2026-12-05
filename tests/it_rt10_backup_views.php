<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT10 (admin/post/backup.php): view order must not read an ORDER BY alias or a WITH-clause name as another view. No database.
 * BEFORE: RIVETIT_RT10_OLD_BACKUP=<path of the base admin/post/backup.php> runs the same probes against the old function.
 */
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$srcFile = getenv('RIVETIT_RT10_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php');
$src = (string) file_get_contents($srcFile);
preg_match('/function backup_view_sql_skeleton\(.*?\n}\n/s', $src, $m2) && eval($m2[0]);
preg_match('/function backup_rename_extract_trim_from\(.*?\n}\n/s', $src, $m3) && eval($m3[0]);   // IT-RT14 (absent in older sources)
preg_match('/function backup_order_views\(.*?\n}\n/s', $src, $mm) || exit("FAIL backup_order_views not found\n");
eval($mm[0]);
$pos = static fn (array $o, string $v): int => (int) array_search($v, $o, true);

// case 1 of the review: a UNION view whose ORDER BY alias equals another view's name; that view really reads the first one
$o = backup_order_views([
    'u_alpha' => 'CREATE VIEW `u_alpha` AS select `zz_t`.`id` AS `u_beta` from `zz_t` union select `zz_t`.`a` AS `a` from `zz_t` order by 1,`u_beta`',
    'u_beta' => 'CREATE VIEW `u_beta` AS select `u_alpha`.`u_beta` AS `x` from `u_alpha`',
]);
$ok($pos($o, 'u_alpha') < $pos($o, 'u_beta'), 'ORDER BY ,`u_beta` is an alias, not a table: u_alpha is written before u_beta (' . implode(',', $o) . ')');
// the reverse listing order gives the same answer
$o = backup_order_views([
    'u_beta' => 'CREATE VIEW `u_beta` AS select `u_alpha`.`u_beta` AS `x` from `u_alpha`',
    'u_alpha' => 'CREATE VIEW `u_alpha` AS select `zz_t`.`id` AS `u_beta` from `zz_t` union select `zz_t`.`a` AS `a` from `zz_t` order by 1,`u_beta`',
]);
$ok($pos($o, 'u_alpha') < $pos($o, 'u_beta'), 'same with the views listed the other way round');
// case 2: a CTE named like a view
$o = backup_order_views([
    'c_alpha' => 'CREATE VIEW `c_alpha` AS with `c_gamma` as (select `zz_t`.`id` AS `id` from `zz_t`) select `c_gamma`.`id` AS `id` from `c_gamma`',
    'c_gamma' => 'CREATE VIEW `c_gamma` AS select `c_alpha`.`id` AS `id` from `c_alpha`',
]);
$ok($pos($o, 'c_alpha') < $pos($o, 'c_gamma'), 'a WITH-clause name equal to a view is not that view (' . implode(',', $o) . ')');
$o = backup_order_views([
    'c2_alpha' => 'CREATE VIEW `c2_alpha` AS with recursive `n` (`i`) as (select 1 union all select `n`.`i` + 1 from `n`), `c2_gamma` as (select 2 AS `k`) select `n`.`i` AS `i` from `n` join `c2_gamma`',
    'c2_gamma' => 'CREATE VIEW `c2_gamma` AS select `c2_alpha`.`i` AS `i` from `c2_alpha`',
]);
$ok($pos($o, 'c2_alpha') < $pos($o, 'c2_gamma'), 'WITH RECURSIVE with a column list and a second CTE');
// real dependencies still order
$o = backup_order_views(['z' => 'CREATE VIEW `z` AS select 1 AS `id` from (`q` join `a`)', 'a' => 'CREATE VIEW `a` AS select 1 AS `id`', 'q' => 'CREATE VIEW `q` AS select 1 AS `id`']);
$ok($pos($o, 'a') < $pos($o, 'z') && $pos($o, 'q') < $pos($o, 'z'), 'a real join of two views still orders both first');
$o = backup_order_views(['v2' => 'CREATE VIEW `v2` AS select 1 AS `x` from `v1`', 'v1' => 'CREATE VIEW `v1` AS select 1 AS `x` from `t`']);
$ok($pos($o, 'v1') < $pos($o, 'v2'), 'a plain FROM dependency still orders');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
