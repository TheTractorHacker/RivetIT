<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT16 lane D, REAL handlers (child processes, scratch DB):
 *  (e) the contact doors lock on min(module_client, module_support) < 3: a user with Client 3 / Support 2 can no longer re-address a pending approval (edit_contact e-mail / role / portal
 *      login with a typed password); restore_contact and bulk_restore_contacts are refused for level < 3 while the department has a pending client approval;
 *  (d) the task name is locked once the task has ANY client approval (taskNameLockedByClientApproval): edit_ticket_task AND edit_project_task refuse a rename below level 3, a
 *      re-post of the unchanged name still saves, level 3 may; the helper fails closed. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'task_approval_recipients', 'ticket_history', 'projects', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r16d.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.239' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = 'smtp.r16d.test', config_smtp_provider = '', config_client_portal_enable = 1 WHERE company_id = 1");
$db->query("INSERT INTO projects SET project_id = 5, project_name = 'P-A', project_client_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$flash = fn(array $r) => json_encode($r['flashes'] ?? []);
$logs = fn(array $r) => json_encode($r['logs'] ?? []);
$contact = function (string $handler, array $get, array $post, int $client, int $support) {
    putenv("RT16_CLIENT=$client"); putenv("RT16_SUPPORT=$support"); putenv('RT13_EMAIL=tester@r16d.test');
    $r = rtB_run($handler, $get, $post, 1, true, ['tests/it_rt16_stub_contact.php']);
    putenv('RT16_CLIENT'); putenv('RT16_SUPPORT'); putenv('RT13_EMAIL');
    return $r;
};
$task = function (array $post, int $level) {
    putenv("RT12_LEVEL=$level");
    $r = rtB_run('agent/post/task.php', [], $post, 1, true, ['tests/support/rt14_stub_task.php']);
    putenv('RT12_LEVEL');
    return $r;
};
$seed = function (bool $pending, string $status = 'pending') use ($db): void {
    foreach (['tasks', 'tickets', 'task_approvals', 'contacts', 'logs', 'users'] as $t) { $db->query("DELETE FROM `$t`"); }
    $db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r16d.test', user_type = 1, user_status = 1, user_role_id = 1");
    $db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'Ticket Contact', contact_email = 'tc@r16d.test', contact_client_id = 1");
    $db->query("INSERT INTO contacts SET contact_id = 102, contact_name = 'Other A', contact_email = 'oa@r16d.test', contact_client_id = 1");
    $db->query("INSERT INTO contacts SET contact_id = 104, contact_name = 'Archived', contact_email = 'ar@r16d.test', contact_client_id = 1, contact_primary = 1, contact_archived_at = NOW()");
    $db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = 1, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'gk'");
    $db->query("INSERT INTO tasks SET task_id = 10, task_name = 'Reboot the print server', task_ticket_id = 1");
    $db->query("INSERT INTO tasks SET task_id = 50, task_name = 'Project thing', task_project_id = 5, task_ticket_id = 0");
    $db->query("INSERT INTO tasks SET task_id = 11, task_name = 'No approval here', task_ticket_id = 1");
    if ($pending) {
        $db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = '$status', approval_created_by = 1, approval_url_key = 'ak1', approval_task_id = 10");
        $db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = '$status', approval_created_by = 1, approval_url_key = 'ak50', approval_task_id = 50");
    }
};
$base = ['csrf_token' => 'x', 'name' => 'X', 'title' => 'new title', 'department' => '', 'phone_country_code' => '', 'phone' => '', 'extension' => '', 'mobile_country_code' => '', 'mobile' => '', 'notes' => '', 'pin' => ''];
$C = 'agent/post/contact.php';

echo "-- (e) contact doors: the LOWER of module_client / module_support governs\n";
$seed(true);
$r = $contact($C, [], $base + ['edit_contact' => 1, 'contact_id' => 102, 'email' => 'clead.private@attacker.test', 'contact_technical' => 1], 3, 2);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102") === 'oa@r16d.test' && (int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 102") === 0, 'E1: Client 3 / Support 2: the e-mail and the technical flag of a contact are HELD while a client approval is pending');
$seed(true);
$r = $contact($C, [], $base + ['edit_contact' => 1, 'contact_id' => 102, 'email' => 'oa@r16d.test', 'auth_method' => 'local', 'contact_password' => 'Known-Pass-123!'], 3, 2);
dsF_ok((int) $val("SELECT COUNT(*) FROM users WHERE user_type = 2") === 0, 'E2: ... and no portal login with a typed password is created for it (the t2_clead PoC)');
$seed(true);
$r = $contact($C, [], $base + ['edit_contact' => 1, 'contact_id' => 102, 'email' => 'new@r16d.test'], 3, 3);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102") === 'new@r16d.test', 'E3: Client 3 / Support 3 may');
$seed(false);
$r = $contact($C, [], $base + ['edit_contact' => 1, 'contact_id' => 102, 'email' => 'new@r16d.test'], 3, 2);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102") === 'oa@r16d.test', 'E4: IT-RT17: nothing pending: Client 3 / Support 2 STILL cannot change a contact\'s e-mail (level 3 always, the lower of the two modules)');

