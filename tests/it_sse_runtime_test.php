<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Live streams are short on PHP's built-in server only. php tests/it_sse_runtime_test.php
$root = dirname(__DIR__);
require_once $root . '/includes/sse_runtime.php';
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail) { echo ($c ? '  ok   ' : '  FAIL ') . "$l\n"; $fail += $c ? 0 : 1; };
$ok(rivetSseSeconds(60, 'cli-server') === 2 && rivetSseSeconds(60, 'fpm-fcgi') === 60 && rivetSseSeconds(45, 'apache2handler') === 45, 'short on the built-in server, unchanged elsewhere');
foreach (glob("$root/includes/sse_*stream.php") as $f) {
    $ok(str_contains((string) file_get_contents($f), '$max_runtime = rivetSseSeconds('), basename($f) . ' uses it');
}
exit($fail ? 1 : 0);
