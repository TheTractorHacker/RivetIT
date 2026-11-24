<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT3-TASK-ACCESS / TICKET-TASKS / project-exists / order: one department rule for every task entry point (scratch DB, real enforceClientAccess). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$tables = ['tasks', 'tickets', 'projects', 'project_milestones', 'task_approvals', 'user_client_permissions', 'users', 'ticket_statuses', 'ticket_replies'];
$clean = function () use ($db, $tables) { foreach ($tables as $t) { $db->query("DELETE FROM $t"); } };
$clean();
$db->query("INSERT INTO users SET user_id = 5, user_name = 'tech_a', user_email = 'a@example.test'");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$db->query("INSERT INTO projects SET project_id = 2, project_name = 'deptB', project_client_id = 2");
$db->query("INSERT INTO projects SET project_id = 3, project_name = 'deptA', project_client_id = 1");
$db->query("INSERT INTO project_milestones SET milestone_project_id = 2, milestone_name = 'ZQB_milestone'");
// global ticket (client 0) linked to Dept B project 2
$db->query("INSERT INTO tickets SET ticket_id = 3, ticket_client_id = 0, ticket_project_id = 2, ticket_subject = 'global'");
$db->query("INSERT INTO tasks SET task_id = 6, task_name = 'on-global', task_ticket_id = 3, task_order = 5");
$db->query("INSERT INTO task_approvals SET approval_scope = 'internal', approval_type = 'any', approval_status = 'pending', approval_created_by = 9, approval_url_key = 'k1', approval_task_id = 6");
$apr = (int) $db->insert_id;
// legacy mixed rows: Dept B ticket + Dept A project; and an orphan whose ticket was deleted
$db->query("INSERT INTO tickets SET ticket_id = 4, ticket_client_id = 2, ticket_subject = 'b'");
$db->query("INSERT INTO tasks SET task_id = 7, task_name = 'mixed', task_ticket_id = 4, task_project_id = 3");
$db->query("INSERT INTO tasks SET task_id = 50, task_name = 'orphan', task_ticket_id = 987654");
$db->query("INSERT INTO task_approvals SET approval_scope = 'internal', approval_type = 'any', approval_status = 'pending', approval_created_by = 9, approval_url_key = 'k2', approval_task_id = 50");
$oapr = (int) $db->insert_id;
$db->query("INSERT INTO tasks SET task_id = 51, task_name = 'orphan-project', task_ticket_id = 0, task_project_id = 424242");
$name = fn(int $id) => $db->query("SELECT task_name FROM tasks WHERE task_id = $id")->fetch_row()[0] ?? 'GONE';
$aprst = fn(int $id) => $db->query("SELECT approval_status FROM task_approvals WHERE approval_id = $id")->fetch_row()[0] ?? 'GONE';
$pre = ['tests/support/rtB_stub_task.php'];
$run = fn(array $g, array $p = [], int $u = 5, bool $admin = false) => rtB_run('agent/post/task.php', $g, $p, $u, $admin, $pre);
$edit = fn(int $id) => ['edit_ticket_task' => 1, 'csrf_token' => 'x', 'task_id' => $id, 'name' => 'EDITED', 'completion_estimate' => 0];

// ---- M5 / IT-RT3-TASK-ACCESS: a global ticket in a department project is global for every task handler
$r = $run([], $edit(6));
dsF_ok($r['outcome'] !== 'denied' && $name(6) === 'EDITED', 'global ticket in a Dept B project: edit_ticket_task works for tech_a, like complete_all/add_task always did');
$db->query("UPDATE tasks SET task_name = 'on-global' WHERE task_id = 6");
$r = $run(['complete_task' => 6, 'csrf_token' => 'x']);   // blocked only by the pending approval, not by a department bounce
dsF_ok($r['outcome'] !== 'denied', 'global ticket in a Dept B project: complete_task is not bounced to clients.php');
$r = $run(['approve_ticket_task' => 6, 'approval_id' => $apr, 'csrf_token' => 'x']);
dsF_ok($aprst($apr) === 'approved', 'global ticket in a Dept B project: approve_ticket_task keeps working (same rule as the per-task handlers)');
$code = 'function getFieldById($t, $id, $f) { global $mysqli; $r = mysqli_fetch_row(mysqli_query($mysqli, "SELECT $f FROM projects WHERE project_id = " . (int) $id)); return $r[0] ?? null; }'
    . 'function enforceClientAccess($c = null) {}'
    . 'function projectTaskClientAccessOk($mysqli, int $user_id, bool $is_admin, int $client_id): bool { if ($is_admin || $client_id === 0) return true; $any = mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM user_client_permissions WHERE user_id = $user_id LIMIT 1")); if (!$any) return true; return (bool) mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM user_client_permissions WHERE user_id = $user_id AND client_id = $client_id LIMIT 1")); }'
    . '$src = file_get_contents(' . var_export(dirname(__DIR__) . '/includes/project_tasks.php', true) . ');'
    . 'foreach (["projectTaskVisibleProjectId"] as $n) { preg_match("/^function " . $n . "\\\\(.*?^}/ms", $src, $m); eval($m[0]); }'
    . 'echo projectTaskVisibleProjectId($mysqli, 5, false, 2) . "," . projectTaskVisibleProjectId($mysqli, 5, false, 3) . "," . projectTaskVisibleProjectId($mysqli, 1, true, 2) . "," . projectTaskVisibleProjectId($mysqli, 5, false, 0);';
