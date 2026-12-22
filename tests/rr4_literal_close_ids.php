<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from this process or its children
// CI-EMPTY-DB: needs a database with no tables (it creates its own)
/* RR4-1/2/3 (these finish RR3-5): nothing closes a ticket by a LITERAL status id (4 / 5) any more.
 *  1. SCAN of the source tree for literal closing ids (allow-list: the helper definitions and their documented stock-id fallbacks, and migrations).
 *  2. A NON-STOCK install (4 = Waiting, 5 = Assigned, Closed = 12, Resolved = 40, plus a "Counts as closed" status 50) through the real code:
 *     automationExecuteAction set_status / close_ticket, the Kanban gate block of agent/ajax.php, the assign_ticket status gate of
 *     agent/post/ticket.php, and the cron auto-close loop of cron/cron.php (extracted from the real files and run).
 * Private scratch DB: DSC_SOCK DSC_DB (contains 'scratch') [DSC_USER=root]. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);

// ---- 1. source scan -------------------------------------------------------------------------------------------------------------------
$patterns = [
    '/ticket_status\w*\s*(?:=|!=|<>)\s*\'?[45]\b/i',                       // SQL / assignments: ticket_status = 5, ticket_status != 4, ticket_status_id != 5
    '/\$\w*status\w*\s*(?:===?|!==?)\s*[45]\b/i',                          // PHP: $ticket_status == 5, $si_id === 4 is covered below
    '/\$si_id\s*===?\s*[45]\b/',
    '/in_array\([^;\n]*\[\s*4\s*,\s*5\s*\]/',                              // in_array($x, [4, 5])
    '/array_merge\(\s*\[\s*4\s*,\s*5\s*\]/',
];
// file => substrings of lines that may keep a literal id (the helper definitions' documented stock-id fallbacks)
$allow = [
    'includes/ticket_outtake_gate.php' => ['$statusId === 4 || $statusId === 5', '$statusId === 4;', '$statusId === 5;'],
    'functions.php' => ['in_array($new_status_id, [4, 5], true)', '$status_id == 4 ? 5 : $status_id'],
    'admin/database_updates.php' => null,                                  // historical migrations: null = whole file
];
$hits = [];
$files = [];
foreach (['agent', 'client', 'guest', 'cron', 'includes', 'src', 'api', 'admin'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $fi) { if ($fi->getExtension() === 'php') { $files[] = $fi->getPathname(); } }
}
$files[] = "$root/functions.php";
foreach ($files as $path) {
    $rel = substr($path, strlen($root) + 1);
    if (array_key_exists($rel, $allow) && $allow[$rel] === null) { continue; }
    foreach (file($path) as $n => $line) {
        $code = preg_replace('#//.*$#', '', $line);
        foreach ($patterns as $re) {
            if (!preg_match($re, (string) $code)) { continue; }
            foreach ($allow[$rel] ?? [] as $okSub) { if (str_contains($line, $okSub)) { continue 2; } }
            $hits[] = "$rel:" . ($n + 1) . '  ' . trim(substr($line, 0, 110));
            break;
        }
    }
}
dsF_ok($hits === [], 'no literal closing status id (4/5) is compared or written anywhere in agent/ client/ guest/ cron/ includes/ src/ api/ admin/ functions.php' . ($hits ? "\n    " . implode("\n    ", $hits) : ''));
// the scan itself catches what it should
foreach (['UPDATE tickets SET ticket_status = 5, x', 'AND ticket_status != 4 ', 'if ($ticket_status == 5) {', '$si_closes = ($si_id === 4 || $x) ? 1 : 0;', 'in_array($s, [4, 5], true)'] as $bad) {
    $m = false; foreach ($patterns as $re) { if (preg_match($re, $bad)) { $m = true; } }
    dsF_ok($m, "scan self-check catches: $bad");
}

// ---- 2. behaviour on a non-stock install -----------------------------------------------------------------------------------------------
$dbn = getenv('DSC_DB') ?: ''; if (!str_contains($dbn, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$db = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $dbn, 0, getenv('DSC_SOCK') ?: null);
$GLOBALS['mysqli'] = $db; $mysqli = $db;
foreach (['tickets', 'ticket_statuses', 'ticket_outtake_forms', 'ticket_worksheets', 'ticket_replies'] as $t) { $db->query("DROP TABLE IF EXISTS $t"); }
$db->query("CREATE TABLE ticket_statuses (ticket_status_id INT PRIMARY KEY, ticket_status_name VARCHAR(200) NOT NULL, ticket_status_active TINYINT NOT NULL DEFAULT 1, ticket_status_closes_ticket TINYINT NOT NULL DEFAULT 0)");
$db->query("CREATE TABLE tickets (ticket_id INT PRIMARY KEY, ticket_status INT NOT NULL DEFAULT 1, ticket_resolved_at DATETIME NULL, ticket_closed_at DATETIME NULL, ticket_closed_by INT NOT NULL DEFAULT 0, ticket_assigned_to INT NOT NULL DEFAULT 0, ticket_prefix VARCHAR(10) DEFAULT 'T', ticket_number INT DEFAULT 0, ticket_subject VARCHAR(100) DEFAULT 's', ticket_client_id INT NOT NULL DEFAULT 0, ticket_updated_at DATETIME NOT NULL DEFAULT current_timestamp())");
$db->query("CREATE TABLE ticket_outtake_forms (outtake_id INT AUTO_INCREMENT PRIMARY KEY, outtake_ticket_id INT, outtake_signed_at DATETIME NULL)");
$db->query("CREATE TABLE ticket_worksheets (worksheet_id INT AUTO_INCREMENT PRIMARY KEY, worksheet_ticket_id INT, worksheet_is_outtake TINYINT, worksheet_completed_at DATETIME NULL)");
$db->query("CREATE TABLE ticket_replies (ticket_reply_id INT AUTO_INCREMENT PRIMARY KEY, ticket_reply TEXT, ticket_reply_type VARCHAR(30), ticket_reply_time_worked VARCHAR(20), ticket_reply_by INT, ticket_reply_ticket_id INT)");
// 4 = Waiting, 5 = Assigned, Closed = 12, Resolved = 40, 50 = "Counts as closed", 60 = plain open status
foreach ([[1, 'New', 0], [2, 'Open', 0], [4, 'Waiting', 0], [5, 'Assigned', 0], [12, 'Closed', 0], [40, 'Resolved', 0], [50, 'Completed', 1], [60, 'On site', 0]] as [$id, $n, $c]) {
    $db->query("INSERT INTO ticket_statuses VALUES ($id, '$n', 1, $c)");
}
$db->query("INSERT INTO ticket_statuses VALUES (70, 'Retired', 0, 0)");
require_once "$root/includes/ticket_outtake_gate.php";
foreach (['ticketStatusClosesColumnExists', 'ticketClosingStatusIds', 'resolveTicketStatusId', 'ticketSyncClosingStatus', 'ticketReopenSql', 'ticketResolutionColumnExists'] as $fn) { dsF_load_function("$root/functions.php", $fn); }
function logAction(...$a): void {}
function customAction(...$a): void {}
function sanitizeInput($v) { return $v; }
function appNotify(...$a): void {}
function slaStampResponseIfMissing($m, int $t): void {}
function slaSyncPause($m, int $t): void {}
$seed = function (int $id, int $status, bool $unsignedOuttake = false) use ($db): void {
    $db->query("DELETE FROM tickets WHERE ticket_id = $id"); $db->query("DELETE FROM ticket_outtake_forms WHERE outtake_ticket_id = $id");
    $db->query("INSERT INTO tickets (ticket_id, ticket_status, ticket_assigned_to) VALUES ($id, $status, 3)");
    if ($unsignedOuttake) { $db->query("INSERT INTO ticket_outtake_forms (outtake_ticket_id) VALUES ($id)"); }
};
$row = fn (int $id): array => (array) $db->query("SELECT * FROM tickets WHERE ticket_id = $id")->fetch_assoc();

// 2a. automation set_status / close_ticket (the real automationExecuteAction)
$autoAll = (string) file_get_contents("$root/includes/automation_functions.php");
$autoSrc = substr($autoAll, (int) strpos($autoAll, 'function automationExecuteAction('));   // the last-but-helpers part of the file; brace scanning trips over the emoji / apostrophes in its strings
eval(str_replace("require_once __DIR__ . '/sla_functions.php';", '', str_replace("require_once __DIR__ . '/ticket_outtake_gate.php';", '', $autoSrc)));
$rule = ['rule_name' => 'r'];
$run = function (string $action, string $value, int $tid) use ($db, $rule) { $c = ['tid' => $tid, 'assigned_to' => 3, 'client_id' => 0]; return automationExecuteAction($db, ['action' => $action, 'value' => $value], $c, $rule); };
$seed(1, 2); $run('set_status', '40', 1); $r = $row(1);
dsF_ok((int) $r['ticket_status'] === 12 && $r['ticket_resolved_at'] !== null && $r['ticket_closed_at'] !== null, 'automation set_status=Resolved(40) -> the Closed status (12), WITH resolved_at and closed_at (RR4-1)');
$seed(2, 2); $run('set_status', '4', 2); $r = $row(2);
dsF_ok((int) $r['ticket_status'] === 4 && $r['ticket_resolved_at'] === null && $r['ticket_closed_at'] === null, 'automation set_status=4 on this install is "Waiting": plain status, not closed');
$seed(3, 2); $run('set_status', '5', 3); $r = $row(3);
dsF_ok((int) $r['ticket_status'] === 5 && $r['ticket_closed_at'] === null, 'automation set_status=5 ("Assigned") does not close');
$seed(4, 2); $run('set_status', '50', 4); $r = $row(4);
dsF_ok((int) $r['ticket_status'] === 50 && $r['ticket_resolved_at'] !== null && $r['ticket_closed_at'] !== null, 'automation set_status to a "Counts as closed" status stamps resolved/closed');
$seed(5, 2); $run('close_ticket', '', 5); $r = $row(5);
dsF_ok((int) $r['ticket_status'] === 12 && $r['ticket_resolved_at'] !== null && (int) $r['ticket_closed_by'] === 3, 'automation close_ticket writes the Closed status by name (12), not 5');

// 2b. system closers write the Closed id and the stamps
$seed(6, 40);
$db->query("UPDATE tickets SET " . ticketCloseSetSql($db, 0) . " WHERE ticket_id = 6"); $r = $row(6);
dsF_ok((int) $r['ticket_status'] === 12 && $r['ticket_resolved_at'] !== null && $r['ticket_closed_at'] !== null, 'ticketCloseSetSql (portal / comet / guest / RMM mapper): Closed(12) + resolved_at + closed_at');
foreach (['client/post.php' => 'ticketCloseSetSql(', 'includes/comet.php' => 'ticketCloseSetSql(', 'guest/guest_post.php' => 'ticketCloseSetSql(', 'includes/class_rmm_asset_mapper.php' => 'ticketCloseSetSql(', 'includes/automation_functions.php' => 'ticketCloseSetSql('] as $f => $needle) {
    dsF_ok(str_contains((string) file_get_contents("$root/$f"), $needle), "$f closes through the shared name-based helper");
}

// 2c. the Kanban gate block of agent/ajax.php, as written
$ajax = (string) file_get_contents("$root/agent/ajax.php");
$a = strpos($ajax, '$statuses[\'Closed\'] = ticketClosedStatusId('); $b = strpos($ajax, 'if ($oldStatus === false) {', (int) $a);
$gate = preg_replace("#require_once __DIR__ \\. '/\\.\\./includes/ticket_outtake_gate\\.php';#", '', substr($ajax, (int) $a, (int) $b - (int) $a));
$kanban = function (int $ticketId, int $status, $oldStatus) use ($db, $gate): string {
    $mysqli = $db; $ticket_id = $ticketId; $result = 'blocked';
    eval('foreach ([1] as $_) { ' . $gate . ' $result = "passed"; }');
    return $result;
};
$seed(10, 2, true); $seed(11, 2, false);
dsF_ok($kanban(10, 40, 2) === 'blocked', 'kanban: drag to Resolved(40) with an unsigned outtake form is blocked');
dsF_ok($kanban(10, 50, 2) === 'blocked', 'kanban: drag to a "Counts as closed" status with an unsigned outtake form is blocked (RR4-3)');
dsF_ok($kanban(10, 12, 2) === 'blocked' && $kanban(11, 12, 2) === 'blocked', 'kanban: the Closed status (12, by name) is never a drop target: the card is skipped');
dsF_ok($kanban(10, 4, 2) === 'passed' && $kanban(10, 5, 2) === 'passed' && $kanban(10, 60, 2) === 'passed', 'kanban: Waiting(4), Assigned(5) and an open status are not closing, so the gate lets them through');
dsF_ok($kanban(10, 70, 2) === 'blocked', 'kanban: an inactive status is refused');
dsF_ok($kanban(11, 50, 2) === 'passed' && $kanban(11, 40, 2) === 'passed', 'kanban: with no unsigned outtake the closing statuses pass');

// 2d. the assign_ticket status gate of agent/post/ticket.php, as written
$post = (string) file_get_contents("$root/agent/post/ticket.php");
$a = strpos($post, '// RR4-3: the posted status must be'); $b = strpos($post, '// Allow for un-assigning tickets', (int) $a);
$agate = preg_replace("#require_once __DIR__ \\. '/\\.\\./\\.\\./includes/ticket_outtake_gate\\.php';#", '', substr($post, (int) $a, (int) $b - (int) $a));
if (!function_exists('flash_alert')) { function flash_alert(...$a): void { $GLOBALS['rr4_flash'] = (string) ($a[0] ?? ''); } }
if (!function_exists('redirect')) { function redirect(...$a): void { throw new RuntimeException('redirect'); } }
$assign = function (int $ticketId, int $status) use ($db, $agate): array {
    $mysqli = $db; $ticket_id = $ticketId; $ticket_status = $status; $assign_closes_ticket = null; $GLOBALS['rr4_flash'] = '';
    try { eval($agate); } catch (RuntimeException $e) { return ['redirect', $GLOBALS['rr4_flash']]; }
    return ['ok', $ticket_status, $assign_closes_ticket];
};
$seed(20, 2, true);
dsF_ok($assign(20, 4)[0] === 'ok' && $assign(20, 4)[2] === false, 'assign_ticket: status 4 on this install is "Waiting" (not closing): allowed as a plain status');
dsF_ok($assign(20, 40)[0] === 'redirect' && $assign(20, 12)[0] === 'redirect' && $assign(20, 50)[0] === 'redirect', 'assign_ticket: Resolved(40), Closed(12) and a counts-as-closed status are BLOCKED while the outtake form is unsigned (RR4-3)');
dsF_ok($assign(20, 999)[0] === 'redirect' && $assign(20, 70)[0] === 'redirect' && $assign(20, 0)[0] === 'redirect', 'assign_ticket: an unknown, inactive or empty status id is refused, never written');
$seed(21, 2, false);
$r40 = $assign(21, 40);
dsF_ok($r40[0] === 'ok' && $r40[1] === 12 && $r40[2] === true, 'assign_ticket: with no outtake pending, Resolved(40) is written as the Closed status (12) and flagged to be stamped');
dsF_ok($assign(21, 50)[1] === 50 && $assign(21, 50)[2] === true, 'assign_ticket: a counts-as-closed status stays itself and is stamped closed');

// 2e. the cron auto-close loop of cron/cron.php, as written (extracted and run)
$cron = (string) file_get_contents("$root/cron/cron.php");
$a = strpos($cron, '$cron_resolved_ids = ticketResolvedStatusIds('); $b = strpos($cron, "customAction('ticket_close', \$ticket_id);", (int) $a);
$loop = substr($cron, (int) $a, (int) $b - (int) $a) . "customAction('ticket_close', \$ticket_id);\n}";
$config_ticket_autoclose_hours = 24;
$db->query("DELETE FROM tickets"); $db->query("DELETE FROM ticket_outtake_forms");
$old = "NOW() - INTERVAL 48 HOUR";
$db->query("INSERT INTO tickets (ticket_id, ticket_status, ticket_assigned_to, ticket_updated_at) VALUES (30, 40, 3, $old), (31, 40, 3, $old), (32, 4, 3, $old), (33, 40, 3, NOW())");
$db->query("INSERT INTO ticket_outtake_forms (outtake_ticket_id) VALUES (31)");
$runCron = function () use ($db, $loop, $config_ticket_autoclose_hours): void { $mysqli = $db; $config_ticket_autoclose_hours = 24; eval($loop); };
$runCron(); $runCron();   // twice: the skip marker must not be duplicated
$r30 = $row(30); $r31 = $row(31); $r32 = $row(32); $r33 = $row(33);
dsF_ok((int) $r30['ticket_status'] === 12 && $r30['ticket_closed_at'] !== null && $r30['ticket_resolved_at'] !== null && (int) $r30['ticket_closed_by'] === 3, 'cron: an old ticket in the status NAMED Resolved (40) is closed to the Closed status (12) with resolved_at/closed_at');
dsF_ok((int) $r31['ticket_status'] === 40 && $r31['ticket_closed_at'] === null, 'cron: a Resolved ticket whose outtake form is unsigned is NOT auto-closed (stays open)');
$mk = (int) $db->query("SELECT COUNT(*) FROM ticket_replies WHERE ticket_reply_ticket_id = 31 AND ticket_reply LIKE 'Auto-close skipped:%'")->fetch_row()[0];
dsF_ok($mk === 1, "cron: the skipped ticket gets ONE visible internal note (run twice: $mk)");
dsF_ok((int) $r32['ticket_status'] === 4 && $r32['ticket_closed_at'] === null, 'cron: status id 4 on this install is "Waiting" and is never auto-closed');
dsF_ok((int) $r33['ticket_status'] === 40, 'cron: a recently updated Resolved ticket is left alone');

foreach (['tickets', 'ticket_statuses', 'ticket_outtake_forms', 'ticket_worksheets', 'ticket_replies'] as $t) { $db->query("DROP TABLE IF EXISTS $t"); }
dsF_done();
