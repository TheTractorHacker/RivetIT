<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT13 lane A: with Redis switched ON but unreachable, a guard call with a local fallback raises ONE administrator notification per hour (de-duplicated through the local
 * store, no schema change); it never breaks the request. Also: the anonymous crash intake has a database-counted ceiling. Scratch DB. */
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
if (!rivetRedisGuardsOn()) { fwrite(STDERR, "SKIP: the Redis guards are not on in this environment\n"); exit(77); }
foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/rivetit-rl-*/*.rl') as $f) { @unlink($f); }
mysqli_query($m, "DELETE FROM notifications WHERE notification_type = 'Redis'");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'adm@r13alert.test'");
mysqli_query($m, "INSERT INTO user_roles (role_name, role_is_admin) SELECT 'R13 admin', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM user_roles WHERE role_name = 'R13 admin')");
$rid = (int) mysqli_fetch_row(mysqli_query($m, "SELECT role_id FROM user_roles WHERE role_name = 'R13 admin'"))[0];
mysqli_query($m, "INSERT INTO users SET user_name='R13 Adm', user_email='adm@r13alert.test', user_type=1, user_status=1, user_role_id=$rid, user_password='x'");
$n = fn() => (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM notifications WHERE notification_type = 'Redis'"))[0];
$GLOBALS['session_ip'] = '203.0.113.9';
$r = rivetRateLimit('login:ip:203.0.113.9', 30, 300, false, true);
itrtOk($r['allowed'] === true, 'A1: the guard call itself still answers (local counter)');
itrtOk($n() >= 1, 'A2: an administrator notification was raised (' . $n() . ')');
$before = $n();
$code = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('define("FROM_API",1); $_SERVER["REMOTE_ADDR"]="203.0.113.10"; $GLOBALS["session_ip"]="203.0.113.10"; require ' . var_export($root . '/config.php', true) . '; require ' . var_export($root . '/vendor/autoload.php', true) . '; require ' . var_export($root . '/functions.php', true) . '; $GLOBALS["mysqli"]=$mysqli; require ' . var_export($root . '/includes/redis_guards.php', true) . '; rivetRateLimit("login:ip:x", 30, 300, false, true); echo "ok";') . ' 2>/dev/null');
itrtOk($n() === $before, "A3: a second request within the hour raises none (before $before, after " . $n() . ')');
// the anonymous crash DB ceiling
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category = 'mobile_crash'");
itrtOk(api_crash_report_db_ok() === true, 'B1: no anonymous crash rows: allowed');
for ($i = 0; $i < 200; $i++) { logApp('mobile_crash', 'error', "Platform: android\nCaller: unauthenticated\nFatal: yes\n\nx$i"); }
itrtOk(api_crash_report_db_ok() === false, 'B2: 200 anonymous crash rows in 10 minutes: refused by the DATABASE ceiling');
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category = 'mobile_crash'");
for ($i = 0; $i < 250; $i++) { logApp('mobile_crash', 'error', "Platform: android\nCaller: user #5\nFatal: yes\n\nx$i"); }
itrtOk(api_crash_report_db_ok() === true, 'B3: signed-in reports do not count toward it');
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category = 'mobile_crash'");
mysqli_query($m, "DELETE FROM notifications WHERE notification_type = 'Redis'");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'adm@r13alert.test'");
itrtDone();
