<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT10: a test that prints SKIP for a whole-test prerequisite must exit 77 (SKIPPED in tests/support/run_tests.sh), never 0 (counted as PASS). Static scan of tests/*.php:
 * a line that echoes/prints "SKIP" and exits 0 on the same or the next statement line is reported, except the files listed in $known (other lanes' files, tracked in the round-10 report). */
$known = ['it_rt9_local_limiter.php', 'it_rt2_setup_wizard_gates.php', 'it_rt3_setup_wizard_keyfile.php', 'it_rt2_setup_cli_scratch_keyfile.php'];   // IT-RT11: backup_rmm_postgres.php now exits 77 too (it was listed here)
$bad = [];
foreach (glob(__DIR__ . '/*.php') as $f) {
    if (in_array(basename($f), $known, true) || basename($f) === basename(__FILE__)) { continue; }
    $lines = file($f, FILE_IGNORE_NEW_LINES);
    foreach ($lines as $i => $l) {
        if (!preg_match('/(echo|fwrite\(STDERR,|print)[^;]*["\']SKIP\b/', $l)) { continue; }
        $win = $l . ' ' . ($lines[$i + 1] ?? '') . ' ' . ($lines[$i + 2] ?? '');
        if (preg_match('/exit\(\s*0\s*\)/', $win) && !preg_match('/exit\(\s*77\s*\)/', $win)) { $bad[] = basename($f) . ':' . ($i + 1); }
    }
}
// IT-RT11: the shell tests too: a line that echoes skip / SKIP and ends the script with exit 0
foreach (glob(__DIR__ . '/*.sh') ?: [] as $f) {
    if (in_array(basename($f), $known, true)) { continue; }
    foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $i => $l) {
        if (preg_match('/echo\s+["\'](skip|SKIP)\b[^"\']*["\'][^;]*;\s*exit\s+0\b/', $l)) { $bad[] = basename($f) . ':' . ($i + 1); }
    }
}
if ($bad) { echo 'FAIL  a SKIP path exits 0 (counted as a pass): ' . implode(', ', $bad) . "\n"; exit(1); }
echo "PASS  every scanned SKIP path exits 77\n";
