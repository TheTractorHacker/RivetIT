<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * Security > Apps to update reads computer names itself (Core's fleet routes have no device list). A one-department person must never see another department's computer.
 * Database checks need RIVETIT_TEST_DB=1 and a scratch database; they use temporary tables, so nothing in that database is touched.
 */
$root = dirname(__DIR__);
$fail = 0;
$ok = static function (bool $c, string $what) use (&$fail): void { echo ($c ? '  ok   ' : '  FAIL ') . $what . "\n"; $fail += $c ? 0 : 1; };

$src = (string) file_get_contents("$root/includes/security_apps.php");
$ok(str_contains($src, '$clientId > 0 ? [$clientId] : ($visible === null ? null : array_keys($clients))'), 'no department limit only when Core says the user has none');
$ok(str_contains((string) file_get_contents("$root/agent/security_apps.php"), 'rivetSecAppsPage($ctx, $sel[\'clients\'], $sel[\'id\'])'), 'those departments are the user\'s own (rivetSecClient)');

// group counts across departments (Managed agents): Core's list from one department is only that department's
if (!preg_match('/^function rivetSecGroupCounts\(.*?^}/ms', (string) file_get_contents("$root/includes/security_ui.php"), $g)) { echo "  FAIL function rivetSecGroupCounts not found\n"; exit(1); }
eval($g[0]);
$agents = [['groups' => ['default', 'linux']], ['groups' => ['default']], ['groups' => ['default', 'web']]];
$ok(rivetSecGroupCounts([['name' => 'default', 'agent_count' => 1], ['name' => 'empty', 'agent_count' => 0]], $agents)
    === [['name' => 'default', 'agent_count' => 3], ['name' => 'empty', 'agent_count' => 0], ['name' => 'linux', 'agent_count' => 1], ['name' => 'web', 'agent_count' => 1]], 'group counts cover every department listed');

if (getenv('RIVETIT_TEST_DB') !== '1') {
    echo "  skip database checks (set RIVETIT_TEST_DB=1 and a scratch database)\n";
    exit($fail === 0 ? 0 : 1);
}
$name = (string) getenv('RIVETIT_TEST_DB_NAME');
if (!str_contains($name, 'scratch') && !str_starts_with($name, 'scr_')) { fwrite(STDERR, "Refusing: the test database name must be a scratch one.\n"); exit(2); }
$db = mysqli_connect('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $name);
foreach (['rivetSecAppsKey', 'rivetSecAppsComputers', 'rivetSecAppsRows'] as $fn) {
    if (!preg_match('/^function ' . $fn . '\\(.*?^}/ms', $src, $m)) { echo "  FAIL function $fn not found\n"; exit(1); }
    eval($m[0]);
}

mysqli_query($db, 'CREATE TEMPORARY TABLE endpoint_agent_devices (device_id INT, client_id INT, hostname VARCHAR(50), asset_id INT, revoked_at DATETIME NULL, retired_at DATETIME NULL, last_checkin_at DATETIME NULL)');
mysqli_query($db, 'CREATE TEMPORARY TABLE rmm_patch_available (device_id INT, update_id VARCHAR(120), status VARCHAR(12), current_version VARCHAR(80)) COLLATE utf8mb4_general_ci');
mysqli_query($db, 'CREATE TEMPORARY TABLE rmm_vuln_finding (device_id INT, software_name VARCHAR(200), status VARCHAR(10), installed_version VARCHAR(100)) COLLATE utf8mb4_general_ci');
mysqli_query($db, "INSERT INTO endpoint_agent_devices (device_id, client_id, hostname, asset_id, revoked_at, retired_at) VALUES (1, 10, 'MINE-1', 0, NULL, NULL), (2, 20, 'THEIRS-2', 0, NULL, NULL), (3, 10, 'MINE-RETIRED', 0, NULL, NOW()), (4, 0, 'NODEPT-4', 0, NULL, NULL), (5, 10, 'MINE-5', 0, NULL, NULL)");
mysqli_query($db, "INSERT INTO rmm_patch_available VALUES (1, 'u1', 'available', '1'), (2, 'u1', 'available', '1'), (3, 'u1', 'available', '1'), (2, 'u2', 'available', '1'), (3, 'u3', 'available', '1'), (4, 'u1', 'available', '1')");
mysqli_query($db, "INSERT INTO rmm_vuln_finding VALUES (1, 'App', 'open', '1'), (2, 'App', 'open', '1'), (5, 'app ', 'open', '1')");
$item = static fn (string $source, string $key, int $computers = 9): array => ['source' => $source, 'key' => $key, 'name' => $key, 'computers' => $computers, 'rank' => 1, 'exploited' => false];
$items = [$item('updates', 'u1'), $item('updates', 'u2'), $item('updates', 'u3'), $item('vulns', 'App')];
$hosts = static function (array $r): array { $h = []; foreach ($r['by'] as $list) { foreach ($list as $d) { $h[$d['hostname']] = true; } } ksort($h); return array_keys($h); };

$one = rivetSecAppsComputers($db, $items, [10]);
$ok($hosts($one) === ['MINE-1', 'MINE-5'], 'one department: only its own, live computers (' . implode(',', $hosts($one)) . ')');
$ok(rivetSecAppsComputers($db, $items, []) === ['by' => [], 'cut' => []], 'no department, nothing');
$ok(in_array('NODEPT-4', $hosts(rivetSecAppsComputers($db, $items, null)), true), 'without a department limit, computers without a department are listed');
$ok(rivetSecAppsComputers($db, [$item('updates', "x' OR '1'='1")], [10])['by'] === [], 'a key from a computer is quoted');

$rows = rivetSecAppsRows($items, $one);
$ok(array_column($rows, 'key') === ['App', 'u1'], 'rows with no listed computer are dropped (another department\'s, a retired one\'s)');
$ok(array_column($rows, 'computers') === [2, 1] && count($rows[0]['_computers']) === 2, 'the number is the list: case and a trailing space are one app');
$ok(count(rivetSecAppsRows([$item('vulns', 'App'), $item('vulns', 'APP ')], $one)) === 1, 'two spellings from Core are one row');

$cut = rivetSecAppsComputers($db, [$item('vulns', 'App')], [10], 1);
$ok(($cut['cut']['vulns'] ?? false) === true && rivetSecAppsRows([$item('vulns', 'App')], $cut)[0]['atleast'] === true, 'a cut list says "at least"');

exit($fail === 0 ? 0 : 1);
