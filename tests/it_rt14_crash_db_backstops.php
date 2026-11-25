<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT14 lane A (Low): the crash intake's database backstops with Redis down and the caller's local slice full (the local counter then answers 'allowed'):
 *  U  a signed-in caller's stored reports are counted in the database (30 per 5 minutes)
 *  F  the anonymous ceiling reads the newest 20000 app_logs rows, not 3000: 5000 other rows no longer push 200 stored crashes out of view
 *  N  the "reports are being refused" note is written once per 10 minutes even when the local dedupe counter is gone before every request */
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
$wipe = function (): void { foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/rivetit-rl-*/*.rl') as $f) { @unlink($f); } };
$wipe();
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category IN ('mobile_crash','r14junk')");
$GLOBALS['session_ip'] = '203.0.113.50'; $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
// U
for ($i = 0; $i < 40; $i++) { rivetRateLimitLocal('portal_reset:acct:' . hash('sha256', 'u' . $i), 5, 3600, false, '203.0.113.50'); }   // slice full: crash_user:<id> is no longer counted locally
itrtOk(api_crash_report_allowed('203.0.113.50', 5) === true, 'U1: a signed-in caller with no stored reports is allowed');
for ($i = 0; $i < 30; $i++) { logApp('mobile_crash', 'error', "Platform: android\nCaller: user #5\nFatal: yes\n\nu$i"); }
$ru = []; for ($i = 0; $i < 5; $i++) { $ru[] = api_crash_report_allowed('203.0.113.50', 5) ? 1 : 0; }
itrtOk(implode('', $ru) === '00000', 'U2: with the slice full, user #5 is refused once 30 of its reports are stored (' . implode('', $ru) . ')');
itrtOk(api_crash_report_allowed('203.0.113.50', 6) === true && api_crash_report_allowed('203.0.113.50', 50) === true, 'U3: another user (and user #50, a prefix of nothing) is unaffected');
// F
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category = 'mobile_crash'");
for ($i = 0; $i < 200; $i++) { logApp('mobile_crash', 'error', "Platform: android\nCaller: unauthenticated\nFatal: yes\n\nx$i"); }
mysqli_query($m, "INSERT INTO app_logs (app_log_category, app_log_type, app_log_details) SELECT 'r14junk', 'info', 'x' FROM seq_1_to_5000");
itrtOk(api_crash_report_db_ok() === false, 'F1: 5000 later unrelated app_logs rows do not hide the 200 stored anonymous reports (the 3000-row range did)');
// N
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category IN ('mobile_crash','r14junk')");
for ($i = 0; $i < 200; $i++) { logApp('mobile_crash', 'error', "Platform: android\nCaller: unauthenticated\nFatal: yes\n\nx$i"); }
for ($i = 0; $i < 6; $i++) { $wipe(); api_crash_report_global_ok(0); }
$notes = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM app_logs WHERE app_log_category = 'mobile_crash' AND app_log_type = 'warning'"))[0];
itrtOk($notes === 1, "N1: six refused requests with a local dedupe that cannot remember write ONE note ($notes)");
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category IN ('mobile_crash','r14junk')"); $wipe();
itrtDone();
