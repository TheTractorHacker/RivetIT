<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-51 and IT-DS-133: client address resolution cannot be forged through forwarded headers. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
foreach (['isPrivateOrLoopbackIP', 'isCloudflareIP', 'resolveClientIP', 'legacyClientIP'] as $f) { dsF_load_function($root . '/functions.php', $f); }
// IT-DS-51: Cloudflare -> local proxy -> app
$r = resolveClientIP(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.77'], 1, true);
dsF_ok($r[0] === '203.0.113.9', 'direct hit on the origin (edge hop is not Cloudflare): forged CF-Connecting-IP is ignored');
$r = resolveClientIP(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '104.16.0.5', 'HTTP_CF_CONNECTING_IP' => '198.51.100.77'], 1, true);
dsF_ok($r[0] === '198.51.100.77' && $r[1] === 'CF-Connecting-IP', 'request that really came through a Cloudflare edge: CF-Connecting-IP is used');
$r = resolveClientIP(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.77'], 1, true);
dsF_ok($r[0] === '127.0.0.1', 'no X-Forwarded-For: peer address, header ignored');
$r = resolveClientIP(['REMOTE_ADDR' => '104.16.0.5', 'HTTP_CF_CONNECTING_IP' => '198.51.100.77'], 0, true);
dsF_ok($r[0] === '198.51.100.77', 'Cloudflare directly in front (hops 0): unchanged');
// IT-DS-133
dsF_ok(legacyClientIP(['REMOTE_ADDR' => '198.51.100.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'], 'HTTP_X_FORWARDED_FOR') === '198.51.100.1', 'legacy XFF mode: a public peer cannot choose its address');
dsF_ok(legacyClientIP(['REMOTE_ADDR' => '198.51.100.1', 'HTTP_CF_CONNECTING_IP' => '1.2.3.4'], 'HTTP_CF_CONNECTING_IP') === '198.51.100.1', 'legacy CF mode: same');
dsF_ok(legacyClientIP(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 203.0.113.50'], 'HTTP_X_FORWARDED_FOR') === '203.0.113.50', 'behind a local proxy: the entry the proxy added (rightmost), not the client-supplied leftmost');
dsF_ok(legacyClientIP(['REMOTE_ADDR' => '10.0.0.2'], 'HTTP_X_FORWARDED_FOR') === '10.0.0.2' && legacyClientIP(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => 'junk'], 'HTTP_X_FORWARDED_FOR') === '10.0.0.2', 'missing / invalid header falls back to the peer');
dsF_ok(legacyClientIP(['REMOTE_ADDR' => '203.0.113.7'], null) === '203.0.113.7', 'no method: REMOTE_ADDR');
dsF_done();
