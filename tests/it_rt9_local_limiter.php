<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT9 lane A: rivetRateLimitLocal (the Redis-down fallback counter) uses ONE fixed-size file, however many keys arrive, and distrusts a squatted folder.
 * No database and no Redis needed. */
$root = dirname(__DIR__);
require_once $root . '/includes/redis_guards.php';
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$files = fn() => array_values(array_filter((array) glob($base . '/rivetit-rl-*/*'), 'is_file'));
foreach ($files() as $f) { @unlink($f); }

$seq = [];
for ($i = 0; $i < 8; $i++) { $seq[] = rivetRateLimitLocal('r9:one', 5, 60)['allowed'] ? 1 : 0; }
$ok(implode('', $seq) === '11111000', 'A1: the counter allows 5 then refuses (' . implode('', $seq) . ')');
// IT-RT14: a key counted to its limit BEFORE the flood must still be refused after it (live counters are never evicted by other keys)
$pre = [rivetRateLimitLocal('r9:two', 2, 60)['allowed'], rivetRateLimitLocal('r9:two', 2, 60)['allowed'], rivetRateLimitLocal('r9:two', 2, 60)['allowed']];
$ok($pre === [true, true, false], 'A1b: r9:two counts to its limit of 2 before the flood');
for ($i = 0; $i < 30000; $i++) { rivetRateLimitLocal('r9:flood:' . $i, 5, 3600); }
$fs = $files();
$ok(count($fs) === 1 && filesize($fs[0]) === RIVET_RL_LOCAL_SIZE, 'A2: 30000 distinct keys leave ONE file of ' . RIVET_RL_LOCAL_SIZE . ' bytes (was one file per key)');
$ok(count(glob($base . '/rivetit-rl-*/*')) === 1, 'A3: no other file in the folder');
// IT-RT13: live counters are never evicted; a key that finds the slice full is simply not counted locally (allowed)
$ok(rivetRateLimitLocal('r9:two', 2, 60)['allowed'] === false, 'A4: IT-RT14: the counter spent before the flood is STILL spent after 30000 other keys (no eviction)');
$fresh = rivetRateLimitLocal('r9:never-seen-' . bin2hex(random_bytes(4)), 2, 60);
$ok($fresh['allowed'] === true && $fresh['retry_after'] === 0, 'A4b: a key that finds the slice full is allowed and not counted (IT-RT13: a full slice fails open)');
$dir = dirname($fs[0]);
$mode = fileperms($dir) & 0777;
$ok($mode === 0700, sprintf('A5: the folder is 0%o (owner only)', $mode));
// a folder that others can write to is not trusted: fail open, and nothing is written
$bad = $base . '/sub'; @mkdir($bad, 0700);
putenv('RIVETIT_RL_LOCAL_DIR=' . $bad);
$d2 = $bad . '/rivetit-rl-' . (function_exists('posix_geteuid') ? posix_geteuid() : 0) . '-' . substr(sha1(dirname($root . '/includes/redis_guards.php')), 0, 12);
@mkdir($d2, 0777); chmod($d2, 0777);
$r = rivetRateLimitLocal('r9:squat', 1, 60); $r2 = rivetRateLimitLocal('r9:squat', 1, 60);
$ok($r['allowed'] && $r2['allowed'] && !is_file($d2 . '/slots5.rl') && !is_file($d2 . '/slots3.rl'), 'A6: a group/other-writable (squatted) folder is not used and nothing is written (IT-RT13: the answer is allowed, the database ceilings apply)');
@rmdir($d2); @rmdir($bad); putenv('RIVETIT_RL_LOCAL_DIR=' . $base);
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
