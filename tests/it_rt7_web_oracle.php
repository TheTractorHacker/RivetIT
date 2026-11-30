<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT7 lane A (r5 reg-guards / complete-a / complete-c: web sign-in account-existence oracle).
 * With the hidden login key required and NOT presented, 66 wrong passwords for each of: an agent e-mail (keyless attempt), a department contact, an invented e-mail,
 * spread over 7 addresses (under the per-address and per-pair limits), then a probe from an 8th address. Every one of them must be refused alike.
 * Run twice: with a private Redis, and with Redis down (the database counters alone). A key holder must not be locked out by the keyless flood. */
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$mode = getenv('RT7_NOREDIS') === '1' ? 'redis down' : 'redis up';
$redis = $mode === 'redis up' ? rivetitTestStartRedis() : null;
if ($mode === 'redis up' && $redis === null) { echo "SKIP  no redis-server here: the redis-up half did not run\n"; }
if ($redis === null) { putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1'; }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('agent7@example.test','dept7@example.test')");
mysqli_query($m, "INSERT INTO users SET user_name='Agent Seven', user_email='agent7@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$agent = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO users SET user_name='Dept Seven', user_email='dept7@example.test', user_type=2, user_status=1, user_role_id=3, user_password='x'");
$dept = (int) mysqli_insert_id($m);
$clean = function () use ($m, $agent, $dept, $redis): void { mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.18.8%' OR log_user_id IN ($agent, $dept)"); if ($redis !== null) { rivetRedisProvider()->client()->flushdb(); } };
$clean();
$GLOBALS['session_user_agent'] = 'x';
$GLOBALS['session_user_id'] = 0;
echo "== $mode\n";
// what login.php does: throttle, then write the failure row (account id only when the attempt was a key-holding guess at an existing account)
$attempt = function (string $email, string $ip, bool $keyless, int $uid) use ($m): int {
    $GLOBALS['session_ip'] = $ip;   // IT-RT12: as login.php has it: the Redis-down slot store keys every counter under the request's resolved source, so each simulated address needs its own
    $wait = rivetLoginThrottle($email, $ip, $keyless);
    if ($wait === 0) {
        mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='" . mysqli_real_escape_string($m, 'Failed login attempt using ' . $email) . "', log_ip='" . mysqli_real_escape_string($m, $ip) . "', log_user_id=$uid, log_created_at = UTC_TIMESTAMP()");
    }
    return $wait;
};
$run = function (string $email, bool $keyless, int $uid, string $base) use ($attempt): array {
    for ($i = 0; $i < 66; $i++) { $attempt($email, "$base." . ($i % 7), $keyless, $uid); }
    return [$attempt($email, "$base.99", $keyless, $uid) > 0 ? 429 : 401];
};
$ra = $run('agent7@example.test', true, 0, '198.18.81');   // keyless: no account id on the row
$rd = $run('dept7@example.test', false, $dept, '198.18.82');
$rg = $run('ghost7@example.test', false, 0, '198.18.83');
echo '  agent (keyless): ' . $ra[0] . '  department contact: ' . $rd[0] . '  invented: ' . $rg[0] . "\n";
itrtOk($ra[0] === 429 && $rd[0] === 429 && $rg[0] === 429, "A1 [$mode]: after 66 attempts a stranger gets the same 429 for an agent e-mail, a department contact and an invented name (was: agent 401)");
// the key holder is not locked out by the keyless flood on the same e-mail: a key-holding attempt from a new address
$kh = rivetLoginThrottle('agent7@example.test', '198.18.84.1', false);
itrtOk($kh === 0, "A2 [$mode]: the keyless flood does not lock the key-holding agent out from a new address (wait $kh)");
// the same budget for every name: 50 attempts is still below it for all three
$clean();
$rs = [];
foreach ([['agent7@example.test', true, 0], ['dept7@example.test', false, $dept], ['ghost7@example.test', false, 0]] as $k => [$e, $kl, $u]) {
    for ($i = 0; $i < 50; $i++) { $attempt($e, '198.18.85.' . ($i % 7), $kl, $u); }
    $rs[] = $attempt($e, '198.18.85.99', $kl, $u);
}
itrtOk($rs === [0, 0, 0], "A3 [$mode]: 50 attempts is under the budget for every kind of name (" . implode(',', $rs) . ')');
$clean();
mysqli_query($m, "DELETE FROM users WHERE user_id IN ($agent, $dept)");
if ($mode === 'redis up') {
    passthru('RT7_NOREDIS=1 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__), $rc);
    if ($rc !== 0) { echo "FAIL  the redis-down half failed\n"; exit(1); }
}
itrtDone();
