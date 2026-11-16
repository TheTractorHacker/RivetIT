<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-36: Settings > Localization refuses a time zone that is not a real identifier.
 * Scratch DB only: DSC_DB (must contain 'scratch') DSC_USER DSC_PASS php tests/admin_localization_tz_ds36.php */
$db = getenv('DSC_DB') ?: ''; if (!str_contains($db, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(1); }
define('FROM_POST_HANDLER', 1);
$GLOBALS['queries'] = []; $GLOBALS['flash'] = [];
class StopRedirect extends Exception {}
function validateCSRFToken($t) {}
function sanitizeInput($v) { return addslashes((string) $v); }
function logAction(...$a) {}
function flash_alert(string $m, string $t = 'success') { $GLOBALS['flash'][] = [$m, $t]; }
function redirect() { throw new StopRedirect(); }
$mysqli = mysqli_connect('localhost', getenv('DSC_USER'), getenv('DSC_PASS'), $db);
mysqli_query($mysqli, "INSERT IGNORE INTO settings SET company_id = 1"); mysqli_query($mysqli, "INSERT IGNORE INTO companies SET company_id = 1, company_name = 't'");
mysqli_query($mysqli, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1"); $session_name = 't';
$run = function (string $tz): array {
    global $mysqli, $session_name; $GLOBALS["flash"] = [];
    $_POST = ['edit_localization' => '1', 'csrf_token' => 'x', 'locale' => 'en_US', 'currency_code' => 'USD', 'timezone' => $tz];
    try { include __DIR__ . '/../admin/post/settings_localization.php'; } catch (StopRedirect $e) {}
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_timezone FROM settings WHERE company_id = 1"));
    return [$row[0], $GLOBALS['flash']];
};
$fails = 0;
$ok = function (bool $c, string $m) use (&$fails) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fails++; } };
[$z] = $run('America/Chicago'); $ok($z === 'America/Chicago', 'valid zone saved');
foreach (['Bogus/Zone', '', "x'; DROP TABLE settings;--"] as $bad) {
    [$z, $f] = $run($bad); $ok($z === 'America/Chicago' && ($f[0][1] ?? '') === 'danger', 'invalid zone refused, stored value unchanged: ' . json_encode($bad));
}
exit($fails ? 1 : 0);
