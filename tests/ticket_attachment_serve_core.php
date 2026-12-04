<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/dsF_lib.php';
/* Ticket attachment "View": the shared serve core (agent/includes/kb_media_serve.php) used by agent/ticket_attachment.php and client/ticket_attachment.php.
 * No database. Starts a throwaway php -S whose docroot holds uploads/tickets/<id>/<files> and a router that calls the REAL core, then checks, over HTTP:
 *   inline vs attachment per type, download=1 always attachment, nosniff/CSP/no-store, Range (206 / suffix / 416 / malformed ignored), path traversal.
 * Also unit-tests kbMediaParseRange() and the reference-name check. */
$root = dirname(__DIR__);
define('FROM_KB_MEDIA', true);
require_once $root . '/agent/includes/kb_media_serve.php';
require_once $root . '/agent/includes/ticket_attachment_lookup.php';

/* ---- Range parser (pure) ---- */
$R = static fn(?string $h, int $size) => kbMediaParseRange($h, $size);
dsF_ok($R('bytes=0-99', 1000) === [0, 99], 'range: 0-99');
dsF_ok($R('bytes=900-', 1000) === [900, 999], 'range: open ended');
dsF_ok($R('bytes=-100', 1000) === [900, 999], 'range: suffix');
dsF_ok($R('bytes=-5000', 1000) === [0, 999], 'range: suffix longer than file = whole file');
dsF_ok($R('bytes=990-5000', 1000) === [990, 999], 'range: end clamped to size-1');
dsF_ok($R('bytes=1000-', 1000) === false && $R('bytes=5000-6000', 1000) === false, 'range: start at or past EOF -> unsatisfiable (416)');
dsF_ok($R('bytes=-0', 1000) === false, 'range: suffix of zero -> unsatisfiable');
dsF_ok($R('bytes=5-2', 1000) === null, 'range: last < first is invalid, ignored');
dsF_ok($R('bytes=0-1,5-9', 1000) === null, 'range: multi-range is ignored (whole file)');
dsF_ok($R('items=0-5', 1000) === null && $R('bytes=abc', 1000) === null && $R('bytes=-', 1000) === null && $R('', 1000) === null && $R(null, 1000) === null, 'range: other unit / garbage / empty ignored');
dsF_ok($R('bytes=0-99', 0) === null, 'range: empty file ignores Range');
dsF_ok($R('bytes=99999999999999999999-', 1000) === null, 'range: absurdly long number ignored, no overflow');

/* ---- reference name guard ---- */
foreach (['../x.jpg', 'a/b.jpg', 'a\\b.jpg', '.htaccess', '', "a\0b.jpg", "a\nb.jpg", '..'] as $bad) {
    dsF_ok(!ticketAttachmentSafeReferenceName($bad), 'reference name refused: ' . json_encode($bad));
}
foreach (['3f2a9c1e7b6d4a58.jpg', 'ab-_cd.PNG', 'original-email.eml'] as $good) {
    dsF_ok(ticketAttachmentSafeReferenceName($good), 'reference name accepted: ' . $good);
}

