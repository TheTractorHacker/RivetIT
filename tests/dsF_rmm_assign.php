<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-2: rmm_sync assign_client decision (scratch DB).
 *   RIVETIT_TEST_DB_NAME=<x_scratch> RIVETIT_TEST_DB_USER=.. RIVETIT_TEST_DB_PASS=.. php tests/dsF_rmm_assign.php */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
$db = dsF_db();
foreach (['assets', 'asset_rmm_links', 'user_client_permissions', 'clients', 'endpoint_agent_devices'] as $t) { $db->query("DELETE FROM $t"); }
// departments 1 (A) and 2 (B); assets: 10 in B (RMM-linked), 11 unassigned (linked), 12 in A (linked), 13 in B but NOT RMM, 14 in B with a built-in agent device
foreach ([10 => 2, 11 => 0, 12 => 1, 13 => 2, 14 => 2] as $id => $c) {
    if (!$db->query("INSERT INTO assets SET asset_id = $id, asset_name = 'a$id', asset_client_id = $c")) { fwrite(STDERR, "seed assets: {$db->error}\n"); exit(2); }
}
foreach ([10, 11, 12] as $id) { if (!$db->query("INSERT INTO asset_rmm_links SET asset_id = $id, integration_id = 1")) { fwrite(STDERR, "seed links: {$db->error}\n"); exit(2); } }
$agent = $db->query("INSERT INTO endpoint_agent_devices SET asset_id = 14, client_id = 2");
if (!$agent) { echo "note: endpoint_agent_devices seed failed ({$db->error}); skipping that case\n"; }
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");   // user 5: restricted to A
// user 6 has no rows (unrestricted)

$d = fn (int $uid, bool $adm, int $lvl, int $asset, int $to) => rmmAssignClientDecision($db, $uid, $adm, $lvl, $asset, $to);
$r = $d(5, false, 1, 10, 1);
dsF_ok(!$r['ok'] && str_contains($r['error'], 'cannot access'), 'restricted agent (dept A) cannot pull dept B asset into A (the reported exploit)');
dsF_ok(!$d(5, false, 3, 10, 1)['ok'], '... even with the highest RMM sync level');
dsF_ok(!$d(5, false, 1, 11, 2)['ok'], 'restricted agent cannot push an unassigned asset into a department they cannot reach');
dsF_ok($d(5, false, 1, 11, 1)['ok'], 'restricted agent may assign an unassigned RMM asset to their own department at level 1');
dsF_ok(!$d(5, false, 1, 12, 1)['ok'] === false, 'same-department re-assign of an own-dept asset is allowed');
dsF_ok(!$d(6, false, 1, 10, 1)['ok'] && str_contains($d(6, false, 1, 10, 1)['error'], 'level 2'), 'unrestricted agent at sync level 1 cannot take over an already-assigned asset');
dsF_ok($d(6, false, 2, 10, 1)['ok'], 'unrestricted agent at sync level 2 can move it (may reach both)');
dsF_ok($d(1, true, 1, 10, 1)['ok'], 'administrator may move it');
dsF_ok(!$d(6, false, 3, 13, 1)['ok'] && str_contains($d(6, false, 3, 13, 1)['error'], 'not managed'), 'a non-RMM asset cannot be moved through this endpoint');
dsF_ok(!$d(6, false, 3, 999, 1)['ok'], 'unknown asset id refused');
if ($agent) { dsF_ok($d(6, false, 2, 14, 1)['ok'], 'built-in agent device asset counts as RMM-managed'); }
$src = (string) file_get_contents($root . '/agent/post/rmm_sync.php');
dsF_ok(str_contains($src, 'rmmAssignClientDecision(') && !preg_match('/enforceClientAccess\(\$target_client_id\);\s*\n\s*\$asset_row/', $src) && str_contains($src, 'rivetRmmAssetMoved('), 'handler uses the decision and moves the device row');
foreach (['assets', 'asset_rmm_links', 'user_client_permissions', 'endpoint_agent_devices'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
