<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 IT-TENANT (task edit): every task handler resolves the department through the ticket AND the project; template tasks are admin-only (scratch DB). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$clean = function () use ($db) { foreach (['tasks', 'tickets', 'projects', 'task_templates', 'user_client_permissions', 'users'] as $t) { $db->query("DELETE FROM $t"); } };
$clean();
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
$clean();
dsF_done();
