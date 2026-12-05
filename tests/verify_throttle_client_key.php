<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-69: the verify throttle keys a per-visitor bucket on any deployment, not only behind one hard-coded proxy address. Pure + temp dir. */
require __DIR__ . '/../vendor/autoload.php';
use ITFlow\Training\Certificates\VerifyThrottle as V;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$ok(V::clientIp(['REMOTE_ADDR' => '203.0.113.9']) === '203.0.113.9', 'direct public client: keyed on REMOTE_ADDR');
$ok(V::clientIp(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '1.2.3.4', 'HTTP_X_FORWARDED_FOR' => '5.6.7.8']) === '203.0.113.9', 'direct client cannot choose its key with headers');
$ok(V::clientIp(['REMOTE_ADDR' => '172.18.0.2', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9, 198.51.100.7']) === '198.51.100.7', 'behind a private-address proxy: the proxy-appended X-Forwarded-For entry');
$ok(V::clientIp(['REMOTE_ADDR' => '10.1.0.31', 'HTTP_CF_CONNECTING_IP' => '198.51.100.8']) === '198.51.100.8', 'behind the old trusted proxy with Cloudflare: CF-Connecting-IP');
$ok(V::clientIp(['REMOTE_ADDR' => '127.0.0.1']) === null, 'proxy with no client header: global bucket only');
$root = sys_get_temp_dir() . '/vt_' . bin2hex(random_bytes(4)); mkdir($root);
$t = new V('scratch_x', $root, [1000, 3]);
$now = time(); $a = ['REMOTE_ADDR' => '203.0.113.9']; $b = ['REMOTE_ADDR' => '203.0.113.10'];
for ($i = 0; $i < 3; $i++) $t->hit($now, $a);
$ok($t->hit($now, $a) > 0, 'one visitor is limited at its own cap');
$ok($t->hit($now, $b) === 0, 'another visitor on a non-10.1.0.31 deployment is not locked out');
foreach (glob("$root/*/*") as $f) unlink($f); foreach (glob("$root/*") as $d) rmdir($d); rmdir($root);
exit($fails ? 1 : 0);
