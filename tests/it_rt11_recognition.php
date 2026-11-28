<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT11 lane A: the recognition table (DB 2.6.238): written at sign-in, read with one indexed query (no log scan, same work for a real and an invented name),
 * 30-day expiry, the migration block (create + back-fill from the log, idempotent), and the old scan as the fallback when the table does not exist. Scratch DB, no Redis. */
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
$reset = function (): void { unset($GLOBALS['rivet_addr_recognised'], $GLOBALS['rivet_recog_memo']); };
$clean = function () use ($m): void {
    mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%r11rec.test%' OR log_ip LIKE '198.19.111.%' OR log_ip LIKE '2001:db8:111:%'");
    mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r11rec.test'");
    mysqli_query($m, "DELETE FROM login_recognition WHERE bucket LIKE '198.19.111.%' OR bucket LIKE '20010db80111%'");
};
$clean();
mysqli_query($m, "INSERT INTO users SET user_name='R11 Real', user_email='real@r11rec.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);

// R1: the sign-in writes the row; the lookup answers from it
itrtOk(!rivetLoginRecognisedIp('real@r11rec.test', '198.19.111.5'), 'R1a: not recognised before any sign-in');
$reset();
rivetRecognisedRemember($u, '198.19.111.5');
itrtOk((int) $val("SELECT COUNT(*) FROM login_recognition WHERE user_id = $u AND bucket = '198.19.111.5'") === 1, 'R1b: rivetRecognisedRemember wrote one row (user, bucket)');
rivetRecognisedRemember($u, '198.19.111.5');
itrtOk((int) $val("SELECT COUNT(*) FROM login_recognition WHERE user_id = $u") === 1, 'R1c: a second sign-in from the same address updates the row, no duplicate');
itrtOk(rivetLoginRecognisedIp('real@r11rec.test', '198.19.111.5') === true && rivetLoginRecognisedIp('REAL@r11rec.test', '198.19.111.5') === true, 'R1d: recognised (any case of the e-mail)');
$reset();
itrtOk(rivetLoginRecognisedIp('real@r11rec.test', '198.19.111.6') === false, 'R1e: another address is not recognised');
$reset();
itrtOk(rivetLoginRecognisedIp('nobody@r11rec.test', '198.19.111.5') === false, 'R1f: an invented name from the same address is not recognised');
$reset();
rivetRecognisedRemember($u, '2001:db8:111:1::77');
itrtOk(rivetLoginRecognisedIp('real@r11rec.test', '2001:db8:111:1:abcd::9') === true && rivetLoginRecognisedIp('real@r11rec.test', '2001:db8:111:2::9') === false, 'R1g: IPv6 is recognised per /64 (same /64 yes, the next one no)');
$reset();
itrtOk(rivetAddressRecognised($m, '198.19.111.5') === true && rivetAddressRecognised($m, '198.19.111.99') === false, 'R1h: rivetAddressRecognised (any account) reads the table too');

// R2: no log read: break the logs table, the answers still come
$reset();
mysqli_query($m, "RENAME TABLE logs TO logs_r11off");
$a = rivetLoginRecognisedIp('real@r11rec.test', '198.19.111.5'); $reset();
$b = rivetLoginRecognisedIp('ghost@r11rec.test', '198.19.111.5'); $reset();
$c = rivetAddressRecognised($m, '198.19.111.5');
mysqli_query($m, "RENAME TABLE logs_r11off TO logs");
itrtOk($a === true && $b === false && $c === true, 'R2: the lookups answer with the logs table gone: the 30-day log scan is not run (one indexed read)');

// R3: 30 days
$reset();
mysqli_query($m, "UPDATE login_recognition SET last_seen = NOW() - INTERVAL 31 DAY WHERE user_id = $u AND bucket = '198.19.111.5'");
itrtOk(rivetLoginRecognisedIp('real@r11rec.test', '198.19.111.5') === false && rivetAddressRecognised($m, '198.19.111.5') === false, 'R3: a sign-in older than 30 days no longer counts');
mysqli_query($m, "UPDATE login_recognition SET last_seen = NOW() - INTERVAL 29 DAY WHERE user_id = $u AND bucket = '198.19.111.5'");
$reset();
itrtOk(rivetLoginRecognisedIp('real@r11rec.test', '198.19.111.5') === true, 'R3b: 29 days old still counts');

// R4: no table (database not updated yet): the old log scan answers
$reset();
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='real signed in r11rec.test', log_ip='198.19.111.40', log_user_id=$u, log_created_at = UTC_TIMESTAMP()");
mysqli_query($m, "RENAME TABLE login_recognition TO login_recognition_r11off");
$old1 = rivetLoginRecognisedIp('real@r11rec.test', '198.19.111.40'); $reset();
$old2 = rivetLoginRecognisedIp('real@r11rec.test', '198.19.111.41');
mysqli_query($m, "RENAME TABLE login_recognition_r11off TO login_recognition");
itrtOk($old1 === true && $old2 === false, 'R4: without the table the 30-day log scan still answers (pre-migration fallback)');

// R5: the 2.6.238 migration block: creates the table and back-fills it from the last 30 days of Success rows (IPv4, IPv6 /64, IPv4-mapped), idempotent
$src = (string) file_get_contents($root . '/admin/database_updates.php');
if (!preg_match("/    if \\(\\\$rivetit_db_version\\(\\) == '2\\.6\\.237'\\) \\{.*?\n    \\}\n/s", $src, $mm) || !str_contains($mm[0], "'2.6.238'")) { echo "FAIL  R5: migration block not found\n"; exit(1); }
mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%r11rec.test%'");
mysqli_query($m, "DROP TABLE login_recognition");
mysqli_query($m, "UPDATE settings SET config_current_database_version = '2.6.237' WHERE company_id = 1");
$sIns = fn(string $ip, int $days) => mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x r11rec.test', log_ip='$ip', log_user_id=$u, log_created_at = UTC_TIMESTAMP() - INTERVAL $days DAY");
$sIns('198.19.111.50', 1); $sIns('198.19.111.50', 2); $sIns('2001:db8:111:9:1:2:3:4', 3); $sIns('::ffff:198.19.111.51', 3); $sIns('198.19.111.52', 40);
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='x r11rec.test', log_ip='198.19.111.53', log_user_id=$u");
$rivetit_db_version = static function () use ($m): string { return (string) (mysqli_fetch_row(mysqli_query($m, "SELECT config_current_database_version FROM settings WHERE company_id = 1 LIMIT 1"))[0] ?? ''); };
$run = function () use ($mm, $m, $rivetit_db_version): void { $mysqli = $m; eval('?>' . "<?php\n" . $mm[0]); };
$run();
$rows = []; $q = mysqli_query($m, "SELECT bucket FROM login_recognition WHERE user_id = $u ORDER BY bucket"); while ($q && ($r = mysqli_fetch_row($q))) { $rows[] = $r[0]; }
itrtOk($rows === ['198.19.111.50', '198.19.111.51', '20010db80111' . '0009/64'], 'R5a: back-filled buckets (' . implode(',', $rows) . ') = IPv4, the IPv4-mapped address as IPv4, the /64; not the 40-day-old row, not the Failed row');
itrtOk($rivetit_db_version() === '2.6.238', 'R5b: the version moved to 2.6.238');
mysqli_query($m, "UPDATE settings SET config_current_database_version = '2.6.237' WHERE company_id = 1");
$run();
itrtOk((int) $val("SELECT COUNT(*) FROM login_recognition WHERE user_id = $u") === 3 && $rivetit_db_version() === '2.6.238', 'R5c: the block runs a second time without error or duplicates');
itrtOk(str_contains((string) file_get_contents($root . '/db.sql'), 'CREATE TABLE IF NOT EXISTS `login_recognition`') && (preg_match('/LATEST_DATABASE_VERSION",\s*"([0-9.]+)"/', (string) file_get_contents($root . '/includes/database_version.php'), $r5v) === 1 && version_compare($r5v[1], '2.6.238', '>=')), 'R5d: db.sql has the table and LATEST_DATABASE_VERSION is 2.6.238 or later');   // IT-RT16: 2.6.239 now
$reset();
itrtOk(rivetLoginRecognisedIp('real@r11rec.test', '198.19.111.50') === true, 'R5e: a back-filled address is recognised at once');
$clean();
itrtDone();
