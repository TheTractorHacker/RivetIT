<?php
// deploy/lib/sql_restore.php: splits a dump without changing a byte, turns DEFINER names into CURRENT_USER only in object headers (never in
// data), and lists what the dump creates. The statements below are the shapes mysqldump / mariadb-dump and SHOW CREATE (the in-app zip) write.
// Run: php tests/it_sql_restore.php
require_once __DIR__ . '/support/test_bootstrap.php';
require __DIR__ . '/../deploy/lib/sql_restore.php';
$fail = 0; $ok = function (string $n, bool $c) use (&$fail) { echo ($c ? 'ok   ' : 'FAIL ') . $n . "\n"; $fail += $c ? 0 : 1; };

$d = '`old_user`@`localhost`';
$data = "INSERT INTO `tickets` VALUES (1,'a ticket saying DEFINER=`x`@`y` SQL SECURITY DEFINER;\\n/*!50017 DEFINER=`x`@`y`*/'),(2,'it''s \\' (not) a, tuple'),(3,\"/*\");\n";
$multiline = "INSERT INTO `tickets` (`id`, `body`) VALUES ('4', 'line one\nCREATE DEFINER=`x`@`y` VIEW v AS select 1;\nDELIMITER ;;');\n";
$dump = "/*M!999999\\- enable the sandbox mode */ \n-- MariaDB dump; DEFINER=`c`@`c`\n/*!40101 SET NAMES utf8mb4 */;\n"
    . "DROP TABLE IF EXISTS `tickets`;\nCREATE TABLE `tickets` (\n  `id` int(11) NOT NULL,\n  `body` text COMMENT 'DEFINER=`x`@`y` VIEW;'\n) ENGINE=InnoDB;\n"
    . $data . $multiline
    . "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=$d*/ /*!50003 TRIGGER `t_bi` BEFORE INSERT ON `tickets` FOR EACH ROW\nBEGIN\n  -- it's a comment; DEFINER=`x`@`y`\n  SET NEW.body = CONCAT('DEFINER=`x`@`y`;', NEW.body);\nEND */;;\nDELIMITER ;\n"
    . "DELIMITER ;;\nCREATE DEFINER=$d PROCEDURE `p1`()\nBEGIN SELECT 'DEFINER=`x`@`y`'; END ;;\n"
    . "CREATE DEFINER=`o``dd`@`10.0.0.%` FUNCTION `f1`() RETURNS int(11)\n    DETERMINISTIC\nRETURN 1 ;;\n"
    . "/*!50106 CREATE*/ /*!50117 DEFINER=$d*/ /*!50106 EVENT `e1` ON SCHEDULE EVERY 1 DAY ON COMPLETION NOT PRESERVE ENABLE DO DELETE FROM tickets WHERE id = 0 */ ;;\nDELIMITER ;\n"
    . "/*!50001 DROP VIEW IF EXISTS `v_dump`*/;\n/*!50001 CREATE ALGORITHM=UNDEFINED */\n/*!50013 DEFINER=$d SQL SECURITY DEFINER */\n/*!50001 VIEW `v_dump` AS select 'DEFINER=`x`@`y`' AS `a` */;\n"
    . "DROP VIEW IF EXISTS `v_app`;\nCREATE ALGORITHM=UNDEFINED DEFINER=$d SQL SECURITY DEFINER VIEW `v_app` AS select `id` from `tickets`;\n"
    . "CREATE OR REPLACE SQL SECURITY INVOKER VIEW `v_plain` AS select 1;\n-- Dump completed\n";

$fh = fopen('php://temp', 'w+'); fwrite($fh, $dump); rewind($fh);
$joined = '';
foreach (rivetSqlStatements($fh) as $piece) { $joined .= $piece['sql']; }
$ok('the pieces join back to the dump byte for byte', $joined === $dump);

rewind($fh); $out = fopen('php://temp', 'w+');
$inv = rivetSqlPrepare($fh, $out);
rewind($out); $new = stream_get_contents($out);
// every header definer, and only those: the expected file is the dump with exactly these clauses replaced
$expect = str_replace(["/*!50017 DEFINER=$d*/ /*!50003 TRIGGER", "CREATE DEFINER=$d PROCEDURE", 'CREATE DEFINER=`o``dd`@`10.0.0.%` FUNCTION', "/*!50117 DEFINER=$d*/", "/*!50013 DEFINER=$d SQL", "UNDEFINED DEFINER=$d SQL"],
    ['/*!50017 DEFINER=CURRENT_USER*/ /*!50003 TRIGGER', 'CREATE DEFINER=CURRENT_USER PROCEDURE', 'CREATE DEFINER=CURRENT_USER FUNCTION', '/*!50117 DEFINER=CURRENT_USER*/', '/*!50013 DEFINER=CURRENT_USER SQL', 'UNDEFINED DEFINER=CURRENT_USER SQL'], $dump);
