<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT10 lane A: IntegrationAuth::listedAddress() is true only for an address the allow-list names ITSELF, not for every address inside a listed CIDR range. No DB. */
$root = dirname(__DIR__);
require_once $root . '/src/Integration/IntegrationAuth.php';
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$L = fn(?string $l, string $ip) => \ITFlow\Integration\IntegrationAuth::listedAddress($l, $ip);
$ok($L('203.0.113.7', '203.0.113.7'), 'L1: an exact IPv4 entry is listed');
$ok($L("10.0.0.1, 203.0.113.7", '203.0.113.7'), 'L2: one of several entries');
$ok($L('2001:db8:1::5', '2001:db8:1:0:0:0:0:5'), 'L3: an exact IPv6 entry (any spelling)');
$ok($L('203.0.113.7/32', '203.0.113.7') && $L('2001:db8:1::5/128', '2001:db8:1::5'), 'L4: /32 and /128 name one address');
$ok(!$L('203.0.113.0/24', '203.0.113.7'), 'L5: an address inside a /24 is NOT "listed" (before: true)');
$ok(!$L('2001:db8:1::/64', '2001:db8:1::99'), 'L6: an address inside a listed /64 is NOT "listed" (before: true)');
$ok(!$L('203.0.113.7', '203.0.113.8') && !$L(null, '203.0.113.7') && !$L('', '203.0.113.7'), 'L7: others, no list, empty list');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