/* ---- fixtures ---- */
$tmp = sys_get_temp_dir() . '/ticket-att-core-' . bin2hex(random_bytes(5));
$dir = "$tmp/uploads/tickets/5";
mkdir($dir, 0777, true);
mkdir("$tmp/uploads/tickets/6", 0777, true);
mkdir("$tmp/uploads/kb", 0777, true);
$im = imagecreatetruecolor(40, 30);
ob_start(); imagejpeg($im); $jpg = (string) ob_get_clean();
ob_start(); imagepng($im); $png = (string) ob_get_clean();
$pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 100]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
$mp4 = pack('N', 24) . 'ftypisom' . pack('N', 512) . 'isomiso2' . pack('N', 8) . 'free' . str_repeat("\0", 1200);
$mov = pack('N', 20) . 'ftypqt  ' . pack('N', 0) . 'qt  ' . pack('N', 8) . 'free' . str_repeat("\0", 400);
$webm = hex2bin('1A45DFA39F4286810142F7810142F2810442F38108428284') . 'webm' . hex2bin('42878104428581021853806701ffffffffffffff') . str_repeat("\0", 600);
$files = [
    'a.jpg' => $jpg, 'a.png' => $png, 'a.pdf' => $pdf, 'a.mp4' => $mp4, 'a.mov' => $mov, 'a.webm' => $webm,
    'a.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    'a.html' => '<html><script>alert(1)</script></html>',
    'a.xml' => '<?xml version="1.0"?><x><![CDATA[<script>]]></x>',
    'a.exe' => "MZ\x90\x00\x03\x00\x00\x00" . str_repeat("\0", 200),
    'a.bin' => str_repeat("\x07\x13\xfe", 100),
    // extension lies: an html document named .jpg and a jpeg named .html must be judged by their bytes
    'lie.jpg' => '<html><script>alert(1)</script></html>',
    'lie.html' => $jpg,
];
foreach ($files as $n => $bytes) { file_put_contents("$dir/$n", $bytes); }
file_put_contents("$tmp/uploads/tickets/6/other.jpg", $jpg);
file_put_contents("$tmp/secret.txt", 'TOP SECRET');
@symlink("$tmp/secret.txt", "$dir/link.jpg");
file_put_contents("$tmp/router.php", '<?php
define("FROM_KB_MEDIA", true);
require ' . var_export($root . '/agent/includes/kb_media_serve.php', true) . ';
$sub = $_GET["sub"] ?? "tickets";
$p = kbMediaResolve(($_GET["rel"] ?? ""), $sub);
kbMediaServe($p, (string) ($_GET["name"] ?? "x"), !empty($_GET["download"]));');

$port = random_int(38000, 38900);
$php = PHP_BINARY;
$proc = proc_open([$php, '-S', "127.0.0.1:$port", '-t', $tmp, "$tmp/router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($proc, $tmp) {
    proc_terminate($proc);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isLink() || $f->isFile() ? @unlink($f->getPathname()) : @rmdir($f->getPathname()); }
    @rmdir($tmp);
});
for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port)) { break; } usleep(100000); }

function get(int $port, string $query, array $headers = []): array
{
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'header' => implode("\r\n", $headers), 'timeout' => 10]]);
    $body = @file_get_contents("http://127.0.0.1:$port/x?$query", false, $ctx);
    $h = ['status' => 0];
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) { $h['status'] = (int) $m[1]; }
        elseif (strpos($line, ':') !== false) { [$k, $v] = explode(':', $line, 2); $h[strtolower(trim($k))] = trim($v); }
    }
    $h['body'] = (string) $body;
    return $h;
}
$rel = static fn(string $n) => 'rel=' . rawurlencode("5/$n") . '&name=' . rawurlencode($n);

/* ---- inline vs attachment per type ---- */
$expect = [
    'a.jpg' => ['image/jpeg', 'inline'], 'a.png' => ['image/png', 'inline'], 'a.pdf' => ['application/pdf', 'inline'],
    'a.mp4' => ['video/mp4', 'inline'], 'a.mov' => ['video/quicktime', 'inline'], 'a.webm' => ['video/webm', 'inline'],
    'a.svg' => ['application/octet-stream', 'attachment'], 'a.html' => ['application/octet-stream', 'attachment'],
    'a.xml' => ['application/octet-stream', 'attachment'], 'a.exe' => [null, 'attachment'], 'a.bin' => ['application/octet-stream', 'attachment'],
    'lie.jpg' => ['application/octet-stream', 'attachment'], 'lie.html' => ['image/jpeg', 'inline'],
];
foreach ($expect as $n => [$type, $disp]) {
    $r = get($port, $rel($n));
    dsF_ok($r['status'] === 200, "$n: 200");
    dsF_ok(str_starts_with($r['content-disposition'] ?? '', $disp), "$n: $disp (" . ($r['content-disposition'] ?? '-') . ')');
    if ($type !== null) { dsF_ok(($r['content-type'] ?? '') === $type, "$n: content-type $type (" . ($r['content-type'] ?? '-') . ')'); }
    dsF_ok(($r['x-content-type-options'] ?? '') === 'nosniff', "$n: nosniff");
    dsF_ok(str_contains($r['content-security-policy'] ?? '', "default-src 'none'"), "$n: CSP default-src none");
    $has_media = str_contains($r['content-security-policy'] ?? '', "media-src 'self'");
    dsF_ok($has_media === str_starts_with($type ?? '', 'video/') && ($disp === 'inline' || !$has_media), "$n: CSP media-src 'self' only on inline video");
    dsF_ok(str_contains($r['cache-control'] ?? '', 'no-store'), "$n: no-store");
    dsF_ok(($r['referrer-policy'] ?? '') === 'no-referrer', "$n: referrer-policy");
    dsF_ok(strlen($r['body']) === strlen($files[$n]), "$n: full body returned");
    $d = get($port, $rel($n) . '&download=1');
    dsF_ok(str_starts_with($d['content-disposition'] ?? '', 'attachment'), "$n: download=1 is always attachment");
    dsF_ok(!str_contains($d['content-security-policy'] ?? '', 'media-src'), "$n: download=1 carries no media-src relaxation");
}
$r = get($port, $rel('a.jpg'));
dsF_ok(str_contains($r['content-disposition'], 'filename="a.jpg"'), 'filename present in Content-Disposition');
dsF_ok(($r['accept-ranges'] ?? '') === 'bytes', 'Accept-Ranges: bytes advertised');

