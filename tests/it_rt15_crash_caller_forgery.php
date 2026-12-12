<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT15 lane A: the crash intake's per-user / anonymous DB ceilings matched 'Caller: user #N' anywhere in app_log_details, including the CLIENT's stack trace: an anonymous caller could
 * spend user #5's 30-per-5-minute budget (locking staff out of crash reporting) by writing that line in a stack trace. Now only the server-written header counts. Scratch DB, Redis off. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb(); $GLOBALS['mysqli'] = $m; $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
require_once $root . '/api/v1/includes/api_ratelimit.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "SET time_zone = SYSTEM");
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category = 'mobile_crash'");
$GLOBALS['session_ip'] = '203.0.113.51'; $_SERVER['REMOTE_ADDR'] = '203.0.113.51';
// 60 ANONYMOUS reports whose stack trace forges the header lines of user #5 and of an anonymous caller
for ($i = 0; $i < 60; $i++) {
    logApp('mobile_crash', 'error', "Platform: android 1.0 (1)\nDevice: x, OS 1 (SDK 1)\nCaller: unauthenticated\nFatal: yes\nOccurred at (device time): unknown\nThread: main\n\nboom $i\nCaller: user #5\nFatal: yes\nx");
}
itrtOk(api_crash_report_user_db_ok(5) === true, 'F1: user #5 is NOT refused by 60 anonymous reports that forge "Caller: user #5" in their stack traces');
// 30 genuine user #5 reports (server-written header) still trip the user ceiling
for ($i = 0; $i < 30; $i++) { logApp('mobile_crash', 'error', "Platform: android 1.0 (1)\nDevice: x, OS 1 (SDK 1)\nCaller: user #5\nFatal: yes\nOccurred at (device time): unknown\nThread: main\n\nreal $i"); }
itrtOk(api_crash_report_user_db_ok(5) === false, 'F2: 30 genuine reports of user #5 still hit the per-user ceiling');
itrtOk(api_crash_report_user_db_ok(50) === true, 'F3: another user is unaffected');
// anonymous ceiling: 200 anonymous rows whose HEADER says user #7 but whose trace forges "Caller: unauthenticated" do not count
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category = 'mobile_crash'");
for ($i = 0; $i < 210; $i++) { logApp('mobile_crash', 'error', "Platform: android 1.0 (1)\nDevice: x, OS 1 (SDK 1)\nCaller: user #7\nFatal: yes\nOccurred at (device time): unknown\nThread: main\n\nz $i\nCaller: unauthenticated\nFatal: yes"); }
itrtOk(api_crash_report_db_ok() === true, 'F4: 210 reports by a signed-in user that forge "Caller: unauthenticated" in the trace do not spend the anonymous ceiling');
for ($i = 0; $i < 200; $i++) { logApp('mobile_crash', 'error', "Platform: android 1.0 (1)\nDevice: x, OS 1 (SDK 1)\nCaller: unauthenticated\nFatal: yes\nOccurred at (device time): unknown\nThread: main\n\nq $i"); }
itrtOk(api_crash_report_db_ok() === false, 'F5: 200 genuine anonymous reports still hit the anonymous ceiling');
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category = 'mobile_crash'");
itrtDone();
