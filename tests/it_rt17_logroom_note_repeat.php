<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT17 lane A: rivetLogRoomNote with a counter that cannot count (n stays 1): a repeat of the same suppressed row must not run the LIKE select again (once per request / 30 s).
 * Counted as prepared-statement executions on the connection. Scratch DB, Redis unreachable. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
// a counter that cannot count: every slot of this process's local slice is taken by other keys
$GLOBALS['session_ip'] = '198.18.17.5';
for ($i = 0; $i < 200; $i++) { rivetRateLimit('rt17-filler-' . $i, 5, 600, false, true); }
$stmts = fn(): int => (int) mysqli_fetch_row(mysqli_query($m, "SHOW SESSION STATUS LIKE 'Com_stmt_execute'"))[1];
$before = $stmts();
for ($i = 0; $i < 8; $i++) { rivetLogRoomNote($m, 'RT17 Note', 'Throttled', '198.18.17.5', 'RT17 note probe', 300); }
$ran = $stmts() - $before;
// first call: one SELECT (plus the log-floor lookup, plus the counter); the 7 repeats add nothing that scans logs
itrtOk($ran <= 3, "R1: 8 repeats of one suppressed row with a counter that cannot count cost no more than the first one ($ran statement executions; the code before IT-RT17 ran 8 here, one per repeat)");
@mysqli_query($m, "DELETE FROM logs WHERE log_type = 'RT17 Note'");
itrtDone();
