<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-twin-RR7 / RR8: rivetPdfSafeHtml keeps content after a stray </body>, </html> or </div>, and no <style>/<cssarray> text survives inside an attribute. php tests/ds2_rr7_rr8_pdf_html.php */
require dirname(__DIR__) . '/includes/pdf_safe_html.php';
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
foreach (['</div>' => '<p>one</p></div><h2>two</h2><p>three</p>', '</body>' => '<p>one</p></body><h2>two</h2><p>three</p>', '</html>' => '<p>one</p></html><h2>two</h2><p>three</p>', '<body>' => '<p>one</p><body><h2>two</h2><p>three</p>'] as $k => $in) {
    $o = rivetPdfSafeHtml($in);
    $ok(str_contains($o, 'two') && str_contains($o, 'three'), "content after a stray $k is kept");
}
$cases = [
    'href style' => "<a href='https://x/<style>p{display:none}</style>'>l</a><p>visible</p>",
    'href cssarray' => '<a href="https://x/&lt;cssarray&gt;[]&lt;/cssarray&gt;">l</a>',
    'title style' => '<p title="<style>p{display:none}</style>">t</p>',
    'alt cssarray' => '<img src="/uploads/a.png" alt="<cssarray>[]</cssarray>">',
    'quote href' => '<a href="https://x/&quot;&gt;&lt;style&gt;">l</a>',
];
foreach ($cases as $n => $in) {
    $o = rivetPdfSafeHtml($in);
    $ok(!str_contains(strtolower($o), '<style') && !str_contains(strtolower($o), '<cssarray'), "no <style/<cssarray survives: $n");
}
$ok(str_contains(rivetPdfSafeHtml('<a href="https://example.com/a?b=1">x</a><a href="tel:+15551234567">t</a>'), 'href="https://example.com/a?b=1"'), 'a normal https href is kept');
$ok(str_contains(rivetPdfSafeHtml('<a href="tel:+15551234567">t</a>'), 'tel:'), 'tel: href is kept');
exit($fails === 0 ? 0 : 1);
