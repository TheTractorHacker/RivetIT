<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 lane D: the full ticket Edit form no longer makes a ticket unsavable because its CURRENT vendor/location belongs to another department (or is a company-wide one the
 * form did not list): the form offers it as "keep" (name not shown), an id equal to the current link is not judged again, and a CHANGED value is still refused when it is
 * outside the department. Scratch DB; edit_ticket runs in a child process. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'locations', 'vendors', 'user_client_permissions', 'users', 'clients', 'logs', 'department_sites'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r12e.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO vendors SET vendor_id = 20, vendor_name = 'B vendor', vendor_client_id = 2");
$db->query("INSERT INTO vendors SET vendor_id = 21, vendor_name = 'B vendor 2', vendor_client_id = 2");
$db->query("INSERT INTO locations SET location_id = 30, location_name = 'B loc', location_client_id = 2");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_subject = 's', ticket_status = 1, ticket_vendor_id = 20, ticket_location_id = 30");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$run = fn(array $extra) => rtB_run('agent/post/ticket.php', [], array_merge(['edit_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'subject' => 's2', 'priority' => 'High', 'details' => 'dd', 'contact_id' => 0, 'assigned_to' => 0, 'category_id' => 0, 'vendor_ticket_number' => '', 'asset_id' => 0], $extra), 1, true, ['tests/support/rt9_stub_ticket.php']);
$r = $run(['vendor_id' => 'keep', 'location_id' => 'keep']);
dsF_ok((string) $val("SELECT ticket_subject FROM tickets WHERE ticket_id = 1") === 's2' && (int) $val("SELECT ticket_vendor_id FROM tickets WHERE ticket_id = 1") === 20 && (int) $val("SELECT ticket_location_id FROM tickets WHERE ticket_id = 1") === 30, '1: "keep" saves the edit and leaves the foreign vendor and location on the ticket (' . json_encode($r['flashes'] ?? []) . ')');
$r = $run(['vendor_id' => 20, 'location_id' => 30, 'subject' => 's3']);
dsF_ok((string) $val("SELECT ticket_subject FROM tickets WHERE ticket_id = 1") === 's3', '2: the unchanged current ids (an older form) are not judged again (' . json_encode($r['flashes'] ?? []) . ')');
$r = $run(['vendor_id' => 21, 'location_id' => 30, 'subject' => 's4']);
dsF_ok((string) $val("SELECT ticket_subject FROM tickets WHERE ticket_id = 1") === 's3' && (int) $val("SELECT ticket_vendor_id FROM tickets WHERE ticket_id = 1") === 20, '3: CHANGING the vendor to another department\'s is still refused (' . json_encode($r['flashes'] ?? []) . ')');
$r = $run(['vendor_id' => 0, 'location_id' => 0, 'subject' => 's5']);
dsF_ok((int) $val("SELECT ticket_vendor_id FROM tickets WHERE ticket_id = 1") === 0 && (int) $val("SELECT ticket_location_id FROM tickets WHERE ticket_id = 1") === 0, '4: clearing them (None) still works');
$m = (string) file_get_contents(dirname(__DIR__) . '/agent/modals/ticket/ticket_edit.php');
dsF_ok(str_contains($m, 'value="keep">Linked location (another department)') && str_contains($m, 'value="keep">Linked vendor (another department)') && str_contains($m, 'FROM vendors WHERE (" . vendorVisibleSql($client_id)') && str_contains($m, 'location_client_id = 0'), '5: the form offers a foreign current link as "keep" and lists shared central vendors / shared locations');
$db->query("INSERT INTO vendors SET vendor_id = 22, vendor_name = 'central private', vendor_client_id = 0, vendor_shared = 0");
$db->query("INSERT INTO vendors SET vendor_id = 23, vendor_name = 'central shared', vendor_client_id = 0, vendor_shared = 1");
$r = $run(['vendor_id' => 22, 'location_id' => 0, 'subject' => 's6']);
dsF_ok((int) $val("SELECT ticket_vendor_id FROM tickets WHERE ticket_id = 1") === 0 && (string) $val("SELECT ticket_subject FROM tickets WHERE ticket_id = 1") === 's5', '6: an unshared central vendor is refused (' . json_encode($r['flashes'] ?? []) . ')');
$r = $run(['vendor_id' => 23, 'location_id' => 0, 'subject' => 's7']);
dsF_ok((int) $val("SELECT ticket_vendor_id FROM tickets WHERE ticket_id = 1") === 23, '7: a shared central vendor is accepted (' . json_encode($r['flashes'] ?? []) . ')');
dsF_done();
