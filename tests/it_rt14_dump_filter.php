<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT14 (lane B): deploy/lib/sql_dump_filter.php. Pure PHP. BEFORE: RIVETIT_RT14_BASE_FILTER=<02be8df52 sql_dump_filter.php> (the "BEFORE" assertions then FAIL, which is the point).
 *  - CONVERT_TZ: the kind of a CREATE is read from its HEAD (no "DECLARE view" trigger, DEFINER=CURRENT_USER() views are views); a view that calls it may not be read by
 *    a trigger / routine / event, nor written through; 'SYSTEM' is no zone literal
 *  - TIME_ZONE only '+00:00' or the variable that saved it; UNIX_TIMESTAMP / FROM_UNIXTIME refused in table expressions
 *  - "-- " comment holding the delimiter in a BEGIN-less routine; /*!80023 INVISIBLE *\/; own-schema only in views, exact case
 */
$base = getenv('RIVETIT_RT14_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt14_run(string $sql, ?string $own = null, bool $ci = false): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter($own !== null ? ['victimdb', $own] : ['victimdb'], '11.8.2-MariaDB');
    if ($own !== null && method_exists($f, 'setOwnSchema')) { $f->setOwnSchema($own, $ci); }
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt14_refuse(string $l, string $sql, ?string $own = null, bool $ci = false): void { global $fail; $r = rt14_run($sql, $own, $ci); if ($r === null) { echo "FAIL  not refused: $l\n"; $fail++; } else { echo "ok    refused: $l (" . substr($r, 0, 70) . ")\n"; } }
function rt14_accept(string $l, string $sql, ?string $own = null, bool $ci = false): void { global $fail; $r = rt14_run($sql, $own, $ci); if ($r !== null) { echo "FAIL  wrongly refused: $l => $r\n"; $fail++; } else { echo "ok    accepted: $l\n"; } }
$ctzView = "CREATE VIEW `v` AS SELECT CONVERT_TZ(`a`,'America/Chicago','UTC') AS `x` FROM `t`;\n";
$trg = static fn (string $body): string => "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN $body END ;;\nDELIMITER ;\n";

// ---- ND0/22: the kind comes from the head
rt14_refuse('trigger with DECLARE view calling CONVERT_TZ', $trg("DECLARE view INT; SET NEW.a = CONVERT_TZ(NOW(),'UTC','America/Chicago');"));
rt14_refuse('procedure with a column called view', "DELIMITER ;;\nCREATE PROCEDURE `p`() BEGIN DECLARE view INT; SELECT CONVERT_TZ(NOW(),'UTC','America/Chicago'); END ;;\nDELIMITER ;\n");
rt14_accept('real view still accepted', $ctzView);
rt14_accept('view with SQL SECURITY DEFINER and DEFINER=`u`@`h`', "CREATE ALGORITHM=UNDEFINED DEFINER=`u`@`h` SQL SECURITY DEFINER VIEW `v` AS SELECT CONVERT_TZ(`a`,'UTC','Europe/Paris') AS `x` FROM `t`;\n");
rt14_accept('view with DEFINER=CURRENT_USER() and a ctz call', "CREATE DEFINER=CURRENT_USER() VIEW `v` AS SELECT CONVERT_TZ(`a`,'UTC','Europe/Paris') AS `x` FROM `t`;\n");

// ---- ND3: DEFINER=CURRENT_USER() views get the view environment checks
foreach (['user()', 'database()', 'current_user', 'current_role()', 'uuid_short()'] as $fn) {
    rt14_refuse("DEFINER=CURRENT_USER() view reads $fn", "CREATE DEFINER=CURRENT_USER() VIEW `zhv` AS SELECT $fn AS `u` FROM `t`;\n");
}
rt14_refuse('ALGORITHM + DEFINER=CURRENT_USER() view reads database()', "CREATE ALGORITHM=UNDEFINED DEFINER=CURRENT_USER() SQL SECURITY DEFINER VIEW `zhv` AS SELECT database() FROM `t`;\n");
rt14_accept('DEFINER=CURRENT_USER() view without env function', "CREATE DEFINER=CURRENT_USER() VIEW `zhv` AS SELECT `a` FROM `t`;\n");

// ---- ND1/19/23: a CONVERT_TZ view that a trigger / routine reads, or rows are written through
$trgRead = "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN IF (SELECT `x` FROM `v`) IS NOT NULL THEN SIGNAL SQLSTATE '45000'; END IF; END ;;\nDELIMITER ;\n";
rt14_refuse('view first, trigger reads the view', $ctzView . $trgRead);
rt14_refuse('trigger first, view later', $trgRead . $ctzView);
rt14_refuse('routine reads the view', $ctzView . "DELIMITER ;;\nCREATE FUNCTION `f`() RETURNS int DETERMINISTIC BEGIN RETURN (SELECT COUNT(*) FROM `v`); END ;;\nDELIMITER ;\n");
rt14_refuse('trigger reads a view OVER the ctz view', $ctzView . "CREATE VIEW `w` AS SELECT `x` FROM `v`;\n" . str_replace('`v`', '`w`', $trgRead));
rt14_refuse('INSERT through a WITH CHECK OPTION ctz view', "CREATE VIEW `v` AS SELECT `a` FROM `t` WHERE CONVERT_TZ(`a`,'UTC','Europe/Paris') IS NOT NULL WITH CHECK OPTION;\nINSERT INTO `v` VALUES (1);\n");
rt14_accept('trigger on an unrelated table next to a ctz view', $ctzView . $trg("SET NEW.`a` = 1;"));
rt14_accept('INSERT into a plain table next to a ctz view', $ctzView . "CREATE TABLE `t2` (`a` int);\nINSERT INTO `t2` VALUES (1);\n");
rt14_accept('trigger reads a view WITHOUT convert_tz', "CREATE VIEW `v` AS SELECT `a` FROM `t`;\n" . $trgRead);

// ---- ND2: SYSTEM is the OS zone
rt14_refuse("zone 'SYSTEM' (to)", "CREATE VIEW `v` AS SELECT CONVERT_TZ(`a`,'UTC','SYSTEM') FROM `t`;\n");
rt14_refuse("zone 'system' (from, lower case)", "CREATE VIEW `v` AS SELECT CONVERT_TZ(`a`,'system','UTC') FROM `t`;\n");

// ---- SO1/2: time zone pinning
rt14_accept("mysqldump TIME_ZONE shape", "/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;\n/*!40103 SET TIME_ZONE='+00:00' */;\nCREATE TABLE `t` (`a` int);\n/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;\n");
rt14_refuse("SET TIME_ZONE='SYSTEM'", "SET TIME_ZONE='SYSTEM';\n");
rt14_refuse("SET TIME_ZONE='Europe/Berlin'", "SET TIME_ZONE='Europe/Berlin';\n");
rt14_refuse("SET TIME_ZONE=SYSTEM (bare word)", "SET TIME_ZONE=SYSTEM;\n");
rt14_refuse("SET TIME_ZONE from a user variable loaded from a literal", "SET @z='SYSTEM';\nSET TIME_ZONE=@z;\n");
rt14_refuse("SET TIME_ZONE from a variable overwritten after saving", "SET @OLD_TIME_ZONE=@@TIME_ZONE;\nSET @OLD_TIME_ZONE='SYSTEM';\nSET TIME_ZONE=@OLD_TIME_ZONE;\n");
rt14_refuse("SET TIME_ZONE=@@sql_mode", "SET TIME_ZONE=@@SQL_MODE;\n");
rt14_refuse('UNIX_TIMESTAMP in a CHECK', "CREATE TABLE `t` (`a` int, CONSTRAINT `c` CHECK (UNIX_TIMESTAMP('2026-07-01 00:00:00') = 1782864000));\n");
rt14_refuse('FROM_UNIXTIME in a generated column', "CREATE TABLE `t` (`a` int, `g` varchar(20) AS (FROM_UNIXTIME(`a`)) VIRTUAL);\n");
rt14_accept('plain TIMESTAMP default CURRENT_TIMESTAMP', "CREATE TABLE `t` (`a` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP);\n");

// ---- SO4/38/43: delimiter inside a "-- " comment of a BEGIN-less routine
rt14_refuse('p3: BEGIN-less procedure, ";;" in a -- comment under DELIMITER ;;', "DELIMITER ;;\nCREATE PROCEDURE `p1`() INSERT INTO `t` VALUES (1)\n-- c;;\nCALL `p1`() ;;\nDELIMITER ;\n");
rt14_refuse('p3 with the default delimiter', "CREATE PROCEDURE `p1`() INSERT INTO `t` VALUES (1)\n-- c;\nCALL `p1`();\n");
rt14_accept('BEGIN-less procedure, comment without the delimiter', "DELIMITER ;;\nCREATE PROCEDURE `p1`() INSERT INTO `t` VALUES (1)\n-- note\n ;;\nDELIMITER ;\n");
rt14_accept('BEGIN block, -- comment with a ";" inside', "DELIMITER ;;\nCREATE PROCEDURE `p1`() BEGIN\n-- step one; step two\nINSERT INTO `t` VALUES (1); END ;;\nDELIMITER ;\n");
rt14_accept('"-- " comment with ";" between statements', "-- dump of t; part 1\nCREATE TABLE `t` (`a` int);\n");

// ---- ND14: MySQL INVISIBLE column comment
rt14_accept('MySQL 8 INVISIBLE column comment', "CREATE TABLE `t` (\n  `my_row_id` bigint unsigned NOT NULL AUTO_INCREMENT /*!80023 INVISIBLE */,\n  PRIMARY KEY (`my_row_id`)\n) ENGINE=InnoDB;\n");
rt14_refuse('other 80023 comment', "CREATE TABLE `t` (`a` int /*!80023 DROP TABLE x */);\n");
rt14_refuse('INVISIBLE comment outside a CREATE TABLE', "/*!80023 INVISIBLE */;\n");

// ---- ND4/5/24/25/27: the own schema is nameable in a view only, exact spelling
$ownView = "CREATE VIEW `v` AS SELECT `rivetit`.`t`.`a` AS `a` FROM `rivetit`.`t`;\n";
rt14_accept('view naming the own schema', $ownView, 'rivetit');
$denyNoOwn = static function (string $sql): ?string {   // the deny list holds the schema, but setOwnSchema() was not called: every qualification is refused (as before R13)
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['rivetit'], '11.8.2-MariaDB');
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
};
if ($denyNoOwn($ownView) === null) { echo "FAIL  own schema accepted without setOwnSchema\n"; $fail++; } else { echo "ok    refused: own schema without setOwnSchema\n"; }
rt14_refuse('trigger body naming the own schema', $trg("DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END; SELECT COUNT(*) INTO @n FROM `rivetit`.`zj`; SIGNAL SQLSTATE '45000';"), 'rivetit');
rt14_refuse('routine body naming the own schema', "DELIMITER ;;\nCREATE PROCEDURE `p`() BEGIN SELECT COUNT(*) FROM `rivetit`.`t`; END ;;\nDELIMITER ;\n", 'rivetit');
rt14_refuse('simple trigger body naming the own schema', "CREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.`a` = (SELECT COUNT(*) FROM `rivetit`.`t`);\n", 'rivetit');
rt14_refuse('case-variant sibling (RivetIT) is not the own schema', "CREATE VIEW `v` AS SELECT `a` FROM `RivetIT`.`t`;\n", 'rivetit');
rt14_refuse('case-variant of the own name, case-sensitive server', "CREATE VIEW `v` AS SELECT `a` FROM `rivetit`.`t`;\n", 'RivetIT');
rt14_accept('case-variant on a server that folds names (lower_case_table_names=1/2)', "CREATE VIEW `v` AS SELECT `a` FROM `rivetit`.`t`;\n", 'RivetIT', true);
rt14_refuse('another schema in a view', "CREATE VIEW `v` AS SELECT `a` FROM `victimdb`.`t`;\n", 'rivetit');
rt14_refuse('own schema in a table expression / other statement', "INSERT INTO `rivetit`.`t` VALUES (1);\n", 'rivetit');

