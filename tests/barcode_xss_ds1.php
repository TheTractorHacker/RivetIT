<?php
declare(strict_types=1);
/* IT-DS-1/62: barcode.php must not reflect colour params into the SVG, must send nosniff + CSP, and must clamp sizes. No DB. */
$root = dirname(__DIR__);
$port = random_int(20000, 40000);
$cmd = sprintf('php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', $port, escapeshellarg($root));
$pid = (int) trim((string) shell_exec($cmd));
usleep(600000);
$fail = 0;
function check(bool $ok, string $m): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $m . "\n"; if (!$ok) { $fail++; } }
function get(int $port, string $qs, ?array &$hdr = null): string {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
    $b = @file_get_contents("http://127.0.0.1:$port/plugins/barcode/barcode.php?$qs", false, $ctx);
    $hdr = $http_response_header ?? [];
    return (string) $b;
}
$payload = rawurlencode('"/><script>alert(1)</script><rect fill="');
foreach (['cm', 'cs', 'c2', 'bc'] as $k) {
    $h = [];
    $b = get($port, "f=svg&s=qr&d=x&$k=$payload", $h);
    check($b !== '' && str_starts_with($b, '<?xml') && !str_contains($b, '<script') && !str_contains($b, 'alert(1)'), "svg $k payload not reflected");
}
$h = [];
$b = get($port, 'f=svg&s=qr&d=x&cm=%23ff0000', $h);
check(str_contains($b, 'fill="#ff0000"'), 'valid hex colour still honoured');
$hs = strtolower(implode("\n", $h));
check(str_contains($hs, 'x-content-type-options: nosniff'), 'nosniff sent');
check(str_contains($hs, "content-security-policy: default-src 'none'"), 'CSP sent');
$h = [];
$b = get($port, 'f=png&s=qr&d=x&w=9000&h=9000', $h);
$im = @getimagesizefromstring($b);
check($im !== false && $im[0] <= 1024 && $im[1] <= 1024, 'w/h clamped to 1024');
$b = get($port, 'f=png&s=qr&d=x');
check(@getimagesizefromstring($b) !== false, 'normal png still renders');
$b = get($port, 'f=png&s=qr&d=' . str_repeat('a', 5000), $h);
check(str_contains(implode("\n", $h), '400'), 'oversized data rejected');
if ($pid > 0) { posix_kill($pid, SIGTERM); }
exit($fail ? 1 : 0);
