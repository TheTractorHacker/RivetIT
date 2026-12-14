<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-36: includes/inc_set_timezone.php falls back to UTC (and logs) when settings.config_timezone is not a valid identifier.
 * Scratch DB only: DSC_SOCK (private mariadb socket) DSC_DB (must contain 'scratch') [DSC_USER=root]. */
$db = getenv('DSC_DB') ?: ''; if (!str_contains($db, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(1); }
$mysqli = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $db, 0, getenv('DSC_SOCK') ?: null);
mysqli_query($mysqli, "DROP TABLE IF EXISTS settings"); mysqli_query($mysqli, "CREATE TABLE settings (company_id INT PRIMARY KEY, config_timezone VARCHAR(100))");
mysqli_query($mysqli, "REPLACE INTO settings VALUES (1, 'America/Chicago')");
$logf = tempnam(sys_get_temp_dir(), 'tzlog'); ini_set('error_log', $logf); ini_set('log_errors', '1');
$fails = 0; $ok = function (bool $c, string $m) use (&$fails) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fails++; } };
$run = function (?string $tz) use ($mysqli, $logf): array {
    mysqli_query($mysqli, 'REPLACE INTO settings VALUES (1, ' . ($tz === null ? 'NULL' : "'" . mysqli_real_escape_string($mysqli, $tz) . "'") . ')');
    file_put_contents($logf, ''); $_SESSION = [];
    try { (static function () use ($mysqli) { include __DIR__ . '/../includes/inc_set_timezone.php'; })(); $e = null; } catch (Throwable $t) { $e = $t; }
    return [$e, $_SESSION['session_timezone'] ?? null, $_SESSION['session_utc_offset'] ?? null, (string) file_get_contents($logf), date_default_timezone_get()];
};
[$e, $z, $off, $log, $php] = $run('America/Chicago');
$ok($e === null && $z === 'America/Chicago' && $php === 'America/Chicago' && $log === '', 'valid zone used, nothing logged');
foreach (['Bogus/Zone', '', "x'; DROP TABLE settings;--", 'UTC+99', null] as $bad) {
    [$e, $z, $off, $log, $php] = $run($bad);
    $ok($e === null && $z === 'UTC' && $off === '+00:00' && $php === 'UTC' && str_contains($log, 'using UTC'), 'invalid ' . json_encode($bad) . ' -> UTC, no exception, logged');
}
exit($fails ? 1 : 0);
