<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from this process or its children
/* RR3-5: the web close branches decide "Resolved"/"Closed" by status NAME, never by the literal ids 4/5, so the outtake gate always runs.
 * Private scratch DB: DSC_SOCK DSC_DB (must contain 'scratch') [DSC_USER=root]. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$dbn = getenv('DSC_DB') ?: ''; if (!str_contains($dbn, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$db = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $dbn, 0, getenv('DSC_SOCK') ?: null);
$GLOBALS['mysqli'] = $db;
require_once "$root/includes/ticket_outtake_gate.php";
foreach (['ticketStatusClosesColumnExists', 'ticketClosingStatusIds', 'resolveTicketStatusId'] as $fn) { dsF_load_function("$root/functions.php", $fn); }
$db->query('DROP TABLE IF EXISTS ticket_statuses');
$db->query("CREATE TABLE ticket_statuses (ticket_status_id INT PRIMARY KEY, ticket_status_name VARCHAR(200) NOT NULL, ticket_status_active TINYINT NOT NULL DEFAULT 1, ticket_status_closes_ticket TINYINT NOT NULL DEFAULT 0)");
$ins = fn (int $id, string $n, int $closes = 0) => $db->query("INSERT INTO ticket_statuses VALUES ($id, '" . $db->real_escape_string($n) . "', 1, $closes)");

// non-default install: 4 = Waiting, 5 = Assigned, Closed = 12, Resolved = 40
$ins(1, 'New'); $ins(4, 'Waiting'); $ins(5, 'Assigned'); $ins(12, 'Closed'); $ins(40, 'Resolved'); $ins(50, 'Completed', 1);
dsF_ok(!ticketStatusIsResolvedAlias($db, 4) && ticketStatusIsResolvedAlias($db, 40), 'Resolved alias is the status NAMED Resolved (40), not id 4 (Waiting)');
dsF_ok(!ticketStatusIsClosedName($db, 5) && ticketStatusIsClosedName($db, 12), 'the close stamp belongs to the status NAMED Closed (12), not id 5 (Assigned)');
dsF_ok(ticketClosedStatusId($db) === 12, 'Closed status id resolved by name (12)');
dsF_ok(ticketCloseTargetStatusId($db, 40) === 12 && ticketCloseTargetStatusId($db, 4) === 4 && ticketCloseTargetStatusId($db, 5) === 5, 'Resolved(40) -> Closed(12); Waiting and Assigned are left alone');
dsF_ok(resolveTicketStatusId(40) === 12 && resolveTicketStatusId(4) === 4 && resolveTicketStatusId(5) === 5, 'resolveTicketStatusId() (API, kanban, automation, portal) is name-based too');
dsF_ok(ticketSelectionClosesTicket($db, 40) && ticketSelectionClosesTicket($db, 12) && ticketSelectionClosesTicket($db, 50), 'selecting Resolved(40), Closed(12) or a counts-as-closed status triggers the outtake gate');
dsF_ok(!ticketSelectionClosesTicket($db, 4) && !ticketSelectionClosesTicket($db, 5) && !ticketSelectionClosesTicket($db, 1), 'Waiting(4), Assigned(5), New do not (and the handlers no longer close on them)');

// a ticket with an unsigned outtake form: every closing selection is blocked, because the gate and the close branch now agree
$db->query('DROP TABLE IF EXISTS ticket_outtake_forms'); $db->query('DROP TABLE IF EXISTS ticket_worksheets');
$db->query("CREATE TABLE ticket_outtake_forms (outtake_id INT AUTO_INCREMENT PRIMARY KEY, outtake_ticket_id INT, outtake_signed_at DATETIME NULL)");
$db->query("CREATE TABLE ticket_worksheets (worksheet_id INT AUTO_INCREMENT PRIMARY KEY, worksheet_ticket_id INT, worksheet_is_outtake TINYINT, worksheet_completed_at DATETIME NULL)");
$db->query("INSERT INTO ticket_outtake_forms (outtake_ticket_id) VALUES (7)");
foreach ([40, 12] as $sel) {
    dsF_ok(ticketSelectionClosesTicket($db, $sel) && ticketOuttakeBlockReason($db, 7) !== null, "selection $sel on a ticket with an unsigned outtake form is blocked");
}
$db->query('DROP TABLE ticket_outtake_forms'); $db->query('DROP TABLE ticket_worksheets');

// stock ids
$db->query('DELETE FROM ticket_statuses');
$ins(1, 'New'); $ins(4, 'Resolved'); $ins(5, 'Closed');
dsF_ok(ticketStatusIsResolvedAlias($db, 4) && ticketStatusIsClosedName($db, 5) && ticketCloseTargetStatusId($db, 4) === 5 && resolveTicketStatusId(4) === 5, 'stock install: 4 Resolved -> 5 Closed, unchanged behaviour');
// unreadable table: fail closed on the stock ids
$db->query('DELETE FROM ticket_statuses');
dsF_ok(ticketStatusIsResolvedAlias($db, 4) && ticketStatusIsClosedName($db, 5) && ticketClosedStatusId($db) === 5 && ticketSelectionClosesTicket($db, 4), 'no status rows: the stock ids 4/5 apply (fail closed)');
$db->query('DROP TABLE ticket_statuses');

// the real handler: no literal close ids left
$src = (string) file_get_contents("$root/agent/post/ticket.php");
dsF_ok(!preg_match('/ticket_status = 5\b/', $src) && !preg_match('/\$(new_status_id|ticket_status)\s*==\s*[45]\b/', $src) && !preg_match('/\?\s*5\s*:\s*\$ticket_status/', $src), 'agent/post/ticket.php: no close by the literal ids 4/5 remains');
dsF_ok(substr_count($src, 'ticketSelectionClosesTicket(') >= 3 && substr_count($src, 'ticketClosedStatusId(') >= 6, 'the handlers gate on the selection (or its Closed alias) and write the Closed status by name');
dsF_done();
