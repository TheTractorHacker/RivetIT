<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT9 lane C: OIDC row budgets must not switch off the database-counted /oidc/token lockout.
 *  A  600+ cheap authorize refusals (spending the per-bucket and the all-addresses row budgets) do not stop a fresh address's failed client
 *     authentications from being written, so allow('token') still trips at 20 per bucket
 *  B  the dropped rows leave ONE summary row per window
 *  C  the control: without the flood the same guesser trips at the same place
 * Run with Redis down (default) or RIVETIT_REDIS_PORT of a private redis. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
$mysqli = $m;
define('FROM_API', 1);
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
require_once $root . '/src/Oidc/OidcAudit.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.237' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$GLOBALS['session_user_agent'] = 'x';
$GLOBALS['session_user_id'] = 0;
$val = fn(string $sql) => mysqli_fetch_row(mysqli_query($m, $sql))[0] ?? null;
$wipe = function () use ($m): void { mysqli_query($m, "DELETE FROM oidc_events WHERE oev_ip LIKE '2001:db8:9:%'"); mysqli_query($m, "DELETE FROM logs WHERE log_type = 'SSO Provider' AND log_ip LIKE '2001:db8:9:%'"); };
$wipeRl = function (): void { foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/*/*') as $f) { @unlink($f); } if (rivetRedisGuardsOn()) { try { $r = new \Redis(); $r->connect((string) getenv('RIVETIT_REDIS_HOST'), (int) getenv('RIVETIT_REDIS_PORT')); $r->flushDB(); } catch (\Throwable $e) {} } };
$guesses = function (string $addr) use ($m): int {   // failed client authentications until the lockout answers: how many the guesser got
    $_SERVER['REMOTE_ADDR'] = $addr;
    $n = 0;
    for ($i = 0; $i < 40; $i++) {
        if (!@\ITFlow\Oidc\OidcAudit::allow($m, 'token', 60, null)) { break; }
        $n++;
        \ITFlow\Oidc\OidcAudit::record($m, 'token', 'refused', 'client_auth_failed', 0, 0, '', $addr);
    }
    return $n;
};
echo '  redis guards on: ' . (rivetRedisGuardsOn() ? 'yes' : 'no') . "\n";
$wipe(); $wipeRl();
$ctl = $guesses('2001:db8:9:ff::1');
itrtOk($ctl === 20, "C1: control (no flood): a guesser gets $ctl wrong-secret checks before the lockout (20 per bucket)");
$wipe(); $wipeRl();
// the flood: 12 /64s x 70 authorize refusals with an unknown client (no secret needed)
for ($b = 1; $b <= 12; $b++) { for ($i = 0; $i < 70; $i++) { \ITFlow\Oidc\OidcAudit::record($m, 'authorize', 'refused', 'unknown_client', 0, 0, '', "2001:db8:9:$b::" . dechex($i + 1)); } }
$flood = (int) $val("SELECT COUNT(*) FROM oidc_events WHERE oev_ip LIKE '2001:db8:9:%' AND oev_type = 'authorize'");
itrtOk($flood <= 650 && $flood >= 100, "A0: the flood wrote $flood authorize rows (budgets still bound the display rows: 600 across addresses)");
$g = $guesses('2001:db8:9:ee::1');
itrtOk($g === 20, "A1: after the flood a fresh address still gets only $g wrong-secret checks (was 30+ with no row written)");
$rows = (int) $val("SELECT COUNT(*) FROM oidc_events WHERE oev_ip LIKE '2001:db8:9:ee:%' AND oev_reason = 'client_auth_failed'");
itrtOk($rows === 20, "A2: the guesser's failed client authentications were written ($rows rows)");
$sum = (int) $val("SELECT COUNT(*) FROM oidc_events WHERE oev_reason = 'refused_rows_suppressed' AND oev_at > NOW() - INTERVAL 10 MINUTE");
itrtOk($sum === 1, "B1: exactly one summary row says rows were dropped ($sum)");
$sumLog = (int) $val("SELECT COUNT(*) FROM logs WHERE log_type = 'SSO Provider' AND log_description LIKE '%refused_rows_suppressed%' AND log_created_at > NOW() - INTERVAL 10 MINUTE");
itrtOk($sumLog >= 1, "B2: and one audit-log line ($sumLog)");
mysqli_query($m, "DELETE FROM oidc_events WHERE oev_reason = 'refused_rows_suppressed'");
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'SSO Provider' AND log_description LIKE '%refused_rows_suppressed%'");
// IT-RT10: the counted rows (failed client authentication) are no longer exempt: they have their own install-wide ceiling (200 per 5 minutes)
$wipe(); $wipeRl();
for ($b = 1; $b <= 300; $b++) { \ITFlow\Oidc\OidcAudit::record($m, 'token', 'refused', 'client_auth_failed', 0, 0, '', "2001:db8:9:" . dechex(0x1000 + $b) . "::1"); }
$cnt = (int) $val("SELECT COUNT(*) FROM oidc_events WHERE oev_ip LIKE '2001:db8:9:%' AND oev_reason = 'client_auth_failed'");
itrtOk($cnt === 300, "D1: 300 failed client authentications from 300 /64s wrote $cnt rows (IT-RT14: the counted rows are the database lockout, their install-wide ceiling is 4000 per 5 min, no longer 200)");
$wipe(); $wipeRl();
itrtDone();
