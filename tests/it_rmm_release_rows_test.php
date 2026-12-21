<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// One row per version and ring, saved together. php tests/it_rmm_release_rows_test.php
require_once dirname(__DIR__) . '/includes/rmm_release_rows.php';
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail) { echo ($c ? '  ok   ' : '  FAIL ') . "$l\n"; $fail += $c ? 0 : 1; };
$r = static fn (int $id, string $v, string $ring, int $pct, bool $on): array => ['release_id' => $id, 'version' => $v, 'ring' => $ring, 'rollout_pct' => $pct, 'active' => $on];
$all = [$r(1, '0.9.7', 'stable', 100, false), $r(2, '0.9.7', 'stable', 100, true), $r(3, '0.9.8', 'pilot', 10, true), $r(4, '0.9.8', 'pilot', 10, true)];
$g = rivetReleaseGroups($all);
$ok(count($g) === 2 && $g[0]['version'] === '0.9.8' && $g[0]['pct'] === 10 && $g[0]['active'] === 1, 'builds of one version and ring are one row, newest first');
$ok($g[1]['active'] === null && $g[1]['on'] === 1, 'a row whose builds differ says so');
$ok(rivetReleaseChanges($all, [['ids' => '1,2', 'pct' => '100', 'active' => ''], ['ids' => '3,4', 'pct' => '10', 'active' => '1']]) === [], 'saving an untouched table changes nothing, mixed rows included');
$ok(rivetReleaseChanges($all, [['ids' => '3,4', 'pct' => '100', 'active' => '1']]) === [3 => ['pct' => 100, 'active' => true], 4 => ['pct' => 100, 'active' => true]], 'one percent sets every build of the row');
$ok(rivetReleaseChanges($all, [['ids' => '1,2', 'pct' => '', 'active' => '0']]) === [2 => ['pct' => 100, 'active' => false]], 'only the build that differs is written');
$ok(rivetReleaseChanges($all, [['ids' => '99', 'pct' => '5', 'active' => '1'], 'x', ['ids' => '3', 'pct' => '500', 'active' => 'yes']]) === [], 'unknown ids and bad values are ignored');
exit($fail ? 1 : 0);
