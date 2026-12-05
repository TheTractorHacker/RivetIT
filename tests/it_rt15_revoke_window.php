<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT15 lane A: includes/user_credentials_revoke.php tested "recognised" with UTC_TIMESTAMP() while login_recognition.last_seen is written on the install's local clock (rivetGuardNow):
 * an address that had just aged out of the 30-day window still counted as recognised by up to the zone offset. Scratch DB (company zone Pacific/Auckland, +12/+13). */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
require_once $root . '/includes/user_credentials_revoke.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'Pacific/Auckland' WHERE company_id = 1");
$GLOBALS['mysqli'] = $m;
$uid = 990151;
$now = rivetGuardNow($m);
$rows = fn(): int => (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM login_recognition WHERE user_id = $uid"))[0];
$seed = function (string $ageSql) use ($m, $uid, $now): void {
    mysqli_query($m, "DELETE FROM login_recognition WHERE user_id = $uid");
    mysqli_query($m, "INSERT INTO login_recognition (user_id, bucket, last_seen) VALUES ($uid, '198.19.113.5', $now - $ageSql)");
    mysqli_query($m, "INSERT INTO login_recognition (user_id, bucket, last_seen) VALUES ($uid, '198.19.113.6', $now)");
};
$seed("INTERVAL 30 DAY - INTERVAL 1 HOUR");   // 1 hour past the window on the install's clock
userRevokeBearerCredentials($m, $uid, null, '198.19.113.5');
itrtOk($rows() === 0, 'W1: an address 1 h past the 30-day window is NOT kept as recognised (was kept: UTC_TIMESTAMP lags the local clock by the zone offset) rows=' . $rows());
$seed("INTERVAL 29 DAY");
userRevokeBearerCredentials($m, $uid, null, '198.19.113.5');
itrtOk($rows() === 1, 'W2: an address inside the window is kept (control) rows=' . $rows());
mysqli_query($m, "DELETE FROM login_recognition WHERE user_id = $uid");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
itrtDone();
