<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT16 lane C: docs and release notes say what the code does (round-15 review findings). Source-level, no database.
 *  T1 REDIS.md: the build host has NO database ceiling; the "each has its own database-counted ceiling" sentence is gone; the 7-day notice dismissal is documented,
 *  T2 the CHANGELOG no longer describes the round-14 OIDC 2,000-row refusal / MCP "20 failed grants" as current, and does not give the build host a database ceiling,
 *  T3 decision 15 lists every password-verify endpoint once and states the constant-key edge limit; allow-listed clients are qualified; decision 16 exists,
 *  T4 RuleEngine::finish() keeps its own docblock, T5 the code facts the docs rely on (oidc eviction mark, OAuth countsAsGuess, 7-day dismissal, build host has no DB ceiling). */
$root = dirname(__DIR__);
$fail = 0; $ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$cl = (string) file_get_contents($root . '/CHANGELOG.md');
$u = (int) strpos($cl, '## [Unreleased]'); $nx = strpos($cl, "\n## [", $u + 10);
$head = substr($cl, $u, $nx === false ? 200000 : $nx - $u);
$redis = (string) file_get_contents($root . '/docs/REDIS.md');
$dec = (string) file_get_contents($root . '/docs/FINDINGS-DECISIONS.md');

$ok(!str_contains($redis, 'the endpoint build host are not part of this per-source file; each has its own database-counted ceiling') && str_contains($redis, 'Endpoint build host**: NO database ceiling'), 'T1a: REDIS.md says the build host has no database ceiling');
$ok(str_contains($redis, 'not raised again for 7 days'), 'T1b: REDIS.md documents the 7-day dismissal');
$ok(str_contains($redis, '`invalid_grant`') && str_contains($redis, 'row-budgeted'), 'T1c: REDIS.md states the uncounted grant guessing and the row-budget limit');
$ok(!str_contains($head, 'refuses new requests beyond 2,000 live pending rows') && !str_contains($head, 'refuses an address bucket after 20 failed grants') && !str_contains($head, '1 day after an administrator dismisses it'), 'T2a: the superseded round-14 statements are gone');
$ok(!str_contains($head, 'the endpoint build-host endpoint get a database-backed ceiling'), 'T2b: the changelog gives the build host no database ceiling');
foreach (['`/api/v1/portal_auth`', '`/api/v1/oauth/token`', '`/oauth/token`', '`/oidc/token`', '`/api/v1/auth`'] as $ep) {
    $ok(substr_count($dec, '*Install-wide token CPU.*') === 1 && str_contains(substr($dec, (int) strpos($dec, '*Install-wide token CPU.*'), 900), $ep), "T3a: decision 15 lists $ep in the single verify-cost bullet");
}
$ok(str_contains($dec, 'when the entry names one address') === false && str_contains($dec, 'names ONE address') && str_contains($dec, '## 16. Deferred and accepted at launch'), 'T3b: allow-listed clients qualified, decision 16 exists');
$ok(str_contains($dec, 'limit_req_zone $server_name') && str_contains($dec, 'deploy/apply-web-routes.sh'), 'T3c: the constant-key edge limit and the validator gap are documented');
$ok(str_contains($dec, 'rivetGuardNow') && str_contains($dec, 'Kiosk name search is install-wide'), 'T3d: decision 16 lists the DST guard window and the kiosk name search');
$re = (string) file_get_contents($root . '/src/Automation/RuleEngine.php');
$ok((bool) preg_match('~Writes the run log[^\n]*\*/\s*private function finish\(~', $re), 'T4: finish() sits directly under its own docblock');
$ok(str_contains((string) file_get_contents($root . '/oidc/authorize.php'), '$liveRows > 5000') && str_contains((string) file_get_contents($root . '/src/Mcp/OAuth/OAuthHttp.php'), "return \$error === 'invalid_client'") && str_contains((string) file_get_contents($root . '/includes/redis_guards.php'), 'INTERVAL 7 DAY'), 'T5a: the code facts match the docs (5000 eviction mark, only invalid_client counts, 7-day dismissal)');
$bh = (string) file_get_contents($root . '/api/v1/build_host.php');
$ok(!str_contains($bh, 'rivetGuardNow') && !preg_match('/FROM\s+logs/i', $bh), 'T5b: build_host.php has no database-counted ceiling (the docs say so)');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
