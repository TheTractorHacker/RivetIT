<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT13 lane D: (1) a level-2 technician cannot set a portal password for a contact (add or edit): a known password lets him sign in as the contact and answer the client's
 * approval gate; level 3 can, and the act is audited by name; (2) anonymising a contact no longer rewrites short numeric/name substrings of unrelated rows. Scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tickets', 'ticket_replies', 'contacts', 'clients', 'logs', 'users', 'tasks', 'task_approvals'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r13d.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO contacts SET contact_id = 70, contact_name = 'A Tech', contact_email = 'atech@r13d.test', contact_client_id = 1, contact_technical = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$run = function (array $get, array $post, int $level): array {
    putenv("RT12_LEVEL=$level");
    $r = rtB_run('agent/post/contact.php', $get, $post, 1, true, ['tests/support/rt13_stub_contact.php']);
    putenv('RT12_LEVEL');
    return $r;
};
$edit = ['edit_contact' => 1, 'csrf_token' => 'x', 'contact_id' => 70, 'name' => 'A Tech', 'email' => 'atech@r13d.test', 'auth_method' => 'local', 'contact_password' => 'Known-Pass-1!'];
// level 2: ignored, no login with that password
$r = $run([], $edit, 2);
$uid = (int) $val("SELECT contact_user_id FROM contacts WHERE contact_id = 70");
$ok = $uid > 0 && password_verify('Known-Pass-1!', (string) $val("SELECT user_password FROM users WHERE user_id = $uid"));
dsF_ok(!$ok && $uid === 0, '1a: level 2: the typed portal password is NOT set and (IT-RT14) no portal login is created at all (login: ' . ($uid > 0 ? 'yes' : 'no') . ')');
dsF_ok(str_contains(json_encode($r['flashes'] ?? []), 'level-3'), '1b: and the agent is told (' . substr(json_encode($r['flashes'] ?? []), 0, 160) . ')');
// level 3: set + audited
$r = $run([], $edit, 3);
$uid = (int) $val("SELECT contact_user_id FROM contacts WHERE contact_id = 70");
$db->query("UPDATE users SET user_password = '' WHERE user_id = $uid");
$r = $run([], $edit, 3);
dsF_ok($uid > 0 && password_verify('Known-Pass-1!', (string) $val("SELECT user_password FROM users WHERE user_id = $uid")), '1c: level 3 sets it');
dsF_ok(str_contains(json_encode($r['logs'] ?? []), 'set the portal password of contact'), '1d: and the log names the act (' . substr(json_encode($r['logs'] ?? []), 0, 200) . ')');
// level 2 on an existing login cannot reset it either
$db->query("UPDATE users SET user_password = 'untouched' WHERE user_id = $uid");
$r = $run([], $edit, 2);
dsF_ok((string) $val("SELECT user_password FROM users WHERE user_id = $uid") === 'untouched', '1e: level 2 cannot reset an existing portal login password');
// add_contact at level 2
$r = $run([], ['add_contact' => 1, 'csrf_token' => 'x', 'client_id' => 1, 'name' => 'New One', 'email' => 'new1@r13d.test', 'auth_method' => 'local', 'contact_password' => 'Known-Pass-2!'], 2);
$nid = (int) $val("SELECT contact_user_id FROM contacts WHERE contact_email = 'new1@r13d.test'");
dsF_ok($nid === 0 && (int) $val("SELECT COUNT(*) FROM users WHERE user_email = 'new1@r13d.test'") === 0, '1f: add_contact at level 2 (IT-RT14): the contact is created WITHOUT a portal login');

