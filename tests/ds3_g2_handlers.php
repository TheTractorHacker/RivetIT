<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * Review batch G2 (IR20, IR22, IR25/IR41, IR35, IR40, IR42): the REAL handler blocks / functions on a scratch DB (secauthz harness).
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=rivetit_scratch_... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/ds3_g2_handlers.php
 */
require __DIR__ . '/secauthz_bootstrap.php';
require_once SECAUTHZ_ROOT . '/includes/recurring_validation.php';
require_once SECAUTHZ_ROOT . '/includes/ticket_outtake_gate.php';
require_once SECAUTHZ_ROOT . '/includes/task_approval_guard.php';
sec_fn(['ticketClosingStatusIds', 'ticketStatusClosesColumnExists', 'ticketSyncClosingStatus', 'ticketReopenSql', 'ticketResolutionColumnExists', 'getContractIncludedIssuesUsage', 'resolveTicketAssignee', 'resolveTicketCategory', 'resolveTicketCreationStatus', 'ticketReferenceOutsideClient', 'ticketRotateGuestKey', 'ticketRotateClientApprovalKeys', 'ticketSelfContactBlocked']);
if (!defined('INCLUDED_HOURS_PER_TICKET_REMOTE')) { define('INCLUDED_HOURS_PER_TICKET_REMOTE', 1.0); define('INCLUDED_HOURS_PER_TICKET_ONSITE', 2.0); }
if (!function_exists('lookupUserPermission')) { function lookupUserPermission($module) { return 3; } }   // IT-RT12: change_client_ticket asks whether the actor holds level 3 (to withdraw approvals on a move)
$run = function (string $file, string $key, array $post, array $g = []) {
    try { return sec_run($file, $key, $post, $g); } catch (\Throwable $e) { return 'threw:' . get_class($e); }
};
if (($argv[1] ?? '') === 'quick') {
    $GLOBALS['T_perm'] = ['module_support' => 2];
    sec_run('agent/post/ticket.php', 'quick_status_ticket', ['quick_status_ticket' => 1, 'csrf_token' => 't', 'ticket_id' => 70, 'ticket_status_id' => 9], ['session_user_id' => 10, 'client_id' => 1]);
    exit;
}
sec_reset_fixture();
$GLOBALS['T_perm'] = ['module_support' => 2];
$GLOBALS['config_ticket_prefix'] = 'T'; $GLOBALS['config_ticket_from_name'] = 'x'; $GLOBALS['config_ticket_from_email'] = 'x@example.test'; $GLOBALS['config_base_url'] = 'x.invalid';
foreach (['recurring_tickets', 'ticket_outtake_forms', 'ticket_statuses', 'contracts', 'ticket_replies', 'ticket_history'] as $t) { $q("DELETE FROM $t"); }

// ------------------------------------------------------------ IR25 / IR41: single Force on a legacy recurring row
$q("INSERT INTO recurring_tickets SET recurring_ticket_id = 1, recurring_ticket_subject = 'legacy', recurring_ticket_details = 'd', recurring_ticket_priority = 'Low', recurring_ticket_frequency = 'Daily', recurring_ticket_next_run = '2026-12-01', recurring_ticket_client_id = 1, recurring_ticket_created_by = 10, recurring_ticket_billable = 0");
$q("INSERT INTO recurring_tickets SET recurring_ticket_id = 2, recurring_ticket_subject = 'baddate', recurring_ticket_details = 'd', recurring_ticket_priority = 'Low', recurring_ticket_frequency = 'Monthly', recurring_ticket_next_run = '0000-00-00', recurring_ticket_client_id = 1, recurring_ticket_created_by = 10, recurring_ticket_billable = 0");
$next0 = (int) $one("SELECT config_ticket_next_number FROM settings WHERE company_id = 1");
foreach ([1, 2] as $rid) {
    $r = $run('agent/post/recurring_ticket.php', 'force_recurring_ticket', ['__get' => ['force_recurring_ticket' => $rid, 'csrf_token' => 't']], ['session_user_id' => 10, 'client_id' => 1]);
    $ok((int) $one("SELECT COUNT(*) FROM tickets") === 0 && $GLOBALS['T_queue'] === [], "IR25/41: Force on an unreadable recurring row #$rid raises no ticket and queues no mail ($r)");
    $ok((int) $one("SELECT config_ticket_next_number FROM settings WHERE company_id = 1") === $next0, "IR25/41: ...and does not burn a ticket number (#$rid)");
    $ok($GLOBALS['T_flash'] !== [] && $GLOBALS['T_flash'][0][1] === 'error', "IR25/41: ...and tells the technician why (#$rid)");
}

