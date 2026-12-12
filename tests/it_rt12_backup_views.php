<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 (admin/post/backup.php): a CTE name that MariaDB prints UNQUOTED is not another view. No database. BEFORE: RIVETIT_RT12_OLD_BACKUP=<base backup.php>. */
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$src = (string) file_get_contents(getenv('RIVETIT_RT12_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php'));
preg_match('/function backup_view_sql_skeleton\(.*?\n}\n/s', $src, $m2) && eval($m2[0]);
preg_match('/function backup_rename_extract_trim_from\(.*?\n}\n/s', $src, $m3) && eval($m3[0]);   // IT-RT14 (absent in older sources)
preg_match('/function backup_order_views\(.*?\n}\n/s', $src, $mm) || exit("FAIL backup_order_views not found\n");
eval($mm[0]);
$pos = static fn (array $o, string $v): int => (int) array_search($v, $o, true);
// real MariaDB 11 output: "with a_u as (select 1 AS `id`)select ..." (CTE name bare); v_beta really reads FROM a_u (the real view of the same name)
$views = [
    'v_beta' => 'CREATE VIEW `v_beta` AS select `a_u`.`id` AS `id` from `a_u`',
    'a_u' => 'CREATE VIEW `a_u` AS with v_beta as (select 2 AS `id`)select `v_beta`.`id` AS `id` from `v_beta`',
];
$o = backup_order_views($views);
$ok($pos($o, 'a_u') < $pos($o, 'v_beta'), 'unquoted CTE named like a sibling view: the real dependency is kept (' . implode(',', $o) . ')');
$o = backup_order_views(array_reverse($views, true));
$ok($pos($o, 'a_u') < $pos($o, 'v_beta'), 'same with the listing reversed (' . implode(',', $o) . ')');
$o = backup_order_views(['r' => 'CREATE VIEW `r` AS with recursive c(`n`) as (select 1 union all select `n`+1 from c), d as (select 2 AS `k`) select 1 from c join d', 'd' => 'CREATE VIEW `d` AS select `r`.`n` from `r`']);
$ok($pos($o, 'r') < $pos($o, 'd'), 'bare recursive CTE list: names c and d are CTEs, d the view comes after r (' . implode(',', $o) . ')');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