[$rc, $out] = rtB_run_code($code);
$out = str_replace('RT-FELL-THROUGH', '', $out);
dsF_ok(trim($out) === '0,3,2,0', "project shown for a task: another department's project is hidden from tech_a (got '" . trim($out) . "'), own/admin kept");
$d = (string) file_get_contents(dirname(__DIR__) . '/agent/modals/project/task_edit.php');
dsF_ok(str_contains($d, 'taskEnforceAccess($mysqli, $task_id)') && str_contains($d, 'projectTaskVisibleProjectId'), 'task_edit pop-up uses taskEnforceAccess and the visible-project rule (and 404s a missing task)');

// ---- legacy mixed ticket + project rows: every handler checks BOTH departments
$r = $run([], ['edit_project_task' => 1, 'csrf_token' => 'x', 'task_id' => 7, 'name' => 'HACK'] );
dsF_ok($r['outcome'] === 'denied' && $name(7) === 'mixed', 'mixed row (Dept B ticket + Dept A project): edit_project_task is denied for tech_a');
$r = $run(['delete_task' => 7, 'csrf_token' => 'x']);
dsF_ok($r['outcome'] === 'denied' && $name(7) === 'mixed', 'mixed row: delete_task is denied');
$r = $run([], ['delete_project_task' => 1, 'csrf_token' => 'x', 'task_id' => 7]);
dsF_ok($r['outcome'] === 'denied' && $name(7) === 'mixed', 'mixed row: delete_project_task is denied');

// ---- orphans (ticket or project deleted): nobody's department, administrator only
$r = $run([], $edit(50));
dsF_ok($name(50) === 'orphan', 'orphan task of a deleted ticket: edit_ticket_task refused for tech_a');
$r = $run(['approve_ticket_task' => 50, 'approval_id' => $oapr, 'csrf_token' => 'x']);
dsF_ok($aprst($oapr) === 'pending', 'orphan task: approve_ticket_task refused for tech_a');
$r = $run([], ['edit_project_task' => 1, 'csrf_token' => 'x', 'task_id' => 51, 'name' => 'HACK']);
dsF_ok($name(51) === 'orphan-project', 'orphan task of a deleted project: edit_project_task refused for tech_a');
$run([], $edit(50), 1, true);
dsF_ok($name(50) === 'EDITED', 'orphan task: an administrator can still reach it');

// ---- nonexistent project id (add_project_task / add_milestone / link_ticket_to_project)
$n0 = (int) $db->query("SELECT COUNT(*) FROM tasks")->fetch_row()[0];
$r = $run([], ['add_project_task' => 1, 'csrf_token' => 'x', 'project_id' => 999, 'name' => 'PLANTED']);
dsF_ok((int) $db->query("SELECT COUNT(*) FROM tasks")->fetch_row()[0] === $n0 && ($r['flashes'][0][1] ?? '') === 'Cannot find that project', 'add_project_task: an unknown project plants nothing');
$run([], ['add_project_task' => 1, 'csrf_token' => 'x', 'project_id' => 3, 'name' => 'ok']);
dsF_ok((int) $db->query("SELECT COUNT(*) FROM tasks")->fetch_row()[0] === $n0 + 1, 'add_project_task: an own-department project still works');
$prj = fn(array $p) => rtB_run('agent/post/project.php', [], $p + ['csrf_token' => 'x'], 5, false, ['tests/support/rtB_stub_ticket.php']);
$m0 = (int) $db->query("SELECT COUNT(*) FROM project_milestones")->fetch_row()[0];
$r = $prj(['add_milestone' => 1, 'project_id' => 999, 'name' => 'PLANTED', 'description' => '', 'due' => '', 'order' => 1]);
dsF_ok((int) $db->query("SELECT COUNT(*) FROM project_milestones")->fetch_row()[0] === $m0 && ($r['flashes'][0][1] ?? '') === 'Cannot find that project', 'add_milestone: an unknown project plants nothing');
$r = $prj(['add_milestone' => 1, 'project_id' => 2, 'name' => 'x', 'description' => '', 'due' => '', 'order' => 1]);
dsF_ok($r['outcome'] === 'denied' && (int) $db->query("SELECT COUNT(*) FROM project_milestones")->fetch_row()[0] === $m0, 'add_milestone: another department\'s project is still denied');
$r = $prj(['link_ticket_to_project' => 1, 'project_id' => 999, 'tickets' => [3]]);
dsF_ok(($r['flashes'][0][1] ?? '') === 'Cannot find that project', 'link_ticket_to_project: an unknown project is an error');
$r = $prj(['link_ticket_to_project' => 1, 'project_id' => 2, 'tickets' => [3]]);
dsF_ok($r['outcome'] === 'denied', 'link_ticket_to_project: another department\'s project is denied (client id passed explicitly)');

