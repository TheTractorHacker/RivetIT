<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3 (round 3): rivetLoginThrottle() keyed its address buckets on the /64 AND passed that bucket string to rivetLoginRecognisedIp(), which
 * compares real log_ip values, so a recognised IPv6 client was throttled once the account ceiling was reached (IPv4 clients were not).
 * Also: with Redis down the recognised-address exemption gave unlimited second-factor guesses to anyone behind a recognised address. No Redis here
 * (RIVETIT_REDIS_PORT unreachable). Scratch DB only. */
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'v6@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='v6', user_email='v6@example.test', user_type=1, user_status=1, user_role_id=1, user_password='x'");
$u = (int) mysqli_insert_id($m);
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $u");
$ins = function (string $type, string $action, string $ip, int $n, string $age = '0 SECOND') use ($m, $u): void {
    for ($i = 0; $i < $n; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='$type', log_action='$action', log_description='x', log_ip='$ip', log_user_id=$u, log_created_at = NOW() - INTERVAL $age"); }
};
$ins('Login', 'Success', '2001:db8:aa:bb::50', 1, '1 DAY');
$ins('Login', 'Success', '192.0.2.150', 1, '1 DAY');
itrtSeedRecognition($m);   // IT-RT11: the recognition table is what the lookup reads
$ins('Login', 'Failed', '198.51.100.1', 70);   // the account ceiling (60) is spent from other addresses
itrtOk(rivetLoginRecognisedIp('v6@example.test', '2001:db8:aa:bb::50') === true, 'recognised: the exact IPv6 address that signed in');
itrtOk(rivetLoginRecognisedIp('v6@example.test', '2001:db8:aa:bb:1234:5678:9abc:def0') === true, 'recognised: another address in the same /64 (privacy-address rotation)');
itrtOk(rivetLoginRecognisedIp('v6@example.test', '2001:db8:aa:cc::50') === false, 'not recognised: a different /64');
itrtOk(rivetLoginRecognisedIp('v6@example.test', '192.0.2.150') === true && rivetLoginRecognisedIp('v6@example.test', '192.0.2.151') === false, 'IPv4 is still matched exactly');
itrtOk(rivetLoginRecognisedIp('mfa:v6@example.test', '2001:db8:aa:bb::50') === true, 'the mfa: prefix is stripped on the IPv6 path too');
itrtOk(rivetLoginThrottle('v6@example.test', '2001:db8:aa:bb::50') === 0, 'password: the recognised IPv6 address over the account ceiling is allowed (was 429)');
itrtOk(rivetLoginThrottle('v6@example.test', '192.0.2.150') === 0, 'password: the recognised IPv4 address over the account ceiling is allowed');
itrtOk(rivetLoginThrottle('v6@example.test', '2001:db8:aa:cc::50') > 0, 'password: an unrecognised IPv6 address over the ceiling is refused');
// second factor: tight budget of 10, spent from elsewhere
$ins('Login', 'MFA Failed', '198.51.100.7', 10);
itrtOk(rivetLoginThrottle('mfa:v6@example.test', '2001:db8:aa:bb::50') === 0, 'MFA: the recognised IPv6 address is allowed while it has not failed codes itself');
itrtOk(rivetLoginThrottle('mfa:v6@example.test', '2001:db8:aa:cc::50') > 0, 'MFA: an unrecognised IPv6 address is refused');
// ... but the exemption is not unlimited second-factor guessing: 10 failed codes from the recognised /64 itself end it (Redis is down here)
$ins('Login', 'MFA Failed', '2001:db8:aa:bb::99', 10);
itrtOk(rivetLoginThrottle('mfa:v6@example.test', '2001:db8:aa:bb::50') > 0, 'MFA: 10 failed codes from the recognised /64 itself end the exemption (database-counted, no Redis)');
itrtOk(rivetLoginThrottle('mfa:v6@example.test', '192.0.2.150') === 0, 'MFA: a recognised IPv4 address that has not failed is still allowed');
$ins('Login', 'MFA Failed', '192.0.2.150', 10);
itrtOk(rivetLoginThrottle('mfa:v6@example.test', '192.0.2.150') > 0, 'MFA: 10 failed codes from the recognised IPv4 address itself end its exemption');
itrtOk(rivetAccountFailures('v6@example.test', 'mfa', 300, '2001:db8:aa:bb:ffff::1') === 10, 'rivetAccountFailures(from /64) counts only that /64');
mysqli_query($m, "DELETE FROM users WHERE user_id = $u"); mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $u");
itrtDone();
