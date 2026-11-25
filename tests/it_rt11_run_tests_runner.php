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
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
