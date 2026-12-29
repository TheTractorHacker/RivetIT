<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* The UniFi cloud proxy sends the account API key only to *.id.ui.direct with TLS verified; no UniFi client follows redirects. No DB.
 *   php tests/unifi_redirect_guard.php */
$root = dirname(__DIR__);
require_once $root . '/includes/class_unifi.php';
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

foreach (['abc123.id.ui.direct', 'a-b.c.id.ui.direct'] as $d) { $ok(UnifiCloudClient::isValidDirectDomain($d), "accepted: $d"); }
foreach (['', 'evil.example', 'id.ui.direct', 'x.id.ui.direct.evil.example', 'evil.example/x.id.ui.direct', 'evil.example#.id.ui.direct',
          'u@x.id.ui.direct', 'x.id.ui.direct:8443', "x.id.ui.direct\n", '127.0.0.1'] as $d) {
    $ok(!UnifiCloudClient::isValidDirectDomain($d), 'refused: ' . json_encode($d));
}
// the refusal happens before any request is built
$c = (new ReflectionClass('UnifiCloudClient'))->newInstanceWithoutConstructor();
try { $c->getLocalSites('evil.example'); $ok(false, 'getLocalSites refuses another host'); }
catch (RuntimeException $e) { $ok(str_contains($e->getMessage(), 'unexpected host'), 'getLocalSites refuses another host'); }

$src = (string) file_get_contents($root . '/includes/class_unifi.php');
$ok(!preg_match('/CURLOPT_FOLLOWLOCATION\s*=>\s*true/', $src), 'no UniFi client follows redirects');
$ok(!preg_match('/CURLOPT_SSL_VERIFYPEER\s*=>\s*false/', $src) && !preg_match('/CURLOPT_SSL_VERIFYHOST\s*=>\s*0\b/', $src), 'no unconditional TLS verification off');
exit($fails === 0 ? 0 : 1);
