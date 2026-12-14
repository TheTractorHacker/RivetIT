<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* RR2-6: the outtake gate resolves Closed/Resolved BY NAME (and the 'counts as closed' flag), so installs whose ids differ from 4/5 are gated. Scratch DB: ticket_statuses. */
require __DIR__ . '/dsF_lib.php';
require_once dirname(__DIR__) . '/includes/ticket_outtake_gate.php';
$db = dsF_db();
foreach (['ticketStatusClosesColumnExists', 'ticketClosingStatusIds'] as $fn) { dsF_load_function(dirname(__DIR__) . '/functions.php', $fn); }
$db->query('DELETE FROM ticket_statuses');
$ins = static function (int $id, string $name, int $closes = 0) use ($db): void {
    $db->query("INSERT INTO ticket_statuses SET ticket_status_id = $id, ticket_status_name = '" . $db->real_escape_string($name) . "', ticket_status_color = '#000', ticket_status_active = 1, ticket_status_closes_ticket = $closes");
};
// an install with non-default ids: Closed = 12, a second "Closed" = 31, Resolved = 40; id 4 is a custom 'Waiting' and id 5 'Assigned'
$ins(1, 'New'); $ins(4, 'Waiting'); $ins(5, 'Assigned'); $ins(12, 'Closed'); $ins(31, 'Closed'); $ins(40, 'Resolved'); $ins(50, 'Completed', 1);
dsF_ok(ticketStatusClosesTicket($db, 12), 'status named Closed (id 12) closes');
dsF_ok(ticketStatusClosesTicket($db, 31), 'a second status named Closed (id 31) closes');
dsF_ok(ticketStatusClosesTicket($db, 40), 'status named Resolved (id 40) closes');
dsF_ok(ticketStatusClosesTicket($db, 50), 'a "counts as closed" status closes');
dsF_ok(!ticketStatusClosesTicket($db, 4) && !ticketStatusClosesTicket($db, 5), 'ids 4 and 5 are NOT closing when they are named Waiting / Assigned');
dsF_ok(!ticketStatusClosesTicket($db, 1) && !ticketStatusClosesTicket($db, 0) && !ticketStatusClosesTicket($db, 999), 'New, 0 and an unknown id do not close (the table exists)');
$db->query('DELETE FROM ticket_statuses');
dsF_ok(ticketStatusClosesTicket($db, 5) && !ticketStatusClosesTicket($db, 1), 'no status rows at all: the stock ids 4/5 still fail closed');
$db->query('DELETE FROM ticket_statuses');
dsF_done();
