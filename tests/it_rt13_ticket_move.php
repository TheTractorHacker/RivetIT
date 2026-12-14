<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT13 lane D: department move. (1) the additional-asset unlink is INSIDE the transaction (a rolled-back move keeps ticket_assets); (2) the history row puts the counts
 * first (a 340-byte agent name cannot push them out), counts the kept approvals and exists for a plain move too; (3) any database failure other than the data-too-long
 * codes flashes a message instead of a blank HTTP 500; (4) the kept-approval wording no longer calls "no department" a level-3 problem. Scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'ticket_watchers', 'ticket_history', 'ticket_assets', 'assets', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DROP TRIGGER IF EXISTS rt13_boom");
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r13d.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = '', config_smtp_provider = '', config_client_portal_enable = 1 WHERE company_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'A contact', contact_email = 'a@r13d.test', contact_client_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$run = function (array $post, int $level, array $env = []): array {
    $env += ['RT12_LEVEL' => (string) $level];
    foreach ($env as $k => $v) { putenv("$k=$v"); }
    $r = rtB_run('agent/post/ticket.php', [], $post, 1, true, ['tests/support/rt12_stub_move.php']);
    foreach (array_keys($env) as $k) { putenv($k); }
    return $r;
};
$move = fn(int $ticket, int $client, int $contact) => ['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => $ticket, 'new_client_id' => $client, 'new_contact_id' => $contact];
$mkTicket = function (int $id, int $client, int $contact) use ($db): void { $db->query("INSERT INTO tickets SET ticket_id = $id, ticket_client_id = $client, ticket_contact_id = $contact, ticket_subject = 'S-$id', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'gk$id'"); };
$mkApproval = function (int $task, int $ticket, string $type, string $key) use ($db): int { $db->query("INSERT INTO tasks SET task_id = $task, task_name = 'task$task', task_ticket_id = $ticket"); $db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = '$type', approval_status = 'pending', approval_created_by = 1, approval_url_key = '$key', approval_task_id = $task"); return (int) $db->insert_id; };
$hist = fn(int $t) => (string) $val("SELECT ticket_history_description FROM ticket_history WHERE ticket_history_ticket_id = $t ORDER BY ticket_history_id DESC LIMIT 1");
$flash = fn(array $r) => json_encode($r['flashes'] ?? []);

// ---- 1: a rolled-back move keeps the additional-asset link of the OLD department
$db->query("INSERT INTO assets SET asset_id = 601, asset_name = 'extra A', asset_type = 'Laptop', asset_client_id = 1");
$mkTicket(1, 1, 101);
$db->query("INSERT INTO ticket_assets SET ticket_id = 1, asset_id = 601");
$db->query("CREATE TRIGGER rt13_boom BEFORE INSERT ON ticket_history FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'rt13 forced failure'");
$r = $run($move(1, 2, 0), 3, ['RT12_STRICT' => '1']);
$db->query("DROP TRIGGER rt13_boom");
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 1") === 1 && (int) $val("SELECT COUNT(*) FROM ticket_assets WHERE ticket_id = 1") === 1, '1a: forced failure: ticket stays in Dept A AND keeps its additional asset link (' . ($r['outcome'] ?? '?') . ')');
dsF_ok(($r['outcome'] ?? '') !== 'crash' && str_contains($flash($r), 'nothing was changed'), '1b: a trigger failure (not a data-too-long code) flashes "nothing was changed" instead of a blank 500 (' . $flash($r) . ')');
// and a committed move does unlink it
$r = $run($move(1, 2, 0), 3, ['RT12_STRICT' => '1']);
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 1") === 2 && (int) $val("SELECT COUNT(*) FROM ticket_assets WHERE ticket_id = 1") === 0, '1c: the same move without the failure commits and unlinks the foreign asset');

// ---- 2: history row: counts first, long name cut, kept counted, plain move writes a row
$mkTicket(2, 1, 101);
$mkApproval(20, 2, 'technical', 'k-t-2');   // B has no flagged technical contact with a login: unanswerable; IT-RT15: level 2 may not move a gated ticket at all, level 3 withdraws it
$r = $run($move(2, 2, 0), 3, ['RT12_NAME' => str_repeat("Zoë O'Néill ", 28), 'RT12_STRICT' => '1']);
$h = $hist(2);
dsF_ok(str_starts_with($h, 'Department changed: 1 approval(s) re-keyed, 1 withdrawn, 0 kept, 0 watcher(s) removed, by ') && strlen($h) <= 255, '2a: a 340-byte multibyte name: counts (incl. kept) are first and intact (' . strlen($h) . ' bytes: ' . substr($h, 0, 110) . ')');
dsF_ok(str_contains($flash($r), 'withdrawn because nobody in the new department can answer them'), '2b: level 3 into a department: withdrawn wording (' . substr($flash($r), 0, 260) . ')');
$mkTicket(3, 1, 101);
$r = $run($move(3, 2, 0), 3);
dsF_ok($hist(3) !== '' && str_contains($hist(3), '0 approval(s) re-keyed'), '2c: a plain move with nothing to re-key still writes a history row (' . $hist(3) . ')');

// ---- 3: level 3 to "no department": kept because there is no department, not a permission problem
$mkTicket(4, 1, 101);
$mkApproval(40, 4, 'any', 'k-any-4');
$r = $run($move(4, 0, 0), 3);
dsF_ok(str_contains($flash($r), 'no department to answer') && !str_contains($flash($r), 'only a level-3'), '3: level 3 moving to no department: wording is not a level-3 requirement (' . substr($flash($r), 0, 220) . ')');

// ---- 4: contact-change flash has a sentence break before the re-key note
$mkTicket(5, 1, 101);
$mkApproval(50, 5, 'any', 'k-any-5');
$db->query("INSERT INTO contacts SET contact_id = 102, contact_name = 'A other', contact_email = 'a2@r13d.test', contact_client_id = 1");
$r = $run(['edit_ticket_contact' => 1, 'csrf_token' => 'x', 'ticket_id' => 5, 'contact' => 102, 'contact_notify' => 0], 3);   // IT-RT15: level 3 (level 2 may not change the contact of a gated ticket)
dsF_ok(preg_match("/A other\\. 1 pending client approval/", $flash($r)) === 1, '4: the re-key note is a separate sentence (' . substr($flash($r), 0, 200) . ')');

// ---- 5: "ask again" really unblocks: a new client approval supersedes the stale pending one of the same type (the old one was re-keyed, nobody holds its key)
$db->query("UPDATE settings SET config_smtp_host = 'smtp.r13d.test'");
$mkTicket(6, 1, 101);
$stale = $mkApproval(60, 6, 'any', 'k-stale-6');
$db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'technical', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'k-other-type', approval_task_id = 60");
putenv("RT12_LEVEL=3");   // IT-RT14: replacing a pending client approval needs level 3
$r = rtB_run('agent/post/task.php', [], ['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => 60, 'approval_scope' => 'client', 'approval_type' => 'any', 'recipients_confirm' => 1], 1, true, ['tests/support/rt12_stub_move.php']);
putenv("RT12_LEVEL");
$alive = (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 60 AND approval_type = 'any' AND approval_status = 'pending'");
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = $stale") === 0 && $alive === 1, "5a: the stale pending 'any' approval is replaced by the new one (pending 'any' rows: $alive; outcome " . ($r['outcome'] ?? '?') . ')');
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 60 AND approval_type = 'technical'") === 1, '5b: a pending approval of ANOTHER type is left alone');
dsF_ok(str_contains(json_encode($r['logs'] ?? []), 'superseded'), '5c: the replacement is audited (' . substr(json_encode($r['logs'] ?? []), 0, 200) . ')');

// ---- 6: an internal "specific" approval whose approver cannot open the new department is kept, counted and audited (never silently dropped)
$db->query("INSERT INTO user_roles SET role_id = 2, role_name = 'tech'"); $db->query("INSERT INTO user_role_permissions SET user_role_id = 2, module_id = 1, user_role_permission_level = 2");
$db->query("INSERT INTO users SET user_id = 30, user_name = 'bob', user_email = 'bob@r13d.test', user_type = 1, user_status = 1, user_role_id = 2");
$db->query("INSERT INTO user_client_permissions SET user_id = 30, client_id = 1");   // bob may open Dept A only
$mkTicket(7, 1, 101);
$db->query("INSERT INTO tasks SET task_id = 70, task_name = 'int', task_ticket_id = 7");
$db->query("INSERT INTO task_approvals SET approval_scope = 'internal', approval_type = 'specific', approval_required_user_id = 30, approval_status = 'pending', approval_created_by = 1, approval_url_key = 'k-int-7', approval_task_id = 70");
$r = $run($move(7, 2, 0), 3);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 70") === 1 && str_contains($flash($r), '1 pending internal approval'), '6a: kept and the agent is told (' . substr($flash($r), 0, 200) . ')');
dsF_ok(str_contains(json_encode($r['logs'] ?? []), 'internal approval') && str_contains($hist(7), '1 internal approval(s) stuck'), '6b: audited and in the history row (' . $hist(7) . ')');
$mkTicket(8, 1, 101);
$db->query("INSERT INTO tasks SET task_id = 80, task_name = 'int2', task_ticket_id = 8");
$db->query("INSERT INTO task_approvals SET approval_scope = 'internal', approval_type = 'specific', approval_required_user_id = 30, approval_status = 'pending', approval_created_by = 1, approval_url_key = 'k-int-8', approval_task_id = 80");
$r = $run($move(8, 1, 101), 3);
dsF_ok(!str_contains($flash($r), 'internal approval'), '6c: a move that keeps the department says nothing about internal approvals');

// ---- 7: a level-2 technician cannot name his OWN portal contact (same e-mail as his agent account) on a ticket with pending client approvals
$db->query("INSERT INTO contacts SET contact_id = 203, contact_name = 'Tech as contact', contact_email = 'tester@r13d.test', contact_client_id = 2");
$mkTicket(9, 1, 101);
$mkApproval(90, 9, 'any', 'k-any-9');
$r = $run($move(9, 2, 203), 2, ['RT13_EMAIL' => 'Tester@R13D.test']);
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 9") === 1 && str_contains($flash($r), 'sign-off'), '7a: level 2: refused, ticket stays (' . substr($flash($r), 0, 160) . ')');
$r = $run($move(9, 2, 203), 3, ['RT13_EMAIL' => 'tester@r13d.test']);
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 9") === 2, '7b: level 3 may');
$mkTicket(10, 1, 101);
$mkApproval(100, 10, 'any', 'k-any-10');
$r = $run($move(10, 2, 0), 2, ['RT13_EMAIL' => 'someone.else@r13d.test']);
dsF_ok((int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 10") === 1, '7c: IT-RT15: level 2 moving with another contact (or none) is refused as well (one rule)');

// ---- 8: a contact-only change records the re-key in the history row and the audit log (not only in the flash)
$mkTicket(11, 1, 101);
$mkApproval(110, 11, 'any', 'k-any-11');
$r = $run(['edit_ticket_contact' => 1, 'csrf_token' => 'x', 'ticket_id' => 11, 'contact' => 102, 'contact_notify' => 0], 3);
dsF_ok(str_contains($hist(11), '1 approval(s) re-keyed') && str_contains(json_encode($r['logs'] ?? []), '1 pending client approval(s) re-keyed'), '8: history row and audit log name the re-key (' . $hist(11) . ')');
dsF_done();
