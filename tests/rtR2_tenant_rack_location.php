<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 IT-TENANT-2 sibling: add_rack/edit_rack refuse a location of another department; remove_rack_unit logs the device name (scratch DB). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['racks', 'rack_units', 'locations', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO racks SET rack_id = 10, rack_name = 'A-rack', rack_client_id = 1, rack_location_id = 0");
$db->query("INSERT INTO locations SET location_id = 1, location_name = 'A-site', location_client_id = 1");
$db->query("INSERT INTO locations SET location_id = 2, location_name = 'ZQB-SECRET-SITE', location_client_id = 2");
$db->query("INSERT INTO rack_units SET unit_id = 1, unit_device = 'a-dev', unit_rack_id = 10, unit_start_number = 1, unit_end_number = 2");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$h = 'agent/post/rack.php'; $pre = ['tests/support/rtR2_stub_rack.php'];
$loc = fn(int $id) => (int) $db->query("SELECT rack_location_id FROM racks WHERE rack_id = 10")->fetch_row()[0];
$post = ['csrf_token' => 'x', 'rack_id' => 10, 'name' => 'A-rack', 'description' => '', 'type' => '', 'model' => '', 'depth' => '', 'units' => 42, 'physical_location' => '', 'notes' => '', 'client_id' => 1];
$r = rtB_run($h, [], ['edit_rack' => 1, 'location' => 2] + $post, 5, false, $pre);
dsF_ok($loc(10) === 0, 'edit_rack: a location of another department is refused');
$r = rtB_run($h, [], ['edit_rack' => 1, 'location' => 1] + $post, 5, false, $pre);
dsF_ok($loc(10) === 1, 'edit_rack: an own-department location is accepted');
$r = rtB_run($h, [], ['edit_rack' => 1, 'rack_id' => 99999, 'location' => 1] + $post, 5, false, $pre);
dsF_ok(($r['flashes'][0][1] ?? '') === 'Rack not found.', 'edit_rack: a missing rack is an error');
$n = (int) $db->query("SELECT COUNT(*) FROM racks")->fetch_row()[0];
rtB_run($h, [], ['add_rack' => 1, 'location' => 2, 'name' => 'new'] + $post, 5, false, $pre);
dsF_ok((int) $db->query("SELECT COUNT(*) FROM racks")->fetch_row()[0] === $n, 'add_rack: a location of another department creates nothing');
$r = rtB_run($h, ['remove_rack_unit' => 1, 'csrf_token' => 'x'], [], 5, false, $pre);
dsF_ok(($r['logs'][0][0] ?? '') === 'Rack' && str_contains((string) ($r['flashes'][0][1] ?? ''), 'a-dev'), 'remove_rack_unit: the flash names the removed device');
foreach (['racks', 'rack_units', 'locations', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
