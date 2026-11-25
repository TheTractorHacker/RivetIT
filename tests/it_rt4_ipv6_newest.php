<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (r3-lockout #4 / reg-api #50): the IPv6 recognised-address lookup took the OLDEST 200 distinct addresses (no ORDER BY), so a heavy IPv6 user
 * (privacy addresses, many carrier /64s) lost the exemption on the network they used most recently. Redis is unreachable here: the database path. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'v6@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='v6', user_email='v6@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $u");
for ($i = 0; $i < 260; $i++) {
    $ip = sprintf('2001:db8:%x:%x::1', 0x1000 + $i, 1);
    mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x', log_ip='$ip', log_user_id=$u, log_created_at = NOW() - INTERVAL " . (20 - $i % 10) . " DAY");
}
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x', log_ip='2001:db8:aa:bb::50', log_user_id=$u");
itrtSeedRecognition($m);   // IT-RT11: the recognition table is what the lookup reads
itrtOk(rivetLoginRecognisedIp('v6@example.test', '2001:db8:aa:bb::50'), 'yesterday-most-recent /64 is recognised after 260 older sign-ins from other /64s');
itrtOk(rivetLoginRecognisedIp('v6@example.test', '2001:db8:aa:bb::51'), '...and another address in the same /64');
itrtOk(!rivetLoginRecognisedIp('v6@example.test', '2001:db8:cc:dd::1'), '...an unknown /64 is not');
itrtOk(rivetLoginRecognisedIp('v6@example.test', '2001:db8:1005:1::9'), 'an old /64 within 30 days is still recognised');
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $u"); mysqli_query($m, "DELETE FROM users WHERE user_id = $u");
itrtDone();
