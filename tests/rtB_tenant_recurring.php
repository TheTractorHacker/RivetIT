<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-TENANT-3: bulk recurring-ticket priority honours department scope (scratch DB, real enforceClientAccess). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['recurring_tickets', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO recurring_tickets SET recurring_ticket_id = 1, recurring_ticket_subject = 'own', recurring_ticket_priority = 'Low', recurring_ticket_client_id = 1");
$db->query("INSERT INTO recurring_tickets SET recurring_ticket_id = 2, recurring_ticket_subject = 'foreign', recurring_ticket_priority = 'Low', recurring_ticket_client_id = 2");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$q = fn(string $sql) => $db->query($sql)->fetch_row()[0];
$r = rtB_run('agent/post/recurring_ticket.php', [], ['bulk_edit_recurring_ticket_priority' => 1, 'csrf_token' => 'x', 'bulk_priority' => 'Critical', 'recurring_ticket_ids' => [2]], 5, false, ['tests/support/rtB_stub_customaction.php']);
dsF_ok($r['outcome'] === 'denied' && $q("SELECT recurring_ticket_priority FROM recurring_tickets WHERE recurring_ticket_id = 2") === 'Low', 'T3: foreign-department recurring ticket priority is not changed');
$r = rtB_run('agent/post/recurring_ticket.php', [], ['bulk_edit_recurring_ticket_priority' => 1, 'csrf_token' => 'x', 'bulk_priority' => 'Critical', 'recurring_ticket_ids' => [1]], 5, false, ['tests/support/rtB_stub_customaction.php']);
dsF_ok($q("SELECT recurring_ticket_priority FROM recurring_tickets WHERE recurring_ticket_id = 1") === 'Critical', 'T3: own-department recurring ticket priority still changes');
$r = rtB_run('agent/post/recurring_ticket.php', [], ['bulk_edit_recurring_ticket_priority' => 1, 'csrf_token' => 'x', 'bulk_priority' => 'High', 'recurring_ticket_ids' => [2]], 0, true, ['tests/support/rtB_stub_customaction.php']);
dsF_ok($q("SELECT recurring_ticket_priority FROM recurring_tickets WHERE recurring_ticket_id = 2") === 'High', 'T3: admin can still edit any department');
foreach (['recurring_tickets', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
