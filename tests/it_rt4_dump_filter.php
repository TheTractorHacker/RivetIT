<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT4 (M4 / IT-DELTA-10 residuals, round-3 review p1, p3, p4, p6, p8, p10, p13): deploy/lib/sql_dump_filter.php tokenizer desyncs and semantic gaps.
 * Pure PHP, no database. Each hostile dump is a case the red team ran against a real server; the positives are what the backup tools write. */
require_once __DIR__ . '/../deploy/lib/sql_dump_filter.php';
$fail = 0;
function rt4_run(string $sql, array $deny = ['victimdb', '1db']): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    try { (new RivetSqlDumpFilter($deny))->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt4_refuse(string $label, string $sql, ?string $needle = null): void
{
    global $fail; $r = rt4_run($sql);
    if ($r === null) { echo "FAIL  not refused: $label\n"; $fail++; }
    elseif ($needle !== null && stripos($r, $needle) === false) { echo "FAIL  wrong reason: $label => $r\n"; $fail++; }
    else { echo "ok    refused: $label\n"; }
}
function rt4_accept(string $label, string $sql): void
{
    global $fail; $r = rt4_run($sql);
    if ($r !== null) { echo "FAIL  wrongly refused: $label => $r\n"; $fail++; } else { echo "ok    accepted: $label\n"; }
}

// p10 / p13: "@x$$" used to be one variable token, hiding the "$$" delimiter the client splits at
rt4_refuse('p10 @x$$ hides the delimiter', "DELIMITER \$\$\nINSERT INTO t SET a=@x\$\$ CREATE DATABASE pwned_j \$\$\nDELIMITER ;\n");
rt4_refuse('p13 ON DUPLICATE KEY UPDATE a = @x$$', "DELIMITER \$\$\nINSERT INTO t VALUES (1,2) ON DUPLICATE KEY UPDATE a = @x\$\$ USE victimdb; CREATE DATABASE pwned_dollar \$\$\nDELIMITER ;\n");
rt4_refuse('a $ inside a user variable name', "SET @a\$b = 1;\n", 'user variable');
rt4_refuse('@x$$ in a routine statement', "DELIMITER \$\$\nSET @x = 1\$\$ DROP DATABASE victimdb \$\$\nDELIMITER ;\n");
// p1 / p1b: latin1 reads 0xA0 as whitespace, so "--" + 0xA0 is a comment there
rt4_refuse('p1 latin1 NBSP comment', "SET NAMES latin1;\nINSERT INTO t VALUES ('p1','x') --\xA0 '\n; INSERT INTO victimdb.users VALUES (1,'x'); CREATE DATABASE pwned_p1; -- '\n;\n", '0x80');
rt4_refuse('p1b NBSP between words', "SET NAMES latin1;\nUSE\xA0victimdb;\n", '0x80');
rt4_accept('a high byte inside a string and a `name` is fine', "INSERT INTO `t\xc3\xa9` VALUES ('caf\xc3\xa9 \xa0');\n");
// p4: @@global in a trigger/function body, and function calls in INSERT VALUES
rt4_refuse('p4 trigger body SET @@global.init_connect', "DELIMITER \$\$\nCREATE TRIGGER trg BEFORE INSERT ON trg_t FOR EACH ROW BEGIN SET @@global.init_connect = 'INSERT INTO x VALUES (1)'; END\$\$\nDELIMITER ;\n", '@@global');
rt4_refuse('SET @@GLOBAL at top level', "SET @@GLOBAL.sql_mode = '';\n", 'global');
rt4_refuse('@@persist', "SET @@persist.x = 1;\n");
rt4_refuse('a session system variable inside a body', "DELIMITER \$\$\nCREATE TRIGGER trg BEFORE INSERT ON t FOR EACH ROW BEGIN SET @@sql_mode = ''; END\$\$\nDELIMITER ;\n", 'system variable');
rt4_refuse('INSERT VALUES calls a function', "INSERT INTO t VALUES (1, p4func());\n", 'not a literal');
rt4_refuse('INSERT VALUES calls SLEEP', "INSERT INTO t VALUES (SLEEP(5));\n");
rt4_refuse('INSERT VALUES uses a user variable', "INSERT INTO t VALUES (@a);\n");
rt4_refuse('INSERT ... SET form', "INSERT INTO t SET a = 1;\n", 'VALUES');
rt4_refuse('REPLACE ... SET form', "REPLACE INTO t SET a = f();\n");
rt4_refuse('function call after the 4096th token', 'INSERT INTO t VALUES (' . implode(',', array_fill(0, 6000, '1')) . ", f());\n");
rt4_refuse('DEFAULT(col) call', "INSERT INTO t VALUES (DEFAULT(a));\n");
rt4_accept('literal rows: strings, numbers, hex, bit, introducers, signs, NULL', "INSERT INTO `t` (`a`,`b`) VALUES (1,-2.5e-3),(NULL,'x\\'y'),(0x41,X'4142'),(b'1',_binary 'z'),(_utf8mb4'q',TRUE),(DEFAULT,+7);\nREPLACE INTO t VALUES ('r');\n");
// p3: a digit-led schema name was never checked against the deny list
rt4_refuse('p3 1db.users in a trigger body', "DELIMITER \$\$\nCREATE TRIGGER trg BEFORE INSERT ON trg_t FOR EACH ROW BEGIN INSERT INTO 1db.users VALUES (1,'p3'); END\$\$\nDELIMITER ;\n", '1db');
rt4_refuse('digit-led schema in a view', "CREATE VIEW v AS select * from 1db.users;\n", '1db');
// p6: loadable UDF
rt4_refuse('p6 CREATE FUNCTION ... SONAME', "CREATE FUNCTION p6udf RETURNS STRING SONAME 'ha_connect.so';\n", 'SONAME');
// p8: "*/" behind a backslash inside a string in an executable comment
rt4_refuse('p8 \\*/ in an exec comment string', "/*M!100616 INSERT INTO t VALUES ('\\*/ DO 1; CREATE DATABASE pwned_p8; -- ','x') */;\n", '*');
rt4_refuse('p8 unescaped */ in an exec comment string', "/*M!100616 SET @a = 'x*/ DO 1' */;\n");
// IT-DELTA-10 item 1: a DELIMITER-wrapped routine chunk may not chain more statements after the body, or end early
$hdr = "DELIMITER \$\$\n";
$ftr = "\nDELIMITER ;\n";
rt4_refuse('routine then a second statement', $hdr . "CREATE PROCEDURE p() BEGIN SELECT 1; END; CREATE DATABASE pwned_chain\$\$" . $ftr, 'closing END');
rt4_refuse('routine body alias BEGIN ends the CREATE early', $hdr . "CREATE PROCEDURE p() SELECT 1 begin; CREATE DATABASE pwned_alias; end\$\$" . $ftr);
rt4_refuse('alias BEGIN after ")"', $hdr . "CREATE PROCEDURE p() SELECT f() begin; CREATE DATABASE pwned_alias2; END\$\$" . $ftr);
rt4_refuse('single-statement body with a ";" after it', $hdr . "CREATE PROCEDURE p() SELECT 1; CREATE DATABASE pwned_single\$\$" . $ftr);
rt4_refuse('trigger single statement then more', $hdr . "CREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW SET NEW.a = 1; CREATE DATABASE pwned_trg\$\$" . $ftr);
rt4_refuse('extra BEGIN alias inside the body hides the real END', $hdr . "CREATE PROCEDURE p() BEGIN SELECT 1 begin; END; CREATE DATABASE pwned_depth; BEGIN END\$\$" . $ftr);
rt4_refuse('CASE expression with an alias BEGIN', $hdr . "CREATE PROCEDURE p() BEGIN SELECT CASE WHEN 1 THEN begin ELSE 0 END; END; CREATE DATABASE pwned_case; BEGIN END\$\$" . $ftr);
rt4_refuse('statement before the BEGIN', $hdr . "CREATE FUNCTION f() RETURNS int RETURN 1; CREATE DATABASE pwned_fn; BEGIN END\$\$" . $ftr);
rt4_accept('procedure with nested IF / CASE / WHILE blocks', $hdr . "CREATE DEFINER=`u`@`h` PROCEDURE `p`(IN a int(11), OUT b varchar(20) CHARSET utf8mb4) COMMENT 'x' READS SQL DATA BEGIN IF a > 1 THEN SET b = 'x'; ELSE SET b = 'y'; END IF; CASE a WHEN 1 THEN SET a = 2; END CASE; WHILE a < 3 DO SET a = a + 1; END WHILE; SELECT CASE WHEN a = 1 THEN 1 ELSE 0 END; END\$\$" . $ftr);
rt4_accept('function in the in-app form', $hdr . "CREATE DEFINER=`u`@`localhost` FUNCTION `f`(x int) RETURNS varchar(20) CHARSET utf8mb4 COLLATE utf8mb4_general_ci DETERMINISTIC BEGIN RETURN 'a'; END\$\$" . $ftr);
rt4_accept('trigger with BEGIN ... END and a nested block', $hdr . "CREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW BEGIN IF NEW.a IS NULL THEN SET NEW.a = 0; END IF; END\$\$" . $ftr);
rt4_accept('single-statement trigger and function (no ";" inside)', $hdr . "CREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW SET NEW.a = 1\$\$\nCREATE FUNCTION f() RETURNS int RETURN 1\$\$" . $ftr);
rt4_accept('mysqldump trigger form under ;;', "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr BEFORE INSERT ON a FOR EACH ROW BEGIN SET NEW.v = UPPER(NEW.v); END */;;\nDELIMITER ;\n");
// the in-app backup's trigger form (admin/post/backup.php wraps a trigger body in DELIMITER \$\$ since IT-RT4)
rt4_accept('in-app backup trigger form', "DROP TRIGGER IF EXISTS `tg`;\nDELIMITER \$\$\nCREATE DEFINER=`u`@`localhost` TRIGGER `tg` BEFORE INSERT ON `a` FOR EACH ROW BEGIN SET NEW.v = 1; SET NEW.w = 2; END\$\$\nDELIMITER ;\n\n");
rt4_accept('clock defaults as values', "INSERT INTO t VALUES (CURRENT_TIMESTAMP, NOW(), current_timestamp(6), CURDATE());\n");
rt4_refuse('SLEEP is not a clock', "INSERT INTO t VALUES (NOW(SLEEP(2)));\n");
rt4_accept('un-prefixed sandbox header of mid-2024 mariadb-dump', "/*!999999\\- enable the sandbox mode */ \n-- MariaDB dump\nINSERT INTO t VALUES (1);\n");
rt4_refuse('an un-prefixed 999999 comment that is not the sandbox line', "/*!999999 USE victimdb */;\n");
rt4_refuse('SLEEP / BENCHMARK / GET_LOCK in a view or body', "CREATE VIEW v AS select sleep(5) AS s;\n", 'SLEEP');
rt4_refuse('GET_LOCK', "DELIMITER \$\$\nCREATE FUNCTION f() RETURNS int RETURN GET_LOCK('a', 9)\$\$\nDELIMITER ;\n", 'GET_LOCK');
rt4_accept('the words are fine inside strings and `names`', "INSERT INTO `sleep` VALUES ('benchmark get_lock sleep');\n");
exit($fail ? 1 : 0);
