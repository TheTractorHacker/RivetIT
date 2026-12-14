<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT17 lane A: api_app_logs_floor_since() binary-searches app_logs by creation time, which assumes created_at rises with the id. Rows stamped by a clock/zone that is behind (DST fall-back
 * hour, another session zone) break that: the search converged above recent rows and the crash backstops stopped seeing them. The floor is now never above the old 20000-row window. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
require_once $root . '/api/v1/includes/api_ratelimit.php';
mysqli_query($m, "TRUNCATE TABLE app_logs");
// ids 1..8000 a day old, 8001..10000 recent (the crashes), 10001..28000 stamped an hour BEHIND real time (a zone that is behind): older-looking than the crashes
mysqli_query($m, "INSERT INTO app_logs (app_log_category, app_log_type, app_log_details, app_log_created_at) SELECT 'x','info','d', NOW() - INTERVAL 1 DAY FROM seq_1_to_8000");
mysqli_query($m, "INSERT INTO app_logs (app_log_category, app_log_type, app_log_details, app_log_created_at) SELECT 'x','info','d', NOW() - INTERVAL 60 SECOND FROM seq_1_to_2000");
mysqli_query($m, "INSERT INTO app_logs (app_log_category, app_log_type, app_log_details, app_log_created_at) SELECT 'x','info','d', NOW() - INTERVAL 3 HOUR FROM seq_1_to_15000");
$firstRecent = (int) mysqli_fetch_row(mysqli_query($m, "SELECT MIN(app_log_id) FROM app_logs WHERE app_log_created_at > NOW() - INTERVAL 600 SECOND"))[0];
$floor = api_app_logs_floor_since($m, 600);
itrtOk($floor >= 0 && $floor < $firstRecent, "S1: with out-of-order timestamps the floor ($floor) is below the oldest recent row ($firstRecent); before it converged to the newest-3000 clamp ~25000");
mysqli_query($m, "TRUNCATE TABLE app_logs");
itrtDone();
