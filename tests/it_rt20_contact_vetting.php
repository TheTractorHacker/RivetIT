<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT20 lane D (scratch DB, REAL handlers): explicit contact vetting (DB 2.6.240). A contact is vetted only by a level-3 / administrator save of the contact (add, edit, CSV import)
 * and only while its address matches the hash recorded then; log rows, notes, below-3 saves of other fields, the nightly log purge do not matter. Code before database falls back to the
 * old log rule. Plus: Gmail dot / googlemail folding in the agent identity match, the unvetted denial text, the profile flash. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'task_approval_recipients', 'users', 'contacts', 'clients', 'logs', 'user_roles', 'user_role_permissions', 'modules'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO user_roles SET role_id = 2, role_name = 'tech2'");
$db->query("INSERT INTO user_role_permissions SET user_role_id = 2, module_id = 1, user_role_permission_level = 2");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r20.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO users SET user_id = 7, user_name = 'Tess Tech', user_email = 'gmtech@gmail.com', user_type = 1, user_status = 1, user_role_id = 2");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'Real', contact_email = 'real@cust.test', contact_client_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
require_once dirname(__DIR__) . '/includes/task_approval_guard.php';
require_once dirname(__DIR__) . '/includes/portal_approval_guard.php';
$vh = fn(int $id): array => approvalContactVetting($db, $id);

// ---- code before database: the log rule (the columns are dropped for this block only)
$db->query("ALTER TABLE contacts DROP COLUMN contact_vetted_by, DROP COLUMN contact_vetted_hash, DROP COLUMN contact_vetted_at");
dsF_ok(!$vh(101)['vetted'], 'F1: before 2.6.240, no audit row: unvetted (the old rule)');
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Edit', log_description = 'x', log_user_id = 1, log_entity_id = 101, log_client_id = 1");
dsF_ok($vh(101)['vetted'] && approvalContactVetStamp($db, 101, 1) === false, 'F2: before 2.6.240 a level-3 audit row still vets (never a refusal of everything) and the stamp is a no-op');
$db->query("DELETE FROM logs");
$db->query("ALTER TABLE contacts ADD COLUMN contact_vetted_by int(11) DEFAULT NULL, ADD COLUMN contact_vetted_hash char(64) DEFAULT NULL, ADD COLUMN contact_vetted_at datetime DEFAULT NULL");

// ---- the explicit vet: a level-3 audit row is NOT a vet any more
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Edit', log_description = 'bulk tag', log_user_id = 1, log_entity_id = 101, log_client_id = 1");
dsF_ok(!$vh(101)['vetted'], 'V1: a level-3 Contact/Edit row (bulk tag, note, workflow) no longer vets a contact');
dsF_ok(approvalContactVetStamp($db, 101, 7) === false && !$vh(101)['vetted'], 'V2: stamping as a level-2 user does not vet');
dsF_ok(approvalContactVetStamp($db, 101, 1) === true && $vh(101)['vetted'] && $vh(101)['by'] === 'adm', 'V3: a level-3 / administrator save vets');
$db->query("DELETE FROM logs");
dsF_ok($vh(101)['vetted'], 'V4: the nightly log purge does not un-vet');
$db->query("UPDATE contacts SET contact_name = 'Real Renamed', contact_phone = '555' WHERE contact_id = 101");
dsF_ok($vh(101)['vetted'], 'V5: a name / phone change (level-2 edit, customer portal edit) does not un-vet');
$db->query("UPDATE contacts SET contact_email = 'tech.private@evil.test' WHERE contact_id = 101");
$x = $vh(101);
dsF_ok(!$x['vetted'] && str_contains($x['reason'], 'address changed'), 'V6: an e-mail change un-vets (' . $x['reason'] . ')');
$db->query("UPDATE contacts SET contact_email = '  REAL@cust.test ' WHERE contact_id = 101");
dsF_ok($vh(101)['vetted'], 'V7: the same address, case and spaces folded, is still the vetted one');
$db->query("UPDATE contacts SET contact_email = 'real@cust.test' WHERE contact_id = 101");
$db->query("UPDATE users SET user_role_id = 2 WHERE user_id = 1");
dsF_ok(!$vh(101)['vetted'], 'V8: the vetting user must still be level 3');
$db->query("UPDATE users SET user_role_id = 1 WHERE user_id = 1");

