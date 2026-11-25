<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT9 lane A, Redis half: rivetRateLimitSpent() reads the counter OAuthHttp::allow() / rivetRateLimit() write (same key layout) without counting; the MCP client
 * registration's install-wide budget is looked at before and spent only by a created registration. Private redis-server; skipped loudly without one. */
define('FROM_API', 1);
$root = dirname(__DIR__);
$redis = rivetitTestStartRedis();
if ($redis === null) { echo "SKIP  no redis-server here: the Redis half did not run\n"; exit(77); }   // IT-RT10: 77 = SKIPPED in tests/support/run_tests.sh, not a pass
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
rivetRedisProvider()->client()->flushdb();
echo "== redis up (private port {$redis['port']})\n";
itrtOk(rivetRedisGuardsOn(), 'P0: the Redis guards are on against the private server');
for ($i = 0; $i < 59; $i++) { \ITFlow\Mcp\OAuth\OAuthHttp::allow('oauth:register:all', 60, 3600); }
itrtOk(rivetRateLimitSpent('oauth:register:all', 60, 3600) === false, 'P1: 59 of 60 used: not spent');
for ($i = 0; $i < 20; $i++) { rivetRateLimitSpent('oauth:register:all', 60, 3600); }   // looking does not count
itrtOk(rivetRateLimitSpent('oauth:register:all', 60, 3600) === false, 'P2: any number of peeks leaves the counter alone (a junk request only looks)');
\ITFlow\Mcp\OAuth\OAuthHttp::allow('oauth:register:all', 60, 3600);
itrtOk(rivetRateLimitSpent('oauth:register:all', 60, 3600) === true, 'P3: the 60th created registration spends it');
for ($i = 0; $i < 6; $i++) { rivetRateLimit('r9:peek:rl', 5, 60, false, true); }
itrtOk(rivetRateLimitSpent('r9:peek:rl', 5, 60) === true && rivetRateLimitSpent('r9:peek:other', 5, 60) === false, 'P4: rivetRateLimit() (local-fallback form) and the peek share the key');
$src = (string) file_get_contents($root . '/oauth/register.php');
itrtOk(str_contains($src, "rivetRateLimitSpent('oauth:register:all'") && str_contains($src, "if (\$status === 201)"), 'P5 (static): register.php peeks first and spends only on a 201');
rivetRedisProvider()->client()->flushdb();
itrtDone();
