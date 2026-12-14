<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT10 lane A: the anonymous limiters of the portal password reset, the portal SSO start and the MCP OAuth endpoints count in the local slot store when Redis is down.
 * With Redis down (the default for tests) OAuthHttp::allow() must refuse after its limit instead of allowing everything. No DB. */
$root = dirname(__DIR__);
require_once $root . '/includes/redis_guards.php';
require_once $root . '/src/Mcp/OAuth/OAuthHttp.php';
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
if (rivetRedisGuardsOn()) { fwrite(STDERR, "SKIP: Redis is on in this environment; the test needs it down\n"); exit(77); }
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$seq = '';
for ($i = 0; $i < 6; $i++) { $seq .= @\ITFlow\Mcp\OAuth\OAuthHttp::allow('oauth:test10:ip:1', 3, 60) ? '1' : '0'; }
$ok($seq === '111000', "F1: OAuthHttp::allow counts locally with Redis down ($seq; before: all allowed)");
$ok(rivetRateLimitSpent('oauth:test10:ip:1', 3, 60) === true, 'F2: the peek and the spend read the same counter');
foreach (['client/login_reset.php' => ["'portal_reset:ip:' . \$reset_src, 20, 900, false, true, \$reset_src)", "3, 900, false, true, \$reset_src)"], 'client/login_oidc.php' => ["20, 60, false, true)"]] as $f => $needles) {
    $src = (string) file_get_contents("$root/$f");
    foreach ($needles as $n) { $ok(str_contains($src, $n), "F3: $f counts locally (" . substr($n, -22) . ')'); }
}
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
