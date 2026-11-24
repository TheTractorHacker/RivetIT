<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-1 (IT-DS-1/62/103): the barcode library never writes a hostile colour into the SVG, clamps sizes, and answers 404 when requested over HTTP.
 *   php tests/it_rt_delta_01_barcode.php   (no DB) */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
// 1. library mode (what qr_data_uri.php / portal_guard.php use): hostile cs/cm options
require_once $root . '/plugins/barcode/barcode.php';
$g = new barcode_generator();
$t = microtime(true);
$svg = $g->render_svg('qr', 'x', ['cs' => '"/><script>alert(1)</script><rect fill="', 'cm' => '"onload="x', 'w' => 4000, 'h' => 4000, 'sf' => 150]);
dsF_ok(!str_contains($svg, '<script') && !str_contains($svg, 'onload'), 'hostile cs/cm are not written into the SVG');
dsF_ok(preg_match('/fill="([^"]*)"/', $svg) === 1 && !preg_match('/fill="[^"#0-9A-Za-z]/', $svg), 'every fill attribute stays a plain colour');
dsF_ok(microtime(true) - $t < 1.0 && str_contains($svg, 'width="1024"'), 'w/h/sf are clamped (no 4000px render)');
// 2. direct HTTP request: 404 and an empty body (php built-in server, loopback only)
$port = rivetitTestFreePort(20000, 40000);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
usleep(600000);
$ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
$body = @file_get_contents("http://127.0.0.1:$port/plugins/barcode/barcode.php?f=svg&s=qr&d=x&cs=%22%2F%3E%3Cscript%3Ealert(1)%3C%2Fscript%3E", false, $ctx);
$status = (int) (preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m) ? $m[1] : 0);
dsF_ok($status === 404 && $body === '', 'direct GET of plugins/barcode/barcode.php answers 404 with no body (got ' . $status . ')');
proc_terminate($proc);
dsF_done();
