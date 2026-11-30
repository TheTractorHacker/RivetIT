<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-twin-R30 / R31 (portal sessions):
 *  R30 portal sessions DO get the idle and absolute limits (every portal sign-in sets $_SESSION['logged'] and client/includes/check_login.php calls
 *      secSessionEnforce) - pinned here;
 *  R31 a portal sign-in starts its own clocks: stale sec_* values left in the session by the previous person in the same browser must not sign
 *      the new person out on the first request. Behavioural test with the real secSessionEnforce().
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

$cl = (string) file_get_contents("$root/client/includes/check_login.php");
$ok(str_contains($cl, 'secSessionEnforce($mysqli)'), 'R30 portal pages enforce idle + absolute limits');
foreach (['login.php', 'client/login_microsoft.php', 'client/login_odoo.php', 'client/login_oidc.php', 'includes/oidc_portal.php'] as $f) {
    $ok(str_contains((string) file_get_contents("$root/$f"), "\$_SESSION['logged']"), "R30 $f marks the portal session as logged (so it is enforced)");
}
foreach (['login.php', 'client/login_microsoft.php', 'client/login_odoo.php'] as $f) {
    $s = (string) file_get_contents("$root/$f");
    $ok(str_contains($s, "\$_SESSION['sec_created'] = time();") && str_contains($s, "unset(\$_SESSION['sec_row'], \$_SESSION['sec_seen_db'])"), "R31 $f starts fresh session clocks at sign-in");
}
$ok(str_contains((string) file_get_contents("$root/client/login_oidc.php"), '$_SESSION = [];'), 'R31 client/login_oidc.php starts from an empty session');

// behaviour with the real enforcement function (needs any scratch DB connection; user_sessions / settings tables are absent there, which the code tolerates)
if (getenv('RIVETIT_TEST_DB') === '1') {
    $dbn = (string) getenv('RIVETIT_TEST_DB_NAME');
    if (!preg_match('/scratch/i', $dbn)) { fwrite(STDERR, "Refusing: DB name must contain 'scratch'\n"); exit(2); }
    require_once "$root/includes/security_sessions.php";
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $dbn);
    if ($mysqli->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
    $now = 2_000_000_000;
    $_SERVER['REQUEST_URI'] = '/client/index.php';
    $_SESSION = ['logged' => true, 'user_id' => 7, 'sec_created' => $now - 100000, 'sec_last' => $now - 90000, 'sec_row' => 5];
    $ok(secSessionEnforce($mysqli, $now) === false, 'control: stale clocks from the previous person sign the next person out');
    $_SESSION = ['logged' => true, 'user_id' => 8, 'sec_created' => $now - 100000, 'sec_last' => $now - 90000, 'sec_row' => 5];
    unset($_SESSION['sec_row'], $_SESSION['sec_seen_db']); $_SESSION['sec_created'] = $now; $_SESSION['sec_last'] = $now;
    $ok(secSessionEnforce($mysqli, $now + 5) === true, 'after the portal sign-in reset the first request passes');
    $_SESSION['sec_last'] = $now;
    $ok(secSessionEnforce($mysqli, $now + 999999999) === false, 'and the idle limit still applies later');
}
exit($fails === 0 ? 0 : 1);
