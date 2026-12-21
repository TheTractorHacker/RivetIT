<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Every endpoint file opened by its own path answers an error, never an empty success. php tests/it_api_direct_call_test.php (starts its own server; no database needed)
$root = dirname(__DIR__);
$port = 8600 + random_int(0, 300);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(700000);
$fail = 0; $n = 0;
foreach (glob("$root/api/v1/*.php") as $f) {
    $name = basename($f);
    if ($name === 'index.php' || $name === 'rmm_gate.php') { continue; }   // the router itself, and the pre-bootstrap include it loads
    $body = (string) @file_get_contents("http://127.0.0.1:$port/api/v1/$name", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
    preg_match('/ (\d{3}) /', (string) ($http_response_header[0] ?? ''), $m);
    $code = (int) ($m[1] ?? 0);
    $n++;
    if ($code < 400 || $code >= 500 || json_decode($body, true) === null) { $fail++; echo "  FAIL $name answered $code\n"; }
}
proc_terminate($server);
echo "$n endpoint files, $fail failed\n";
exit($fail || $n < 60 ? 1 : 0);
