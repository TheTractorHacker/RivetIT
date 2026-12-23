<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * Security > Apps to update, bulk approve / decline: only rows the server built can be chosen, the handler checks the right and the limit and audits each item,
 * and the review screen's numbers follow the rows Core changes. Database checks need RIVETIT_TEST_DB=1 and a scratch database; they use temporary tables.
 */
$root = dirname(__DIR__);
$fail = 0;
$ok = static function (bool $c, string $what) use (&$fail): void { echo ($c ? '  ok   ' : '  FAIL ') . $what . "\n"; $fail += $c ? 0 : 1; };

$src = (string) file_get_contents("$root/includes/security_apps_bulk.php");
$fn = static function (string $name) use ($src): void {
    if (!preg_match('/^function ' . $name . '\(.*?^}/ms', $src, $m)) { echo "  FAIL function $name not found\n"; exit(1); }
    eval($m[0]);
};
$fn('rivetSecAppsChosen');
$fn('rivetSecAppsPlan');
$fn('rivetSecAppsBadDept');
$ok(!rivetSecAppsBadDept([], 0) && !rivetSecAppsBadDept(['client_id' => '0'], 0) && !rivetSecAppsBadDept(['client_id' => '10'], 10), 'no department, or one of the person\'s');
$ok(rivetSecAppsBadDept(['client_id' => '99'], 0) && rivetSecAppsBadDept(['client_id' => ['10']], 0), 'a department that resolves to "all" is refused');
$ok(str_contains((string) file_get_contents("$root/agent/post/security_apps.php"), 'rivetSecAppsBadDept($_POST, $clientId)'), 'the post refuses it');
$ok(str_contains($src, 'return $clientId > 0 ? [$clientId] : rivetRmmModule($ctx[\'mysqli\'])->authorizer()->visibleClientIds($ctx[\'uid\']);'), 'the review counts Core\'s scope, archived departments included');

$post = (string) file_get_contents("$root/agent/post/security_apps.php");
$ok(str_contains($post, 'rivetRmmAutoPostBegin($mysqli, \'patching\''), 'the post checks CSRF, the module and the switch');
$ok(str_contains($post, "rivetRmmPatPerm(\$mysqli, \$post['uid'])['manage']"), 'and the right to manage patches');
$ok(str_contains($post, 'rivetSecAppsChosen(rivetSecAppsBuild('), 'ids are matched against the rows the server built for this user');
$ok(str_contains($post, 'count($ids) > RIVET_SEC_APPS_BULK_MAX'), 'the selection is limited');
$ok(str_contains($post, "foreach (\$done as \$id) {\n    logAction("), 'one audit entry per item');

$row = static fn (string $key, string $source = 'updates', string $sev = 'high', string $hosts = 'PC-1'): array => ['key' => $key, 'name' => "Update $key", 'ref' => '', 'source' => $source, '_severity' => $sev, '_hosts' => $hosts];
$rows = [$row('a'), $row('b', 'updates', 'low', 'PC-2'), $row('Chrome', 'vulns')];
$keys = static fn (array $r): array => array_column($r, 'key');
$ok($keys(rivetSecAppsChosen($rows, ['a', 'Chrome', 'zz'], false, [])) === ['a'], 'ticked: an unknown id and a vulnerability row are ignored');
$ok($keys(rivetSecAppsChosen($rows, [], true, [])) === ['a', 'b'], 'all that match: every update row');
$ok($keys(rivetSecAppsChosen($rows, ['a'], true, ['severity' => 'low'])) === ['b'], 'all that match follows the filter, not the ticks');
$ok($keys(rivetSecAppsChosen($rows, [], true, ['q' => 'pc-2'])) === ['b'], 'and the search, which finds computer names');
$ok(rivetSecAppsChosen($rows, [], true, ['source' => 'vulns']) === [], 'filtered to vulnerabilities there is nothing to approve');

if (getenv('RIVETIT_TEST_DB') !== '1') {
    echo "  skip database checks (set RIVETIT_TEST_DB=1 and a scratch database)\n";
    exit($fail === 0 ? 0 : 1);
}
$name = (string) getenv('RIVETIT_TEST_DB_NAME');
if (!str_contains($name, 'scratch') && !str_starts_with($name, 'scr_')) { fwrite(STDERR, "Refusing: the test database name must be a scratch one.\n"); exit(2); }
$db = mysqli_connect('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $name);
mysqli_query($db, 'CREATE TEMPORARY TABLE endpoint_agent_devices (device_id INT, client_id INT, revoked_at DATETIME NULL, retired_at DATETIME NULL, device_automation_disabled INT, link_state VARCHAR(10))');
mysqli_query($db, 'CREATE TEMPORARY TABLE rmm_patch_available (device_id INT, client_id INT, update_id VARCHAR(120), status VARCHAR(12), reboot_required INT) COLLATE utf8mb4_general_ci');
mysqli_query($db, 'CREATE TEMPORARY TABLE rmm_device_state (device_id INT, capabilities_json TEXT)');
mysqli_query($db, "INSERT INTO endpoint_agent_devices VALUES (1,10,NULL,NULL,0,'linked'), (2,10,NULL,NULL,1,'linked'), (3,10,NULL,NULL,0,'linked'), (4,20,NULL,NULL,0,'linked'), (5,30,NULL,NULL,0,'linked'), (6,10,NULL,NOW(),0,'linked'), (7,10,NULL,NULL,0,'linked')");
mysqli_query($db, "INSERT INTO rmm_patch_available VALUES (1,10,'u1','available',1), (2,10,'u1','available',0), (3,10,'u1','declined',0), (4,20,'u1','available',0), (5,30,'u1','available',0), (6,10,'u1','available',1), (7,10,'u1','available',0)");
foreach ([1, 2, 3, 4, 5] as $d) { mysqli_query($db, "INSERT INTO rmm_device_state VALUES ($d, '[\"patch:install\"]')"); }
$policy = static fn (array $d): array => ['install_enabled' => (int) $d['device_id'] !== 3, 'window' => ['mode' => (int) $d['device_id'] === 1 ? 'daily' : 'none'], 'two_person' => (int) $d['client_id'] === 20];

$p = rivetSecAppsPlan($db, ['u1'], [10], [], true, true, $policy);
$ok($p['computers'] === 4 && $p['two_person'] === false, 'one department: its live computers only');
$ok([$p['window'], $p['next'], $p['other_rmm'], $p['no_policy'], $p['cannot']] === [1, 0, 1, 1, 1], 'when each would install, or why not');
$ok($p['restart'] === 1 && $p['again'] === 1, 'restarts and earlier declines are counted on live computers');
$p = rivetSecAppsPlan($db, ['u1'], null, [30], true, true, $policy);
$ok($p['computers'] === 6 - 1 && $p['archived'] === 1 && $p['two_person'] === true, 'an archived department is left out and counted');
$ok(rivetSecAppsPlan($db, ['u1'], null, [30], true, false, $policy)['computers'] === 6, 'and counted in when Core would change it');
$ok(rivetSecAppsPlan($db, ['u1'], [], [], true, true, $policy)['computers'] === 0, 'no department, nothing');
$ok(rivetSecAppsPlan($db, ["x' OR '1'='1"], null, [], true, true, $policy)['computers'] === 0, 'an id is quoted');

exit($fail === 0 ? 0 : 1);
