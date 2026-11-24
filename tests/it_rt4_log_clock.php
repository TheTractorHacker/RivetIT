<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (reg-api #41 / r3-lockout #3): the sign-in failure counters search the log by TIME with a binary search over log_id, which assumes
 * log_created_at rises with log_id. A row written by a connection on another clock (company zone east of the DB clock, e.g. Asia/Tokyo with a UTC
 * database) looked 9 h old and made the floor jump past real failures: the counters read zero and the throttle reset.
 * Fixed twice: logAction() stamps every row on the company clock, and the floor never rises above the newest 25000 rows. Scratch DB only. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();   // session zone +00:00 = the "database clock"
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'Asia/Tokyo' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'clk@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='clk', user_email='clk@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $u OR log_ip LIKE '192.0.2.%'");
mysqli_query($m, "INSERT INTO logs (log_type, log_action, log_description, log_ip, log_created_at) SELECT 'Noise','Old','x','192.0.2.1', NOW() - INTERVAL 2 DAY FROM seq_1_to_30000");
// the reader runs on the company clock (as login.php / api auth do)
mysqli_query($m, "SET time_zone = '+09:00'");
for ($i = 0; $i < 5; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='x', log_ip='192.0.2.5', log_user_id=$u"   /* IT-RT8: the web password budget counts web rows */); }
itrtOk(rivetAccountFailures('clk@example.test', 'password', 300) === 5, 'baseline: 5 failures on the company clock are counted');
// 1) writers on the DB clock (+00:00) write rows that look 9 h old to the company-clock reader: raw INSERTs, the old way
$w = itrtDb();   // a second connection, zone +00:00
mysqli_query($w, "INSERT INTO logs (log_type, log_action, log_description, log_ip) SELECT 'Push Denied','Denied','x','192.0.2.9' FROM seq_1_to_2000");
itrtOk(rivetAccountFailures('clk@example.test', 'password', 300) === 5, '2000 raw rows from a connection on the DB clock do not blind the counter (floor margin, IT-RT5: 3000 rows)');
// 2) logAction() from that connection stamps the company clock
$GLOBALS['mysqli'] = $w;
$session_ip = '192.0.2.9'; $session_user_id = 0; $session_user_agent = 'x';
$GLOBALS['session_ip'] = $session_ip; $GLOBALS['session_user_id'] = 0; $GLOBALS['session_user_agent'] = 'x';
logAction('Push Denied', 'Denied', 'clock probe');
$GLOBALS['mysqli'] = $m;
$diff = (int) mysqli_fetch_row(mysqli_query($m, "SELECT TIMESTAMPDIFF(SECOND, log_created_at, NOW()) FROM logs WHERE log_description = 'clock probe' ORDER BY log_id DESC LIMIT 1"))[0];
itrtOk(abs($diff) <= 5, "a row logged through logAction() from a DB-clock connection reads as 'now' on the company clock (diff {$diff}s; a raw row reads as ~32400s old)");
// 3) many mis-stamped rows (more than the margin): the floor stays at the margin, never past it
mysqli_query($w, "INSERT INTO logs (log_type, log_action, log_description, log_ip) SELECT 'Push Denied','Denied','x','192.0.2.9' FROM seq_1_to_30000");
$max = (int) mysqli_fetch_row(mysqli_query($m, 'SELECT MAX(log_id) FROM logs'))[0];
itrtOk(rivetLogsFloorIdSince($m, 300) <= $max - RIVET_LOG_FLOOR_MARGIN, 'IT-RT5: the floor never rises above the newest ' . RIVET_LOG_FLOOR_MARGIN . ' rows (was 25000: every counter read at least that many rows)');
mysqli_query($m, "DELETE FROM logs WHERE log_type IN ('Noise','Push Denied') OR log_ip LIKE '192.0.2.%' OR log_user_id = $u");
mysqli_query($m, "DELETE FROM users WHERE user_id = $u");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
itrtDone();
