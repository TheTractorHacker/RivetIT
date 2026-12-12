<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * IR4: raw-text elements (xmp, plaintext, noembed, noframes, ...) must not smuggle <img src>/<link href>/<style> past rivetPdfSafeHtml().
 * Real function, real TCPDF, a local listener that counts requests.   php tests/ds3G1_ir4_pdf_rawtext.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
require $root . '/includes/pdf_safe_html.php';
$dir = sys_get_temp_dir() . '/ds3g1_ir4_' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents("$dir/index.php", "<?php file_put_contents(" . var_export("$dir/hits.log", true) . ", \$_SERVER['REQUEST_URI'] . \"\\n\", FILE_APPEND); header('Content-Type: image/png'); echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');");
$sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es); $port = (int) explode(':', (string) stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $dir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(600000);
$hits = static fn (): int => is_file("$dir/hits.log") ? count(file("$dir/hits.log", FILE_IGNORE_NEW_LINES)) : 0;
define('K_TCPDF_EXTERNAL_CONFIG', false);
require_once $root . '/plugins/TCPDF/tcpdf.php';
$render = static function (string $html): void {
    $pdf = new TCPDF(); $pdf->AddPage(); $pdf->SetFont('helvetica', '', 12);
    @$pdf->writeHTML($html, true, false, true, false, ''); @$pdf->Output('x.pdf', 'S');
};
$u = "http://127.0.0.1:$port";
$payloads = [];
foreach (['xmp', 'plaintext', 'noembed', 'noframes', 'iframe', 'noscript', 'template', 'textarea', 'title', 'style', 'script', 'listing'] as $t) {
    $payloads["$t img"] = "<p>doc</p><$t><img src=\"$u/$t-img.png\"></$t><p>after</p>";
    $payloads["$t link"] = "<$t><link type=\"text/css\" rel=\"stylesheet\" href=\"$u/$t-link.css\"></$t><p>after</p>";
}
$payloads['xmp style'] = '<xmp><style>p{}</style></xmp>';
$payloads['plaintext unclosed'] = "<p>a</p><plaintext><img src=\"$u/pt-open.png\">";
$payloads['uppercase + spaces'] = "<XMP ><IMG SRC=\"$u/up.png\"></XMP >";
$payloads['closing tag spaced'] = "<xmp><img src=\"$u/sp.png\"></xmp  >";
$payloads['nested/rebuilt'] = "<xm<xmp></xmp>p><img src=\"$u/rebuilt.png\"></xm<xmp></xmp>p>";
$payloads['@import in xmp'] = "<xmp>@import url($u/imp.css);</xmp><p>x</p>";
foreach ($payloads as $label => $html) {
    $out = rivetPdfSafeHtml($html);
    $before = $hits();
    $render($out);
    $ok($hits() === $before, "$label: no request when TCPDF renders the output");
    $ok(preg_match('~<\s*(?:img|link|style)\b[^>]*(?:127\.0\.0\.1|@import)|@import~i', $out) !== 1, "$label: output carries no img/link/@import for the listener");
}
$o = rivetPdfSafeHtml('<p>keep me</p><xmp><img src="x"></xmp><p>and me</p>');
$ok(str_contains($o, 'keep me') && str_contains($o, 'and me'), 'ordinary content around a removed element is kept');
// control: an unsanitised render does hit, proving the listener works
$before = $hits(); $render("<xmp><img src=\"$u/control.png\"></xmp>"); $ok($hits() > $before, 'control: the raw payload does make TCPDF fetch the URL');
proc_terminate($proc);
exit($fails === 0 ? 0 : 1);