// ------------------------------------------------------------ IR22: 'counts as closed' status honours the outtake gate
$q("INSERT INTO ticket_statuses SET ticket_status_id = 1, ticket_status_name = 'New', ticket_status_color = '#000', ticket_status_active = 1");
$q("INSERT INTO ticket_statuses SET ticket_status_id = 9, ticket_status_name = 'Completed', ticket_status_color = '#000', ticket_status_active = 1, ticket_status_closes_ticket = 1");
$q("INSERT INTO tickets SET ticket_id = 70, ticket_prefix = 'T', ticket_number = 70, ticket_subject = 's', ticket_details = 'd', ticket_status = 1, ticket_client_id = 1, ticket_contact_id = 0");
$q("INSERT INTO ticket_outtake_forms SET outtake_ticket_id = 70");   // unsigned
$ok(ticketStatusClosesTicket($mysqli, 9) && ticketStatusClosesTicket($mysqli, 4) && ticketStatusClosesTicket($mysqli, 5) && !ticketStatusClosesTicket($mysqli, 1), 'IR22: ticketStatusClosesTicket: Resolved, Closed and counts-as-closed statuses close; New does not');
$r = $run('agent/post/ticket.php', 'edit_ticket_status', ['edit_ticket_status' => 1, 'csrf_token' => 't', 'ticket_id' => 70, 'ticket_status_id' => 9, 'client_id' => 1], ['session_user_id' => 10, 'client_id' => 1]);
$ok($one("SELECT ticket_closed_at FROM tickets WHERE ticket_id = 70") === null && (int) $one("SELECT ticket_status FROM tickets WHERE ticket_id = 70") === 1, "IR22: edit_ticket_status to a counts-as-closed status is refused while an outtake form is unsigned ($r)");
// quick_status_ticket answers with JSON and exit()s, so it runs in a child process
$childOut = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' quick 2>&1');
$ok(str_contains($childOut, 'Cannot resolve ticket - there is an unsigned outtake form') && $one("SELECT ticket_closed_at FROM tickets WHERE ticket_id = 70") === null && (int) $one("SELECT ticket_status FROM tickets WHERE ticket_status = 9 OR ticket_id = 70 LIMIT 1") === 1, 'IR22: quick_status_ticket likewise (' . trim($childOut) . ')');
// once the outtake is signed the same status change goes through
$q("UPDATE ticket_outtake_forms SET outtake_signed_at = NOW() WHERE outtake_ticket_id = 70");
$r = $run('agent/post/ticket.php', 'edit_ticket_status', ['edit_ticket_status' => 1, 'csrf_token' => 't', 'ticket_id' => 70, 'ticket_status_id' => 9, 'client_id' => 1], ['session_user_id' => 10, 'client_id' => 1]);
$ok((int) $one("SELECT ticket_status FROM tickets WHERE ticket_id = 70") === 9, "IR22: with the outtake signed the counts-as-closed status is applied ($r)");
$q("UPDATE tickets SET ticket_status = 1, ticket_closed_at = NULL, ticket_resolved_at = NULL WHERE ticket_id = 70");

