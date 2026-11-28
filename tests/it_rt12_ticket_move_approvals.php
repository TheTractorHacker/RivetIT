<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 lane D: a department move (1) never lets a level-2 technician delete pending client approvals (a level-3 action; bounce through "no department" and back),
 * and writes an audit row per withdrawal when a level-3 user does; (2) is ONE transaction with a bounded history row (strict sql_mode + mysqli exceptions, a long approval
 * list, a long agent name) so it cannot half-commit; (3) judges withdrawal by what nobody will re-send (portal login), not by "has an e-mail address";
 * (4) a contact-only change re-keys only the 'any' approvals. Scratch DB, handlers run in a child process. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'ticket_watchers', 'ticket_history', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs', 'task_label_links', 'task_labels', 'projects'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DROP TRIGGER IF EXISTS rt12_boom");
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r12d.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'"); $db->query("INSERT INTO clients SET client_id = 3, client_name = 'Dept C (nobody can sign in)'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$mail = function (bool $on) use ($db): void { $db->query("UPDATE settings SET config_smtp_host = '" . ($on ? 'smtp.r12d.test' : '') . "', config_smtp_provider = '', config_client_portal_enable = 1 WHERE company_id = 1"); };
$mail(false);
$db->query("INSERT INTO users SET user_id = 70, user_name = 'bportal', user_email = 'bp@r12d.test', user_type = 2, user_status = 1");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'A contact', contact_email = 'a@r12d.test', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 102, contact_name = 'A other', contact_email = 'a2@r12d.test', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 201, contact_name = 'B tech', contact_email = 'b@r12d.test', contact_client_id = 2, contact_technical = 1, contact_user_id = 70");
$db->query("INSERT INTO contacts SET contact_id = 202, contact_name = 'B mail only', contact_email = 'bm@r12d.test', contact_client_id = 2");
$db->query("INSERT INTO contacts SET contact_id = 301, contact_name = 'C mail only', contact_email = 'c@r12d.test', contact_client_id = 3");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$run = function (array $post, int $level, array $env = []): array {
    $env += ['RT12_LEVEL' => (string) $level];
    foreach ($env as $k => $v) { putenv("$k=$v"); }
    $r = rtB_run('agent/post/ticket.php', [], $post, 1, true, ['tests/support/rt12_stub_move.php']);
    foreach (array_keys($env) as $k) { putenv($k); }
    return $r;
};
$move = fn(int $ticket, int $client, int $contact) => ['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => $ticket, 'new_client_id' => $client, 'new_contact_id' => $contact];
$mkTicket = function (int $id, int $client, int $contact) use ($db): void { $db->query("INSERT INTO tickets SET ticket_id = $id, ticket_client_id = $client, ticket_contact_id = $contact, ticket_subject = 'SECRET-$id', ticket_details = 'secret details', ticket_status = 1, ticket_url_key = 'guestkey$id'"); };
$mkApproval = function (int $task, int $ticket, string $type, string $status, string $key) use ($db): int { $db->query("INSERT INTO tasks SET task_id = $task, task_name = 'task$task', task_ticket_id = $ticket"); $db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = '$type', approval_status = '$status', approval_created_by = 1, approval_url_key = '$key', approval_task_id = $task"); return (int) $db->insert_id; };
$exists = fn(int $id) => (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = $id") === 1;
$logText = fn(array $r) => json_encode($r['logs'] ?? []);

// ---- 1: the level-2 bounce-out/back exploit: out to "no department" (contact 0) and back
$mkTicket(1, 1, 101);
$a1 = $mkApproval(10, 1, 'any', 'pending', 'k-any-1');
$a1b = $mkApproval(11, 1, 'technical', 'pending', 'k-tech-1');
$r1 = $run($move(1, 0, 0), 2);
$r2 = $run($move(1, 1, 101), 2);
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 1") === 1 && (int) $val("SELECT ticket_contact_id FROM tickets WHERE ticket_id = 1") === 101, '1a: the ticket went out and came back (' . ($r1['outcome'] ?? '?') . '/' . ($r2['outcome'] ?? '?') . ')');
dsF_ok($exists($a1) && $exists($a1b), '1b: a LEVEL-2 technician cannot delete pending client approvals by bouncing the ticket through "no department" (both approvals still there, status pending)');
dsF_ok((string) $val("SELECT approval_status FROM task_approvals WHERE approval_id = $a1") === 'pending', '1c: and they are still pending (the task stays gated)');
dsF_ok(str_contains($logText($r1), 'approval') && str_contains($logText($r1), 'without the level-3 permission'), '1d: IT-RT15: the refused move writes an audit row (' . substr($logText($r1), 0, 200) . ')');
dsF_ok(str_contains(json_encode($r1['flashes'] ?? []), 'level-3'), '1e: IT-RT15: the agent is told a level-3 user must do it');

// ---- 2: a level-3 user withdraws the approvals nobody can answer, with one audit row per approval (Dept C: no contact there can sign in to the portal)
$mkTicket(2, 1, 101);
$b1 = $mkApproval(20, 2, 'any', 'pending', 'k-any-2');
$b2 = $mkApproval(21, 2, 'any', 'pending', 'k-any-2b');
$b3 = $mkApproval(22, 2, 'technical', 'pending', 'k-tech-2');
$r = $run($move(2, 3, 0), 3);
dsF_ok(!$exists($b1) && !$exists($b2) && !$exists($b3), '2a: level 3: the three approvals nobody in Dept C can answer are withdrawn');
dsF_ok(substr_count($logText($r), 'withdrew client approval') === 3 && str_contains($logText($r), (string) $b1) && str_contains($logText($r), (string) $b2), '2b: one audit row per withdrawn approval (ids named) (' . substr($logText($r), 0, 300) . ')');
// IT-RT13: Dept B has a technical contact with a portal login: that contact sees every ticket of the department and is offered Approve on an 'any' approval (client/ticket.php), so
// an 'any' approval is answerable there even with no ticket contact, and level 3 must not withdraw it
$mkTicket(26, 1, 101);
$e1 = $mkApproval(260, 26, 'any', 'pending', 'k-any-26');
$e2 = $mkApproval(261, 26, 'technical', 'pending', 'k-tech-26');
$r = $run($move(26, 2, 0), 3);
dsF_ok($exists($e1) && $exists($e2) && substr_count($logText($r), 'withdrew client approval') === 0, '2z: level 3: an any approval stays when a technical contact with a portal login can answer it in Dept B (' . substr($logText($r), 0, 160) . ')');

// ---- 3: a long approval list + a long agent name under STRICT sql_mode and exception mode: the move completes, the history row fits
$mkTicket(3, 1, 101);
for ($i = 0; $i < 12; $i++) { $mkApproval(300 + $i, 3, 'any', 'pending', "k-long-$i"); }
$db->query("INSERT INTO ticket_watchers SET watcher_name = 'w', watcher_email = 'w3@r12d.test', watcher_ticket_id = 3");
$r = $run($move(3, 3, 0), 3, ['RT12_STRICT' => '1', 'RT12_NAME' => str_repeat('Longname ', 12)]);
$hist = (string) $val("SELECT ticket_history_description FROM ticket_history WHERE ticket_history_ticket_id = 3 ORDER BY ticket_history_id DESC LIMIT 1");
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 3") === 3 && ($r['outcome'] ?? '') === 'redirect', '3a: strict mode + exceptions + 12 withdrawals + a long agent name: the move completes (' . ($r['outcome'] ?? '?') . ')');
dsF_ok($hist !== '' && strlen($hist) <= 255 && str_contains($hist, 'Department changed'), '3b: the history row exists and fits varchar(255) (' . strlen($hist) . ' bytes)');
dsF_ok(str_contains($logText($r), 'ticket client') && (int) $val("SELECT COUNT(*) FROM task_approvals JOIN tasks ON task_id = approval_task_id WHERE task_ticket_id = 3") === 0, '3c: the audit row for the move is written and all 12 withdrawals happened');

// ---- 4: ONE transaction: a failure after the destructive steps rolls the whole move back
$mkTicket(4, 1, 101);
$c1 = $mkApproval(40, 4, 'any', 'pending', 'k-any-4');
$db->query("INSERT INTO ticket_watchers SET watcher_name = 'w', watcher_email = 'w4@r12d.test', watcher_ticket_id = 4");
$db->query("CREATE TRIGGER rt12_boom BEFORE INSERT ON ticket_history FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'rt12 forced failure'");
$r = $run($move(4, 2, 0), 3, ['RT12_STRICT' => '1']);
$db->query("DROP TRIGGER rt12_boom");
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 4") === 1 && $exists($c1) && (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = $c1") === 'k-any-4'
    && (int) $val("SELECT COUNT(*) FROM ticket_watchers WHERE watcher_ticket_id = 4") === 1 && (string) $val("SELECT ticket_url_key FROM tickets WHERE ticket_id = 4") === 'guestkey4', '4: the history insert fails: ticket not moved, approval + key + watcher + guest key all untouched (' . ($r['outcome'] ?? '?') . ')');

// ---- 5: mail ON: an approval for a contact with an e-mail but no portal login is NOT "reachable" after a move (nothing is re-sent): it is withdrawn (level 3)
$mail(true);
$mkTicket(5, 1, 202);   // contact 202 will not exist in A; use a ticket contact of A, moved to B contact 202 (mail-only)
$db->query("UPDATE tickets SET ticket_contact_id = 101 WHERE ticket_id = 5");
$d1 = $mkApproval(50, 5, 'any', 'pending', 'k-any-5');
$r = $run($move(5, 3, 301), 3);
dsF_ok(!$exists($d1), '5a: mail on, new contact has an e-mail but no portal login: nobody is mailed, so the approval is withdrawn (it used to stay and block the task)');
$mail(false);

// ---- 6: a contact-only change re-keys the guest key and the 'any' approvals, NOT the technical/billing links mailed to the department's flagged contacts
$mkTicket(6, 1, 101);
$e1 = $mkApproval(60, 6, 'any', 'pending', 'k-any-6');
$e2 = $mkApproval(61, 6, 'technical', 'pending', 'k-tech-6');
$e3 = $mkApproval(62, 6, 'billing', 'pending', 'k-bill-6');
$r = $run(['edit_ticket_contact' => 1, 'csrf_token' => 'x', 'ticket_id' => 6, 'contact' => 102, 'contact_notify' => 0], 3);   // IT-RT15: level 3 (level 2 may not change the contact of a gated ticket)
dsF_ok((string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = $e1") !== 'k-any-6' && (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = $e2") === 'k-tech-6' && (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = $e3") === 'k-bill-6', '6a: edit_ticket_contact: the any-approval link dies, the technical/billing links (addressed to other people) keep working');
dsF_ok(str_contains(json_encode($r['flashes'] ?? []), 're-keyed'), '6b: and the agent is told (' . json_encode($r['flashes'] ?? []) . ')');
$mkTicket(7, 1, 101);
$f2 = $mkApproval(71, 7, 'technical', 'pending', 'k-tech-7');
$r = $run($move(7, 1, 102), 2);
dsF_ok((string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = $f2") === 'k-tech-7', '6c: change_client_ticket to the SAME department with another contact: the technical link is left alone too');

dsF_done();
