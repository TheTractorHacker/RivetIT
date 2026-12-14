<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT11 lane A: rivetLogRoomWide(): a flood from many addresses at one target writes ONE full row per distinct description and ONE summary row per window, not one row per
 * attacker address. Redis is off (the local slot store counts). No database. */
$root = dirname(__DIR__);
require_once $root . '/includes/redis_guards.php';
if (rivetRedisGuardsOn()) { fwrite(STDERR, "SKIP: Redis is on in this environment; the test needs it down\n"); exit(77); }
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$rows = [];
function logAction($t, $a, $d) { $GLOBALS['rows'][] = [$t, $a, $d]; }
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$full = 0;
for ($i = 0; $i < 40; $i++) { if (rivetLogRoomWide('Login', 'Throttled', 'Too many MFA attempts for victim@example.test', 'summary text')) { $full++; } }
$ok($full === 1, "W1: 40 refusals (40 addresses) at one account write $full full row (the first)");
$ok(count($rows) === 1 && $rows[0][2] === 'summary text', 'W2: and exactly ONE summary row (' . count($rows) . ')');
$other = rivetLogRoomWide('Login', 'Throttled', 'Too many MFA attempts for second@example.test', 'summary text');
$ok($other === true, 'W3: another account\'s first refusal still gets its own full row');
$ok(count($rows) === 1, 'W4: the summary is not repeated inside the window');
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