rt14_refuse('CONVERT_TZ first argument is a VALUES constructor', "CREATE VIEW `v` AS SELECT CONVERT_TZ((VALUES ROW('2020-01-01 00:00:00')),'UTC','Europe/Paris') FROM `t`;\n");

// ---- SO40/42: DROP / LOCK TABLES names and shapes the server refuses after the drops
rt14_refuse('DROP TABLE IF EXISTS 123', "DROP TABLE IF EXISTS 123;\n");
rt14_refuse('DROP TABLE IF EXISTS a keyword', "DROP TABLE IF EXISTS READ;\n");
rt14_refuse('DROP VIEW with a list item that is a keyword', "DROP VIEW IF EXISTS `a`, WRITE;\n");
rt14_accept('DROP TABLE IF EXISTS `x`', "DROP TABLE IF EXISTS `x`;\n");
rt14_refuse('DROP TABLE IF EXISTS plain_name (IT-RT15: backtick names only)', "DROP TABLE IF EXISTS plain_name;\n");
rt14_accept('DROP TABLE IF EXISTS `a`, `b` (list)', "DROP TABLE IF EXISTS `a`, `b`;\n");
rt14_refuse('LOCK TABLES with no lock type', "LOCK TABLES `a`;\n");
rt14_refuse('LOCK TABLES, no type on the second name', "LOCK TABLES `a` WRITE, `b`;\n");
rt14_refuse('LOCK TABLES the same name twice', "LOCK TABLES `a` WRITE, `a` READ;\n");
rt14_refuse('LOCK TABLES a keyword as name', "LOCK TABLES READ WRITE;\n");
rt14_accept('LOCK TABLES two tables (mysqldump)', "LOCK TABLES `a` WRITE, `b` READ;\n");
rt14_accept('LOCK TABLES `x` WRITE', "LOCK TABLES `x` WRITE;\n");

echo $fail === 0 ? "ALL OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
