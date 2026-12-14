<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT7 lane A: (A) the address bucket is matched in SQL (rivetBucketSql) and agrees with rivetAddressBucket() for every spelling of an address, and the counters
 * answer from ONE row however many addresses failed; (B) rivetLogRoom: the all-addresses ceiling is spent by rows written, not by refused attempts, and when it
 * is reached ONE summary row says so. Scratch DB; the Redis halves use a private redis-server (skipped loudly without one). */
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
// IT-RT9: a setup INSERT that fails (full scratch disk, bad row) is a SETUP error (exit 2), not a logic failure of the assertion that counts the rows.
$must = function (string $sql) use ($m): void { if (!mysqli_query($m, $sql) || mysqli_affected_rows($m) < 1) { fwrite(STDERR, "SETUP FAILED (" . substr($sql, 0, 60) . "...): " . mysqli_error($m) . "\n"); exit(2); } };
$clean = function () use ($m, $redis): void { mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.18.9%' OR log_ip LIKE '2001:db8:79%' OR log_ip LIKE '::ffff:198.18.9%' OR log_type = 'RT7 Room'"); if ($redis !== null) { rivetRedisProvider()->client()->flushdb(); } foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/rivetit-rl-*/*.rl') as $lf) { @unlink($lf); } /* IT-RT8: the local counters (Redis down) are state too */ };
$clean();
$GLOBALS['session_user_agent'] = 'x';
$GLOBALS['session_user_id'] = 0;
echo "== $mode\n";
// ---- A: SQL bucket == PHP bucket for every spelling
$ips = ['198.18.91.1', '198.18.91.2', '::ffff:198.18.91.1', '::ffff:c612:5b01', '::FFFF:198.18.91.1', '2001:db8:79:1::5', '2001:DB8:79:1:0:0:0:9', '2001:db8:79:1:abcd::1', '2001:db8:79:2::5', '2001:db8:79:1', 'not-an-ip', '', '2001:db8:79:1::'];
$ok = true;
foreach (['198.18.91.1', '2001:db8:79:1::77', '::ffff:198.18.91.1', '2001:db8:79:2::1', '198.18.91.3'] as $probe) {
    $bucket = rivetAddressBucket($probe);
    $cond = rivetBucketSql($bucket);
    foreach ($ips as $ip) {
        $sqlSays = (int) mysqli_fetch_row(mysqli_query($m, "SELECT $cond FROM (SELECT '" . mysqli_real_escape_string($m, $ip) . "' AS log_ip) t"))[0];
        $phpSays = (int) (rivetAddressBucket($ip) === $bucket && @inet_pton($ip) !== false);
        if ($sqlSays !== $phpSays) { $ok = false; echo "  MISMATCH probe=$probe bucket=$bucket ip=$ip sql=$sqlSays php=$phpSays\n"; }
    }
}
itrtOk($ok, 'A1: the SQL bucket condition agrees with rivetAddressBucket() for IPv4, mapped (3 spellings) and IPv6 (2 spellings), junk and empty strings');
// one row, many addresses
$vals = [];
for ($i = 0; $i < 3000; $i++) { $vals[] = "('Login','Failed','Failed login attempt using x','2001:db8:79:" . dechex(0x100 + $i) . "::1',0,UTC_TIMESTAMP())"; }
$must("INSERT INTO logs (log_type,log_action,log_description,log_ip,log_user_id,log_created_at) VALUES " . implode(',', $vals));
$must("INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='Failed login attempt using x', log_ip='2001:db8:79:105::99', log_user_id=0, log_created_at=UTC_TIMESTAMP()");
$floor = rivetLogsFloorIdSince($m, 600);
$t = microtime(true);
$n = rivetLoginAddressFailures($m, '2001:db8:79:105::5', $floor, 600);
$dt = microtime(true) - $t;
itrtOk($n === 2, "A2: rivetLoginAddressFailures counts the /64 only ($n of 3001 rows from 3000 /64s, " . round($dt * 1000) . ' ms)');
$c = rivetApiSigninCounts($m, '2001:db8:79:105::5', 0, '[k:abc]');
itrtOk(is_array($c) && $c['addr'] === 0, 'A3: rivetApiSigninCounts runs on the new single-row query (API rows only: 0 here)');
mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '2001:db8:79%'");
$must("INSERT INTO logs SET log_type='API Login', log_action='Failed', log_description='x [k:abc]', log_ip='2001:db8:79:7::1', log_user_id=0, log_created_at=UTC_TIMESTAMP()");
$must("INSERT INTO logs SET log_type='API Login', log_action='Failed', log_description='x [k:abc]', log_ip='2001:db8:79:7::2', log_user_id=0, log_created_at=UTC_TIMESTAMP()");
$must("INSERT INTO logs SET log_type='API Login', log_action='Failed', log_description='x [k:abc]', log_ip='2001:db8:79:8::2', log_user_id=0, log_created_at=UTC_TIMESTAMP()");
$c = rivetApiSigninCounts($m, '2001:db8:79:7::99', 0, '[k:abc]');
itrtOk($c['addr'] === 2 && $c['ident'] === 2 && $c['identAll'] === 3, "A4: per-bucket and all-address counts come from one query (addr {$c['addr']} ident {$c['ident']} identAll {$c['identAll']})");
$clean();

