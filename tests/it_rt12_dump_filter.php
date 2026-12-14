<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT12: deploy/lib/sql_dump_filter.php. Pure PHP. BEFORE: RIVETIT_RT12_BASE_FILTER=<3ccb57380 sql_dump_filter.php>.
 *  - isTableCreate is exactly CREATE [OR REPLACE] [TEMPORARY] TABLE (a routine with TABLE in its first tokens no longer keeps 200000 tokens: CPU DoS)
 *  - DEFAULT uuid()/sys_guid() are refused again (the host MAC is in a v1 UUID; a CHECK/trigger can branch on it); uuid_v4/uuid_v7 stay accepted
 *  - bodies refuse BINLOG_GTID_POS / IS_USED_LOCK / IS_FREE_LOCK / CONVERT_TZ / COLLATION / CHARSET / COERCIBILITY / WSREP_*, quoted too
 *  - DROP TABLE IF EXISTS a, 1 / a, EXISTS are refused by the checker (the server refuses them after the wizard's drop-all)
 */
$base = getenv('RIVETIT_RT12_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt12_run(string $sql): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB');
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt12_refuse(string $l, string $sql): void { global $fail; $r = rt12_run($sql); if ($r === null) { echo "FAIL  not refused: $l\n"; $fail++; } else { echo "ok    refused: $l\n"; } }
function rt12_accept(string $l, string $sql): void { global $fail; $r = rt12_run($sql); if ($r !== null) { echo "FAIL  wrongly refused: $l => $r\n"; $fail++; } else { echo "ok    accepted: $l\n"; } }

// 1. UUID tell
rt12_refuse('DEFAULT uuid() + CHECK on the node (uuidtell)', "CREATE TABLE `zz_u` (`id` int, `u` char(36) DEFAULT uuid(), CONSTRAINT `c_host` CHECK (substr(`u`,25,12) <> '0e43328f652f'));\nINSERT INTO `zz_u` (`id`) VALUES (1);\n");
rt12_refuse('DEFAULT sys_guid()', "CREATE TABLE `t` (`u` char(36) DEFAULT sys_guid());\n");
rt12_accept('DEFAULT uuid_v4()', "CREATE TABLE `t` (`u` uuid DEFAULT uuid_v4());\n");

// 2. isTableCreate
$body = str_repeat("SET @a = 1; ", 1); $many = str_repeat('SET @a = 1 ', 6000);
rt12_refuse('CREATE PROCEDURE with TABLE in the first tokens and > 4096 tokens is refused as too long', "CREATE PROCEDURE `p`() DROP TABLE `x` $many;\n");
$t0 = microtime(true);
rt12_run("CREATE PROCEDURE `p`() DROP TABLE `x` " . str_repeat('SET @a = 1 ', 12000) . ";\n");
$el = microtime(true) - $t0;
if ($el > 3.0) { echo "FAIL  big procedure took {$el}s\n"; $fail++; } else { echo "ok    big procedure refused in " . round($el, 2) . "s\n"; }
rt12_accept('CREATE OR REPLACE TEMPORARY TABLE still a table create', "CREATE OR REPLACE TEMPORARY TABLE `t` (`a` int);\n");

// 3. body functions
$trig = static fn (string $e): string => "DELIMITER ;;\nCREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN IF $e THEN SET NEW.`v` = 1; END IF; END ;;\nDELIMITER ;\n";
foreach (["BINLOG_GTID_POS('a',1) IS NULL", "IS_USED_LOCK('x') IS NULL", "IS_FREE_LOCK('x') = 1", "CONVERT_TZ('2020-01-01 00:00:00','UTC','Europe/Paris') IS NULL", "COLLATION('a') = 'utf8mb4_general_ci'", "CHARSET('a') = 'utf8mb4'", "COERCIBILITY('a') = 4", "WSREP_LAST_SEEN_GTID() = ''", "`BINLOG_GTID_POS`('a',1) IS NULL", "`CONVERT_TZ`('a','b','c') IS NULL"] as $e) {
    rt12_refuse("trigger body: $e", $trig($e));
}
rt12_accept('a plain trigger still passes', $trig("NEW.`a` > 1"));
rt12_accept('DEFAULT CHARSET=utf8mb4 table option is not the CHARSET() function', "CREATE TABLE `t` (`a` int) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n");

// 4. DROP lists
rt12_accept('DROP TABLE IF EXISTS a, b', "DROP TABLE IF EXISTS `a`, `b`;\n");
rt12_refuse('DROP TABLE IF EXISTS c, 1', "DROP TABLE IF EXISTS `c`, 1;\n");
rt12_refuse('DROP TABLE IF EXISTS c, EXISTS', "DROP TABLE IF EXISTS `c`, EXISTS;\n");
rt12_refuse('DROP TABLE IF EXISTS 1', "DROP TABLE IF EXISTS 1;\n");
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
