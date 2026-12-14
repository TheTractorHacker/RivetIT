<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT11: tests/support/run_tests.sh keeps each test's output (last lines on FAIL, reason on SKIPPED) and has a strict mode that fails when anything was skipped. */
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$dir = sys_get_temp_dir() . '/rt11-runner-' . bin2hex(random_bytes(5));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void { foreach (glob($dir . '/*') ?: [] as $f) { @unlink($f); } @rmdir($dir); });
file_put_contents("$dir/ok.sh", "exit 0\n");
file_put_contents("$dir/skip.sh", "echo 'skip: no tool'; exit 77\n");
file_put_contents("$dir/fail.sh", "echo 'boom line'; exit 3\n");
$run = function (string $args) use ($dir): array { exec('cd ' . escapeshellarg($dir) . ' && bash ' . escapeshellarg(__DIR__ . '/support/run_tests.sh') . ' ' . $args . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; };
[$rc, $o] = $run('ok.sh skip.sh');
$ok($rc === 0 && str_contains($o, 'SKIPPED skip.sh') && str_contains($o, 'reason: skip: no tool'), 'R1: a skip is listed with its reason and does not fail the default run');
[$rc, $o] = $run('--fail-on-skip ok.sh skip.sh');
$ok($rc === 1 && str_contains($o, 'strict mode'), 'R2: --fail-on-skip fails when a test was skipped');
[$rc] = $run('--fail-on-skip ok.sh');
$ok($rc === 0, 'R3: --fail-on-skip passes when nothing was skipped');
[$rc, $o] = $run('ok.sh fail.sh');
$ok($rc === 1 && str_contains($o, 'FAIL    fail.sh (exit 3)') && str_contains($o, 'boom line'), 'R4: a FAIL prints the end of the test output');
// IT-RT12: partial skip marker, arg position, timeout, exec bit
file_put_contents("$dir/part.sh", "echo 'SKIP  redis section'; exit 0\n");
file_put_contents("$dir/hang.sh", "sleep 30\n");
[$rc, $o] = $run('ok.sh part.sh');
$ok($rc === 0 && str_contains($o, 'PARTIAL part.sh') && str_contains($o, 'reason: SKIP  redis section') && str_contains($o, 'skipped 1'), 'R5: exit 0 with a SKIP line is PARTIAL (counted as skipped, default run still passes)');
file_put_contents("$dir/part2.sh", "echo '  SKIP: indented section skip'; exit 0\n");
[$rc, $o] = $run('ok.sh part2.sh --fail-on-skip');
$ok($rc === 1 && str_contains($o, 'PARTIAL part2.sh'), 'R5b: an INDENTED SKIP line is PARTIAL too (IT-RT13), and strict mode fails it');
[$rc, $o] = $run('ok.sh part.sh --fail-on-skip');
$ok($rc === 1 && str_contains($o, 'strict mode'), 'R6: --fail-on-skip after the test names still works and fails a PARTIAL');
exec('cd ' . escapeshellarg($dir) . ' && RT_TIMEOUT=2 bash ' . escapeshellarg(__DIR__ . '/support/run_tests.sh') . ' ok.sh hang.sh 2>&1', $o2, $rc2);
$ok($rc2 === 1 && str_contains(implode("\n", $o2), 'FAIL    hang.sh (exit 124, timed out after 2s)'), 'R7: a hanging test is killed by RT_TIMEOUT and fails');
$mode = trim((string) shell_exec('git -C ' . escapeshellarg(dirname(__DIR__)) . ' ls-files -s tests/support/run_tests.sh'));
$ok($mode === '' || str_starts_with($mode, '100755'), 'R8: run_tests.sh is committed executable (' . substr($mode, 0, 6) . ')');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
