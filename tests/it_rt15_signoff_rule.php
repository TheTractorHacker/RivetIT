<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT15 lane D: THE sign-off rule. While a pending CLIENT approval exists in the scope a handler touches, a level-2 user (module_support / module_client < 3) can neither change
 * the ticket's contact or department (edit_ticket, edit_ticket_contact, change_client_ticket), move a project or a project task to another department, nor edit the e-mail / role
 * flags / archive / department of ANY contact of that department (add_contact, edit_contact, bulk_edit_contact_role, archive_contact, bulk_archive_contacts,
 * move_contact_department), nor ask a NEW client approval; level 3 is unaffected, and so is everything when no approval is pending. One door per test line, driven through the
 * REAL handlers (child processes, scratch DB). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'ticket_history', 'ticket_watchers', 'projects', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r15d.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO users SET user_id = 40, user_name = 'Portal Pat', user_email = 'pat@r15d.test', user_type = 2, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = 'smtp.r15d.test', config_smtp_provider = '', config_client_portal_enable = 1 WHERE company_id = 1");
$db->query("INSERT INTO projects SET project_id = 5, project_name = 'P-A', project_client_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$flash = fn(array $r) => json_encode($r['flashes'] ?? []);
$logs = fn(array $r) => json_encode($r['logs'] ?? []);
$run = function (string $handler, array $post, int $level, array $env = [], string $stub = 'tests/support/rt13_stub_contact.php', array $get = []) {
    $env += ['RT12_LEVEL' => (string) $level, 'RT13_EMAIL' => 'tester@r15d.test'];
    foreach ($env as $k => $v) { putenv("$k=$v"); }
    $r = rtB_run($handler, $get, $post, 1, true, [$stub]);
    foreach (array_keys($env) as $k) { putenv($k); }
    return $r;
};
/** Fresh world: Dept A has ticket 1 (contact 101) with a task 10; contacts 101/102 (no login), 103 (portal login 40); project-only task 50 in project 5. $pending toggles the gate. */
$seed = function (bool $pending) use ($db): void {
    foreach (['tasks', 'tickets', 'task_approvals', 'ticket_history', 'contacts', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
    $db->query("UPDATE projects SET project_client_id = 1 WHERE project_id = 5");
    $db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'Ticket Contact', contact_email = 'tc@r15d.test', contact_client_id = 1");
    $db->query("INSERT INTO contacts SET contact_id = 102, contact_name = 'Other A', contact_email = 'oa@r15d.test', contact_client_id = 1");
    $db->query("INSERT INTO contacts SET contact_id = 103, contact_name = 'Login A', contact_email = 'pat@r15d.test', contact_client_id = 1, contact_user_id = 40, contact_technical = 0");
    $db->query("INSERT INTO contacts SET contact_id = 201, contact_name = 'B contact', contact_email = 'b@r15d.test', contact_client_id = 2");
    $db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = 1, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'gk1'");
    $db->query("INSERT INTO tasks SET task_id = 10, task_name = 'gated task', task_ticket_id = 1");
    $db->query("INSERT INTO tasks SET task_id = 11, task_name = 'sibling task', task_ticket_id = 1");
    $db->query("INSERT INTO tasks SET task_id = 50, task_name = 'proj-only', task_project_id = 5, task_ticket_id = 0");
    if ($pending) {
        $db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'ak1', approval_task_id = 10");
        $db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'ak50', approval_task_id = 50");
    }
};
$cid = fn(int $t = 1) => (int) $val("SELECT ticket_contact_id FROM tickets WHERE ticket_id = $t");
$tcl = fn(int $t = 1) => (int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = $t");
$cc = fn(int $c) => ['edit_ticket_contact' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'contact' => $c, 'contact_notify' => 0];
$edit = fn(int $c) => ['edit_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'subject' => 'S', 'priority' => 'Low', 'details' => 'd', 'contact_id' => $c, 'assigned_to' => 0, 'category_id' => 0, 'vendor_ticket_number' => '', 'asset_id' => 0, 'vendor_id' => 0, 'location_id' => 0];
$mv = fn(int $client, int $c) => ['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'new_client_id' => $client, 'new_contact_id' => $c];
$T = 'agent/post/ticket.php';
$base = ['csrf_token' => 'x', 'name' => 'X', 'title' => 'new title', 'department' => '', 'phone_country_code' => '', 'phone' => '', 'extension' => '', 'mobile_country_code' => '', 'mobile' => '', 'notes' => '', 'pin' => ''];

echo "-- 0: the helper itself (scope + level + status)\n";
$seed(true);
$r = rtB_run_code("define('FROM_POST_HANDLER', true); function lookupUserPermission(\$m) { return (int) getenv('RT12_LEVEL'); } require " . var_export(dirname(__DIR__) . '/includes/task_approval_guard.php', true) . ";"
    . "putenv('RT12_LEVEL=2'); \$o = [];"
    . "\$o['ticket'] = approvalGateLockedFor(\$mysqli, ['ticket' => 1]); \$o['sibling-ticket-other'] = approvalGateLockedFor(\$mysqli, ['ticket' => 999]); \$o['client A'] = approvalGateLockedFor(\$mysqli, ['client' => 1]); \$o['client B'] = approvalGateLockedFor(\$mysqli, ['client' => 2]);"
    . "\$o['project'] = approvalGateLockedFor(\$mysqli, ['project' => 5]); \$o['tasks'] = approvalGateLockedFor(\$mysqli, ['tasks' => [11]]); \$o['empty'] = approvalGateLockedFor(\$mysqli, []);"
    . "putenv('RT12_LEVEL=3'); \$o['level3'] = approvalGateLockedFor(\$mysqli, ['ticket' => 1]); putenv('RT12_LEVEL=2');"
    . "mysqli_query(\$mysqli, \"UPDATE task_approvals SET approval_status = 'approved'\"); \$o['answered'] = approvalGateLockedFor(\$mysqli, ['client' => 1]);"
    . "mysqli_query(\$mysqli, \"UPDATE task_approvals SET approval_status = 'pending', approval_scope = 'internal'\"); \$o['internal'] = approvalGateLockedFor(\$mysqli, ['client' => 1]);"
    . "echo json_encode(\$o);");
$o = json_decode(substr($r[1], 0, strpos($r[1] . 'RT-FELL', 'RT-FELL')), true) ?: [];
dsF_ok(($o['ticket'] ?? null) === true && ($o['client A'] ?? null) === true && ($o['project'] ?? null) === true, '0a: level 2: locked for the ticket, the department and the project-only task scope (' . json_encode($o) . ')');
dsF_ok(($o['sibling-ticket-other'] ?? null) === false && ($o['client B'] ?? null) === false && ($o['tasks'] ?? null) === false && ($o['empty'] ?? null) === false, '0b: not locked for another ticket / department / task without an approval / an empty scope');
dsF_ok(($o['level3'] ?? null) === false && ($o['answered'] ?? null) === false && ($o['internal'] ?? null) === false, '0c: level 3, an answered approval and an INTERNAL approval never lock');

echo "-- 1: ticket contact and department (the doors of R11-R14)\n";
$seed(true); $r = $run($T, $cc(102), 2);
dsF_ok($cid() === 101 && str_contains($flash($r), 'sign-off') && str_contains($logs($r), 'without the level-3 permission'), '1a: edit_ticket_contact naming ANOTHER contact (not himself) is refused at level 2, flashed and audited (' . $flash($r) . ')');
$seed(true); $r = $run($T, $cc(0), 2);
dsF_ok($cid() === 101, '1b: ... and so is clearing the contact');
$seed(true); $r = $run($T, $edit(102), 2);
dsF_ok($cid() === 101 && str_contains($logs($r), 'tried to change the contact'), '1c: edit_ticket changing the contact is refused (the old guard only looked at the actor\'s own contact)');
$seed(true); $r = $run($T, $edit(101), 2);
dsF_ok(($r['outcome'] ?? '') === 'redirect' && !str_contains($flash($r), 'sign-off'), '1d: edit_ticket that keeps the contact still saves (' . $flash($r) . ')');
$seed(true); $r = $run($T, $mv(1, 102), 2);
dsF_ok($cid() === 101, '1e: change_client_ticket: same department, ANOTHER contact named: refused');
$seed(true); $db->query("INSERT INTO contacts SET contact_id = 202, contact_name = 'Me', contact_email = 'tester@r15d.test', contact_client_id = 2, contact_primary = 1"); $r = $run($T, $mv(2, 201), 2);
dsF_ok($tcl() === 1, '1f: change_client_ticket into a department where the mover is a primary contact, naming a DIFFERENT contact (the R14 bypass): refused');
$seed(true); $r = $run($T, $mv(2, 0), 2);
dsF_ok($tcl() === 1 && (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 10") === 1, '1g: a plain department move is refused and the approval is untouched (no bounce-out/back, no re-key)');
$seed(true); $r = $run($T, $mv(2, 201), 3);
dsF_ok($tcl() === 2 && $cid() === 201, '1h: level 3 may move it');
$seed(false); $r = $run($T, $mv(2, 201), 2);
dsF_ok($tcl() === 2, '1i: no pending client approval: a level-2 move is unaffected');
$seed(false); $r = $run($T, $cc(102), 2);
dsF_ok($cid() === 102, '1j: ... and so is a level-2 contact change');
$seed(true); $db->query("UPDATE task_approvals SET approval_scope = 'internal'"); $r = $run($T, $cc(102), 2);
dsF_ok($cid() === 102, '1k: an INTERNAL pending approval does not lock the ticket');
$seed(true); $r = $run($T, $mv(1, 101), 2);
dsF_ok(!str_contains($flash($r), 'sign-off') && !str_contains($logs($r), 'changed ticket client'), '1l: change_client_ticket with no change writes no "changed ticket client" audit row (' . $flash($r) . ')');

echo "-- 2: contacts of the department (module_client)\n";
$seed(true);
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 102, 'email' => 'attacker@r15d.test'], 2);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102") === 'oa@r15d.test' && (string) $val("SELECT contact_title FROM contacts WHERE contact_id = 102") === 'new title', '2a: edit_contact: the e-mail of a contact WITHOUT a login is held, the other fields (title) still save');
dsF_ok(str_contains($flash($r), 'ignored') && str_contains($logs($r), 'level 3 changes who signs off'), '2b: and it is flashed once and audited (' . substr($flash($r), 0, 200) . ')');
$seed(true);
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 103, 'email' => 'pat@r15d.test', 'auth_method' => 'local', 'contact_technical' => 1, 'contact_primary' => 1, 'contact_billing' => 1], 2);
dsF_ok((int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 103") === 0 && (int) $val("SELECT contact_primary FROM contacts WHERE contact_id = 103") === 0 && (int) $val("SELECT contact_billing FROM contacts WHERE contact_id = 103") === 0, '2c: edit_contact: the technical / primary / billing flags of a contact WITH a portal login are held');
$seed(true);
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 102, 'email' => 'oa@r15d.test', 'contact_technical' => 1], 2);
dsF_ok((int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 102") === 0, '2d: ... and the flags of a contact without a login');
$seed(true);
$r = $run('agent/post/contact.php', ['name' => 'Fresh'] + $base + ['add_contact' => 1, 'client_id' => 1, 'email' => 'evil-tech@r15d.test', 'contact_technical' => 1, 'contact_billing' => 1, 'auth_method' => 'local', 'contact_password' => 'Known-Pass-1!'], 2);
dsF_ok((int) $val("SELECT COUNT(*) FROM contacts WHERE contact_name = 'Fresh' AND contact_email = '' AND contact_technical = 0 AND contact_billing = 0") === 1 && (int) $val("SELECT COUNT(*) FROM users WHERE user_email = 'evil-tech@r15d.test'") === 0, '2e: add_contact: created WITHOUT the e-mail, roles and portal login (the "flagged contact with my own mailbox" door)');
$seed(true);
$r = $run('agent/post/contact.php', ['bulk_edit_contact_role' => 1, 'csrf_token' => 'x', 'bulk_contact_important' => 0, 'bulk_contact_billing' => 1, 'bulk_contact_technical' => 1, 'contact_ids' => [102, 201]], 2);
dsF_ok((int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 102") === 0 && (int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 201") === 0, '2f: bulk_edit_contact_role below level 3: neither the gated department\'s contact nor the other department\'s is changed (IT-RT17: roles are level 3 always)');
$seed(true);
$r = $run('agent/post/contact.php', [], 2, [], 'tests/support/rt13_stub_contact.php', ['archive_contact' => 103, 'csrf_token' => 'x']);
dsF_ok((string) $val("SELECT contact_archived_at FROM contacts WHERE contact_id = 103") === '' && str_contains($logs($r), 'archive'), '2g: archive_contact of a contact that has a portal login is refused and audited (IT-RT17: only contacts that have to do with a sign-off are held)');
$r = $run('agent/post/contact.php', [], 2, [], 'tests/support/rt13_stub_contact.php', ['archive_contact' => 102, 'csrf_token' => 'x']);
dsF_ok((string) $val("SELECT contact_archived_at FROM contacts WHERE contact_id = 102") !== '', '2g2: IT-RT17: a PLAIN contact (no flag, no login, not a recipient) is archived although an approval is pending in the department');
$seed(true);
$r = $run('agent/post/contact.php', ['bulk_archive_contacts' => 1, 'csrf_token' => 'x', 'contact_ids' => [101, 103]], 2);
dsF_ok((int) $val("SELECT COUNT(*) FROM contacts WHERE contact_archived_at IS NOT NULL") === 0, '2h: bulk_archive_contacts skips the login contact and the ticket contact of the gated department');
$seed(true);
$r = $run('agent/post/contact.php', ['move_contact_department' => 1, 'csrf_token' => 'x', 'contact_id' => 103, 'new_client_id' => 2], 2);
dsF_ok((int) $val("SELECT contact_client_id FROM contacts WHERE contact_id = 103") === 1, '2i: move_contact_department OUT of the gated department is refused');
$seed(true); $db->query("UPDATE contacts SET contact_client_id = 2 WHERE contact_id = 201"); $db->query("UPDATE contacts SET contact_client_id = 2 WHERE contact_id = 103");
$r = $run('agent/post/contact.php', ['move_contact_department' => 1, 'csrf_token' => 'x', 'contact_id' => 103, 'new_client_id' => 1], 2);
dsF_ok((int) $val("SELECT contact_client_id FROM contacts WHERE contact_id = 103") === 2, '2j: ... and INTO the gated department');
$seed(true);
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 102, 'email' => 'new-oa@r15d.test', 'contact_technical' => 1], 3);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102") === 'new-oa@r15d.test' && (int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 102") === 1, '2k: level 3 changes the e-mail and the flag');
$seed(false);
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 102, 'email' => 'new-oa@r15d.test', 'contact_technical' => 1], 2);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102") === 'oa@r15d.test' && (int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 102") === 0 && (string) $val("SELECT contact_title FROM contacts WHERE contact_id = 102") === 'new title', '2l: IT-RT17: no pending approval: level 2 still does NOT change the e-mail or a role (level 3 always), the other fields save');
$seed(true); $db->query("UPDATE contacts SET contact_client_id = 2 WHERE contact_id = 102");
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 102, 'email' => 'new-oa@r15d.test', 'contact_technical' => 1], 2);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102") === 'oa@r15d.test', '2m: IT-RT17: the rule does not depend on a pending approval in the department: held here too');

