<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT13 lane A: the owner's own password change from a recognised address must NOT wipe their recognised addresses; an administrator reset, a disable / removed login
 * (no address given) and a change from an address that is not recognised still clear them. Scratch DB, no Redis. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
require_once $root . '/includes/redis_guards.php';
require_once $root . '/includes/user_credentials_revoke.php';
$uid = 990131;
$rows = fn(): int => (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM login_recognition WHERE user_id = $uid"))[0];
$seed = function () use ($m, $uid): void {
    mysqli_query($m, "DELETE FROM login_recognition WHERE user_id = $uid");
    foreach (['198.19.113.1', '198.19.113.2'] as $b) { mysqli_query($m, "INSERT INTO login_recognition (user_id, bucket, last_seen) VALUES ($uid, '$b', UTC_TIMESTAMP())"); }
};
$seed();
userRevokeBearerCredentials($m, $uid, null, '198.19.113.1');
itrtOk($rows() === 1, 'A1: the owner changes their password from a recognised address: that address stays, the other is forgotten (IT-RT14; ' . $rows() . ')');
userRevokeBearerCredentials($m, $uid, null, '203.0.113.200');
itrtOk($rows() === 0, 'A2: the owner changes it from an address that is NOT recognised: they are cleared (' . $rows() . ')');
$seed();
userRevokeBearerCredentials($m, $uid);
itrtOk($rows() === 0, 'A3: an administrator reset (no own-change address) clears them (' . $rows() . ')');
$seed();
userRevokeAllLoginCredentials($m, $uid);
itrtOk($rows() === 0, 'A4: disable / removed login clears them (' . $rows() . ')');
$seed();
userRevokeOtherLogins($m, $uid, null, 'sign_out_everywhere');
itrtOk($rows() === 0, 'A5: a session revoke (sign out everywhere) clears them (' . $rows() . ')');
foreach (['agent/user/post/profile.php' => '(string) $session_ip', 'client/post.php' => 'getIP()', 'api/v1/me.php' => 'getIP()'] as $f => $needle) {
    itrtOk(str_contains((string) file_get_contents("$root/$f"), 'userRevokeBearerCredentials(') && str_contains((string) file_get_contents("$root/$f"), $needle) && str_contains((string) file_get_contents("$root/$f"), 'IT-RT13'), "A6: $f passes the own-change address");
}
mysqli_query($m, "DELETE FROM login_recognition WHERE user_id = $uid");
itrtDone();
