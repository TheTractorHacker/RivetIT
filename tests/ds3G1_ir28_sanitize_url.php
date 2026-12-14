<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IR28 / IR32: sanitize_url() refuses javascript:/data:/vbscript: in every form, keeps host:port URLs. No DB. */
require __DIR__ . '/dsF_lib.php';
dsF_load_function(dirname(__DIR__) . '/functions.php', 'sanitize_url');
$bad = ['javascript:1/alert(document.domain)', 'javascript:1/alert()', 'JavaScript:0?0:alert(1)', 'javascript:1#x', 'javascript:1', "java\nscript:1/alert(1)", "java\tscript:1/alert(1)",
    "  javascript:1/alert(1)", 'vbscript:1/x', 'data:1/x', 'DATA:1,x', 'data:text/html,<script>alert(1)</script>', 'jav&#x09;ascript:alert(1)', 'jav&#9;ascript:alert(1)',
    'java&Tab;script:alert(1)', 'java&NewLine;script:alert(1)', 'javascript&colon;alert(1)', 'javascript&#58;alert(1)', "\x01javascript:1/alert(1)", 'blob:1/x', 'JAVASCRIPT:alert(1)',
    'javascript:alert(1)', "j\ta\nv\ra script:alert(1)", '&amp;#x6A;avascript:alert(1)'];
foreach ($bad as $u) {
    $o = sanitize_url($u);
    dsF_ok(str_starts_with($o, 'unsupported://'), 'refused: ' . json_encode($u) . ' -> ' . json_encode($o));
}
$good = ['example.com:8080/x' => 'example.com:8080/x', 'example.com:8080' => 'example.com:8080', 'example.com:443?a=1' => 'example.com:443?a=1', 'sub.example.com:8443#top' => 'sub.example.com:8443#top',
    'localhost:8080' => 'localhost:8080', 'localhost:3000/app' => 'localhost:3000/app', '10.0.0.5:3389/x' => '10.0.0.5:3389/x', 'https://example.com/a?b=1&c=2' => 'https://example.com/a?b=1&amp;c=2',
    'rdp://host' => 'rdp://host', 'ssh://u@h:22' => 'ssh://u@h:22', 'example.com' => 'example.com', '/relative' => '/relative', '' => ''];
foreach ($good as $in => $out) {
    dsF_ok(sanitize_url((string) $in) === $out, 'kept: ' . json_encode($in));
}
dsF_ok(str_starts_with(sanitize_url('example.com:80x/alert'), 'unsupported://'), 'a dotted token followed by a non-port is still treated as a scheme');
dsF_done();