echo "-- 3: asking a NEW client approval (task.php)\n";
$ask = ['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'approval_scope' => 'client', 'approval_type' => 'technical', 'recipients_confirm' => 1];   // IT-RT17: the asker confirms the recipient list
$A = 'agent/post/task.php'; $S = 'tests/support/rt14_stub_task.php';
$seed(true); $db->query("INSERT INTO contacts SET contact_id = 301, contact_name = 'Flagged', contact_email = 'flag@r15d.test', contact_client_id = 1, contact_technical = 1");
$r = $run($A, $ask + ['task_id' => 11], 2, [], $S);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 11") === 0 && str_contains($logs($r), 'without the level-3 permission') && count($r['mails'] ?? []) === 0, '3a: a level-2 technician cannot ask a NEW client approval on ANOTHER task of a ticket that already has a pending one (no row, no mail, audited)');
$r = $run($A, $ask + ['task_id' => 11], 3, [], $S);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 11 AND approval_status = 'pending'") === 1, '3b: level 3 may');
$seed(false); $db->query("INSERT INTO contacts SET contact_id = 301, contact_name = 'Flagged', contact_email = 'flag@r15d.test', contact_client_id = 1, contact_technical = 1");
$r = $run($A, $ask + ['task_id' => 11], 2, [], $S);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 11 AND approval_status = 'pending'") === 0 && str_contains($logs($r), 'without the level-3 permission'), '3c: (IT-RT16) nothing pending yet: level 2 asks a client approval: refused (level 3 only), the level-3 ask works (3b)');
$seed(false); $db->query("INSERT INTO contacts SET contact_id = 301, contact_name = 'Me', contact_email = 'Tester@R15D.test', contact_client_id = 1, contact_technical = 1");
$r = $run($A, $ask + ['task_id' => 11], 2, [], $S);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 11") === 0 && str_contains($logs($r), 'without the level-3 permission'), '3d: level 2 asking a technical approval that would be mailed to HIS OWN address is refused (the "flagged contact with my mailbox" ask)');
$seed(true); $r = $run($A, ['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'approval_scope' => 'internal', 'approval_type' => 'any', 'task_id' => 11], 2, [], $S);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 11 AND approval_scope = 'internal'") === 1, '3e: an INTERNAL approval is still allowed at level 2');
$seed(true); $r = $run($A, $ask + ['task_id' => 50, 'approval_type' => 'any'], 2, [], $S);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 50") === 1, '3f: a project-only task with a pending approval: a second client approval is refused too (project scope)');

echo "-- 4: project moves\n";
$seed(true);
$r = $run('agent/post/project.php', ['edit_project' => 1, 'csrf_token' => 'x', 'project_id' => 5, 'name' => 'P', 'description' => '', 'due_date' => '', 'project_manager' => 0, 'client_id' => 2], 2, [], 'tests/support/rt12_stub_move.php');
dsF_ok((int) $val("SELECT project_client_id FROM projects WHERE project_id = 5") === 1 && (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 50") === 1, '4a: edit_project to another department is refused at level 2 (approval untouched)');
$r = $run('agent/post/project.php', ['edit_project' => 1, 'csrf_token' => 'x', 'project_id' => 5, 'name' => 'P renamed', 'description' => '', 'due_date' => '', 'project_manager' => 0, 'client_id' => 1], 2, [], 'tests/support/rt12_stub_move.php');
dsF_ok((string) $val("SELECT project_name FROM projects WHERE project_id = 5") === 'P renamed', '4b: a level-2 edit that keeps the department still saves');
$r = $run('agent/post/project.php', ['edit_project' => 1, 'csrf_token' => 'x', 'project_id' => 5, 'name' => 'P', 'description' => '', 'due_date' => '', 'project_manager' => 0, 'client_id' => 2], 3, [], 'tests/support/rt12_stub_move.php');
dsF_ok((int) $val("SELECT project_client_id FROM projects WHERE project_id = 5") === 2, '4c: level 3 may');
$seed(true); $db->query("INSERT INTO projects SET project_id = 6, project_name = 'P-B', project_client_id = 2 ON DUPLICATE KEY UPDATE project_client_id = 2");
$r = $run($A, ['move_project_task' => 1, 'csrf_token' => 'x', 'task_id' => 50, 'target_project_id' => 6, 'target_milestone_id' => 0], 2, [], $S);
dsF_ok((int) $val("SELECT task_project_id FROM tasks WHERE task_id = 50") === 5 && str_contains($logs($r), 'without the level-3 permission'), '4d: move_project_task to a project of another department is refused at level 2 and audited');
$r = $run($A, ['move_project_task' => 1, 'csrf_token' => 'x', 'task_id' => 50, 'target_project_id' => 6, 'target_milestone_id' => 0], 3, [], $S);
dsF_ok((int) $val("SELECT task_project_id FROM tasks WHERE task_id = 50") === 6, '4e: level 3 may');
dsF_done();
