<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT13: deploy/lib/sql_dump_filter.php. Pure PHP. BEFORE: RIVETIT_RT13_BASE_FILTER=<23cd440bc sql_dump_filter.php>.
 *  - CONVERT_TZ() is accepted in a VIEW when the zone arguments are string literals (the shipped rpt_ views); refused in triggers, routines, table expressions,
 *    and with a non-literal zone / sub-select / variable / wrong arity
 */
$base = getenv('RIVETIT_RT13_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt13_run(string $sql): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB');
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt13_refuse(string $l, string $sql): void { global $fail; $r = rt13_run($sql); if ($r === null) { echo "FAIL  not refused: $l\n"; $fail++; } else { echo "ok    refused: $l\n"; } }
function rt13_accept(string $l, string $sql): void { global $fail; $r = rt13_run($sql); if ($r !== null) { echo "FAIL  wrongly refused: $l => $r\n"; $fail++; } else { echo "ok    accepted: $l\n"; } }
$v = static fn (string $e): string => "CREATE OR REPLACE VIEW `rpt_x` (`a`) AS SELECT $e FROM `clients`;\n";

// the shapes the two dump tools and EditionViews write
rt13_accept('view, named zones (app own SQL)', $v("CONVERT_TZ(client_created_at, 'America/Chicago', 'UTC')"));
rt13_accept('view, qualified column, offsets', $v("convert_tz(`clients`.`client_created_at`,'+05:30','+00:00')"));
rt13_accept('view, CASE WHEN around it', $v("CASE WHEN t.a = 1 THEN CONVERT_TZ(t.b, 'Europe/Paris', 'UTC') END"));
rt13_accept('view, quoted `CONVERT_TZ`( with literals', $v("`CONVERT_TZ`(a, 'Etc/GMT+5', 'UTC')"));
rt13_accept('mariadb-dump view shape', "/*!50001 CREATE ALGORITHM=UNDEFINED */\n/*!50013 DEFINER=`app`@`localhost` SQL SECURITY DEFINER */\n/*!50001 VIEW `rpt_clients` AS select convert_tz(`clients`.`client_created_at`,'America/Chicago','UTC') AS `created_at` from `clients` */;\n");
// still refused
rt13_refuse('view, zone from a column', $v("CONVERT_TZ(a, b, 'UTC')"));
rt13_refuse('view, zone from a sub-select', $v("CONVERT_TZ(a, (SELECT 'UTC'), 'UTC')"));
rt13_refuse('view, sub-select as value', $v("CONVERT_TZ((SELECT MAX(x) FROM y), 'UTC', 'UTC')"));
rt13_refuse('view, zone from @@time_zone', $v("CONVERT_TZ(a, @@time_zone, 'UTC')"));
rt13_refuse('view, user variable', $v("CONVERT_TZ(a, @z, 'UTC')"));
rt13_refuse('view, zone concatenated', $v("CONVERT_TZ(a, CONCAT('Amer','ica/Chicago'), 'UTC')"));
rt13_refuse('view, zone string with a space / punctuation', $v("CONVERT_TZ(a, 'x y', 'UTC')"));
rt13_refuse('view, two arguments', $v("CONVERT_TZ(a, 'UTC')"));
rt13_refuse('view, four arguments', $v("CONVERT_TZ(a, 'UTC', 'UTC', 'x')"));
rt13_refuse('view, empty zone', $v("CONVERT_TZ(a, '', 'UTC')"));
rt13_refuse('view, nested CONVERT_TZ', $v("CONVERT_TZ(CONVERT_TZ(a,'UTC','UTC'),'UTC','UTC')"));
rt13_refuse('view, function call as zone', $v("CONVERT_TZ(a, CURRENT_USER(), 'UTC')"));
rt13_refuse('trigger body, literal zones', "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN IF CONVERT_TZ('2020-01-01 00:00:00','UTC','Europe/Paris') IS NULL THEN SET NEW.`v` = 1; END IF; END ;;\nDELIMITER ;\n");
rt13_refuse('table DEFAULT / CHECK expression', "CREATE TABLE `t` (`a` int, CONSTRAINT `c` CHECK (CONVERT_TZ('2020-01-01 00:00:00','UTC','Europe/Paris') IS NOT NULL));\n");
rt13_refuse('table expression, quoted call', "CREATE TABLE `t` (`a` int, CONSTRAINT `c` CHECK (`CONVERT_TZ`('2020-01-01 00:00:00','UTC','Europe/Paris') IS NOT NULL));\n");
rt13_refuse('function body returning CONVERT_TZ', "DELIMITER ;;\nCREATE FUNCTION `f`() RETURNS int DETERMINISTIC BEGIN RETURN CONVERT_TZ('2020-01-01 00:00:00','UTC','Europe/Paris') IS NULL; END ;;\nDELIMITER ;\n");
rt13_refuse('unclosed call at the end of the statement', "CREATE VIEW `rpt_x` AS SELECT CONVERT_TZ(a, 'UTC', 'UTC';\n");

// IT-RT13: quoted calls and RELEASE_LOCK. BEFORE: quoted WSREP_*() slipped through everywhere, quoted COLLATION/CHARSET/COERCIBILITY through table expressions, RELEASE_LOCK() everywhere
$trig = static fn (string $e): string => "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN IF $e THEN SET NEW.`v` = 1; END IF; END ;;\nDELIMITER ;\n";
$chk = static fn (string $e): string => "CREATE TABLE `t` (`a` int, CONSTRAINT `c` CHECK ($e));\n";
$def = static fn (string $e): string => "CREATE TABLE `t` (`a` varchar(40) DEFAULT ($e));\n";
foreach (["`WSREP_LAST_SEEN_GTID`() = ''", "WSREP_LAST_SEEN_GTID() = ''", "RELEASE_LOCK('x') = 1", "`RELEASE_LOCK`('x') = 1", "`COLLATION`('a') = 'x'", "`CHARSET`('a') = 'x'", "`COERCIBILITY`('a') = 1", "COLLATION('a') = 'x'", "CHARSET('a') = 'x'"] as $e) {
    rt13_refuse("trigger: $e", $trig($e));
    rt13_refuse("view: $e", $v($e));
    rt13_refuse("CHECK: $e", $chk($e));
    rt13_refuse("DEFAULT: $e", $def($e));
}
rt13_accept('DEFAULT CHARSET table option is not the function', "CREATE TABLE `t` (`a` int) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;\n");
rt13_accept('a column named `charset` / `collation` in a CHECK is a column', "CREATE TABLE `t` (`charset` varchar(9), `collation` varchar(9), CONSTRAINT `c` CHECK (`charset` <> `collation`));\n");

// IT-RT13: the delimiter inside an executable comment (the client splits there, the server refuses the rest after the wizard's drop-all). BEFORE: accepted.
rt13_refuse('"; " inside /*!40101 ... */ with the default delimiter (ex1)', "CREATE TABLE `b` (`x` int);\n/*!40101 INSERT INTO `b` VALUES (1); */;\n");
rt13_accept('mysqldump trigger shape with DELIMITER ;; and ; inside the executable comment', "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`app`@`localhost`*/ /*!50003 TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET NEW.`v` = 1; SET NEW.`w` = 2; END */;;\nDELIMITER ;\n");
rt13_accept('a plain INSERT inside /*!40101 */ without the delimiter', "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE */;\n");
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
