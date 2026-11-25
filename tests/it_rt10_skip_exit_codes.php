<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT10: a test that skips the WHOLE run exits 77 (tests/support/run_tests.sh reports it as SKIPPED instead of PASS). The setup / restore tests used to print
 * "SKIP" and exit 0. Static check, no database: a line that prints SKIP and ends the script must not use exit(0) / exit 0.
 */
$fail = 0;
$files = array_merge(glob(__DIR__ . '/it_rt*setup*.php') ?: [], glob(__DIR__ . '/it_rt*restore*.php') ?: [], glob(__DIR__ . '/it_rt*dump*.php') ?: [], glob(__DIR__ . '/it_rt*setup*.sh') ?: [], glob(__DIR__ . '/it_rt*restore*.sh') ?: []);
foreach ($files as $f) {
    foreach (file($f) ?: [] as $n => $line) {
        if (stripos($line, 'SKIP') !== false && preg_match('/\bexit\s*\(?\s*0\s*\)?/', $line) && !str_contains($line, 'RESTORE_SKIP')) {
            echo 'FAIL  ' . basename($f) . ':' . ($n + 1) . " prints SKIP and exits 0\n"; $fail++;
        }
    }
}
echo $fail === 0 ? 'ok    ' . count($files) . " files: no whole-test SKIP exits 0\nALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
