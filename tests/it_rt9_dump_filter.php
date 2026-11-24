<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT9: deploy/lib/sql_dump_filter.php, round-8 review items. Pure PHP, no database.
 *   - the statement sink: the checker's own scan splits the file the way the mysql client does (the setup wizard imports exactly those statements)
 *   - body / view reads narrowed to what the import itself pins; UUID_SHORT, DATABASE() in views, GET DIAGNOSTICS refused
 *   - quoted-function refusal only where a call can be (a prefix index or a foreign key to a table named `version` is a legitimate shape)
 * BEFORE/AFTER: RIVETIT_RT9_BASE_FILTER=<path of an older sql_dump_filter.php> runs the same probes against it (the sink probes are skipped there).
 */
$base = getenv('RIVETIT_RT9_BASE_FILTER') ?: '';
require_once $base !== '' ? $base : (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt9_run(string $sql, ?array &$stmts = null): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB');
    if ($stmts !== null) { $f->setStatementSink(function (string $s) use (&$stmts): void { $stmts[] = $s; }); }
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt9_refuse(string $label, string $sql, ?string $needle = null): void
{
    global $fail; $r = rt9_run($sql);
    if ($r === null) { echo "FAIL  not refused: $label\n"; $fail++; }
    elseif ($needle !== null && stripos($r, $needle) === false) { echo "FAIL  wrong reason: $label => $r\n"; $fail++; }
    else { echo "ok    refused: $label\n"; }
}
function rt9_accept(string $label, string $sql): void
{
    global $fail; $r = rt9_run($sql);
    if ($r !== null) { echo "FAIL  wrongly refused: $label => $r\n"; $fail++; } else { echo "ok    accepted: $label\n"; }
}
$d = "DELIMITER \$\$\n"; $e = "\nDELIMITER ;\n";
$trig = static fn (string $body): string => $d . "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN $body END\$\$" . $e;
$one = static fn (string $stmt): string => "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW $stmt;\n";

// --- IT-RT9-body-reads: only what the import pins -----------------------------------------------------------------------------------------------------------
foreach (['@@collation_database', '@@collation_server', '@@character_set_database', '@@character_set_server', '@@character_set_system', '@@character_set_filesystem'] as $v) {
    rt9_refuse("body reads $v", $trig("IF $v <> 'x' THEN SET NEW.a = 1; END IF;"), 'not accepted');
    rt9_refuse("single statement reads $v", $one("SET NEW.a = $v"), 'not accepted');
}
foreach (['@@sql_mode', '@@time_zone', '@@character_set_client', '@@collation_connection', '@@character_set_results', '@@character_set_connection', '@@foreign_key_checks'] as $v) {
    rt9_accept("body reads $v", $trig("SET NEW.a = $v;"));
}
foreach (['UUID_SHORT()', '`UUID_SHORT`()'] as $f) {
    rt9_refuse("body: SET NEW.a = $f", $trig("SET NEW.a = $f;"));
    rt9_refuse("single statement: SET NEW.a = $f", $one("SET NEW.a = $f"));
}
rt9_refuse('a view reading DATABASE()', "CREATE VIEW v AS select database() AS d from t;\n", 'view body');
rt9_refuse('a view reading `USER`()', "CREATE VIEW v AS select `USER`() AS d from t;\n", 'view body');
rt9_refuse('a view reading CURRENT_USER()', "CREATE VIEW v AS select current_user() AS d from t;\n", 'view body');
rt9_refuse('a view reading UUID_SHORT()', "CREATE VIEW v AS select uuid_short() AS d from t;\n");
rt9_accept('a view with DEFINER=CURRENT_USER() in its header', "CREATE ALGORITHM=UNDEFINED DEFINER=CURRENT_USER() SQL SECURITY DEFINER VIEW v AS select `t`.`a` AS `a` from `t`;\n");
rt9_accept('a view calling ordinary functions', "CREATE VIEW v AS select concat(`t`.`a`, 'x') AS d, now() AS n from `t`;\n");
rt9_refuse('GET DIAGNOSTICS in a body (its error text names the schema)', $trig("DECLARE m TEXT; DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN GET DIAGNOSTICS CONDITION 1 m = MESSAGE_TEXT; END; SET NEW.a = 1;"), 'diagnostics');
rt9_accept('SIGNAL ... SET MESSAGE_TEXT (a message only) still passes', $trig("IF NEW.a < 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'negative'; END IF;"));

// --- IT-RT9-quoted-shapes: not a call ---------------------------------------------------------------------------------------------------------------------
rt9_accept('prefix index on a column named `version`', "CREATE TABLE `t` (\n  `version` varchar(40) DEFAULT NULL,\n  KEY `k` (`version`(10))\n) ENGINE=InnoDB;\n");
rt9_accept('foreign key to a table named `version`', "CREATE TABLE `t` (\n  `v` int,\n  CONSTRAINT `fk` FOREIGN KEY (`v`) REFERENCES `version` (`id`)\n) ENGINE=InnoDB;\n");
rt9_accept('INSERT column list with a column named `user`', "INSERT INTO `t` (`user`, `database`) VALUES ('a','b');\n");
rt9_refuse('a quoted call inside a trigger is still refused', $trig("SET NEW.a = `VERSION`();"), 'VERSION');

// --- IT-RT9-message: the executable-comment refusal says what is true ---------------------------------------------------------------------------------------
$r = rt9_run("/*!50003 CREATE*/ /*!50003 trigger tr before insert on t for each row begin /* hello */ set new.a=1; end */;;\n");
if ($r !== null && str_contains($r, 'cannot be restored as it is') && str_contains($r, '--comments') && !str_contains($r, 'cannot load that file either')) { echo "ok    the comment-in-executable-comment refusal names the plain client, not every server\n"; }
else { echo "FAIL  message: " . var_export($r, true) . "\n"; $fail++; }

// --- IT-RT9-sink: the checker's own statement boundaries ----------------------------------------------------------------------------------------------------
if ($base === '') {
    $cases = [
        'a "-- x;" line is a comment, so the statement goes on' => ["DROP TABLE IF EXISTS `zz1` -- x;\nSET @@session.max_statement_time=0;\n", 1],
        'two plain statements' => ["DROP TABLE IF EXISTS `a`;\nCREATE TABLE `a` (`x` int);\n", 2],
        'semicolons and "--" inside a string stay in it' => ["INSERT INTO `a` VALUES ('x; -- y;\nz');\nINSERT INTO `a` VALUES (2);\n", 2],
        'comment-only gaps are not statements' => ["-- one\n;\n-- two\n", 0],
        'a last statement without a delimiter' => ["INSERT INTO `a` VALUES (1);\nINSERT INTO `a` VALUES (2)", 2],
        'DELIMITER blocks' => [$d . "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; SET NEW.b = 2; END\$\$" . $e . "INSERT INTO `a` VALUES (1);\n", 2],
    ];
    foreach ($cases as $label => [$sql, $n]) {
        $got = []; $r = rt9_run($sql, $got);
        if ($r === null && count($got) === $n) { echo "ok    sink: $label (" . count($got) . ")\n"; } else { echo "FAIL  sink: $label => " . var_export($r, true) . ' got ' . count($got) . " want $n\n"; $fail++; }
    }
    $got = []; rt9_run("DROP TABLE IF EXISTS `zz1` -- x;\nSET @@session.max_statement_time=0;\n", $got);
    if (count($got) === 1 && str_contains($got[0], 'SET @@session.max_statement_time=0')) { echo "ok    sink: the PoC line pair is ONE statement (the server then fails it as a syntax error; nothing hidden runs)\n"; } else { echo "FAIL  sink PoC: " . json_encode($got) . "\n"; $fail++; }
    $got = []; rt9_run($d . "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; END\$\$" . $e, $got);
    if (count($got) === 1 && !str_contains($got[0], '$$') && str_ends_with($got[0], 'END') && !str_contains($got[0], 'DELIMITER')) { echo "ok    sink: no delimiter text and no DELIMITER line in a statement\n"; } else { echo "FAIL  sink delimiter: " . json_encode($got) . "\n"; $fail++; }
    // a statement bigger than a read chunk (1 MB) and the statement after it
    $big = str_repeat('a', 3 * 1024 * 1024);
    $got = []; $r = rt9_run("INSERT INTO `a` VALUES ('$big');\nINSERT INTO `a` VALUES (2);\n", $got);
    if ($r === null && count($got) === 2 && strlen($got[0]) === strlen($big) + 27 && str_contains($got[1], '(2)')) { echo "ok    sink: a 3 MB statement across chunk edges arrives whole, the next one intact\n"; } else { echo "FAIL  sink big: " . var_export($r, true) . ' ' . count($got) . ' ' . strlen($got[0] ?? '') . "\n"; $fail++; }
    // the sink only ever sees a statement AFTER it passed the checks
    $got = []; $r = rt9_run("INSERT INTO `a` VALUES (1);\nGRANT ALL ON *.* TO 'x'@'%';\n", $got);
    if ($r !== null && count($got) === 1) { echo "ok    sink: a refused statement never reaches the sink\n"; } else { echo "FAIL  sink order: " . json_encode($got) . "\n"; $fail++; }
}
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
