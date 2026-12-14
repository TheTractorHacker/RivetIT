<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-TENANT-1 / IT-TENANT-2: rack archive and rack-unit edit/add honour department scope (scratch DB, real enforceClientAccess). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['racks', 'rack_units', 'assets', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO racks SET rack_id = 10, rack_name = 'A-rack', rack_client_id = 1");
$db->query("INSERT INTO racks SET rack_id = 20, rack_name = 'B-rack', rack_client_id = 2");
$db->query("INSERT INTO rack_units SET unit_id = 1, unit_device = 'a-dev', unit_rack_id = 10, unit_start_number = 1, unit_end_number = 2");
$db->query("INSERT INTO rack_units SET unit_id = 2, unit_device = 'b-dev', unit_rack_id = 20, unit_start_number = 1, unit_end_number = 2");
$db->query("INSERT INTO assets SET asset_id = 100, asset_name = 'a-asset', asset_client_id = 1");
$db->query("INSERT INTO assets SET asset_id = 200, asset_name = 'b-asset', asset_client_id = 2");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$h = 'agent/post/rack.php';
$q = fn(string $sql) => $db->query($sql)->fetch_row()[0];

// TENANT-1
$r = rtB_run($h, ['archive_rack' => 20, 'csrf_token' => 'x'], [], 5);
dsF_ok($r['outcome'] === 'denied' && $q("SELECT rack_archived_at FROM racks WHERE rack_id = 20") === null, 'T1: restricted user cannot archive another department rack');
$r = rtB_run($h, ['archive_rack' => 10, 'csrf_token' => 'x'], [], 5);
dsF_ok($q("SELECT rack_archived_at IS NOT NULL FROM racks WHERE rack_id = 10") == 1, 'T1: own-department rack still archives');
$r = rtB_run($h, ['archive_rack' => 999, 'csrf_token' => 'x'], [], 5);
dsF_ok(($r['flashes'][0][1] ?? '') === 'Rack not found.', 'T1: missing rack is an error, not a global rack');

// TENANT-2
$base = ['csrf_token' => 'x', 'name' => 'pwned', 'unit_start' => 5, 'unit_end' => 6, 'asset' => 0];
$r = rtB_run($h, [], ['edit_rack_unit' => 1, 'unit_id' => 2, 'rack_id' => 10] + $base, 5);
dsF_ok($r['outcome'] === 'denied' && $q("SELECT unit_device FROM rack_units WHERE unit_id = 2") === 'b-dev', 'T2: own rack_id + foreign unit_id does not overwrite the foreign unit');
$r = rtB_run($h, [], ['edit_rack_unit' => 1, 'unit_id' => 2, 'rack_id' => 99999] + $base, 5);
dsF_ok($r['outcome'] === 'denied' && $q("SELECT unit_device FROM rack_units WHERE unit_id = 2") === 'b-dev', 'T2: nonexistent rack_id does not skip the check');
$r = rtB_run($h, [], ['edit_rack_unit' => 1, 'unit_id' => 1, 'rack_id' => 20] + $base, 5);
dsF_ok($q("SELECT unit_device FROM rack_units WHERE unit_id = 1") === 'pwned', 'T2: own unit edits (rack comes from the unit row)');
$r = rtB_run($h, [], ['edit_rack_unit' => 1, 'unit_id' => 1, 'asset' => 200] + array_diff_key($base, ['asset' => 1]) + ['name' => 'x2'], 5);
dsF_ok($q("SELECT unit_device FROM rack_units WHERE unit_id = 1") === 'pwned' && ($r['flashes'][0][0] ?? '') === 'error', 'T2: edit rejects an asset from another department');
$r = rtB_run($h, [], ['add_rack_unit' => 1, 'rack_id' => 10, 'name' => 'n', 'unit_start' => 20, 'unit_end' => 21, 'asset' => 200, 'csrf_token' => 'x'], 5);
dsF_ok((int) $q("SELECT COUNT(*) FROM rack_units WHERE unit_rack_id = 10 AND unit_start_number = 20") === 0, 'T2: add rejects an asset from another department');
$r = rtB_run($h, [], ['add_rack_unit' => 1, 'rack_id' => 10, 'name' => 'n', 'unit_start' => 20, 'unit_end' => 21, 'asset' => 100, 'csrf_token' => 'x'], 5);
dsF_ok((int) $q("SELECT COUNT(*) FROM rack_units WHERE unit_rack_id = 10 AND unit_start_number = 20") === 1, 'T2: add accepts an own-department asset');
$r = rtB_run($h, [], ['edit_rack_unit' => 1, 'unit_id' => 1, 'rack_id' => 10, 'name' => 'ov', 'unit_start' => 20, 'unit_end' => 20, 'asset' => 0, 'csrf_token' => 'x'], 5);
dsF_ok($q("SELECT unit_device FROM rack_units WHERE unit_id = 1") === 'pwned', 'T2: edit enforces the overlap rule');
foreach (['racks', 'rack_units', 'assets', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