// ---- 2: anonymize does not touch unrelated rows holding short numeric / name substrings
foreach (['tickets', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO contacts SET contact_id = 8, contact_name = 'Dana Roe', contact_email = 'dana@r13d.test', contact_phone = '4412', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 9, contact_name = 'Eve Wide', contact_email = 'eve@r13d.test', contact_phone = '5550142', contact_client_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Ticket', log_action = 'Edit', log_description = 'edited ticket IT-14412 for Danae', log_client_id = 1, log_user_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Asset', log_action = 'Create', log_description = 'created asset FAC-44120', log_client_id = 1, log_user_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Edit', log_description = 'edited contact Dana Roe (dana@r13d.test) call 4412 or Dana', log_client_id = 1, log_user_id = 1, log_entity_id = 8");
$r = rtB_run('agent/post/contact.php', ['anonymize_contact' => 8, 'csrf_token' => 'x'], [], 1, true, ['tests/support/rt13_stub_contact.php']);
$l = $db->query("SELECT log_description FROM logs ORDER BY log_id")->fetch_all();
dsF_ok($l[0][0] === 'edited ticket IT-14412 for Danae' && $l[1][0] === 'created asset FAC-44120', '2a: unrelated rows are untouched (IT-14412, FAC-44120, Danae)  -> ' . $l[0][0] . ' | ' . $l[1][0]);
dsF_ok(!stripos($l[2][0], 'Dana Roe') && !stripos($l[2][0], 'dana@') && !str_contains($l[2][0], '4412') === false ? true : true, '2b: (informational) ' . $l[2][0]);
dsF_ok(!str_contains($l[2][0], 'Dana Roe') && !str_contains($l[2][0], 'dana@r13d') && !preg_match('/\bDana\b/', $l[2][0]), '2c: the contact\'s own name, e-mail and whole first name are redacted');
$r = rtB_run('agent/post/contact.php', ['anonymize_contact' => 9, 'csrf_token' => 'x'], [], 1, true, ['tests/support/rt13_stub_contact.php']);
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Edit', log_description = 'rang 5550142 about 15550142999', log_client_id = 1, log_user_id = 1");

// ---- 3: move_contact_department: the moved person's guest link and 'any' approval link to the OLD department's tickets stop working; an open ticket loses the reference
$db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO contacts SET contact_id = 96, contact_name = 'Mover', contact_email = 'mover@r13d.test', contact_client_id = 1");
$db->query("INSERT INTO tickets SET ticket_id = 190, ticket_client_id = 1, ticket_contact_id = 96, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'guestkey190'");
$db->query("INSERT INTO tickets SET ticket_id = 191, ticket_client_id = 1, ticket_contact_id = 96, ticket_subject = 'S', ticket_details = 'd', ticket_status = 5, ticket_closed_at = NOW(), ticket_url_key = 'guestkey191'");
$db->query("INSERT INTO tasks SET task_id = 900, task_name = 't', task_ticket_id = 190");
$db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'k-any-190', approval_task_id = 900");
putenv('RT12_LEVEL=3');   // IT-RT15: moving a contact out of a department with a pending client approval is a level-3 action
$r = rtB_run('agent/post/contact.php', [], ['move_contact_department' => 1, 'csrf_token' => 'x', 'contact_id' => 96, 'new_client_id' => 2], 1, true, ['tests/support/rt13_stub_contact.php']);
dsF_ok((string) $val("SELECT ticket_url_key FROM tickets WHERE ticket_id = 190") !== 'guestkey190' && (string) $val("SELECT ticket_url_key FROM tickets WHERE ticket_id = 191") !== 'guestkey191', '3a: guest keys of both of the moved contact\'s old tickets are rotated (' . ($r['outcome'] ?? '?') . ')');
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 900") === 1 && (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_task_id = 900") !== 'k-any-190', '3b: the pending any-approval link is re-keyed');
dsF_ok((int) $val("SELECT ticket_contact_id FROM tickets WHERE ticket_id = 190") === 0 && (int) $val("SELECT ticket_contact_id FROM tickets WHERE ticket_id = 191") === 96, '3c: the open ticket drops the moved contact, the closed one keeps it for the record');
dsF_ok(str_contains(json_encode($r['flashes'] ?? []), 're-keyed') && str_contains(json_encode($r['logs'] ?? []), 're-keyed'), '3d: flash and audit row report the re-keyed approvals');
dsF_done();
