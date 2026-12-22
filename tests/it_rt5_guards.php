<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
// CI-TIMEOUT: 600 (slow by design)
/* IT-RT5 lane A: the sign-in / log-row guards of includes/redis_guards.php and the API sign-in gate.
 *  - rivetLogRoom is per address BUCKET (an IPv6 /64) with a global ceiling, a lock against parallel refusals, on the company clock whatever the session zone
 *  - the API sign-in counters (pair, ident, addr) are per /64; the password step has no account-keyed refusal (no existence oracle); the address-wide
 *    exemption is decided from the address alone; the recognised lookup is lazy
 *  - every guard Redis key carries the install namespace
 *  - writers stamp the company clock; the calendar feed, the tasks PATCH, the project detail, the MCP validator / refresh behave as the review asked
 * Scratch DB only. Runs itself in several modes (Redis down / up, company zone UTC / America/Chicago / Asia/Tokyo); the Redis-up mode is skipped, loudly, when
 * redis-server is not available. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$mode = getenv('ITRT5_MODE') ?: '';
if ($mode === '') {
    $rc = 0;
    foreach ([['down', 'UTC'], ['down', 'America/Chicago'], ['down', 'Asia/Tokyo'], ['up', 'America/Chicago']] as [$redisMode, $tz]) {
        echo "---- redis $redisMode, company zone $tz\n";
        passthru(($redisMode === 'down' ? 'RIVETIT_REDIS_PORT=1 ' : '') . 'RIVETIT_RL_LOCAL_DIR= ITRT5_MODE=' . $redisMode . ' ITRT5_TZ=' . escapeshellarg($tz) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__), $c);
        $rc = max($rc, (int) $c);
    }
    exit($rc);
}
if (getenv('ITRT_CHILD') === '1') {   // the API child server of section F
    require getenv('ITRT_ROOT') . '/api/v1/index.php';
    exit;
}
$tz = getenv('ITRT5_TZ') ?: 'UTC';
$up = $mode === 'up';
if (!$up) { putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1'; }   // IT-RT7: the 'down' sub-modes really have no Redis, whatever the environment offers
if ($up) {
    $redis = rivetitTestStartRedis();
    if ($redis === null) { echo "SKIP  redis-server is not available here; the Redis-up guard checks did not run\n"; exit(77); }   // IT-RT9: 77 = SKIPPED, not passed
}
$m = itrtDb();   // session zone +00:00 = the "database clock"
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = '" . mysqli_real_escape_string($m, $tz) . "' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('tech5@example.test', 'other5@example.test')");
mysqli_query($m, "INSERT INTO users SET user_name='Scratch Tech5', user_email='tech5@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO users SET user_name='Other Five', user_email='other5@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u2 = (int) mysqli_insert_id($m);
$cleanSql = "DELETE FROM logs WHERE log_ip LIKE '198.18.%' OR log_ip LIKE '198.19.%' OR log_ip LIKE '2001:db8:%' OR log_user_id IN ($u, $u2) OR log_type IN ('Integration Token')";
$clean = function () use ($m, $cleanSql, $up): void { mysqli_query($m, $cleanSql); mysqli_query($m, "DELETE FROM login_recognition"); if ($up) { rivetRedisProvider()->client()->flushdb(); } foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/rivetit-rl-*/*.rl') as $lf) { @unlink($lf); } };   // the PRIVATE test Redis only; IT-RT8: and the local counters (Redis-less fallback)
$clean();
$GLOBALS['session_user_agent'] = 'x';
$GLOBALS['session_user_id'] = 0;
$val = fn(string $sql) => mysqli_fetch_row(mysqli_query($m, $sql))[0] ?? null;
$setIp = function (string $ip): void { $GLOBALS['session_ip'] = $ip; };
$logRows = fn(string $where) => (int) $val("SELECT COUNT(*) FROM logs WHERE $where");

