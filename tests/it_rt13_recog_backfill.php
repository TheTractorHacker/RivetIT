<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT13 lane C: the DB 2.6.238 back-fill of login_recognition (admin/database_updates.php, the block is taken from the source and run).
 * (1) a huge log_id gap costs a handful of statements, not one per empty 20,000-id window; (2) junk / empty / multi-address log_ip values in a recent Login Success row are skipped, under
 * STRICT sql_mode too (on MySQL INET6_ATON('junk') raises 1411 and aborted the update at 2.6.237 on every retry); (3) the CLI updater (loads functions.php only) gets the 30-day floor helper.
 * Scratch DB only. MariaDB cannot show the MySQL strict-mode error itself: that part is a source-shape check plus the strict-mode run here. */
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m; $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$val = fn(string $sql) => mysqli_fetch_row(mysqli_query($m, $sql))[0] ?? null;
$src = (string) file_get_contents(getenv('RT13_UPDATES_SRC') ?: $root . '/admin/database_updates.php');   // RT13_UPDATES_SRC: run an older copy for a before/after
preg_match("/    if \\(\\\$rivetit_db_version\\(\\) == '2\\.6\\.237'\\) \\{.*?\n    \\}\n/s", $src, $mm);
$block = $mm[0] ?? '';
itrtOk($block !== '' && str_contains($block, "require_once dirname(__DIR__) . '/includes/redis_guards.php'") && str_contains($block, 'INSERT IGNORE INTO `login_recognition`') && str_contains($block, 'IS_IPV4(log_ip) OR IS_IPV6(log_ip)'),
    'B0: block loads the floor helper itself, uses INSERT IGNORE and filters on IS_IPV4/IS_IPV6');
$clean = function () use ($m): void {
    mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%r13bf.test%'");
    mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r13bf.test'");
    mysqli_query($m, "DELETE FROM login_recognition WHERE user_id IN (SELECT user_id FROM users WHERE user_email LIKE '%r13bf.test')");
};
$clean();
mysqli_query($m, "INSERT INTO users SET user_name='R13 BF', user_email='bf@r13bf.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);
$ins = function (string $ip, int $days) use ($m, &$u) { return mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x r13bf.test', log_ip='" . mysqli_real_escape_string($m, $ip) . "', log_user_id=$u, log_created_at = UTC_TIMESTAMP() - INTERVAL $days DAY"); };
$rivetit_db_version = static function () use ($m): string { return (string) (mysqli_fetch_row(mysqli_query($m, "SELECT config_current_database_version FROM settings WHERE company_id = 1 LIMIT 1"))[0] ?? ''); };
$run = function () use ($block, $m, $rivetit_db_version): void { $mysqli = $m; eval('?>' . "<?php\n" . $block); };
$reset = function () use ($m, $u): void { mysqli_query($m, "DROP TABLE IF EXISTS login_recognition"); mysqli_query($m, "UPDATE settings SET config_current_database_version = '2.6.237' WHERE company_id = 1"); };

// B1: junk addresses under STRICT mode (the production default on MySQL; MariaDB's strict flags are set explicitly)
mysqli_query($m, "SET SESSION sql_mode='STRICT_TRANS_TABLES,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
$ins('198.19.113.1', 1); $ins('', 1); $ins('not-an-ip', 1); $ins('198.51.100.10, 10.0.0.1', 1); $ins('fe80::1%eth0', 1); $ins('2001:db8:113:9::7', 2);
$reset();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);   // exceptions, like the real updater
$thrown = '';
try { $run(); } catch (\Throwable $e) { $thrown = $e->getMessage(); }
mysqli_report(MYSQLI_REPORT_OFF);
$rows = []; $q = mysqli_query($m, "SELECT bucket FROM login_recognition WHERE user_id = $u ORDER BY bucket"); while ($q && ($r = mysqli_fetch_row($q))) { $rows[] = $r[0]; }
itrtOk($thrown === '' && $rows === ['198.19.113.1', '20010db80113' . '0009/64'], 'B1: junk, empty, multi-address and scoped log_ip values are skipped, the update completes (' . ($thrown ?: implode(',', $rows)) . ')');
itrtOk($rivetit_db_version() === '2.6.238', 'B1b: version reaches 2.6.238');

// B2: a huge id gap is crossed in a handful of statements
$clean(); mysqli_query($m, "SET SESSION sql_mode=''");
mysqli_query($m, "TRUNCATE TABLE logs");   // IT-RT14: scratch DB only (config.php was checked above): leftovers of other tests must not push AUTO_INCREMENT past INT max (then the second insert fails and B2a is red for the wrong reason)
mysqli_query($m, "INSERT INTO users SET user_name='R13 BF', user_email='bf@r13bf.test', user_type=1, user_status=1, user_role_id=3, user_password='x'"); $u = (int) mysqli_insert_id($m);
$ins('198.19.113.2', 1);
mysqli_query($m, "ALTER TABLE logs AUTO_INCREMENT = " . ((int) $val("SELECT MAX(log_id) FROM logs") + 400000000));
$ins('198.19.113.3', 1);
$reset();
$st = mysqli_query($m, "SHOW SESSION STATUS LIKE 'Com_insert_select'"); $before = (int) mysqli_fetch_row($st)[1];
$t0 = microtime(true);
$run();
$st = mysqli_query($m, "SHOW SESSION STATUS LIKE 'Com_insert_select'"); $after = (int) mysqli_fetch_row($st)[1];
$rows = []; $q = mysqli_query($m, "SELECT bucket FROM login_recognition WHERE user_id = $u ORDER BY bucket"); while ($q && ($r = mysqli_fetch_row($q))) { $rows[] = $r[0]; }
itrtOk($rows === ['198.19.113.2', '198.19.113.3'], 'B2a: rows on both sides of a 400,000,000-id gap are back-filled (' . implode(',', $rows) . ')');
itrtOk(($after - $before) <= 6, 'B2b: the gap costs ' . ($after - $before) . ' INSERT ... SELECT statements, ' . round(microtime(true) - $t0, 2) . ' s');
$clean();
itrtDone();
