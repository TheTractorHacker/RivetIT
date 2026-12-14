<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT14 lane A: the hourly "Redis is switched on but is not reachable" notice is de-duplicated in the DATABASE as well: when the local store cannot count (its counter is wiped
 * between requests here, standing in for a full slice / failed write) the notice used to be inserted for every administrator on every request. A notice an administrator DISMISSED
 * silences it for seven days (IT-RT15; was a day). Scratch DB, Redis unreachable. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb(); $GLOBALS['mysqli'] = $m; $mysqli = $m;
mysqli_query($m, "SET time_zone = SYSTEM");   // the app's own connection (the children below) uses the server zone here; the UPDATEs below must age rows on the same clock
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
if (!rivetRedisGuardsOn()) { fwrite(STDERR, "SKIP: the Redis guards are not on in this environment\n"); exit(77); }
mysqli_query($m, "DELETE FROM notifications WHERE notification_type = 'Redis'");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'adm@r14alert.test'");
mysqli_query($m, "INSERT INTO user_roles (role_name, role_is_admin) SELECT 'R14 admin', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM user_roles WHERE role_name = 'R14 admin')");
$rid = (int) mysqli_fetch_row(mysqli_query($m, "SELECT role_id FROM user_roles WHERE role_name = 'R14 admin'"))[0];
mysqli_query($m, "INSERT INTO users SET user_name='R14 Adm', user_email='adm@r14alert.test', user_type=1, user_status=1, user_role_id=$rid, user_password='x'");
$n = fn() => (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM notifications WHERE notification_type = 'Redis'"))[0];
$wipe = function (): void { foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/rivetit-rl-*/*.rl') as $f) { @unlink($f); } };
$child = function () use ($root, $wipe): void {
    $wipe();   // the local store "cannot count": its hourly marker is gone
    shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('define("FROM_API",1); $_SERVER["REMOTE_ADDR"]="203.0.113.10"; $GLOBALS["session_ip"]="203.0.113.10"; require ' . var_export($root . '/config.php', true) . '; require ' . var_export($root . '/vendor/autoload.php', true) . '; require ' . var_export($root . '/functions.php', true) . '; $GLOBALS["mysqli"]=$mysqli; require ' . var_export($root . '/includes/redis_guards.php', true) . '; rivetRateLimit("login:ip:x", 30, 300, false, true);') . '');
};
$child();
$first = $n();
$admins = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM users LEFT JOIN user_roles ON role_id = user_role_id WHERE user_type = 1 AND user_status = 1 AND user_archived_at IS NULL AND COALESCE(role_is_admin,0) = 1"))[0];
itrtOk($first >= 1 && $first <= (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM users WHERE user_type = 1 AND user_status = 1 AND user_archived_at IS NULL"))[0], "D1: the first request raises one notice per recipient ($first; $admins administrators)");
for ($i = 0; $i < 4; $i++) { $child(); }
itrtOk($n() === $first, 'D2: four more requests with a store that cannot count raise no further notice (' . $n() . ')');
mysqli_query($m, "UPDATE notifications SET notification_timestamp = NOW() - INTERVAL 2 HOUR WHERE notification_type = 'Redis'");
$child();
itrtOk($n() === 2 * $first, 'D3: an undismissed notice older than an hour is raised again (' . $n() . ')');
mysqli_query($m, "UPDATE notifications SET notification_timestamp = NOW() - INTERVAL 3 HOUR, notification_dismissed_at = NOW() WHERE notification_type = 'Redis'");
$k = $n(); $child();
itrtOk($n() === $k, 'D4: a notice the administrator dismissed less than a week ago silences it (' . $n() . ')');
// IT-RT15: the dismissal now silences it for SEVEN days (an install that runs without Redis on purpose is not re-nagged every day); older than that it returns
mysqli_query($m, "UPDATE notifications SET notification_timestamp = NOW() - INTERVAL 3 DAY, notification_dismissed_at = NOW() WHERE notification_type = 'Redis'");
$k = $n(); $child();
itrtOk($n() === $k, 'D5: IT-RT15: a notice dismissed 3 days ago still silences it (' . $n() . ')');
mysqli_query($m, "UPDATE notifications SET notification_timestamp = NOW() - INTERVAL 9 DAY, notification_dismissed_at = NOW() - INTERVAL 8 DAY WHERE notification_type = 'Redis'");
$k = $n(); $child();
itrtOk($n() > $k, 'D6: IT-RT15/16: one dismissed 8 days ago no longer silences it (' . $n() . ')');
// IT-RT16: the seven days run from the DISMISSAL: posted 8 days ago but dismissed just now, it is still silent
mysqli_query($m, "UPDATE notifications SET notification_timestamp = NOW() - INTERVAL 8 DAY, notification_dismissed_at = NOW() - INTERVAL 1 DAY WHERE notification_type = 'Redis'");
$k = $n(); $child();
itrtOk($n() === $k, 'D7: IT-RT16: posted 8 days ago, dismissed 1 day ago: still silent (' . $n() . ')');
mysqli_query($m, "DELETE FROM notifications WHERE notification_type = 'Redis'"); mysqli_query($m, "DELETE FROM users WHERE user_email = 'adm@r14alert.test'");
itrtDone();
