<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * Review IR43 (replaces barcode_xss_ds1.php and ds2_r13_barcode_clamps.php, which exercised barcode.php over HTTP):
 * plugins/barcode/barcode.php is a library for includes/qr_data_uri.php and includes/portal_guard.php. It is NOT removed (both include it
 * in-process), but it no longer answers requests: directly requested it is a 404 with no output, the nginx/Docker routes carry no FastCGI
 * exception for it (the generic plugin .php deny covers it), and the in-process QR rendering still works. Real HTTP via php -S for the 404.
 *   php tests/ds3_ir43_barcode_not_http.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

$port = rivetitTestFreePort(20000, 40000);
$pid = (int) trim((string) shell_exec(sprintf('php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', $port, escapeshellarg($root))));
usleep(600000);
$ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
foreach (['f=png&s=qr&d=otpauth%3A%2F%2Ftotp%2Fx%3Fsecret%3DABC', 'f=png&s=qr&wm=1000&sf=20&d=' . str_repeat('Z', 1500), ''] as $qs) {
    $body = @file_get_contents("http://127.0.0.1:$port/plugins/barcode/barcode.php" . ($qs !== '' ? "?$qs" : ''), false, $ctx);
    $code = (int) (preg_match('#HTTP/\S+ (\d+)#', (string) ($http_response_header[0] ?? ''), $m) ? $m[1] : 0);
    $ok($code === 404 && $body === '', "direct request '" . substr($qs, 0, 24) . "' is a 404 with an empty body");
}
if ($pid > 0) { @posix_kill($pid, 15); }

// the library still works in-process (what the app actually uses)
require_once $root . '/includes/qr_data_uri.php';
$ok(function_exists('imagepng') ? str_starts_with(qrPngDataUri('otpauth://totp/x?secret=ABC'), 'data:image/png;base64,') : true, 'qrPngDataUri() still renders a data: URI in-process');
$ok(class_exists('barcode_generator'), 'barcode_generator is loaded by the in-process include');

// routes: no FastCGI exception, the generic plugin PHP deny is present
foreach (['docker/nginx.conf', 'deploy/templates/rivetit-locations.conf'] as $f) {
    $s = (string) file_get_contents("$root/$f");
    $i = strpos($s, 'location ^~ /plugins/ {');
    $blk = $i === false ? '' : substr($s, $i, 2500);
    $ok($i !== false && !str_contains($blk, 'barcode\.php$') && !preg_match('#location ~ \^/plugins/[^{]*\{[^}]*fastcgi_pass#s', $blk), "$f: no FastCGI block under /plugins/");
    $ok(str_contains($blk, 'location ~ \.php$ { deny all; }'), "$f: every plugin .php is denied");
    $ok(!str_contains($blk, 'URL carries the secret'), "$f: stale 'URL carries the secret' comment gone");
}
// no HTTP caller left anywhere in the app (the docs screenshot tool is not part of the app)
$hits = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname();
    if (preg_match('#/(vendor|\.git|node_modules|tests|plugins/TCPDF|docs)/#', $p) || !preg_match('/\.(php|js|html|css|conf|template)$/', $p)) { continue; }
    foreach (file($p) ?: [] as $n => $line) {
        if (str_contains($line, 'barcode/barcode.php') && !preg_match('#^\s*(//|\*|/\*|\#)#', $line) && !preg_match("#require(_once)?\s+__DIR__#", $line)) { $hits[] = str_replace($root . '/', '', $p) . ':' . ($n + 1); }
    }
}
$ok($hits === [], 'nothing requests plugins/barcode/barcode.php over HTTP' . ($hits ? ' (' . implode(', ', $hits) . ')' : ''));
exit($fails > 0 ? 1 : 0);
