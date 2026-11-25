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
            || preg_match('/echo\s+"NOTE:[^"]*skipped/', $line)) { $bad[] = basename($f) . ':' . ($n + 1); }
    }
}
$ok($bad === [], 'H1: no test passes a skipped section (' . ($bad === [] ? 'none' : implode(', ', $bad)) . ')');
$root = dirname(__DIR__);
$sum = sys_get_temp_dir() . '/rt14-gate-' . bin2hex(random_bytes(4)) . '.txt';
register_shutdown_function(static function () use ($sum): void { @unlink($sum); });
$out = shell_exec('cd ' . escapeshellarg($root) . ' && RIVETIT_REDIS_PORT=1 RT_GATE_SUMMARY=' . escapeshellarg($sum) . ' bash tests/support/launch_gate.sh tests/it_rt13_convert_tz_views.php 2>&1') ?? '';
$ok(str_contains($out, 'passed 0, failed 0, skipped 0') && !str_contains($out, 'PASS    tests/it_rt13_convert_tz_views.php'), 'H2a: the no-op helper is not counted as a PASS');
$ok(preg_match('/^launch gate: commit \S+, redis (up|down), passed 0, failed 0, skipped 0, exit 0$/m', $out) === 1 && str_contains($out, 'redis down'), 'H2b: the gate prints commit, Redis state and counts');
$ok(is_file($sum) && trim((string) file_get_contents($sum)) === trim((string) (preg_match('/^launch gate:.*$/m', $out, $m) ? $m[0] : '?')), 'H3: the same line is written to RT_GATE_SUMMARY');
$gate = (string) file_get_contents(__DIR__ . '/support/launch_gate.sh');
$ok(str_contains($gate, 'tests/it_rt1[0-4]_*.php'), 'H4: the default gate set covers it_rt14_* too');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