// ---- the real handlers
$run = function (string $h, array $post, int $uid, bool $admin, int $level, array $pre = ['tests/support/rt13_stub_contact.php']) {
    putenv("RT12_LEVEL=$level");
    $r = rtB_run($h, [], $post, $uid, $admin, $pre);
    putenv('RT12_LEVEL');
    return $r;
};
$base = ['csrf_token' => 'x', 'auth_method' => 'local'];
$db->query("INSERT INTO contacts SET contact_id = 200, contact_name = 'Staged', contact_email = 'staged@mailbox.test', contact_client_id = 1");
$run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 200, 'name' => 'Staged', 'email' => 'staged@mailbox.test'], 7, false, 2);
dsF_ok(!$vh(200)['vetted'], 'H1: edit_contact by a level-2 user does not vet');
$run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 200, 'name' => 'Staged', 'email' => 'staged@mailbox.test'], 1, true, 3);
dsF_ok($vh(200)['vetted'], 'H2: edit_contact by a level-3 user vets the address he saved (' . json_encode($vh(200)) . ')');
$run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 200, 'name' => 'Staged Renamed', 'email' => 'staged@mailbox.test', 'phone' => '1'], 7, false, 2);
dsF_ok($vh(200)['vetted'], 'H3: a level-2 edit of the name keeps it vetted');
$run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 200, 'name' => 'Staged Renamed', 'email' => 'other@mailbox.test'], 1, true, 3);
dsF_ok($vh(200)['vetted'] && (string) $val('SELECT contact_email FROM contacts WHERE contact_id = 200') === 'other@mailbox.test', 'H4: a level-3 save of a NEW address vets the new address');
$run('agent/post/contact.php', $base + ['add_contact' => 1, 'client_id' => 1, 'name' => 'Added L3', 'email' => 'addl3@cust.test'], 1, true, 3);
$a3 = (int) $val("SELECT contact_id FROM contacts WHERE contact_name = 'Added L3'");
dsF_ok($a3 > 0 && $vh($a3)['vetted'], 'H5: add_contact by level 3 with an address vets it');
$run('agent/post/contact.php', $base + ['add_contact' => 1, 'client_id' => 1, 'name' => 'Added L2', 'email' => 'addl2@cust.test'], 7, false, 2);
$a2 = (int) $val("SELECT contact_id FROM contacts WHERE contact_name = 'Added L2'");
dsF_ok($a2 > 0 && !$vh($a2)['vetted'], 'H6: add_contact by level 2 is unvetted');
$csv = "Full Name,Job Title,Department,Email,Phone,Ext,Mobile,Location\nIva Import,Tech,IT,iva@mailbox.test,1,2,3,\n";
$imp = function (int $uid, bool $admin, int $level, string $csv) {
    putenv("RT12_LEVEL=$level"); putenv('RT19_CSV=' . $csv);
    $r = rtB_run('agent/post/contact.php', [], ['import_contacts_csv' => 1, 'csrf_token' => 'x', 'client_id' => 1], $uid, $admin, ['tests/support/rt19_stub_csv.php']);
    putenv('RT12_LEVEL'); putenv('RT19_CSV');
    return $r;
};
$imp(1, true, 3, $csv);
$iva = (int) $val("SELECT contact_id FROM contacts WHERE contact_name = 'Iva Import'");
dsF_ok($iva > 0 && $vh($iva)['vetted'], 'H7: a level-3 CSV import with an address vets the contact');
$imp(7, false, 2, str_replace('Iva Import', 'Ian Import', $csv));
$ian = (int) $val("SELECT contact_id FROM contacts WHERE contact_name = 'Ian Import'");
dsF_ok($ian > 0 && !$vh($ian)['vetted'], 'H8: a level-2 CSV import is unvetted (and carries no address)');
$db->query("INSERT INTO contacts SET contact_id = 300, contact_name = 'Mailconv', contact_email = 'conv@mailbox.test', contact_client_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Create', log_description = 'converted', log_user_id = 1, log_entity_id = 300, log_client_id = 1");
dsF_ok(!$vh(300)['vetted'], 'H9: a contact the mail-request converter made (level-3 Create row, no vet) is unvetted');

