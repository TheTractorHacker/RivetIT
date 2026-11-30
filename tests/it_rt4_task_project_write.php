<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT4-TASK-PROJECT-WRITE / APPROVER-MAIL / TASK-DELETE / PICKER / PROJECT-LISTS (scratch DB; handlers run in rtB child processes). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$root = dirname(__DIR__);
$tables = ['tasks', 'tickets', 'projects', 'project_milestones', 'task_approvals', 'task_labels', 'task_label_links', 'contacts', 'user_client_permissions', 'users', 'user_roles', 'ticket_statuses', 'ticket_replies'];
foreach ($tables as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO users SET user_id = 5, user_name = 'tech_a', user_email = 'a@example.test'");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$db->query("INSERT INTO projects SET project_id = 2, project_name = 'deptB', project_client_id = 2");
$db->query("INSERT INTO projects SET project_id = 3, project_name = 'deptA', project_client_id = 1");
$db->query("INSERT INTO project_milestones SET milestone_id = 20, milestone_project_id = 2, milestone_name = 'ZQB_milestone'");
$db->query("INSERT INTO project_milestones SET milestone_id = 30, milestone_project_id = 3, milestone_name = 'A_milestone'");
$db->query("INSERT INTO task_labels SET label_id = 50, label_name = 'ZQB_label_secret', label_project_id = 2");
$db->query("INSERT INTO contacts SET contact_name = 'zqb tech', contact_email = 'zqb_tech@example.test', contact_technical = 1, contact_billing = 1, contact_client_id = 2");
$db->query("INSERT INTO contacts SET contact_name = 'a tech', contact_email = 'a_tech@example.test', contact_technical = 1, contact_billing = 1, contact_client_id = 1");
// IT-RT19: the ask refuses an unvetted recipient, so the seeded contacts get a Contact/Create audit row written by a level-3 (administrator) user, like contacts made in the UI
$db->query("INSERT INTO user_roles SET role_id = 91, role_name = 'rt19 seed admin', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 91, user_name = 'rt19 seed admin', user_email = 'rt19admin@example.test', user_role_id = 91");
$db->query("UPDATE contacts SET contact_vetted_by = 91, contact_vetted_hash = SHA2(LOWER(TRIM(contact_email)), 256), contact_vetted_at = NOW()");   // IT-RT20: the explicit vet (DB 2.6.240); a level-3 audit row no longer vets
// global ticket (client 0) in Dept B project 2, its checklist task 6; a Dept A ticket 8 (task 9) as the control
$db->query("INSERT INTO contacts SET contact_name = 'nodept tech', contact_email = 'nodept_tech@example.test', contact_technical = 1, contact_billing = 1, contact_client_id = 0"); // IT-RT5: a department-less contact must never be mailed for a global ticket
$db->query("INSERT INTO tickets SET ticket_id = 3, ticket_client_id = 0, ticket_project_id = 2, ticket_subject = 'global'");
$db->query("INSERT INTO tasks SET task_id = 6, task_name = 'on-global', task_ticket_id = 3, task_milestone_id = 20");
$db->query("INSERT INTO tickets SET ticket_id = 8, ticket_client_id = 1, ticket_subject = 'deptA ticket'");
$db->query("INSERT INTO tasks SET task_id = 9, task_name = 'on-A', task_ticket_id = 8");
$db->query("INSERT INTO tasks SET task_id = 10, task_name = 'A-project-task', task_project_id = 3");
$run = fn(array $p, int $u = 5, bool $admin = false, array $pre = ['tests/support/rtB_stub_task.php']) => rtB_run('agent/post/task.php', [], $p + ['csrf_token' => 'x'], $u, $admin, $pre);
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$ntask = fn() => (int) $val("SELECT COUNT(*) FROM tasks");
$nlabel = fn() => (int) $val("SELECT COUNT(*) FROM task_labels");

// ---- edit_project_task on the global ticket's task: the project's milestone and labels stay untouched
$r = $run(['edit_project_task' => 1, 'task_id' => 6, 'name' => 'edited', 'milestone_id' => 0, 'labels_present' => 1, 'label_ids' => [50], 'new_labels' => 'PLANTED_by_tech_a']);
dsF_ok($val("SELECT task_name FROM tasks WHERE task_id = 6") === 'edited', 'tech_a can still edit the checklist task of a global ticket (plain fields)');
dsF_ok((int) $val("SELECT task_milestone_id FROM tasks WHERE task_id = 6") === 20, 'the Dept B milestone is kept (a hidden project never clears or changes it)');
dsF_ok($nlabel() === 1 && (int) $val("SELECT COUNT(*) FROM task_label_links WHERE task_id = 6") === 0, 'no label is created in, or linked from, the Dept B project');
$r = $run(['edit_project_task' => 1, 'task_id' => 6, 'name' => 'e2', 'milestone_id' => 20]);
dsF_ok((int) $val("SELECT task_milestone_id FROM tasks WHERE task_id = 6") === 20, 'posting a Dept B milestone id changes nothing');
// admin can still manage it
$run(['edit_project_task' => 1, 'task_id' => 6, 'name' => 'by-admin', 'milestone_id' => 0, 'labels_present' => 1, 'label_ids' => [50]], 1, true);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_label_links WHERE task_id = 6 AND label_id = 50") === 1 && (int) $val("SELECT COALESCE(task_milestone_id, 0) FROM tasks WHERE task_id = 6") === 0, 'an administrator (who can open Dept B) still sets milestone and labels');
$db->query("UPDATE tasks SET task_milestone_id = 20 WHERE task_id = 6"); $db->query("DELETE FROM task_label_links");

// ---- milestone must belong to the task's own project
$run(['edit_project_task' => 1, 'task_id' => 10, 'name' => 'x', 'milestone_id' => 20]);
dsF_ok($val("SELECT task_milestone_id FROM tasks WHERE task_id = 10") === null, 'edit_project_task: a milestone of another project is ignored');
$run(['edit_project_task' => 1, 'task_id' => 10, 'name' => 'x', 'milestone_id' => 30]);
dsF_ok((int) $val("SELECT task_milestone_id FROM tasks WHERE task_id = 10") === 30, 'edit_project_task: the project\'s own milestone is accepted');
$run(['add_project_task' => 1, 'project_id' => 3, 'name' => 'new', 'milestone_id' => 20]);
dsF_ok($val("SELECT task_milestone_id FROM tasks WHERE task_name = 'new'") === null, 'add_project_task: a milestone of another project is ignored');

// ---- duplicate / move
$n = $ntask();
$run(['duplicate_project_task' => 1, 'task_id' => 6]);
dsF_ok($ntask() === $n, 'duplicate_project_task on the global ticket task creates nothing inside the Dept B project');
$run(['duplicate_project_task' => 1, 'task_id' => 10]);
dsF_ok($ntask() === $n + 1, 'duplicate_project_task on an own-department project task still works');
$run(['move_project_task' => 1, 'task_id' => 6, 'target_project_id' => 3]);
dsF_ok($val("SELECT COALESCE(task_project_id, 0) FROM tasks WHERE task_id = 6") === '0', 'move_project_task refuses the global ticket task');

// ---- approver mail: contacts come from the ticket, never from the project the ticket sits in
$mails = function (int $task, string $type, array $pre) use ($run) {
    $r = $run(['add_ticket_task_approver' => 1, 'task_id' => $task, 'approval_scope' => 'client', 'approval_type' => $type, 'recipients_confirm' => 1], 5, false, $pre);
    return count(array_filter($r['extra'] ?? [], fn($x) => $x === 'mail'));
};
$smtp = ['tests/support/rtB_stub_task.php', 'tests/support/rtC_stub_smtp.php'];
mysqli_query($db, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");   // IT-RT13: a schema-only scratch DB has no settings row
mysqli_query($db, "UPDATE settings SET config_smtp_host = 'smtp.example.test' WHERE company_id = 1");   // IT-RT10: reachability reads the settings row (mail on), not only the stub's global
dsF_ok($mails(6, 'technical', $smtp) === 0 && $mails(6, 'billing', $smtp) === 0, 'global ticket in a Dept B project: technical/billing approval mails nobody');
dsF_ok($mails(9, 'technical', $smtp) === 1, 'control: a Dept A ticket still mails its own department\'s technical contact');
mysqli_query($db, "UPDATE settings SET config_smtp_host = '' WHERE company_id = 1");

// ---- single task delete removes its approvals; delete_project removes every task approval
$db->query("INSERT INTO task_approvals SET approval_scope = 'internal', approval_type = 'any', approval_status = 'pending', approval_created_by = 9, approval_url_key = 'kk1', approval_task_id = 10");
$run(['delete_project_task' => 1, 'task_id' => 10], 1, true);
dsF_ok($val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 10") === '0' && $val("SELECT COUNT(*) FROM tasks WHERE task_id = 10") === '0', 'delete_project_task deletes the task\'s approvals with it');
$db->query("INSERT IGNORE INTO projects SET project_id = 3, project_name = 'deptA', project_client_id = 1");
$db->query("INSERT INTO tasks SET task_id = 11, task_name = 'in-doomed', task_project_id = 3");
$db->query("INSERT INTO task_approvals SET approval_scope = 'internal', approval_type = 'any', approval_status = 'pending', approval_created_by = 9, approval_url_key = 'kk2', approval_task_id = 11");
$r = rtB_run('agent/post/project.php', ['delete_project' => 3, 'csrf_token' => 'x'], [], 1, true, ['tests/support/rtB_stub_ticket.php']);
dsF_ok($val("SELECT COUNT(*) FROM tasks WHERE task_project_id = 3") === '0' && $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 11") === '0', 'delete_project removes the project\'s tasks and their approvals (outcome ' . ($r['outcome'] ?? '?') . ')');

// ---- static checks: API parity, picker, lists, scripts
$src = fn(string $f) => (string) file_get_contents("$root/$f");
$api = $src('api/v1/tasks.php');
dsF_ok(!str_contains($api, "api_client_scope_or_internal_ok(\$ctx['client_id'])") && str_contains($api, 'IT-RT4-TASK-PROJECT-WRITE'), 'API tasks: access follows the governing departments (like the web) and a hidden project is not written');
dsF_ok(str_contains($src('agent/ajax.php'), 'taskApproverEligible($mysqli, intval($row[\'user_id\'])') && str_contains($src('agent/modals/ticket/ticket_task_approver_add.php'), 'get_internal_users=true&task_id='), 'approver picker is filtered by the task\'s departments and excludes the requester');
foreach (['agent/project_details.php', 'agent/project_kanban.php'] as $f) { dsF_ok(str_contains($src($f), '$client_access_string') && str_contains($src($f), 'ticket_client_id IN ($client_access_string)'), "$f hides other departments' ticket rows"); }
dsF_ok(substr_count($src('agent/rmm_scripts.php'), '<?php if ($legacy_can_write): ?>') >= 3, 'legacy Scripts page: Edit/Delete/modal gated on $legacy_can_write');
dsF_done();
