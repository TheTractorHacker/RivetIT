<?php
declare(strict_types=1);
require_once __DIR__ . '/test_bootstrap.php';
/*
 * IT-RT batch B: runs ONE agent/post handler file in its own process against the scratch DB with the real enforceClientAccess(),
 * sanitizeInput() and getFieldById() and stubbed side effects (CSRF, permission level, redirect, flash, audit log, notifications).
 * stdin = JSON {handler, get, post, user_id, is_admin}; stdout = one JSON line {outcome, flashes, logs, extra}.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$req = json_decode((string) stream_get_contents(STDIN), true);
$root = dirname(__DIR__, 2);
require_once __DIR__ . '/rtB_db.php';
$mysqli = rtB_open_db();   // IT-RT4: scratch name + private-server guard, never the host socket
$mysqli->set_charset('utf8mb4');
$mysqli->query("SET SESSION sql_mode = ''");
define('FROM_POST_HANDLER', true);
$session_user_id = (int) $req['user_id'];
$session_is_admin = (bool) $req['is_admin'];
$session_name = 'tester';
$session_ip = '127.0.0.1'; $session_user_agent = 'test'; $config_base_url = 'https://example.test';
$_SERVER['DOCUMENT_ROOT'] = $root . '/tests/support/rtB_docroot'; chdir($root . '/agent');
$_GET = $req['get'] ?? []; $_POST = $req['post'] ?? []; $_SERVER['HTTP_REFERER'] = '/back.php';
$GLOBALS['rt'] = ['flashes' => [], 'logs' => [], 'extra' => []];
function rt_emit(string $outcome): never { define('RT_DONE', 1); echo json_encode(['outcome' => $outcome] + $GLOBALS['rt']) . "\n"; exit(0); }
function validateCSRFToken($t) { return true; }
function enforceUserPermission($m, $l = 1) { return true; }
function flash_alert(string $m, string $t = 'success'): void { $GLOBALS['rt']['flashes'][] = [$t, strip_tags($m)]; }
function redirect($url = null, $permanent = false) { rt_emit($url && str_contains((string) $url, 'clients.php') ? 'denied' : 'redirect'); }
function logAction($type, $action, $desc, $client_id = 0, $entity_id = 0) { $GLOBALS['rt']['logs'][] = [$type, $action, (int) $client_id, (string) $desc]; }
function appNotify(...$a) { $GLOBALS['rt']['extra'][] = 'appNotify'; }
function itflow_render_denied($m = '') { rt_emit('denied'); }
$tok = token_get_all((string) file_get_contents($root . '/functions.php'));
$want = ['sanitizeInput', 'getFieldById', 'enforceClientAccess', 'logPlain'];
for ($i = 0, $N = count($tok); $i < $N; $i++) {
    if (!is_array($tok[$i]) || $tok[$i][0] !== T_FUNCTION) { continue; }
    $j = $i + 1; while (is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) { $j++; }
    if (!is_array($tok[$j]) || $tok[$j][0] !== T_STRING || !in_array($tok[$j][1], $want, true)) { continue; }
    $code = ''; $d = 0; $started = false;
    for ($k = $i; $k < $N; $k++) {
        $t = $tok[$k]; $txt = is_array($t) ? $t[1] : $t; $code .= $txt;
        if ($txt === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $d++; $started = true; }
        elseif ($txt === '}') { $d--; if ($started && $d === 0) { break; } }
    }
    eval($code);
}
foreach ((array) ($req['preload'] ?? []) as $pre) { require $root . '/' . $pre; }
// IT-RT18: the ask handler REQUIRES recipients_digest (what the modal carries). A test that posts recipients_confirm and omits the key gets the honest digest
// of the recipient set as it stands (a test that wants the missing / stale case posts the key: null or a wrong value).
if (str_ends_with((string) $req['handler'], 'agent/post/task.php') && isset($_POST['add_ticket_task_approver']) && !empty($_POST['recipients_confirm']) && !array_key_exists('recipients_digest', $_POST)
    && ($_POST['approval_scope'] ?? '') === 'client') {
    require_once $root . '/includes/project_tasks.php';
    $rtTid = intval($_POST['task_id'] ?? 0);
    $rtRow = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT tasks.task_ticket_id, tasks.task_project_id, tickets.ticket_client_id, tickets.ticket_contact_id, projects.project_client_id FROM tasks LEFT JOIN tickets ON ticket_id = task_ticket_id LEFT JOIN projects ON project_id = task_project_id WHERE task_id = $rtTid")) ?: [];
    $rtHasT = intval($rtRow['task_ticket_id'] ?? 0) > 0;
    $rtDept = $rtHasT ? intval($rtRow['ticket_client_id'] ?? 0) : intval($rtRow['project_client_id'] ?? 0);
    $_POST['recipients_digest'] = taskApprovalRecipientDigest(taskClientApprovalRecipientSet($mysqli, (string) ($_POST['approval_type'] ?? 'any'), $rtDept, $rtHasT ? intval($rtRow['ticket_contact_id'] ?? 0) : 0, $rtHasT));
}
// IT-RT19: the ask REFUSES recipients no level-3 user vetted (no Contact audit row, or the last row is by a user below level 3). The older ask tests seed contacts by plain INSERT: by default
// give every contact that has NO Contact audit row a level-3 'Edit' row (as if a level-3 user had saved it). A test of the vetting rule itself sets RT19_NOVET=1 and seeds its own rows.
if (str_ends_with((string) $req['handler'], 'agent/post/task.php') && isset($_POST['add_ticket_task_approver']) && getenv('RT19_NOVET') !== '1') {
    $mysqli->query("INSERT INTO logs (log_type, log_action, log_description, log_user_id, log_entity_id) SELECT 'Contact', 'Edit', 'test: vetted by level 3', 1, contact_id FROM contacts WHERE contact_id NOT IN (SELECT log_entity_id FROM logs WHERE log_type = 'Contact')");
}
if (str_ends_with((string) $req['handler'], 'agent/post/task.php') && isset($_POST['add_ticket_task_approver']) && getenv('RT19_NOVET') !== '1') {
    // IT-RT20 (DB 2.6.240): the explicit vet: stamp every contact nobody vetted as saved by user 1 (an administrator) with its CURRENT address
    try { $mysqli->query("UPDATE contacts SET contact_vetted_by = 1, contact_vetted_hash = SHA2(LOWER(TRIM(contact_email)), 256), contact_vetted_at = NOW() WHERE contact_vetted_hash IS NULL"); } catch (\Throwable $e) { /* columns not there */ }
}
register_shutdown_function(function () { if (!defined('RT_DONE')) { echo json_encode(['outcome' => 'fell-through'] + $GLOBALS['rt']) . "\n"; } });
require $root . '/' . $req['handler'];

rt_emit('completed');
