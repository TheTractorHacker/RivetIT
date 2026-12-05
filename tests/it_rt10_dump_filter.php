<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT10: deploy/lib/sql_dump_filter.php, round-9 review items. Pure PHP, no database.
 *   - CREATE TABLE expressions (DEFAULT / generated column / CHECK): quoted and bare environment functions refused (the round-9 "only in a body" gap)
 *   - a view selecting CURRENT_USER / CURRENT_ROLE without parentheses
 *   - @@time_zone / @@collation_connection no longer readable in a body (not pinned by the import)
 *   - legitimate shapes: INSERT INTO `user` (...) in a trigger, SET on a ROW variable field, a table with a column called `version`
 * BEFORE/AFTER: RIVETIT_RT10_BASE_FILTER=<path of an older sql_dump_filter.php> runs the same probes against it.
 */
$base = getenv('RIVETIT_RT10_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt10_run(string $sql): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB');
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt10_refuse(string $label, string $sql): void
{
    global $fail; $r = rt10_run($sql);
    if ($r === null) { echo "FAIL  not refused: $label\n"; $fail++; } else { echo "ok    refused: $label\n"; }
}
function rt10_accept(string $label, string $sql): void
{
    global $fail; $r = rt10_run($sql);
    if ($r !== null) { echo "FAIL  wrongly refused: $label => $r\n"; $fail++; } else { echo "ok    accepted: $label\n"; }
}
$d = "DELIMITER \$\$\n"; $e = "\nDELIMITER ;\n";
$trig = static fn (string $body): string => $d . "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN $body END\$\$" . $e;
$tab = static fn (string $col): string => "CREATE TABLE `t` (\n  `a` int(11) DEFAULT NULL,\n  $col\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;\n";

// --- table expressions -------------------------------------------------------------------------------------------------------------------------------------
foreach (['DEFAULT (USER())', 'DEFAULT (CURRENT_USER)', 'DEFAULT (CURRENT_USER())', 'DEFAULT (`CONNECTION_ID`())', 'DEFAULT (`UUID_SHORT`())', 'DEFAULT (`VERSION`())',
          'DEFAULT (database())', 'DEFAULT (concat(uuid(), 1))', 'DEFAULT (IF(USER() LIKE \'rcheck%\',1,1/0))', 'DEFAULT (UNIX_TIMESTAMP()-((`UUID_SHORT`()>>24)&4294967295))'] as $x) {
    rt10_refuse("column $x", $tab("`b` int(11) $x,"));
    rt10_refuse("generated column AS $x", $tab("`b` bigint(20) GENERATED ALWAYS AS " . preg_replace('/^DEFAULT /', '', $x) . " VIRTUAL,"));
}
rt10_refuse('CHECK (DATABASE() = x)', $tab("`b` int(11) DEFAULT NULL, CONSTRAINT `ck` CHECK (database() = 'x')"));
rt10_refuse('CHECK with quoted `CONNECTION_ID`()', $tab("`b` int(11) DEFAULT NULL, CONSTRAINT `ck` CHECK (`b` < `CONNECTION_ID`())"));
rt10_refuse('PARTITION BY with a quoted call', "CREATE TABLE `t` (`a` int) ENGINE=InnoDB PARTITION BY HASH (`CONNECTION_ID`()) PARTITIONS 2;\n");
rt10_accept('DEFAULT current_timestamp()', $tab("`b` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),"));
rt10_accept('DEFAULT NULL / literal / CHECK json_valid', $tab("`b` longtext DEFAULT NULL CHECK (json_valid(`b`)),"));
rt10_accept('column called `version` with prefix index', "CREATE TABLE `t` (\n  `version` varchar(40) DEFAULT NULL,\n  `user` int DEFAULT 3,\n  KEY `k` (`version`(10)),\n  KEY `k2` (`user`)\n) ENGINE=InnoDB;\n");
rt10_accept('foreign key to a table named `version`', "CREATE TABLE `t` (\n  `v` int DEFAULT NULL,\n  CONSTRAINT `fk` FOREIGN KEY (`v`) REFERENCES `version` (`id`)\n) ENGINE=InnoDB;\n");
rt10_accept('column named `database` / `user` after a DEFAULT column', "CREATE TABLE `t` (\n  `a` int DEFAULT 1,\n  `user` int DEFAULT NULL,\n  `database` varchar(5) DEFAULT 'x',\n  `schema` int\n) ENGINE=InnoDB;\n");

