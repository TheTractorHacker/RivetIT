<?php
declare(strict_types=1);
/*
 * IT-DS-twin-R13: barcode.php (reachable without a session) must clamp md (module density), the wq..w9 widths, th/ts and the implicit
 * image size, so one GET cannot burn ~30 s of CPU or >128 MB. Real HTTP via php -S, wall-clock bounded. No DB.
 */
$root = dirname(__DIR__);
$port = random_int(20000, 40000);
$pid = (int) trim((string) shell_exec(sprintf('php -d memory_limit=128M -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', $port, escapeshellarg($root))));
usleep(600000);
$fail = 0;
function check(bool $ok, string $m): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $m . "\n"; if (!$ok) { $fail++; } }
function get(int $port, string $qs, float &$secs = 0.0): string {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
    $t = microtime(true);
    $b = @file_get_contents("http://127.0.0.1:$port/plugins/barcode/barcode.php?$qs", false, $ctx);
    $secs = microtime(true) - $t;
    return (string) $b;
}
$long = str_repeat('Z', 2000);
$secs = 0.0;
$b = get($port, "f=png&s=qr&sf=20&md=100&d=" . substr($long, 0, 300), $secs);
check($secs < 5.0 && @getimagesizefromstring($b) !== false, sprintf('md=100 with sf=20 is clamped and answers a PNG quickly (%.2fs)', $secs));
$b = get($port, "f=png&s=qr&md=100&d=$long", $secs);
check($secs < 5.0 && @getimagesizefromstring($b) !== false, sprintf('md=100 with 2000 characters answers quickly (%.2fs)', $secs));
$b = get($port, 'f=png&s=qr&wm=1000&d=x', $secs);
$im = @getimagesizefromstring($b);
check($im !== false && $im[0] <= 2048 && $im[1] <= 2048 && $secs < 5.0, 'wm=1000 cannot produce a 4096x4096 truecolor image' . ($im ? " ({$im[0]}x{$im[1]})" : ''));
$b = get($port, 'f=png&s=qr&wm=1000&sf=20&d=' . substr($long, 0, 1500), $secs);
$im = @getimagesizefromstring($b);
check($im !== false && $im[0] <= 2048 && $im[1] <= 2048, 'wm=1000 with sf=20 and long data stays within 2048 px' . ($im ? " ({$im[0]}x{$im[1]})" : ' (no image)'));
foreach (['wq', 'ww', 'wn', 'w4', 'w5', 'w6', 'w7', 'w8', 'w9'] as $k) {
    $b = get($port, "f=png&s=code128&$k=999999&d=ABC123", $secs);
    $im = @getimagesizefromstring($b);
    check($im !== false && $im[0] <= 2048 && $im[1] <= 2048 && $secs < 5.0, "$k=999999 clamped");
}
$b = get($port, 'f=svg&s=code128&th=999999&ts=999999&d=ABC123', $secs);
check(str_starts_with($b, '<?xml') && $secs < 5.0, 'th/ts huge values clamped (svg)');
$b = get($port, 'f=png&s=code128&th=999999&ts=999999&d=ABC123', $secs);
check(@getimagesizefromstring($b) !== false, 'th/ts huge values clamped (png)');
$b = get($port, 'f=svg&s=code128&tc=' . rawurlencode('red" onload="alert(1)') . '&d=ABC123');
check(!str_contains($b, 'onload') && !str_contains($b, 'alert(1)'), 'tc is not reflected into the svg');
// normal use unchanged
$b = get($port, 'f=png&s=qr&d=https%3A%2F%2Fexample.com');
check(@getimagesizefromstring($b) !== false, 'normal QR PNG still renders');
$b = get($port, 'f=png&s=qr&ms=r&md=0.8&d=x');
check(@getimagesizefromstring($b) !== false, 'dot shape with a valid density still renders');
if ($pid > 0) { posix_kill($pid, SIGTERM); }
exit($fail ? 1 : 0);