// ------------------------------------------------------------ IR35: allowance usage follows the ticket's current department
$q("INSERT INTO contracts SET contract_id = 5, contract_name = 'A plan', contract_status = 'Active', contract_type = 'Support', contract_client_id = 1, contract_support_hours_included_remote = 10");
$q("INSERT INTO tickets SET ticket_id = 80, ticket_prefix = 'T', ticket_number = 80, ticket_subject = 'a', ticket_details = 'd', ticket_status = 1, ticket_client_id = 1, ticket_contract_id = 5, ticket_delivery_method = 'Remote', ticket_created_at = NOW()");
$q("INSERT INTO tickets SET ticket_id = 81, ticket_prefix = 'T', ticket_number = 81, ticket_subject = 'b', ticket_details = 'd', ticket_status = 1, ticket_client_id = 1, ticket_contract_id = 5, ticket_delivery_method = 'Remote', ticket_created_at = NOW()");
$u = getContractIncludedIssuesUsage($mysqli, 5);
$ok(abs($u['remote']['used'] - 2 * INCLUDED_HOURS_PER_TICKET_REMOTE) < 0.001, 'IR35: two tickets in the contract\'s department count (' . $u['remote']['used'] . ' h)');
$q("UPDATE tickets SET ticket_client_id = 2 WHERE ticket_id = 81");   // moved to Dept B (what change_client_ticket does)
$u = getContractIncludedIssuesUsage($mysqli, 5);
$ok(abs($u['remote']['used'] - INCLUDED_HOURS_PER_TICKET_REMOTE) < 0.001, 'IR35: a ticket moved to another department no longer draws on the old department\'s contract (' . $u['remote']['used'] . ' h)');
$q("INSERT INTO contracts SET contract_id = 6, contract_name = 'Global', contract_status = 'Active', contract_type = 'Support', contract_client_id = NULL, contract_support_hours_included_remote = 10");
$q("UPDATE tickets SET ticket_contract_id = 6 WHERE ticket_id = 81");
$u = getContractIncludedIssuesUsage($mysqli, 6);
$ok(abs($u['remote']['used'] - INCLUDED_HOURS_PER_TICKET_REMOTE) < 0.001, 'IR35: a contract with no department still counts its tickets');
// change_client_ticket detaches a contract that belongs to the old department
$q("UPDATE tickets SET ticket_contract_id = 5, ticket_client_id = 1, ticket_contact_id = 0 WHERE ticket_id = 80");
$q("INSERT INTO contacts SET contact_id = 301, contact_name = 'B1', contact_client_id = 2");
$r = $run('agent/post/ticket.php', 'change_client_ticket', ['change_client_ticket' => 1, 'csrf_token' => 't', 'ticket_id' => 80, 'new_client_id' => 2, 'new_contact_id' => 301], ['session_user_id' => 10, 'client_id' => 0, 'session_is_admin' => true]);
$ok((int) $one("SELECT ticket_client_id FROM tickets WHERE ticket_id = 80") === 2 && $one("SELECT ticket_contract_id FROM tickets WHERE ticket_id = 80") === null, "IR35: change_client_ticket detaches the old department's contract ($r)");

// ------------------------------------------------------------ IR40: the cron Comet block reads its settings from the stable settings row
$src = (string) file_get_contents(SECAUTHZ_ROOT . '/cron/cron.php');
$a = strpos($src, "\$config_comet_enabled    = ");
$b = strpos($src, "// Devices that have gone quiet entirely");
$ok($a !== false && $b !== false && $a < $b, 'IR40: found the Comet cron block');
$block = substr($src, $a, $b - $a) . "\n}\n";   // (the loop's closing brace sits after the 'missed' lookup in the source)
$block = str_replace("require_once dirname(__DIR__) . '/includes/comet.php';", '', $block);
$block = substr($block, 0, strrpos($block, '}') ) . "\n    \$GLOBALS['T_comet_missed_called'] = true;\n}\n";
if (!function_exists('decryptSetting')) { function decryptSetting($v) { return (string) $v; } }
function comet_verify_tls_enabled() { return false; }
function comet_get_session_key() { return 'k'; }
function comet_start_session() {}
function comet_get_jobs_recent() { $GLOBALS['T_comet_jobs_polled'] = true; return []; }
function cronNewestJobPerDevice(array $j) { return $j; }
function comet_process_job($j) { return ['action' => 'none']; }
$GLOBALS['T_applog'] = [];
function logApp($c, $l, $m) { $GLOBALS['T_applog'][] = [$c, $l, $m]; }
$row = null;   // what cron.php's loops leave behind
$settings_row = ['config_comet_enabled' => 1, 'config_comet_server_url' => 'https://comet.invalid', 'config_comet_totp_secret' => '', 'config_comet_admin_user' => 'a', 'config_comet_admin_pass' => '', 'config_comet_auto_ticket' => 0];
try { eval($block); } catch (\Throwable $e) { echo 'INFO ' . get_class($e) . ': ' . $e->getMessage() . "\n"; }
$ok(!empty($GLOBALS['T_comet_jobs_polled']), 'IR40: with $row null and Comet enabled in the settings row, the cron poll runs');
$ok((bool) array_filter($GLOBALS['T_applog'], fn ($l) => $l[1] === 'warning' && str_contains($l[2], 'TLS certificate verification is OFF')), 'IR40: the TLS-off warning fires');

