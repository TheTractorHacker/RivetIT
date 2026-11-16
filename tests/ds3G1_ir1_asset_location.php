<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IR1: asset location check accepts shared (department_sites) and company-wide locations; a department move clears foreign references (scratch DB). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
$db = dsF_db();
foreach (['locations', 'department_sites', 'networks', 'vendors'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO locations SET location_id = 1, location_client_id = 1");   // own
$db->query("INSERT INTO locations SET location_id = 2, location_client_id = 2");   // other dept
$db->query("INSERT INTO locations SET location_id = 3, location_client_id = 0");   // company-wide, linked to dept 1 via department_sites
$db->query("INSERT INTO department_sites SET client_id = 1, location_id = 3");
$db->query("INSERT INTO locations SET location_id = 4, location_client_id = 0");   // company-wide, linked to nobody
$db->query("INSERT INTO locations SET location_id = 5, location_client_id = 2");   // dept 2 owned but shared with dept 1
$db->query("INSERT INTO department_sites SET client_id = 1, location_id = 5");
$loc = fn (int $c, int $id) => referencesOutsideClient($db, $c, ['location' => ['locations', 'location_id', 'location_client_id', [$id], false]]);
dsF_ok($loc(1, 1) === null, 'own location ok');
dsF_ok($loc(1, 3) === null, 'shared (department_sites) company-wide location ok');
dsF_ok($loc(1, 5) === null, 'other department owned location shared through department_sites ok');
dsF_ok($loc(1, 4) === null, 'company-wide location (0) ok');
dsF_ok($loc(1, 2) === 'location', 'another department private location refused');
dsF_ok($loc(3, 5) === 'location', 'a department the site is not shared with is refused');
$db->query("INSERT INTO networks SET network_id = 1, network_client_id = 1");
$db->query("INSERT INTO vendors SET vendor_id = 1, vendor_client_id = 1");
dsF_ok(assetMoveClearForeign($db, 2, 'locations', 'location_id', 'location_client_id', 1, false) === 0, 'move to dept 2 clears dept 1 location');
dsF_ok(assetMoveClearForeign($db, 2, 'locations', 'location_id', 'location_client_id', 2, false) === 2, 'move keeps a location the new department owns');
dsF_ok(assetMoveClearForeign($db, 2, 'networks', 'network_id', 'network_client_id', 1, false) === 0, 'move clears the old network');
dsF_ok(assetMoveClearForeign($db, 2, 'vendors', 'vendor_id', 'vendor_client_id', 1, true) === 0, 'move clears the old department-owned vendor');
$db->query("INSERT INTO vendors SET vendor_id = 2, vendor_client_id = 0");
dsF_ok(assetMoveClearForeign($db, 2, 'vendors', 'vendor_id', 'vendor_client_id', 2, true) === 2, 'move keeps a global vendor');
dsF_ok(assetMoveClearForeign($db, 2, 'vendors', 'vendor_id', 'vendor_client_id', 0, true) === 0, 'zero stays zero');
foreach (['locations', 'department_sites', 'networks', 'vendors'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
