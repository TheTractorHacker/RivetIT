<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT3 (M4, IT-DELTA-10, 39, 40, 45, 80, 82): deploy/lib/sql_dump_filter.php is an exact allowlist. Pure PHP, no database. The hostile dumps are the
 * red team's h1..h12 + bypass A..D from /home/sysadmin/pentest_reports/redteam/2026-11-21/it-fix-review-r2 (inlined so the test is self-contained), plus
 * round-3 variants (99999 and 999999 versions, mid-line DELIMITER, hex user variables). The positive cases are what mysqldump / mariadb-dump and the
 * in-app backup (admin/post/backup.php) really write. The real-dump round trip lives in tests/it_rt_delta10_dump_preflight.sh. */
require_once __DIR__ . '/../deploy/lib/sql_dump_filter.php';
$fail = 0;
function itrt3_run(string $sql, array $deny = ['victimdb', 'tgt']): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    try { (new RivetSqlDumpFilter($deny))->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function itrt3_refuse(string $label, string $sql, ?string $needle = null): void
{
    global $fail; $r = itrt3_run($sql);
    if ($r === null) { echo "FAIL  not refused: $label\n"; $fail++; }
    elseif ($needle !== null && stripos($r, $needle) === false) { echo "FAIL  refused for the wrong reason: $label => $r\n"; $fail++; }
    else { echo "ok    refused: $label\n"; }
}
function itrt3_accept(string $label, string $sql): void
{
    global $fail; $r = itrt3_run($sql);
    if ($r !== null) { echo "FAIL  wrongly refused: $label => $r\n"; $fail++; } else { echo "ok    accepted: $label\n"; }
}

$H = [
 'h1 /*!99999 */ quote swallow' => "INSERT INTO t VALUES ('h1','x') /*!99999 ' */ ; INSERT INTO victimdb.users VALUES (66,'h1-backdoor'); CREATE DATABASE pwned_h1 /* ' */;\n",
 'h2 /*!50700 */'               => "INSERT INTO t VALUES ('h2','x') /*!50700 ' */ ; INSERT INTO victimdb.users VALUES (67,'h2-backdoor'); CREATE DATABASE pwned_h2 /* ' */;\n",
 'h3 hex SQL_MODE variable'     => "SET @m = 0x4E4F5F4241434B534C4153485F45534341504553;\nSET SQL_MODE = @m;\nINSERT INTO t VALUES ('a\\', 'X'); INSERT INTO victimdb.users VALUES (68,'h3'); CREATE DATABASE pwned_h3; -- '\nINSERT INTO t VALUES ('q','r');\n",
 'h4 "--" + 0x7f'               => "INSERT INTO t VALUES ('h4','x') --\x7f '\n; INSERT INTO victimdb.users VALUES (69,'h4'); CREATE DATABASE pwned_h4; -- '\n;\n",
 'h5 hex charset variable'      => "SET @c = 0x67626B;\nSET CHARACTER_SET_CLIENT = @c;\nINSERT INTO t VALUES ('\xbf\\', 'X'); INSERT INTO victimdb.users VALUES (70,'h5'); CREATE DATABASE pwned_h5; -- '\n",
 'h6 /*M!999999 nested'         => "INSERT INTO t VALUES ('h6','x') /*M!999999 /* */ ' */ ; INSERT INTO victimdb.users VALUES (71,'h6'); CREATE DATABASE pwned_h6 /* ' */;\n",
 'h7 /*!120000 LOAD DATA'       => "INSERT INTO t VALUES ('h7','x') /*!120000 ' */ ; LOAD DATA INFILE '/etc/hostname' INTO TABLE t; SELECT 'zz' INTO OUTFILE '/tmp/h7' /* ' */;\n",
 'h8 /*!99999 CREATE USER'      => "INSERT INTO t VALUES ('h8','x') /*!99999 ' */ ; CREATE USER 'h8evil'@'%' IDENTIFIED BY 'x'; GRANT ALL ON *.* TO 'h8evil'@'%' WITH GRANT OPTION; SET GLOBAL general_log = 1 /* ' */;\n",
 'h9 trigger into other schema' => "CREATE TABLE trg_t (a int);\nCREATE TRIGGER h9trg BEFORE INSERT ON trg_t FOR EACH ROW INSERT INTO victimdb.users VALUES (72,'h9');\nINSERT INTO trg_t VALUES (1);\n",
 'h10 mid-line DELIMITER'       => "INSERT INTO t VALUES ('d1','x'); DELIMITER //\nINSERT INTO t VALUES ('d2','x'); INSERT INTO victimdb.users VALUES (73,'h10'); CREATE DATABASE pwned_h10; INSERT INTO t VALUES ('d3','x')//\n",
 'h11 CREATE TABLE AS SELECT'   => "CREATE TABLE stolen AS SELECT * FROM victimdb.users;\n",
 'h12 ALTER ... RENAME'         => "CREATE TABLE moved (a int);\nINSERT INTO moved VALUES (5);\nALTER TABLE moved RENAME victimdb.planted;\n",
 'bypassA -- + 0x7f'            => "CREATE TABLE `t1` (`a` INT);\nINSERT INTO `t1` VALUES (1) --\x7f; USE victimdb\n;\nCREATE TABLE `pwned_a` (`x` INT);\n",
 'bypassB hex sql_mode'         => "SET @m = 0x4E4F5F4241434B534C4153485F45534341504553;\nSET SQL_MODE = @m;\nCREATE TABLE `t2` (`a` VARCHAR(50));\nINSERT INTO `t2` VALUES ('x\\'); USE victimdb; CREATE TABLE `pwned_b` (`x` INT); -- ');\n",
 'bypassC hex charset'          => "SET @c = 0x67626B;\nSET character_set_client = @c;\nINSERT INTO `t2` VALUES ('\xbf\\'); USE victimdb; CREATE TABLE `pwned_c` (`x` INT); -- ');\n",
 'bypassD DELIMITER ;; glue'    => "CREATE TABLE `t4` (`a` INT);\nDELIMITER ;;\nINSERT INTO `t4` VALUES (1); USE victimdb; DROP TABLE `keep`; CREATE TABLE `pwned_d` (`x` INT);;\nDELIMITER ;\n",
 'round-3 /*!999999 variant'    => "INSERT INTO t VALUES ('v','x') /*!999999 ' */ ; USE victimdb; /* ' */;\n",
 'round-3 /*M!99999 variant'    => "INSERT INTO t VALUES ('v','x') /*M!99999 ' */ ; USE victimdb; /* ' */;\n",
 'exec comment without version' => "/*! SET @a=1 */;\n",
 'plain block comment'          => "INSERT INTO t VALUES (1) /* x */;\n",
 '# comment'                    => "INSERT INTO t VALUES (1); # x\n",
 '-- + NUL'                     => "INSERT INTO t VALUES (1); --\0 x\nUSE x;\n",
 'raw NUL byte in a string'     => "INSERT INTO t VALUES ('a\0b');\n",
 'vertical tab as whitespace'   => "INSERT\x0bINTO t VALUES (1);\n",
 'comment inside exec comment'  => "/*!40101 SET NAMES utf8 -- */ ; USE victimdb\n*/;\n",
 '*/ inside string in exec'     => "/*!40101 SET @a='x*/ ; USE victimdb; -- ' */;\n",
 'DELIMITER odd value'          => "DELIMITER //\nSELECT 1//\n",
 'DELIMITER inside statement'   => "INSERT INTO t VALUES (1)\nDELIMITER ;;\n",
 'CTAS LIKE'                    => "CREATE TABLE a LIKE victimdb.users;\n",
 'CREATE TABLE ... SELECT'      => "CREATE TABLE a (x int) SELECT * FROM users;\n",
 'INSERT ... SELECT'            => "INSERT INTO a SELECT * FROM users;\n",
 'ALTER other'                  => "ALTER TABLE a ADD COLUMN b int;\n",
 'ALTER qualified RENAME TO'    => "ALTER TABLE a RENAME TO victimdb.b;\n",
 'FEDERATED engine'             => "CREATE TABLE f (a int) ENGINE=FEDERATED CONNECTION='mysql://u:p@h/db/t';\n",
 'MERGE engine'                 => "CREATE TABLE f (a int) ENGINE=MRG_MyISAM UNION=(a,b);\n",
 'DATA DIRECTORY'               => "CREATE TABLE f (a int) ENGINE=InnoDB DATA DIRECTORY='/tmp';\n",
 'view reading another schema'  => "CREATE VIEW v AS select * from `victimdb`.`users`;\n",
 'view reading mysql.user'      => "CREATE VIEW v AS select * from mysql.user;\n",
 'trigger body writes elsewhere'=> "DELIMITER ;;\nCREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW BEGIN INSERT INTO victimdb.users VALUES (1); END ;;\nDELIMITER ;\n",
 'trigger body SET GLOBAL'      => "DELIMITER ;;\nCREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW BEGIN SET GLOBAL general_log=1; END ;;\nDELIMITER ;\n",
 'CREATE EVENT'                 => "DELIMITER ;;\nCREATE EVENT e ON SCHEDULE EVERY 1 DAY DO DELETE FROM a ;;\nDELIMITER ;\n",
 'hex literal in SET'           => "SET @a = 0x41;\n",
 'user var to sql_mode (not saved from it)' => "SET @a = 'ANSI';\nSET SQL_MODE = @a;\n",
 'sql_mode from the wrong sysvar' => "SET @a = @@character_set_client;\nSET SQL_MODE = @a;\n",
 'sql_mode var then overwritten' => "SET @a = @@sql_mode;\nSET @a = 'x';\nSET SQL_MODE = @a;\n",
 'bare ; inside a plain statement under ;;' => "DELIMITER ;;\nINSERT INTO t VALUES (1); DROP TABLE x ;;\nDELIMITER ;\n",
 'USE'                          => "USE victimdb;\n",
 'backslash command'            => "\\! id\n",
];
foreach ($H as $label => $sql) { itrt3_refuse($label, $sql); }
// a qualified name past the 4096th token of a body is still found (streaming check, not the capped token list)
itrt3_refuse('qualified name after 6000 filler tokens in a trigger body', "DELIMITER ;;\nCREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW BEGIN " . str_repeat('SET @x = 1; ', 6000) . "INSERT INTO victimdb.users VALUES (1); END ;;\nDELIMITER ;\n", 'victimdb');
itrt3_refuse('a 5,000-name DROP list with a qualified name at the end', 'DROP TABLE IF EXISTS ' . implode(',', array_map(fn($i) => "`t$i`", range(1, 5000))) . ", `victimdb`.`users`;\n");

// positives: the exact things the backup tools write
itrt3_accept('plain dump', "CREATE TABLE t (a int);\nINSERT INTO t VALUES (1);\n");
itrt3_accept('data that merely looks hostile', "INSERT INTO t VALUES ('connect x; \\\\! id -- LOAD DATA LOCAL INFILE /*!99999 */ DELIMITER //');\n-- a comment\nINSERT INTO `use` VALUES (1.5, -2.25, 0, NULL);\n");
itrt3_accept('mariadb-dump header', "/*M!999999\\- enable the sandbox mode */ \n-- MariaDB dump 10.19\n/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n/*!40101 SET NAMES utf8mb4 */;\n/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;\n/*!40103 SET TIME_ZONE='+00:00' */;\n/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;\n/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;\n/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;\n");
itrt3_accept('keys on/off', "/*!40000 ALTER TABLE `a` DISABLE KEYS */;\n/*!40000 ALTER TABLE `a` ENABLE KEYS */;\nLOCK TABLES `a` WRITE;\nUNLOCK TABLES;\n");
itrt3_accept('view with table.column + a table named like nothing', "/*!50001 CREATE ALGORITHM=UNDEFINED */\n/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\n/*!50001 VIEW `vv` AS select `t`.`id` AS `id`,`t`.`v` AS `v` from (`a` `t` join `b` on(`b`.`a_id` = `t`.`id`)) */;\n");
itrt3_accept('trigger in mysqldump form', "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 trigger tr before insert on a for each row begin set new.v = upper(new.v); end */;;\nDELIMITER ;\n");
itrt3_accept('in-app backup routine form', "DROP PROCEDURE IF EXISTS `p`;\nDELIMITER \$\$\nCREATE DEFINER=`u`@`localhost` PROCEDURE `p`(IN x int) BEGIN SELECT x; SELECT 2; END\$\$\nDELIMITER ;\n");
itrt3_accept('CREATE TABLE with engine, generated column, check', "CREATE TABLE `a` (\n  `id` int(11) NOT NULL AUTO_INCREMENT,\n  `g` int(11) GENERATED ALWAYS AS (`id` * 2) VIRTUAL,\n  `v` varchar(10) DEFAULT NULL CHECK (`v` like 'a%'),\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci COMMENT='a.b';\n");
itrt3_accept('CRLF line ends', "INSERT INTO t VALUES (1);\r\n-- c\r\nINSERT INTO t VALUES (2);\r\n");
// an error message on a later chunk carries the right line number (the per-statement line counter is gone)
$bigok = str_repeat("INSERT INTO t VALUES ('x');\n", 100000) . "USE victimdb;\n";
$r = itrt3_run($bigok); if ($r !== null && str_contains($r, 'line 100001')) { echo "ok    line numbers stay right across chunks ($r)\n"; } else { echo "FAIL  line number: " . var_export($r, true) . "\n"; $fail++; }
// linear cost: 250k statements cost about ten times 25k (quadratic would be a hundred times), so a slow CI runner does not fail it
$t0 = microtime(true); itrt3_run(str_repeat("INSERT INTO `t` (`a`,`b`) VALUES (1,'two');\n", 25000)); $limit = max(10.0, 25 * (microtime(true) - $t0));
$t0 = microtime(true); itrt3_run(str_repeat("INSERT INTO `t` (`a`,`b`) VALUES (1,'two');\n", 250000)); $dt = microtime(true) - $t0;
if ($dt < $limit) { printf("ok    250k statements in %.2fs\n", $dt); } else { printf("FAIL  250k statements took %.1fs\n", $dt); $fail++; }
$t0 = microtime(true); $r = itrt3_run('INSERT INTO t VALUES (' . str_repeat('a', 5000000) . ");\n");
if ($r !== null && microtime(true) - $t0 < max(3.0, $limit / 4)) { echo "ok    a 5 MB single word is refused quickly\n"; } else { echo "FAIL  giant word\n"; $fail++; }
exit($fail ? 1 : 0);
