<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 IT-TENANT (task edit): every task handler resolves the department through the ticket AND the project; template tasks are admin-only (scratch DB). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$clean = function () use ($db) { foreach (['tasks', 'tickets', 'projects', 'task_templates', 'user_client_permissions', 'users', 'task_approvals'] as $t) { $db->query("DELETE FROM $t"); } };
$clean();
// IT-RT3-APPROVER-LEVEL: the named approver needs Tickets level 2 (role 2 here) or an administrator role (role 1); role 3 is level 1
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1"); $db->query("INSERT INTO user_roles SET role_id = 2, role_name = 'tech'"); $db->query("INSERT INTO user_roles SET role_id = 3, role_name = 'acct'");
$db->query("INSERT INTO user_role_permissions SET user_role_id = 2, module_id = 1, user_role_permission_level = 2"); $db->query("INSERT INTO user_role_permissions SET user_role_id = 3, module_id = 1, user_role_permission_level = 1");
$db->query("INSERT INTO users SET user_id = 5, user_name = 'restricted', user_email = 'r@example.test'");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_subject = 'own'");
$db->query("INSERT INTO tickets SET ticket_id = 2, ticket_client_id = 2, ticket_subject = 'foreign'");
$db->query("INSERT INTO projects SET project_id = 7, project_name = 'pb', project_client_id = 2");
$db->query("INSERT INTO projects SET project_id = 8, project_name = 'pa', project_client_id = 1");
$db->query("INSERT INTO tasks SET task_id = 11, task_name = 'own-task', task_ticket_id = 1");
$db->query("INSERT INTO tasks SET task_id = 12, task_name = 'foreign-task', task_ticket_id = 2");
$db->query("INSERT INTO tasks SET task_id = 13, task_name = 'foreign-project-task', task_ticket_id = 0, task_project_id = 7");
$db->query("INSERT INTO tasks SET task_id = 14, task_name = 'own-project-task', task_ticket_id = 0, task_project_id = 8");
$db->query("INSERT INTO task_templates SET task_template_id = 21, task_template_name = 'tpl', task_template_ticket_template_id = 1, task_template_order = 1");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$name = fn(int $id) => $db->query("SELECT task_name FROM tasks WHERE task_id = $id")->fetch_row()[0] ?? 'GONE';
$done = fn(int $id) => $db->query("SELECT task_completed_at IS NOT NULL FROM tasks WHERE task_id = $id")->fetch_row()[0];
$pre = ['tests/support/rtB_stub_task.php'];
$run = fn(array $g, array $p = [], int $u = 5, bool $admin = false) => rtB_run('agent/post/task.php', $g, $p, $u, $admin, $pre);
$edit = fn(int $id) => ['edit_ticket_task' => 1, 'csrf_token' => 'x', 'task_id' => $id, 'name' => 'HACKED', 'order' => 0, 'completion_estimate' => 0];

$r = $run([], $edit(13));
dsF_ok($r['outcome'] === 'denied' && $name(13) === 'foreign-project-task', 'edit_ticket_task: foreign project-only task is denied');
$r = $run([], $edit(12));
dsF_ok($r['outcome'] === 'denied' && $name(12) === 'foreign-task', 'edit_ticket_task: foreign ticket task is denied');
$run([], $edit(14));
dsF_ok($name(14) === 'HACKED', 'edit_ticket_task: own-department project-only task still editable');
$run([], $edit(11));
dsF_ok($name(11) === 'HACKED', 'edit_ticket_task: own-department ticket task still editable');
$r = $run([], $edit(99999));
dsF_ok(($r['flashes'][0][1] ?? '') === 'That task no longer exists', 'edit_ticket_task: missing task is an error');
$run([], $edit(13), 1, true);
dsF_ok($name(13) === 'HACKED', 'edit_ticket_task: admin can still edit');

$tpl = ['edit_ticket_template_task' => 1, 'csrf_token' => 'x', 'task_template_id' => 21, 'name' => 'RENAMED', 'order' => 0, 'completion_estimate' => 0];
$tn = fn() => $db->query("SELECT task_template_name FROM task_templates WHERE task_template_id = 21")->fetch_row()[0];
$r = $run([], $tpl);
dsF_ok($r['outcome'] === 'denied' && $tn() === 'tpl', 'edit_ticket_template_task: non-admin technician is denied (global template)');
$run([], $tpl, 1, true);
dsF_ok($tn() === 'RENAMED', 'edit_ticket_template_task: admin can edit');

