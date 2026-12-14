<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT14 lane A (Low): rivetLogRoomWide() had no database fallback: when the local store cannot count (its file is gone / slice full: simulated by wiping it before every call) every refused
 * MFA POST was "the first" and wrote a full Throttled row. The log is now the second opinion. Scratch DB, Redis off. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb(); $GLOBALS['mysqli'] = $m; $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$GLOBALS['session_user_id'] = 0; $GLOBALS['session_ip'] = '203.0.113.77'; $GLOBALS['session_user_agent'] = 'x';
$wipe = function (): void { foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/rivetit-rl-*/*.rl') as $f) { @unlink($f); } };
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'Login' AND log_action = 'Throttled' AND (log_description LIKE '%r14wide%' OR log_description LIKE 'R14 MFA lock summary%')");
$desc = 'Too many MFA attempts for victim@r14wide.test';
$full = 0;
for ($i = 0; $i < 8; $i++) {
    $wipe();   // the local counter cannot remember anything
    if (rivetLogRoomWide('Login', 'Throttled', $desc, 'R14 MFA lock summary: further attempts are not logged one by one')) { $full++; logAction('Login', 'Throttled', $desc); }
}
$rows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='Throttled' AND log_description = '" . mysqli_real_escape_string($m, $desc) . "'"))[0];
$sum = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='Throttled' AND log_description LIKE 'R14 MFA lock summary%'"))[0];
itrtOk($full === 1 && $rows === 1, "W1: 8 refusals with a store that cannot count: ONE full row ($full returned true, $rows rows)");
itrtOk($sum === 1, "W2: and ONE summary row ($sum)");
$wipe();
itrtOk(rivetLogRoomWide('Login', 'Throttled', 'Too many MFA attempts for second@r14wide.test', 'R14 MFA lock summary: further attempts are not logged one by one') === true, 'W3: another account still gets its own first row');
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'Login' AND log_action = 'Throttled' AND (log_description LIKE '%r14wide%' OR log_description LIKE 'R14 MFA lock summary%')");
itrtDone();
