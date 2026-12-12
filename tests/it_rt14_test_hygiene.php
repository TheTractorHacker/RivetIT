<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane C: the test suite does not report a test that did not run as a PASS.
 *  H1 no test counts a skipped section as a passed assertion ($ok(true, '... skipped')) or hides it behind a line that does not start with SKIP ("NOTE: part 2 skipped")
 *  H2 the launch gate does not count a helper (tests/it_rt13_convert_tz_views.php exits 0 when run alone) as a test, and always prints a summary (commit, Redis up/down, counts)
 *  H3 the gate writes that summary to $RT_GATE_SUMMARY when set. No database, no Redis. */
$fail = 0; $ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$self = basename(__FILE__);
$bad = [];
foreach (array_merge(glob(__DIR__ . '/*.php') ?: [], glob(__DIR__ . '/*.sh') ?: []) as $f) {
    if (basename($f) === $self) { continue; }
    foreach (file($f) ?: [] as $n => $line) {
        if (preg_match('/\$(ok|t|dsF_ok)\(\s*true\s*,\s*[\'"][^\'"]*skipp?ed/i', $line) || preg_match('/dsF_ok\(\s*true\s*,\s*[\'"][^\'"]*skipp?ed/i', $line)
            || preg_match('/echo\s+"(?:NOTE|note)\b[^"]*(?:skipp|not run)/', $line)) { $bad[] = basename($f) . ':' . ($n + 1); }
    }
}
$ok($bad === [], 'H1: no test passes a skipped section (' . ($bad === [] ? 'none' : implode(', ', $bad)) . ')');
$root = dirname(__DIR__);
$sum = sys_get_temp_dir() . '/rt14-gate-' . bin2hex(random_bytes(4)) . '.txt';
register_shutdown_function(static function () use ($sum): void { @unlink($sum); });
// IT-RT15: the gate refuses a run in which nothing ran; the summary line is checked with a real (tiny) test file
$gateRun = static function (string $args, string $env = '') use ($root): array {
    $o = []; exec('cd ' . escapeshellarg($root) . ' && ' . $env . ' RIVETIT_REDIS_PORT=1 RT_GATE_ALLOW_NO_DB=1 bash tests/support/launch_gate.sh ' . $args . ' 2>&1', $o, $rc);
    return [implode("\n", $o), $rc];
};
// IT-RT16: the gate takes only a file directly under <repo>/tests/ (named *.php|sh), so the tiny test lives there for the run
// IT-RT17: named so the gate's default glob (tests/it_rt1[0-7]_*) can NEVER pick it up if this test is killed before the cleanup; stale ones from earlier killed runs are removed first
foreach ((array) glob($root . '/tests/zz_gate_selftest_*.php') as $stale) { @unlink($stale); }
$tiny = $root . '/tests/zz_gate_selftest_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($tiny, "<?php echo \"PASS tiny\\n\"; exit(0);\n");
register_shutdown_function(static function () use ($tiny): void { @unlink($tiny); });
[$out, $rc] = $gateRun(escapeshellarg('tests/it_rt13_convert_tz_views.php'));
$ok($rc === 2 && !str_contains($out, 'PASS    tests/it_rt13_convert_tz_views.php'), 'H2a: a run with only the no-op helper is refused (exit 2), not counted as a PASS');
// IT-RT16: H2c (--fail-on-skip alone is refused) is gone: the flag alone now selects the default set (it_rt10..it_rt17, which includes THIS test: running it here recursed without end);
// tests/it_rt16_launch_gate.sh checks that selection with a stub run_tests.sh instead.
[$out, $rc] = $gateRun('--help'); $ok($rc === 2 && !str_contains($out, 'PASS'), 'H2d: an unknown flag is refused, not run as a test file');
[$out, $rc] = $gateRun('tests/no_such_test_file.php'); $ok($rc === 2, 'H2e: a missing test file is refused');
$o = []; exec('cd ' . escapeshellarg($root) . ' && RIVETIT_REDIS_PORT=1 env -u DSC_DB -u DSC_SOCK bash tests/support/launch_gate.sh ' . escapeshellarg($tiny) . ' 2>&1', $o, $rcNoDb);
$ok($rcNoDb === 2, 'H2f: without DSC_DB / DSC_SOCK the gate stops up front (exit 2)');
exec('cd ' . escapeshellarg($root) . ' && bash tests/support/run_tests.sh 2>&1', $o2, $rcEmpty); $ok($rcEmpty === 2, 'H2g: run_tests.sh with no test files exits 2');
exec('cd ' . escapeshellarg($root) . ' && bash tests/support/run_tests.sh --bogus 2>&1', $o3, $rcFlag); $ok($rcFlag === 2, 'H2h: run_tests.sh refuses an unknown flag');
$sum = sys_get_temp_dir() . '/rt14-gate-' . bin2hex(random_bytes(4)) . '.txt';
register_shutdown_function(static function () use ($sum): void { @unlink($sum); });
[$out, $rc] = $gateRun(escapeshellarg($tiny) . ' --fail-on-skip', 'RT_GATE_SUMMARY=' . escapeshellarg($sum));
$ok($rc === 0 && preg_match('/^launch gate: commit \S+, redis (up|down), passed 1, failed 0, skipped 0, exit 0$/m', $out) === 1 && str_contains($out, 'redis down'), 'H2b: the gate prints commit, Redis state and counts');
$ok(is_file($sum) && trim((string) file_get_contents($sum)) === trim((string) (preg_match('/^launch gate:.*$/m', $out, $m) ? $m[0] : '?')), 'H3: the same line is written to RT_GATE_SUMMARY');
$gate = (string) file_get_contents(__DIR__ . '/support/launch_gate.sh');
$ok(str_contains($gate, 'tests/it_rt[0-9]*_*.php') && str_contains($gate, 'tests/it_rt[0-9]*_*.sh'), 'H4: the default gate set covers every it_rt<N>_* file (IT-RT19 glob)');
$ok(!fnmatch('it_rt[0-9]*_*', basename($tiny)), 'H5 (IT-RT17): the self-test file name is outside the default glob, so a leftover of a killed run is never counted as a PASS');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
