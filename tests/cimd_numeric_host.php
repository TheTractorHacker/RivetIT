<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-169: metadata-document client ids with numeric / hex hosts (curl normalises these and skips the DNS pin) are refused. Pure. */
require __DIR__ . '/../vendor/autoload.php';
use ITFlow\Mcp\OAuth\ClientMetadata;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
foreach (['https://2130706433:8443/a', 'https://127.1/a', 'https://0x7f.1/a', 'https://0x7f000001/a', 'https://10.0.0.1/a', 'https://1.2.3.4./a'] as $u) {
    $ok(!ClientMetadata::checkUrl($u)['ok'], "refused: $u");
}
$ok(ClientMetadata::checkUrl('https://claude.ai/oauth/client.json')['ok'], 'a normal host is still accepted');
$ok(ClientMetadata::checkUrl('https://app.example.co.uk/c')['ok'], 'multi-label names are accepted');
$ok(ClientMetadata::checkUrl('https://123abc.example.com/c')['ok'], 'a numeric-looking FIRST label is fine');
exit($fails ? 1 : 0);
