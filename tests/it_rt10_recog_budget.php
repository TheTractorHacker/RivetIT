<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT10 lane A: the recognised-address lookups have no install-wide anonymous budget, and the relief budget is per (address bucket, typed e-mail).
 * Source-level + local-store checks (no database): the DB-backed behaviour is covered by tests/it_rt9_lane_a.php on a scratch DB. */
$root = dirname(__DIR__);
require_once $root . '/includes/redis_guards.php';
$src = (string) file_get_contents($root . '/includes/redis_guards.php');
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$code = preg_replace('~//[^\n]*|/\*.*?\*/~s', '', $src);
$ok(!str_contains((string) $code, "'recog-scan-all'"), 'C1: no install-wide recog-scan-all budget in code');
$ok((bool) preg_match("~rivetRateLimit\\('loginrelief:' \\. rivetAddressBucket\\(\\\$rawIp\\) \\. ':' \\.~", (string) $code), 'C2: the relief budget key includes the typed e-mail');
// the effect on the store: spending the relief budget of one e-mail leaves another e-mail's budget at the same address untouched
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
$ok($base !== '' && is_dir($base), 'C3 precondition: the test bootstrap gave this run a private local-counter folder (IT-RT16: the behavioural check below must never be skipped silently)');
if ($base !== '' && is_dir($base)) {
    $b = rivetAddressBucket('2001:db8:1::5');
    for ($i = 0; $i < 20; $i++) { rivetRateLimitLocal('loginrelief:' . $b . ':' . substr(hash('sha256', 'stranger@example.com'), 0, 24), 20, 600); }
    $stranger = rivetRateLimitLocal('loginrelief:' . $b . ':' . substr(hash('sha256', 'stranger@example.com'), 0, 24), 20, 600);
    $owner = rivetRateLimitLocal('loginrelief:' . $b . ':' . substr(hash('sha256', 'owner@example.com'), 0, 24), 20, 600);
    $ok(!$stranger['allowed'] && $owner['allowed'], 'C3: a spent budget for one e-mail does not spend the owner\'s at the same address');
}
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
