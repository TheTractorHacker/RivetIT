<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane C: release notes and docs say what the code does (the round-13 review found sentences the PoCs contradict). Source-level, no database.
 *  D1 the web per-account password budget counts web rows only (60 + 25 API), D2 ticket history row on every department move, D3 per-source slices share only by a 1-in-128 collision,
 *  D4 the recognition prune runs every cron run and ignores log retention (documented), D5 mobile/employee sign-in fail closed with Redis down is documented, D6 /64 help text on both key dialogs. */
$root = dirname(__DIR__);
$fail = 0; $ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$cl = (string) file_get_contents($root . '/CHANGELOG.md');
$u = (int) strpos($cl, '## [Unreleased]'); $nx = strpos($cl, "\n## [", $u + 10);
$head = substr($cl, $u, $nx === false ? 80000 : $nx - $u);   // the Unreleased section only
$redis = (string) file_get_contents($root . '/docs/REDIS.md');
$guards = (string) file_get_contents($root . '/includes/redis_guards.php');
$ticket = (string) file_get_contents($root . '/agent/post/ticket.php');
$cron = (string) file_get_contents($root . '/cron/cron.php');

$ok(!str_contains($head, 'web password budget now also counts mobile-API failure rows') && str_contains($head, '60 failed web passwords plus 25 failed mobile-API passwords'), 'D1a: the budgets note no longer says the web budget counts API rows');
$ok(str_contains($guards, "\$kind === 'mfa' ? \"log_type IN ('Login','API Login')\" : \"log_type = 'Login'\""), 'D1b: the code agrees: password = web rows only, second factor = both');
$ok(!str_contains($head, 'only when the move changed approvals or watchers') && str_contains($head, 'Every department move writes one short `ticket_history` row'), 'D2a: the history sentence is the corrected one');
$ok(str_contains($ticket, 'every department move leaves a history row'), 'D2b: the code still writes a row on every department move');
$ok(!str_contains($head, 'never shared between sources') && str_contains($head, '1-in-128 hash collision') && !str_contains($redis, "sources never touch each other's") && str_contains($redis, '1-in-128'), 'D3: CHANGELOG and REDIS.md describe the slice collision');
$ok(!str_contains($head, 'The daily cron deletes recognition rows') && str_contains($head, 'ignores the log-retention setting') && str_contains($redis, 'login_recognition') && str_contains($redis, '31 days') && str_contains($redis, 'whatever the log-retention setting is'), 'D4a: login_recognition retention is documented (CHANGELOG, REDIS.md)');
$ok(str_contains((string) file_get_contents($root . '/docs/ISO27001-COMPLIANCE.md'), 'login_recognition') && preg_match('/DELETE FROM login_recognition/', $cron) === 1, 'D4b: the compliance doc lists it and the prune exists in cron.php');
$ok(str_contains($redis, '/api/v1/portal_auth') && str_contains($redis, 'fail closed') && str_contains($head, 'refused with 429 while Redis is down'), 'D5: the mobile/employee sign-in fail-closed posture is documented');
foreach (['add', 'edit'] as $m) {
    $ok(str_contains((string) file_get_contents($root . "/admin/modals/api/api_key_$m.php"), 'throttled and locked out per /64'), "D6: the $m key dialog explains the /64 throttle");
}
$ok(str_contains((string) file_get_contents($root . '/docs/FINDINGS-DECISIONS.md'), '## 15. Accepted limitations') && str_contains((string) file_get_contents($root . '/docs/API.md'), 'throttled and locked out per /64'), 'D7: decision 15 and the API doc note exist');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
