<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT2 (round 2), real api/v1 front controller behind php -S with a throwaway Redis (skips loudly without redis-server), scratch DB:
 *  - parallel wrong passwords on one account are verified at most 5 times (per-account serialisation);
 *  - a bearer token of an account that is now blocked by the MFA policy gets 403 mfa_required, an unaffected one still works;
 *  - sign-out (DELETE /auth) is not refused by a full sign-in bucket;
 *  - the IPv6 /64 and the per-address helper. */
if (rivetitTestStartRedis() === null) { echo "SKIP  needs redis-server on PATH (the sign-in limiter fails closed without Redis)\n"; exit(77); }   // IT-RT9: 77 = SKIPPED, not passed
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone='UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('pa@example.test','pb@example.test','pc@example.test')");
$mk = function (string $e, int $force = 0) use ($m): int {
    mysqli_query($m, "INSERT INTO users SET user_name='" . explode('@', $e)[0] . "', user_email='$e', user_type=1, user_status=1, user_role_id=1, user_password='" . password_hash('Correct-Horse-1!', PASSWORD_DEFAULT) . "'");
    $id = (int) mysqli_insert_id($m);
    mysqli_query($m, "DELETE FROM user_settings WHERE user_id=$id"); mysqli_query($m, "INSERT INTO user_settings SET user_id=$id, user_config_force_mfa=$force");
    mysqli_query($m, "DELETE FROM logs WHERE log_user_id=$id");
    return $id;
};
$pa = $mk('pa@example.test'); $pb = $mk('pb@example.test', 1); $pc = $mk('pc@example.test');
$tok = function (int $uid) use ($m): string { $t = bin2hex(random_bytes(20)); mysqli_query($m, "INSERT INTO api_tokens SET token_user_id=$uid, token_hash='" . hash('sha256', $t) . "', token_created_at=NOW(), token_last_used_at=NOW()"); return $t; };
[$port] = itrtStartServer("$root/tests/mobile_api_router.php", [], $root);
$base = "http://127.0.0.1:$port/api/v1";
$post = fn(string $user, string $pw) => ['url' => "$base/auth", 'method' => 'POST', 'body' => json_encode(['username' => $user, 'password' => $pw]), 'headers' => ['Content-Type: application/json']];

$res = itrtParallel(array_fill(0, 30, $post('pa@example.test', 'wrong')));
$fails = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_user_id=$pa AND log_type='API Login' AND log_action='Failed'"))[0];
itrtOk($fails <= 5, "30 parallel wrong passwords on one account were verified $fails times (at most 5, was ~11 of 40 before)");
$c401 = count(array_filter($res, fn($r) => $r['code'] === 401));
itrtOk($c401 <= 5 && $c401 >= 1, "only $c401 of 30 got as far as a password check; the rest were 429");

$tb = $tok($pb); $tc = $tok($pc);
$get = fn(string $t) => itrtHttp("$base/me", 'GET', null, ["Authorization: Bearer $t"]);
$rb = $get($tb); $rc = $get($tc);
mysqli_query($m, "UPDATE settings SET config_login_key_required=0 WHERE company_id=1");
itrtOk($rb['code'] === 403 && str_contains($rb['body'], 'mfa_required'), 'a token of an account now required to use MFA (not enrolled) gets 403 mfa_required (' . $rb['code'] . ')');
itrtOk($rc['code'] === 200, 'an unaffected account\'s token still works (' . $rc['code'] . ')');

// sign-out is not counted against the sign-in bucket
for ($i = 0; $i < 35; $i++) { itrtHttp("$base/auth", 'POST', json_encode(['username' => "nobody$i@example.test", 'password' => 'x']), ['Content-Type: application/json']); }
$d = itrtHttp("$base/auth", 'DELETE', null, ["Authorization: Bearer $tc"]);
itrtOk($d['code'] === 200, 'DELETE /auth still works once the sign-in bucket of the address is full (' . $d['code'] . ')');
$gone = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM api_tokens WHERE token_user_id=$pc"))[0];
itrtOk($gone === 0, 'and the token is revoked');

require_once $root . '/vendor/autoload.php'; require_once $root . '/functions.php';
$GLOBALS['mysqli'] = $m; require_once $root . '/includes/redis_guards.php';
itrtOk(rivetAddressBucket('2001:db8:1:2::1') === rivetAddressBucket('2001:db8:1:2:ffff::9') && rivetAddressBucket('2001:db8:1:3::1') !== rivetAddressBucket('2001:db8:1:2::1'), 'IPv6 addresses share a bucket per /64');
itrtOk(rivetAddressBucket('203.0.113.9') === '203.0.113.9' && rivetAddressBucket('::ffff:203.0.113.9') === '203.0.113.9', 'IPv4 (and IPv4-mapped) addresses are unchanged');
// the second-factor step does not spend the shared per-address sign-in bucket (30 per 5 minutes)
if (rivetRedisGuardsOn()) {
    $addr = '192.0.2.77';
    for ($i = 0; $i < 9; $i++) { rivetLoginThrottle('mfa:ghost' . $i . '@example.test', $addr); }
    $okAll = true; for ($i = 0; $i < 30; $i++) { $okAll = $okAll && rivetLoginThrottle('user' . $i . '@example.test', $addr) === 0; }
    itrtOk($okAll, '30 password sign-ins from one address still pass after 9 second-factor steps from it (they used to count twice)');
    itrtOk(rivetLoginThrottle('user31@example.test', $addr) > 0, 'the 31st is refused: the per-address password bucket is intact');
} else { echo "SKIP  redis guards off: the per-address bucket check\n"; }
mysqli_query($m, "DELETE FROM api_tokens WHERE token_user_id IN ($pa,$pb,$pc)"); mysqli_query($m, "DELETE FROM user_settings WHERE user_id IN ($pa,$pb,$pc)"); mysqli_query($m, "DELETE FROM users WHERE user_id IN ($pa,$pb,$pc)"); mysqli_query($m, "DELETE FROM logs WHERE log_ip='127.0.0.1' AND log_type='API Login'");
itrtDone();
