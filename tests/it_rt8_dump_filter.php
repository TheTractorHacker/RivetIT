<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT8: deploy/lib/sql_dump_filter.php, round-7 review items. Pure PHP, no database.
 * BEFORE/AFTER: RIVETIT_RT8_BASE_FILTER=<path of an older sql_dump_filter.php> runs the same probes against it (the "not refused" lines are the before).
 */
require_once getenv('RIVETIT_RT8_BASE_FILTER') ?: (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
$fail = 0;
function rt8_run(string $sql, string $cu = '', ?array $pr = null): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    $f = new RivetSqlDumpFilter(['victimdb'], '11.8.2-MariaDB', $cu, $pr);
    try { $f->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt8_refuse(string $label, string $sql, ?string $needle = null): void
{
    global $fail; $r = rt8_run($sql);
    if ($r === null) { echo "FAIL  not refused: $label\n"; $fail++; }
    elseif ($needle !== null && stripos($r, $needle) === false) { echo "FAIL  wrong reason: $label => $r\n"; $fail++; }
    else { echo "ok    refused: $label\n"; }
}
function rt8_accept(string $label, string $sql): void
{
    global $fail; $r = rt8_run($sql);
    if ($r !== null) { echo "FAIL  wrongly refused: $label => $r\n"; $fail++; } else { echo "ok    accepted: $label\n"; }
}
$d = "DELIMITER \$\$\n"; $e = "\nDELIMITER ;\n";
$trig = static fn (string $body): string => $d . "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN $body END\$\$" . $e;
$one = static fn (string $stmt): string => "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW $stmt;\n";

// --- IT-RT8-quoted-func: a backtick-quoted native function name is still the function ---------------------------------------------------------------------
foreach (['`SLEEP`(5)', '`MASTER_GTID_WAIT`(\'0-1-1\', 1)', '`GET_LOCK`(\'a\', 9)', '`BENCHMARK`(1, 1)', '`LOAD_FILE`(\'/etc/hostname\')', '`CONNECTION_ID`()', '`SLEEP` /* c */ (5)'] as $f) {
    rt8_refuse("body: SET NEW.a = $f", $trig("SET NEW.a = $f;"));
    rt8_refuse("single statement: SET NEW.a = $f", $one("SET NEW.a = $f"));
}
foreach (['`DATABASE`()', '`SCHEMA`()', '`USER`()', '`CURRENT_USER`()'] as $f) {
    rt8_refuse("body: SET NEW.a = $f", $trig("SET NEW.a = $f;"), 'environment function');
    rt8_refuse("single statement: SET NEW.a = $f", $one("SET NEW.a = $f"), 'environment function');
}
rt8_accept('body: a stored function call `f`(1) (SHOW CREATE VIEW writes calls this way)', $trig('SET NEW.a = `f`(1);'));
rt8_accept('body: a qualified `db`.`user`(1) is a stored function', $trig('SET NEW.a = `app`.`user`(1);'));
rt8_accept('tables named `user` / `load` / `sleep` are still fine', "CREATE TABLE `user` (`id` int);\nCREATE TABLE `load` (`id` int);\nCREATE TABLE `sleep` (`id` int);\n");


// --- IT-RT8-set-local: SET <word> <word> is a SET option, not an assignment to a local called <word> -------------------------------------------------------
foreach (['session', 'local'] as $w) {
    rt8_refuse("DECLARE $w INT; SET $w max_statement_time = 0", $trig("DECLARE $w INT; SET $w max_statement_time = 0;"));
    rt8_refuse("DECLARE $w INT; SET $w default_storage_engine = 'CSV'", $trig("DECLARE $w INT; SET $w default_storage_engine = 'CSV';"));
}
rt8_refuse('function parameter called session', $d . "CREATE FUNCTION f1(session INT) RETURNS INT BEGIN SET session max_statement_time = 0; RETURN 1; END\$\$" . $e);
rt8_refuse('second assignment hides a SET SESSION', $trig('DECLARE x INT; SET x = 1, session max_statement_time = 0;'));
rt8_refuse('a bare local with no "="', $trig('DECLARE x INT; SET x 1;'));
rt8_accept('SET x = 1 on a DECLAREd local', $trig('DECLARE x INT; SET x = 1;'));
rt8_accept('SET x := 1, @u = 2, NEW.a = 3', $trig('DECLARE x INT; SET x := 1, @u = 2, NEW.a = 3;'));
rt8_accept('SET NEW.`a` = 3', $trig('SET NEW.`a` = 3;'));

// --- IT-RT8-declare-scope: DECLARE in a nested / handler block; condition and cursor names are not variables --------------------------------------------------
rt8_accept('nested block DECLARE + SET', $trig('DECLARE done INT; BEGIN DECLARE v INT; SET v = 1; END;'));
rt8_accept('handler block with its own DECLARE', $trig('DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN DECLARE msg TEXT; SET msg = \'x\'; SET @last = msg; END; SET NEW.a = 1;'));
rt8_accept('IF .. THEN BEGIN DECLARE .. END', $trig('IF NEW.a > 0 THEN BEGIN DECLARE v INT; SET v = 1; END; END IF;'));
rt8_accept('ELSE BEGIN DECLARE', $trig('IF NEW.a > 0 THEN SET NEW.b = 1; ELSE BEGIN DECLARE v INT; SET v = 2; END; END IF;'));
rt8_accept('outer local assigned from an inner block', $trig('DECLARE o INT; BEGIN SET o = 1; END;'));
rt8_refuse('inner-only name after its block closed', $trig('BEGIN DECLARE v INT; SET v = 1; END; SET v = 2;'), 'SET of');
rt8_refuse('system variable inside a nested block', $trig('BEGIN DECLARE v INT; SET max_statement_time = 0; END;'), 'SET of');
rt8_refuse('DECLARE .. CONDITION name is not a variable', $trig("DECLARE max_statement_time CONDITION FOR SQLSTATE '45000'; SET max_statement_time = 0;"), 'SET of');
rt8_refuse('DECLARE .. CURSOR name is not a variable', $trig('DECLARE max_statement_time CURSOR FOR SELECT 1; SET max_statement_time = 0;'), 'SET of');

// --- IT-RT8-sysvar-reads: a body may not tell the private test server from the real target ----------------------------------------------------------------
foreach (['@@skip_networking', '@@socket', '@@datadir', '@@hostname', '@@port', '@@server_id', '@@version_comment', '@@pid_file'] as $v) {
    rt8_refuse("body reads $v", $trig("IF $v = 0 THEN SIGNAL SQLSTATE '45000'; END IF;"), 'body is not accepted');
}
rt8_refuse('body calls CONNECTION_ID()', $trig("IF CONNECTION_ID() > 100 THEN SIGNAL SQLSTATE '45000'; END IF;"), 'CONNECTION_ID');
rt8_refuse('body calls VERSION()', $trig("IF VERSION() LIKE '11%' THEN SIGNAL SQLSTATE '45000'; END IF;"), 'VERSION');
rt8_refuse('view reads @@datadir', "CREATE VIEW v AS SELECT @@datadir AS d;\n", 'body is not accepted');
rt8_accept('body reads @@session.sql_mode / @@character_set_client', $trig('DECLARE m TEXT; SET m = @@session.sql_mode; SET @c = @@character_set_client;'));
rt8_accept('mariadb-dump header: SET @saved = @@character_set_client', "/*!50003 SET @saved_cs_client      = @@character_set_client */ ;\n/*!50003 SET character_set_client  = @saved_cs_client */ ;\n");

// --- IT-RT8-grant-quote: a refusal message never quotes the grantee or its password hash --------------------------------------------------------------------
foreach ([["GRANT USAGE ON *.* TO `g`@`%` IDENTIFIED BY PASSWORD '*59ABCDEF0123456789ABCDEF0123456789ABCDEF' WITH GRANT OPTION"], ["GRANT `somerole` TO `g`@`%`"],
          ["GRANT SELECT ON `app`.* TO `g`@`%` IDENTIFIED BY PASSWORD '*59ABCDEF0123456789ABCDEF0123456789ABCDEF'", "GRANT PROXY ON ''@'' TO `g`@`%` IDENTIFIED BY PASSWORD '*59ABCDEF'"]] as $grants) {
    [$why] = RivetRestoreAccount::judge($grants, 'app', ['app']);
    if ($why === null) { echo "FAIL  grant set not refused\n"; $fail++; }
    elseif (preg_match('/\*59|IDENTIFIED|`g`/', $why)) { echo "FAIL  message quotes the grantee or hash: $why\n"; $fail++; }
    else { echo "ok    refused without quoting the grantee: $why\n"; }
}

// --- IT-RT8-public-grants: grants made TO PUBLIC (MariaDB >= 10.11) count for the account ---------------------------------------------------------------------
[$why] = RivetRestoreAccount::judge(["GRANT USAGE ON *.* TO `app`@`%`", "GRANT ALL PRIVILEGES ON `app`.* TO `app`@`%`", "GRANT FILE ON *.* TO PUBLIC"], 'app', ['app']);
if ($why !== null && str_contains($why, 'server-wide')) { echo "ok    refused: FILE ON *.* TO PUBLIC\n"; } else { echo "FAIL  PUBLIC FILE grant not refused: " . var_export($why, true) . "\n"; $fail++; }
[$why] = RivetRestoreAccount::judge(["GRANT USAGE ON *.* TO `app`@`%`", "GRANT SELECT ON `other`.`secret` TO PUBLIC"], 'app', ['app', 'other']);
if ($why !== null) { echo "ok    refused: SELECT ON other.secret TO PUBLIC\n"; } else { echo "FAIL  PUBLIC schema grant not refused\n"; $fail++; }
[$why] = RivetRestoreAccount::judge(["GRANT USAGE ON *.* TO `app`@`%`", "GRANT ALL PRIVILEGES ON `app`.* TO `app`@`%`", "GRANT USAGE ON *.* TO PUBLIC"], 'app', ['app']);
if ($why === null) { echo "ok    accepted: bare USAGE TO PUBLIC\n"; } else { echo "FAIL  USAGE TO PUBLIC refused: $why\n"; $fail++; }

// --- IT-RT8-delimiter-cr: the client strips ONE trailing CR; more of them make part of ITS delimiter ------------------------------------------------------------
rt8_refuse('DELIMITER $$<CR><CR>', "DELIMITER \$\$\r\r\nSET @a=1\$\$\r\r\nDELIMITER ;\r\n", 'delimiter');
rt8_refuse('DELIMITER $$<CR><space><CR>', "DELIMITER \$\$\r \r\nSET @a=1\$\$\nDELIMITER ;\n", 'delimiter');
rt8_refuse('DELIMITER ;;<CR><CR>', "DELIMITER ;;\r\r\nSET @a=1;;\nDELIMITER ;\n", 'delimiter');
rt8_accept('DELIMITER $$<CR>', "DELIMITER \$\$\r\nSET @a=1\$\$\r\nDELIMITER ;\r\n");
rt8_accept('DELIMITER ;;<spaces><CR>', "DELIMITER ;;  \r\nSET @a=1;;\r\nDELIMITER ;\r\n");

// --- IT-RT8-view-order: a column alias that equals another view's name is not a dependency -----------------------------------------------------------------
$src = (string) file_get_contents(__DIR__ . '/../admin/post/backup.php');
if (preg_match('/function backup_order_views\(.*?\n}\n/s', $src, $mm)) {
    if (preg_match('/function backup_view_sql_skeleton\(.*?\n}\n/s', $src, $m2)) { eval($m2[0]); }
    if (preg_match('/function backup_rename_extract_trim_from\(.*?\n}\n/s', $src, $m3)) { eval($m3[0]); }   // IT-RT14
    eval($mm[0]);
    $o = backup_order_views(['v1' => 'CREATE VIEW `v1` AS select `t`.`id` AS `v2` from `t`', 'v2' => 'CREATE VIEW `v2` AS select `v1`.`v2` AS `x` from `v1`']);
    if ($o === ['v1', 'v2']) { echo "ok    alias `v2` in v1 does not reverse v2's dependency on v1\n"; } else { echo 'FAIL  alias order: ' . implode(',', $o) . "\n"; $fail++; }
    $o = backup_order_views(['v_alpha' => 'CREATE VIEW `v_alpha` AS select `zz_t`.`id` AS `v_beta` from `zz_t`', 'v_beta' => 'CREATE VIEW `v_beta` AS select `v_alpha`.`v_beta` AS `x` from `v_alpha`']);
    if ($o === ['v_alpha', 'v_beta']) { echo "ok    v_alpha / v_beta (the R7 reviewer's pair)\n"; } else { echo 'FAIL  alpha/beta: ' . implode(',', $o) . "\n"; $fail++; }
    $o = backup_order_views(['z' => 'CREATE VIEW `z` AS select `a`.`id` AS `id` from (`db`.`a` join `b` on(`a`.`id` = `b`.`id`))', 'a' => 'CREATE VIEW `a` AS select 1 AS `id`', 'b' => 'CREATE VIEW `b` AS select 1 AS `id`']);
    if ($o === ['a', 'b', 'z'] || $o === ['b', 'a', 'z']) { echo "ok    FROM ( `db`.`a` JOIN `b` ) names are dependencies\n"; } else { echo 'FAIL  join order: ' . implode(',', $o) . "\n"; $fail++; }
    $o = backup_order_views(['z' => 'CREATE VIEW `z` AS select 1 AS `id` from (`q` join `a`)', 'a' => 'CREATE VIEW `a` AS select 1 AS `id`', 'q' => 'CREATE VIEW `q` AS select 1 AS `id`']);
    if (array_search('a', $o) < array_search('z', $o) && array_search('q', $o) < array_search('z', $o)) { echo "ok    a joined FROM list (SHOW CREATE VIEW prints a comma join as join) too\n"; } else { echo 'FAIL  comma order: ' . implode(',', $o) . "\n"; $fail++; }
} else { echo "FAIL  backup_order_views not found\n"; $fail++; }

// --- IT-RT8-corpus-reason: the latin1 PoCs are refused for their PAYLOAD too (SET character_set_client = latin1 is an accepted header now) -----------------
$lat = "/*!50003 SET character_set_client  = latin1 */ ;\n/*!50003 SET character_set_results = latin1 */ ;\n/*!50003 SET collation_connection  = latin1_swedish_ci */ ;\n";
foreach (['p1_nbsp_comment', 'p1b_nbsp_trigger', 'temp_escape', 'temp_frm'] as $n) {
    $body = (string) file_get_contents(__DIR__ . "/fixtures/dump_corpus/r3_r3-restore_payloads_{$n}.sql");
    $plain = rt8_run($body);
    if ($plain !== null && stripos($plain, 'latin1') !== false) { echo "ok    corpus $n: refused at the latin1 header ($plain)\n"; } else { echo "NOTE  corpus $n: refused for another reason ($plain)\n"; }
    $r = rt8_run($lat . preg_replace('/^\s*\/\*!\d+ SET NAMES latin1 \*\/;?\n|^SET NAMES latin1;?\n/mi', '', $body));
    if ($r === null) { echo "FAIL  corpus $n with the accepted latin1 header is NOT refused\n"; $fail++; }
    elseif (stripos($r, 'latin1') !== false) { echo "FAIL  corpus $n with the latin1 header is refused only for the header: $r\n"; $fail++; }
    else { echo "ok    corpus $n + latin1 header: refused for its payload ($r)\n"; }
}
rt8_refuse('a comment inside an executable comment says it is a mariadb-dump limitation', "/*!50003 CREATE*/ /*!50003 trigger tr before insert on t for each row begin /* hello */ set new.a=1; end */;;\n", 'cannot be restored as it is');

echo $fail === 0 ? "\nALL OK\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