// ------------------------------------------------------------ IR42: a ticket_failed alert stays in the New view, the counts and the dashboards' filters
require_once SECAUTHZ_ROOT . '/includes/alerts_central.php';
foreach (['rmm_alerts', 'rmm_integrations'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO rmm_integrations SET id = 1, name = 'Tactical', type = 'tactical'");
$q("INSERT INTO rmm_alerts SET id = 1, integration_id = 1, client_id = 1, tactical_alert_id = 'x1', severity = 'critical', status = 'ticket_failed', message = 'disk full'");
$q("INSERT INTO rmm_alerts SET id = 2, integration_id = 1, client_id = 1, tactical_alert_id = 'x2', severity = 'warning', status = 'new', message = 'cpu'");
$f = alertsCentralFilters([]);
$ok($f['status'] === 'new', 'IR42: the Alerts default view is the New view');
$got = alertsCentralFetch($mysqli, $f, null);
$list = $got['alerts'] ?? $got;
$ids = array_map(fn ($a) => (int) $a['id'], is_array($list) ? $list : []);
sort($ids);
$ok($ids === [1, 2], 'IR42: the ticket_failed alert is listed in the default view (' . implode(',', $ids) . ')');
$row1 = array_values(array_filter(is_array($list) ? $list : [], fn ($a) => (int) $a['id'] === 1))[0] ?? [];
$ok(($row1['status'] ?? '') === 'new' && !empty($row1['auto_ticket_failed']), 'IR42: it shows as New with the auto_ticket_failed marker (retry via the Ticket button)');
$c = alertsCentralCounts($mysqli, null);
$ok($c['rmm']['new'] === 2 && $c['rmm']['crit_open'] === 1, 'IR42: the New and Critical-open counts include it (new=' . $c['rmm']['new'] . ', crit=' . $c['rmm']['crit_open'] . ')');
$f = alertsCentralFilters(['status' => 'active']);
$got = alertsCentralFetch($mysqli, $f, null);
$ok(count($got['alerts'] ?? $got) === 2, 'IR42: the combined New + acknowledged view includes it');
$ok(alertsCentralOpenCriticalCount($mysqli, null) === 1, 'IR42: the sidebar critical badge counts it');

// ------------------------------------------------------------ IR20: project task completion paths respect a pending approval
require_once SECAUTHZ_ROOT . '/includes/project_tasks.php';
foreach (['task_approvals', 'tasks'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO tasks SET task_id = 90, task_name = 'needs approval', task_ticket_id = 70, task_progress = 0");
$q("INSERT INTO tasks SET task_id = 91, task_name = 'free', task_ticket_id = 70, task_progress = 0");
$q("INSERT INTO task_approvals SET approval_task_id = 90, approval_status = 'pending'");
$ok(projectTaskDoneBlocked($mysqli, 90) && !projectTaskDoneBlocked($mysqli, 91), 'IR20: projectTaskDoneBlocked: pending approval blocks, no approval does not');
$_POST = ['status' => 'Done', 'status_orig' => 'To Do'];
projectTaskApplyPostedExtras($mysqli, 90, 0, 10, false);
$ok($one("SELECT task_completed_at FROM tasks WHERE task_id = 90") === null, 'IR20: the project task form cannot complete a task with a pending approval');
projectTaskApplyPostedExtras($mysqli, 91, 0, 10, false);
$ok($one("SELECT task_completed_at FROM tasks WHERE task_id = 91") !== null, 'IR20: ...and still completes a task without one');
require_once SECAUTHZ_ROOT . '/includes/project_task_extras.php';
$q("UPDATE task_approvals SET approval_status = 'declined' WHERE approval_task_id = 90");
projectTaskSetDone($mysqli, 90, true, 10);
$ok($one("SELECT task_completed_at FROM tasks WHERE task_id = 90") === null, 'IR20: projectTaskSetDone refuses a task with a declined approval');
$q("UPDATE task_approvals SET approval_status = 'approved' WHERE approval_task_id = 90");
projectTaskSetDone($mysqli, 90, true, 10);
$ok($one("SELECT task_completed_at FROM tasks WHERE task_id = 90") !== null, 'IR20: once approved it can be completed');

exit($T_fails ? 1 : 0);
