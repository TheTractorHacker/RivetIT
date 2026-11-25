<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT13 lane A: the Redis-down local counter (rivetRateLimitLocal), final design: a SMALL per-source burst brake that never refuses because it is full. No database, no Redis.
 *  S  a source can only touch its own slice: 100k distinct keys of one source do not affect another source's counters or fresh keys
 *  O  a full slice / a failing store answers ALLOWED (fail open to the database-counted ceilings); nothing is ever refused for being full; the caller's own limit still counts
 *  W  the window comes from the CALLER; retry_after never exceeds it
 *  P  peek and charge agree; a never-charged key is 'not spent'
 *  F  the file is of fixed (small) size, a failed creation recovers, a held lock and a squatted folder answer ALLOWED
 *  R  reserved (install-wide) and shared (audit dedupe, crash-refused-note) keys live outside any source's slice */
$root = dirname(__DIR__);
require_once $root . '/includes/redis_guards.php';
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$wipe = function () use ($base): void { foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } } };
$file = function () use ($base): string { $fs = array_values(array_filter((array) glob($base . '/rivetit-rl-*/slots5.rl'), 'is_file')); return $fs[0] ?? ''; };
$A = '203.0.113.5'; $B = '198.51.100.7'; $C = '192.0.2.9';
$wipe();

// S1: a victim counter of source B, then source A sends 100000 distinct keys: B's counters and fresh keys are untouched
for ($i = 0; $i < 3; $i++) { rivetRateLimitLocal('tok:victim', 3, 3600, false, $B); }
$ok(!rivetRateLimitLocal('tok:victim', 3, 3600, false, $B)['allowed'], 'S1a: the victim counter is spent');
for ($i = 0; $i < 100000; $i++) {
    $k = $i % 3 === 0 ? 'portal_reset:acct:' . hash('sha256', 'e' . $i) : ($i % 3 === 1 ? 'loginrelief:' . $A . ':' . substr(hash('sha256', 'm' . $i), 0, 24) : 'logroomw-first:' . sha1('x' . $i));
    rivetRateLimitLocal($k, 3, 600, false, $A);
}
$ok(!rivetRateLimitLocal('tok:victim', 3, 3600, false, $B)['allowed'], 'S1b: 100000 distinct keys of source A do not reset the victim counter of source B');
$r = []; for ($i = 0; $i < 5; $i++) { $r[] = rivetRateLimitLocal('tok:fresh', 3, 3600, false, $B)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '11100', 'S1c: a fresh key of source B still gets its own limit of 3 (' . implode('', $r) . ')');
// S2: one source gets exactly RIVET_RL_LOCAL_SLOTS counted keys; the rest are not counted (and not refused); another source is unaffected
$wipe();
for ($i = 0; $i < 3 * RIVET_RL_LOCAL_SLOTS; $i++) { rivetRateLimitLocal('portal_reset:acct:' . hash('sha256', (string) $i), 1, 900, false, $A); }
$again = 0; $counted = 0;
for ($i = 0; $i < 3 * RIVET_RL_LOCAL_SLOTS; $i++) { if (!rivetRateLimitLocal('portal_reset:acct:' . hash('sha256', (string) $i), 1, 900, false, $A)['allowed']) { $counted++; } }
$ok($counted === RIVET_RL_LOCAL_SLOTS, "S2a: exactly " . RIVET_RL_LOCAL_SLOTS . " keys of one source are counted ($counted of " . (3 * RIVET_RL_LOCAL_SLOTS) . " repeated)");
$allowedC = 0; for ($i = 0; $i < 20; $i++) { if (rivetRateLimitLocal('portal_reset:acct:' . hash('sha256', 'c' . $i), 3, 900, false, $C)['allowed']) { $allowedC++; } }
$ok($allowedC === 20, "S2b: another source's fresh hashed keys are all allowed ($allowedC)");

