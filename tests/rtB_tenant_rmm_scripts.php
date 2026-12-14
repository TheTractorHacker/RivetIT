<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-TENANT-5: the legacy RMM Scripts page and the RMM dashboard scope script runs / devices by department (scratch DB).
 * Runs the page's real query blocks (extracted from agent/rmm_scripts.php) with the scope variables inc_all.php would set. */
require __DIR__ . '/dsF_lib.php';
$db = dsF_db(); $mysqli = $db;
foreach (['rmm_script_runs', 'rmm_scripts', 'assets', 'asset_rmm_links'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO rmm_scripts SET id = 1, name = 's1', category = 'Maintenance'");
$db->query("INSERT INTO assets SET asset_id = 100, asset_name = 'a1', asset_client_id = 1");
$db->query("INSERT INTO assets SET asset_id = 200, asset_name = 'b1', asset_client_id = 2");
foreach ([[1, 100, 'own-output'], [2, 200, 'SECRET-foreign-output']] as [$id, $asset, $out]) {
    $db->query("INSERT INTO rmm_script_runs SET id = $id, script_id = 1, asset_id = $asset, status = 'completed', output = '$out', started_at = NOW()");
}
$db->query("INSERT INTO asset_rmm_links SET id = 1, asset_id = 100, hostname = 'h-a', rmm_status = 'online', tactical_agent_id = 'x1'");
$db->query("INSERT INTO asset_rmm_links SET id = 2, asset_id = 200, hostname = 'h-b', rmm_status = 'online', tactical_agent_id = 'x2'");
// IT-RT4: rmm_bootstrap.php resolves classes from the Composer autoloader (EndpointTenancy); a worktree's own vendor/ can be incomplete
$vendorDir = rivetitTestUsableVendor(dirname(__DIR__));
if ($vendorDir === '') { echo "SKIP  no usable vendor/ (set RIVETIT_TEST_VENDOR)\n"; exit(77); }   // IT-RT9: 77 = SKIPPED, not passed
require_once $vendorDir . '/autoload.php';
// the shared vendor/ may map ITFlow\ to ANOTHER checkout's src/: this checkout's own classes go first
spl_autoload_register(static function (string $c): void {
    $f = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($c, 7)) . '.php';
    if (str_starts_with($c, 'ITFlow\\') && is_file($f)) { require_once $f; }
}, true, true);
$session_user_id = 0;   // the eval'd page code reads it
require_once dirname(__DIR__) . '/includes/rmm_bootstrap.php';
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/rmm_scripts.php');
$grab = function (string $from, string $to) use ($src): string { $a = strpos($src, $from); $b = strpos($src, $to, $a); if ($a === false || $b === false) { throw new RuntimeException("marker $from"); } return substr($src, $a, $b - $a); };
$scope_code = str_contains($src, '$rmm_scoped =') ? $grab('$rmm_scoped =', '$scripts_where') : '$rmm_scoped = false; $rmm_run_scope = \'\';';   // the unfixed page has no scope variables
$picker_code = $grab('$sql_online_assets =', '// Recent runs');
$runs_code = $grab('$sql_runs =', '?>');
$scripts_code = $grab('$sql_scripts =', '// Category counts');
$run = function (string $client_access_string, bool $session_is_admin) use ($db, $scope_code, $picker_code, $runs_code, $scripts_code, $mysqli): array {
    $filter_cat = ''; $scripts_where = '1=1'; $session_user_id = 0;   // IT-RT4: read by the eval'd page code
    eval($scope_code); eval($picker_code); eval($runs_code); eval($scripts_code);
    $runs = []; while ($r = mysqli_fetch_assoc($sql_runs)) { $runs[] = (int) $r['id']; }
    $pick = []; while ($r = mysqli_fetch_assoc($sql_online_assets)) { $pick[] = (int) $r['asset_id']; }
    $sc = mysqli_fetch_assoc($sql_scripts);
    return [$runs, $pick, (int) $sc['run_count']];
};
[$runs, $pick, $cnt] = $run('1', false);
dsF_ok($runs === [1], 'T5: restricted agent: Recent runs lists only own-department runs');
dsF_ok($pick === [100], 'T5: restricted agent: Run-on-device picker lists only own-department devices');
dsF_ok($cnt === 1, 'T5: restricted agent: per-script run counts exclude other departments');
[$runs, $pick, $cnt] = $run('1', true);
dsF_ok(count($runs) === 2 && count($pick) === 2 && $cnt === 2, 'T5: admin still sees everything');
[$runs, $pick, $cnt] = $run('', false);
dsF_ok(count($runs) === 2 && $cnt === 2, 'T5: unrestricted agent (no department rows) still sees everything');
// IT-RT2 (legacy page, global devices): a device with no department (client 0) is visible to a restricted agent, as it already is for running scripts
$db->query("INSERT INTO assets SET asset_id = 300, asset_name = 'global1', asset_client_id = 0");
$db->query("INSERT INTO asset_rmm_links SET id = 3, asset_id = 300, hostname = 'h-g', rmm_status = 'online', tactical_agent_id = 'x3'");
$db->query("INSERT INTO rmm_script_runs SET id = 3, script_id = 1, asset_id = 300, status = 'completed', output = 'global-output', started_at = NOW()");
[$runs, $pick, $cnt] = $run('1', false);
dsF_ok(in_array(300, $pick, true) && in_array(3, $runs, true) && !in_array(200, $pick, true) && !in_array(2, $runs, true), 'T5: restricted agent also sees department-less (client 0) devices and runs, still not another department');
$dash = (string) file_get_contents(dirname(__DIR__) . '/agent/rmm_dashboard.php');
dsF_ok(str_contains($dash, 'FROM rmm_script_runs WHERE started_at > DATE_SUB(NOW(), INTERVAL 24 HOUR) $rmm_asset_scope'), 'T5: dashboard Script Runs 24h count is scoped');
foreach (['rmm_script_runs', 'rmm_scripts', 'assets', 'asset_rmm_links'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
