<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT16 lane A: the Redis-down admin notice. The seven-day silence of a dismissal runs from the DISMISSAL (it ran from the post time) and the dedupe search covers a busy install's
 * notifications (it was the newest 2000, after which the notice came back every hour). One child process per scenario (the notice is once per request). Redis unreachable, scratch DB. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
// IT-RT17: other administrators (a scratch install made by setup_cli has one) are left alone: only the notices for OUR administrator 9101 are counted (the dedupe is install-wide, so the Redis notices of every user are cleared between scenarios).
mysqli_query($m, "INSERT INTO user_roles (role_id, role_name, role_is_admin) VALUES (9100, 'RT16 admin', 1) ON DUPLICATE KEY UPDATE role_is_admin = 1");
mysqli_query($m, "INSERT INTO users SET user_id = 9101, user_name = 'rt16 admin', user_email = 'rt16adm@x.test', user_type = 1, user_status = 1, user_role_id = 9100");
$child = sys_get_temp_dir() . '/rt16_note_child_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($child, '<?php define("FROM_API", 1); require ' . var_export($root . '/tests/support/redis_isolation.php', true) . '; mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = mysqli_connect(null, getenv("DSC_USER") ?: "root", getenv("DSC_PASS") ?: "", getenv("DSC_DB"), 0, getenv("DSC_SOCK")); $GLOBALS["mysqli"] = $mysqli;
if (!$mysqli) { fwrite(STDERR, "CHILD-NO-DB\n"); exit(3); }
require ' . var_export($root . '/vendor/autoload.php', true) . '; require ' . var_export($root . '/functions.php', true) . '; require ' . var_export($root . '/includes/redis_guards.php', true) . ';
$GLOBALS["session_ip"] = "198.18.16.9"; $GLOBALS["session_user_id"] = 0; $GLOBALS["session_user_agent"] = "x";
rivetRateLimit("rt16-note-probe", 5, 60, false, true);');
register_shutdown_function(static function () use ($child, $m): void { @unlink($child); mysqli_query($m, "DELETE FROM notifications WHERE notification_type IN ('Redis','RT16 filler')"); mysqli_query($m, "DELETE FROM users WHERE user_id = 9101"); mysqli_query($m, "DELETE FROM user_roles WHERE role_id = 9100"); });
$run = function () use ($child, $m): int {
    $env = ['PATH' => (string) getenv('PATH'), 'DSC_DB' => itrtDbName(), 'DSC_SOCK' => (string) getenv('DSC_SOCK'), 'DSC_USER' => (string) (getenv('DSC_USER') ?: 'root'), 'DSC_PASS' => (string) getenv('DSC_PASS'), 'RIVETIT_REDIS_PORT' => '1', 'PHP_INI_SCAN_DIR' => (string) getenv('PHP_INI_SCAN_DIR'), 'RIVETIT_RL_LOCAL_DIR' => sys_get_temp_dir() . '/rt16note-' . bin2hex(random_bytes(4))];
    @mkdir($env['RIVETIT_RL_LOCAL_DIR'], 0700);
    $before = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM notifications WHERE notification_type = 'Redis' AND notification_user_id = 9101"))[0];
    $p = proc_open([PHP_BINARY, '-d', 'mysqli.default_socket=' . getenv('DSC_SOCK'), $child], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__), $env);
    stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); $crc = proc_close($p);
    if ($crc === 3) { fwrite(STDERR, "FAIL the child process could not connect to the scratch DB (check DSC_USER / DSC_PASS)\n"); exit(1); }   // IT-RT17: a child that never connected must not let the 'silent' scenarios pass
    foreach ((array) glob($env['RIVETIT_RL_LOCAL_DIR'] . '/*/*') as $f) { @unlink($f); }
    foreach ((array) glob($env['RIVETIT_RL_LOCAL_DIR'] . '/*', GLOB_ONLYDIR) as $d) { @rmdir($d); }
    @rmdir($env['RIVETIT_RL_LOCAL_DIR']);
    return (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM notifications WHERE notification_type = 'Redis' AND notification_user_id = 9101"))[0] - $before;
};
$reset = fn() => mysqli_query($m, "DELETE FROM notifications WHERE notification_type IN ('Redis','RT16 filler')");
$ins = fn(string $posted, ?string $dismissed) => mysqli_query($m, "INSERT INTO notifications SET notification_type = 'Redis', notification = 'x', notification_user_id = 9101, notification_timestamp = $posted, notification_dismissed_at = " . ($dismissed ?? 'NULL'));
$reset();
itrtOk($run() === 1, 'N1: Redis unreachable and nothing recorded: ONE notice for the one administrator');
// IT-RT18: install-wide, so a notice to the wrong user or a duplicate across administrators is caught (the dedupe is install-wide: ONE row in total per outage).
$allN = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM notifications WHERE notification_type = 'Redis'"))[0];
$nonAdm = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM notifications n LEFT JOIN users u ON u.user_id = n.notification_user_id WHERE n.notification_type = 'Redis' AND (u.user_id IS NULL OR u.user_type <> 1 OR u.user_status <> 1)"))[0];
$maxPerUser = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COALESCE(MAX(c), 0) FROM (SELECT COUNT(*) c FROM notifications WHERE notification_type = 'Redis' GROUP BY notification_user_id) t"))[0];
itrtOk($nonAdm === 0 && $maxPerUser <= 1 && $allN >= 1, "N1b: IT-RT18: no Redis notice goes to a non-administrator or inactive account and none is duplicated for one user (rows=$allN, non-admin=$nonAdm, max per user=$maxPerUser)");
itrtOk($run() === 0, 'N2: a second request in the same hour posts nothing');
$reset(); $ins('UTC_TIMESTAMP() - INTERVAL 8 DAY', 'UTC_TIMESTAMP() - INTERVAL 1 DAY');
itrtOk($run() === 0, 'N3: posted 8 days ago, dismissed 1 day ago: still silent (the seven days run from the dismissal)');
$reset(); $ins('UTC_TIMESTAMP() - INTERVAL 8 DAY', 'UTC_TIMESTAMP() - INTERVAL 8 DAY');
itrtOk($run() === 1, 'N4: dismissed 8 days ago: a new notice is posted');
$reset(); $ins('UTC_TIMESTAMP() - INTERVAL 3 DAY', 'UTC_TIMESTAMP() - INTERVAL 2 DAY');
mysqli_query($m, "INSERT INTO notifications (notification_type, notification, notification_user_id) SELECT 'RT16 filler', 'f', 9101 FROM information_schema.columns a, information_schema.columns b LIMIT 5000");
itrtOk($run() === 0, 'N5: 5000 newer unrelated notifications (a busy install): the dismissal is still found, no hourly re-raise');
itrtDone();
