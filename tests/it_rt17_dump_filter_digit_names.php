<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT17 (lane B): an overflow identifier that STARTS WITH A DIGIT (bare 1zv) is a name, not a number. BEFORE: RIVETIT_RT17_BASE_FILTER=<4ec67ecea sql_dump_filter.php>.
 */
$base = getenv('RIVETIT_RT17_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt17_run(string $sql): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB');
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt17_refuse(string $l, string $sql): void { global $fail; $r = rt17_run($sql); if ($r === null) { echo "FAIL  not refused: $l\n"; $fail++; } else { echo "ok    refused: $l (" . substr($r, 0, 70) . ")\n"; } }
function rt17_accept(string $l, string $sql): void { global $fail; $r = rt17_run($sql); if ($r !== null) { echo "FAIL  wrongly refused: $l => $r\n"; $fail++; } else { echo "ok    accepted: $l\n"; } }
$T = "CREATE TABLE `t` (`d` datetime, `id` int) ENGINE=InnoDB;\n";
$tr = "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET @a=(SELECT `x` FROM `%s` LIMIT 1); END;;\nDELIMITER ;\n";
$ctz = "select convert_tz(`d`,'UTC','America/Chicago') AS `x` from `t`";
$pad = implode(',', range(1, 2200));   // ~4400 tokens: the view name below lands past the 4096-token cap
rt17_refuse('d1 digit-leading bare name past the cap (1zv): trigger reads a view over a CONVERT_TZ view',
    $T . "CREATE VIEW `1zv` AS $ctz;\nCREATE VIEW `zw` AS select 1 in ($pad) AS p, x from 1zv;\n" . sprintf($tr, 'zw'));
rt17_refuse('d2 same with a name that merely starts with digits and E (1e2x)',
    $T . "CREATE VIEW `1e2x` AS $ctz;\nCREATE VIEW `zw` AS select 1 in ($pad) AS p, x from 1e2x;\n" . sprintf($tr, 'zw'));
rt17_accept('d3 numbers past the cap are still not names (no CONVERT_TZ view involved)',
    $T . "CREATE VIEW `ov` AS select 1 in ($pad) AS p, `id` from `t`;\n");
rt17_accept('d4 a long number-only view next to a CONVERT_TZ view that nothing reads',
    $T . "CREATE VIEW `1zv` AS $ctz;\nCREATE VIEW `ov` AS select 1 in ($pad) AS p, `id` from `t`;\n");
// ---- IT-RT17: CREATE / INSERT names the server refuses (empty, over 64 characters, trailing space)
rt17_refuse('n1 CREATE TABLE of an empty name', "CREATE TABLE `` (`a` int) ENGINE=InnoDB;\n");
rt17_refuse('n2 CREATE TABLE of a 65-character name', "CREATE TABLE `" . str_repeat('a', 65) . "` (`a` int) ENGINE=InnoDB;\n");
rt17_refuse('n3 CREATE TABLE of a name with a trailing space', "CREATE TABLE `a ` (`a` int) ENGINE=InnoDB;\n");
rt17_refuse('n4 CREATE VIEW of a 65-character name', $T . "CREATE VIEW `" . str_repeat('v', 65) . "` AS select `id` from `t`;\n");
rt17_refuse('n5 INSERT into a 65-character name', $T . "INSERT INTO `" . str_repeat('a', 65) . "` VALUES (1);\n");
rt17_refuse('n6 INSERT into an empty name', $T . "INSERT INTO `` VALUES (1);\n");
rt17_accept('n7 CREATE TABLE and INSERT of a 64-character name', "CREATE TABLE `" . str_repeat('a', 64) . "` (`a` int) ENGINE=InnoDB;\nINSERT INTO `" . str_repeat('a', 64) . "` VALUES (1);\n");
rt17_accept('n8 ordinary names are untouched', $T . "INSERT INTO `t` VALUES ('2020-01-01',1);\nCREATE VIEW `ov` AS select `id` from `t`;\n");
// ---- IT-RT17: uuid default + any body / CHECK OPTION view (alias and positional reads cannot be matched by name)
$U = "CREATE TABLE `u` (`uid` uuid NOT NULL DEFAULT uuid_v7(), `n` int) ENGINE=InnoDB;\n";
rt17_accept('u1 uuid default alone', $U);
rt17_accept('u2 uuid default + plain views and inserts', $U . "CREATE VIEW `uv` AS select `n` from `u`;\nINSERT INTO `u` (`n`) VALUES (1);\n");
rt17_refuse('u3 uuid default + a trigger that reads the row through an alias / NEW.*', $U . "DELIMITER ;;\nCREATE TRIGGER `tu` BEFORE INSERT ON `u` FOR EACH ROW BEGIN SET @a = (SELECT `x`.* FROM `u` AS `x` LIMIT 1); END;;\nDELIMITER ;\n");
rt17_refuse('u4 uuid default + a CHECK OPTION view that SELECTs *', $U . "CREATE VIEW `uv` AS select * from `u` WITH CHECK OPTION;\n");
// ---- BEGIN-less bodies with a second statement stay refused (verified, regression only)
rt17_refuse('b1 BEGIN-less trigger with a second statement', $T . "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW SET @a=1; DROP TABLE t;;\nDELIMITER ;\n");
rt17_refuse('b2 an implicit alias named begin does not make it a block', $T . "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW SELECT 1 AS begin; SET @b=2;;\nDELIMITER ;\n");
exit($fail ? 1 : 0);
