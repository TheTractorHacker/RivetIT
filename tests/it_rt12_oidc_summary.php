<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT12 lane A: the 'refused rows are being dropped' summary row of the OIDC audit is not itself under the info-row budget: an attacker who spent the info budget first used
 * to make the summary disappear (the admin page was blind to the fact that rows were dropped). Redis down, scratch DB. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m; $mysqli = $m;
define('FROM_API', 1);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
require_once $root . '/src/Oidc/OidcAudit.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$GLOBALS['session_user_agent'] = 'x'; $GLOBALS['session_user_id'] = 0;
$val = fn(string $sql) => mysqli_fetch_row(mysqli_query($m, $sql))[0] ?? null;
$wipe = function () use ($m): void { mysqli_query($m, "DELETE FROM oidc_events WHERE oev_ip LIKE '2001:db8:12:%'"); mysqli_query($m, "DELETE FROM oidc_events WHERE oev_reason = 'refused_rows_suppressed'"); mysqli_query($m, "DELETE FROM logs WHERE log_type = 'SSO Provider' AND (log_ip LIKE '2001:db8:12:%' OR log_description LIKE '%refused_rows_suppressed%')"); };
foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/*/*') as $f) { @unlink($f); }
$wipe();
// the attacker spends the install-wide info budget first (600 per 5 minutes) with well-formed authorize requests from many /64s
for ($b = 1; $b <= 650; $b++) { \ITFlow\Oidc\OidcAudit::record($m, 'authorize', 'info', 'no_session', 0, 0, '', '2001:db8:12:' . dechex(0x1000 + $b) . '::1'); }
// then one address floods refused events past its own budget (60 per 5 minutes)
for ($i = 0; $i < 70; $i++) { \ITFlow\Oidc\OidcAudit::record($m, 'authorize', 'refused', 'unknown_client', 0, 0, '', '2001:db8:12:ffff::1'); }
$sum = (int) $val("SELECT COUNT(*) FROM oidc_events WHERE oev_reason = 'refused_rows_suppressed' AND oev_at > NOW() - INTERVAL 10 MINUTE");
itrtOk($sum === 1, "A1: with the info budget already spent, ONE summary row still says refused rows were dropped ($sum; it was 0)");
$wipe();
itrtDone();