// ---- A: rivetLogRoom
// A1: an IPv6 client rotating its interface id inside one /64 writes at most the per-bucket cap, not one row per request
for ($i = 1; $i <= 80; $i++) {
    $ip = '2001:db8:7:1::' . dechex($i);
    if (rivetLogRoom($m, 'Login', 'Throttled', $ip, 10, 300)) { $setIp($ip); logAction('Login', 'Throttled', 'flood probe'); }
}
$n = $logRows("log_type='Login' AND log_action='Throttled' AND log_ip LIKE '2001:db8:7:1:%'");
itrtOk($n >= 1 && $n <= 10, "A1: 80 requests from 80 addresses of one /64 wrote $n 'Login/Throttled' rows (cap 10 per /64; was 80)");
$clean();
// A1b: the same description from the same /64 is written once
$w = 0;
for ($i = 1; $i <= 40; $i++) {
    $ip = '2001:db8:7:2::' . dechex($i);
    if (rivetLogRoom($m, 'Login', 'Throttled', $ip, 10, 300, 'Too many sign-in attempts for a@b.test')) { $setIp($ip); logAction('Login', 'Throttled', 'Too many sign-in attempts for a@b.test'); $w++; }
}
itrtOk($w === 1, "A1b: the same refusal from 40 addresses of one /64 is written once ($w)");
$clean();
// A2: a global ceiling across ALL addresses (distinct IPv4 addresses, one row each)
$w = 0;
for ($i = 0; $i < 450; $i++) {
    $ip = '198.19.' . intdiv($i, 250) . '.' . ($i % 250 + 1);
    if (rivetLogRoom($m, 'Client Login', 'Failed', $ip, 10, 300)) { $setIp($ip); logAction('Client Login', 'Failed', 'sso probe'); $w++; }
}
itrtOk($w <= 400 && $w >= 100, "A2: 450 distinct addresses wrote $w 'Client Login/Failed' rows (global ceiling 400)");
$clean();
// A3: the cap holds whatever zone the company is in (the database session here is +00:00; the rows are stamped on the company clock)
$w = 0;
for ($i = 0; $i < 40; $i++) {
    if (rivetLogRoom($m, 'Client Login', 'Failed', '198.18.3.3', 10, 300)) { $setIp('198.18.3.3'); logAction('Client Login', 'Failed', 'sso probe'); $w++; }
}
itrtOk($w === 10, "A3: 40 requests from ONE address wrote $w rows with the company zone $tz (the cap is 10; was 40 west of the database clock)");
$clean();
// A4: two parallel refusals from one bucket cannot both pass the database check (lock per type+action+bucket)
$m2 = itrtDb();
$a = rivetLogRoom($m, 'Login', 'Throttled', '198.18.4.4', 10, 300, 'race probe');
$b = rivetLogRoom($m2, 'Login', 'Throttled', '198.18.4.4', 10, 300, 'race probe');
itrtOk($a === true && $b === false, 'A4: the second concurrent refusal from the same address does not get a row (first ' . var_export($a, true) . ', second ' . var_export($b, true) . ')');
mysqli_close($m2);
$GLOBALS['rivet_signin_locks'] = [];   // the lock is held to the end of the request; this test reuses the connection
$m->query("SELECT RELEASE_LOCK(CONCAT('sg:', SUBSTR(SHA1(DATABASE()), 1, 12), ':', SUBSTR(SHA1('logroom:Login|Throttled|198.18.4.4'), 1, 32)))");
$clean();
if ($up) {
    // A5: a suppressed repeat of a deduplicated row writes a running count into that row
    $d = 'Too many sign-in attempts for note@b.test';
    if (rivetLogRoom($m, 'Login', 'Throttled', '198.18.5.5', 10, 300, $d)) { $setIp('198.18.5.5'); logAction('Login', 'Throttled', $d); }
    for ($i = 0; $i < 6; $i++) { rivetLogRoom($m, 'Login', 'Throttled', '198.18.5.5', 10, 300, $d); }
    $desc = (string) $val("SELECT log_description FROM logs WHERE log_type='Login' AND log_action='Throttled' AND log_ip='198.18.5.5' ORDER BY log_id DESC LIMIT 1");
    itrtOk($logRows("log_type='Login' AND log_action='Throttled' AND log_ip='198.18.5.5'") === 1 && preg_match('/\((?:at least )?\d+ refused in this window\)$/', $desc) === 1, "A5: one row, carrying the size of the attack: '$desc'");
    $clean();
}