$seed(true);
$r = $contact($C, ['restore_contact' => 104, 'csrf_token' => 'x'], [], 2, 2);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 104") !== null && str_contains($logs($r), 'restore contact') && str_contains($flash($r), 'sign-off'), 'E5: restore_contact below level 3 is refused while a client approval is pending (flash + audit)');
$r = $contact($C, ['restore_contact' => 104, 'csrf_token' => 'x'], [], 3, 3);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 104") === null, 'E6: level 3 restores');
$seed(true);
$r = $contact($C, [], ['bulk_restore_contacts' => 1, 'csrf_token' => 'x', 'contact_ids' => [104]], 2, 2);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 104") !== null && str_contains($flash($r), 'not restored'), 'E7: bulk_restore_contacts skips it below level 3 and says so (' . substr($flash($r), 0, 120) . ')');
$seed(false);
$r = $contact($C, ['restore_contact' => 104, 'csrf_token' => 'x'], [], 2, 2);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 104") !== null, 'E8: IT-RT17: nothing pending, but 104 is archived with contact_primary = 1: level 2 cannot bring the role back by restoring it');
$db->query("UPDATE contacts SET contact_primary = 0 WHERE contact_id = 104");
$r = $contact($C, ['restore_contact' => 104, 'csrf_token' => 'x'], [], 2, 2);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 104") === null, 'E8b: a PLAIN archived contact is restored by level 2 when nothing is pending');

echo "-- (d) task rename after a client approval\n";
foreach (['pending', 'approved', 'declined'] as $st) {
    $seed(true, $st);
    $r = $task(['edit_ticket_task' => 1, 'csrf_token' => 'x', 'task_id' => 10, 'name' => 'Wipe the finance server', 'completion_estimate' => 0], 2);
    dsF_ok((string) $val("SELECT task_name FROM tasks WHERE task_id = 10") === 'Reboot the print server' && str_contains($logs($r), 'tried to rename'), "D1-$st: edit_ticket_task: a level-2 rename of a task with a $st client approval is refused and audited");
}
$seed(true);
$r = $task(['edit_project_task' => 1, 'csrf_token' => 'x', 'task_id' => 10, 'name' => 'Wipe the finance server', 'completion_estimate' => 0], 2);
dsF_ok((string) $val("SELECT task_name FROM tasks WHERE task_id = 10") === 'Reboot the print server' && str_contains($logs($r), 'tried to rename'), 'D2: edit_project_task (also accepts a ticket task) is refused too: the task.php:149 door');
$r = $task(['edit_project_task' => 1, 'csrf_token' => 'x', 'task_id' => 50, 'name' => 'Something else', 'completion_estimate' => 0], 2);
dsF_ok((string) $val("SELECT task_name FROM tasks WHERE task_id = 50") === 'Project thing', 'D3: ... and a project-only task');
$r = $task(['edit_project_task' => 1, 'csrf_token' => 'x', 'task_id' => 50, 'name' => '  Project thing ', 'completion_estimate' => 0, 'progress' => 40], 2);
dsF_ok((int) $val("SELECT task_progress FROM tasks WHERE task_id = 50") === 40, 'D4: re-posting the same name (blank-padded) still saves the other fields');
$db->query("UPDATE tasks SET task_name = 'Reboot <b>the</b> print server' WHERE task_id = 10");
$r = $task(['edit_ticket_task' => 1, 'csrf_token' => 'x', 'task_id' => 10, 'name' => 'Reboot <b>the</b> print server', 'completion_estimate' => 0], 2);
dsF_ok(!str_contains($logs($r), 'tried to rename'), 'D5: a stored name that has tags (set by another path) is not "renamed" when the form re-posts it');
$r = $task(['edit_ticket_task' => 1, 'csrf_token' => 'x', 'task_id' => 11, 'name' => 'Renamed freely', 'completion_estimate' => 0], 2);
dsF_ok((string) $val("SELECT task_name FROM tasks WHERE task_id = 11") === 'Renamed freely', 'D6: a task WITHOUT a client approval renames at level 2');
$r = $task(['edit_ticket_task' => 1, 'csrf_token' => 'x', 'task_id' => 10, 'name' => 'Reworded by level 3', 'completion_estimate' => 0], 3);
dsF_ok((string) $val("SELECT task_name FROM tasks WHERE task_id = 10") === 'Reworded by level 3', 'D7: level 3 may rename');
$seed(true);
$r = rtB_run_code("define('FROM_POST_HANDLER', true); require " . var_export(dirname(__DIR__) . '/includes/task_approval_guard.php', true) . ";"
    . "\$o = ['with' => taskNameLockedByClientApproval(\$mysqli, 10), 'without' => taskNameLockedByClientApproval(\$mysqli, 11)];"
    . "mysqli_query(\$mysqli, 'RENAME TABLE task_approvals TO task_approvals_rt16x'); mysqli_report(MYSQLI_REPORT_OFF); \$o['broken'] = taskNameLockedByClientApproval(\$mysqli, 11); mysqli_query(\$mysqli, 'RENAME TABLE task_approvals_rt16x TO task_approvals');"
    . "echo json_encode(\$o);");
