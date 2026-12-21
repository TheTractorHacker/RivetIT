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
$was = static fn (array $ids) => rivetReleaseSnapshot(array_values(array_filter($all, static fn (array $x): bool => in_array($x['release_id'], $ids, true))));
$mixed = $was([1, 2]);
$pilot = $was([3, 4]);
$none = ['changes' => [], 'stale' => []];
$ok(rivetReleaseChanges($all, [['was' => $mixed, 'pct' => '100', 'active' => ''], ['was' => $pilot, 'pct' => '10', 'active' => '1']]) === $none, 'saving an untouched table changes nothing, mixed rows included');
$ok(rivetReleaseChanges($all, [['was' => $pilot, 'pct' => '100', 'active' => '1']])['changes'] === [3 => ['pct' => 100, 'active' => true], 4 => ['pct' => 100, 'active' => true]], 'one percent sets every build of the row');
$ok(rivetReleaseChanges($all, [['was' => $mixed, 'pct' => '100', 'active' => '0']])['changes'] === [2 => ['pct' => 100, 'active' => false]], 'only the build that differs is written');
$stopped = [$all[0], $all[1], $r(3, '0.9.8', 'pilot', 10, false), $r(4, '0.9.8', 'pilot', 10, false)];
$ok(rivetReleaseChanges($stopped, [['was' => $pilot, 'pct' => '10', 'active' => '1']]) === $none, 'an untouched table never restarts a rollout stopped after the page loaded');
$ok(rivetReleaseChanges($stopped, [['was' => $pilot, 'pct' => '50', 'active' => '1']]) === ['changes' => [], 'stale' => ['0.9.8 pilot']], 'a changed row that changed in the database is not saved, and is named');
$twice = [$r(10, '1.0.0', 'stable', 100, false) + ['os' => 'windows', 'arch' => 'amd64'], $r(11, '1.0.0', 'stable', 100, false) + ['os' => 'windows', 'arch' => 'amd64'], $r(12, '1.0.0', 'stable', 100, false) + ['os' => 'linux', 'arch' => 'amd64']];
$ok(array_keys(rivetReleaseChanges($twice, [['was' => rivetReleaseSnapshot($twice), 'pct' => '100', 'active' => '1']])['changes']) === [11, 12], 'turning a row on starts only the newest release of each system and architecture');
$ok(rivetReleaseChanges($all, ['x', ['was' => '99:1:1', 'pct' => '5', 'active' => '1'], ['was' => 'junk', 'pct' => '5']])['changes'] === [], 'unknown ids and bad values are ignored');
exit($fail ? 1 : 0);
