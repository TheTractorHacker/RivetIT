<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-37: static check (the handler needs a live IMAP server): the Test IMAP path verifies the certificate and always STARTTLS-es for 'tls'. */
$src = (string) file_get_contents(dirname(__DIR__) . '/admin/post/settings_mail.php');
$i = strpos($src, "Build remote socket"); $blk = substr($src, (int) $i, 4500);
$fails = 0;
$ok = function (bool $c, string $m) use (&$fails) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fails++; } };
$ok(!str_contains($blk, "'verify_peer' => false") && !str_contains($blk, "'allow_self_signed' => true"), 'certificate verification is not disabled');
$ok(str_contains($blk, "'verify_peer' => true") && str_contains($blk, "'verify_peer_name' => true"), 'peer and peer name verified');
$ok(!preg_match("/encryption === 'tls' && stripos\\(\\\$greeting/", $blk), "STARTTLS is not conditional on the greeting text");
$ok(str_contains($blk, "if (\$encryption === 'tls') {"), "'tls' always attempts STARTTLS and throws when it fails");
exit($fails ? 1 : 0);