// ---- B: the API sign-in gate
// IT-RT6: -2 is the silent account refusal (a plain wrong-password answer, not a 429): it counts as "proceeds" in these 200/429 sequences
$gate = function (string $ip, string $ident, int $uid, string $email) use ($m) { $r = rivetApiSigninGate($m, $ip, $ident, $uid, $email, 'password', $uid > 0 ? 'Tech failed password on mobile API login' : 'Mobile API sign-in failed for an unknown account'); return $r === -2 ? 1 : $r; };
// B1: address-wide cap per /64: one invented name per address of one /64
$res = [];
for ($i = 1; $i <= 32; $i++) { $res[] = $gate('2001:db8:8:1::' . dechex($i), "invented$i@example.test", 0, '') > 0 ? 200 : 429; }
itrtOk(count(array_filter($res, fn($c) => $c === 200)) === 25 && $res[25] === 429, 'B1: invented names from 32 addresses of one /64: the 26th is refused (' . implode(',', array_slice($res, 22, 5)) . '; was never)');
$clean();
// B2: ONE typed name from rotating addresses of a /64 is capped to 5 (per bucket), recognised address or not
$res = [];
for ($i = 1; $i <= 7; $i++) { $res[] = $gate('2001:db8:8:2::' . dechex($i), 'tech5@example.test', $u, 'tech5@example.test') > 0 ? 200 : 429; }
itrtOk($res === [200, 200, 200, 200, 200, 429, 429], 'B2: one name from 7 addresses of a /64: ' . implode(',', $res) . ' (was 7 x 200)');
$clean();
// B3: no account-existence oracle: a real account's two identifiers and an invented pair of names are answered the same
$seq = function (array $names, int $uid, string $email, string $base) use ($gate): array {
    $o = [];
    foreach ($names as $i => $n) { $o[] = $gate($base . $i, $n, $uid, $email) > 0 ? 200 : 429; }
    return $o;
};
$mix = fn(string $a, string $b) => [$a, $b, $a, $b, $a, $b, $a, $b, $a, $b, $a, $b];
$real = [];
$ghost = [];
foreach ([1, 2] as $k) {   // twelve requests from ONE address: 3 + 3, then more, mixing the e-mail with the display name
    $real = array_map(fn($n) => $gate('198.18.6.1', $n, $u, 'tech5@example.test') > 0 ? 200 : 429, $mix('tech5@example.test', 'Scratch Tech5'));
    $clean();
    $ghost = array_map(fn($n) => $gate('198.18.6.1', $n, 0, '') > 0 ? 200 : 429, $mix('ghost5@example.test', 'Ghost Five'));
    $clean();
}
itrtOk($real === $ghost, 'B3: mixing e-mail and display name from one address: real ' . implode('', array_map(fn($c) => $c === 200 ? 'o' : 'X', $real)) . ' = invented ' . implode('', array_map(fn($c) => $c === 200 ? 'o' : 'X', $ghost)));
// IT-RT9 B3c: $gate folds the silent refusal (-2) into 'proceeds'. Keep the RAW kinds too (o = answered, s = silent -2, X = 429) over 40 failures spread over addresses and both identifiers, so a
// regression that makes a real account answer differently from an invented name (429 instead of the plain wrong-password answer, or the reverse) fails here.
$raw = fn(string $ip, string $n, int $uid, string $em): string => (function (int $r): string { return $r > 0 ? 'o' : ($r === -2 ? 's' : 'X'); })(rivetApiSigninGate($m, $ip, $n, $uid, $em, 'password', $uid > 0 ? 'Tech failed password on mobile API login' : 'Mobile API sign-in failed for an unknown account'));
$kinds = function (array $names, int $uid, string $em, string $base) use ($raw, $clean): string { $o = ''; for ($i = 0; $i < 40; $i++) { $o .= $raw($base . ($i % 4) . '.' . ($i + 1), $names[$i % 2], $uid, $em); } $clean(); return $o; };
$kReal = $kinds(['tech5@example.test', 'Scratch Tech5'], $u, 'tech5@example.test', '198.18.10.');
$kGhost = $kinds(['ghost5@example.test', 'Ghost Five'], 0, '', '198.18.10.');
// The raw strings DIFFER by design after the account ceiling (only a real account has one: it gets 's', the silent refusal, which a client sees as a plain wrong password; the side-channel
// part of that is the round-7 timing item owned by the gate). What must never differ is what the client sees: answered (o/s) versus 429 (X), and where the 429s start.
$seen = fn(string $k): string => strtr($k, 's', 'o');
itrtOk($seen($kReal) === $seen($kGhost), "B3c: client-visible verdicts over 40 failures (answered / 429) are identical for a real account and an invented name (raw: real $kReal / invented $kGhost)");
// B3b: account-wide failures spread over addresses and both identifiers (the old uid-keyed 25 ceiling) do not refuse a real name sooner than an invented one
foreach ([['tech5@example.test', $u, 'tech5@example.test'], ['Scratch Tech5', $u, 'tech5@example.test'], ['ghost5@example.test', 0, ''], ['Ghost Five', 0, '']] as $j => [$n, $uid, $em]) {
    for ($a = 0; $a < 3; $a++) { for ($i = 0; $i < 5; $i++) { $gate("198.18.7.$j$a", $n, $uid, $em); } }   // 15 failures for each name over 3 addresses
}
$p1 = $gate('198.18.7.200', 'tech5@example.test', $u, 'tech5@example.test') > 0;
$p2 = $gate('198.18.7.201', 'ghost5@example.test', 0, '') > 0;
itrtOk($p1 === $p2, 'B3b: after 15 + 15 failures over both identifiers the real e-mail and the invented name get the same answer (' . var_export($p1, true) . ' / ' . var_export($p2, true) . ')');
$clean();
// B4: the address-wide exemption looks at the ADDRESS only
for ($i = 0; $i < 26; $i++) { $gate('198.18.8.8', "inv$i@example.test", 0, ''); }
$probe = fn(string $ip) => [$gate($ip, 'tech5@example.test', $u, 'tech5@example.test') > 0, $gate($ip, 'Scratch Tech5', $u, 'tech5@example.test') > 0, $gate($ip, 'ghost5@example.test', 0, '') > 0];
$cold = $probe('198.18.8.8');
itrtOk($cold === [false, false, false], 'B4: an address with no sign-in history, past the 25-name cap, refuses a real e-mail, a real display name and an invented name alike');
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x', log_ip='198.18.8.8', log_user_id=$u2");   // ANOTHER account signed in from here
itrtSeedRecognition($m);   // IT-RT11: the recognition table is what the lookup reads
unset($GLOBALS['rivet_addr_recognised']);   // the verdict is cached once per request
$warm = $probe('198.18.8.8');
itrtOk($warm === [true, true, true], 'B4: once anyone has signed in from the address, all three are let through (decided from the address, not the typed name)');
$clean();
// B5: the recognised check is lazy and costs the same for a real and an invented name below the caps (query counts as a timing proxy)
$q = function () use ($m): int { $r = mysqli_fetch_row(mysqli_query($m, "SHOW SESSION STATUS LIKE 'Com_stmt_execute'")); $s = mysqli_fetch_row(mysqli_query($m, "SHOW SESSION STATUS LIKE 'Com_select'")); return (int) $r[1] + (int) $s[1]; };
$gate('198.18.9.1', 'warm@example.test', 0, '');   // the identifier tag statement is prepared once
$c0 = $q(); $gate('198.18.9.2', 'tech5@example.test', $u, 'tech5@example.test'); $c1 = $q(); $gate('198.18.9.3', 'ghost9@example.test', 0, ''); $c2 = $q();
itrtOk(($c1 - $c0) === ($c2 - $c1), 'B5: a real and an invented name below the caps run the same number of statements (' . ($c1 - $c0) . ' / ' . ($c2 - $c1) . ')');
$clean();
// B6: web address lockout per /64
mysqli_query($m, "DELETE FROM logs WHERE log_type='Login'");
$floor = rivetLogsFloorIdSince($m, 600);
for ($i = 1; $i <= 16; $i++) { $ip = '2001:db8:9:1::' . dechex($i); mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='x', log_ip='$ip'" . rivetLogClockSql($m)); }
itrtOk(rivetLoginAddressFailures($m, '2001:db8:9:1::ffff', $floor, 600) === 16 && rivetLoginAddressFailures($m, '2001:db8:9:2::1', $floor, 600) === 0, 'B6: the web address lockout counts the whole /64 (16 failures from 16 addresses), not the exact address');
$clean();

// ---- C: one clock
$GLOBALS['mysqli'] = $m;
\ITFlow\Integration\IntegrationAuth::audit($m, 'Integration Token', 'Rejected', 'clock probe', 0, '198.18.10.1');
$diff = (int) $val("SELECT TIMESTAMPDIFF(SECOND, log_created_at, " . rivetGuardNow($m) . ") FROM logs WHERE log_type='Integration Token' AND log_ip='198.18.10.1' ORDER BY log_id DESC LIMIT 1");
itrtOk(abs($diff) <= 5, "C1: IntegrationAuth::audit stamps the company clock ($tz), diff {$diff}s (it used the connection clock: ~hours off)");
$clean();
$src = fn(string $f) => (string) file_get_contents("$root/$f");
foreach (['client/login_reset.php', 'admin/post/users.php'] as $f) {
    $bad = 0;
    foreach (explode("\n", $src($f)) as $line) {
        if (str_contains($line, 'INSERT INTO logs SET') && !str_contains($line, 'rivetLogClockSql')) { $bad++; }
    }
    itrtOk($bad === 0, "C2: every direct INSERT INTO logs in $f stamps the company clock");
}
itrtOk(substr_count($src('includes/redis_guards.php'), 'NOW()') === 2, 'C3: the guard queries no longer read the session clock (NOW() is left only in rivetGuardNow()\'s own fallback and comment)');

if ($up) {
    // ---- D: install namespace
    $prefix = rivetRedisKeyPrefix();
    itrtOk($prefix === 'rivetit:' . redisChannelNamespace() . ':', "D1: the guard key prefix carries the install namespace ($prefix)");
    $ns = fn(string $db) => trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('$GLOBALS["database"]=' . var_export($db, true) . '; require ' . var_export($root . '/includes/redis_channels.php', true) . '; echo redisChannelNamespace();')));
    itrtOk($ns('install_a') !== '' && $ns('install_a') !== $ns('install_b'), 'D2: two installs (two databases) get two namespaces');
    $client = rivetRedisProvider()->client();
    // a key written by ANOTHER install for the same numeric user id (the first admin of every install is user 9)
    $foreign = 'rivetit:' . $ns('install_other') . ':recog:' . $u . ':' . hash('sha256', rivetAddressBucket('198.51.100.77'));
    $client->setex($foreign, 60, '1');
    itrtOk(rivetRecognisedCached($m, 'tech5@example.test', '198.51.100.77') === false, "D3: a recognised-address key from another install on the same Redis is not honoured");
    rivetRecognisedRemember($u, '198.51.100.78');
    itrtOk(rivetRecognisedCached($m, 'tech5@example.test', '198.51.100.78') === true && rivetAddressRecognised($m, '198.51.100.78') === true, 'D4: this install\'s own sign-in is remembered (per account and per address)');
    itrtOk(str_starts_with(rivetRecognisedAddrKey('198.51.100.78'), $prefix) && str_starts_with(rivetRecognisedKey($u, '198.51.100.78'), $prefix), 'D5: recog keys use the namespaced prefix');
    $client->del($foreign);
}

