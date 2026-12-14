<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT9 (admin/post/backup.php): view order without trusting string literals, STRAIGHT_JOIN, and the backup-time restorability check. No database.
 * BEFORE: the previous function body (RIVETIT_RT9_OLD_BACKUP=<path of the base admin/post/backup.php>) shows the wrong order for the literal and STRAIGHT_JOIN cases.
 */
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$srcFile = getenv('RIVETIT_RT9_OLD_BACKUP') ?: (__DIR__ . '/../admin/post/backup.php');
$src = (string) file_get_contents($srcFile);
$old = getenv('RIVETIT_RT9_OLD_BACKUP') !== false && getenv('RIVETIT_RT9_OLD_BACKUP') !== '';
if (preg_match('/function backup_view_sql_skeleton\(.*?\n}\n/s', $src, $m2)) { eval($m2[0]); }
preg_match('/function backup_rename_extract_trim_from\(.*?\n}\n/s', $src, $m3) && eval($m3[0]);   // IT-RT14 (absent in older sources)
preg_match('/function backup_order_views\(.*?\n}\n/s', $src, $mm) || exit("FAIL backup_order_views not found\n");
eval($mm[0]);
$pos = static fn (array $o, string $v): int => (int) array_search($v, $o, true);

// a string literal that looks like a table reference
$o = backup_order_views([
    's_alpha' => "CREATE VIEW `s_alpha` AS select ',`s_beta`' AS `lit` from `base`",
    's_beta' => 'CREATE VIEW `s_beta` AS select `s_alpha`.`lit` AS `x` from `s_alpha`',
]);
$ok($pos($o, 's_alpha') < $pos($o, 's_beta'), 'a literal ",`s_beta`" is not a dependency: s_alpha is written before s_beta (' . implode(',', $o) . ')');
$o = backup_order_views(['a_v' => "CREATE VIEW `a_v` AS select 'x from `b_v`' AS `l` from `t`", 'b_v' => 'CREATE VIEW `b_v` AS select `a_v`.`l` AS `l` from `a_v`']);
$ok($pos($o, 'a_v') < $pos($o, 'b_v'), 'a literal "from `b_v`" is not a dependency');
$o = backup_order_views(['a_v' => "CREATE VIEW `a_v` AS select 'it''s, `b_v`' AS `l` from `t`", 'b_v' => 'CREATE VIEW `b_v` AS select 1 AS `l` from `a_v`']);
$ok($pos($o, 'a_v') < $pos($o, 'b_v'), 'a doubled quote inside a literal does not end it early');
$o = backup_order_views(['a_v' => "CREATE VIEW `a_v` AS select 'a\\', `b_v`' AS `l` from `t`", 'b_v' => 'CREATE VIEW `b_v` AS select 1 AS `l` from `a_v`']);
$ok($pos($o, 'a_v') < $pos($o, 'b_v'), 'a backslash-escaped quote inside a literal does not end it early');
// STRAIGHT_JOIN is a join
$o = backup_order_views([
    'sj_top' => 'CREATE VIEW `sj_top` AS select `a`.`x` AS `x` from (`sj_base` straight_join `t` on(`sj_base`.`x` = `t`.`x`))',
    'sj_base' => 'CREATE VIEW `sj_base` AS select 1 AS `x`',
]);
$ok($pos($o, 'sj_base') < $pos($o, 'sj_top'), 'STRAIGHT_JOIN: the view it reads is written first (' . implode(',', $o) . ')');
$o = backup_order_views(['sj_top' => 'CREATE VIEW `sj_top` AS select 1 AS `x` from `t` straight_join `sj_base`', 'sj_base' => 'CREATE VIEW `sj_base` AS select 1 AS `x`']);
$ok($pos($o, 'sj_base') < $pos($o, 'sj_top'), 'STRAIGHT_JOIN on the right-hand side');
// still right
$o = backup_order_views(['z' => 'CREATE VIEW `z` AS select 1 AS `id` from (`q` join `a`)', 'a' => 'CREATE VIEW `a` AS select 1 AS `id`', 'q' => 'CREATE VIEW `q` AS select 1 AS `id`']);
$ok($pos($o, 'a') < $pos($o, 'z') && $pos($o, 'q') < $pos($o, 'z'), 'a joined FROM list (the form SHOW CREATE VIEW prints for a comma join) still orders both views first');
$o = backup_order_views(['z' => 'CREATE VIEW `z` AS select `a`.`id` AS `id` from (`db`.`a` join `b` on(`a`.`id` = `b`.`id`))', 'a' => 'CREATE VIEW `a` AS select 1 AS `id`', 'b' => 'CREATE VIEW `b` AS select 1 AS `id`']);
$ok($pos($o, 'a') < $pos($o, 'z') && $pos($o, 'b') < $pos($o, 'z'), 'db-qualified and parenthesised joins still count');
$o = backup_order_views(['v1' => 'CREATE VIEW `v1` AS select `t`.`id` AS `v2` from `t`', 'v2' => 'CREATE VIEW `v2` AS select `v1`.`v2` AS `x` from `v1`']);
$ok($pos($o, 'v1') < $pos($o, 'v2'), 'a column alias equal to a view name is still not a dependency');
// a USING column list is not a table reference
$o = backup_order_views(['j' => 'CREATE VIEW `j` AS select 1 AS `a` from `t1` join `t2` using (`a`,`u_v`)', 'u_v' => 'CREATE VIEW `u_v` AS select 1 AS `a` from `j`']);
$ok($pos($o, 'j') < $pos($o, 'u_v'), 'a name inside USING (`a`,`u_v`) is a column, not a table');
if (!$old) {
    $ok(backup_view_sql_skeleton("select 'a;b' AS x /* c `v` */ from `t` -- note `w`\n") === "select '' AS x   from `t`  \n", 'the skeleton empties literals and drops comments but keeps `names`');
    // backup_dump_restorable: needs the filter and a mysqli-like object
    if (preg_match('/function backup_dump_restorable\(.*?\n}\n/s', $src, $m3)) {
        eval(str_replace(['mysqli $mysqli', 'dirname(__DIR__, 2)'], ['$mysqli', var_export(dirname(__DIR__), true)], $m3[0]));   // a plain object stands in for the connection (only ->server_info is read)
        final class R9Srv { public string $server_info = '11.8.2-MariaDB'; }
        $dir = sys_get_temp_dir() . '/rt9bv_' . bin2hex(random_bytes(4)); mkdir($dir);
        $okf = "$dir/ok.sql"; file_put_contents($okf, "DROP TABLE IF EXISTS `t`;\nCREATE TABLE `t` (`a` int) ENGINE=InnoDB;\nINSERT INTO `t` VALUES (1);\n");
        $badf = "$dir/bad.sql"; file_put_contents($badf, "/*!50003 CREATE*/ /*!50003 trigger tr before insert on t for each row begin /* hi */ set new.a=1; end */;;\n");
        $ok(backup_dump_restorable(new R9Srv(), $okf) === null, 'a restorable dump passes the backup-time check');
        $r = backup_dump_restorable(new R9Srv(), $badf);
        $ok($r !== null && str_contains($r, 'would be refused by the restore tools') && str_contains($r, 'line 1'), 'a dump the restore tools would refuse is reported today: ' . substr((string) $r, 0, 100));
        array_map('unlink', glob("$dir/*")); rmdir($dir);
    } else { $ok(false, 'backup_dump_restorable not found'); }
    $b = (string) file_get_contents(__DIR__ . '/../admin/post/backup.php');
    $ok(str_contains($b, "'ok'     => \$zipOk && \$restorable === null"), 'build_backup reports a non-restorable dump as a failed run');
}
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