// complete / undo on a foreign project-only task
foreach ([['complete_task', 13], ['undo_complete_task', 13]] as [$k, $id]) {
    $db->query("UPDATE tasks SET task_completed_at = " . ($k === 'undo_complete_task' ? 'NOW()' : 'NULL') . " WHERE task_id = $id");
    $before = (int) $done($id);
    $r = $run([$k => $id, 'csrf_token' => 'x']);
    dsF_ok($r['outcome'] === 'denied' && (int) $done($id) === $before, "$k: foreign project-only task is denied");
}
$r = $run(['complete_task' => 14, 'csrf_token' => 'x']);
dsF_ok((int) $done(14) === 1, 'complete_task: own project-only task still completes');
$r = $run(['complete_task' => 99999, 'csrf_token' => 'x']);
dsF_ok(($r['flashes'][0][1] ?? '') === 'That task no longer exists', 'complete_task: missing task is an error');
$n0 = (int) $db->query("SELECT COUNT(*) FROM tasks")->fetch_row()[0];
$r = $run([], ['add_task' => 1, 'csrf_token' => 'x', 'ticket_id' => 99999, 'name' => 'orphan']);
dsF_ok((int) $db->query("SELECT COUNT(*) FROM tasks")->fetch_row()[0] === $n0, 'add_task: unknown ticket creates nothing');
$r = $run([], ['add_task' => 1, 'csrf_token' => 'x', 'ticket_id' => 2, 'name' => 'x']);
dsF_ok($r['outcome'] === 'denied' && (int) $db->query("SELECT COUNT(*) FROM tasks")->fetch_row()[0] === $n0, 'add_task: foreign ticket is denied');
// specific approver eligibility (IT-TENANT-10 follow-up): active agent with a role who can open the task's department
$mk = fn(int $id, int $type, int $status, int $role) => $db->query("INSERT INTO users SET user_id = $id, user_name = 'u$id', user_email = 'u$id@example.test', user_type = $type, user_status = $status, user_role_id = $role");
$mk(30, 1, 0, 2); $mk(31, 2, 1, 0); $mk(32, 1, 1, 0); $mk(33, 1, 1, 2); $mk(34, 1, 1, 2); $mk(35, 1, 1, 2); $mk(36, 1, 1, 3); $mk(37, 1, 1, 1);
$db->query("INSERT INTO user_client_permissions SET user_id = 33, client_id = 2");
$db->query("INSERT INTO user_client_permissions SET user_id = 34, client_id = 1");
$cnt = fn() => (int) $db->query("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 11")->fetch_row()[0];
$spec = fn(int $u) => ['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => 11, 'approval_scope' => 'internal', 'approval_type' => 'specific', 'approval_required_user_id' => $u];
foreach ([30 => 'disabled agent', 31 => 'portal login', 32 => 'service account (no role)', 33 => 'agent without access to the department'] as $u => $why) {
    $n = $cnt(); $run([], $spec($u));
    dsF_ok($cnt() === $n, "approver: $why is refused");
}
$n = $cnt(); $run([], $spec(34)); dsF_ok($cnt() === $n + 1, 'approver: an agent with access to the department is accepted');
$n = $cnt(); $run([], $spec(35)); dsF_ok($cnt() === $n + 1, 'approver: an unrestricted agent is accepted');
$n = $cnt(); $run([], $spec(36)); dsF_ok($cnt() === $n, 'approver (IT-RT3): an agent whose role has Tickets level 1 can never press Approve, so is refused');
$n = $cnt(); $run([], $spec(37)); dsF_ok($cnt() === $n + 1, 'approver (IT-RT3): an administrator role is accepted');
$n = (int) $db->query("SELECT COUNT(*) FROM task_approvals")->fetch_row()[0];
$r = $run([], ['task_id' => 99999] + $spec(34));
dsF_ok(($r['flashes'][0][1] ?? '') === 'Cannot find that task' && (int) $db->query("SELECT COUNT(*) FROM task_approvals")->fetch_row()[0] === $n, 'add approver: a missing task is refused before any field is read');
$db->query("DELETE FROM task_approvals");
$clean();
foreach (['modules', 'user_role_permissions', 'user_roles'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
