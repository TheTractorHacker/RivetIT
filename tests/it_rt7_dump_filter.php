<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT7: deploy/lib/sql_dump_filter.php + admin/post/backup.php, round-5 review items left after it-rt-all6. Pure PHP, no database.
 *   - COMMIT / ROLLBACK / BEGIN / START TRANSACTION / UNLOCK TABLES are exactly those statements (no "AND CHAIN", "TO SAVEPOINT", "WORK" ...)
 *   - DELIMITER $$<TAB> is refused (the client's delimiter would include the TAB)
 *   - blocking functions (MASTER_GTID_WAIT ...) are refused
 *   - SET character_set_client = latin1 (mariadb-dump's per-object header over a latin1 connection) is accepted; SET NAMES latin1 stays refused
 *   - a plain @@session read in a body or view is accepted; every write of a system variable stays refused
 *   - every statement type needs its privilege on the target schema (CREATE / INSERT / DROP / ALTER / LOCK TABLES / INDEX ...), SQL_LOG_BIN is refused for a confined account
 *   - the DEFINER accounts of the dump are listed (definers())
 *   - the in-app backup writes a view after the views it selects from
 * BEFORE/AFTER: RIVETIT_RT7_BASE_FILTER=<path of the previous deploy/lib/sql_dump_filter.php> runs the accept/refuse probes against it too.
 */
require_once __DIR__ . '/../deploy/lib/sql_dump_filter.php';
$fail = 0;
function rt7_run(string $sql, string $cu = '', ?array $pr = null, ?RivetSqlDumpFilter &$f = null): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB', $cu, $pr);
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt7_refuse(string $label, string $sql, ?string $needle = null, string $cu = '', ?array $pr = null): void
{
    global $fail; $r = rt7_run($sql, $cu, $pr);
    if ($r === null) { echo "FAIL  not refused: $label\n"; $fail++; }
    elseif ($needle !== null && stripos($r, $needle) === false) { echo "FAIL  wrong reason: $label => $r\n"; $fail++; }
    else { echo "ok    refused: $label\n"; }
}
function rt7_accept(string $label, string $sql, string $cu = '', ?array $pr = null): void
{
    global $fail; $r = rt7_run($sql, $cu, $pr);
    if ($r !== null) { echo "FAIL  wrongly refused: $label => $r\n"; $fail++; } else { echo "ok    accepted: $label\n"; }
}
$d = "DELIMITER \$\$\n"; $e = "\nDELIMITER ;\n";
$trig = static fn (string $body): string => $d . "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN $body END\$\$" . $e;

// --- exact transaction statements ---------------------------------------------------------------------------------------------------------------------
foreach (['COMMIT', 'ROLLBACK', 'BEGIN', 'START TRANSACTION', 'UNLOCK TABLES'] as $ok) { rt7_accept($ok, "$ok;\n"); }
foreach (['COMMIT AND CHAIN', 'COMMIT RELEASE', 'COMMIT WORK', 'ROLLBACK TO SAVEPOINT x', 'ROLLBACK AND NO CHAIN', 'BEGIN WORK', 'START TRANSACTION READ WRITE',
          'START TRANSACTION WITH CONSISTENT SNAPSHOT', 'UNLOCK TABLES t', 'UNLOCK TABLE x'] as $bad) { rt7_refuse($bad, "$bad;\n", 'exactly'); }
rt7_accept('UNLOCK TABLE (singular, exactly)', "UNLOCK TABLE;\n");

// --- DELIMITER with a trailing TAB ----------------------------------------------------------------------------------------------------------------------
rt7_refuse('DELIMITER $$<TAB>', "DELIMITER \$\$\t\nSET @a=1\$\$\nDELIMITER ;\n", 'delimiter');
rt7_refuse('DELIMITER ;;<TAB>', "DELIMITER ;;\t\nSET @a=1;;\nDELIMITER ;\n");
rt7_accept('DELIMITER <TAB>$$<CR> (blanks before the argument are fine)', "DELIMITER\t\$\$\r\nSET @a=1\$\$\r\nDELIMITER ;\r\n");
rt7_accept('DELIMITER $$<spaces>', "DELIMITER \$\$   \nSET @a=1\$\$\nDELIMITER ;\n");

// --- blocking functions ---------------------------------------------------------------------------------------------------------------------------------
foreach (["SET NEW.a = MASTER_GTID_WAIT('0-1-1', 99999);", "SET NEW.a = MASTER_POS_WAIT('f', 1, 99);", "SET NEW.a = SOURCE_POS_WAIT('f', 1, 99);", "SET NEW.a = WAIT_FOR_EXECUTED_GTID_SET('x');", "SET NEW.a = SLEEP(9);"] as $b) {
    rt7_refuse('body: ' . substr($b, 14, 24), $trig($b));
}

// --- latin1 --------------------------------------------------------------------------------------------------------------------------------------------
$lat = "/*!50003 SET @saved_cs_client      = @@character_set_client */ ;\n/*!50003 SET @saved_cs_results     = @@character_set_results */ ;\n/*!50003 SET @saved_col_connection = @@collation_connection */ ;\n"
     . "/*!50003 SET character_set_client  = latin1 */ ;\n/*!50003 SET character_set_results = latin1 */ ;\n/*!50003 SET collation_connection  = latin1_swedish_ci */ ;\n"
     . "/*!50003 SET character_set_client  = @saved_cs_client */ ;\n/*!50003 SET character_set_results = @saved_cs_results */ ;\n/*!50003 SET collation_connection  = @saved_col_connection */ ;\n";
rt7_accept("mariadb-dump's latin1 header shape", $lat);
rt7_refuse('SET NAMES latin1 stays refused', "SET NAMES latin1;\n");
rt7_refuse('gbk stays refused', "/*!50003 SET character_set_client = gbk */ ;\n");
rt7_refuse('a gbk collation stays refused', "SET collation_connection = gbk_chinese_ci;\n");
rt7_refuse('a high byte outside a string still refused after latin1', "/*!50003 SET character_set_client = latin1 */ ;\nUSE\xA0victimdb;\n");

// --- @@ reads ------------------------------------------------------------------------------------------------------------------------------------------
rt7_accept('trigger body reads @@session.sql_mode', $trig('SET @m = @@session.sql_mode;'));
rt7_accept('view reads @@sql_mode', "CREATE VIEW `v` AS select @@sql_mode AS `m`;\n");
rt7_refuse('body assigns @@max_statement_time', $trig('SET @@max_statement_time = 0;'));
rt7_refuse('body assigns max_statement_time', $trig('SET max_statement_time = 0;'));
rt7_refuse('body reads @@global.x', $trig('SET @m = @@global.sql_mode;'));
rt7_refuse('body SET STATEMENT', $trig('SET STATEMENT max_statement_time=0 FOR SELECT 1;'));

// --- statement privileges -------------------------------------------------------------------------------------------------------------------------------
$full = "SET FOREIGN_KEY_CHECKS=0;\nDROP TABLE IF EXISTS `t`;\nCREATE TABLE `t` (`id` int);\nLOCK TABLES `t` WRITE;\nALTER TABLE `t` DISABLE KEYS;\nINSERT INTO `t` VALUES (1);\nALTER TABLE `t` ENABLE KEYS;\nUNLOCK TABLES;\nCOMMIT;\n";
rt7_accept('install.sh shaped account runs a plain table dump', $full, 'itflow@localhost', ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'DROP', 'REFERENCES', 'LOCK TABLES']);
foreach (['CREATE', 'INSERT', 'DROP', 'ALTER', 'LOCK TABLES', 'SELECT'] as $miss) {
    $all = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'DROP', 'REFERENCES', 'LOCK TABLES'];
    rt7_refuse("no $miss privilege", $full, $miss, 'itflow@localhost', array_values(array_diff($all, [$miss])));
}
rt7_refuse('REPLACE needs DELETE', "REPLACE INTO `t` VALUES (1);\n", 'DELETE', '', ['INSERT']);
rt7_refuse('CREATE INDEX needs INDEX', "CREATE INDEX i ON `t` (`a`);\n", 'INDEX', '', ['CREATE']);
rt7_refuse('DROP TRIGGER needs TRIGGER', "DROP TRIGGER IF EXISTS `x`;\n", 'TRIGGER', '', ['DROP']);
rt7_refuse('DROP PROCEDURE needs ALTER ROUTINE', "DROP PROCEDURE IF EXISTS `x`;\n", 'ALTER ROUTINE', '', ['DROP']);
rt7_refuse('SET SQL_LOG_BIN for a confined account', "SET SQL_LOG_BIN=0;\n", 'SQL_LOG_BIN', '', ['ALL']);
rt7_accept('SET SQL_LOG_BIN when no account is judged (privileged restore)', "SET SQL_LOG_BIN=0;\n");
rt7_accept('ALL covers everything', $full, 'itflow@localhost', ['ALL']);
rt7_accept('no account judged: no privilege check at all', $full);