// ---- E: static checks of the wiring
$idx = $src('api/v1/index.php');
itrtOk(str_contains($idx, "'auth_ip:' . \$auth_ip") && str_contains($idx, '$auth_ip = rivetAddressBucket(') && str_contains($idx, "'portal_auth_ip:' . rivetAddressBucket(") && str_contains($idx, "'int_bad_ip:' . rivetAddressBucket(") && str_contains($idx, "'legacy_off_ip:' . rivetAddressBucket("), 'E1: auth_ip, portal_auth_ip, int_bad_ip and legacy_off_ip are keyed on the address bucket');
itrtOk(str_contains($idx, "rivetLogRoom(\$mysqli, 'Integration Token', 'Rejected'") && str_contains($idx, "'Legacy Key Refused'"), 'E2: the bad-bearer and legacy-key audit rows go through rivetLogRoom (database-counted cap, global ceiling)');
$pa = $src('api/v1/portal_auth.php');
itrtOk(preg_match("/user_config_force_mfa.*?'code' => 'mfa_required'/s", $pa) === 1, 'E3: the employee sign-in refusal for "require 2FA" carries code mfa_required');
$val1 = $src('src/Mcp/OAuth/BuiltinTokenValidator.php');
itrtOk(strpos($val1, 'userMayUseMcp($userId)') !== false && strpos($val1, 'userMayUseMcp($userId)') < strpos($val1, 'touchGrant('), 'E4: a blocked agent\'s MCP call does not touch the consent');
$svc = $src('src/Mcp/OAuth/OAuthService.php');
$rf = substr($svc, (int) strpos($svc, 'private function refresh('));
itrtOk(strpos($rf, 'userMayUseMcp') < strpos($rf, 'redeemRefresh('), 'E5: the MFA-blocked refusal comes before the refresh token is spent');
$lg = $src('login.php');
itrtOk(str_contains($lg, 'The server is busy. Please try again in a moment.') && substr_count($lg, 'rivetLogRoomWide(') === 2 && str_contains($lg, 'rivetLoginAddressFailures('), 'E6: login.php: busy lock message, MFA throttle rows on their own cap, address lockout per bucket');

