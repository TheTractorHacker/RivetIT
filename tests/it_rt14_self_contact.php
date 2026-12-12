<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane D (updated IT-RT15: the contract is now the one sign-off rule, see tests/it_rt15_signoff_rule.php): a level-2 technician cannot make himself the answerer of a ticket's pending client approvals: naming his own portal contact (e-mail equal to his agent e-mail,
 * a portal LOGIN with his e-mail, or a contact linked to his user row) through edit_ticket_contact, edit_ticket or change_client_ticket, or moving the ticket (contact left empty)
 * into a department where he holds such a contact (primary / technical). Level 3 may; no pending approval: unaffected. Scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'ticket_history', 'ticket_watchers', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r14s.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO users SET user_id = 40, user_name = 'Tech Portal', user_email = 'tester@r14s.test', user_type = 2, user_status = 1");   // a portal login with the technician's e-mail
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = '', config_smtp_provider = '' WHERE company_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'Real', contact_email = 'real@r14s.test', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 111, contact_name = 'Me by mail', contact_email = 'Tester@R14S.test', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 112, contact_name = 'Me by login', contact_email = 'other@r14s.test', contact_client_id = 1, contact_user_id = 40");
$db->query("INSERT INTO contacts SET contact_id = 201, contact_name = 'Me primary in B', contact_email = 'tester@r14s.test', contact_client_id = 2, contact_primary = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$mk = function (int $id, bool $pending = true) use ($db): void { foreach (['tasks', 'task_approvals'] as $t) { } $db->query("DELETE FROM tickets WHERE ticket_id = $id"); $db->query("INSERT INTO tickets SET ticket_id = $id, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = $id, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'k$id'");
    $db->query("DELETE FROM tasks WHERE task_ticket_id = $id"); $db->query("INSERT INTO tasks SET task_id = " . ($id * 10) . ", task_name = 't', task_ticket_id = $id");
    if ($pending) { $db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'ak$id', approval_task_id = " . ($id * 10)); } };
$run = function (array $post, int $level) {
    putenv("RT12_LEVEL=$level"); putenv('RT13_EMAIL=tester@r14s.test');
    $r = rtB_run('agent/post/ticket.php', [], $post, 1, true, ['tests/support/rt12_stub_move.php']);
    putenv('RT12_LEVEL'); putenv('RT13_EMAIL');
    return $r;
};
$cid = fn(int $t) => (int) $val("SELECT ticket_contact_id FROM tickets WHERE ticket_id = $t");
$cc = fn(int $t, int $c) => ['edit_ticket_contact' => 1, 'csrf_token' => 'x', 'ticket_id' => $t, 'contact' => $c, 'contact_notify' => 0];
$edit = fn(int $t, int $c) => ['edit_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => $t, 'subject' => 'S', 'priority' => 'Low', 'details' => 'd', 'contact_id' => $c, 'assigned_to' => 0, 'category_id' => 0, 'vendor_ticket_number' => '', 'asset_id' => 0, 'vendor_id' => 0, 'location_id' => 0];
$mv = fn(int $t, int $client, int $c) => ['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => $t, 'new_client_id' => $client, 'new_contact_id' => $c];
// edit_ticket_contact
$mk(1); $r = $run($cc(1, 111), 2);
dsF_ok($cid(1) === 101 && str_contains(json_encode($r['flashes'] ?? []), 'sign-off'), '1a: edit_ticket_contact: naming a contact with MY e-mail is refused at level 2 (contact stays ' . $cid(1) . ')');
$r = $run($cc(1, 112), 2);
dsF_ok($cid(1) === 101, '1b: a contact whose portal LOGIN has my e-mail (contact e-mail differs) is refused too');
$r = $run($cc(1, 111), 3);
dsF_ok($cid(1) === 111, '1c: level 3 may');
$mk(2, false); $r = $run($cc(2, 111), 2);
dsF_ok($cid(2) === 111, '1d: no pending client approval: a level-2 contact change is unaffected');
$mk(3); $db->query("INSERT INTO contacts SET contact_id = 102, contact_name = 'Other', contact_email = 'o@r14s.test', contact_client_id = 1 ON DUPLICATE KEY UPDATE contact_id = contact_id");
$r = $run($cc(3, 102), 2);
dsF_ok($cid(3) === 101, '1e: IT-RT15: naming somebody else is refused too (ONE rule: the contact of a gated ticket does not change below level 3)');
// edit_ticket
$mk(4); $r = $run($edit(4, 111), 2);
dsF_ok($cid(4) === 101 && str_contains(json_encode($r['flashes'] ?? []), 'sign-off'), '2a: edit_ticket: the same refusal');
$r = $run($edit(4, 102), 2);
dsF_ok($cid(4) === 101, '2b: IT-RT15: edit_ticket naming somebody else is refused too');
// change_client_ticket
$mk(5); $r = $run($mv(5, 1, 112), 2);
dsF_ok($cid(5) === 101, '3a: change_client_ticket (same department): naming my login contact is refused');
$mk(6); $r = $run($mv(6, 2, 0), 2);
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 6") === 1 && str_contains(json_encode($r['flashes'] ?? []), 'sign-off'), '3b: moving into a department where I am a PRIMARY portal contact (contact left empty) is refused at level 2');
$r = $run($mv(6, 2, 0), 3);
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 6") === 2, '3c: level 3 may');
dsF_done();
