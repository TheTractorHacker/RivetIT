<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT16 (lane B): deploy/lib/sql_dump_filter.php ovNames cap. BEFORE: RIVETIT_RT16_BASE_FILTER=<0b52d29a0 sql_dump_filter.php> (new assertions then FAIL).
 */
$base = getenv('RIVETIT_RT16_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt16_run(string $sql): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB');
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt16_refuse(string $l, string $sql): void { global $fail; $r = rt16_run($sql); if ($r === null) { echo "FAIL  not refused: $l\n"; $fail++; } else { echo "ok    refused: $l (" . substr($r, 0, 70) . ")\n"; } }
function rt16_accept(string $l, string $sql): void { global $fail; $r = rt16_run($sql); if ($r !== null) { echo "FAIL  wrongly refused: $l => $r\n"; $fail++; } else { echo "ok    accepted: $l\n"; } }
$T = "CREATE TABLE `t` (`d` datetime, `id` int) ENGINE=InnoDB;\n";
$tr = "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET @a=(SELECT `x` FROM `%s` LIMIT 1); END;;\nDELIMITER ;\n";
$ctz = "select convert_tz(`d`,'UTC','America/Chicago') AS `x` from `t`";
$nums = implode(',', range(1, 210000));
$ids = implode(',', array_map(fn($i) => "c$i", range(1, 210000)));
rt16_refuse('e1 numbers pad: trigger reads a view over a CONVERT_TZ view', $T . "CREATE VIEW `zv` AS $ctz;\nCREATE VIEW `zw` AS select 1 in ($nums) AS pad, `x` from `zv`;\n" . sprintf($tr, 'zw'));
rt16_refuse('e1b 210000 distinct identifiers pad (cap reached): view refused, never silently dropped', $T . "CREATE VIEW `zv` AS $ctz;\nCREATE VIEW `zw` AS select 1 in ($ids) AS pad, `x` from `zv`;\n" . sprintf($tr, 'zw'));
rt16_refuse('e2 CHECK OPTION chain written through', $T . "CREATE VIEW `zv` AS $ctz;\nCREATE VIEW `zw` AS select 1 in ($ids) AS pad, `x` from `zv` WITH CHECK OPTION;\nINSERT INTO `zw` VALUES (1);\n");
rt16_accept('a long number-only view that reads no CONVERT_TZ view is fine', $T . "CREATE VIEW `ov` AS select 1 in ($nums) AS p, `id` from `t`;\n");

// ---- DROP names the server refuses (empty, > 64, trailing space)
rt16_refuse('DROP TABLE of an empty backtick name', "DROP TABLE IF EXISTS ``;\n");
rt16_refuse('DROP TABLE of a 65-character name', "DROP TABLE IF EXISTS `" . str_repeat('a', 65) . "`;\n");
rt16_refuse('DROP TABLE of a name with a trailing space', "DROP TABLE IF EXISTS `a `;\n");
rt16_accept('DROP TABLE of a 64-character name', "DROP TABLE IF EXISTS `" . str_repeat('a', 64) . "`;\n");
// ---- uuid defaults read by a body or a CHECK OPTION view
$U = "CREATE TABLE `u` (`uid` uuid NOT NULL DEFAULT uuid_v7(), `n` int) ENGINE=InnoDB;\n";
$trU = "DELIMITER ;;\nCREATE TRIGGER `tu` BEFORE INSERT ON `u` FOR EACH ROW BEGIN SET @a = NEW.`%s`; END;;\nDELIMITER ;\n";
rt16_accept('uuid default alone', $U);
rt16_refuse('uuid default + a trigger that does not name the column (IT-RT17: refused whatever the body names)', $U . sprintf($trU, 'n'));
rt16_refuse('uuid default column named by a trigger body', $U . sprintf($trU, 'uid'));
rt16_refuse('uuid default column behind a WITH CHECK OPTION view', $U . "CREATE VIEW `uv` AS select `uid`, `n` from `u` where `uid` > '0' WITH CHECK OPTION;\n");
rt16_accept('uuid default column in a plain view', $U . "CREATE VIEW `uv` AS select `uid`, `n` from `u`;\n");
// ---- an implicit alias named begin no longer counts as a BEGIN block (delimiter in a -- comment of a BEGIN-less body)
$tb = "CREATE TABLE `t` (`id` int) ENGINE=InnoDB;\n";
rt16_refuse('alias begin after a literal + delimiter in a comment', $tb . "DELIMITER ;;\nCREATE PROCEDURE `p1`() SELECT 1 begin\n-- c;;\nCALL `p1`() ;;\nDELIMITER ;\n");
rt16_refuse('trigger body SET ... begin', $tb . "DELIMITER ;;\nCREATE TRIGGER `tg` BEFORE INSERT ON `t` FOR EACH ROW SET @a = 1 begin\n-- c;;\nCALL `p1`() ;;\nDELIMITER ;\n");
rt16_accept('a real BEGIN block with a comment holding the delimiter text', $tb . "DELIMITER ;;\nCREATE PROCEDURE `p1`() BEGIN INSERT INTO `t` VALUES (1);\n-- fine;;\nEND;;\nDELIMITER ;\n");
rt16_accept('a function with characteristics before BEGIN', $tb . "DELIMITER ;;\nCREATE FUNCTION `f1`(`a` int) RETURNS int DETERMINISTIC COMMENT 'x' BEGIN\n-- note ;;\nRETURN 1; END;;\nDELIMITER ;\n");
exit($fail > 0 ? 1 : 0);
