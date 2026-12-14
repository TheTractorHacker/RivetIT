<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT14 lane A (Medium): Redis down, a source that has filled its own 32-counter slice used to be unthrottled at /api/v1/oauth/token and /oidc/token once the all-addresses row
 * ceiling (IT-RT14: 4000 'Integration Token'/'Failed' rows and 4000 counted OIDC rows per window) was spent: the database-counted brake (recentFailures(), oev rows) only sees rows that ceiling lets through.
 *  T1 real HTTP: ceiling spent by other buckets + the attacker's slice pre-filled -> the 9th wrong-secret guess is refused with 429 (before: 60 of 60 answered 401)
 *  T2 OIDC OidcAudit::record()/allow(): same state -> the counted row is still written and allow() refuses after 20 failed authentications
 * Scratch DB; Redis is off (port 1). */
define('FROM_API', 1);
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m; $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$wipeRl = function (): void { foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/rivetit-rl-*/*.rl') as $f) { @unlink($f); } };
$wipeRl();
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'Integration Token' OR log_type = 'SSO Provider'");
mysqli_query($m, "DELETE FROM oidc_events");
$src = '127.0.0.1';
// the attacker fills its own slice: 40 distinct live keys of this source
$fill = function () use ($src): void { for ($i = 0; $i < 40; $i++) { rivetRateLimitLocal('portal_reset:acct:' . hash('sha256', 'fill' . $i), 5, 3600, false, $src); } };

// ---- T1: the token endpoint over HTTP
// 400 rows of 'Integration Token'/'Failed' from other address buckets (what ~20 /64s spend): the old global ceiling
for ($i = 0; $i < 400; $i++) {
    mysqli_query($m, "INSERT INTO logs SET log_type='Integration Token', log_action='Failed', log_description='filler', log_ip='198.51.100." . (1 + $i % 250) . "', log_user_id=0, log_created_at = UTC_TIMESTAMP()");
}
$fill();
[$port, $proc] = itrtStartServer($root . '/tests/support/oidc_router.php', ['RIVETIT_RL_LOCAL_DIR' => (string) getenv('RIVETIT_RL_LOCAL_DIR')], $root);
$base = "http://127.0.0.1:$port";
$cl = \ITFlow\Integration\IntegrationAuth::createClient($m, 'R14 token client', null, ['api:tickets:read'], '', null, 1, true, []);
$codes = [];
for ($i = 0; $i < 30; $i++) {
    $codes[] = itrtHttp($base . '/api/v1/oauth/token', 'POST', http_build_query(['grant_type' => 'client_credentials', 'client_id' => $cl['client_uid'], 'client_secret' => 'wrong-' . $i]), ['Content-Type: application/x-www-form-urlencoded'])['code'];
}
$first429 = array_search(429, $codes, true);
itrtOk($first429 !== false && $first429 <= 9, 'T1: ceiling spent by other buckets + own slice full: the guesses are refused with 429 from guess ' . ($first429 === false ? 'never' : $first429 + 1) . ' (' . implode(',', array_slice($codes, 0, 12)) . '...)');
$rows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Integration Token' AND log_action='Failed' AND log_ip = '127.0.0.1'"))[0];
itrtOk($rows >= 8 && $rows <= 25, "T1b: the attacker's own failure rows were written (the DB count): $rows");
@proc_terminate($proc);

// ---- T2: OIDC counted rows
$wipeRl(); mysqli_query($m, "DELETE FROM oidc_events"); mysqli_query($m, "DELETE FROM logs WHERE log_type='SSO Provider'");
for ($i = 0; $i < 300; $i++) { rivetRateLimitLocal('oidc-rows-cnt-all', 200, 300); }   // the install-wide counted-row budget of the old design (200) is spent
$_SERVER['REMOTE_ADDR'] = $src; $GLOBALS['session_ip'] = $src; $GLOBALS['session_user_id'] = 0; $GLOBALS['session_user_agent'] = 'x';
$fill();
\ITFlow\Oidc\OidcAudit::$exactAddress = false;
for ($i = 0; $i < 25; $i++) { \ITFlow\Oidc\OidcAudit::record($m, 'token', 'refused', 'client_auth_failed', 1, 0, '', $src); }
$n = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM oidc_events WHERE oev_type='token' AND oev_reason='client_auth_failed' AND oev_ip = '$src'"))[0];
itrtOk($n >= 20, "T2a: the failed client authentications were recorded although the install-wide counted-row budget was spent ($n rows)");
itrtOk(\ITFlow\Oidc\OidcAudit::allow($m, 'token', 30, 1) === false, 'T2b: allow() refuses the token endpoint for the source (database lockout)');
mysqli_query($m, "DELETE FROM oidc_events"); mysqli_query($m, "DELETE FROM logs WHERE log_type IN ('Integration Token','SSO Provider')");
mysqli_query($m, "DELETE FROM integration_clients WHERE client_name = 'R14 token client'");
$wipeRl();
itrtDone();
