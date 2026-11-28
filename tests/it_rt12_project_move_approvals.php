<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 lane D: moving a project to another department re-keys the client approval links of its project-only tasks (the old department's contact could still approve with
 * the e-mailed link), tells the agent and audits it; an edit that keeps the department touches nothing. Scratch DB, handler in a child process. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'projects', 'task_approvals', 'user_client_permissions', 'users', 'clients', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r12p.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO projects SET project_id = 5, project_name = 'P', project_client_id = 1");
$db->query("INSERT INTO tasks SET task_id = 50, task_name = 'proj-only', task_project_id = 5, task_ticket_id = 0");
$db->query("INSERT INTO tasks SET task_id = 51, task_name = 'on a ticket', task_project_id = 5, task_ticket_id = 9");
$db->query("INSERT INTO task_approvals SET approval_id = 500, approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'oldkeyP', approval_task_id = 50");
$db->query("INSERT INTO task_approvals SET approval_id = 510, approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'ticketkey', approval_task_id = 51");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$run = function (int $client, int $level = 2) { putenv("RT12_LEVEL=$level"); $r = rtB_run('agent/post/project.php', [], ['edit_project' => 1, 'csrf_token' => 'x', 'project_id' => 5, 'name' => 'P', 'description' => '', 'due_date' => '', 'project_manager' => 0, 'client_id' => $client], 1, true, ['tests/support/rt12_stub_move.php']); putenv('RT12_LEVEL'); return $r; };
$r = $run(1);
dsF_ok((string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = 500") === 'oldkeyP', '1: an edit that keeps the department re-keys nothing (' . ($r['outcome'] ?? '?') . ')');
$r = $run(2, 2);   // IT-RT15: a level-2 mover cannot move a project whose project-only task has a PENDING client approval (the sign-off rule); an answered one is re-keyed
dsF_ok((int) $val("SELECT project_client_id FROM projects WHERE project_id = 5") === 1 && (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = 500") === 'oldkeyP' && str_contains(json_encode($r['logs'] ?? []), 'without the level-3 permission'), '2a: IT-RT15: level 2: the project stays in department A, the approval is untouched, the refusal is audited (' . ($r['outcome'] ?? '?') . ')');
$db->query("UPDATE task_approvals SET approval_status = 'approved' WHERE approval_id = 500");
$r = $run(2, 2);
$k = (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = 500");
dsF_ok((int) $val("SELECT project_client_id FROM projects WHERE project_id = 5") === 2 && $k !== 'oldkeyP' && strlen($k) === 32, '2a2: once the approval is answered a level-2 move goes through and the approval link has a new 32-character key (' . ($r['outcome'] ?? '?') . ')');
dsF_ok((string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = 510") === 'ticketkey', '2b: a task that belongs to a TICKET is left alone (the ticket move handles those)');
dsF_ok(str_contains(json_encode($r['logs'] ?? []), 're-keyed'), '2c: the move is audited');
$db->query("UPDATE task_approvals SET approval_status = 'pending' WHERE approval_id = 500");

// IT-RT13: a level-3 mover withdraws the pending project-only approvals nobody can answer (one audit row each); asking again then works
$db->query("UPDATE projects SET project_client_id = 1 WHERE project_id = 5");
$r = $run(2, 3);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = 500") === 0 && (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = 510") === 1, '3a: level 3: the pending project-only approval is withdrawn, the ticket task\'s is not touched (' . ($r['outcome'] ?? '?') . ')');
dsF_ok(substr_count(json_encode($r['logs'] ?? []), 'withdrew client approval #500') === 1 && str_contains(json_encode($r['flashes'] ?? []), 'withdrawn'), '3b: audited by id and the agent is told (' . substr(json_encode($r['logs'] ?? []), 0, 160) . ')');
dsF_done();
