<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';
// CI-EMPTY-DB: needs a database with no tables (it creates its own)
/* RR4-2b: nothing closes a ticket that has an unsigned outtake form: the portal resolve/close, the Comet auto-close and the RMM auto-close
 * (real code blocks extracted from the real files) skip it; a signed or no outtake still closes. Skipped system closes add ONE internal
 * 'Auto-close skipped' note and never a second on a re-run.
 * Non-stock install: 4 = Waiting, 5 = Assigned, Closed = 12, Resolved = 40. Private scratch DB: DSC_SOCK DSC_DB (contains 'scratch') [DSC_USER=root]. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$dbn = getenv('DSC_DB') ?: ''; if (!str_contains($dbn, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$db = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $dbn, 0, getenv('DSC_SOCK') ?: null);
$GLOBALS['mysqli'] = $mysqli = $db;

// ---- stubs for what the extracted blocks call ----------------------------------------------------------------------------------------
$GLOBALS['logs'] = []; $GLOBALS['flash'] = [];
function logAction($t, $a, $d, $c = 0, $e = 0) { $GLOBALS['logs'][] = "$t|$a|$e"; }
function flash_alert(string $m, string $t = 'success'): void { $GLOBALS['flash'][] = $m; }
class RedirectEx extends Exception {}
function redirect($u = null, $p = false) { throw new RedirectEx((string) $u); }
function validateCSRFToken($t) {}
function sanitizeInput($v) { return is_string($v) ? addslashes($v) : $v; }
function verifyContactTicketAccess($id, $state) { return true; }
function publishTicketEvent(...$a) { return true; }
function getTicketStatusInfo($m, $id) { return ['id' => $id, 'name' => 'x', 'color' => '']; }
function slaStampResponseIfMissing($m, $id) {}
function customAction($t, $e) {}
function comet_resolve_device_name($u, $d) { return 'DEV1'; }
function appNotify(...$a) {}
$session_client_id = 1; $session_contact_id = 1; $session_contact_name = 'Pat';

require_once "$root/includes/ticket_outtake_gate.php";
foreach (['ticketStatusClosesColumnExists', 'ticketClosingStatusIds'] as $fn) { dsF_load_function("$root/functions.php", $fn); }
// The extracted real source blocks are evaluated on purpose: this is a test harness running repo code against a private scratch DB.
foreach (['comet_is_failed', 'comet_is_success'] as $fn) { dsF_load_function("$root/includes/comet.php", $fn); }
{ $cs = (string) file_get_contents("$root/includes/comet.php"); $ci = strpos($cs, 'function comet_process_job('); eval(str_replace('__DIR__', var_export("$root/includes", true), substr($cs, $ci, strpos($cs, "\n}\n", $ci) + 3 - $ci))); }

// ---- scratch schema --------------------------------------------------------------------------------------------------------------------
foreach (['tickets', 'ticket_replies', 'ticket_statuses', 'ticket_outtake_forms', 'ticket_worksheets', 'settings', 'comet_backup_alerts', 'comet_client_map', 'service_catalog_requests'] as $t) { $db->query("DROP TABLE IF EXISTS $t"); }
$db->query("CREATE TABLE ticket_statuses (ticket_status_id INT PRIMARY KEY, ticket_status_name VARCHAR(200) NOT NULL, ticket_status_active TINYINT NOT NULL DEFAULT 1, ticket_status_closes_ticket TINYINT NOT NULL DEFAULT 0)");
$db->query("CREATE TABLE tickets (ticket_id INT AUTO_INCREMENT PRIMARY KEY, ticket_prefix VARCHAR(10) DEFAULT 'T', ticket_number INT DEFAULT 1, ticket_status INT DEFAULT 1, ticket_client_id INT DEFAULT 1, ticket_asset_id INT DEFAULT 0, ticket_resolved_at DATETIME NULL, ticket_closed_at DATETIME NULL, ticket_closed_by INT NULL)");
$db->query("CREATE TABLE ticket_replies (ticket_reply_id INT AUTO_INCREMENT PRIMARY KEY, ticket_reply TEXT, ticket_reply_type VARCHAR(20), ticket_reply_time_worked VARCHAR(10) DEFAULT '00:00:00', ticket_reply_by INT DEFAULT 0, ticket_reply_ticket_id INT, ticket_reply_archived_at DATETIME NULL)");
$db->query("CREATE TABLE ticket_outtake_forms (outtake_id INT AUTO_INCREMENT PRIMARY KEY, outtake_ticket_id INT, outtake_signed_at DATETIME NULL)");
$db->query("CREATE TABLE ticket_worksheets (worksheet_id INT AUTO_INCREMENT PRIMARY KEY, worksheet_ticket_id INT, worksheet_is_outtake TINYINT, worksheet_completed_at DATETIME NULL)");
$db->query("CREATE TABLE settings (company_id INT, config_rmm_auto_close_on_clear TINYINT DEFAULT 1)"); $db->query("INSERT INTO settings VALUES (1)");
$db->query("CREATE TABLE comet_backup_alerts (alert_id INT AUTO_INCREMENT PRIMARY KEY, alert_comet_username VARCHAR(100), alert_device_name VARCHAR(100), alert_ticket_id INT, alert_status VARCHAR(20), alert_resolved_at DATETIME NULL)");
$db->query("CREATE TABLE comet_client_map (map_comet_username VARCHAR(100), map_client_id INT)");
$db->query("CREATE TABLE service_catalog_requests (ticket_id INT, status VARCHAR(30))");
foreach ([[1, 'New'], [2, 'Open'], [4, 'Waiting'], [5, 'Assigned'], [12, 'Closed'], [40, 'Resolved']] as [$i, $n]) { $db->query("INSERT INTO ticket_statuses (ticket_status_id, ticket_status_name) VALUES ($i, '$n')"); }

function mk(mysqli $db, string $outtake): int
{
    $db->query("INSERT INTO tickets (ticket_status) VALUES (2)");
    $id = (int) $db->insert_id;
    if ($outtake === 'unsigned') { $db->query("INSERT INTO ticket_outtake_forms (outtake_ticket_id) VALUES ($id)"); }
    if ($outtake === 'signed')   { $db->query("INSERT INTO ticket_outtake_forms (outtake_ticket_id, outtake_signed_at) VALUES ($id, NOW())"); }
    return $id;
}
function st(mysqli $db, int $id): int { return (int) $db->query("SELECT ticket_status FROM tickets WHERE ticket_id = $id")->fetch_row()[0]; }
function notes(mysqli $db, int $id): int { return (int) $db->query("SELECT COUNT(*) FROM ticket_replies WHERE ticket_reply_ticket_id = $id AND ticket_reply LIKE 'Auto-close skipped:%'")->fetch_row()[0]; }
function extractBlock(string $file, string $head): string
{
    $src = (string) file_get_contents($file);
    $i = strpos($src, $head); if ($i === false) { throw new RuntimeException("block $head not found"); }
    $j = strpos($src, "\n}\n", $i);
    return substr($src, $i, $j + 3 - $i);
}
function runPortal(string $block, int $id): array
{
    global $mysqli, $session_client_id, $session_contact_id, $session_contact_name, $session_contact_primary;
    $GLOBALS['flash'] = []; $_GET = ['csrf_token' => 'x', 'resolve_ticket' => $id, 'close_ticket' => $id];
    $redir = null;
    try { eval($block); } catch (RedirectEx $e) { $redir = $e->getMessage(); }
    return [$GLOBALS['flash'], $redir];
}
$msg = 'This ticket is waiting on equipment return paperwork; your technician will close it.';

// ---- portal resolve + portal close ----------------------------------------------------------------------------------------------------
foreach (['resolve_ticket' => 'resolve', 'close_ticket' => 'close'] as $get => $label) {
    $block = extractBlock("$root/client/post.php", "if (isset(\$_GET['$get'])) {");
    $a = mk($db, 'unsigned'); [$fl, $rd] = runPortal($block, $a);
    dsF_ok(st($db, $a) === 2 && $fl === [$msg] && is_string($rd), "portal $label: unsigned outtake -> flash set, status unchanged");
    dsF_ok($db->query("SELECT ticket_resolved_at, ticket_closed_at FROM tickets WHERE ticket_id = $a")->fetch_row() === [null, null], "portal $label: no resolved/closed stamp, no reply written");
    $b = mk($db, 'signed'); [$fl, ] = runPortal($block, $b);
    dsF_ok(st($db, $b) === 12 && !in_array($msg, $fl, true), "portal $label: signed outtake -> closed (Closed=12)");
    $c = mk($db, 'none'); runPortal($block, $c);
    dsF_ok(st($db, $c) === 12, "portal $label: no outtake -> closed (Closed=12)");
}

// ---- Comet auto-close -----------------------------------------------------------------------------------------------------------------
$db->query("INSERT INTO comet_client_map VALUES ('bob', 1)");
function cometRun(mysqli $db, int $tid): array
{
    $db->query("DELETE FROM comet_backup_alerts"); $db->query("INSERT INTO comet_backup_alerts SET alert_comet_username='bob', alert_device_name='DEV1', alert_ticket_id=$tid, alert_status='new'");
    return comet_process_job(['Status' => 5000, 'Username' => 'bob', 'DeviceID' => 'd', 'Classification' => 4001]);
}
$a = mk($db, 'unsigned'); $GLOBALS['logs'] = [];
$r1 = cometRun($db, $a); $n1 = notes($db, $a);
$r2 = cometRun($db, $a); $n2 = notes($db, $a);
dsF_ok(st($db, $a) === 2 && ($r1['action'] ?? '') === 'ticket_close_skipped', 'Comet: unsigned outtake -> ticket not closed, skipped without error');
dsF_ok($n1 === 1 && $n2 === 1 && count(array_filter($GLOBALS['logs'], fn ($l) => str_starts_with($l, 'Ticket|Auto-close skipped'))) === 1, 'Comet: exactly one internal Auto-close skipped note and one log entry across two runs');
$b = mk($db, 'signed'); $c = mk($db, 'none');
cometRun($db, $b); cometRun($db, $c);
dsF_ok(st($db, $b) === 12 && st($db, $c) === 12, 'Comet: signed outtake and no outtake are closed (Closed=12)');

// ---- RMM auto-close -------------------------------------------------------------------------------------------------------------------
$src = (string) file_get_contents("$root/includes/class_rmm_asset_mapper.php");
$i = strpos($src, 'public function autoCloseAlertTicket'); $j = strpos($src, "\n    private function syncAgent", $i);
$method = substr($src, $i, $j - $i);
$method = rtrim(substr($method, 0, strrpos($method, '}')) . '}');   // drop the doc comment of the next method, if any
eval(str_replace('__DIR__', var_export("$root/includes", true), 'class RmmStub { public $mysqli; ' . $method . ' }'));
$rmm = new RmmStub(); $rmm->mysqli = $db;
$a = mk($db, 'unsigned'); $GLOBALS['logs'] = [];
$rmm->autoCloseAlertTicket($a, 9); $n1 = notes($db, $a); $cnt1 = (int) $db->query("SELECT COUNT(*) FROM ticket_replies WHERE ticket_reply_ticket_id = $a")->fetch_row()[0];
$rmm->autoCloseAlertTicket($a, 9); $n2 = notes($db, $a); $cnt2 = (int) $db->query("SELECT COUNT(*) FROM ticket_replies WHERE ticket_reply_ticket_id = $a")->fetch_row()[0];
dsF_ok(st($db, $a) === 2, 'RMM: unsigned outtake -> ticket not closed');
dsF_ok($n1 === 1 && $n2 === 1 && $cnt1 === 1 && $cnt2 === 1 && count(array_filter($GLOBALS['logs'], fn ($l) => str_starts_with($l, 'Ticket|Auto-close skipped'))) === 1, 'RMM: one internal note on the first run, nothing added on the second');
$b = mk($db, 'signed'); $c = mk($db, 'none');
$rmm->autoCloseAlertTicket($b, 9); $rmm->autoCloseAlertTicket($c, 9);
dsF_ok(st($db, $b) === 12 && st($db, $c) === 12, 'RMM: signed outtake and no outtake are closed (Closed=12)');
// the outtake gets signed later: the skip note is not "human activity", so the next clear auto-closes it
$db->query("UPDATE ticket_outtake_forms SET outtake_signed_at = NOW() WHERE outtake_ticket_id = $a");
$rmm->autoCloseAlertTicket($a, 9);
dsF_ok(st($db, $a) === 12, 'RMM: once the outtake is signed the ticket auto-closes (the skip note is not counted as human activity)');

// ---- the guest, automation and cron callers use the same helper -----------------------------------------------------------------------
foreach (['guest/guest_post.php' => 'ticketOuttakeBlockReason(', 'includes/automation_functions.php' => 'ticketSystemCloseBlocked(', 'cron/cron.php' => 'ticketSystemCloseBlocked(', 'src/Automation/Actions/SetTicketFieldAction.php' => 'ticketSystemCloseBlocked('] as $f => $needle) {
    dsF_ok(str_contains((string) file_get_contents("$root/$f"), $needle), "$f calls the outtake gate before it closes");
}
dsF_done();
