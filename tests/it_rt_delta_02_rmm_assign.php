<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-2 (IT-DS-2): the PoC (restricted agent Alpha, sync level 1, pulls a Bravo asset into Alpha) is refused; the handler uses the decision.
 * Scratch DB: RIVETIT_TEST_DB_NAME/USER/PASS. The full matrix is tests/dsF_rmm_assign.php. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
$db = dsF_db();
foreach (['assets', 'asset_rmm_links', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO assets SET asset_id = 910, asset_name = 'bravo-pc', asset_client_id = 2");   // Bravo, RMM-linked
$db->query("INSERT INTO asset_rmm_links SET asset_id = 910, integration_id = 1");
$db->query("INSERT INTO assets SET asset_id = 911, asset_name = 'bravo-nonrmm', asset_client_id = 2");  // Bravo, not RMM
$db->query("INSERT INTO user_client_permissions SET user_id = 905, client_id = 1");                      // agent restricted to Alpha (1)
$r = rmmAssignClientDecision($db, 905, false, 1, 910, 1);
dsF_ok(!$r['ok'], 'PoC: Alpha agent cannot move a Bravo RMM asset into Alpha');
dsF_ok(!rmmAssignClientDecision($db, 905, false, 3, 911, 1)['ok'], '... nor a non-RMM Bravo asset, even at sync level 3');
$src = (string) file_get_contents($root . '/agent/post/rmm_sync.php');
dsF_ok(str_contains($src, 'rmmAssignClientDecision(') && str_contains($src, "UPDATE assets SET asset_client_id=\$target_client_id WHERE asset_id=\$asset_id") && strpos($src, 'rmmAssignClientDecision(') < strpos($src, 'UPDATE assets SET asset_client_id'), 'handler consults the decision before the UPDATE');
foreach (['assets', 'asset_rmm_links', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