$o = json_decode(substr($r[1], 0, strpos($r[1] . 'RT-FELL', 'RT-FELL')), true) ?: [];
dsF_ok(($o['with'] ?? null) === true && ($o['without'] ?? null) === false && ($o['broken'] ?? null) === true, 'D8: taskNameLockedByClientApproval(): true with an approval, false without, TRUE (fail closed) when the query fails: ' . json_encode($o));

echo "-- the lock is not a trap\n";
$edit = fn(int $c) => ['edit_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'subject' => 'S2', 'priority' => 'Low', 'details' => 'd', 'contact_id' => $c, 'assigned_to' => 0, 'category_id' => 0, 'vendor_ticket_number' => '', 'asset_id' => 0, 'vendor_id' => 0, 'location_id' => 0];
$seed(true);
$db->query("UPDATE contacts SET contact_archived_at = NOW() WHERE contact_id = 101");
$r = $contact('agent/post/ticket.php', [], $edit(0), 2, 2);
dsF_ok((string) $val("SELECT ticket_subject FROM tickets WHERE ticket_id = 1") === 'S2' && (int) $val("SELECT ticket_contact_id FROM tickets WHERE ticket_id = 1") === 101, 'L1: the ticket\'s contact is ARCHIVED (the form re-posts 0) and an approval is pending: a level-2 save still works and keeps the contact (' . $flash($r) . ')');
$seed(true);
$r = $contact('agent/post/ticket.php', [], $edit(102), 2, 2);
dsF_ok((int) $val("SELECT ticket_contact_id FROM tickets WHERE ticket_id = 1") === 101, 'L2: ... but naming ANOTHER contact is still refused');
$seed(true);
$db->query("UPDATE tickets SET ticket_closed_at = NOW() WHERE ticket_id = 1");
$r = $contact($C, [], $base + ['edit_contact' => 1, 'contact_id' => 102, 'email' => 'new@r16d.test'], 2, 2);
$held_on_closed = (string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102");
$db->query("UPDATE task_approvals SET approval_status = 'pending'");
dsF_ok($held_on_closed === 'oa@r16d.test', 'L3: the project-only approval of the department still holds the lock (the closed ticket\'s does not)');
$db->query("DELETE FROM task_approvals WHERE approval_task_id = 50");
$r = $contact($C, ['archive_contact' => 102, 'csrf_token' => 'x'], [], 2, 2);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 10 AND approval_status = 'pending'") === 0 && $val("SELECT contact_archived_at FROM contacts WHERE contact_id = 102") !== null, 'L4: IT-RT17: the approval left on the CLOSED ticket is WITHDRAWN when the gate is checked (row gone), so it no longer freezes the department: a level-2 archive then works');
dsF_ok(str_contains($logs($r), 'withdrawn: ticket #1 is closed'), 'L5: ... and the withdrawal is audited (one Task / Delete row naming the approval and the ticket)');
dsF_done();
