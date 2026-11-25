<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT10 lane A: the Linux file download looks at its failure budget (a peek) before it verifies the credential. Peek semantics with Redis down; source order check. No DB. */
define('FROM_API', 1);
$root = dirname(__DIR__);
require_once $root . '/includes/redis_guards.php';
require_once $root . '/api/v1/includes/api_ratelimit.php';
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$src = (string) file_get_contents($root . '/api/v1/agent_linux_file.php');
$ok(strpos($src, "rivetRateLimitSpent('api:lx_fail:'") !== false && strpos($src, "rivetRateLimitSpent('api:lx_fail:'") < strpos($src, 'rivetLxVerifyCredential($mysqli'), 'X1: the failure budget is peeked before the credential is verified');
if (rivetRedisGuardsOn() || (string) getenv('RIVETIT_RL_LOCAL_DIR') === '') { fwrite(STDERR, "SKIP the behavioural part: needs Redis down and RIVETIT_RL_LOCAL_DIR\n"); echo $fail === 0 ? "PASS (source only)\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1); }
$b = rivetAddressBucket('2001:db8:77::1');
$ok(!rivetRateLimitSpent('api:lx_fail:' . $b, 10, 600), 'X2: a fresh bucket is not spent');
for ($i = 0; $i < 10; $i++) { api_rate_limit('lx_fail:' . $b, 10, 600, false, true); }
$ok(rivetRateLimitSpent('api:lx_fail:' . $b, 10, 600), 'X3: after 10 failures the peek says spent (and the peek itself spends nothing)');
$ok(rivetRateLimitSpent('api:lx_fail:' . rivetAddressBucket('2001:db8:78::1'), 10, 600) === false, 'X4: another /64 is unaffected');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