$ok('view, trigger, routine and event definers become CURRENT_USER and nothing else changes', $new === $expect);
$ok('no old account is left in a header', !str_contains($new, 'old_user'));
$ok('rows with DEFINER text are byte for byte', str_contains($new, $data) && str_contains($new, $multiline));
$ok('a second pass changes nothing', rivetSqlRewriteString($new) === $new);
$ok('SHOW CREATE VIEW form (one statement, no delimiter)', rivetSqlRewriteString("CREATE ALGORITHM=UNDEFINED DEFINER=$d SQL SECURITY DEFINER VIEW `v` AS select 1") === 'CREATE ALGORITHM=UNDEFINED DEFINER=CURRENT_USER SQL SECURITY DEFINER VIEW `v` AS select 1');
$ok('a definer written as CURRENT_USER is left alone', rivetSqlRewriteString('CREATE DEFINER=CURRENT_USER() VIEW v AS select 1') === 'CREATE DEFINER=CURRENT_USER() VIEW v AS select 1');

$objects = array_map('array_keys', $inv['objects']);
$ok('objects listed', $objects == ['table' => ['tickets'], 'trigger' => ['t_bi'], 'procedure' => ['p1'], 'function' => ['f1'], 'event' => ['e1'], 'view' => ['v_dump', 'v_app', 'v_plain']]);
$ok('rows counted per table across statements', $inv['rows'] === ['tickets' => 4]);

// a long extended insert: tuples are still counted past the header
$long = 'INSERT INTO `t` (' . implode(',', array_map(fn($i) => "`c$i`", range(1, 80))) . ') VALUES ' . implode(',', array_fill(0, 500, "(1,'),(',NULL)")) . ";\n";
$fh2 = fopen('php://temp', 'w+'); fwrite($fh2, $long . $long); rewind($fh2);
$n = 0; foreach (rivetSqlStatements($fh2) as $p) { $n += $p['rows']; }
$ok('tuples of long inserts', $n === 1000);
$fh3 = fopen('php://temp', 'w+'); fwrite($fh3, "INSERT INTO `t` VALUES ('cut off"); rewind($fh3);
try { foreach (rivetSqlStatements($fh3) as $p) {} $ok('a truncated dump is refused', false); } catch (RuntimeException $e) { $ok('a truncated dump is refused', true); }

$actual = [['table', 'tickets'], ['view', 'v_app'], ['view', 'v_dump'], ['view', 'v_plain'], ['trigger', 't_bi'], ['procedure', 'p1'], ['function', 'f1'], ['event', 'e1']];
$ok('check: a complete database has no problems', rivetSqlCheck($inv, $actual) === []);
$ok('check: a missing view and a short table are named', rivetSqlCheck($inv, array_merge(array_values(array_filter($actual, fn($r) => $r[1] !== 'v_app')), [['rows', 'tickets', '3']])) === ['missing view v_app', 'table tickets has 3 rows, the dump inserts 4']);
$ok('check: the backup object list counts too (a view the dump left out)', rivetSqlCheck($inv, $actual, ['view' => ['rpt_x']]) === ['missing view rpt_x']);
$ok('privileges held on the database, ignoring others', rivetSqlHeldPrivileges(['GRANT USAGE ON *.* TO `u`@`localhost`', 'GRANT SELECT, CREATE VIEW ON `my\\_db`.* TO `u`@`localhost`', 'GRANT DROP ON `other`.* TO `u`@`localhost`'], 'my_db') === 'SELECT, CREATE VIEW');
// the root-side grant rules give what includes/db_privileges.php (the updater's) gives, for the shapes that differ
require __DIR__ . '/../includes/db_privileges.php';
$sets = [
    'exact entry' => ['GRANT USAGE ON *.* TO `u`@`localhost`', 'GRANT SELECT, INSERT ON `my\_db`.* TO `u`@`localhost`'],
    'pattern only' => ['GRANT SELECT, INSERT ON `my%`.* TO `u`@`localhost`'],
    'exact beats pattern' => ['GRANT ALL PRIVILEGES ON `my%`.* TO `u`@`localhost`', 'GRANT SELECT ON `my\_db`.* TO `u`@`localhost`'],
    'no database entry' => ['GRANT USAGE ON *.* TO `u`@`localhost`'],
    'all' => ['GRANT ALL PRIVILEGES ON `my\_db`.* TO `u`@`localhost`'],
];
foreach ($sets as $label => $grants) {
    $theirs = dbViewGrantSql($grants, 'my_db', 'u@localhost');
    preg_match_all('/ON (`[^`]*`)\.\*/', $theirs, $want);
    preg_match_all('/ON (`[^`]*`)\.\*/', rivetSqlGrantSql($grants, 'my_db', 'u@localhost'), $got);
    $views = array_values(array_intersect(rivetSqlMissingPrivileges($grants, 'my_db'), ['CREATE VIEW', 'SHOW VIEW']));
    $ok("grants, $label: same entry and same missing view privileges as the updater",
        $views === dbMissingPrivileges($grants, 'my_db') && ($got[1] === [] ? $views === [] : $got[1] === $want[1]));
}
$ok('a new entry escapes "_"', str_contains(rivetSqlGrantSql($sets['no database entry'], 'my_db', 'u@localhost'), 'ON `my\_db`.* TO `u`@`localhost`;'));
preg_match('/^GRANT ([A-Z, ]+) ON /m', file_get_contents(__DIR__ . '/../deploy/install.sh'), $mm);
$ok('the app privileges are the ones install.sh grants', explode(', ', $mm[1]) === RIVET_SQL_APP_PRIVILEGES);
exit($fail ? 1 : 0);
