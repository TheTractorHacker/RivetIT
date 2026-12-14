<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-177 (+ IT-DS-176 cookie flags): SSRF range deny list and passkey cookie flags. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
dsF_load_function($root . '/functions.php', 'ipIsTranslationOrNonPublic');
foreach (['64:ff9b::7f00:1', '64:ff9b::a00:1', '2002:c0a8:101::1', '2001:0:4136:e378:8000:63bf:3fff:fdd2', '198.18.0.5', '198.19.255.255', '2001:2::1', '2001:db8::1', '192.0.0.9'] as $ip) { dsF_ok(ipIsTranslationOrNonPublic($ip), "refused $ip"); }
foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111', '2a00:1450:4001::200e', '198.17.0.1', '198.20.0.1', '2001:4860:4860::8888'] as $ip) { dsF_ok(!ipIsTranslationOrNonPublic($ip), "allowed $ip"); }
dsF_ok(ipIsTranslationOrNonPublic('garbage'), 'unparsable refused');
$f = (string) file_get_contents($root . '/functions.php');
dsF_ok(str_contains($f, "setcookie('user_passkey_enc_key', \$enc_key, ['expires' => \$expires, 'path' => '/', 'secure' => (bool) \$https_only, 'httponly' => true, 'samesite' => 'Lax']);") && substr_count($f, "setcookie('user_passkey_enc_key'") === 1, 'passkey key cookie is HttpOnly + SameSite=Lax on HTTP and HTTPS');
dsF_done();
