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
$j = static fn (string $out) => rivetSecJobReason(['state' => 'failed', 'reason' => '', 'output' => $out, 'exit_code' => 1]);
$ok($j('{"ok":false,"error":"clamd is not running"}') === 'clamd is not running' && $j("{\n  \"detail\": {\"message\": \"Disk full\"}\n}") === 'Disk full', 'a JSON report is read, not shown');
$ok($j('{"ok":false,"files":3}') === 'No reason was reported.' && $j("{\n  \"files\": [") === 'No reason was reported.', 'no raw JSON is ever the reason');
$mine = rivetSecOneRowPerConnection([$p(21, 'ok'), $p(22, 'down'), $p(23, 'ok')], ['wazuh'], ['wazuh' => [22]]);
$ok(count($mine) === 2 && $mine[0]['client_id'] === 0 && $mine[0]['status'] === 'ok' && $mine[1]['client_id'] === 22 && $mine[1]['status'] === 'down', 'a department with its own connection keeps its row and its outage');
$ok(rivetSecSeverityWords('critical') === 'Critical: deal with it today' && rivetSecSeverityWords('x') === 'For information', 'severity in words');
$ok(str_contains(rivetSecNextStep('clamav', 'threat'), 'Quarantine') && str_contains(rivetSecNextStep('wazuh', 'vulnerability'), 'Update') && rivetSecNextStep('wazuh', 'other') !== '', 'every finding has a next step');
exit($fail ? 1 : 0);
