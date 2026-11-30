<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT17 lane C: docs and release notes say what the code does (round-16 review findings). Source-level, no database. Each documentation claim that depends on a number or a rule is
 * pinned to the constant or statement in the code, so a later change of the code or of the text fails here.
 *  D1 REDIS.md: Comet flood + known sender, reset cap 3/15, MCP 20/60/4000 nothing deleted when full, OIDC 600/5000 heaviest-first (young rows kept), notice install-wide; no "keep guessing" / "long and random" / "per web host"
 *  D2 decision 16: the DEFINER bullet says REFUSED; RECOVERY_RUNBOOK says it and documents exits 4/5/6 + the timeout variable; decision 17 exists
 *  D3 CHANGELOG: rollback and upgrade notes, round-17 bullet, the round-14 numbers annotated, the recognition sentence */
$root = dirname(__DIR__);
$fail = 0; $ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$f = fn(string $p): string => (string) file_get_contents($root . '/' . $p);
$redis = $f('docs/REDIS.md'); $dec = $f('docs/FINDINGS-DECISIONS.md'); $run = $f('docs/RECOVERY_RUNBOOK.md'); $cl = $f('CHANGELOG.md');
$u = (int) strpos($cl, '## [Unreleased]'); $nx = strpos($cl, "\n## [", $u + 10); $head = substr($cl, $u, $nx === false ? 400000 : $nx - $u);

// code facts the text relies on
$mcp = $f('src/Mcp/OAuth/OAuthHttp.php'); $auth = $f('oidc/authorize.php'); $reset = $f('client/login_reset.php'); $comet = $f('comet_webhook.php');
$ok(str_contains($mcp, 'GUESS_BUCKET_MAX = 20;') && str_contains($mcp, 'GUESS_BUCKET_ANY_MAX = 60;') && str_contains($mcp, 'GUESS_ALL_ROWS = 4000;') && str_contains($mcp, 'GUESS_BUCKET_ROWS = 70;'), 'F1: the MCP constants are 20 / 60 / 4000 / 70');
$ok(!str_contains($mcp, "DELETE FROM logs WHERE log_type = 'MCP OAuth'") && str_contains($mcp, 'NOTHING is deleted to make room'), 'F2: IT-RT17: the MCP cap deletes nothing when full (a bucket without rows is not counted)');
$ok(str_contains($auth, '$mine >= 600') && str_contains($auth, '$liveRows > 5000') && str_contains($auth, '$liveRows - 4500') && str_contains($auth, 'HAVING COUNT(*) > 5 ') && str_contains($auth, 'INTERVAL 120 SECOND'), 'F3: oidc/authorize.php: 600 per bucket, 5000 install-wide, trim to 4500, heavy buckets first, never below 5 per bucket, rows under 2 minutes kept');
$ok(preg_match('/portal_reset:acct:.{0,120}3, 900/s', $reset) === 1, 'F4: the portal reset is 3 per account per 900 s');
$ok(!str_contains($comet, 'comet_flood') || str_contains($comet, '>= 3000'), 'F5: the Comet flood threshold is 3000 (or the flood rule was replaced: update docs/REDIS.md)');
// REDIS.md
foreach (['once that budget is spent a source can keep guessing', 'The secret itself is long and random', '(per web host)', 'one reset mail per account per 2 minutes'] as $old) {
    $ok(!str_contains($redis, $old), "D1 stale phrase gone: $old");
}
foreach (['**known sender**', '**flood**', '3 reset mails per account per 15 minutes', '20 per (address bucket, client id)', '60 per address bucket across made-up client ids', '4000 install-wide', 'NOTHING is deleted to make room', '600 live pending requests', 'HEAVIEST buckets', 'install-wide (the dedupe is a database query', 'not checked for strength'] as $new) {
    $ok(str_contains($redis, $new), "D1 REDIS.md states: $new");
}
// decisions and runbook
$ok(!str_contains($dec, 'which strip DEFINER clauses') && str_contains($dec, 'REFUSES (it does not strip)') && str_contains($dec, 'RIVETIT_RESTORE_ALLOW_PRIVILEGED=1'), 'D2a: decision 16 says a foreign DEFINER is refused and how to override');
$ok(str_contains($dec, '## 17. Accepted and deferred after red-team round 16'), 'D2b: decision 17 exists');
$ok(str_contains($run, 'A foreign DEFINER is refused, not stripped') && str_contains($run, 'RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT') && str_contains($run, 'exit codes') && str_contains($run, '6 (the dump check did NOT complete'), 'D2c: the runbook documents the foreign DEFINER, exits 4/5/6 and the timeout variable');
$bk = $f('deploy/backup.sh');
$ok(str_contains($bk, 'RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT:-1800') && str_contains($bk, '6 the dump check did not complete'), 'F6: backup.sh really has the 1800 s default and exit 6 the runbook names');
$flt = $f('deploy/lib/sql_dump_filter.php');
$ok(str_contains($flt, 'a DEFINER that is another account is refused up front'), 'F7: the dump filter refuses (not strips) a foreign DEFINER');
$ok(!str_contains($flt . $f('deploy/lib/common.sh') . $f('deploy/restore.sh'), 'strip DEFINER'), 'F8: nothing in the restore tools strips DEFINER (if this fails, correct decision 16 and the runbook)');
// CHANGELOG
$ok(str_contains($head, 'Rolling back: the migration is additive') && str_contains($head, 'Prefer rolling FORWARD') && str_contains($head, 'cannot be answered from the link that was already e-mailed'), 'D3a: the 2.6.239 rollback and the pre-update approvals upgrade note are in the changelog');
$ok(str_contains($head, 'IT-RT16: now 20 per address bucket AND client id') && str_contains($head, 'anonymous crash reports read the newest 20,000 log rows (IT-RT16: a time window instead'), 'D3b: the IT-RT14 numbers that round 16 changed are annotated');
$ok(str_contains($head, '**Sign-off recipients, closing a ticket, test and backup tooling (IT-RT17).**') && str_contains($head, 'rivetit_publish') && str_contains($head, 'withdraws its pending client approvals') && str_contains($head, 'Code before database'), 'D3c: the round-17 contract note exists (sign-off, close, code-before-database, publish -T)');
$ok(str_contains($head, 'is not carried over: it is forgotten at the update and re-learned'), 'D3d: the recognition-table note says Redis-only recognition is not carried over');
$ok(!str_contains($head, 'old pending approvals keep working.') && !str_contains($head, 'they keep working under the strictest existing rule'), 'D3e: the unqualified "old pending approvals keep working" claims are gone');
$ok(str_contains($head, 'nor in the asset picker') && str_contains($head, 'the same asset twice in one batch is refused'), 'D3f: the kiosk claim names the asset picker and the single transaction');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