// ---- F: HTTP
mysqli_query($m, "INSERT IGNORE INTO user_roles SET role_id = 9005, role_name = 'ItrtAdmin5', role_is_admin = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('adm5@example.test')");
mysqli_query($m, "INSERT INTO users SET user_name='adm5', user_email='adm5@example.test', user_type=1, user_status=1, user_role_id=9005, user_auth_method='local', user_password='x'");
$adm = (int) mysqli_insert_id($m);
$raw = bin2hex(random_bytes(32));
mysqli_query($m, "INSERT INTO api_tokens SET token_user_id = $adm, token_hash = '" . hash('sha256', $raw) . "', token_name = 't', token_enc_master_key = '', token_enc_master_iv = '', token_created_at = NOW()");
mysqli_query($m, "DELETE FROM user_client_permissions WHERE user_id = $adm");
mysqli_query($m, "DELETE FROM clients WHERE client_id IN (9101, 9102)");
mysqli_query($m, "INSERT INTO clients SET client_id = 9101, client_name = 'ZA five'");
mysqli_query($m, "INSERT INTO clients SET client_id = 9102, client_name = 'ZB five'");
mysqli_query($m, "INSERT INTO user_client_permissions SET user_id = $adm, client_id = 9101");
mysqli_query($m, "DELETE FROM tasks WHERE task_id IN (91001, 91002, 91003)");
mysqli_query($m, "DELETE FROM tickets WHERE ticket_id IN (91001, 91002, 91003)");
mysqli_query($m, "DELETE FROM projects WHERE project_id = 91001");
mysqli_query($m, "DELETE FROM project_milestones WHERE milestone_project_id = 91001");
mysqli_query($m, "INSERT INTO projects SET project_id = 91001, project_name = 'deptA project', project_client_id = 9101");
mysqli_query($m, "INSERT INTO project_milestones SET milestone_id = 91001, milestone_project_id = 91001, milestone_name = 'm1'");
mysqli_query($m, "INSERT INTO tickets SET ticket_id = 91001, ticket_client_id = 9101, ticket_project_id = 91001, ticket_subject = 'ZA visible ticket'");
mysqli_query($m, "INSERT INTO tickets SET ticket_id = 91002, ticket_client_id = 9102, ticket_project_id = 91001, ticket_subject = 'ZB HIDDEN ticket'");
mysqli_query($m, "INSERT INTO tickets SET ticket_id = 91003, ticket_client_id = 0, ticket_project_id = 91001, ticket_subject = 'global ticket'");
mysqli_query($m, "INSERT INTO tasks SET task_id = 91001, task_name = 'visible task', task_ticket_id = 91001");
mysqli_query($m, "INSERT INTO tasks SET task_id = 91002, task_name = 'HIDDEN task', task_ticket_id = 91002");
mysqli_query($m, "INSERT INTO tasks SET task_id = 91003, task_name = 'global task', task_ticket_id = 91003");
[$port] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'ITRT5_MODE' => 'child', 'RIVETIT_REDIS_PORT' => $up ? (string) getenv('RIVETIT_REDIS_PORT') : '1']);
$hdr = ["Authorization: Bearer $raw"];
$r = itrtHttp("http://127.0.0.1:$port/api/v1/projects/91001", 'GET', null, $hdr);
$j = json_decode($r['body'], true) ?: [];
$names = array_column($j['tasks'] ?? [], 'name');
$subjects = array_column($j['tickets'] ?? [], 'subject');
itrtOk($r['code'] === 200 && in_array('visible task', $names, true) && in_array('global task', $names, true) && !in_array('HIDDEN task', $names, true), 'F1: project detail: another department\'s ticket task is not listed (' . implode('|', $names) . ')');
itrtOk(in_array('ZA visible ticket', $subjects, true) && in_array('global ticket', $subjects, true) && !in_array('ZB HIDDEN ticket', $subjects, true), 'F2: project detail: another department\'s ticket is not listed (' . implode('|', $subjects) . ')');
$r = itrtHttp("http://127.0.0.1:$port/api/v1/projects", 'GET', null, $hdr);
$pj = json_decode($r['body'], true) ?: [];
$prow = null;
foreach ($pj['data'] ?? [] as $p) { if (($p['id'] ?? 0) === 91001) { $prow = $p; } }
itrtOk($prow !== null && $prow['ticket_count'] === 3 && $prow['task_count'] === 3 && $prow['ticket_hidden_count'] === 1 && $prow['task_hidden_count'] === 1, 'F3: IT-RT6: project list counts are the web totals (every row) plus the hidden counts (tickets ' . ($prow['ticket_count'] ?? '?') . ' of 3, tasks ' . ($prow['task_count'] ?? '?') . ' of 3, hidden ' . ($prow['ticket_hidden_count'] ?? '?') . '/' . ($prow['task_hidden_count'] ?? '?') . ')');
// a task on a global ticket inside ANOTHER department's project: a milestone / label edit is refused with a code, not silently dropped
mysqli_query($m, "INSERT INTO projects SET project_id = 91002, project_name = 'deptB project', project_client_id = 9102");
mysqli_query($m, "INSERT INTO tickets SET ticket_id = 91004, ticket_client_id = 0, ticket_project_id = 91002, ticket_subject = 'global in B'");
mysqli_query($m, "INSERT INTO tasks SET task_id = 91004, task_name = 'on-global-in-B', task_ticket_id = 91004");
$r = itrtHttp("http://127.0.0.1:$port/api/v1/tasks/91004", 'PATCH', json_encode(['milestone_id' => 1]), array_merge($hdr, ['Content-Type: application/json']));
$tj = json_decode($r['body'], true) ?: [];
itrtOk($r['code'] === 403 && ($tj['code'] ?? '') === 'project_not_accessible', "F4: PATCH milestone on a task of another department's project: HTTP {$r['code']} code " . ($tj['code'] ?? '-') . ' (was 200 and nothing saved)');
$r = itrtHttp("http://127.0.0.1:$port/api/v1/tasks/91004", 'PATCH', json_encode(['name' => 'renamed-by-patch']), array_merge($hdr, ['Content-Type: application/json']));
itrtOk($r['code'] === 200 && (string) $val("SELECT task_name FROM tasks WHERE task_id = 91004") === 'renamed-by-patch', "F5: control: a plain field edit of that task still works (HTTP {$r['code']})");
mysqli_query($m, "DELETE FROM tasks WHERE task_id BETWEEN 91001 AND 91004"); mysqli_query($m, "DELETE FROM tickets WHERE ticket_id BETWEEN 91001 AND 91004");
mysqli_query($m, "DELETE FROM project_milestones WHERE milestone_project_id IN (91001, 91002)"); mysqli_query($m, "DELETE FROM projects WHERE project_id IN (91001, 91002)");
mysqli_query($m, "DELETE FROM user_client_permissions WHERE user_id = $adm"); mysqli_query($m, "DELETE FROM clients WHERE client_id IN (9101, 9102)");
mysqli_query($m, "DELETE FROM api_tokens WHERE token_user_id = $adm"); mysqli_query($m, "DELETE FROM users WHERE user_id = $adm");

