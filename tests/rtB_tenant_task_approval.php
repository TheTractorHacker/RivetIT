<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-TENANT-4 / IT-TENANT-10: task approvals honour department scope; internal approvals cannot be self-approved (scratch DB). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$clean = function () use ($db) { foreach (['tasks', 'tickets', 'projects', 'task_approvals', 'user_client_permissions', 'users'] as $t) { $db->query("DELETE FROM $t"); } };
$clean();
// IT-RT3-APPROVER-LEVEL: the named approver needs Tickets level 2 (role 2 here) or an administrator role (role 1); role 3 is level 1
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1"); $db->query("INSERT INTO user_roles SET role_id = 2, role_name = 'tech'"); $db->query("INSERT INTO user_roles SET role_id = 3, role_name = 'acct'");
$db->query("INSERT INTO user_role_permissions SET user_role_id = 2, module_id = 1, user_role_permission_level = 2"); $db->query("INSERT INTO user_role_permissions SET user_role_id = 3, module_id = 1, user_role_permission_level = 1");
$db->query("INSERT INTO users SET user_id = 5, user_name = 'restricted', user_email = 'r@example.test'");
$db->query("INSERT INTO users SET user_id = 6, user_name = 'other', user_email = 'o@example.test', user_type = 1, user_status = 1, user_role_id = 2");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_subject = 'own'");
$db->query("INSERT INTO tickets SET ticket_id = 2, ticket_client_id = 2, ticket_subject = 'foreign'");
$db->query("INSERT INTO projects SET project_id = 7, project_name = 'pb', project_client_id = 2");
$db->query("INSERT INTO tasks SET task_id = 11, task_name = 'own-task', task_ticket_id = 1");
$db->query("INSERT INTO tasks SET task_id = 12, task_name = 'foreign-task', task_ticket_id = 2");
$db->query("INSERT INTO tasks SET task_id = 13, task_name = 'foreign-project-task', task_ticket_id = 0, task_project_id = 7");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$ins = fn(int $task, string $type, ?int $req, int $by) => $db->query("INSERT INTO task_approvals SET approval_scope = 'internal', approval_type = '$type', approval_required_user_id = " . ($req ?? 'NULL') . ", approval_status = 'pending', approval_created_by = $by, approval_url_key = 'k" . random_int(1, 999999) . "', approval_task_id = $task");
$ins(12, 'any', null, 6); $fa = $db->insert_id;           // foreign department, created by user 6
$ins(13, 'any', null, 6); $fp = $db->insert_id;           // foreign project task
$ins(11, 'any', null, 6); $oa = $db->insert_id;           // own department
$ins(11, 'technical', null, 5); $sa = $db->insert_id;     // own department, created by the restricted user, type technical
$ins(11, 'specific', 5, 5); $ss = $db->insert_id;         // specific naming the creator
$st = fn(int $id) => $db->query("SELECT approval_status FROM task_approvals WHERE approval_id = $id")->fetch_row()[0] ?? 'GONE';
$pre = ['tests/support/rtB_stub_task.php'];
$h = 'agent/post/task.php';
$run = fn(array $g, array $p = [], int $u = 5, bool $admin = false) => rtB_run($h, $g, $p, $u, $admin, $pre);

// TENANT-4
$r = $run(['approve_ticket_task' => 12, 'approval_id' => $fa, 'csrf_token' => 'x']);
dsF_ok($r['outcome'] === 'denied' && $st($fa) === 'pending', 'T4: restricted agent cannot approve another department task approval');
$r = $run(['approve_ticket_task' => 13, 'approval_id' => $fp, 'csrf_token' => 'x']);
dsF_ok($r['outcome'] === 'denied' && $st($fp) === 'pending', 'T4: project-only task approval of another department is also denied');
$r = $run(['approve_ticket_task' => 11, 'approval_id' => $oa, 'csrf_token' => 'x']);
dsF_ok($st($oa) === 'approved', 'T4: own-department approval by a different agent still works');
$r = $run(['delete_ticket_task_approver' => $fa, 'csrf_token' => 'x']);
dsF_ok($r['outcome'] === 'denied' && $st($fa) === 'pending', 'T4: restricted agent cannot delete another department approval');
$r = $run(['delete_ticket_task_approver' => 999999, 'csrf_token' => 'x']);
dsF_ok(($r['flashes'][0][1] ?? '') === 'Cannot find that approval request', 'T4: deleting a missing approval is an error');
$r = $run(['delete_ticket_task_approver' => $fa, 'csrf_token' => 'x'], [], 1, true);
dsF_ok($st($fa) === 'GONE', 'T4: admin can still delete');

// TENANT-10
$r = $run(['approve_ticket_task' => 11, 'approval_id' => $sa, 'csrf_token' => 'x']);
dsF_ok($st($sa) === 'pending' && ($r['flashes'][0][1] ?? '') === 'You cannot approve your own task', 'T10: creator cannot approve their own internal "technical" approval');
$r = $run(['approve_ticket_task' => 11, 'approval_id' => $ss, 'csrf_token' => 'x']);
dsF_ok($st($ss) === 'pending', 'T10: creator cannot approve a "specific" approval that names themselves');
$post = fn(string $scope, string $type, array $x = []) => ['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => 11, 'approval_scope' => $scope, 'approval_type' => $type, 'recipients_confirm' => 1] + $x;
$cnt = fn() => (int) $db->query("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 11")->fetch_row()[0];
$n0 = $cnt();
$run([], $post('internal', 'technical')); $run([], $post('internal', 'billing')); $run([], $post('bogus', 'any')); $run([], $post('client', 'specific', ['approval_required_user_id' => 6]));
dsF_ok($cnt() === $n0, 'T10: add rejects internal technical/billing, unknown scope and client-specific');
$run([], $post('internal', 'specific', ['approval_required_user_id' => 5]));
dsF_ok($cnt() === $n0, 'T10: add rejects a specific approver equal to the creator');
$run([], $post('internal', 'specific', ['approval_required_user_id' => 99999]));
dsF_ok($cnt() === $n0, 'T10: add rejects a specific approver that is not a user');
$run([], $post('internal', 'specific', ['approval_required_user_id' => 6]));
dsF_ok($cnt() === $n0 + 1, 'T10: add accepts internal specific naming another agent');
$run([], $post('internal', 'any'));
dsF_ok($cnt() === $n0 + 2, 'T10: add accepts internal any');
$m = $db->query("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 12")->fetch_row()[0];
$run([], ['task_id' => 12] + $post('internal', 'any'));
dsF_ok((int) $db->query("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 12")->fetch_row()[0] === (int) $m, 'T4: add approver on another department task is still denied');
$run([], ['task_id' => 13] + $post('internal', 'any'));
dsF_ok((int) $db->query("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 13")->fetch_row()[0] === 1, 'T4: add approver on a foreign project-only task is denied (client resolved via the project)');
$clean();
foreach (['modules', 'user_role_permissions', 'user_roles'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
