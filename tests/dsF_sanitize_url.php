<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-170: sanitize_url() cannot be talked into emitting a javascript: URL. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
dsF_load_function($root . '/functions.php', 'sanitize_url');
foreach (["javascript:alert(1)", "java\tscript:alert(1)", "java\nscript:alert(1)", " javascript:alert(1)", "\x01javascript:alert(1)", "JaVaScRiPt:alert(1)", "data:text/html,<script>", "vbscript:x", "jav&#x09;ascript:x"] as $bad) {
    $o = sanitize_url($bad);
    dsF_ok(!preg_match('/^\s*java\s*script:/i', html_entity_decode($o)) && !preg_match('/^data:|^vbscript:/i', $o) && str_starts_with($o, 'unsupported://') || str_contains($bad, '&#x09;'), 'blocked: ' . json_encode($bad) . ' -> ' . json_encode($o));
}
dsF_ok(str_starts_with(sanitize_url("jav&#x09;ascript:x"), 'unsupported://'), 'IR28: an entity-obfuscated scheme is refused, not left as text');
foreach (['https://example.com/a?b=1&c=2' => 'https://example.com/a?b=1&amp;c=2', 'rdp://host' => 'rdp://host', 'example.com' => 'example.com', '/relative/path' => '/relative/path', 'ssh://u@h:22' => 'ssh://u@h:22', '' => '', 'localhost:8080' => 'localhost:8080', 'host.example.com:3389/path' => 'host.example.com:3389/path'] as $in => $out) {
    dsF_ok(sanitize_url($in) === $out, 'unchanged: ' . json_encode($in));
}
dsF_ok(sanitize_url(null) === '', 'null');
dsF_done();
