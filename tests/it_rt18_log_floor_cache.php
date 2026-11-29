<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT18 lane A: the logs window floor (a ~40-query binary search) is remembered for 20 s in Redis, so an unauthenticated flood of portal-reset requests (which count the
 * 15-minute window for every request, real account or not: no oracle) stops paying the search on every request. A remembered floor is only ever LOWER than the true one, so a count
 * never misses a row. Private DB (DSC_SOCK) and a private Redis. */
$root = dirname(__DIR__);
$r = rivetitTestStartRedis();
if ($r === null) { fwrite(STDERR, "SKIP: no redis-server\n"); exit(77); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "DELETE FROM logs");
mysqli_query($m, "INSERT INTO logs (log_type, log_action, log_description, log_created_at) SELECT 'Noise','Old','x', NOW() - INTERVAL 2 DAY FROM seq_1_to_30000");
mysqli_query($m, "INSERT INTO logs (log_type, log_action, log_description) SELECT 'Contact','Modify','Sent a portal password reset e-mail for a@x.test.' FROM seq_1_to_2");
$statements = function () use ($m): int { return (int) mysqli_fetch_row(mysqli_query($m, "SHOW GLOBAL STATUS WHERE Variable_name = 'Com_stmt_execute'"))[1]; };
$a0 = $statements(); $f1 = rivetLogsFloorIdSince($m, 900); $cold = $statements() - $a0;
$a1 = $statements(); $f2 = rivetLogsFloorIdSince($m, 900); $warm = $statements() - $a1;
itrtOk($cold >= 10 && $warm === 0, "F1: the first call searches ($cold statements), the second is answered from Redis ($warm statements; before: always the full search)");
itrtOk($f1 === $f2 && $f1 > 29000, "F2: the same floor comes back ($f1), just before the recent rows");
itrtOk(rivetLogRowCount($m, 'Contact', 'Modify', 'Sent a portal password reset e-mail for a@x.test.', 900) === 2, 'F3: the count through the remembered floor still sees every recent row');
mysqli_query($m, "INSERT INTO logs (log_type, log_action, log_description) SELECT 'Contact','Modify','Sent a portal password reset e-mail for a@x.test.' FROM seq_1_to_1");
itrtOk(rivetLogRowCount($m, 'Contact', 'Modify', 'Sent a portal password reset e-mail for a@x.test.', 900) === 3, 'F4: a row added after the floor was remembered is counted (the floor only ever sits below the window)');
itrtDone();
