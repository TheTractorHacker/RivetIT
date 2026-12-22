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
$ok(str_contains(rivetSecNextStep('clamav', 'threat'), 'Scan the computer again') && str_contains(rivetSecNextStep('wazuh', 'vulnerability'), 'Update') && rivetSecNextStep('wazuh', 'other') !== '', 'every finding has a next step');
$ok(str_contains(rivetSecNextStep('clamav', 'malware', true, true), 'Quarantine the file') && !str_contains(rivetSecNextStep('clamav', 'malware', false, true), 'Quarantine the file')
    && str_contains(rivetSecNextStep('clamav', 'malware', false, true), 'remove it by hand') && str_starts_with(rivetSecNextStep('clamav', 'malware', false, false), 'Scan the computer again to confirm first'), 'ClamAV advice follows whether quarantine can work');
$row = ['provider' => 'clamav', 'device_id' => 7, 'status' => 'open'];
$ok(rivetSecCanQuarantine($row, ['quarantine' => true], true) && !rivetSecCanQuarantine($row, ['quarantine' => false], true) && !rivetSecCanQuarantine($row, ['quarantine' => true], false), 'the button needs a capable agent and a proven path');
$ok(rivetSecPathProven(7, 'Eicar in C:/tmp/a in b.txt', 'ca:' . sha1('7|C:/tmp/a in b.txt|Eicar')) && !rivetSecPathProven(7, 'Eicar in C:/tmp/x', 'ca:' . sha1('7|C:/tmp/y|Eicar')), 'a path is proven by the finding id');
if (getenv('RIVETIT_TEST_DB') === '1') {
    $name = (string) getenv('RIVETIT_TEST_DB_NAME');
    if (!str_contains($name, 'scratch') && !str_starts_with($name, 'scr_')) { fwrite(STDERR, "Refusing: the test database name must be a scratch one.\n"); exit(2); }
    $db = mysqli_connect('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $name);
    $asked = static fn (): int => (int) mysqli_fetch_row(mysqli_query($db, "SHOW SESSION STATUS LIKE 'Questions'"))[1];
    $rows = static fn (int $n): array => array_map(static fn (int $i): array => ['id' => $i, 'device_id' => $i, 'provider' => 'clamav'], range(1, $n));
    $devs = array_combine(range(1, 50), array_map(static fn (int $i): array => ['asset_id' => $i], range(1, 50)));
    $count = static function (int $n, bool $tickets) use ($db, $asked, $rows, $devs): array {
        $before = $asked();
        $got = rivetSecFindingContext($db, $rows($n), $devs, [1, 2], $tickets, $tickets);
        return [$asked() - $before, $got];
    };
    [$one] = $count(1, true);
    [$fifty] = $count(50, true);
    $ok($one === $fifty, "the number of queries does not grow with the rows ($one and $fifty)");
    [, $none] = $count(50, false);
    $ok($none['tickets'] === [] && $none['owners'] === [], 'without the rights there are no ticket numbers and no names');
} else {
    echo "  skip database check\n";
}
exit($fail ? 1 : 0);