// --- DEFINER accounts of the dump ------------------------------------------------------------------------------------------------------------------------
rt7_run($d . "CREATE DEFINER=`app`@`DB.Local` TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; END\$\$" . $e . "CREATE DEFINER=`o'x`@`%` VIEW `v` AS select 1 AS `x`;\nCREATE VIEW `w` AS select 1 AS `x`;\n", '', null, $f);
$got = $f->definers(); sort($got);
if ($got === ["app@db.local", "o'x@%"]) { echo "ok    definers() lists every DEFINER (host lower-cased, none for an object without one)\n"; } else { echo 'FAIL  definers: ' . json_encode($got) . "\n"; $fail++; }

// --- view order of the in-app backup ----------------------------------------------------------------------------------------------------------------------
$src = (string) file_get_contents(__DIR__ . '/../admin/post/backup.php');
if (preg_match('/function backup_order_views\(.*?\n}\n/s', $src, $mm)) {
    if (preg_match('/function backup_view_sql_skeleton\(.*?\n}\n/s', $src, $m2)) { eval($m2[0]); }
    if (preg_match('/function backup_rename_extract_trim_from\(.*?\n}\n/s', $src, $m3)) { eval($m3[0]); }   // IT-RT14
    eval($mm[0]);
    $sql = ['a_top' => 'CREATE VIEW `a_top` AS select * from `b_mid`', 'b_mid' => 'CREATE VIEW `b_mid` AS select * from `c_base` join `t`', 'c_base' => 'CREATE VIEW `c_base` AS select 1', 'd_free' => 'CREATE VIEW `d_free` AS select 2'];
    $o = backup_order_views($sql);
    if ($o === ['c_base', 'b_mid', 'a_top', 'd_free']) { echo "ok    views are written after the views they select from\n"; } else { echo 'FAIL  order: ' . implode(',', $o) . "\n"; $fail++; }
    $cy = backup_order_views(['x' => 'v `y`', 'y' => 'v `x`']);
    if (count($cy) === 2) { echo "ok    a cycle does not loop\n"; } else { echo "FAIL  cycle\n"; $fail++; }
    $num = backup_order_views(['1' => 'v', '2' => 'v `1`']);
    if ($num === ['1', '2']) { echo "ok    numeric view names\n"; } else { echo 'FAIL  numeric ' . json_encode($num) . "\n"; $fail++; }
} else { echo "FAIL  backup_order_views not found\n"; $fail++; }

// --- BEFORE: the same probes against the previous filter -------------------------------------------------------------------------------------------------
$base = getenv('RIVETIT_RT7_BASE_FILTER');
if (is_string($base) && is_file($base)) {
    $probes = ['COMMIT AND CHAIN;' => 'accepted', "DELIMITER \$\$\t\nSET @a=1\$\$\nDELIMITER ;\n" => 'accepted', $trig("SET NEW.a = MASTER_GTID_WAIT('0-1-1', 99999);") => 'accepted'];
    foreach ($probes as $sql => $_) {
        $f = tempnam(sys_get_temp_dir(), 'rt7'); file_put_contents($f, $sql);
        $rc = 0; exec('php ' . escapeshellarg($base) . ' ' . escapeshellarg($f) . ' 2>&1', $o2, $rc); @unlink($f);
        echo ($rc === 0 ? "note  BEFORE: previous filter ACCEPTS " : "note  BEFORE: previous filter refuses ") . json_encode(substr($sql, 0, 40)) . "\n";
    }
}

echo $fail === 0 ? "ALL PASS\n" : "FAILURES: $fail\n";
exit($fail === 0 ? 0 : 1);