// IT-RT5: link_closed_ticket_to_project with an unknown project id (a project another department creates later) plants nothing
$db->query("INSERT INTO tickets SET ticket_id = 70, ticket_client_id = 1, ticket_number = 700070, ticket_subject = 'closed A'");
$r = $prj(['link_closed_ticket_to_project' => 1, 'project_id' => 777, 'ticket_number' => 700070]);
dsF_ok((int) $db->query("SELECT ticket_project_id FROM tickets WHERE ticket_id = 70")->fetch_row()[0] === 0 && ($r['flashes'][0][1] ?? '') === 'Cannot find that project', 'link_closed_ticket_to_project: an unknown project plants nothing');
$r = $prj(['link_closed_ticket_to_project' => 1, 'project_id' => 3, 'ticket_number' => 700070]);
dsF_ok((int) $db->query("SELECT ticket_project_id FROM tickets WHERE ticket_id = 70")->fetch_row()[0] === 3, 'link_closed_ticket_to_project: an own-department project still works');
$db->query("UPDATE tickets SET ticket_project_id = 0 WHERE ticket_id = 70");

// ---- ticket order is kept when the pop-up sends no order
$run([], $edit(6));
dsF_ok((int) $db->query("SELECT task_order FROM tasks WHERE task_id = 6")->fetch_row()[0] === 5, 'edit_ticket_task without an order field keeps the task position');
$run([], $edit(6) + ['order' => 9]);
dsF_ok((int) $db->query("SELECT task_order FROM tasks WHERE task_id = 6")->fetch_row()[0] === 9, 'edit_ticket_task with an order field still sets it');

// ---- deleting a ticket removes its tasks and approvals
$db->query("INSERT INTO ticket_statuses SET ticket_status_id = 1, ticket_status_name = 'Open'");
$db->query("INSERT INTO tickets SET ticket_id = 60, ticket_client_id = 2, ticket_status = 1, ticket_prefix = 'T', ticket_number = 60, ticket_subject = 's'");
$db->query("INSERT INTO tasks SET task_id = 60, task_name = 'of-60', task_ticket_id = 60");
$db->query("INSERT INTO task_approvals SET approval_scope = 'internal', approval_type = 'any', approval_status = 'pending', approval_created_by = 9, approval_url_key = 'k3', approval_task_id = 60");
$db->query("INSERT INTO tickets SET ticket_id = 61, ticket_client_id = 0, ticket_status = 1, ticket_prefix = 'T', ticket_number = 61, ticket_subject = 's'");
$db->query("INSERT INTO tasks SET task_id = 61, task_name = 'of-61', task_ticket_id = 61");
$tk = fn(array $g, array $p = []) => rtB_run('agent/post/ticket.php', $g + ($p ? [] : ['csrf_token' => 'x']), $p, 1, true, ['tests/support/rtB_stub_ticket.php']);
$r = $tk(['delete_ticket' => 60]);
dsF_ok($name(60) === 'GONE' && (int) $db->query("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 60")->fetch_row()[0] === 0, 'delete_ticket removes the ticket\'s tasks and their approvals (raw: ' . json_encode($r['outcome'] ?? null) . ')');
$r = $tk([], ['bulk_delete_tickets' => 1, 'csrf_token' => 'x', 'ticket_ids' => [61]]);
dsF_ok($name(61) === 'GONE', 'bulk_delete_tickets removes the tickets\' tasks');
$clean();
dsF_done();
