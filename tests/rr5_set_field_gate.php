<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';
// CI-EMPTY-DB: needs a database with no tables (it creates its own)
/* RR5-2: when the outtake gate blocks the close, the 'Set ticket fields' automation action must not REPORT the status change: not in the change
 * list, the dry-run answer, the internal note, record()/audit, nor the ticket.status_changed / ticket.updated events (which can fire other rules).
 * Other fields in the same rule still apply. Real SetTicketFieldAction against a private scratch DB: DSC_SOCK DSC_DB (contains 'scratch') [DSC_USER=root].
 * Non-stock install: 4 = Waiting, 5 = Assigned, Closed = 12, Resolved = 40. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$dbn = getenv('DSC_DB') ?: ''; if (!str_contains($dbn, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$db = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $dbn, 0, getenv('DSC_SOCK') ?: null);
$GLOBALS['mysqli'] = $mysqli = $db;
function logAction($t, $a, $d, $c = 0, $e = 0) { $GLOBALS['logs'][] = "$t|$a|$e"; }
function slaStampResponseIfMissing($m, $id) {}
$GLOBALS['logs'] = [];
require_once "$root/includes/ticket_outtake_gate.php";
foreach (['ticketStatusClosesColumnExists', 'ticketClosingStatusIds'] as $fn) { dsF_load_function("$root/functions.php", $fn); }
require_once "$root/src/Workflow/ActionGateway.php";
require_once "$root/src/Automation/Actions/ActionInterface.php";
require_once "$root/src/Automation/Actions/AbstractAction.php";
require_once "$root/src/Automation/Actions/SetTicketFieldAction.php";
foreach (['tickets', 'ticket_replies', 'ticket_statuses', 'ticket_outtake_forms', 'ticket_worksheets', 'settings'] as $t) { $db->query("DROP TABLE IF EXISTS $t"); }
$db->query("CREATE TABLE ticket_statuses (ticket_status_id INT PRIMARY KEY, ticket_status_name VARCHAR(200) NOT NULL, ticket_status_active TINYINT NOT NULL DEFAULT 1, ticket_status_closes_ticket TINYINT NOT NULL DEFAULT 0)");
$db->query("CREATE TABLE tickets (ticket_id INT AUTO_INCREMENT PRIMARY KEY, ticket_prefix VARCHAR(10) DEFAULT 'T', ticket_number INT DEFAULT 1, ticket_status INT DEFAULT 1, ticket_client_id INT DEFAULT 1, ticket_asset_id INT DEFAULT 0, ticket_resolved_at DATETIME NULL, ticket_closed_at DATETIME NULL, ticket_closed_by INT NULL, ticket_priority VARCHAR(20) DEFAULT 'Low', ticket_archived_at DATETIME NULL, ticket_assigned_to INT DEFAULT 0, ticket_category INT DEFAULT 0, ticket_billable TINYINT DEFAULT 0, ticket_billable_overridden TINYINT DEFAULT 0)");
$db->query("CREATE TABLE ticket_replies (ticket_reply_id INT AUTO_INCREMENT PRIMARY KEY, ticket_reply TEXT, ticket_reply_type VARCHAR(20), ticket_reply_time_worked VARCHAR(10) DEFAULT '00:00:00', ticket_reply_by INT DEFAULT 0, ticket_reply_ticket_id INT, ticket_reply_archived_at DATETIME NULL)");
$db->query("CREATE TABLE ticket_outtake_forms (outtake_id INT AUTO_INCREMENT PRIMARY KEY, outtake_ticket_id INT, outtake_signed_at DATETIME NULL)");
$db->query("CREATE TABLE ticket_worksheets (worksheet_id INT AUTO_INCREMENT PRIMARY KEY, worksheet_ticket_id INT, worksheet_is_outtake TINYINT, worksheet_completed_at DATETIME NULL)");
foreach ([[1, 'New'], [2, 'Open'], [4, 'Waiting'], [5, 'Assigned'], [12, 'Closed'], [40, 'Resolved']] as [$i, $n]) { $db->query("INSERT INTO ticket_statuses (ticket_status_id, ticket_status_name) VALUES ($i, '$n')"); }
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };

final class CapturingGateway implements \ITFlow\Workflow\ActionGateway {
    public array $events = []; public array $audits = [];
    public function emitEvent(string $event, array $data): void { $this->events[] = $event; }
    public function audit(string $event, ?int $actor, string $entityType, $entityId, string $action, string $summary, array $metadata = []): void { $this->audits[] = $summary; }
    public function createTicket(string $subject, string $detailsHtml, string $priority, int $clientId, string $source): int { return 0; }
    public function queueMail(string $to, string $toName, string $subject, string $bodyHtml): void {}
    public function notifyUser(int $userId, string $type, string $message, ?string $action, int $clientId, int $entityId): void {}
    public function disablePortalLogin(int $contactId): string { return ''; }
}
$rule = ['name' => 'Close it', 'id' => 1];
$mk = function (string $outtake) use ($db): int {
    $db->query("INSERT INTO tickets (ticket_status, ticket_priority) VALUES (2, 'Low')");
    $id = (int) $db->insert_id;
    if ($outtake === 'unsigned') { $db->query("INSERT INTO ticket_outtake_forms (outtake_ticket_id) VALUES ($id)"); }
    return $id;
};
$st = fn (int $id) => (int) $db->query("SELECT ticket_status FROM tickets WHERE ticket_id = $id")->fetch_row()[0];
$pr = fn (int $id) => (string) $db->query("SELECT ticket_priority FROM tickets WHERE ticket_id = $id")->fetch_row()[0];
$notes = fn (int $id) => (int) $db->query("SELECT COUNT(*) FROM ticket_replies WHERE ticket_reply_ticket_id = $id")->fetch_row()[0];
$run = function (int $id, array $config, bool $dry) use ($db, $rule): array {
    $gw = new CapturingGateway(); $GLOBALS['logs'] = [];
    $out = (new \ITFlow\Automation\Actions\SetTicketFieldAction())->execute($db, $gw, $config, ['ticket_id' => $id], $rule, $dry);
    return [$out, $gw];
};

// 1. status ONLY, unsigned outtake: nothing applied, nothing reported
$id = $mk('unsigned');
[$out, $gw] = $run($id, ['status' => 'Closed'], false);
$ok($st($id) === 2, 'unsigned outtake: the ticket is NOT closed');
$ok(!str_contains($out, '->') && !str_contains($out, 'updated ticket'), "the summary does not claim a change ($out)");
$ok(!in_array('ticket.status_changed', $gw->events, true) && !in_array('ticket.updated', $gw->events, true) && $gw->audits === [], 'no status_changed / updated event and no automation audit row is emitted');
$ok(!in_array('Automation|Update|' . $id, $GLOBALS['logs'], true), 'record() did not log an update');
$ok($notes($id) === 1, 'exactly ONE internal note (the Auto-close skipped marker), no "Automation rule ... status" note');
[$out2] = $run($id, ['status' => 'Closed'], false);
$ok($notes($id) === 1, 'a second run adds no second note');

// 2. dry run says nothing would change and writes nothing
$id = $mk('unsigned');
[$out, $gw] = $run($id, ['status' => 'Resolved'], true);
$ok(!str_contains($out, 'WOULD update'), "dry run does not say WOULD update ($out)");
$ok($notes($id) === 0 && $st($id) === 2, 'dry run wrote no note and changed nothing');

// 3. status blocked but another field in the same rule still applies and is the only change reported
$id = $mk('unsigned');
[$out, $gw] = $run($id, ['status' => 'Closed', 'priority' => 'High'], false);
$ok($st($id) === 2 && $pr($id) === 'High', 'priority applied, status not');
$ok(str_contains($out, 'priority') && !str_contains($out, 'status ') , "summary reports only the priority change ($out)");
$ok(!in_array('ticket.status_changed', $gw->events, true) && in_array('ticket.updated', $gw->events, true), 'ticket.updated fires for the real change, ticket.status_changed does not');

// 4. no outtake / signed: closes and reports as before
$id = $mk('none');
[$out, $gw] = $run($id, ['status' => 'Closed'], false);
$ok($st($id) === 12 && str_contains($out, 'status') && in_array('ticket.status_changed', $gw->events, true), 'no outtake: closes and reports the status change');

foreach (['tickets', 'ticket_replies', 'ticket_statuses', 'ticket_outtake_forms', 'ticket_worksheets', 'settings'] as $t) { $db->query("DROP TABLE IF EXISTS $t"); }
echo $f ? "$f FAILED\n" : "ALL PASS\n";
exit($f ? 1 : 0);
