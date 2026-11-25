<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT11 lane A: after a department move or a contact change the old e-mailed links stop working: the guest-view key AND every client approval key (also answered ones) are
 * re-keyed, also for a contactless 0 -> 0 move with watchers; pending approvals nobody in the new department can answer are withdrawn, the others stay (re-keyed); the agent is
 * told and a history row is written; the approval page shows no ticket once the approval is answered. Scratch DB, handlers run in a child process. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'ticket_watchers', 'ticket_history', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs', 'task_label_links', 'task_labels', 'projects'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r11m.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = '', config_smtp_provider = '', config_client_portal_enable = 1 WHERE company_id = 1");   // mail off: reachability = a portal login
$db->query("INSERT INTO users SET user_id = 70, user_name = 'bportal', user_email = 'bp@r11m.test', user_type = 2, user_status = 1");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'A contact', contact_email = 'a@r11m.test', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 102, contact_name = 'A other', contact_email = 'a2@r11m.test', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 201, contact_name = 'B tech', contact_email = 'b@r11m.test', contact_client_id = 2, contact_technical = 1, contact_user_id = 70");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$pre = ['tests/support/rt9_stub_ticket.php'];
$run = fn(array $post) => rtB_run('agent/post/ticket.php', [], $post, 1, true, $pre);
$mkTicket = function (int $id, int $client, int $contact) use ($db): void { $db->query("INSERT INTO tickets SET ticket_id = $id, ticket_client_id = $client, ticket_contact_id = $contact, ticket_subject = 'SECRET-$id', ticket_details = 'secret details', ticket_status = 1, ticket_url_key = 'guestkey$id'"); };
$mkApproval = function (int $task, int $ticket, string $type, string $status, string $key) use ($db): int { $db->query("INSERT INTO tasks SET task_id = $task, task_name = 'task$task', task_ticket_id = $ticket"); $db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = '$type', approval_status = '$status', approval_created_by = 1, approval_url_key = '$key', approval_task_id = $task"); return (int) $db->insert_id; };
// the exact lookup guest/guest_approve_ticket_task.php performs: id + key + scope
$guestFinds = fn(int $id, string $key) => (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = $id AND approval_url_key = '$key' AND approval_scope = 'client'") === 1;

// ---- 1: department move, contact 101 -> 0 in a department with ONE technical login
$mkTicket(1, 1, 101);
$a1 = $mkApproval(10, 1, 'billing', 'pending', 'oldkeyANY');     // IT-RT13: an 'any' approval is now answerable by a primary / technical contact with a portal login (B has one), so the unanswerable case is a billing approval: B has no billing or primary contact -> withdrawn
$a2 = $mkApproval(11, 1, 'technical', 'pending', 'oldkeyTECH');   // B has a flagged technical contact with a portal login -> kept, re-keyed
$a3 = $mkApproval(12, 1, 'any', 'approved', 'oldkeyDONE');        // already answered: its link still showed the ticket: re-keyed too
$db->query("INSERT INTO ticket_watchers SET watcher_name = 'w', watcher_email = 'w@r11m.test', watcher_ticket_id = 1");
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'new_client_id' => 2, 'new_contact_id' => 0]);
$flash = json_encode($r['flashes'] ?? []);
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 1") === 2, '1a: the ticket moved to department B (' . ($r['outcome'] ?? '?') . ')');
dsF_ok(!$guestFinds($a2, 'oldkeyTECH') && $guestFinds($a2, (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = $a2")) && strlen((string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = $a2")) === 32, '1b: the kept pending approval has a NEW random 32-character key; the e-mailed link stopped working');
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = $a1") === 0, '1c: a pending approval nobody in the new department can answer is withdrawn');
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = $a3") === 1 && !$guestFinds($a3, 'oldkeyDONE'), '1d: an ANSWERED approval is re-keyed too (its old link showed the ticket)');
dsF_ok((string) $val("SELECT ticket_url_key FROM tickets WHERE ticket_id = 1") !== 'guestkey1', '1e: the guest-view key is rotated on a department move');
dsF_ok((int) $val("SELECT COUNT(*) FROM ticket_watchers WHERE watcher_ticket_id = 1") === 0 && str_contains($flash, '1 watcher(s) were removed') && str_contains($flash, 'withdrawn'), '1f: watchers dropped and the agent is told (' . $flash . ')');
dsF_ok(str_contains((string) $val("SELECT ticket_history_description FROM ticket_history WHERE ticket_history_ticket_id = 1 ORDER BY ticket_history_id DESC LIMIT 1"), 'Department changed'), '1g: a history row records what the move did');

