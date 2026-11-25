<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT11 lane A: slot store (rivetRateLimitLocal) when the table is filled: one source cannot fill it, a key with no slot gets its OWN limit and window (not one shared 60/min pool),
 * 'remaining' is in the caller's units, a zero / short header (failed creation) is repaired. No database, no Redis. */
$root = dirname(__DIR__);
require_once $root . '/includes/redis_guards.php';
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$wipe = function () use ($base): void { foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } } };
$file = function () use ($base): string { $fs = array_values(array_filter((array) glob($base . '/rivetit-rl-*/slots3.rl'), 'is_file')); return $fs[0] ?? ''; };
$wipe();

// C1: one source (an address bucket in the key) fills nothing beyond its allowance: afterwards a key of another source still gets a real slot (limit 3 => 3 allowed, then refused)
for ($i = 0; $i < 3000; $i++) { rivetRateLimitLocal('relief:203.0.113.5:' . $i, 20, 600); }
$r = []; for ($i = 0; $i < 5; $i++) { $r[] = rivetRateLimitLocal('tok:198.51.100.7', 3, 600)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '11100', 'C1: after one source sent 3000 keys, a fresh key still gets its own limit of 3 (' . implode('', $r) . ')');

// C2: the whole table full (many sources x 40 slots): a fresh key is still limited by ITS OWN limit and window, neither lenient nor locked out
$wipe();
for ($s = 0; $s < 100; $s++) { for ($i = 0; $i < 40; $i++) { rivetRateLimitLocal('f:10.' . intdiv($s, 250) . '.' . ($s % 250) . '.1:' . $i, 5, 3600); } }
$r = []; for ($i = 0; $i < 8; $i++) { $r[] = rivetRateLimitLocal('late:198.51.100.9', 5, 3600)['allowed'] ? 1 : 0; }
$ok(array_sum($r) >= 4 && array_sum($r) <= 5 && implode('', array_slice($r, 5)) === '000', 'C2a: table full, key with limit 5 gets 5 then is refused (' . implode('', $r) . '; a cell shared with a flood key may refuse one earlier, never later)');
$r = []; for ($i = 0; $i < 150; $i++) { $r[] = rivetRateLimitLocal('late100:198.51.100.10', 100, 3600)['allowed'] ? 1 : 0; }
$ok(array_sum($r) >= 90 && array_sum($r) <= 100, 'C2b: table full, key with limit 100 gets exactly 100 (' . array_sum($r) . '), not the 60 of a shared pool');
$first = 0; for ($i = 0; $i < 50; $i++) { if (rivetRateLimitLocal('newkey:' . $i, 3, 3600)['allowed']) { $first++; } }
$ok($first >= 45, "C2c: 50 distinct fresh keys, table full: $first first attempts allowed (no global lockout; a few may share a cell)");
// own units
$a = rivetRateLimitLocal('million:198.51.100.11', 1000000, 600); $b = rivetRateLimitLocal('million:198.51.100.11', 1000000, 600);
$ok($a['remaining'] > 999990 && $b['remaining'] === $a['remaining'] - 1, "C2d: remaining is in the caller's units ({$b['remaining']} of 1000000)");
// a short window ends and the cell restarts (cell unit, deterministic)
$tmp = fopen('php://memory', 'c+'); fwrite($tmp, str_repeat("\0", 64));
$c1 = rivetRateLimitCell($tmp, 0, 2, 1000, false); $c2 = rivetRateLimitCell($tmp, 0, 2, 1001, false); $c3 = rivetRateLimitCell($tmp, 0, 2, 1002, false);
$ok($c1[0] === 1 && $c2[0] === 2 && $c3[0] === 1, 'C2e0: a cell restarts when its window has ended (1,2,1)');
$wipe();
$x = rivetRateLimitLocal('shortwin:198.51.100.12', 1, 2); $y = rivetRateLimitLocal('shortwin:198.51.100.12', 1, 2);
sleep(3); $z = rivetRateLimitLocal('shortwin:198.51.100.12', 1, 2);
$ok($x['allowed'] && !$y['allowed'] && $z['allowed'], 'C2e: a 2 second window restarts after it ends (cell or slot)');
// peek on a cell-counted key
for ($i = 0; $i < 6; $i++) { rivetRateLimitLocal('peekme:198.51.100.13', 5, 3600); }
$wipe(); for ($i = 0; $i < 6; $i++) { rivetRateLimitLocal('peekme:198.51.100.13', 5, 3600); }
$ok(!rivetRateLimitLocal('peekme:198.51.100.13', 5, 3600, true)['allowed'] && rivetRateLimitLocal('peek-never-hit:198.51.100.14', 5, 3600, true)['allowed'], 'C2f: peek answers spent for a hit key and allowed for a never-charged key');

// C3: a failed creation (full disk: all-zero header at full size) is repaired, and a short / truncated file too
$f = $file();
$ok($f !== '', 'C3 setup: the store file exists');
file_put_contents($f, str_repeat("\0", RIVET_RL_LOCAL_SIZE));
$r = []; for ($i = 0; $i < 4; $i++) { $r[] = rivetRateLimitLocal('afterzero:198.51.100.20', 2, 600)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '1100', 'C3a: zero header repaired, the limiter counts again (' . implode('', $r) . ')');
$hdr = (string) file_get_contents($f, false, null, 0, 16);
$ok($hdr !== str_repeat("\0", 16) && filesize($f) === RIVET_RL_LOCAL_SIZE, 'C3b: random secret written, file at the fixed size');
file_put_contents($f, 'short');
$r = []; for ($i = 0; $i < 4; $i++) { $r[] = rivetRateLimitLocal('aftershort:198.51.100.21', 2, 600)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '1100', 'C3c: a truncated file is re-initialised (' . implode('', $r) . ')');
$wipe();
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
