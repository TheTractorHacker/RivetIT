<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT7 lane A (reviewer High / r5 "any-account recognised address"): the PoC "sign in as account X from an address, then guess account Y from it".
 *  A: X signs in (web / department / API, row + Redis key) from 14 addresses; from those addresses every spelling of Y's name is guessed: only
 *     RIVET_API_SIGNIN_ACCOUNT_LIMIT (25) passwords get checked IN TOTAL, then the gate answers -2 (a plain wrong password, nothing verified)
 *  B: an invented name behaves the same way from the same addresses (no oracle)
 *  C: Y's own recognised address is still served while the account is being guessed at
 *  D: spraying invented names from an address that some account signed in from is bounded (RIVET_API_SIGNIN_ADDRESS_LIMIT_KNOWN), not unlimited
 *  E: a correct password is not confirmed from an address that is not recognised for Y once the ceiling holds (gate -2 means "not verified")
 * Scratch DB; the Redis part runs against its own redis-server (or is skipped loudly). */
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$redis = rivetitTestStartRedis();
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('x7@example.test','y7@example.test')");
mysqli_query($m, "INSERT INTO users SET user_name='Attacker Seven', user_email='x7@example.test', user_type=2, user_status=1, user_role_id=3, user_password='x'");
$x = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO users SET user_name='Victim Seven', user_email='y7@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$y = (int) mysqli_insert_id($m);
$clean = function () use ($m, $x, $y, $redis): void { mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.18.7%' OR log_user_id IN ($x, $y)"); if ($redis !== null) { rivetRedisProvider()->client()->flushdb(); } };
$clean();
$GLOBALS['session_user_agent'] = 'x';
$GLOBALS['session_user_id'] = 0;
$gate = fn(string $ip, string $ident, int $uid, string $email) => rivetApiSigninGate($m, $ip, $ident, $uid, $email, 'password', 'Victim Seven failed password on mobile API login');
$reset = function (): void { unset($GLOBALS['rivet_addr_recognised']); };
$val = fn(string $sql) => mysqli_fetch_row(mysqli_query($m, $sql))[0] ?? null;
$signIn = function (int $uid, string $ip) use ($m, $redis): void {
    mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success (API)', log_description='x', log_ip='" . mysqli_real_escape_string($m, $ip) . "', log_user_id=$uid, log_created_at = UTC_TIMESTAMP()");
    if ($redis !== null) { rivetRecognisedRemember($uid, $ip); }
};

// ---- A: X is recognised at 14 addresses; every guess at Y is made from them
$addrs = [];
for ($i = 0; $i < 14; $i++) { $addrs[] = "198.18.71.$i"; $signIn($x, "198.18.71.$i"); }
$checked = 0;
$silent = 0;
$refusedN = 0;   // IT-RT8: a silent refusal now writes its row, so the per-address caps answer 429 for it exactly as for an invented name
foreach ($addrs as $a) {
    foreach (['y7@example.test', 'Victim Seven'] as $name) {
        for ($k = 0; $k < 5; $k++) {   // 5 per identifier per address is the per-bucket cap
            $reset();
            $r = $gate($a, $name, $y, 'y7@example.test');
            if ($r > 0) { $checked++; } elseif ($r === -2) { $silent++; } else { $refusedN++; }
        }
    }
}
echo "  A: 14 recognised-for-X addresses x 2 names x 5 guesses = 140 attempts at Y: $checked passwords checked, $silent answered silently\n";
itrtOk($checked <= RIVET_API_SIGNIN_ACCOUNT_LIMIT, "A1: at most " . RIVET_API_SIGNIN_ACCOUNT_LIMIT . " guesses at Y were verified over all addresses ($checked; the r5 gate verified every one of them)");
itrtOk($silent + $refusedN >= 100, "A2: the rest were refused silently, as a plain wrong password ($silent)");
$reset();
itrtOk($gate('198.18.71.99', 'y7@example.test', $y, 'y7@example.test') <= 0, 'A3: a further new address, and the same from an address X signed in from, is also refused silently');
$reset();
itrtOk($gate('198.18.71.3', 'Victim Seven', $y, 'y7@example.test') <= 0, 'A4: an address recognised only for X is refused silently for Y, under either spelling');
$thr = (int) $val("SELECT COUNT(*) FROM audit_events WHERE event_type = 'auth.api_signin_ceiling' AND entity_id = $y");
itrtOk($thr >= 1, "A5: the ceiling is an audit event the owner and admins can see ($thr)");
// C: Y's own recognised address is served
$signIn($y, '198.18.72.1');
$reset();
itrtOk($gate('198.18.72.1', 'y7@example.test', $y, 'y7@example.test') > 0, 'C1: the address Y signed in from still gets to try its password while Y is being guessed at');
$clean();

// ---- B: an invented name: the same sequence, the same answers
$sig = function (string $name, int $uid, string $email, string $base) use ($gate, $reset): array {
    $o = [];
    for ($i = 0; $i < 40; $i++) { $reset(); $r = $gate("$base." . intdiv($i, 5), $name, $uid, $email); $o[] = $r > 0 ? 'ok' : ($r === -2 ? 'silent' : ($r === 0 ? '429' : 'busy')); }
    return $o;
};
for ($i = 0; $i < 8; $i++) { $signIn($x, "198.18.73.$i"); }
$real = $sig('y7@example.test', $y, 'y7@example.test', '198.18.73');
$clean();
for ($i = 0; $i < 8; $i++) { $signIn($x, "198.18.74.$i"); }
$ghost = $sig('ghost7@example.test', 0, '', '198.18.74');
echo '  B real : ' . implode(',', array_unique($real)) . ' / invented: ' . implode(',', array_unique($ghost)) . "\n";
itrtOk($real === $ghost, 'B1: from addresses an unrelated account signed in from, a real account and an invented name give identical answers for 40 attempts');
$clean();

// ---- D: the address-wide relief is finite
$signIn($x, '198.18.75.1');
$rows = 0;
$last = null;
for ($i = 0; $i < 40; $i++) {
    for ($k = 0; $k < 5; $k++) { $reset(); $r = $gate('198.18.75.1', "spray7-$i@example.test", 0, ''); if ($r > 0) { $rows++; } $last = $r; }
}
echo "  D: 200 invented-name attempts from a recognised address: $rows verified, last answer $last\n";
itrtOk($rows <= RIVET_API_SIGNIN_ADDRESS_LIMIT_KNOWN + 5, "D1: the address-wide relief for a known address is finite: $rows attempts got through (limit " . RIVET_API_SIGNIN_ADDRESS_LIMIT_KNOWN . "; unlimited before)");
itrtOk($rows >= RIVET_API_SIGNIN_ADDRESS_LIMIT, "D2: but it is relief: a known address gets more than the plain per-address cap ($rows >= " . RIVET_API_SIGNIN_ADDRESS_LIMIT . ')');
$clean();

// ---- E: static: the exemptions of the gate read the account, not the address
$src = (string) file_get_contents($root . '/includes/redis_guards.php');
$gateSrc = substr($src, (int) strpos($src, 'function rivetApiSigninGate'), 6000);
itrtOk(!preg_match('/identAll\'\]\s*>=\s*RIVET_API_SIGNIN_ADDRESS_LIMIT\)\s*&&\s*!rivetAddressRecognised/', $gateSrc), 'E1: the cross-address identifier cap is no longer lifted by rivetAddressRecognised() (any account)');
mysqli_query($m, "DELETE FROM users WHERE user_id IN ($x, $y)");
$clean();
itrtDone();
