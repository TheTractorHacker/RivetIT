<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane D: ticket_history rows. (1) a contact-only change_client_ticket (same department) and an edit_ticket contact change write a row, the count first; (2) a 340-byte
 * agent name cannot push the count out or overflow the column; (3) the department-move audit row names the old and the new department and the counts; (4) agent/ticket.php renders
 * the history (static). Scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'ticket_watchers', 'ticket_history', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r14d.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = '', config_smtp_provider = '' WHERE company_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'First', contact_email = 'a@r14d.test', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 102, contact_name = 'Second', contact_email = 'b@r14d.test', contact_client_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$run = function (array $post, int $level = 2, array $env = []): array {
    $env += ['RT12_LEVEL' => (string) $level];
    foreach ($env as $k => $v) { putenv("$k=$v"); }
    $r = rtB_run('agent/post/ticket.php', [], $post, 1, true, ['tests/support/rt12_stub_move.php']);
    foreach (array_keys($env) as $k) { putenv($k); }
    return $r;
};
$mk = function (int $id, int $client, int $contact) use ($db): void { $db->query("DELETE FROM ticket_history WHERE ticket_history_ticket_id = $id"); $db->query("DELETE FROM tickets WHERE ticket_id = $id"); $db->query("INSERT INTO tickets SET ticket_id = $id, ticket_client_id = $client, ticket_contact_id = $contact, ticket_prefix = 'T', ticket_number = $id, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'k$id'"); };
$hist = fn(int $t) => (string) $val("SELECT ticket_history_description FROM ticket_history WHERE ticket_history_ticket_id = $t ORDER BY ticket_history_id DESC LIMIT 1");
$hcount = fn(int $t) => (int) $val("SELECT COUNT(*) FROM ticket_history WHERE ticket_history_ticket_id = $t");
$appr = function (int $task, int $ticket) use ($db): void { $db->query("INSERT INTO tasks SET task_id = $task, task_name = 't$task', task_ticket_id = $ticket"); $db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'ak$task', approval_task_id = $task"); };
// 1: change_client_ticket contact-only, same department
$mk(1, 1, 101); $appr(10, 1);
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'new_client_id' => 1, 'new_contact_id' => 102], 3);   // IT-RT15: level 3 (level 2 may not change the contact of a gated ticket)
dsF_ok($hcount(1) === 1 && str_starts_with($hist(1), 'Contact changed (1 approval(s) re-keyed): '), '1a: a contact-only change_client_ticket writes a history row, count first (' . $hist(1) . ')');
dsF_ok(str_contains(json_encode($r['logs'] ?? []), 'contact (department #1): 1 approval(s) re-keyed'), '1b: and the audit row carries the counts (' . substr(json_encode($r['logs'] ?? []), 0, 200) . ')');
// no change of contact: no row
$mk(2, 1, 101);
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 2, 'new_client_id' => 1, 'new_contact_id' => 101]);
dsF_ok($hcount(2) === 0 && !str_contains(json_encode($r['logs'] ?? []), 'changed ticket client'), '1c: no contact change, no row, and (IT-RT15) no "changed ticket client" audit row either');
// 2: long agent name
$mk(3, 1, 101); $appr(30, 3);
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 3, 'new_client_id' => 1, 'new_contact_id' => 102], 3, ['RT12_NAME' => str_repeat('N', 340)]);
dsF_ok($hcount(3) === 1 && strlen($hist(3)) <= 255 && str_starts_with($hist(3), 'Contact changed (1 approval(s) re-keyed): '), '2: a 340-byte agent name: the count survives, the row fits the column (' . strlen($hist(3)) . ' bytes)');
// 3: edit_ticket contact change
$mk(4, 1, 101); $appr(40, 4);
$r = $run(['edit_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 4, 'subject' => 'S', 'priority' => 'Low', 'details' => 'd', 'contact_id' => 102, 'assigned_to' => 0, 'category_id' => 0, 'vendor_ticket_number' => '', 'asset_id' => 0, 'vendor_id' => 0, 'location_id' => 0], 3);
dsF_ok($hcount(4) === 1 && str_starts_with($hist(4), 'Contact changed (1 approval(s) re-keyed): '), '3: an edit_ticket contact change writes a history row (' . $hist(4) . ' | ' . json_encode($r['flashes'] ?? []) . ')');
// 4: department move: audit row names both departments
$mk(5, 1, 101);
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 5, 'new_client_id' => 2, 'new_contact_id' => 0], 3);
dsF_ok(str_contains(json_encode($r['logs'] ?? []), 'from department #1 to #2') && $hcount(5) === 1, '4: the department-move audit row names old and new department (' . substr(json_encode($r['logs'] ?? []), 0, 160) . ')');
// 5: static: the page renders ticket_history
$t = (string) file_get_contents(dirname(__DIR__) . '/agent/ticket.php');
dsF_ok(str_contains($t, 'mysqli_fetch_assoc($sql_ticket_events)') && str_contains($t, 'ticket_history_description'), '5: agent/ticket.php renders the ticket_history rows');
dsF_done();
