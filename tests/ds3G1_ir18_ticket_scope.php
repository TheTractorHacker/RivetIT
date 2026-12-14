<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IR18: tickets - additional assets, project and the change-department contact are department-scoped (scratch DB). Real helpers. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
$mysqli = $db = dsF_db();
dsF_load_function($root . '/functions.php', 'ticketReferenceOutsideClient');
foreach (['assets', 'contacts', 'projects', 'locations', 'vendors', 'department_sites'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO assets SET asset_id = 1, asset_client_id = 1");
$db->query("INSERT INTO assets SET asset_id = 2, asset_client_id = 1");
$db->query("INSERT INTO assets SET asset_id = 9, asset_client_id = 2");
$db->query("INSERT INTO contacts SET contact_id = 1, contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 9, contact_client_id = 2");
$db->query("INSERT INTO projects SET project_id = 1, project_client_id = 1");
$db->query("INSERT INTO projects SET project_id = 9, project_client_id = 2");
$extra = fn (array $a) => array_map('intval', $a);
dsF_ok(ticketReferenceOutsideClient(1, 1, 1, 0, 0, $extra(['2'])) === null, 'own additional assets pass');
dsF_ok(ticketReferenceOutsideClient(1, 1, 1, 0, 0, $extra(['2', '9'])) === 'asset', 'a foreign additional asset id is refused (edit_ticket/add_ticket now pass them)');
dsF_ok(ticketReferenceOutsideClient(1, 1, 1, 0, 0, $extra(['abc', '9'])) === 'asset', 'tampered additional_assets values still caught');
dsF_ok(ticketProjectOutsideClient($db, 1, 9) && !ticketProjectOutsideClient($db, 1, 1), 'foreign project refused, own project ok');
// change_client_ticket: new client 1 with a department 2 contact
dsF_ok(ticketReferenceOutsideClient(1, 9) === 'contact' && ticketReferenceOutsideClient(1, 1) === null && ticketReferenceOutsideClient(1, 0) === null, 'change-department: foreign contact refused, own contact and none ok');
$t = (string) file_get_contents($root . '/agent/post/ticket.php');
dsF_ok(substr_count($t, "array_map('intval', (array) (\$_POST['additional_assets'] ?? []))") >= 3, 'add_ticket, edit_ticket and bulk asset create pass the additional assets to the check');
dsF_ok(preg_match("/isset\(\\\$_POST\['change_client_ticket'\]\).*?ticketReferenceOutsideClient\(\\\$client_id, \\\$contact_id\).*?UPDATE tickets SET ticket_client_id/s", $t) === 1, 'change_client_ticket checks the contact before the UPDATE');
dsF_ok(preg_match('/isset\(\$_POST\[.bulk_add_asset_ticket.\]\).*?ticketProjectOutsideClient\(\$mysqli, \$client_id, \$project_id\).*?INSERT INTO tickets/s', $t) === 1, 'bulk_add_asset_ticket checks the project before the INSERT');
dsF_ok(preg_match('/\$project_name = \'\';.*?ticketProjectOutsideClient.*?getFieldById\(.projects., \$project_id, .project_name.\)/s', $t) === 1, 'bulk_add_ticket_project reads the project name only after the check');
foreach (['assets', 'contacts', 'projects'] as $t2) { $db->query("DELETE FROM $t2"); }
dsF_done();
