<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT13 lane C: the login_recognition prune in cron/cron.php must never end the cron run when the table is missing (code deployed before DB 2.6.238, or a failed update):
 * '@' does not suppress the mysqli_sql_exception PHP 8.1+ throws. Runs the block taken from the cron source against a scratch DB with the table renamed away, in exception
 * mode like production; also proves the OLD statement form throws there. Scratch DB only. */
$root = dirname(__DIR__);
$m = itrtDb();
$src = (string) file_get_contents($root . '/cron/cron.php');
itrtOk(!preg_match('/^\s*@mysqli_query/m', $src), 'P0: no @mysqli_query is left in cron/cron.php (an @ does not stop mysqli exceptions)');
$s = strpos($src, "try {\n    \$__rr_t = mysqli_query");
$e = $s === false ? false : strpos($src, "error_log('login_recognition prune skipped: ' . \$e->getMessage());\n}\n", $s);
itrtOk($s !== false && $e !== false, 'P1: the guarded prune block is in the cron source');
$block = substr($src, (int) $s, (int) $e - (int) $s) . "error_log('login_recognition prune skipped: ' . \$e->getMessage());\n}\n";
$had = mysqli_num_rows(mysqli_query($m, "SHOW TABLES LIKE 'login_recognition'")) > 0;
mysqli_query($m, "DROP TABLE IF EXISTS login_recognition_r13bak");
if ($had) { mysqli_query($m, "RENAME TABLE login_recognition TO login_recognition_r13bak"); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);   // production default on PHP 8.1+
$threw = false;
try { @mysqli_query($m, "DELETE FROM login_recognition WHERE last_seen < (NOW() - INTERVAL 31 DAY)"); } catch (\Throwable $x) { $threw = true; }
itrtOk($threw, 'P2: BEFORE: the old "@mysqli_query(DELETE ...)" throws when the table is missing (the cron died here)');
$mysqli = $m;
$ok = true; $logfile = tempnam(sys_get_temp_dir(), 'r13log'); $old = ini_set('error_log', $logfile);
try { eval($block); } catch (\Throwable $x) { $ok = false; }
ini_set('error_log', (string) $old);
itrtOk($ok, 'P3: AFTER: the guarded block does not throw with the table missing');
@unlink($logfile);
mysqli_report(MYSQLI_REPORT_OFF);
if ($had) {
    mysqli_query($m, "RENAME TABLE login_recognition_r13bak TO login_recognition");
    mysqli_query($m, "DELETE FROM login_recognition");
    mysqli_query($m, "INSERT INTO login_recognition (user_id, bucket, last_seen) VALUES (987001,'198.51.100.1',NOW()), (987001,'198.51.100.2',NOW() - INTERVAL 60 DAY)");
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    eval($block);
    mysqli_report(MYSQLI_REPORT_OFF);
    $n = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM login_recognition"))[0];
    itrtOk($n === 0, "P4: with the table present the prune still runs (old row and the row of a missing user are removed; left $n)");
}
itrtDone();
