<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3: the sign-in failure counters are bounded by TIME (rivetLogsFloorIdSince, a binary search over the log_id primary key), not by "the newest
 * 50000 rows": 50000 newer rows of any type used to hide every counted failure. And a blocked address writes ONE 'Blocked' row per ten minutes, not one
 * per GET of the login page (that was the flood). Real login.php over php -S, scratch DB/config, no Redis. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC', config_proxy_hops = 1 WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'lw@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='lw', user_email='lw@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $u OR log_ip LIKE '192.0.2.%'");
// 30000 old rows, then 5 recent failures, then 60000 newer rows of another type (the flood)
mysqli_query($m, "INSERT INTO logs (log_type, log_action, log_description, log_ip, log_created_at) SELECT 'Noise','Old','x','192.0.2.1', NOW() - INTERVAL 2 DAY FROM seq_1_to_30000");
for ($i = 0; $i < 5; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='x', log_ip='192.0.2.5', log_user_id=$u"   /* IT-RT8: the web password budget counts web rows */); }
$beforeFlood = (int) mysqli_fetch_row(mysqli_query($m, 'SELECT MAX(log_id) FROM logs'))[0];
mysqli_query($m, "INSERT INTO logs (log_type, log_action, log_description, log_ip) SELECT 'Login','Blocked','x','192.0.2.9' FROM seq_1_to_60000");
$max = (int) mysqli_fetch_row(mysqli_query($m, 'SELECT MAX(log_id) FROM logs'))[0];
itrtOk(rivetAccountFailures('lw@example.test', 'password', 300) === 5, '5 recent failures are still counted after 60000 newer rows of another type (a 50000-row floor would hide them)');
$oldFloor = rivetLogsFloorId($m);
$fs = rivetLogsFloorIdSince($m, 300);
itrtOk($oldFloor > $beforeFlood && $fs < $beforeFlood && $fs > 29000, "the old row-count floor ($oldFloor) is past the failures ($beforeFlood); the time floor ($fs) is just before them, after the 2-day-old rows");
mysqli_query($m, "DELETE FROM logs WHERE log_type='Login' AND log_action='Failed' AND log_user_id = $u");
itrtOk(rivetAccountFailures('lw@example.test', 'password', 300) === 0, 'an empty window counts 0');
itrtOk(rivetLogsFloorIdSince($m, 300) <= $max && rivetLogsFloorIdSince($m, 300) >= $max - 70000, 'floor of an all-recent tail is sane');
// blocked address: one row per ten minutes, however many GETs
mysqli_query($m, "DELETE FROM logs WHERE log_type='Login' AND log_action='Blocked'");
for ($i = 0; $i < 15; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='x', log_ip='192.0.2.77'"); }
[$web] = itrtStartServer('', [], $root);
$c = [];
for ($i = 0; $i < 20; $i++) { $c[] = itrtHttp("http://127.0.0.1:$web/login.php", 'POST', ['login' => 1, 'email' => 'nobody@example.test', 'password' => 'x'], ['X-Forwarded-For: 192.0.2.77'])['code']; }   // IT-RT8: the lockout refuses POSTs; a GET is never blocked
$getCode = itrtHttp("http://127.0.0.1:$web/login.php", 'GET', null, ['X-Forwarded-For: 192.0.2.77'])['code'];
$rows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='Blocked' AND log_ip='192.0.2.77'"))[0];
itrtOk(count(array_unique($c)) === 1 && $c[0] === 429, '20 sign-in POSTs from a blocked address are all refused (429)');
itrtOk($getCode === 200, "...while the page itself (GET) stays reachable (HTTP $getCode; IT-RT8: one host on a shared network cannot take the form away from everybody)");
itrtOk($rows === 1, "...and wrote $rows 'Blocked' row (was 20)");
mysqli_query($m, "DELETE FROM logs WHERE log_type IN ('Noise') OR log_ip LIKE '192.0.2.%' OR log_user_id = $u OR log_action = 'Blocked'");
mysqli_query($m, "DELETE FROM users WHERE user_id = $u");
itrtDone();
