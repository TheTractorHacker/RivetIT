<?php
/*
 * Security > Apps to update reads computer names itself (Core's fleet routes have no device list). A one-department person must never see another department's computer.
 * Database checks need RIVETIT_TEST_DB=1 and a scratch database; they use temporary tables, so nothing in that database is touched.
 */
$root = dirname(__DIR__);
$fail = 0;
$ok = static function (bool $c, string $what) use (&$fail): void { echo ($c ? '  ok   ' : '  FAIL ') . $what . "\n"; $fail += $c ? 0 : 1; };

$src = (string) file_get_contents("$root/includes/security_apps.php");
$ok(str_contains($src, 'rivetSecAppsComputers($ctx[\'mysqli\'], $data[\'items\'], $clientId > 0 ? [$clientId] : array_keys($clients))'), 'the page asks for names only in the departments it was given');
$ok(str_contains((string) file_get_contents("$root/agent/security_apps.php"), 'rivetSecAppsPage($ctx, $sel[\'clients\'], $sel[\'id\'])'), 'those departments are the user\'s own (rivetSecClient)');

if (getenv('RIVETIT_TEST_DB') !== '1') {
    echo "  skip database checks (set RIVETIT_TEST_DB=1 and a scratch database)\n";
    exit($fail === 0 ? 0 : 1);
}
$name = (string) getenv('RIVETIT_TEST_DB_NAME');
if (!str_contains($name, 'scratch') && !str_starts_with($name, 'scr_')) { fwrite(STDERR, "Refusing: the test database name must be a scratch one.\n"); exit(2); }
$db = mysqli_connect('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $name);
if (!preg_match('/^function rivetSecAppsComputers.*?^}/ms', $src, $m)) { echo "  FAIL function not found\n"; exit(1); }
eval($m[0]);

mysqli_query($db, 'CREATE TEMPORARY TABLE endpoint_agent_devices (device_id INT, client_id INT, hostname VARCHAR(50), asset_id INT, revoked_at DATETIME NULL, retired_at DATETIME NULL)');
mysqli_query($db, 'CREATE TEMPORARY TABLE rmm_patch_available (device_id INT, update_id VARCHAR(120), status VARCHAR(12), current_version VARCHAR(80))');
mysqli_query($db, 'CREATE TEMPORARY TABLE rmm_vuln_finding (device_id INT, software_name VARCHAR(200), status VARCHAR(10), installed_version VARCHAR(100))');
mysqli_query($db, "INSERT INTO endpoint_agent_devices VALUES (1, 10, 'MINE-1', 0, NULL, NULL), (2, 20, 'THEIRS-2', 0, NULL, NULL), (3, 10, 'MINE-RETIRED', 0, NULL, NOW())");
mysqli_query($db, "INSERT INTO rmm_patch_available VALUES (1, 'u1', 'available', '1'), (2, 'u1', 'available', '1'), (3, 'u1', 'available', '1'), (2, 'u2', 'available', '1')");
mysqli_query($db, "INSERT INTO rmm_vuln_finding VALUES (1, 'App', 'open', '1'), (2, 'App', 'open', '1')");
$items = [['source' => 'updates', 'key' => 'u1'], ['source' => 'updates', 'key' => 'u2'], ['source' => 'vulns', 'key' => 'App']];
$hosts = static fn (array $r): array => array_values(array_unique(array_merge([], ...array_values(array_map(static fn (array $d): array => array_column($d, 'hostname'), $r)))));

$one = rivetSecAppsComputers($db, $items, [10]);
$ok($hosts($one) === ['MINE-1'], 'one department: only its own, live computer (' . implode(',', $hosts($one)) . ')');
$ok(!isset($one['updates|u2']), 'an update only another department has shows no computer');
$ok(rivetSecAppsComputers($db, $items, []) === [], 'no department, nothing');
$ok(rivetSecAppsComputers($db, [['source' => 'updates', 'key' => "x' OR '1'='1"]], [10]) === [], 'a key from a computer is quoted');

exit($fail === 0 ? 0 : 1);
