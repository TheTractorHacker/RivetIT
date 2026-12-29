<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* Apache refuses docs/ and deploy/ like nginx does; the endpoint seed is CLI only and has no default app directory.
 *   php tests/docs_web_access.php */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$ht = (string) file_get_contents("$root/.htaccess");
preg_match_all('/^RedirectMatch 404 (\S+)$/m', $ht, $m);
$denied = static fn (string $path): bool => (bool) array_filter($m[1], static fn ($re) => preg_match('#' . $re . '#', $path));
foreach (['/docs', '/docs/API.md', '/docs/user-guide/tools/seed/60-endpoints.php', '/deploy/update.sh'] as $p) { $ok($denied($p), "denied: $p"); }
foreach (['/index.php', '/api/v1/docs', '/agent/docs.php', '/documents.php'] as $p) { $ok(!$denied($p), "served: $p"); }
$seed = (string) file_get_contents("$root/docs/user-guide/tools/seed/60-endpoints.php");
$ok(str_contains($seed, "PHP_SAPI !== 'cli'") && !str_contains($seed, "'/tmp/"), 'seed: CLI guard, no /tmp default');
exit($fails === 0 ? 0 : 1);
