<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane A: client/post.php approve_ticket_task, the REAL handler block (secauthz harness): approving a PROJECT task (no ticket) wrote a 'Ticket' notice that said "ticket task" and
 * linked ticket.php?ticket_id=0; an unknown approval read the row before checking it existed. Scratch DB only. */
require __DIR__ . '/secauthz_bootstrap.php';
sec_fn(['nullable_htmlentities']);
sec_reset_fixture();
foreach (['tasks', 'task_approvals', 'notifications'] as $t) { $q("DELETE FROM $t"); }
$q("DELETE FROM tickets"); $q("DELETE FROM projects"); $q("INSERT INTO tickets SET ticket_id = 55, ticket_client_id = 1, ticket_prefix = 'T', ticket_number = 5, ticket_subject = 's', ticket_details = 'd', ticket_status = 1"); $q("INSERT INTO projects SET project_id = 77, project_name = 'P', project_client_id = 1");   // IT-RT16: the portal answer checks the task's department against the session's
$q("INSERT INTO tasks SET task_id = 801, task_name = 'Project task', task_ticket_id = 0, task_project_id = 77");
$q("INSERT INTO tasks SET task_id = 802, task_name = 'Ticket task', task_ticket_id = 55, task_project_id = 0");
$q("INSERT INTO task_approvals SET approval_id = 901, approval_task_id = 801, approval_url_key = 'k1', approval_status = 'pending', approval_scope = 'client', approval_type = 'any', approval_created_by = 10");
$q("INSERT INTO task_approvals SET approval_id = 902, approval_task_id = 802, approval_url_key = 'k2', approval_status = 'pending', approval_scope = 'client', approval_type = 'any', approval_created_by = 10");
$g = ['session_client_id' => 1, 'session_contact_id' => 3, 'session_user_id' => 23, 'session_contact_email' => 'p@a.example'];
$notes = fn() => mysqli_fetch_all($q("SELECT notification_type, notification, notification_action FROM notifications ORDER BY notification_id"), MYSQLI_ASSOC);
$r = sec_run('client/post.php', 'approve_ticket_task', ['__get' => ['approve_ticket_task' => 801, 'approval_id' => 901, 'approval_url_key' => 'k1', 'csrf_token' => 't']], $g);
$n = $notes();
$ok(count($n) === 1 && $n[0]['notification_type'] === 'Ticket' && str_contains($n[0]['notification'], 'project task') && !str_contains((string) $n[0]['notification_action'], 'ticket_id=0') && str_contains((string) $n[0]['notification_action'], 'project_id=77'), "project task: a 'Ticket'-type notice (the type every push category maps; IT-RT15) linking the project, not ticket 0 (" . json_encode($n) . ") [$r]");
$q("DELETE FROM notifications");
sec_run('client/post.php', 'approve_ticket_task', ['__get' => ['approve_ticket_task' => 802, 'approval_id' => 902, 'approval_url_key' => 'k2', 'csrf_token' => 't']], $g);
$n = $notes();
$ok(count($n) === 1 && $n[0]['notification_type'] === 'Ticket' && str_contains((string) $n[0]['notification_action'], 'ticket_id=55'), 'ticket task: unchanged, a Ticket notice linking ticket 55');
$q("DELETE FROM notifications");
$before = error_reporting(E_ALL); $warn = 0;
set_error_handler(function () use (&$warn) { $warn++; return true; });
$r = sec_run('client/post.php', 'approve_ticket_task', ['__get' => ['approve_ticket_task' => 801, 'approval_id' => 999, 'approval_url_key' => 'nope', 'csrf_token' => 't']], $g);
restore_error_handler();
$ok(str_starts_with($r, 'redirect') && count($notes()) === 0 && $warn === 0, "unknown approval: refused before the row is read, no notice, no PHP warning ($r, $warn warnings)");
$q("DELETE FROM tasks"); $q("DELETE FROM task_approvals"); $q("DELETE FROM notifications");
exit($T_fails ? 1 : 0);
