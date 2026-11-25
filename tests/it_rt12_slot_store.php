<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 lane A: the Redis-down slot store (rivetRateLimitLocal), redesigned as private per-source slices. No database, no Redis.
 *  S  a source can only touch its own slice: 100k distinct keys of one source do not affect another source's counters or fresh keys; hashed / address-less keys are capped per source
 *  W  the window comes from the CALLER and is stored per counter: a 300 s key is never refused for a day because a day-long key held the cell
 *  P  peek and charge agree (also for a counter kept in an overflow cell); an overflow count survives a slot freeing up
 *  F  the file is of fixed size; a failed (full-disk) creation leaves nothing that looks initialised, a held lock answers from a per-process counter, not 'allowed' */
$root = dirname(__DIR__);
require_once $root . '/includes/redis_guards.php';
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$wipe = function () use ($base): void { foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } } };
$file = function () use ($base): string { $fs = array_values(array_filter((array) glob($base . '/rivetit-rl-*/slots4.rl'), 'is_file')); return $fs[0] ?? ''; };
$A = '203.0.113.5'; $B = '198.51.100.7'; $C = '192.0.2.9';
$wipe();

// S1: a victim counter of source B, then source A sends 100000 distinct keys (plain, hashed, per-e-mail relief): B's counters and fresh keys are untouched
for ($i = 0; $i < 3; $i++) { rivetRateLimitLocal('tok:victim', 3, 3600, false, $B); }
$ok(!rivetRateLimitLocal('tok:victim', 3, 3600, false, $B)['allowed'], 'S1a: the victim counter is spent');
$t0 = microtime(true);
for ($i = 0; $i < 100000; $i++) {
    $k = $i % 3 === 0 ? 'portal_reset:acct:' . hash('sha256', 'e' . $i) : ($i % 3 === 1 ? 'loginrelief:' . $A . ':' . substr(hash('sha256', 'm' . $i), 0, 24) : 'logroomw-first:' . sha1('x' . $i));
    rivetRateLimitLocal($k, 3, 600, false, $A);
}
printf("      (100000 keys in %.1f s)\n", microtime(true) - $t0);
$ok(!rivetRateLimitLocal('tok:victim', 3, 3600, false, $B)['allowed'], 'S1b: 100000 distinct keys of source A do not reset the victim counter of source B');
$r = []; for ($i = 0; $i < 5; $i++) { $r[] = rivetRateLimitLocal('tok:fresh', 3, 3600, false, $B)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '11100', 'S1c: a fresh key of source B still gets its own limit of 3 (' . implode('', $r) . ')');
$ok(rivetRateLimitLocal('portal_reset:acct:' . hash('sha256', 'victim@example.com'), 3, 900, false, $B)['allowed'], 'S1d: a hashed key of source B is not refused after A filled his slice');
// source A's own new keys are refused (fail closed for him), his own window at most
$x = rivetRateLimitLocal('brand-new-key', 5, 300, false, $A);
$ok(!$x['allowed'] && $x['retry_after'] >= 1 && $x['retry_after'] <= 300, "S1e: source A's own new key is refused with retry_after {$x['retry_after']} (<= its own 300 s window)");

// S2: hashed / address-less keys are capped per source (no address in the name, source given): the 65th+16 distinct live keys of one source are refused, another source is fine
$wipe();
$allowedA = 0; for ($i = 0; $i < 200; $i++) { if (rivetRateLimitLocal('portal_reset:acct:' . hash('sha256', (string) $i), 3, 900, false, $A)['allowed']) { $allowedA++; } }
$ok($allowedA === RIVET_RL_LOCAL_SLOTS + RIVET_RL_LOCAL_CELLS, "S2a: one source gets exactly " . (RIVET_RL_LOCAL_SLOTS + RIVET_RL_LOCAL_CELLS) . " live keys ($allowedA of 200)");
$allowedC = 0; for ($i = 0; $i < 40; $i++) { if (rivetRateLimitLocal('portal_reset:acct:' . hash('sha256', 'c' . $i), 3, 900, false, $C)['allowed']) { $allowedC++; } }
$ok($allowedC === 40, "S2b: another source's 40 fresh hashed keys are all allowed ($allowedC)");