// F6/F7: calendar feed of an MFA-blocked agent
[$web] = itrtStartServer('', [], $root);
$tok = bin2hex(random_bytes(32));
mysqli_query($m, "DELETE FROM user_calendar_tokens WHERE user_id = $u");
mysqli_query($m, "INSERT INTO user_calendar_tokens (user_id, token) VALUES ($u, '$tok')");
mysqli_query($m, "UPDATE users SET user_auth_method='local', user_token='' WHERE user_id = $u");
mysqli_query($m, "DELETE FROM user_settings WHERE user_id = $u");
mysqli_query($m, "INSERT INTO user_settings SET user_id = $u, user_config_force_mfa = 0");
$r = itrtHttp("http://127.0.0.1:$web/agent/calendar_feed.php?token=$tok");
itrtOk($r['code'] === 200 && str_contains($r['body'], 'BEGIN:VCALENDAR'), "F6: control: an agent who is not blocked gets the feed (HTTP {$r['code']})");
mysqli_query($m, "UPDATE user_settings SET user_config_force_mfa = 1 WHERE user_id = $u");
$r = itrtHttp("http://127.0.0.1:$web/agent/calendar_feed.php?token=$tok");
itrtOk($r['code'] === 403 && !str_contains($r['body'], 'BEGIN:VCALENDAR'), "F7: an agent blocked by MFA enforcement gets no feed (HTTP {$r['code']}; was 200 with ticket data)");
mysqli_query($m, "DELETE FROM user_calendar_tokens WHERE user_id = $u"); mysqli_query($m, "DELETE FROM user_settings WHERE user_id = $u");

$clean();
mysqli_query($m, "DELETE FROM users WHERE user_id IN ($u, $u2)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
itrtDone();