/* ---- Range over HTTP ---- */
$len = strlen($mp4);
$r = get($port, $rel('a.mp4'), ['Range: bytes=0-99']);
dsF_ok($r['status'] === 206 && ($r['content-range'] ?? '') === "bytes 0-99/$len" && $r['body'] === substr($mp4, 0, 100) && ($r['content-length'] ?? '') === '100', 'mp4: bytes=0-99 -> 206 + Content-Range + exact bytes');
dsF_ok(str_starts_with($r['content-disposition'] ?? '', 'inline') && ($r['content-type'] ?? '') === 'video/mp4', 'mp4: 206 keeps inline + video/mp4');
$r = get($port, $rel('a.mp4'), ['Range: bytes=-50']);
dsF_ok($r['status'] === 206 && $r['body'] === substr($mp4, -50) && ($r['content-range'] ?? '') === 'bytes ' . ($len - 50) . '-' . ($len - 1) . "/$len", 'mp4: suffix range -> last 50 bytes');
$r = get($port, $rel('a.mp4'), ['Range: bytes=100-']);
dsF_ok($r['status'] === 206 && $r['body'] === substr($mp4, 100), 'mp4: open-ended range');
$r = get($port, $rel('a.mp4'), ['Range: bytes=99999-100000']);
dsF_ok($r['status'] === 416 && ($r['content-range'] ?? '') === "bytes */$len" && $r['body'] === '', 'mp4: out of range -> 416 with Content-Range bytes */size');
$r = get($port, $rel('a.mp4'), ['Range: bytes=oops']);
dsF_ok($r['status'] === 200 && $r['body'] === $mp4, 'mp4: malformed Range ignored -> 200 whole file');
$r = get($port, $rel('a.mp4'), ['Range: bytes=0-1,5-9']);
dsF_ok($r['status'] === 200 && $r['body'] === $mp4, 'mp4: multi-range ignored -> 200 whole file');
$r = get($port, $rel('a.exe') . '&download=1', ['Range: bytes=0-9']);
dsF_ok($r['status'] === 206 && strlen($r['body']) === 10 && str_starts_with($r['content-disposition'], 'attachment'), 'download with Range: resumable and still attachment');

/* ---- path containment ---- */
foreach (['../secret.txt', '5/../../secret.txt', '5/link.jpg', '6/../5/a.jpg/../../../secret.txt', '5/%2e%2e/secret.txt', '5/nope.jpg'] as $bad) {
    $r = get($port, 'rel=' . rawurlencode($bad) . '&name=x');
    dsF_ok(in_array($r['status'], [403, 404], true) && !str_contains($r['body'], 'TOP SECRET'), 'containment: ' . $bad . ' -> ' . $r['status']);
}
$r = get($port, 'rel=' . rawurlencode('6/other.jpg') . '&name=x');
dsF_ok($r['status'] === 200, 'sanity: a legitimately stored file in another ticket folder resolves (the DB lookup, not the path, decides which id is allowed)');
$r = get($port, 'rel=' . rawurlencode('5/a.jpg') . '&sub=' . rawurlencode('../kb') . '&name=x');
dsF_ok($r['status'] === 404, 'containment: a hostile subdirectory argument is refused');

/* ---- hostile filename cannot split the header ---- */
$r = get($port, 'rel=' . rawurlencode('5/a.jpg') . '&name=' . rawurlencode("evil\r\nSet-Cookie: x=1\"; \xE2\x82\xAC.jpg"));
dsF_ok(!isset($r['set-cookie']) && str_starts_with($r['content-disposition'], 'inline'), 'hostile display name cannot inject a header');

dsF_done();
