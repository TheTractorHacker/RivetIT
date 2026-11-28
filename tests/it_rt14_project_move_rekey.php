<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane D: (1) move_project_task to a project of ANOTHER department re-keys the client approval links of the moved task (and its subtasks) - the old department's contact
 * could approve with the e-mailed key - level 3 withdraws the pending ones, level 2 keeps them; a move inside one department keeps its links. (2) edit_project to "no department"
 * by a level-3 mover withdraws the pending approvals and does not tell him "only a level-3 user withdraws". Scratch DB, handlers in child processes. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'projects', 'project_milestones', 'task_approvals', 'user_client_permissions', 'users', 'clients', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r14p.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO projects SET project_id = 5, project_name = 'P-A', project_client_id = 1");
$db->query("INSERT INTO projects SET project_id = 6, project_name = 'P-B', project_client_id = 2");
$db->query("INSERT INTO projects SET project_id = 7, project_name = 'P-A2', project_client_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$seed = function () use ($db): void {
    foreach (['tasks', 'task_approvals', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
    $db->query("UPDATE projects SET project_client_id = 1 WHERE project_id = 5");
    $db->query("INSERT INTO tasks SET task_id = 50, task_name = 'proj-only', task_project_id = 5, task_ticket_id = 0");
    $db->query("INSERT INTO task_approvals SET approval_id = 500, approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'oldkeyP', approval_task_id = 50");
    $db->query("INSERT INTO task_approvals SET approval_id = 501, approval_scope = 'client', approval_type = 'technical', approval_status = 'approved', approval_created_by = 1, approval_url_key = 'oldkeyQ', approval_task_id = 50");
};
$mv = function (int $target, int $level) {
    putenv("RT12_LEVEL=$level");
    $r = rtB_run('agent/post/task.php', [], ['move_project_task' => 1, 'csrf_token' => 'x', 'task_id' => 50, 'target_project_id' => $target, 'target_milestone_id' => 0], 1, true, ['tests/support/rt14_stub_task.php']);
    putenv('RT12_LEVEL');
    return $r;
};
// 1: other department, level 2. IT-RT15: refused while the task has a PENDING client approval (the sign-off rule); with only answered approvals it moves and is re-keyed
$seed(); $r = $mv(6, 2);
dsF_ok((int) $val("SELECT task_project_id FROM tasks WHERE task_id = 50") === 5 && (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = 500") === 'oldkeyP' && str_contains(json_encode($r['logs'] ?? []), 'without the level-3 permission'), '1a: IT-RT15: level 2 with a pending approval: the task stays, the approval is untouched, audited (' . ($r['outcome'] ?? '?') . ')');
$seed(); $db->query("UPDATE task_approvals SET approval_status = 'approved' WHERE approval_id = 500"); $r = $mv(6, 2);
dsF_ok((int) $val("SELECT task_project_id FROM tasks WHERE task_id = 50") === 6 && (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = 500") !== 'oldkeyP' && (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = 501") !== 'oldkeyQ', '1b: with only answered approvals a level-2 move goes through and both approval links (answered) have new keys');
// 2: level 3 withdraws the pending one
$seed(); $r = $mv(6, 3);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = 500") === 0 && (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = 501") === 1 && str_contains(json_encode($r['logs'] ?? []), 'withdrew client approval #500'), '2: level 3 withdraws the pending approval (audited by id), the answered one stays re-keyed');
// 3: same department: untouched
$seed(); $r = $mv(7, 3);
dsF_ok((int) $val("SELECT task_project_id FROM tasks WHERE task_id = 50") === 7 && (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = 500") === 'oldkeyP', '3: a move inside one department leaves the approval links alone');
// 4: edit_project to "no department", level 3
$seed();
putenv('RT12_LEVEL=3');
$r = rtB_run('agent/post/project.php', [], ['edit_project' => 1, 'csrf_token' => 'x', 'project_id' => 5, 'name' => 'P', 'description' => '', 'due_date' => '', 'project_manager' => 0, 'client_id' => 0], 1, true, ['tests/support/rt12_stub_move.php']);
putenv('RT12_LEVEL');
$fl = json_encode($r['flashes'] ?? []);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = 500") === 0 && !str_contains($fl, 'only a level-3'), '4: a level-3 move to "no department" withdraws the pending approval and does not say "only a level-3 user withdraws" (' . substr($fl, 0, 200) . ')');
dsF_done();