// --- views ---------------------------------------------------------------------------------------------------------------------------------------------------
foreach (['CURRENT_USER', 'CURRENT_ROLE()', 'SESSION_USER', 'SYSTEM_USER', 'current_user'] as $f) {
    rt10_refuse("view selecting $f", "CREATE VIEW vcu AS select $f AS u from t;\n");
}
rt10_accept('view with DEFINER=CURRENT_USER in the header', "CREATE ALGORITHM=UNDEFINED DEFINER=CURRENT_USER SQL SECURITY DEFINER VIEW v AS select `t`.`a` AS `a` from `t`;\n");
rt10_accept('view column named `current_user`', "CREATE VIEW v AS select `t`.`current_user` AS `x` from `t`;\n");
rt10_refuse('trigger body CURRENT_ROLE()', $trig("SET NEW.a = CURRENT_ROLE();"));

// --- @@ reads ------------------------------------------------------------------------------------------------------------------------------------------------
foreach (['@@time_zone', '@@collation_connection'] as $v) {
    rt10_refuse("body reads $v", $trig("SET NEW.a = $v;"));
}
rt10_accept('body reads @@sql_mode', $trig("SET NEW.a = @@sql_mode;"));

// --- legitimate bodies that used to be refused ----------------------------------------------------------------------------------------------------------------
foreach (['`user`', '`database`', '`schema`', 'user', 'database', 'schema'] as $tn) {
    rt10_accept("trigger INSERT INTO $tn (col)", $trig("INSERT INTO $tn (`id`) VALUES (NEW.a);"));
}
rt10_refuse('trigger SELECT USER() INTO @x', $trig("SELECT USER() INTO @x;"));
rt10_refuse('trigger VALUES (USER())', $trig("INSERT INTO log (`u`) VALUES (USER());"));
rt10_accept('SET on a ROW variable field', $trig("DECLARE r ROW (a INT, b INT); SET r.a = 1; SET NEW.a = r.a;"));
rt10_refuse('SET on a system variable still refused', $trig("SET max_statement_time = 0;"));
rt10_refuse('SET session.x still refused', $trig("SET session.max_statement_time = 0;"));

// --- DROP / LOCK TABLES exact shapes (the server refuses the rest after the drops) ---------------------------------------------------------------------------
rt10_accept('DROP TABLE IF EXISTS `x`', "DROP TABLE IF EXISTS `x`;\n");
rt10_accept('DROP VIEW x', "DROP VIEW `x`;\n");
rt10_accept('DROP TRIGGER IF EXISTS `x`', "DROP TRIGGER IF EXISTS `x`;\n");
rt10_refuse('DROP TABLE with a trailing statement fragment', "DROP TABLE IF EXISTS `zz1` -- x\nSET SESSION foo = 1;\n");
rt10_refuse('DROP TABLE a, b', "DROP TABLE `a`, `b`;\n");
rt10_refuse('DROP TABLE IF EXISTS `x` CASCADE', "DROP TABLE IF EXISTS `x` CASCADE;\n");
rt10_refuse('DROP TABLE without a name', "DROP TABLE;\n");
rt10_accept('LOCK TABLES `x` WRITE', "LOCK TABLES `x` WRITE;\n");
rt10_accept('LOCK TABLES a READ LOCAL, b LOW_PRIORITY WRITE', "LOCK TABLES `a` READ LOCAL, `b` LOW_PRIORITY WRITE;\n");
rt10_refuse('LOCK TABLES junk', "LOCK TABLES `x` WRITE junk;\n");
rt10_refuse('LOCK TABLES trailing comma', "LOCK TABLES `x` WRITE,;\n");

echo $fail === 0 ? "PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
