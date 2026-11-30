<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * IT-DS-twin-R8 / R28: stored document HTML must not make TCPDF fetch a URL when an agent exports the PDF. Real TCPDF against a local
 * listener that counts requests: every bypass shape (duplicate src, data-src, title='src=..', <link>, @import, style url(), srcset,
 * background=, protocol-relative, svg, <tcpdf> tag) must produce ZERO hits through rivetPdfSafeHtml(), the control must hit.
 *   php tests/ds2_r8_r28_pdf_html.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
require $root . '/includes/pdf_safe_html.php';

// listener: appends one line per request to a log
$dir = sys_get_temp_dir() . '/ds2_r8_' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents("$dir/index.php", "<?php file_put_contents(" . var_export("$dir/hits.log", true) . ", \$_SERVER['REQUEST_URI'] . \"\\n\", FILE_APPEND); header('Content-Type: image/png'); echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');");
$sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es); $port = (int) explode(':', (string) stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $dir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(600000);
$hits = static fn (): int => is_file("$dir/hits.log") ? count(file("$dir/hits.log", FILE_IGNORE_NEW_LINES)) : 0;

define('K_TCPDF_EXTERNAL_CONFIG', false);
require_once $root . '/plugins/TCPDF/tcpdf.php';
$render = static function (string $html): void {
    $pdf = new TCPDF();
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 12);
    @$pdf->writeHTML($html, true, false, true, false, '');
    @$pdf->Output('x.pdf', 'S');
};
$u = "http://127.0.0.1:$port";
$payloads = [
    'plain external img (control shape)' => "<img src=\"$u/plain.png\">",
    'duplicate src (R28)' => "<img src=\"/uploads/a.png\" src=\"$u/dup.png\">",
    'data-src decoy (R8)' => "<img data-src=\"/uploads/a.png\" src=\"$u/datasrc.png\">",
    'title decoy' => "<img title='src=\"/uploads/a.png\"' src=\"$u/title.png\">",
    'link css (R8)' => "<link rel=\"stylesheet\" type=\"text/css\" href=\"$u/link.css\"><p>x</p>",
    'style @import' => "<style>@import url($u/import.css);</style><p>x</p>",
    'style url()' => "<p style=\"background-image:url($u/bg.png)\">x</p>",
    'srcset' => "<img srcset=\"$u/s.png 1x\" src=\"$u/s2.png\">",
    'background attr' => "<table background=\"$u/tb.png\"><tr><td background=\"$u/td.png\">x</td></tr></table>",
    'protocol-relative' => '<img src="//' . "127.0.0.1:$port" . '/pr.png">',
    'svg image' => "<svg><image href=\"$u/svg.png\"/></svg>",
    'case/space tricks' => "<IMG SRC = \"$u/case.png\" >",
    'unquoted' => "<img src=$u/unq.png>",
];
foreach ($payloads as $label => $html) {
    $before = $hits();
    $render(rivetPdfSafeHtml($html . '<p>text</p>'));
    $ok($hits() === $before, "$label: no request through rivetPdfSafeHtml()");
}
// the portal save path (HTMLPurifier, IT-DS-6) must stop the same shapes before they are even stored
require_once $root . '/includes/portal_guard.php';
foreach ($payloads as $label => $html) {
    $before = $hits();
    $render(portalPurifyDocument($html . '<p>text</p>'));
    $ok($hits() === $before, "$label: no request through portalPurifyDocument() either");
}
// the control really hits (proves the listener and TCPDF behave as the reviewer described)
$before = $hits();
$render("<img src=\"/uploads/a.png\" src=\"$u/ctl-dup.png\"><link rel=\"stylesheet\" type=\"text/css\" href=\"$u/ctl-link.css\">");
$ok($hits() > $before, 'control: the raw HTML (duplicate src / <link>) DOES make TCPDF fetch the listener');
// legit content survives
$safe = rivetPdfSafeHtml('<h2 style="color:#333">T</h2><p>a <b>b</b> <a href="https://x.test/">l</a></p><img src="/uploads/1/a.png" width="20"><img src="data:image/png;base64,iVBORw0KGgo="><table border="1"><tr><td>c</td></tr></table>');
$ok(str_contains($safe, '<h2 style="color:#333">') && str_contains($safe, '<a href="https://x.test/">') && str_contains($safe, 'src="/uploads/1/a.png"') && str_contains($safe, 'data:image/png;base64') && str_contains($safe, '<table border="1">'), 'legitimate headings, links, local and inline images and tables survive');
$ok(!str_contains(rivetPdfSafeHtml('<img src="/uploads/../etc/passwd"><img src="data:image/svg+xml;base64,AAAA"><img src="file:///etc/passwd">'), '<img'), 'traversal, svg data and file: images are dropped');
$ok(rivetPdfSafeHtml('') === '' && rivetPdfSafeHtml('plain text') === 'plain text', 'plain text passes through');
// wired
$ok(str_contains((string) file_get_contents("$root/agent/post/document.php"), 'writeHTML(rivetPdfSafeHtml('), 'agent/post/document.php export goes through rivetPdfSafeHtml()');

proc_terminate($proc); proc_close($proc);
array_map('unlink', glob("$dir/*") ?: []); @rmdir($dir);
exit($fails === 0 ? 0 : 1);
