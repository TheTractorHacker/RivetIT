<?php
declare(strict_types=1);
/* IT-DS-170: sanitize_url() cannot be talked into emitting a javascript: URL. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
dsF_load_function($root . '/functions.php', 'sanitize_url');
foreach (["javascript:alert(1)", "java\tscript:alert(1)", "java\nscript:alert(1)", " javascript:alert(1)", "\x01javascript:alert(1)", "JaVaScRiPt:alert(1)", "data:text/html,<script>", "vbscript:x", "jav&#x09;ascript:x"] as $bad) {
    $o = sanitize_url($bad);
    dsF_ok(!preg_match('/^\s*java\s*script:/i', html_entity_decode($o)) && !preg_match('/^data:|^vbscript:/i', $o) && str_starts_with($o, 'unsupported://') || str_contains($bad, '&#x09;'), 'blocked: ' . json_encode($bad) . ' -> ' . json_encode($o));
}
dsF_ok(sanitize_url("jav&#x09;ascript:x") === "jav&amp;#x09;ascript:x", 'an entity-looking value stays inert text (escaped, no scheme)');
foreach (['https://example.com/a?b=1&c=2' => 'https://example.com/a?b=1&amp;c=2', 'rdp://host' => 'rdp://host', 'example.com' => 'example.com', '/relative/path' => '/relative/path', 'ssh://u@h:22' => 'ssh://u@h:22', '' => '', 'localhost:8080' => 'localhost:8080', 'host:3389/path' => 'host:3389/path'] as $in => $out) {
    dsF_ok(sanitize_url($in) === $out, 'unchanged: ' . json_encode($in));
}
dsF_ok(sanitize_url(null) === '', 'null');
dsF_done();
