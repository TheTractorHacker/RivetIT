<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT6 lane A: the account-keyed layer of the mobile / employee API password sign-in (IT-AUTH-3), the OAuth token endpoint's per-bucket failure count
 * (IT-RT6-OAUTH-BUCKET) and the crash-report intake (IT-RT6-CRASH-BUCKET).
 *  - the typed name is resolved to the account (e-mail, display name, any case or accent): failures under every spelling count against one account
 *  - past RIVET_API_SIGNIN_ACCOUNT_LIMIT an address NOT recognised for that account is refused SILENTLY (gate -2: a plain wrong-password answer, nothing written but
 *    one deduplicated 'Throttled' audit row); an address the account signed in from is never refused by it (a stranger cannot lock the real user out)
 *  - a real account and an invented name give the same gate answers and run the same NUMBER of statements (general log of the private server)
 *  - the OAuth failure counter and the crash-report limiter work per /64 (IPv6) and per address (IPv4)
 * Scratch DB + own redis-server only (the crash-report limiter part is skipped, loudly, without redis-server). */
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$redis = rivetitTestStartRedis();
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
require_once $root . '/api/v1/includes/api_ratelimit.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('acct6@example.test')");
mysqli_query($m, "INSERT INTO users SET user_name='Account Six', user_email='acct6@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);
$cleanSql = "DELETE FROM logs WHERE log_ip LIKE '198.18.%' OR log_ip LIKE '2001:db8:6%' OR log_user_id = $u OR log_type = 'Integration Token'";
$clean = function () use ($m, $cleanSql, $redis): void { mysqli_query($m, $cleanSql); if ($redis !== null) { rivetRedisProvider()->client()->flushdb(); } };   // the PRIVATE test Redis only
$clean();
$GLOBALS['session_user_agent'] = 'x';
$GLOBALS['session_user_id'] = 0;
$gate = fn(string $ip, string $ident, int $uid, string $email) => rivetApiSigninGate($m, $ip, $ident, $uid, $email, 'password', $uid > 0 ? 'Account Six failed password on mobile API login' : 'Mobile API sign-in failed for an unknown account');
$reset = function (): void { unset($GLOBALS['rivet_addr_recognised']); };
$val = fn(string $sql) => mysqli_fetch_row(mysqli_query($m, $sql))[0] ?? null;

// ---- A: the account-keyed counter: every spelling, every address, one account
// 26 failures: the e-mail and the display name (in two letter cases) from 6 addresses (5 per address and name is the per-address cap)
$names = ['acct6@example.test', 'Account Six', 'ACCOUNT SIX', 'ACCT6@example.test'];
$wrote = 0;
for ($a = 0; $a < 8 && $wrote < RIVET_API_SIGNIN_ACCOUNT_LIMIT; $a++) {
    foreach ($names as $n) {
        $r = $gate("198.18.60.$a", $n, $u, 'acct6@example.test');
        if ($r > 0) { $wrote++; }
        if ($wrote >= RIVET_API_SIGNIN_ACCOUNT_LIMIT) { break; }
    }
}
$rows = (int) $val("SELECT COUNT(*) FROM logs WHERE log_user_id = $u AND log_type = 'API Login' AND log_action = 'Failed'");
itrtOk($rows >= RIVET_API_SIGNIN_ACCOUNT_LIMIT, "A1: failures under four spellings (e-mail, display name, upper-case forms) all land on the account ($rows rows)");
$reset();
$r1 = $gate('198.18.61.1', 'acct6@example.test', $u, 'acct6@example.test');
$reset();
$r2 = $gate('198.18.61.2', 'Account Six', $u, 'acct6@example.test');
itrtOk($r1 === -2 && $r2 === -2, "A2: an address the account never used is refused silently under EITHER spelling (gate $r1 / $r2; was 0 = proceed to verify the password)");
$before = (int) $val("SELECT COUNT(*) FROM logs WHERE log_user_id = $u AND log_type = 'API Login' AND log_action = 'Failed'");
$reset();
for ($i = 0; $i < 12; $i++) { $reset(); $gate('198.18.62.1', 'acct6@example.test', $u, 'acct6@example.test'); }   // IT-RT8: a silent refusal writes its row now, bounded by the per-address cap
$after = (int) $val("SELECT COUNT(*) FROM logs WHERE log_user_id = $u AND log_type = 'API Login' AND log_action = 'Failed'");
itrtOk($after - $before <= RIVET_API_SIGNIN_PAIR_LIMIT, "A3: 12 silent refusals from one address write at most " . RIVET_API_SIGNIN_PAIR_LIMIT . " rows ($before -> $after): bounded, and the same rows an invented name writes");
$thr = (int) $val("SELECT COUNT(*) FROM logs WHERE log_type = 'API Login' AND log_action = 'Throttled' AND log_ip LIKE '198.18.6%'");
itrtOk($thr >= 1 && $thr <= 12, "A4: the owner can see it: $thr deduplicated 'Throttled' audit rows");
// the real user's usual address: recognised -> never refused by the account layer (the per-address caps still apply)
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success (API)', log_description='x', log_ip='198.18.63.9', log_user_id=$u, log_created_at = UTC_TIMESTAMP()");
itrtSeedRecognition($m);
$reset();
$r = $gate('198.18.63.9', 'acct6@example.test', $u, 'acct6@example.test');
itrtOk($r > 0, "A5: an address the account has signed in from is not refused while it is being guessed at from elsewhere (gate $r)");
// an address recognised for SOME OTHER account is not enough
$reset();
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x', log_ip='198.18.63.10', log_user_id=" . ($u + 100000) . ", log_created_at = UTC_TIMESTAMP()");
itrtSeedRecognition($m);   // IT-RT11: the recognition table is what the lookup reads
$r = $gate('198.18.63.10', 'acct6@example.test', $u, 'acct6@example.test');
itrtOk($r === -2, "A6: an address recognised only for another account does not exempt (gate $r)");
$clean();

// ---- B: an invented name behaves the same: same answers, same number of statements, same audit rows
// IT-RT9: this part needs the general log of the PRIVATE server (SET GLOBAL): without the privilege it is SKIPPED (exit 77), not a die further down, and the server's own settings
// are put back at exit whatever happens (the log used to stay on when a later assertion died).
$prevLog = mysqli_fetch_row(mysqli_query($m, "SELECT @@global.log_output, @@global.general_log")) ?: ['FILE', 0];
if (!mysqli_query($m, "SET GLOBAL log_output = 'TABLE'") || !mysqli_query($m, "SET GLOBAL general_log = 1")) { echo "SKIP  the general-log half needs SET GLOBAL on the private test server (" . mysqli_error($m) . ")\n"; exit(77); }
register_shutdown_function(static function () use ($prevLog): void { try { $c = itrtDb(); mysqli_query($c, "SET GLOBAL general_log = " . (int) $prevLog[1]); mysqli_query($c, "SET GLOBAL log_output = '" . mysqli_real_escape_string($c, (string) $prevLog[0]) . "'"); } catch (\Throwable $e) {} });
$tid = (int) $val('SELECT CONNECTION_ID()');
$stmts = function () use ($m, $tid): int {
    $r = mysqli_query($m, "SELECT COUNT(*) FROM mysql.general_log WHERE thread_id = $tid AND command_type IN ('Query','Execute') AND argument NOT LIKE '%general_log%' AND argument NOT LIKE 'SELECT log_id, log_created_at >= (%'");   // the log-window binary search (rivetLogsFloorIdSince) takes as many probes as the table's shape needs, whoever asks
    return (int) mysqli_fetch_row($r)[0];
};
$probe = function (string $ip, string $name, int $uid, string $email) use ($gate, $stmts, $reset): array {
    $reset();
    $b = $stmts();
    $r = $gate($ip, $name, $uid, $email);
    return [$r, $stmts() - $b - 1];   // minus the counting query itself
};
// the failures that put each name at the same state: 26 over 6 addresses each, one spelling (so the account layer and the name layer agree)
$fill = function (string $name, int $uid, string $email, string $base) use ($gate, $reset): void {
    for ($a = 0; $a < 6; $a++) { for ($i = 0; $i < 5; $i++) { $reset(); $gate("$base.$a", $name, $uid, $email); } }
};
$stateRows = [];
foreach ([['a' => 'cold', 'n' => 0], ['a' => 'delay', 'n' => 8], ['a' => 'silent', 'n' => 26]] as $st) {
    $clean();
    $real = ['acct6@example.test', $u, 'acct6@example.test'];
    $ghost = ['ghost6@example.test', 0, ''];
    $counts = [];
    foreach ([$real, $ghost] as $k => [$name, $uid, $email]) {
        $base = "198.18.7" . $k;
        for ($i = 0; $i < $st['n']; $i++) {
            $reset();
            $gate($base . '.' . intdiv($i, 5), $name, $uid, $email);
        }
        if ($redis !== null) { foreach (rivetRedisProvider()->client()->keys(rivetRedisKeyPrefix() . 'logfloor:*') as $fk) { rivetRedisProvider()->client()->del($fk); } }   // the log floor is cached for all callers: both probes must pay for it
        [$rr, $sc] = $probe($base . '.99', $name, $uid, $email);
        $counts[] = [$rr > 0 || $rr === -2 ? 'proceed/401' : 'refused', $rr === -2 ? 'silent' : 'plain', $sc];
    }
    itrtOk($counts[0][0] === $counts[1][0], "B1[{$st['a']}]: a real account and an invented name are answered the same ({$counts[0][0]} / {$counts[1][0]})");
    itrtOk($counts[0][2] === $counts[1][2], "B2[{$st['a']}]: both run the same number of statements ({$counts[0][2]} / {$counts[1][2]})");
}
mysqli_query($m, "SET GLOBAL general_log = 0");
mysqli_query($m, "TRUNCATE mysql.general_log");
$clean();
// B3: the delay is the same for a real account and an invented name (it depends on the typed name's failures, not on whether the name is an account)
$timeIt = function (string $name, int $uid, string $email, string $base) use ($gate, $reset): float {
    for ($i = 0; $i < 12; $i++) { $reset(); $gate($base . '.' . intdiv($i, 5), $name, $uid, $email); }
    $reset();
    $t = microtime(true);
    $gate($base . '.50', $name, $uid, $email);
    return microtime(true) - $t;
};
$tr = $timeIt('acct6@example.test', $u, 'acct6@example.test', '198.18.80');
$tg = $timeIt('ghost6@example.test', 0, '', '198.18.81');
itrtOk($tr > 0.2 && $tg > 0.2 && abs($tr - $tg) < 0.25, sprintf('B3: progressive delay after 12 failures: real %.2fs / invented %.2fs (was 0 for both)', $tr, $tg));
$clean();

// ---- C: OAuth failure counter per bucket
require_once $root . '/src/Integration/IntegrationAuth.php';
foreach (range(1, 22) as $i) {
    \ITFlow\Integration\IntegrationAuth::audit($m, 'Integration Token', 'Failed', 'Token request refused', 7, '2001:db8:60:1::' . dechex($i));
}
\ITFlow\Integration\IntegrationAuth::audit($m, 'Integration Token', 'Failed', 'Token request refused', 7, '198.18.90.1');
$rf = fn(string $ip, ?int $c) => \ITFlow\Integration\IntegrationAuth::recentFailures($m, $ip, $c);
itrtOk($rf('2001:db8:60:1::ffff', null) === 22, 'C1: 22 failures from 22 addresses of one /64 count as 22 for that /64 (' . $rf('2001:db8:60:1::ffff', null) . '; was 0 per exact address)');
itrtOk($rf(rivetAddressBucket('2001:db8:60:1::5'), 7) === 22 && $rf('2001:db8:60:1::5', 8) === 0, 'C2: the bucket key and the raw address agree, and a client filter applies');
itrtOk($rf('2001:db8:60:2::1', null) === 0, 'C3: another /64 is unaffected');
itrtOk($rf('198.18.90.1', null) === 1 && $rf('198.18.90.2', null) === 0, 'C4: an IPv4 address still counts exactly');
// the room check the endpoint uses: a flood from one /64 writes a bounded number of rows
$w = 0;
for ($i = 1; $i <= 80; $i++) { if (rivetLogRoom($m, 'Integration Token', 'Failed', '2001:db8:60:3::' . dechex($i), 25, 600, null, 400)) { \ITFlow\Integration\IntegrationAuth::audit($m, 'Integration Token', 'Failed', 'x', 7, '2001:db8:60:3::' . dechex($i)); $w++; } }
itrtOk($w >= 1 && $w <= 25, "C5: 80 refused token requests from one /64 write $w audit rows (cap 25 per bucket; was 80)");
$clean();

// ---- D: crash-report intake
if ($redis === null) {
    echo "SKIP  redis-server is not available here; the crash-report limiter checks did not run\n";
} else {
    $crashOk = fn(string $ip): bool => api_crash_report_allowed($ip) && api_crash_report_global_ok();   // IT-RT9: the install-wide ceiling is its own check now
    $ok = 0;
    for ($i = 1; $i <= 60; $i++) { if ($crashOk('2001:db8:60:4::' . dechex($i))) { $ok++; } }
    itrtOk($ok === 20, "D1: 60 crash reports, each from a new address of one /64: $ok accepted (per-/64 cap 20; was 60)");
    rivetRedisProvider()->client()->flushdb();
    $ok = 0;
    for ($i = 1; $i <= 300; $i++) { if ($crashOk('198.18.91.' . ($i % 250) . '')) { $ok++; } }
    $ok2 = 0;
    for ($i = 0; $i < 400; $i++) { if ($crashOk('2001:db8:60:' . dechex(0x100 + $i) . '::1')) { $ok2++; } }
    itrtOk($ok + $ok2 <= 200, 'D2: the global ceiling holds: ' . ($ok + $ok2) . ' accepted in total from many addresses (cap 200 per 10 minutes)');
    itrtOk(!$crashOk('198.18.92.1'), 'D3: after the ceiling a brand-new address is refused too');
}
// ---- E: the install namespace on the limiters that used the bare 'rivetit:' prefix
if ($redis !== null) {
    $client = rivetRedisProvider()->client();
    $client->flushdb();
    \ITFlow\Mcp\OAuth\OAuthHttp::allow('oauth:register:all', 60, 3600);
    \ITFlow\Redis\RateLimit::hit('cron-run:x', 3, 60);
    \ITFlow\Redis\Lock::acquire('cron:rt6', 30);
    $keys = $client->keys('*');
    $bare = array_values(array_filter($keys, fn($k) => str_starts_with((string) $k, 'rivetit:rl:') || str_starts_with((string) $k, 'rivetit:lock:')));
    $ns = array_values(array_filter($keys, fn($k) => str_starts_with((string) $k, rivetRedisKeyPrefix())));
    itrtOk($bare === [] && count($ns) >= 3, 'E1: the MCP OAuth limiter, the cron run-now limiter and the lock shim use the install namespace (' . implode(', ', array_map(fn($k) => substr((string) $k, 0, 40), $keys)) . ')');
    $rt = (string) file_get_contents($root . '/mcp_server/ReadTools.php');
    itrtOk(!str_contains($rt, "GlobalRedisClientProvider(), 'rivetit:')") && str_contains($rt, 'self::redisPrefix()'), 'E2: the MCP read limiter takes the install namespace');
    $client->flushdb();
}
mysqli_query($m, "DELETE FROM users WHERE user_id = $u");
$clean();
itrtDone();
