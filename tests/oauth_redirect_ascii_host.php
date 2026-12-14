<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-67: OAuth redirect URIs must have an ASCII (punycode) host. Pure, no DB. */
require __DIR__ . '/../vendor/autoload.php';
use ITFlow\Mcp\OAuth\OAuthService;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$ok(OAuthService::redirectUriValid('https://claude.ai/api/mcp/auth_callback'), 'plain ASCII host accepted');
$ok(OAuthService::redirectUriValid('https://xn--laude-0ye.ai/cb'), 'punycode host accepted');
$ok(OAuthService::redirectUriValid('http://127.0.0.1:8123/cb') && OAuthService::redirectUriValid('http://[::1]:8123/cb') && OAuthService::redirectUriValid('http://localhost/cb'), 'loopback http still accepted');
$ok(!OAuthService::redirectUriValid("https://\u{0441}laude.ai/cb"), 'Cyrillic look-alike host refused');
$ok(!OAuthService::redirectUriValid("https://claude.ai\u{FF0E}evil.com/cb"), 'fullwidth full stop host refused');
$ok(!OAuthService::redirectUriValid('https://claude.ai%2e.evil.com/cb'), 'percent-encoded host refused');
exit($fails ? 1 : 0);
