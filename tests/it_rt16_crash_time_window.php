<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT16 lane A: the crash intake's database backstops counted "the newest 20000 app_logs rows": other writers (the refusal notes, the Comet warning, anything) wrote 20000 newer rows
 * and the stored crashes of the last 10 minutes were out of reach, so the ceiling (200 anonymous per 10 minutes, 30 per user per 5) never tripped. They now count a TIME window (a primary-key
 * binary search by creation time). Scratch DB, Redis off. */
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
mysqli_query($m, "DELETE FROM app_logs");
$hdr = "Platform: android 1.0 (1)\nDevice: x, OS 1 (SDK 1)\nCaller: %s\nFatal: yes\nOccurred at (device time): unknown\nThread: main\n\nboom";
$vals = [];
for ($i = 0; $i < 3000; $i++) { $vals[] = "('rt16_old', 'info', 'old filler', NOW() - INTERVAL 3 HOUR)"; }
mysqli_query($m, "INSERT INTO app_logs (app_log_category, app_log_type, app_log_details, app_log_created_at) VALUES " . implode(',', $vals));
$anon = []; for ($i = 0; $i < 210; $i++) { $anon[] = "('mobile_crash', 'error', '" . mysqli_real_escape_string($m, sprintf($hdr, 'unauthenticated')) . "', NOW())"; }
$usr = []; for ($i = 0; $i < 32; $i++) { $usr[] = "('mobile_crash', 'error', '" . mysqli_real_escape_string($m, sprintf($hdr, 'user #5')) . "', NOW())"; }
mysqli_query($m, "INSERT INTO app_logs (app_log_category, app_log_type, app_log_details, app_log_created_at) VALUES " . implode(',', array_merge($anon, $usr)));
itrtOk(api_crash_report_db_ok() === false && api_crash_report_user_db_ok(5) === false, 'W0: with nothing else written, 210 anonymous / 32 user reports trip both ceilings');
// 25000 newer rows of other kinds (refusal notes, other writers) push them out of a 20000-row window
mysqli_query($m, "INSERT INTO app_logs (app_log_category, app_log_type, app_log_details, app_log_created_at) SELECT 'rt16_noise', 'info', 'noise', NOW() FROM seq_1_to_25000");
itrtOk(api_crash_report_db_ok() === false, 'W1: 25000 newer unrelated rows later, the anonymous ceiling STILL counts the stored crashes (it read zero in the newest-20000 window)');
itrtOk(api_crash_report_user_db_ok(5) === false, 'W2: and so does the per-user ceiling');
itrtOk(api_crash_report_user_db_ok(6) === true, 'W3: another user is unaffected');
mysqli_query($m, "UPDATE app_logs SET app_log_created_at = NOW() - INTERVAL 20 MINUTE WHERE app_log_category = 'mobile_crash'");
itrtOk(api_crash_report_db_ok() === true && api_crash_report_user_db_ok(5) === true, 'W4: the same reports 20 minutes old no longer count (the window is time)');
mysqli_query($m, "DELETE FROM app_logs");
itrtDone();