// S3: the source is taken from the request when the caller gives none ($session_ip, then REMOTE_ADDR, else 'none'); an IPv6 client owns its /64
unset($GLOBALS['session_ip'], $_SERVER['REMOTE_ADDR']);
$ok(rivetRateLimitSource() === 'none', 'S3a: no address => the fixed none token');
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa:bbbb:cccc:dddd';
$ok(rivetRateLimitSource() === rivetAddressBucket('2001:db8:1:2:1::1'), 'S3b: REMOTE_ADDR is bucketed (same /64, same source)');
$GLOBALS['session_ip'] = '198.51.100.99';
$ok(rivetRateLimitSource() === '198.51.100.99', 'S3c: the resolved $session_ip wins over the peer address');
$ok(rivetRateLimitSource('203.0.113.1') === '203.0.113.1', 'S3d: an explicit token wins');
unset($GLOBALS['session_ip'], $_SERVER['REMOTE_ADDR']);
$wipe();
// a request with no source: its keys are capped in the 'none' slice, a real source is not affected
for ($i = 0; $i < 300; $i++) { rivetRateLimitLocal('cli:' . $i, 3, 600); }
$ok(rivetRateLimitLocal('tok:other', 3, 600, false, $B)['allowed'], 'S3e: address-less callers fill only the none slice');

// W1: the window is the CALLER's: a day-long key that held a cell/slot does not make a 300 s key wait a day
$wipe();
for ($i = 0; $i < RIVET_RL_LOCAL_SLOTS + RIVET_RL_LOCAL_CELLS - 1; $i++) { rivetRateLimitLocal('long:' . $i, 1, 86400, false, $A); }   // all but one place used, all with a 24 h window
$a = rivetRateLimitLocal('signin:k', 2, 300, false, $A); $b = rivetRateLimitLocal('signin:k', 2, 300, false, $A); $c = rivetRateLimitLocal('signin:k', 2, 300, false, $A);
$ok($a['allowed'] && $b['allowed'] && !$c['allowed'] && $c['retry_after'] <= 300 && $c['retry_after'] >= 1, "W1a: a 300 s key sharing a full slice with day-long keys is refused for {$c['retry_after']} s at most (not 86399)");
$d = rivetRateLimitLocal('another:new', 5, 300, false, $A);
$ok(!$d['allowed'] && $d['retry_after'] <= 300, "W1b: a new key refused because the slice is full is told at most its own window ({$d['retry_after']} s)");

// P1: peek and charge agree when the counter lives in an overflow cell
$wipe();
for ($i = 0; $i < RIVET_RL_LOCAL_SLOTS; $i++) { rivetRateLimitLocal('fill:' . $i, 9, 3600, false, $A); }   // the slice's slots are full: the next key is kept in a cell
$ok(!rivetRateLimitLocal('guess:x', 2, 600, true, $A)['allowed'] === false, 'P1a: a peek of a never-charged key answers not spent');
rivetRateLimitLocal('guess:x', 2, 600, false, $A); rivetRateLimitLocal('guess:x', 2, 600, false, $A);
$ok(rivetRateLimitSpent('guess:x', 2, 600, $A), 'P1b: the same counter (in a cell) is seen as spent by the peek (rivetRateLimitSpent)');
$ok(!rivetRateLimitLocal('guess:x', 2, 600, false, $A)['allowed'], 'P1c: and refused on the next charge');
// P2: a count kept in a cell is not forgotten when slots free up (the slots here have a 2 s window)
$wipe();
for ($i = 0; $i < RIVET_RL_LOCAL_SLOTS; $i++) { rivetRateLimitLocal('short:' . $i, 9, 2, false, $A); }
for ($i = 0; $i < 3; $i++) { rivetRateLimitLocal('late:k', 3, 3600, false, $A); }
sleep(3);
$ok(!rivetRateLimitLocal('late:k', 3, 3600, false, $A)['allowed'], 'P2: after the slots freed up the key is still counted from its cell (not restarted at 1)');

