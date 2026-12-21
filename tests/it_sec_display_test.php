<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Why a job failed, and one row per company-wide connection. php tests/it_sec_display_test.php
require_once dirname(__DIR__) . '/includes/security_status.php';
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail) { echo ($c ? '  ok   ' : '  FAIL ') . "$l\n"; $fail += $c ? 0 : 1; };
$ok(rivetSecJobReason(['state' => 'succeeded', 'reason' => '', 'output' => 'x', 'exit_code' => 0]) === '', 'a successful job has no reason');
$ok(rivetSecJobReason(['state' => 'failed', 'reason' => 'result_lost', 'output' => '', 'exit_code' => null]) === 'Result lost', 'a reason code is put in words');
$ok(rivetSecJobReason(['state' => 'failed', 'reason' => '', 'output' => "start\nclamscan: not found\n", 'exit_code' => 127]) === 'clamscan: not found', 'else the last line it printed');
$ok(rivetSecJobReason(['state' => 'failed', 'reason' => null, 'output' => null, 'exit_code' => 2]) === 'Ended with exit code 2.', 'else the exit code');
$p = static fn (int $c, string $st, string $n = 'wazuh') => ['client_id' => $c, 'provider' => $n, 'status' => $st];
$one = rivetSecOneRowPerConnection([$p(21, 'unknown'), $p(22, 'down'), $p(23, 'ok'), $p(21, 'ok', 'clamav')], ['wazuh']);
$ok(count($one) === 2 && $one[0]['client_id'] === 0 && $one[0]['status'] === 'down', 'a company-wide connection is one row with the worst state');
exit($fail ? 1 : 0);
