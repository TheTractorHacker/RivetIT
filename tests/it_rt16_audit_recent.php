<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT16 lane A: the one-audit-event-per-account-and-window dedupe of the API sign-in ceiling relied on a local counter that fails OPEN when its shared slice is full (an outsider fills it
 * with ~34 blocked addresses), which wrote an audit event per refused request. rivetAuditRecent() is the database second opinion, and rivetApiSigninGate() consults it.
 * Scratch DB, Redis off; the slice is filled for real, then the gate's dedupe line is exercised the way the gate runs it. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb(); $GLOBALS['mysqli'] = $m; $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "SET time_zone = SYSTEM");
mysqli_query($m, "DELETE FROM audit_events WHERE event_type = 'auth.api_signin_ceiling'");
$GLOBALS['session_ip'] = '198.18.16.5'; $GLOBALS['session_user_id'] = 0; $GLOBALS['session_user_agent'] = 'x';
// fill the shared dedupe slice: ~40 different dedupe keys (the slice holds 32)
$blind = 0;
for ($i = 0; $i < 40; $i++) { rivetRateLimit('apisignin-ceil:' . sha1('fill' . $i), 1, 300, false, true); }
$allowed = 0; for ($i = 0; $i < 5; $i++) { if (rivetRateLimit('apisignin-ceil:' . sha1('u77'), 1, 300, false, true)['allowed']) { $allowed++; } }
itrtOk($allowed === 5, "S0: with the shared slice full the local dedupe lets EVERY repeat through ($allowed of 5): the failure the database check backs up");
$note = 'API sign-in ceiling reached for an account';
itrtOk(rivetAuditRecent($m, 'auth.api_signin_ceiling', '77', $note, 300) === false, 'S1: no event recorded yet: not recent');
\ITFlow\Audit\AuditService::record('auth.api_signin_ceiling', null, 'user', 77, 'failed', $note);
itrtOk(rivetAuditRecent($m, 'auth.api_signin_ceiling', '77', $note, 300) === true, 'S2: after one event for that account it IS recent');
itrtOk(rivetAuditRecent($m, 'auth.api_signin_ceiling', '78', $note, 300) === false, 'S3: another account is not covered');
\ITFlow\Audit\AuditService::record('auth.api_signin_ceiling', null, 'user', null, 'failed', 'unknown name tag abc');
itrtOk(rivetAuditRecent($m, 'auth.api_signin_ceiling', null, 'unknown name tag abc', 300) === true && rivetAuditRecent($m, 'auth.api_signin_ceiling', null, 'unknown name tag zzz', 300) === false, 'S4: an unknown name is deduped by its summary');
$src = (string) file_get_contents($root . '/includes/redis_guards.php');
itrtOk(str_contains($src, "['allowed'] && !rivetAuditRecent(\$db, 'auth.api_signin_ceiling'"), 'S5 (static): rivetApiSigninGate consults the audit table behind the local counter');
mysqli_query($m, "DELETE FROM audit_events WHERE event_type = 'auth.api_signin_ceiling'");
itrtDone();