// ---- a department move drops the vet (the vet is given in a department)
$db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
dsF_ok($vh(200)['vetted'], 'X0: contact 200 is vetted before the move');
$run('agent/post/contact.php', ['move_contact_department' => 1, 'csrf_token' => 'x', 'contact_id' => 200, 'new_client_id' => 2], 1, true, 3);
dsF_ok((int) $val('SELECT contact_client_id FROM contacts WHERE contact_id = 200') === 2 && !$vh(200)['vetted'], 'X1: after a department move the contact is unvetted until a level-3 save in the new department');

// ---- ask-modal data and the ticket-contact denial text
require_once dirname(__DIR__) . '/includes/project_tasks.php';
$rv = taskApprovalRecipientReview($db, [['contact_id' => 300, 'contact_name' => 'Mailconv', 'contact_email' => 'conv@mailbox.test', 'primary' => 0, 'technical' => 1, 'billing' => 0, 'mail' => true]]);
dsF_ok($rv[0]['unvetted'] === true && str_contains($rv[0]['unvetted_reason'], 'no level-3 user'), 'M1: the review rows carry unvetted + its reason (the modal badge)');
$mod = (string) file_get_contents(dirname(__DIR__) . '/agent/modals/ticket/ticket_task_approver_add.php');
dsF_ok(str_contains($mod, "!empty(\$rr['unvetted'])") && str_contains($mod, "unvetted_reason") && str_contains($mod, "last_below3"), 'M2: the modal renders the unvetted badge and keeps the below-level-3 one');
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = 1, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'k1'");
$db->query("INSERT INTO tasks SET task_id = 10, task_name = 't', task_ticket_id = 1");
$db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = 'approved', approval_created_by = 1, approval_url_key = 'ak', approval_task_id = 10");
putenv('RT12_LEVEL=2');
$r = rtB_run('agent/post/ticket.php', [], ['edit_ticket_contact' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'contact' => 300, 'contact_notify' => 0], 7, false, ['tests/support/rt12_stub_move.php']);
putenv('RT12_LEVEL');
$fl = json_encode($r['flashes'] ?? []);
dsF_ok((int) $val('SELECT ticket_contact_id FROM tickets WHERE ticket_id = 1') === 101 && str_contains($fl, 'never checked') && !str_contains($fl, 'is pending'), 'M3: a level-2 re-point to an unvetted contact is refused with its own reason, not "pending" (' . substr($fl, 0, 200) . ')');

// ---- Gmail dots / googlemail / plus tags in the agent identity match (the agent is gmtech@gmail.com, level 2)
foreach (['gm.tech@gmail.com', 'gmtech@googlemail.com', 'g.m.t.e.c.h+z@gmail.com', 'GMTECH@Gmail.com'] as $e) {
    dsF_ok(approvalEmailIsLowAgent($db, $e) === true, "G1: $e is the agent's mailbox");
}
foreach (['gmtech2@gmail.com', 'gm-tech@gmail.com', 'gmtech@gmail.com.evil.test', 'gm.tech@example.test'] as $e) {
    dsF_ok(approvalEmailIsLowAgent($db, $e) === false, "G2: $e is not");
}
$db->query("UPDATE users SET user_email = 'g.m.tech@googlemail.com' WHERE user_id = 7");
dsF_ok(approvalEmailIsLowAgent($db, 'gmtech@gmail.com') === true, 'G3: the folding works the other way (stored with dots and googlemail)');
$db->query("INSERT INTO contacts SET contact_id = 400, contact_name = 'Gm', contact_email = 'gm.tech@gmail.com', contact_client_id = 1");
dsF_ok(userSelfEmailChange($db, 'x@r20.test', 'gmtech@gmail.com', 3)['code'] === 'clash', 'G4: an agent cannot adopt a Gmail dot-variant of a contact address');
$sess = portalApprovalSelfSignoffReason($db, 'gmtech@googlemail.com', 0, 1);
dsF_ok($sess !== '', 'G5: the portal answer rule refuses the googlemail spelling of the agent (' . $sess . ')');

// ---- profile: a held e-mail change is not reported as plain success
$pf = (string) file_get_contents(dirname(__DIR__) . '/agent/user/post/profile.php');
dsF_ok(preg_match('/if \(!isset\(\$self_email\) \|\| !empty\(\$self_email\[\'ok\'\]\)\) \{[^}]*flash_alert\("User details updated"\)/', $pf) === 1, 'P1: profile.php skips the success flash when the e-mail change was held');
dsF_done();
