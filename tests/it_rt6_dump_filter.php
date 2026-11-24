<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT6: deploy/lib/sql_dump_filter.php, round-5 review items. Pure PHP, no database.
 *   - no executable comment (/*! or /*M!) inside a view / trigger / routine body; outside bodies /*M!100616 only for a target known to be MariaDB >= 10.6.16
 *     (otherwise only the two exact mariadb-dump NOTE_VERBOSITY lines); the MySQL-only markers stay refused
 *   - SET inside a body assigns only NEW.col, @user vars, parameters and the outermost block's DECLAREs (not max_statement_time, default_storage_engine,
 *     CHARACTER SET / CHARSET, STATEMENT, SESSION ...), single-statement bodies included; no DATABASE() / USER() style function in a body
 *   - nested THEN/ELSE/DO/LOOP/REPEAT BEGIN blocks, END FOR and "BEGIN lbl: BEGIN" are accepted (aliases stay refused)
 *   - DELIMITER right after an executable comment / the sandbox header is refused; INSERT values need commas; SQL_MODE -1; COLLATION_CONNECTION allowlist
 *   - DEFINER / object privileges of the restoring account; the SHOW GRANTS allowlist (RivetRestoreAccount); the BIT(64) literal of the in-app backup
 * The hostile dumps themselves live in tests/fixtures/dump_corpus/r6_*.sql (all must be refused; it_rt5_dump_corpus.php runs them).
 */
require_once __DIR__ . '/../deploy/lib/sql_dump_filter.php';
$fail = 0;
function rt6_run(string $sql, string $ver = '', string $cu = '', ?array $pr = null): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    try { (new RivetSqlDumpFilter(['victimdb'], $ver, $cu, $pr))->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt6_refuse(string $label, string $sql, ?string $needle = null, string $ver = '', string $cu = '', ?array $pr = null): void
{
    global $fail; $r = rt6_run($sql, $ver, $cu, $pr);
    if ($r === null) { echo "FAIL  not refused: $label\n"; $fail++; }
    elseif ($needle !== null && stripos($r, $needle) === false) { echo "FAIL  wrong reason: $label => $r\n"; $fail++; }
    else { echo "ok    refused: $label\n"; }
}
function rt6_accept(string $label, string $sql, string $ver = '', string $cu = '', ?array $pr = null): void
{
    global $fail; $r = rt6_run($sql, $ver, $cu, $pr);
    if ($r !== null) { echo "FAIL  wrongly refused: $label => $r\n"; $fail++; } else { echo "ok    accepted: $label\n"; }
}
$d = "DELIMITER \$\$\n"; $e = "\nDELIMITER ;\n";
$trig = static fn (string $body): string => $d . "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN $body END\$\$" . $e;
$proc = static fn (string $body, string $params = ''): string => $d . "CREATE PROCEDURE p($params) BEGIN $body END\$\$" . $e;

// --- executable comments --------------------------------------------------------------------------------------------------------------------------
foreach (['50717', '80000', '80016', '40101'] as $v) {
    rt6_refuse("trigger body with /*!$v", $trig("SET NEW.a=1; /*!$v BEGIN */ SET NEW.a=2; END; CREATE DATABASE pwned; /*!$v END */"), 'executable comment inside');
    rt6_refuse("routine body with /*!$v", $proc("SELECT 1; /*!$v BEGIN */ SELECT 2; END; CREATE DATABASE pwned; /*!$v END */"), 'executable comment inside');
}
rt6_refuse('trigger body with /*M!100616 (mcomment.sql)', $trig("SET NEW.a=1; /*M!100616 BEGIN */ SET NEW.a=2; END; CREATE DATABASE pwned; /*M!100616 END */"), 'executable comment inside');
rt6_refuse('trigger body with /*M!100616 even on a new MariaDB', $trig("SET NEW.a=1; /*M!100616 SET NEW.a=2 */;"), 'executable comment inside', '11.8.2-MariaDB');
rt6_refuse('view body with an executable comment', "CREATE VIEW v AS SELECT 1 /*!80000 + 1 */;\n", 'executable comment inside');
rt6_accept('mariadb-dump / mysqldump trigger wrapper (the body sits inside ONE comment)', "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `a` BEFORE INSERT ON `t` FOR EACH ROW BEGIN SET NEW.a=1; END */;;\nDELIMITER ;\n");
rt6_accept('mysqldump view wrapper', "/*!50001 CREATE ALGORITHM=UNDEFINED */ /*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */ /*!50001 VIEW `v` AS select 1 AS `x` */;\n");
$hdr = "/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;\n/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;\n";
rt6_accept('the two exact mariadb-dump NOTE_VERBOSITY lines, server version unknown', $hdr);
rt6_accept('... and on MySQL', $hdr, '8.0.36');
$m = "/*M!100616 SET @a=1 */;\n";
rt6_refuse('/*M!100616 SET @a=1 with the version unknown', $m, 'only accepted');
rt6_refuse('... on MySQL 8', $m, 'only accepted', '8.0.36');
rt6_refuse('... on MariaDB 10.5.25 (Debian 11)', $m, 'only accepted', '10.5.25-MariaDB-0+deb11u1');
rt6_refuse('... on MariaDB 10.6.15', $m, 'only accepted', '10.6.15-MariaDB');
rt6_accept('... on MariaDB 10.6.16', $m, '10.6.16-MariaDB');
rt6_accept('... on MariaDB 11.8', $m, '11.8.6-MariaDB-5ubuntu0.1');
rt6_accept('... on MariaDB 10.11 behind the 5.5.5- replication prefix', $m, '5.5.5-10.11.6-MariaDB-1');
foreach ([['11.8.2-MariaDB', true], ['10.6.16-MariaDB', true], ['10.6.15-MariaDB', false], ['8.0.36', false], ['', false], ['garbage-MariaDB', false], ['10.11.6', false]] as [$v, $want]) {
    if (RivetSqlDumpFilter::mariaAtLeast($v, '10.6.16') !== $want) { echo "FAIL  mariaAtLeast('$v')\n"; $fail++; } else { echo "ok    mariaAtLeast('$v') = " . ($want ? 'true' : 'false') . "\n"; }
}
rt6_refuse('the MySQL-only marker is still refused outside a body', "/*!80000 COMMIT */ CREATE DATABASE x;\n", 'executable comment', '11.8.2-MariaDB');

// --- DELIMITER after a comment the client keeps in its buffer -------------------------------------------------------------------------------------
rt6_refuse('DELIMITER after the sandbox header', "/*M!999999\\- enable the sandbox mode */\nDELIMITER \$\$\nCOMMIT \$\$\nDELIMITER ;\n", 'DELIMITER');
rt6_refuse('DELIMITER after a token-less executable comment', "/*!40101 */\nDELIMITER \$\$\nCOMMIT \$\$\nDELIMITER ;\n", 'DELIMITER');
rt6_accept('DELIMITER after a finished statement', "/*!40101 SET @a=1 */;\nDELIMITER \$\$\nCOMMIT\$\$\nDELIMITER ;\n");

// --- SET inside bodies --------------------------------------------------------------------------------------------------------------------------
foreach ([
    'max_statement_time' => 'SET max_statement_time = 0;', 'SESSION max_statement_time' => 'SET SESSION max_statement_time = 0;', 'LOCAL' => 'SET LOCAL max_statement_time = 0;',
    'lock_wait_timeout' => 'SET lock_wait_timeout = 100000;', 'default_storage_engine' => "SET default_storage_engine = 'CSV';", 'SET STATEMENT' => 'SET STATEMENT max_statement_time=0 FOR SELECT 1;',
    'SET CHARACTER SET' => 'SET CHARACTER SET gbk;', 'SET CHARSET' => 'SET CHARSET gbk;', 'a list ending in a system variable' => 'SET NEW.a = 1, max_statement_time = 0;',
    'a system variable hidden behind INSERT()' => "IF INSERT('a',1,1,'b') = 'b' THEN SET max_statement_time = 0; END IF;",
    'an inner DECLARE does not cover the outer block' => 'SET v = 1; BEGIN DECLARE v INT; SET v = 2; END;',
] as $label => $body) {
    rt6_refuse("SET in a trigger body: $label", $trig($body), 'inside a trigger/routine body');
}
rt6_refuse('single-statement trigger: SET a system variable', "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW SET max_statement_time = 0;\n", 'inside a trigger/routine body');
rt6_accept('single-statement trigger: SET NEW.a', "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW SET NEW.a = 1;\n");
rt6_accept('SET NEW.col, @user variable', $trig('SET NEW.a = 1, @x = NEW.a + 1;'));
rt6_accept('parameters, DECLAREd variables, UPDATE ... SET col', $proc('DECLARE v INT DEFAULT 0; SET v = a + 1, @x = v; UPDATE t SET c = v WHERE id = a; INSERT INTO t SET c = 1;', 'IN a INT'));
rt6_accept('SIGNAL ... SET MESSAGE_TEXT', $trig("IF NEW.a < 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'neg'; END IF;"));
rt6_accept('a column called user', $trig('SET NEW.user = 1;'));
rt6_refuse('DATABASE() in a body', $trig("IF DATABASE() LIKE 'rcheck%' THEN SET NEW.a = 1; END IF;"), 'DATABASE');
rt6_refuse('USER() in a body', $trig('SET NEW.u = USER();'), 'user function');
rt6_refuse('CURRENT_USER in a body', $trig('SET NEW.u = CURRENT_USER;'), 'user function');
rt6_accept('CURRENT_USER in the DEFINER clause', "CREATE DEFINER=CURRENT_USER TRIGGER a BEFORE INSERT ON t FOR EACH ROW SET NEW.a = 1;\n");

// --- nested blocks ---------------------------------------------------------------------------------------------------------------------------------
rt6_accept('IF .. THEN BEGIN .. END; END IF', $trig('IF NEW.a > 1 THEN BEGIN SET NEW.a = 1; END; END IF;'));
rt6_accept('IF .. THEN .. ELSE BEGIN .. END; END IF', $trig('IF NEW.a > 1 THEN SET NEW.a = 1; ELSE BEGIN SET NEW.a = 2; END; END IF;'));
rt6_accept('ELSEIF .. THEN BEGIN', $trig('IF NEW.a > 1 THEN SET NEW.a = 1; ELSEIF NEW.a < 0 THEN BEGIN SET NEW.a = 0; END; END IF;'));
rt6_accept('WHILE .. DO BEGIN', $proc('DECLARE i INT DEFAULT 0; WHILE i < 3 DO BEGIN SET i = i + 1; END; END WHILE;'));
rt6_accept('LOOP BEGIN', $proc('DECLARE i INT DEFAULT 0; lp: LOOP BEGIN SET i = i + 1; END; IF i > 2 THEN LEAVE lp; END IF; END LOOP lp;'));
rt6_accept('REPEAT BEGIN', $proc('DECLARE i INT DEFAULT 0; REPEAT BEGIN SET i = i + 1; END; UNTIL i > 2 END REPEAT;'));
rt6_accept('FOR .. DO .. END FOR', $proc('FOR i IN 1..3 DO INSERT INTO t VALUES (i); END FOR;'));
rt6_accept('BEGIN lbl: BEGIN', $proc('lbl: BEGIN SELECT 1; END lbl;'));
rt6_accept('a nested block after the first BEGIN', $proc('BEGIN SELECT 1; END;'));
rt6_refuse('CASE WHEN .. THEN begin ELSE .. END stays an alias (chained statement refused)', $proc('SELECT CASE WHEN 1 THEN begin ELSE 2 END; END; CREATE DATABASE pw; BEGIN SELECT 1;'));
rt6_refuse('THEN begin END (alias) hides the real END', $proc('SELECT CASE WHEN 1 THEN begin END; END; CREATE DATABASE pw; BEGIN SELECT 1;'));
rt6_refuse('a chained statement after the real END is still refused', $proc('IF 1 THEN BEGIN SELECT 1; END; END IF; END; CREATE DATABASE pw; BEGIN SELECT 1;'));

// --- INSERT / SET shapes ---------------------------------------------------------------------------------------------------------------------------
rt6_refuse('VALUES (1 2 3)', "INSERT INTO t VALUES (1 2 3);\n", 'missing');
rt6_refuse("VALUES ('a' 'b')", "INSERT INTO t VALUES ('a' 'b');\n", 'missing');
rt6_refuse('VALUES (1 -2)', "INSERT INTO t VALUES (1 -2);\n", 'sign');
rt6_accept('every literal shape a dump writes', "INSERT INTO t VALUES (1,-2,1.5,1E-5,2.5E+3,.5,_binary 'x',X'ab',b'101',N'x',NULL,NOW(),CURRENT_TIMESTAMP(6),'a'),(2,3,4,5,6,7,8,9,10,11,12,13,14,15);\n");
rt6_refuse('SET SQL_MODE = -1', "SET SQL_MODE = -1;\n", 'plain string literal');
rt6_refuse('SET COLLATION_CONNECTION = 28', "SET COLLATION_CONNECTION = 28;\n", 'collation');
rt6_refuse('SET COLLATION_CONNECTION = gbk_chinese_ci', "SET COLLATION_CONNECTION = gbk_chinese_ci;\n", 'collation');
rt6_refuse("SET NAMES utf8mb4 COLLATE gbk_chinese_ci", "SET NAMES utf8mb4 COLLATE gbk_chinese_ci;\n", 'collation');
rt6_accept('utf8 collations', "SET collation_connection = utf8mb4_general_ci;\nSET collation_connection = 'utf8mb4_unicode_ci';\nSET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;\n");

// --- DEFINER / object privileges of the confined account ------------------------------------------------------------------------------------------------
$tr = "CREATE DEFINER=`root`@`localhost` TRIGGER a BEFORE INSERT ON t FOR EACH ROW SET NEW.a = 1;\n";
rt6_refuse('DEFINER is another account', $tr, 'DEFINER root@localhost', '', 'itflow@localhost', ['ALL']);
rt6_accept('DEFINER is the restoring account', str_replace('`root`', '`itflow`', $tr), '', 'itflow@LOCALHOST', ['TRIGGER']);
rt6_refuse('no TRIGGER privilege', str_replace('`root`', '`itflow`', $tr), 'no TRIGGER privilege', '', 'itflow@localhost', ['SELECT', 'INSERT']);
rt6_accept('ALL covers it', str_replace('`root`', '`itflow`', $tr), '', 'itflow@localhost', ['ALL']);
rt6_refuse('no CREATE VIEW privilege', "CREATE VIEW v AS SELECT 1;\n", 'CREATE VIEW', '', '', ['SELECT']);
rt6_refuse('no CREATE ROUTINE privilege', $proc('SELECT 1;'), 'CREATE ROUTINE', '', '', ['SELECT']);
rt6_accept('a dump that only sets session variables needs no privilege', "SET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nCOMMIT;\n", '', 'itflow@localhost', []);
// IT-RT7: tables / rows need CREATE / INSERT too (the account used to be checked only for TRIGGER / CREATE VIEW / CREATE ROUTINE)
rt6_refuse('tables and rows need CREATE and INSERT', "CREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n", 'CREATE', '', 'itflow@localhost', []);
rt6_accept('the same dump when the privileges are not being checked (privileged restore)', $tr);

// --- SHOW GRANTS allowlist -------------------------------------------------------------------------------------------------------------------------------
$judge = static function (array $g, string $db = 'rivetit', array $schemas = ['information_schema', 'rivetit']): array { return RivetRestoreAccount::judge($g, $db, $schemas); };
$confined = static function (string $label, array $g, ?string $needle = null, array $schemas = ['information_schema', 'rivetit'], string $db = 'rivetit') use ($judge): void {
    global $fail; [$why] = $judge($g, $db, $schemas);
    if ($why !== null) { echo "FAIL  wrongly refused: $label => $why\n"; $fail++; } else { echo "ok    confined: $label\n"; }
};
$refused = static function (string $label, array $g, string $db = 'rivetit', array $schemas = ['information_schema', 'rivetit']) use ($judge): void {
    global $fail; [$why] = $judge($g, $db, $schemas);
    if ($why === null) { echo "FAIL  not refused: $label\n"; $fail++; } else { echo "ok    refused: $label ($why)\n"; }
};
$u = "TO `itflow`@`localhost` IDENTIFIED BY PASSWORD '*ABC'";
$confined('install.sh account', ["GRANT USAGE ON *.* $u", 'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES, CREATE TEMPORARY TABLES ON `rivetit`.* TO `itflow`@`localhost`']);
$confined('ALL PRIVILEGES on the schema', ['GRANT USAGE ON *.* TO `u`@`h`', 'GRANT ALL PRIVILEGES ON `rivetit`.* TO `u`@`h`']);
$confined('an escaped underscore in the schema name', ['GRANT ALL PRIVILEGES ON `my\_db`.* TO `u`@`h`'], null, ['information_schema', 'my_db', 'myXdb_other'], 'my_db');
$confined('table and routine grants inside the target', ['GRANT SELECT (a, b) ON `rivetit`.`t` TO `u`@`h`', 'GRANT EXECUTE ON PROCEDURE `rivetit`.`p` TO `u`@`h`']);
$refused('server-wide privileges', ['GRANT ALL PRIVILEGES ON *.* TO `u`@`h`']);
$refused('SUPER on *.*', ['GRANT SUPER ON *.* TO `u`@`h`']);
$refused('USAGE WITH GRANT OPTION', ['GRANT USAGE ON *.* TO `u`@`h` WITH GRANT OPTION']);
$refused('GRANT OPTION on the schema', ['GRANT ALL PRIVILEGES ON `rivetit`.* TO `u`@`h` WITH GRANT OPTION']);
$refused('a default role (role_u)', ['GRANT USAGE ON *.* TO `u`@`h`', 'GRANT `r_admin` TO `u`@`h`', "SET DEFAULT ROLE `r_admin` FOR `u`@`h`"]);
$refused('a wildcard database grant (`%`.*)', ['GRANT ALL PRIVILEGES ON `%`.* TO `u`@`h`']);
$refused('the old test shape rt5\_scratch%', ['GRANT ALL PRIVILEGES ON `rt5\_scratch%`.* TO `u`@`h`'], 'rt5_scratch_cmd');
$refused('another schema as well (multi_u)', ['GRANT ALL ON `rivetit`.* TO `u`@`h`', 'GRANT ALL ON `victimdb`.* TO `u`@`h`']);
$refused('the mysql schema', ['GRANT ALL ON `rivetit`.* TO `u`@`h`', 'GRANT SELECT, INSERT, UPDATE, DELETE ON `mysql`.* TO `u`@`h`']);
$refused('an unescaped underscore that also matches another schema', ['GRANT ALL ON `my_db`.* TO `u`@`h`'], 'my_db', ['information_schema', 'my_db', 'myXdb']);
$confined('an unescaped underscore that matches nothing else', ['GRANT ALL ON `my_db`.* TO `u`@`h`'], null, ['information_schema', 'my_db'], 'my_db');
$refused('PROXY', ["GRANT PROXY ON ''@'' TO `u`@`h`"]);
[, $p] = $judge(['GRANT USAGE ON *.* TO `u`@`h`', 'GRANT SELECT, TRIGGER, CREATE VIEW ON `rivetit`.* TO `u`@`h`', 'GRANT SELECT (x) ON `rivetit`.`t` TO `u`@`h`']);
if ($p === ['SELECT', 'TRIGGER', 'CREATE VIEW']) { echo "ok    the schema privileges are reported\n"; } else { echo 'FAIL  privileges: ' . json_encode($p) . "\n"; $fail++; }

// --- the BIT(64) literal of the in-app backup -------------------------------------------------------------------------------------------------------
$src = (string) file_get_contents(__DIR__ . '/../admin/post/backup.php');
if (preg_match('/function backup_bit_literal\(.*?\n}\n/s', $src, $mm)) {
    eval($mm[0]);
    foreach (['18446744073709551615' => str_repeat('1', 64), '9223372036854775808' => '1' . str_repeat('0', 63), '9223372036854775807' => str_repeat('1', 63), '21' => '10101', '0' => '0', '1' => '1', '18446744073709551614' => str_repeat('1', 63) . '0'] as $dec => $bits) {
        if (backup_bit_literal((string) $dec) === "b'$bits'") { echo "ok    BIT literal for $dec\n"; } else { echo "FAIL  BIT literal for $dec => " . backup_bit_literal((string) $dec) . "\n"; $fail++; }
    }
    if (rt6_run("INSERT INTO t VALUES (" . backup_bit_literal('18446744073709551615') . ");\n") === null) { echo "ok    the filter accepts a 64-bit bit literal\n"; } else { echo "FAIL  64-bit literal refused\n"; $fail++; }
} else { echo "FAIL  backup_bit_literal not found\n"; $fail++; }

echo $fail === 0 ? "ALL PASS\n" : "FAILURES: $fail\n";
exit($fail === 0 ? 0 : 1);
