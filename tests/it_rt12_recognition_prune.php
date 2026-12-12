<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT12 lane A: login_recognition (DB 2.6.238) is pruned: rows older than the 30 days it is read for, and rows of users that no longer exist (the nightly cron),
 * and a user's rows end with the user's credentials (userRevokeBearerCredentials: a deleted login, a password reset). Scratch DB. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/user_credentials_revoke.php';
$val = fn(string $sql) => mysqli_fetch_row(mysqli_query($m, $sql))[0] ?? null;
mysqli_query($m, "DELETE FROM login_recognition");
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('rp1@r12.test','rp2@r12.test')");
foreach (['rp1', 'rp2'] as $n) { mysqli_query($m, "INSERT INTO users SET user_name='$n', user_email='$n@r12.test', user_type=1, user_status=1, user_role_id=3, user_password=''"); }
$u1 = (int) $val("SELECT user_id FROM users WHERE user_email='rp1@r12.test'"); $u2 = (int) $val("SELECT user_id FROM users WHERE user_email='rp2@r12.test'");
$ghost = 987654;
mysqli_query($m, "INSERT INTO login_recognition (user_id, bucket, last_seen) VALUES ($u1,'198.51.100.1',NOW()), ($u1,'198.51.100.2',NOW() - INTERVAL 60 DAY), ($u2,'198.51.100.3',NOW()), ($ghost,'198.51.100.4',NOW())");
// the two statements of the cron, taken from the source (so the test cannot drift from the code)
$src = (string) file_get_contents($root . '/cron/cron.php');
preg_match_all('/mysqli_query\(\$mysqli, "(DELETE (?:FROM|r FROM) login_recognition[^"]*)"\)/', $src, $mm);
itrtOk(count($mm[1]) === 2, 'A0: the cron holds the two prune statements (' . count($mm[1]) . ')');
foreach ($mm[1] as $sql) { mysqli_query($m, $sql); }
itrtOk((int) $val("SELECT COUNT(*) FROM login_recognition WHERE bucket='198.51.100.2'") === 0, 'A1: the 60-day-old row is pruned');
itrtOk((int) $val("SELECT COUNT(*) FROM login_recognition WHERE user_id=$ghost") === 0, 'A2: the row of a user that no longer exists is pruned');
itrtOk((int) $val("SELECT COUNT(*) FROM login_recognition WHERE user_id IN ($u1,$u2)") === 2, 'A3: current rows of live users stay (2)');
userRevokeBearerCredentials($m, $u1);
itrtOk((int) $val("SELECT COUNT(*) FROM login_recognition WHERE user_id=$u1") === 0 && (int) $val("SELECT COUNT(*) FROM login_recognition WHERE user_id=$u2") === 1, 'B1: revoking a user\'s credentials (password reset / deleted login) ends that user\'s recognised addresses, not another user\'s');
mysqli_query($m, "DELETE FROM users WHERE user_id IN ($u1,$u2)"); mysqli_query($m, "DELETE FROM login_recognition");
itrtDone();
