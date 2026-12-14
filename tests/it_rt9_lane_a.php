<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT9 lane A. Scratch DB; Redis is deliberately NOT started (RIVETIT_REDIS_PORT points at nothing: every limiter must hold with the local counters).
 *  A  token endpoint: no install-wide bucket anonymous traffic can spend (oauth_all)
 *  B  crash reports: install-wide ceilings only for stored reports, per-caller dedupe, a refusal leaves a row
 *  C  web sign-in: raw typed e-mail (apostrophe), address-lockout relief ceiling, relief cost bounds
 *  D  API sign-in gate: refuse first (stale-duplicate proof of the delay order)
 *  E  log room reserve, alert targeting, misc */
define('FROM_API', 1);
// IT-RT13: Redis is forced off HERE (an unreachable port, whatever the caller's environment named), not left to the bootstrap default; asserted below
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
$mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
require_once $root . '/api/v1/includes/api_ratelimit.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.237' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$GLOBALS['session_user_agent'] = 'x';
$GLOBALS['session_user_id'] = 0;
$val = fn(string $sql) => mysqli_fetch_row(mysqli_query($m, $sql))[0] ?? null;
$wipeRl = function (): void { foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/rivetit-rl-*/*.rl') as $f) { @unlink($f); } };
$wipeRl();
$reset = function (): void { unset($GLOBALS['rivet_addr_recognised'], $GLOBALS['rivet_recog_memo']); };
echo '  redis guards on: ' . (rivetRedisGuardsOn() ? 'yes (but the port is unreachable)' : 'no') . "\n";
$__rp = @fsockopen('127.0.0.1', (int) getenv('RIVETIT_REDIS_PORT'), $__en, $__es, 0.5);
itrtOk($__rp === false && getenv('RIVETIT_REDIS_PORT') === '1', 'R0: Redis is really off for this test (port ' . getenv('RIVETIT_REDIS_PORT') . ' refuses the connection): every limiter below ran on the local counters and the database');
if (is_resource($__rp)) { fclose($__rp); }
mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.19.9%' OR log_ip = '127.0.0.1' OR log_description LIKE '%r9.test%'");

// ---- A: the token endpoint has no install-wide bucket
$oauthSrc = (string) file_get_contents($root . '/api/v1/oauth.php');
itrtOk(preg_match("/api_rate_limit\\('oauth_all'/", $oauthSrc) === 0, 'A1 (static): api/v1/oauth.php no longer spends an install-wide oauth_all bucket before client authentication');
[$port, $proc] = itrtStartServer($root . '/tests/support/oidc_router.php', ['RIVETIT_RL_LOCAL_DIR' => (string) getenv('RIVETIT_RL_LOCAL_DIR')], $root);
$base = "http://127.0.0.1:$port";
$cl = \ITFlow\Integration\IntegrationAuth::createClient($m, 'R9 token client', null, ['api:tickets:read'], '', null, 1, true, []);
// what 21 addresses of junk used to do: the shared counter is already far over 600 this minute
for ($i = 0; $i < 700; $i++) { rivetRateLimitLocal('api:oauth_all', 600, 60); }
$post = fn(array $f, array $h = []) => itrtHttp($base . '/api/v1/oauth/token', 'POST', http_build_query($f), array_merge(['Content-Type: application/x-www-form-urlencoded'], $h));
$r = $post(['grant_type' => 'client_credentials', 'client_id' => $cl['client_uid'], 'client_secret' => $cl['secret']]);
itrtOk($r['code'] === 200 && str_contains($r['body'], 'access_token'), 'A2: a valid client still gets a token while the old install-wide counter is over its limit (' . $r['code'] . '; it was 429 for everybody)');
// junk from the same address spends only that address's own budget
$codes = [];
for ($i = 0; $i < 35; $i++) { $codes[] = $post(['grant_type' => 'client_credentials', 'client_id' => 'ic_nope' . $i, 'client_secret' => 'x'])['code']; }
itrtOk(in_array(429, $codes, true) && $codes[0] === 401, 'A3: junk from one address is refused (401s, then 429 at that address\'s own per-minute cap)');
@proc_terminate($proc);
// IT-RT13: the client's own issue budget (oauth_issue:<client_id>, 120 a minute) is spent only after the secret verified: it refuses the 121st issue of ONE client and not another client's
$wipeRl();
$issued = 0; for ($i = 0; $i < 125; $i++) { if (api_rate_limit('oauth_issue:' . (int) $cl['client_id'], 120, 60, false, true)) { $issued++; } }
itrtOk($issued === 120 && api_rate_limit('oauth_issue:' . ((int) $cl['client_id'] + 1), 120, 60, false, true), "A4: oauth_issue:<client_id> allows exactly 120 a minute for one client ($issued) and does not touch another client's budget");
itrtOk(preg_match("/IntegrationAuth::authenticate.*?api_rate_limit\\('oauth_issue:'/s", $oauthSrc) === 1, 'A4b (static): the oauth_issue budget is spent after IntegrationAuth::authenticate (a verified client), never before');
$wipeRl();

// ---- B: crash reports
$wipeRl();
$st = "java.lang.RuntimeException: boom at Foo.bar(Foo.java:77)";
$spent = 0;
for ($i = 0; $i < 300; $i++) { $GLOBALS['session_ip'] = '203.0.113.' . ($i % 200 + 1); if (api_crash_report_allowed('203.0.113.' . ($i % 200 + 1)) && api_crash_report_is_new($st, '203.0.113.' . ($i % 200 + 1)) === false) { $spent++; } }
$g = 0; for ($i = 0; $i < 210; $i++) { if (api_rate_limit('crash_all', 200, 600, false, true)) { $g++; } }
itrtOk($g === 200, 'B0: sanity: the install-wide counter works (' . $g . ')');
$wipeRl();
$dupes = 0; $stored = 0;
for ($i = 0; $i < 200; $i++) {
    $ip = '203.0.113.' . ($i % 20 + 1);
    $GLOBALS['session_ip'] = $ip;   // IT-RT13: the local counters belong to the requesting source: one request, one source
    if (!api_crash_report_allowed($ip)) { continue; }
    if (!api_crash_report_is_new($st, $ip)) { $dupes++; continue; }
    if (api_crash_report_global_ok(0)) { $stored++; }
}
$left = 0; for ($i = 0; $i < 3000; $i++) { if (!api_rate_limit('crash_all_day', 2000, 86400, false, true)) { break; } $left++; }
itrtOk($dupes > 50 && $stored <= 5 * 20 && $left >= 1800, "B1: 200 duplicate anonymous reports store at most $stored and spend almost none of the 2000-a-day budget (about $left left; duplicates used to spend it all)");
unset($GLOBALS['session_ip']);
$wipeRl();
$a = api_crash_report_is_new($st, '203.0.113.50'); for ($i = 0; $i < 6; $i++) { api_crash_report_is_new($st, '203.0.113.50'); }
itrtOk($a === true && api_crash_report_is_new($st, '198.51.100.7') === true && api_crash_report_is_new($st, '198.51.100.7', 42) === true, 'B2: one anonymous caller using up a signature does not silence it for other addresses or for a signed-in user');
itrtOk(api_crash_report_is_new("E at Foo.java:77", '203.0.113.60') && api_crash_report_is_new("E at Foo.java:78", '203.0.113.60'), 'B3: two bugs that differ only in a line number are distinct signatures');
$wipeRl();
for ($i = 0; $i < 200; $i++) { api_rate_limit('crash_all', 200, 600, false, true); }
$before = (int) $val("SELECT COUNT(*) FROM app_logs WHERE app_log_category = 'mobile_crash' AND app_log_details LIKE '%ceiling%'");
$f1 = api_crash_report_global_ok(0); $f2 = api_crash_report_global_ok(0); $f3 = api_crash_report_global_ok(0);
$after = (int) $val("SELECT COUNT(*) FROM app_logs WHERE app_log_category = 'mobile_crash' AND app_log_details LIKE '%ceiling%'");
itrtOk(!$f1 && !$f2 && !$f3 && $after - $before === 1, 'B4: past the ceiling anonymous reports are refused and ONE summary row per window is written (' . ($after - $before) . ')');
itrtOk(api_crash_report_global_ok(42), 'B5: a signed-in caller is never refused by the anonymous ceiling');
$wipeRl();

// ---- A2: SSO provider token guess counter, listed addresses, authorize rows
require_once $root . '/src/Oidc/OidcAudit.php';
use ITFlow\Oidc\OidcAudit;
$cleanOev = function () use ($m): void { mysqli_query($m, "DELETE FROM oidc_events WHERE oev_ip LIKE '198.19.91.%' OR oev_ip LIKE '2001:db8:91:%'"); mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.19.91.%' OR log_ip LIKE '2001:db8:91:%'"); };
$cleanOev(); $wipeRl();
$allowQ = function (string $ip, ?int $cid = null, int $limit = 300) { $_SERVER['REMOTE_ADDR'] = $ip; ob_start(); $r = @OidcAudit::allow($GLOBALS['mysqli'], 'token', $limit, $cid); ob_end_clean(); return $r; };
$_SERVER['REMOTE_ADDR'] = '198.19.91.1';
for ($i = 0; $i < 700; $i++) { rivetRateLimit('oidc-rows-all', 600, 300, false, true); }   // the all-addresses row budget is already spent (a botnet spent it)
for ($i = 0; $i < 25; $i++) { @OidcAudit::record($m, 'token', 'refused', 'client_auth_failed', 0, 0, '', '198.19.91.1'); }
$rows = (int) $val("SELECT COUNT(*) FROM oidc_events WHERE oev_ip = '198.19.91.1'");
itrtOk($rows === 25, "A4: failed client authentications are exempt from the row budget, so all 25 are written ($rows) and the database count sees them");
itrtOk($allowQ('198.19.91.1') === false, 'A5: the 25 failed client authentications still stop the 26th request (a counter of its own; the row budget used to switch the guess throttle off)');
itrtOk($allowQ('198.19.91.2') === true, 'A6: another address is unaffected');
// the legitimate QMS: 300 exchanges a minute are allowed again
$wipeRl(); $ok = 0; for ($i = 0; $i < 100; $i++) { if ($allowQ('198.19.91.3', 7, 300)) { $ok++; } }
itrtOk($ok === 100, "A7: 100 code exchanges in a minute from the QMS address pass ($ok/100; the limit was 30 per client)");
// IPv6: a stranger in the QMS's /64 spends the bucket; the listed exact address is counted on its own
$wipeRl(); $cleanOev();
for ($i = 0; $i < 25; $i++) { @OidcAudit::record($m, 'token', 'refused', 'client_auth_failed', 7, 0, '', '2001:db8:91:1::bad'); }
$stranger = $allowQ('2001:db8:91:1::bad', 7);
$legitShared = $allowQ('2001:db8:91:1::10', 7);
OidcAudit::$exactAddress = true;
$legitListed = $allowQ('2001:db8:91:1::10', 7);
OidcAudit::$exactAddress = false;
itrtOk($stranger === false && $legitShared === false && $legitListed === true, 'A8: a neighbour\'s 25 bad client authentications lock the shared /64 (stranger and unlisted) but not the address on the client\'s own allow-list');
$src = (string) file_get_contents($root . '/oidc/token.php');
itrtOk(str_contains($src, 'listedAddress') && str_contains((string) file_get_contents($root . '/api/v1/oauth.php'), 'listedAddress'), 'A9 (static): both token endpoints use the listed-address rule');
// authorize: info rows go through the row budget; pending requests are capped per bucket
$cleanOev(); $wipeRl();
$_SERVER['REMOTE_ADDR'] = '198.19.91.9';
for ($i = 0; $i < 150; $i++) { @OidcAudit::record($m, 'authorize', 'info', 'redirect_to_portal_login', 1, 0, '', '198.19.91.9'); }
$infoRows = (int) $val("SELECT COUNT(*) FROM oidc_events WHERE oev_ip = '198.19.91.9' AND oev_type <> 'budget'");
itrtOk($infoRows <= 60, "A10: 150 'info' authorize events from one address wrote $infoRows rows (budget 60 per 5 minutes; was 150 rows plus 150 log rows)");
@OidcAudit::record($m, 'authorize', 'ok', 'code_issued', 1, 1, '', '198.19.91.9');
itrtOk((int) $val("SELECT COUNT(*) FROM oidc_events WHERE oev_ip = '198.19.91.9' AND oev_result = 'ok'") === 1, 'A11: an ok row (a real sign-in) is never dropped by the budget');
itrtOk(str_contains((string) file_get_contents($root . '/oidc/authorize.php'), "'oidc-pending:'"), 'A12 (static): createPending is capped per address bucket');
$cleanOev(); $wipeRl();

// ---- C: web sign-in
$cleanC = function () use ($m): void { mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.19.93.%' OR log_description LIKE '%r9c.test%' OR log_ip = '127.0.0.1'"); mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r9c.test'"); };
$cleanC(); $wipeRl(); $reset();
mysqli_query($m, "INSERT INTO users SET user_name='Real Nine', user_email='real@r9c.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$uReal = (int) mysqli_insert_id($m);
$ins = fn(string $type, string $act, string $desc, string $ip, int $uid = 0) => mysqli_query($m, "INSERT INTO logs SET log_type='$type', log_action='$act', log_description='" . mysqli_real_escape_string($m, $desc) . "', log_ip='$ip', log_user_id=$uid, log_created_at = UTC_TIMESTAMP()");
$ins('Login', 'Success', 'real signed in', '198.19.93.5', $uReal);
rivetRecognisedRemember($uReal, '198.19.93.5');   // IT-RT11: logAction() does this at every real sign-in (the recognition table)
for ($i = 0; $i < 16; $i++) { $ins('Login', 'Failed', 'Failed login attempt using nobody' . $i . '@r9c.test', '198.19.93.5'); }
$blocked = rivetLoginAddressFailures($m, '198.19.93.5', 0, 600) >= 15;
itrtOk($blocked, 'C0: the address 198.19.93.5 is over the 15-failure lockout');
$reset();
itrtOk(rivetLoginAddressRelief($m, 'real@r9c.test', '198.19.93.5') === true, 'C1: the e-mail this address signed in with is relieved');
$reset();
itrtOk(rivetLoginAddressRelief($m, 'stranger@r9c.test', '198.19.93.5') === false, 'C2: an e-mail the address never signed in with is not');
$reset();
for ($i = 0; $i < 10; $i++) { $ins('Login', 'Failed', 'Failed login attempt using real@r9c.test', '198.19.93.5', $uReal); }
itrtOk(rivetLoginAddressRelief($m, 'real@r9c.test', '198.19.93.5') === false, 'C3: with 10 failed passwords for the account from this address the relief ends (a database-counted ceiling, Redis down or not; it had none: unlimited guesses)');
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $uReal AND log_action = 'Failed'");
$wipeRl(); $reset();
// IT-RT11: with the recognition table the lookup is one indexed read and the only budget left is the per-(bucket, e-mail) relief budget (20 per 10 minutes); the old log scan (budgeted
// 6 a minute per bucket) only runs for a database that has no table yet: simulate that by renaming it.
$yes = 0; for ($i = 0; $i < 30; $i++) { $reset(); if (rivetLoginAddressRelief($m, 'real@r9c.test', '198.19.93.5')) { $yes++; } }
itrtOk($yes === 20, "C4: with the recognition table the relief budget (20 per 10 minutes per bucket and e-mail) is the only limit: $yes of 30 relieved");
$wipeRl(); $reset();
mysqli_query($m, "RENAME TABLE login_recognition TO login_recognition_off");
$yes = 0; for ($i = 0; $i < 30; $i++) { $reset(); if (rivetLoginAddressRelief($m, 'real@r9c.test', '198.19.93.5')) { $yes++; } }
mysqli_query($m, "RENAME TABLE login_recognition_off TO login_recognition");
itrtOk($yes === 6, "C4b: without the table (not updated to 2.6.238) the recognition log scans are budgeted per address bucket (6 a minute): $yes of 30 relieved, the rest answered without any scan");
$wipeRl(); $reset();
$t = microtime(true); $recog = 0;
for ($i = 0; $i < 40; $i++) { $reset(); if (rivetLoginRecognisedIp("fresh$i@r9c.test", '2001:db8:93:' . dechex($i) . '::1')) { $recog++; } }
$el = microtime(true) - $t;
itrtOk($recog === 0 && $el < 10.0, sprintf('C5: 40 names nobody ever signed in with, from 40 fresh /64s: none is recognised and the 40 lookups ran in %.2f s (limit 10 s)', $el));
// the same through the old log-scan fallback (a database that has no recognition table yet): still none recognised, and the scans stay bounded in time by their budget
$wipeRl(); $reset();
mysqli_query($m, "RENAME TABLE login_recognition TO login_recognition_off");
$t = microtime(true); $recog = 0;
for ($i = 0; $i < 40; $i++) { $reset(); if (rivetLoginRecognisedIp("fresh$i@r9c.test", '2001:db8:93:' . dechex($i) . '::1')) { $recog++; } }
$el = microtime(true) - $t;
mysqli_query($m, "RENAME TABLE login_recognition_off TO login_recognition");
itrtOk($recog === 0 && $el < 10.0, sprintf('C5a: the same 40 lookups through the log-scan fallback: none recognised, %.2f s (limit 10 s)', $el));
$wipeRl(); $reset();
$ok = 0; for ($i = 0; $i < 70; $i++) { $reset(); if (rivetLoginRecognisedIp("scan$i@r9c.test", '198.19.93.' . (100 + $i))) { $ok++; } }
itrtOk($ok === 0, 'C5b: a spent scan budget answers "not recognised" and never a refusal (' . $ok . ')');

// the apostrophe account: the guards see the RAW typed e-mail end to end (login.php POST)
$cleanC(); $wipeRl(); $reset();
mysqli_query($m, "INSERT INTO users SET user_name='Pat O Brien', user_email='pat.o''brien@r9c.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$uPat = (int) mysqli_insert_id($m);
for ($i = 0; $i < 60; $i++) { $ins('Login', 'Failed', "Failed login attempt using pat.o'brien@r9c.test", '198.19.93.' . (10 + $i), $uPat); }
for ($i = 0; $i < 60; $i++) { $ins('Login', 'Failed', "Failed login attempt using ghost.o'neil@r9c.test", '198.19.93.' . (10 + $i), 0); }
[$port, $proc] = itrtStartServer($root . '/tests/support/oidc_router.php', ['RIVETIT_RL_LOCAL_DIR' => (string) getenv('RIVETIT_RL_LOCAL_DIR')], $root);
$login = fn(string $email) => itrtHttp("http://127.0.0.1:$port/login.php", 'POST', http_build_query(['email' => $email, 'password' => 'wrong-password-9', 'login' => 1]), ['Content-Type: application/x-www-form-urlencoded']);
$r1 = $login("pat.o'brien@r9c.test");
$r2 = $login("ghost.o'neil@r9c.test");
$r3 = $login("quiet.o'neil@r9c.test");
itrtOk($r1['code'] === 429 && $r2['code'] === 429 && $r3['code'] === 401, "C6: apostrophe e-mails: the account with 60 failures and the invented name with 60 are refused ({$r1['code']}, {$r2['code']}); a quiet one is answered normally ({$r3['code']}); Redis down. (the throttle got the SQL-escaped name and counted 0)");
$lastDesc = (string) $val("SELECT log_description FROM logs WHERE log_type = 'Login' AND log_action = 'Failed' AND log_ip = '127.0.0.1' ORDER BY log_id DESC LIMIT 1");
itrtOk($lastDesc === "Failed login attempt using quiet.o'neil@r9c.test", 'C7: the failure row carries the e-mail as typed, with no stray backslash (' . $lastDesc . ')');
@proc_terminate($proc);
$cleanC();

// ---- D: API sign-in gate: the delay runs after the refusal checks (stale duplicate of "delay BEFORE the refusal"), no unused pre-lock decision
mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r9d.test'");
mysqli_query($m, "INSERT INTO users SET user_name='Racer Nine', user_email='racer@r9d.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$uD = (int) mysqli_insert_id($m);
$cleanD = function () use ($m, $uD): void { mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.19.94%' OR log_user_id = $uD OR log_description LIKE '%Racer Nine%'"); };
$cleanD(); $wipeRl();
$gate = fn(string $ip) => rivetApiSigninGate($m, $ip, 'racer@r9d.test', $uD, 'racer@r9d.test', 'password', 'Racer Nine failed password on mobile API login');
for ($i = 0; $i < 12; $i++) { $reset(); $gate("198.19.94.$i"); }   // 12 failures: the next answered attempt waits 600 ms
$reset(); $t = microtime(true); $r = $gate('198.19.94.50'); $answered = microtime(true) - $t;
for ($k = 0; $k < 6; $k++) { $reset(); $gate('198.19.94.50'); }
$reset(); $t = microtime(true); $r2 = $gate('198.19.94.50'); $refusedT = microtime(true) - $t;
itrtOk($r > 0 && $answered >= 0.45 && $r2 === 0 && $refusedT < 0.25, sprintf('D1: an answered attempt waits (%.0f ms) and a 429 refusal does not (%.0f ms): the delay is after the refusal checks and the lock, nothing to hold workers with', $answered * 1000, $refusedT * 1000));
itrtOk(!str_contains((string) file_get_contents($root . '/includes/redis_guards.php'), 'silentPre'), 'D2 (static): the unused pre-lock account decision (an extra recognition lookup per attempt) is gone');
$cleanD(); $wipeRl();

// ---- E: the API ceiling alert: one admin-only notice per window; the dedupe holds with Redis down
mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r9e.test'");
mysqli_query($m, "INSERT INTO user_roles SET role_name='R9 admin', role_is_admin=1, role_description='x'");
$roleAdmin = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO user_roles SET role_name='R9 tech', role_is_admin=0, role_description='x'");
$roleTech = (int) mysqli_insert_id($m);
foreach ([['adm', $roleAdmin], ['t1', $roleTech], ['t2', $roleTech]] as [$n, $rl]) { mysqli_query($m, "INSERT INTO users SET user_name='R9 $n', user_email='$n@r9e.test', user_type=1, user_status=1, user_role_id=$rl, user_password='x'"); }
$victims = [];
foreach (['v1', 'v2', 'v3'] as $n) { mysqli_query($m, "INSERT INTO users SET user_name='R9 $n', user_email='$n@r9e.test', user_type=1, user_status=1, user_role_id=$roleTech, user_password='x'"); $victims[$n] = (int) mysqli_insert_id($m); }
mysqli_query($m, "DELETE FROM notifications WHERE notification_type = 'Security'");
mysqli_query($m, "DELETE FROM audit_events WHERE event_type = 'auth.api_signin_ceiling'");   // scratch DB only
$cleanE = function () use ($m, $victims): void { mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.19.95.%'"); };
$cleanE(); $wipeRl(); $reset();
$GLOBALS['session_user_id'] = 0;
foreach ($victims as $n => $uid) {
    for ($i = 0; $i < RIVET_API_SIGNIN_ACCOUNT_LIMIT; $i++) { $ins('API Login', 'Failed', "R9 $n failed password [k:seed$n$i]", '198.19.95.' . (10 + $i), $uid); }
    for ($k = 0; $k < 3; $k++) { $reset(); rivetApiSigninGate($m, '198.19.95.200', "$n@r9e.test", $uid, "$n@r9e.test", 'password', "R9 $n failed password"); }
}
$notes = (int) $val("SELECT COUNT(*) FROM notifications WHERE notification_type = 'Security'");
$toNonAdmin = (int) $val("SELECT COUNT(*) FROM notifications n JOIN users u ON u.user_id = n.notification_user_id JOIN user_roles r ON r.role_id = u.user_role_id WHERE n.notification_type = 'Security' AND r.role_is_admin = 0");
$events = (int) $val("SELECT COUNT(*) FROM audit_events WHERE event_type = 'auth.api_signin_ceiling' AND created_at > NOW() - INTERVAL 1 HOUR");
$adminCount = (int) $val("SELECT COUNT(*) FROM users u JOIN user_roles r ON r.role_id = u.user_role_id WHERE r.role_is_admin = 1 AND u.user_type = 1 AND u.user_status = 1 AND u.user_archived_at IS NULL");
itrtOk($notes === $adminCount && $toNonAdmin === 0, "E1: 3 targeted accounts raised $notes bell rows (one per administrator = $adminCount), $toNonAdmin to non-administrators (it was one per account per agent, naming the e-mail)");
itrtOk($events === 3, "E2: the audit event is still one per targeted account ($events) with Redis down (the dedupe had no local counter)");
$cleanE(); $wipeRl();
mysqli_query($m, "DELETE FROM notifications WHERE notification_type = 'Security'");
mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r9e.test'"); mysqli_query($m, "DELETE FROM user_roles WHERE role_name LIKE 'R9 %'");

// ---- F: public GETs and the Linux file download count per address bucket, locally when Redis is down
$idx = (string) file_get_contents($root . '/api/v1/index.php');
itrtOk(preg_match("/api_rate_limit\\('(branding_ip|docs_ip):' \\. rivetAddressBucket\\(\\(string\\) getIP\\(\\)\\), 60, 60, false, true\\)/", $idx) === 1 && str_contains($idx, "'csat_ip:' . rivetAddressBucket((string) getIP()), 60, 300, false, true)"), 'F1 (static): branding, docs and csat GETs use the local-counter fallback (they were unlimited with Redis down)');
itrtOk(str_contains((string) file_get_contents($root . '/api/v1/agent_linux_file.php'), "'lx_ip:' . rivetAddressBucket((string) \$session_ip), 60, 60, false, true)"), 'F2 (static): the Linux file download counts per address bucket with a local fallback');
$wipeRl();
$n = 0; for ($i = 0; $i < 100; $i++) { if (api_rate_limit('branding_ip:' . rivetAddressBucket('2001:db8:96:1::' . dechex($i)), 60, 60, false, true)) { $n++; } }
itrtOk($n === 60, "F3: 100 requests from 100 addresses of one /64 with Redis unreachable: $n allowed (limit 60)");
// ---- G: tasks API: another department's milestone / project labels are not returned; {id} label objects set the label
foreach (['task_label_links', 'task_labels', 'tasks', 'tickets', 'project_milestones', 'projects'] as $tb) { mysqli_query($m, "DELETE FROM $tb"); }
mysqli_query($m, "INSERT INTO clients SET client_id = 1, client_name = 'R9 Dept A' ON DUPLICATE KEY UPDATE client_name = client_name");
mysqli_query($m, "INSERT INTO clients SET client_id = 2, client_name = 'R9 Dept B' ON DUPLICATE KEY UPDATE client_name = client_name");
mysqli_query($m, "INSERT INTO projects SET project_id = 41, project_name = 'B project', project_client_id = 2, project_prefix = 'P', project_number = 2");
mysqli_query($m, "INSERT INTO projects SET project_id = 40, project_name = 'A project', project_client_id = 1, project_prefix = 'P', project_number = 1");
mysqli_query($m, "INSERT INTO project_milestones SET milestone_id = 7, milestone_project_id = 41, milestone_name = 'B milestone'");
mysqli_query($m, "INSERT INTO task_labels SET label_id = 50, label_name = 'B_secret_label', label_project_id = 41");
mysqli_query($m, "INSERT INTO task_labels SET label_id = 51, label_name = 'global_label', label_project_id = NULL");
mysqli_query($m, "INSERT INTO tickets SET ticket_id = 70, ticket_client_id = 0, ticket_project_id = 41, ticket_subject = 'global in B', ticket_status = 1");
mysqli_query($m, "INSERT INTO tasks SET task_id = 100, task_name = 'checklist item', task_ticket_id = 70, task_milestone_id = 7");
mysqli_query($m, "INSERT INTO task_label_links SET task_id = 100, label_id = 50"); mysqli_query($m, "INSERT INTO task_label_links SET task_id = 100, label_id = 51");
mysqli_query($m, "INSERT INTO tasks SET task_id = 101, task_name = 'normal task', task_project_id = 40");
mysqli_query($m, "INSERT INTO task_label_links SET task_id = 101, label_id = 51");
$limA = \ITFlow\Integration\IntegrationAuth::createClient($m, 'R9 limited A', null, ['api:tasks:read', 'api:tasks:write'], '', null, 1, false, [1]);
[$port2, $proc2] = itrtStartServer($root . '/tests/support/oidc_router.php', ['RIVETIT_RL_LOCAL_DIR' => (string) getenv('RIVETIT_RL_LOCAL_DIR')], $root);
$b2 = "http://127.0.0.1:$port2";
$tok = json_decode(itrtHttp($b2 . '/api/v1/oauth/token', 'POST', http_build_query(['grant_type' => 'client_credentials', 'client_id' => $limA['client_uid'], 'client_secret' => $limA['secret']]), ['Content-Type: application/x-www-form-urlencoded'])['body'], true)['access_token'] ?? '';
$api = fn(string $meth, string $path, $body = null) => (function ($r) { return [$r['code'], json_decode($r['body'], true)]; })(itrtHttp($b2 . '/api/v1/' . $path, $meth, $body === null ? null : json_encode($body), ['Authorization: Bearer ' . $tok, 'Content-Type: application/json']));
[$st] = $api('GET', 'tasks/100');
$tsrc = (string) file_get_contents($root . '/api/v1/tasks.php');
itrtOk($st === 403 && str_contains($tsrc, "'milestone_id' => !\$hidden") && str_contains($tsrc, "label_project_id'] ?? null) === null"), 'G1: a department-A client cannot read a task whose project is department B\'s at all (403; the reviewer\'s 200 could not be reproduced), and api_task_payload hides the milestone and project labels from a caller who cannot reach the project (static)');
[$st, $j] = $api('PATCH', 'tasks/101', ['labels' => [['id' => 51]]]);
$names = array_map(fn($l) => $l['name'], (array) ($j['labels'] ?? []));
itrtOk($st === 200 && $names === ['global_label'], 'G2: PATCH labels [{id: 51}] on a normal task keeps / sets that label (the writer ignored an id-only object and cleared every label) (' . $st . ' ' . json_encode($names) . ')');
[$st, $j] = $api('PATCH', 'tasks/101', ['labels' => [['name' => 'brand new']]]);
$names = array_map(fn($l) => $l['name'], (array) ($j['labels'] ?? []));
itrtOk($st === 200 && $names === ['brand new'], 'G3: a name still creates / selects by name (' . json_encode($names) . ')');
@proc_terminate($proc2);
foreach (['task_label_links', 'task_labels', 'tasks', 'tickets', 'project_milestones', 'projects'] as $tb) { mysqli_query($m, "DELETE FROM $tb"); }
// ---- H: address lockout tiers, typed-name predicate, oauth failure counters, log-room note
$cleanH = function () use ($m): void { mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '2001:db8:97:%' OR log_ip LIKE '198.19.97.%' OR log_description LIKE '%r9h.test%' OR log_ip = '127.0.0.1'"); mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r9h.test'"); mysqli_query($m, "DELETE FROM contacts WHERE contact_email LIKE '%r9h.test'"); mysqli_query($m, "DELETE FROM clients WHERE client_name LIKE 'R9H %'"); };
$cleanH(); $wipeRl();
for ($i = 0; $i < 10; $i++) { $ins('Login', 'Failed', "Failed login attempt using x$i@r9h.test", '2001:db8:97:1::a'); $ins('Login', 'Failed', "Failed login attempt using y$i@r9h.test", '2001:db8:97:1::b'); }
$ex = rivetLoginAddressFailures($m, '2001:db8:97:1::a', 0, 600, true); $bk = rivetLoginAddressFailures($m, '2001:db8:97:1::a', 0, 600);
itrtOk($ex === 10 && $bk === 20, "H1: exact-address count $ex (the host itself), bucket count $bk (its /64): one host's 15 failures no longer have to lock the neighbours (login.php blocks an address at 15 and its /64 at 60)");
$lsrc = (string) file_get_contents($root . '/login.php');
itrtOk(str_contains($lsrc, '$failed_login_exact >= 15 || $failed_login_count >= 60'), 'H1b (static): login.php uses the two tiers');
// archived-department user: counted like an invented name
mysqli_query($m, "INSERT INTO clients SET client_name = 'R9H archived dept', client_archived_at = NOW()");
$archDept = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO users SET user_name='Arch Dept', user_email='arch@r9h.test', user_type=2, user_status=1, user_role_id=0, user_password='x'");
$uArch = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO contacts SET contact_name='Arch', contact_email='arch@r9h.test', contact_client_id=$archDept, contact_user_id=$uArch");
for ($i = 0; $i < 7; $i++) { $ins('Login', 'Failed', 'Failed login attempt using arch@r9h.test', '198.19.97.' . (10 + $i)); }
$cnt = rivetLoginTypedFailures('arch@r9h.test', 300, true);
itrtOk($cnt === 7, "H2: a department user whose department is archived (refused by the sign-in like an invented name) is counted by the typed-name ceiling ($cnt of 7; it was 0)");
mysqli_query($m, "INSERT INTO clients SET client_name = 'R9H live dept'"); $liveDept = (int) mysqli_insert_id($m);
mysqli_query($m, "UPDATE contacts SET contact_client_id = $liveDept WHERE contact_user_id = $uArch");
itrtOk(rivetLoginTypedFailures('arch@r9h.test', 300, true) === 0, 'H2b: with a live department the account counts by id and the typed-name count steps aside (unchanged)');
// oauth: refused with no row at all once the failure counter is spent
$cleanH(); $wipeRl();
[$port3, $proc3] = itrtStartServer($root . '/tests/support/oidc_router.php', ['RIVETIT_RL_LOCAL_DIR' => (string) getenv('RIVETIT_RL_LOCAL_DIR')], $root);
$b3 = "http://127.0.0.1:$port3";
for ($i = 0; $i < 25; $i++) { rivetRateLimit('oauth-fail:127.0.0.1', 1000, 600, false, true, '127.0.0.1'); }   // IT-RT12: the server counts and peeks as its caller's source
$r = itrtHttp($b3 . '/api/v1/oauth/token', 'POST', http_build_query(['grant_type' => 'client_credentials', 'client_id' => 'ic_' . str_repeat('0', 20), 'client_secret' => 'nope']), ['Content-Type: application/x-www-form-urlencoded']);
itrtOk($r['code'] === 429, "H3: 25 failed token authentications counted (no audit row was needed: the room ceiling may have suppressed them): the next request is refused before any hashing ({$r['code']}; the throttle read rows only)");
@proc_terminate($proc3);
// log-room note label
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'R9 Note'"); $wipeRl();
$GLOBALS['session_ip'] = '198.19.97.99';
if (rivetLogRoom($m, 'R9 Note', 'Throttled', '198.19.97.99', 10, 300, 'Too many sign-in attempts for note@r9h.test')) { logAction('R9 Note', 'Throttled', 'Too many sign-in attempts for note@r9h.test'); }
for ($i = 0; $i < 7; $i++) { rivetLogRoom($m, 'R9 Note', 'Throttled', '198.19.97.99', 10, 300, 'Too many sign-in attempts for note@r9h.test'); }
$nd = (string) $val("SELECT log_description FROM logs WHERE log_type = 'R9 Note' ORDER BY log_id DESC LIMIT 1");
itrtOk(str_contains($nd, '(at least 7 refused in this window)'), 'H4: the deduped row carries the running count as a lower bound, rewritten on every refusal up to 50 (' . $nd . ')');
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'R9 Note'");
$cleanH(); $wipeRl();
itrtDone();