// O1: a FULL slice never refuses a new key (fail open) and never holds anyone for a window
$wipe();
for ($i = 0; $i < RIVET_RL_LOCAL_SLOTS; $i++) { rivetRateLimitLocal('fill:' . $i, 9, 86400, false, $A); }
$x = rivetRateLimitLocal('brand-new-key', 1, 300, false, $A); $y = rivetRateLimitLocal('brand-new-key', 1, 300, false, $A);
$ok($x['allowed'] && $y['allowed'] && $x['retry_after'] === 0, 'O1a: a new key of a source whose slice is full is allowed (not counted locally), retry_after 0');
$ok(!rivetRateLimitSpent('brand-new-key', 1, 300, $A), 'O1b: and its peek says not spent (peek and charge agree: nothing is stored)');
// O2: many sources cannot fill the table into a lockout: 5000 distinct sources, then fresh keys of new sources are still counted and allowed
$wipe();
for ($i = 0; $i < 5000; $i++) { rivetRateLimitLocal('crash_ip_day:x' . $i, 100, 86400, false, '2001:db8:' . dechex($i) . '::/64'); rivetRateLimitLocal('crash_ip:x' . $i, 20, 300, false, '2001:db8:' . dechex($i) . '::/64'); }
$fresh = 0; for ($i = 0; $i < 200; $i++) { if (rivetRateLimitLocal('signin:acct:' . $i, 10, 300, false, '198.51.100.' . ($i % 250)) ['allowed']) { $fresh++; } }
$ok($fresh === 200, "O2: after 5000 sources filled the table, 200 fresh first requests of other sources are all allowed ($fresh)");
// O3: the caller's own limit still counts for a counted key (on a table that is not saturated: a saturated one counts nothing locally and refuses nothing, see O2)
$wipe();
$r = []; for ($i = 0; $i < 5; $i++) { $r[] = rivetRateLimitLocal('login:pair:z', 3, 300, false, $C)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '11100', 'O3: a counted key is still limited to its own limit (' . implode('', $r) . ')');

// S3: the source is taken from the request when the caller gives none; an IPv6 client owns its /64
unset($GLOBALS['session_ip'], $_SERVER['REMOTE_ADDR']);
$ok(rivetRateLimitSource() === 'none', 'S3a: no address => the fixed none token');
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa:bbbb:cccc:dddd';
$ok(rivetRateLimitSource() === rivetAddressBucket('2001:db8:1:2:1::1'), 'S3b: REMOTE_ADDR is bucketed');
$GLOBALS['session_ip'] = '198.51.100.99';
$ok(rivetRateLimitSource() === '198.51.100.99', 'S3c: the resolved $session_ip wins over the peer address');
unset($GLOBALS['session_ip'], $_SERVER['REMOTE_ADDR']);

// W1: the window is the CALLER's: retry_after never exceeds it, a day-long key does not make a 300 s key wait a day
$wipe();
for ($i = 0; $i < RIVET_RL_LOCAL_SLOTS - 1; $i++) { rivetRateLimitLocal('long:' . $i, 1, 86400, false, $A); }
$a = rivetRateLimitLocal('signin:k', 2, 300, false, $A); $b = rivetRateLimitLocal('signin:k', 2, 300, false, $A); $c = rivetRateLimitLocal('signin:k', 2, 300, false, $A);
$ok($a['allowed'] && $b['allowed'] && !$c['allowed'] && $c['retry_after'] <= 300 && $c['retry_after'] >= 1, "W1: a 300 s key beside day-long keys is refused for {$c['retry_after']} s at most");
$p = rivetRateLimitLocal('signin:k', 2, 60, false, $A);
$ok(!$p['allowed'] && $p['retry_after'] <= 60, "W2: the same key asked with a shorter window is told at most that window ({$p['retry_after']} s)");

// R1: a reserved (install-wide) ceiling and the shared dedupes are not in any source's slice: a source that filled its slice does not touch them
$wipe();
for ($i = 0; $i < 5; $i++) { rivetRateLimitLocal('crash_all', 5, 600); }
for ($i = 0; $i < 5000; $i++) { rivetRateLimitLocal('flood2:' . $i, 5, 86400, false, $A); }
$ok(!rivetRateLimitLocal('crash_all', 5, 600)['allowed'], 'R1a: the install-wide ceiling is still spent after a 5000-key flood by one source');
$n1 = rivetRateLimitLocal('crash-refused-note', 1, 600, false, $A); $n2 = rivetRateLimitLocal('crash-refused-note', 1, 600, false, $B);
$ok($n1['allowed'] && !$n2['allowed'], 'R1b: crash-refused-note (no colon) is install-wide: ONE note per window across sources (' . json_encode([$n1['allowed'], $n2['allowed']]) . ')');
$d1 = rivetRateLimitLocal('logroom-first:abc', 1, 300, false, $A); $d2 = rivetRateLimitLocal('logroom-first:abc', 1, 300, false, $B);
$ok($d1['allowed'] && !$d2['allowed'], 'R1c: the audit-row dedupes are shared across sources');