// ---- B: rivetLogRoom (family 'RT7 Room' / 'Failed', all-addresses ceiling 40)
$write = function (string $ip, string $desc) use ($m): bool {
    if (!rivetLogRoom($m, 'RT7 Room', 'Failed', $ip, 10, 300, $desc, 40)) { return false; }
    $GLOBALS['session_ip'] = $ip;
    logAction('RT7 Room', 'Failed', $desc);
    return true;
};
$fam = fn(string $extra = '') => (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type = 'RT7 Room' AND log_action = 'Failed'$extra"))[0];
$w = 0;
for ($i = 0; $i < 450; $i++) { if ($write('198.18.90.1', "Too many sign-in attempts for flood$i@example.test")) { $w++; } unset($GLOBALS['rivet_addr_recognised']); }
itrtOk($w === 10, "B1 [$mode]: 450 refused requests with new e-mails from one address wrote $w rows (the per-address cap is 10)");
$ok = $write('198.18.90.77', 'Too many sign-in attempts for victim@example.test');
itrtOk($ok, "B2 [$mode]: the refused flood did not use up the all-addresses ceiling: a real row from another address is still written (was: dropped while Redis was up)");
$clean();
$w = 0;
for ($i = 0; $i < 90; $i++) { if ($write("198.18.9" . intdiv($i, 250) . "." . ($i % 250 + 1), "Too many sign-in attempts for t$i@example.test")) { $w++; } }
$sum = $fam(" AND log_description LIKE 'Further %suppressed%'");
itrtOk($w >= 40 && $w <= 45 && $sum === 1, "B3 [$mode]: 90 addresses, ceiling 40: $w rows written (40, plus the reserved first row of each further description, up to 45: a reserve pool of an eighth), then exactly $sum summary row (was: the rest vanished with no trace)");
$aud = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM audit_events WHERE event_type = 'auth.log_ceiling'"))[0];
itrtOk($aud >= 1, "B4 [$mode]: and an audit event ($aud)");
$clean();
// B5: a deduplicated refusal row carries how many repeats were suppressed, and the number is not stale after a short burst (Redis counts them)
if ($redis !== null) {
    $w = 0;
    for ($i = 0; $i < 500; $i++) { if (rivetLogRoom($m, 'RT7 Room', 'Throttled', '198.18.90.5', 10, 300, 'Too many sign-in attempts for same@example.test', 400)) { $GLOBALS['session_ip'] = '198.18.90.5'; logAction('RT7 Room', 'Throttled', 'Too many sign-in attempts for same@example.test'); $w++; } }
    $d = (string) mysqli_fetch_row(mysqli_query($m, "SELECT log_description FROM logs WHERE log_type = 'RT7 Room' AND log_action = 'Throttled' ORDER BY log_id DESC LIMIT 1"))[0];
    preg_match('/\((?:at least )?(\d+) refused/', $d, $mm);
    itrtOk($w === 1 && (int) ($mm[1] ?? 0) >= 250, "B5 [$mode]: 500 identical refusals wrote one row and it reads '$d' (was: stale, rewritten only every 30 s)");
    $clean();
}

// ---- C: the recognised-address lookups are bounded by time (30 days), not by the newest 400000 rows
mysqli_query($m, "DELETE FROM users WHERE user_email = 'rec7@example.test'");
$must("INSERT INTO users SET user_name='Rec Seven', user_email='rec7@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$ru = (int) mysqli_insert_id($m);
$must("INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x', log_ip='2001:db8:79:3::5', log_user_id=$ru, log_created_at=UTC_TIMESTAMP() - INTERVAL 2 DAY");
itrtSeedRecognition($m);   // IT-RT11: the recognition table is what the lookup reads
$must("INSERT INTO logs (log_type,log_action,log_description,log_ip,log_user_id,log_created_at) SELECT 'RT7 Filler','x','x','198.18.99.1',0,UTC_TIMESTAMP() - INTERVAL 1 DAY FROM seq_1_to_450000");
$cnt = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type = 'RT7 Filler'"))[0];
unset($GLOBALS['rivet_addr_recognised']);
itrtOk($cnt === 450000 && rivetLoginRecognisedIp('rec7@example.test', '2001:db8:79:3::99'), "C1 [$mode]: a success row 2 days old is still found under $cnt newer rows from other traffic (was: lost after 400000)");
itrtOk(rivetAddressRecognised($m, '2001:db8:79:3::1'), "C2 [$mode]: the address-wide lookup finds it too");
itrtOk(!rivetLoginRecognisedIp('rec7@example.test', '2001:db8:79:4::99') && !rivetLoginRecognisedIp('nobody7@example.test', '2001:db8:79:3::99'), "C3 [$mode]: another /64, or another account, is not recognised");
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'RT7 Filler'");
mysqli_query($m, "DELETE FROM users WHERE user_id = $ru");
$clean();
if ($mode === 'redis up') {
    mysqli_close($m);   // releases the request-long named locks the guards took, so the second run does not wait on this one
    passthru('RT7_NOREDIS=1 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__), $rc);
    if ($rc !== 0) { echo "FAIL  the redis-down half failed\n"; exit(1); }
}
itrtDone();