// ---- 2: contactless 0 -> 0 move (the reviewer's case): the guest key still rotates
$mkTicket(2, 0, 0);
$db->query("INSERT INTO ticket_watchers SET watcher_name = 'w', watcher_email = 'w2@r11m.test', watcher_ticket_id = 2");
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 2, 'new_client_id' => 2, 'new_contact_id' => 0]);
dsF_ok((string) $val("SELECT ticket_url_key FROM tickets WHERE ticket_id = 2") !== 'guestkey2' && (int) $val("SELECT COUNT(*) FROM ticket_watchers WHERE watcher_ticket_id = 2") === 0, '2: a company-wide ticket moved with contact 0 -> 0: watchers dropped AND the guest key rotated (it stayed)');

// ---- 3: contact change inside the department (change_client_ticket to the same department, another contact): approval keys rotate
$mkTicket(3, 1, 101);
$a4 = $mkApproval(30, 3, 'any', 'pending', 'oldkeyANY3');
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 3, 'new_client_id' => 1, 'new_contact_id' => 102]);
dsF_ok((int) $val("SELECT ticket_contact_id FROM tickets WHERE ticket_id = 3") === 102 && !$guestFinds($a4, 'oldkeyANY3') && (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = $a4") === 1, '3a: same department, other contact: the previous contact\'s approval link stops working (' . json_encode($r['flashes'] ?? []) . ')');
dsF_ok((string) $val("SELECT ticket_url_key FROM tickets WHERE ticket_id = 3") !== 'guestkey3', '3b: and so does the guest-view link');
$mkTicket(4, 1, 101);
$a5 = $mkApproval(40, 4, 'any', 'pending', 'oldkeyANY4');
$r = $run(['edit_ticket_contact' => 1, 'csrf_token' => 'x', 'ticket_id' => 4, 'contact' => 102, 'contact_notify' => 0]);
dsF_ok((int) $val("SELECT ticket_contact_id FROM tickets WHERE ticket_id = 4") === 102 && !$guestFinds($a5, 'oldkeyANY4'), '3c: edit_ticket_contact re-keys the approval links as well (' . ($r['outcome'] ?? '?') . ')');

// ---- 4: same department, same contact: nothing is re-keyed
$mkTicket(5, 1, 101);
$a6 = $mkApproval(50, 5, 'any', 'pending', 'oldkeyANY5');
$run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 5, 'new_client_id' => 1, 'new_contact_id' => 101]);
dsF_ok($guestFinds($a6, 'oldkeyANY5') && (string) $val("SELECT ticket_url_key FROM tickets WHERE ticket_id = 5") === 'guestkey5', '4: a "move" to the same department and contact changes no key');

// ---- 5: the approval page
$pg = (string) file_get_contents(dirname(__DIR__) . '/guest/guest_approve_ticket_task.php');
dsF_ok(str_contains($pg, "\$approval_status !== 'pending'") && str_contains($pg, "\$ticket_details = '';"), '5: the approval page shows no ticket subject / details once the approval is answered');
foreach (['tasks', 'tickets', 'task_approvals', 'ticket_watchers', 'ticket_history', 'contacts', 'clients', 'users', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
dsF_done();