// P1: a never-charged key is 'not spent'; a spent one is seen by the peek
$wipe();
$ok(!rivetRateLimitSpent('guess:x', 2, 600, $A), 'P1a: never charged => not spent');
rivetRateLimitLocal('guess:x', 2, 600, false, $A); rivetRateLimitLocal('guess:x', 2, 600, false, $A);
$ok(rivetRateLimitSpent('guess:x', 2, 600, $A), 'P1b: charged to the limit => the peek says spent');

// F1: one file of the fixed, small size however many keys; the header holds the secret
$f = $file();
$ok($f !== '' && filesize($f) === RIVET_RL_LOCAL_SIZE && RIVET_RL_LOCAL_SIZE < 200000, 'F1a: one slot file of the fixed size (' . ($f !== '' ? filesize($f) : 0) . ' bytes)');
$sec = file_get_contents($f, false, null, 0, 16);
$ok(strlen($sec) === 16 && $sec !== str_repeat("\0", 16), 'F1b: the header holds a random secret');
// F2: a zero header is repaired, counters start over; F3: a file of the wrong size is rebuilt
$fh = fopen($f, 'c+'); fwrite($fh, str_repeat("\0", 32)); fclose($fh);
$r = []; for ($i = 0; $i < 3; $i++) { $r[] = rivetRateLimitLocal('hdr:k', 1, 600, false, $A)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '100' && filesize($f) === RIVET_RL_LOCAL_SIZE && file_get_contents($f, false, null, 0, 16) !== str_repeat("\0", 16), 'F2: a zero header is regenerated and the limiter works (' . implode('', $r) . ')');
file_put_contents($f, 'short');
$r = []; for ($i = 0; $i < 3; $i++) { $r[] = rivetRateLimitLocal('sz:k', 1, 600, false, $A)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '100' && filesize($f) === RIVET_RL_LOCAL_SIZE, 'F3: a short file is rebuilt at the full size');

// F4: a full disk at creation (RLIMIT_FSIZE, SIGXFSZ ignored): the answer is ALLOWED, nothing initialised is left behind, and the next run recovers
$wipe();
$child = 'require ' . var_export($root . '/includes/redis_guards.php', true) . '; $r=[]; for($i=0;$i<3;$i++){$r[]=rivetRateLimitLocal("full:k",1,600,false,"203.0.113.5")["allowed"]?1:0;} echo implode("",$r);';
$out = shell_exec('trap "" XFSZ; ulimit -f 20; RIVETIT_RL_LOCAL_DIR=' . escapeshellarg($base) . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' 2>/dev/null');
$f = $file();
$ok(trim((string) $out) === '111', "F4a: a failed creation fails OPEN (got " . trim((string) $out) . ')');
$ok($f === '' || filesize($f) === 0, 'F4b: the half-written file is cut back to nothing');
$r = []; for ($i = 0; $i < 3; $i++) { $r[] = rivetRateLimitLocal('full:k', 1, 600, false, $A)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '100' && filesize($file()) === RIVET_RL_LOCAL_SIZE, 'F4c: with space again the store initialises and counts');

// F5: a lock that stays taken for the whole bounded wait: ALLOWED (database ceilings apply)
$hold = proc_open([PHP_BINARY, '-r', '$h=fopen(' . var_export($file(), true) . ',"c+"); flock($h, LOCK_EX); echo "x"; sleep(4);'], [1 => ['pipe', 'w']], $pipes);
fread($pipes[1], 1);
$a = rivetRateLimitLocal('lock:k', 1, 600, false, $A); $b = rivetRateLimitLocal('lock:k', 1, 600, false, $A);
$ok($a['allowed'] && $b['allowed'], 'F5: with the lock held the answer is allowed (fail open)');
proc_terminate($hold); proc_close($hold);
$wipe();
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
