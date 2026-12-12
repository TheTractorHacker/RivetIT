<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 lane D: the guest approval notification stores the RAW task name (no &#039; entities) and a project-only task (no ticket) says "Guest approved task X" and links to
 * its project, not to "ticket 0"; the guest page hides the empty Subject/State/Priority block when there is no ticket. */
require __DIR__ . '/secauthz_bootstrap.php';
function getIP() { return '203.0.113.9'; }
function nullable_htmlentities($v) { return htmlentities((string) $v, ENT_QUOTES, 'UTF-8'); }
sec_reset_fixture();
$q("DELETE FROM user_roles WHERE role_id = 991"); $q("INSERT INTO user_roles SET role_id = 991, role_name = 'rt16 admin', role_is_admin = 1"); $q("DELETE FROM users WHERE user_id = 90"); $q("INSERT INTO users SET user_id = 90, user_name = 'Boss', user_email = 'boss@msp.example', user_password = 'x', user_type = 1, user_role_id = 991");   // IT-RT16: an approval asked by a level-2 user cannot be answered through the guest link: the requester here is a level-3 administrator
foreach (['task_approvals', 'tasks', 'notifications'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO tasks SET task_id = 5, task_name = \"Fix O'Neil's <b>box</b>\", task_ticket_id = 0, task_project_id = 42");
$q("INSERT INTO task_approvals SET approval_id = 7, approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 90, approval_url_key = 'k3y', approval_task_id = 5");
sec_run('guest/guest_post.php', 'approve_ticket_task', ['__get' => ['approve_ticket_task' => 5, 'approval_id' => 7, 'approval_url_key' => 'k3y']]);
$n = mysqli_fetch_assoc($q("SELECT notification, notification_action FROM notifications ORDER BY notification_id DESC LIMIT 1")) ?: [];
$ok(($n['notification'] ?? '') === "Guest approved task Fix O'Neil's <b>box</b>", 'project-only task: the notification is plain text with the raw name, no "ticket" (' . ($n['notification'] ?? '-') . ')');
$ok(($n['notification_action'] ?? '') === 'project_details.php?project_id=42', 'and it links to the project, not ticket.php?ticket_id=0 (' . ($n['notification_action'] ?? '-') . ')');
$page = (string) file_get_contents(dirname(__DIR__) . '/guest/guest_approve_ticket_task.php');
$ok(str_contains($page, 'if ($ticket_number > 0) {') && strpos($page, 'if ($ticket_number > 0) {') < strpos($page, '<strong>Subject:</strong>'), 'the guest page shows the Subject/State/Priority block only for a task that has a ticket');
exit($T_fails ? 1 : 0);