// F1: one file of the fixed size however many keys; the header holds the secret
$f = $file();
$ok($f !== '' && filesize($f) === RIVET_RL_LOCAL_SIZE && RIVET_RL_LOCAL_SIZE < 700000, 'F1a: one slot file of the fixed size (' . ($f !== '' ? filesize($f) : 0) . ' bytes)');
$sec = file_get_contents($f, false, null, 0, 16);
$ok(strlen($sec) === 16 && $sec !== str_repeat("\0", 16), 'F1b: the header holds a random secret');
// F2: a zero header (failed creation) is repaired, counters start over
$fh = fopen($f, 'c+'); fwrite($fh, str_repeat("\0", 32)); fclose($fh);
$r = []; for ($i = 0; $i < 3; $i++) { $r[] = rivetRateLimitLocal('hdr:k', 1, 600, false, $A)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '100' && filesize($f) === RIVET_RL_LOCAL_SIZE && file_get_contents($f, false, null, 0, 16) !== str_repeat("\0", 16), 'F2: a zero header is regenerated and the limiter works (' . implode('', $r) . ')');
// F3: a file of the wrong size is rebuilt
file_put_contents($f, 'short');
$r = []; for ($i = 0; $i < 3; $i++) { $r[] = rivetRateLimitLocal('sz:k', 1, 600, false, $A)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '100' && filesize($f) === RIVET_RL_LOCAL_SIZE, 'F3: a short file is rebuilt at the full size');

// F4: a full disk at creation (RLIMIT_FSIZE, SIGXFSZ ignored, so writes fail with EFBIG): a per-process counter answers, nothing initialised is left behind, and the next run recovers
$wipe();
$child = 'require ' . var_export($root . '/includes/redis_guards.php', true) . '; $r=[]; for($i=0;$i<3;$i++){$r[]=rivetRateLimitLocal("full:k",1,600,false,"203.0.113.5")["allowed"]?1:0;} echo implode("",$r);';
$out = shell_exec('trap "" XFSZ; ulimit -f 100; RIVETIT_RL_LOCAL_DIR=' . escapeshellarg($base) . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' 2>/dev/null');
$f = $file();
$ok(trim((string) $out) === '100', "F4a: a failed creation answers from the per-process counter, not 'allowed' (got " . trim((string) $out) . ')');
$ok($f === '' || filesize($f) === 0, 'F4b: the half-written file is cut back to nothing (no zero-header file that disables the limiter)');
$r = []; for ($i = 0; $i < 3; $i++) { $r[] = rivetRateLimitLocal('full:k', 1, 600, false, $A)['allowed'] ? 1 : 0; }
$ok(implode('', $r) === '100' && filesize($file()) === RIVET_RL_LOCAL_SIZE, 'F4c: with space again the store initialises and counts across calls');

// F5: a lock that stays taken for the whole bounded wait: a per-process counter answers (it used to be 'allowed' for everything)
$hold = proc_open([PHP_BINARY, '-r', '$h=fopen(' . var_export($file(), true) . ',"c+"); flock($h, LOCK_EX); echo "x"; sleep(4);'], [1 => ['pipe', 'w']], $pipes);
fread($pipes[1], 1);
$t0 = microtime(true);
$a = rivetRateLimitLocal('lock:k', 1, 600, false, $A); $b = rivetRateLimitLocal('lock:k', 1, 600, false, $A);
$ok($a['allowed'] && !$b['allowed'], 'F5: with the lock held the second hit is refused by the per-process counter (' . json_encode([$a['allowed'], $b['allowed']]) . ')');
proc_terminate($hold); proc_close($hold);
$wipe();
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
