<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT12 lane C: login_recognition lifecycle. (1) the 2.6.238 back-fill reads `logs` by primary-key range in 20,000-id chunks (no unindexed full scan under locks), still
 * correct across chunk boundaries and old rows, idempotent; (2) cron prunes rows older than 30 days (31 day margin) and rows of deleted accounts, whatever the
 * log-retention setting. Scratch DB, no Redis. */
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
$mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$val = fn(string $sql) => mysqli_fetch_row(mysqli_query($m, $sql))[0] ?? null;
$clean = function () use ($m): void {
    mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%r12rec.test%'");
    mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r12rec.test'");
    mysqli_query($m, "DELETE FROM login_recognition WHERE bucket LIKE '198.19.112.%' OR user_id IN (999001, 999002)");
};
$clean();
mysqli_query($m, "INSERT INTO users SET user_name='R12 Real', user_email='real@r12rec.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);

// C1: source shape: the back-fill is chunked by log_id and has no unbounded INSERT ... SELECT over logs
$src = (string) file_get_contents($root . '/admin/database_updates.php');
preg_match("/    if \\(\\\$rivetit_db_version\\(\\) == '2\\.6\\.237'\\) \\{.*?\n    \\}\n/s", $src, $mm);
$block = $mm[0] ?? '';
itrtOk($block !== '' && str_contains($block, 'log_id > $__rr_lo AND log_id <= $__rr_hi') && str_contains($block, 'rivetLogsFloorIdSince') && str_contains($block, 'INSERT IGNORE INTO `login_recognition`') && str_contains($block, 'IS_IPV4(log_ip)'),
    'C1: the back-fill is bounded by the 30-day primary-key floor and read in log_id chunks');

// C2: correctness across chunk boundaries: rows 25,000 ids apart (three chunks), one 40 days old, one Failed
mysqli_query($m, "DROP TABLE login_recognition");
mysqli_query($m, "UPDATE settings SET config_current_database_version = '2.6.237' WHERE company_id = 1");
$ins = fn(string $ip, int $days, string $act = 'Success') => mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='$act', log_description='x r12rec.test', log_ip='$ip', log_user_id=$u, log_created_at = UTC_TIMESTAMP() - INTERVAL $days DAY");
$ins('198.19.112.1', 2);
mysqli_query($m, "ALTER TABLE logs AUTO_INCREMENT = " . ((int) $val("SELECT MAX(log_id) FROM logs") + 25000));
$ins('198.19.112.2', 3);
mysqli_query($m, "ALTER TABLE logs AUTO_INCREMENT = " . ((int) $val("SELECT MAX(log_id) FROM logs") + 25000));
$ins('2001:db8:112:7::5', 4);
$ins('198.19.112.3', 40);
$ins('198.19.112.4', 1, 'Failed');
mysqli_query($m, "UPDATE settings SET config_current_database_version = '2.6.237' WHERE company_id = 1");
$rivetit_db_version = static function () use ($m): string { return (string) (mysqli_fetch_row(mysqli_query($m, "SELECT config_current_database_version FROM settings WHERE company_id = 1 LIMIT 1"))[0] ?? ''); };
$run = function () use ($block, $m, $rivetit_db_version): void { $mysqli = $m; eval('?>' . "<?php\n" . $block); };
$run();
$rows = []; $q = mysqli_query($m, "SELECT bucket FROM login_recognition WHERE user_id = $u ORDER BY bucket"); while ($q && ($r = mysqli_fetch_row($q))) { $rows[] = $r[0]; }
itrtOk($rows === ['198.19.112.1', '198.19.112.2', '20010db80112' . '0007/64'], 'C2a: all three chunks back-filled, not the 40-day-old or Failed row (' . implode(',', $rows) . ')');
mysqli_query($m, "UPDATE settings SET config_current_database_version = '2.6.237' WHERE company_id = 1");
$run();
itrtOk((int) $val("SELECT COUNT(*) FROM login_recognition WHERE user_id = $u") === 3, 'C2b: a second run adds nothing');
// the chunk query is a primary-key range, not a table scan
$ex = mysqli_query($m, "EXPLAIN SELECT log_user_id FROM logs WHERE log_id > 10 AND log_id <= 20010 AND log_type IN ('Login') AND log_action IN ('Success') AND log_user_id > 0 AND log_created_at > (NOW() - INTERVAL 30 DAY)");
$exr = $ex ? mysqli_fetch_assoc($ex) : [];
itrtOk(($exr['type'] ?? '') === 'range' || ($exr['key'] ?? '') === 'PRIMARY', 'C2c: EXPLAIN of the chunk read is a primary-key range (type=' . ($exr['type'] ?? '?') . ', key=' . ($exr['key'] ?? '?') . ')');

// C3: cron prune statements (taken from cron/cron.php itself)
$cron = (string) file_get_contents($root . '/cron/cron.php');
preg_match_all('/mysqli_query\(\$mysqli, "(DELETE (?:FROM|r FROM) login_recognition[^"]*)"\);/', $cron, $cm);
itrtOk(count($cm[1]) === 2, 'C3a: cron.php has the two recognition prune statements');
$mysqli = $m;
mysqli_query($m, "INSERT INTO login_recognition (user_id, bucket, last_seen) VALUES ($u, '198.19.112.20', UTC_TIMESTAMP() - INTERVAL 29 DAY), ($u, '198.19.112.21', NOW() - INTERVAL 40 DAY), (999001, '198.19.112.22', NOW())");
foreach ($cm[1] as $stmt) { mysqli_query($m, $stmt); }
$left = []; $q = mysqli_query($m, "SELECT bucket FROM login_recognition WHERE bucket LIKE '198.19.112.2_' ORDER BY bucket"); while ($q && ($r = mysqli_fetch_row($q))) { $left[] = $r[0]; }
itrtOk($left === ['198.19.112.20'], 'C3b: the 40-day-old row and the deleted account\'s row are pruned, the 29-day row stays (' . implode(',', $left) . ')');
$cron_head = strpos($cron, 'DELETE FROM login_recognition WHERE last_seen');
$cron_ret = strpos($cron, 'if ($log_retention_days >= 1) {');
itrtOk($cron_head !== false && $cron_ret !== false && $cron_head < $cron_ret, 'C3c: the prune runs outside the log-retention condition');
$clean();
itrtDone();
