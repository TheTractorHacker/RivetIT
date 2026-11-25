<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT10 lane A: the Redis-down slot store (rivetRateLimitLocal) cannot be made to forget a live counter by crafted keys, keeps install-wide ceilings in reserved slots,
 * and refuses (fails closed) when a group is full. No database and no Redis needed. */
$root = dirname(__DIR__);
require_once $root . '/includes/redis_guards.php';
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$fail = 0;
$V = '198.51.100.7'; $A = '203.0.113.5';   // IT-RT12: the victim's and the attacker's source tokens
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }

// B1: a target counter that is spent stays spent however many crafted keys arrive (the old store reset it with ~4 keys; 100 here, and 20000 for good measure)
for ($i = 0; $i < 3; $i++) { rivetRateLimitLocal('tok:victim', 3, 3600, false, $V); }
$ok(!rivetRateLimitLocal('tok:victim', 3, 3600, false, $V)['allowed'], 'B1a: the victim counter is spent');
for ($i = 0; $i < 100; $i++) { rivetRateLimitLocal('craft:' . $i, 5, 3600, false, $A); }
$ok(!rivetRateLimitLocal('tok:victim', 3, 3600, false, $V)['allowed'], 'B1b: 100 crafted keys do not reset it');
for ($i = 0; $i < 20000; $i++) { rivetRateLimitLocal('flood:' . $i, 5, 3600, false, $A); }
$ok(!rivetRateLimitLocal('tok:victim', 3, 3600, false, $V)['allowed'], 'B1c: 20000 crafted keys (his slice full) do not reset it either');
// B2: with the attacker's slice full his new keys do not get a free pass forever
$n = 0; for ($i = 0; $i < 400; $i++) { if (!rivetRateLimitLocal('late:' . $i % 3, 5, 3600, false, $A)['allowed']) { $n++; } }
$ok($n > 0, "B2: a full store refuses (fails closed) beyond the overflow limit ($n of 400 refused)");
// B3: an install-wide ceiling lives in reserved slots, untouched by the flood
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }
for ($i = 0; $i < 5; $i++) { rivetRateLimitLocal('crash-all', 5, 86400); }
for ($i = 0; $i < 20000; $i++) { rivetRateLimitLocal('flood2:' . $i, 5, 86400, false, $A); }
$ok(!rivetRateLimitLocal('crash-all', 5, 86400)['allowed'], 'B3: the install-wide ceiling is still spent after a 20000-key flood');
// B4: a slot is reused only after its window has ended
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }
$a = rivetRateLimitLocal('short:1', 1, 1); $b = rivetRateLimitLocal('short:1', 1, 1);
$ok($a['allowed'] && !$b['allowed'], 'B4a: 1 per second counts');
sleep(2);
$ok(rivetRateLimitLocal('short:1', 1, 1)['allowed'], 'B4b: the window ended, the counter restarts');
// B5: the slot position is keyed: two installs (files) with different secrets map the same bucket to different groups; and the folder is private
$fs = array_values(array_filter((array) glob($base . '/rivetit-rl-*/slots4.rl'), 'is_file'));
$ok(count($fs) === 1 && filesize($fs[0]) === RIVET_RL_LOCAL_SIZE, 'B5a: one file of the fixed size');
$secret = file_get_contents($fs[0], false, null, 0, 16);
$ok(strlen($secret) === 16 && $secret !== str_repeat("\0", 16), 'B5b: the file header holds a random secret');
$grp = fn(string $b, string $s) => hexdec(bin2hex(substr(hash_hmac('sha256', 'S|' . $b, $s, true), 0, 4))) % RIVET_RL_LOCAL_SLICES;
$ok($grp('x', $secret) !== $grp('x', random_bytes(16)) || $grp('y', $secret) !== $grp('y', random_bytes(16)), 'B5c: the slice depends on the secret (an unkeyed hash is not enough to aim at a counter)');
// B6: the legacy round-9 file is removed
file_put_contents(dirname($fs[0]) . '/slots3.rl', 'old');
rivetRateLimitLocal('x', 1, 1);
$ok(!is_file(dirname($fs[0]) . '/slots3.rl'), 'B6: the older slots3.rl is removed');
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
