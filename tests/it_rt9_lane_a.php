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
mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.19.9%' OR log_description LIKE '%r9.test%'");

// ---- A: the token endpoint has no install-wide bucket
$oauthSrc = (string) file_get_contents($root . '/api/v1/oauth.php');
itrtOk(preg_match("/api_rate_limit\\('oauth_all'/", $oauthSrc) === 0, 'A1 (static): api/v1/oauth.php no longer spends an install-wide oauth_all bucket before client authentication');
[$port, $proc] = itrtStartServer($root . '/tests/support/oidc_router.php', [], $root);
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

// ---- B: crash reports
$wipeRl();
$st = "java.lang.RuntimeException: boom at Foo.bar(Foo.java:77)";
$spent = 0;
for ($i = 0; $i < 300; $i++) { if (api_crash_report_allowed('203.0.113.' . ($i % 200 + 1)) && api_crash_report_is_new($st, '203.0.113.' . ($i % 200 + 1)) === false) { $spent++; } }
$g = 0; for ($i = 0; $i < 210; $i++) { if (api_rate_limit('crash_all', 200, 600, false, true)) { $g++; } }
itrtOk($g === 200, 'B0: sanity: the install-wide counter works (' . $g . ')');
$wipeRl();
$dupes = 0; $stored = 0;
for ($i = 0; $i < 200; $i++) {
    $ip = '203.0.113.' . ($i % 20 + 1);
    if (!api_crash_report_allowed($ip)) { continue; }
    if (!api_crash_report_is_new($st, $ip)) { $dupes++; continue; }
    if (api_crash_report_global_ok(0)) { $stored++; }
}
$left = 0; for ($i = 0; $i < 3000; $i++) { if (!api_rate_limit('crash_all_day', 2000, 86400, false, true)) { break; } $left++; }
itrtOk($dupes > 50 && $stored <= 5 * 20 && $left >= 1800, "B1: 200 duplicate anonymous reports store at most $stored and spend almost none of the 2000-a-day budget (about $left left; duplicates used to spend it all)");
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
