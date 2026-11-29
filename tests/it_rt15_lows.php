<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT15 lane D, the smaller items: (1) the role flags of a contact that HAS a portal login are level 3 even with no pending approval (edit_contact, bulk_edit_contact_role); (2) a form
 * without the sign-in field (portal switched off) is not reported as a held "sign-in method change"; (3) a contact whose login is an agent role: its e-mail is held below level 3 and the
 * "not changed" note survives in the final flash; (4) a task with a client approval is not renamed below level 3; (5) anonymise redacts the ticket_history rows; (6) logDescriptionStored()
 * is exactly the text logAction() stores; (7) the training device pages list only accessible departments. Scratch DB, real handlers. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$root = dirname(__DIR__);
foreach (['tasks', 'tickets', 'task_approvals', 'ticket_history', 'contacts', 'clients', 'logs', 'users'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r15l.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO users SET user_id = 40, user_name = 'Portal Pat', user_email = 'pat@r15l.test', user_type = 2, user_status = 1, user_auth_method = 'local'");
$db->query("INSERT INTO users SET user_id = 41, user_name = 'Agent Alex', user_email = 'alex@r15l.test', user_type = 1, user_status = 1, user_role_id = 7, user_auth_method = 'local'");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = '', config_smtp_provider = '' WHERE company_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 103, contact_name = 'Login A', contact_email = 'pat@r15l.test', contact_client_id = 1, contact_user_id = 40");
$db->query("INSERT INTO contacts SET contact_id = 104, contact_name = 'Agent contact', contact_email = 'alex@r15l.test', contact_client_id = 1, contact_user_id = 41");
$db->query("INSERT INTO contacts SET contact_id = 105, contact_name = 'No login', contact_email = 'nl@r15l.test', contact_client_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$run = function (string $handler, array $post, int $level, array $get = [], array $env = [], string $stub = 'tests/support/rt13_stub_contact.php') {
    $env += ['RT12_LEVEL' => (string) $level];
    foreach ($env as $k => $v) { putenv("$k=$v"); }
    $r = rtB_run($handler, $get, $post, 1, true, [$stub]);
    foreach (array_keys($env) as $k) { putenv($k); }
    return $r;
};
$flash = fn(array $r) => json_encode($r['flashes'] ?? []);
$logs = fn(array $r) => json_encode($r['logs'] ?? []);
$base = ['csrf_token' => 'x', 'name' => 'Login A', 'title' => 't', 'department' => '', 'phone_country_code' => '', 'phone' => '', 'extension' => '', 'mobile_country_code' => '', 'mobile' => '', 'notes' => '', 'pin' => ''];

echo "-- 1: roles of a contact with a portal login, no pending approval\n";
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 103, 'email' => 'pat@r15l.test', 'auth_method' => 'local', 'contact_technical' => 1, 'contact_primary' => 1], 2);
dsF_ok((int) $val("SELECT contact_technical + contact_primary FROM contacts WHERE contact_id = 103") === 0 && str_contains($flash($r), 'role change'), '1a: level 2 cannot flag a contact that has a portal login (technical / primary), and is told (' . substr($flash($r), 0, 150) . ')');
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 105, 'name' => 'No login', 'email' => 'nl@r15l.test', 'contact_technical' => 1], 2);
dsF_ok((int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 105") === 0, '1b: IT-RT17: the technical / primary / billing role of ANY contact is level 3 even when nothing is pending (was: a contact without a login could be flagged at level 2)');
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 103, 'email' => 'pat@r15l.test', 'auth_method' => 'local', 'contact_technical' => 1], 3);
dsF_ok((int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 103") === 1, '1c: level 3 may');
$db->query("UPDATE contacts SET contact_technical = 0 WHERE contact_id = 103");
$r = $run('agent/post/contact.php', ['bulk_edit_contact_role' => 1, 'csrf_token' => 'x', 'bulk_contact_important' => 0, 'bulk_contact_billing' => 1, 'bulk_contact_technical' => 1, 'contact_ids' => [103, 105]], 2);
dsF_ok((int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 103") === 0 && (int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 105") === 0, '1d: IT-RT17: bulk_edit_contact_role at level 2 changes neither the login contact nor the other (roles are level 3)');
$r = $run('agent/post/contact.php', ['bulk_edit_contact_role' => 1, 'csrf_token' => 'x', 'bulk_contact_important' => 0, 'bulk_contact_billing' => 1, 'bulk_contact_technical' => 1, 'contact_ids' => [103, 105]], 3);
dsF_ok((int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 105") === 1, '1e: level 3 bulk-sets the roles');
$db->query("UPDATE contacts SET contact_technical = 0, contact_billing = 0 WHERE contact_id IN (103, 105)");

echo "-- 2/3: sign-in field absent; agent-role login\n";
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 103, 'email' => 'pat@r15l.test'], 2);   // IT-RT17: portal switched off = the field is NOT posted (an empty posted value is the select's "No Access")
dsF_ok(!str_contains($flash($r), 'sign-in') && !str_contains($logs($r), 'sign-in'), '2: an empty sign-in field (portal switched off) is not a "held sign-in method change" and writes no false audit row (' . $flash($r) . ')');
$r = $run('agent/post/contact.php', $base + ['edit_contact' => 1, 'contact_id' => 104, 'name' => 'Agent contact', 'email' => 'redirect@r15l.test', 'auth_method' => 'local'], 2);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 104") === 'alex@r15l.test', '3a: the e-mail of a contact whose login is an AGENT role is held at level 2');
dsF_ok(str_contains($flash($r), 'agent role') && str_contains($flash($r), 'e-mail change'), '3b: and the "login not changed" note is in the one final flash (' . substr($flash($r), 0, 260) . ')');

echo "-- 4: rename of a task that has a client approval\n";
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_contact_id = 105, ticket_prefix = 'T', ticket_number = 1, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'gk'");
$db->query("INSERT INTO tasks SET task_id = 10, task_name = 'Replace the switch', task_ticket_id = 1");
$db->query("INSERT INTO tasks SET task_id = 11, task_name = 'Plain task', task_ticket_id = 1");
$db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = 'approved', approval_created_by = 1, approval_url_key = 'k', approval_task_id = 10");
$edit = fn(int $id, string $name) => ['edit_ticket_task' => 1, 'csrf_token' => 'x', 'task_id' => $id, 'name' => $name, 'completion_estimate' => 0];
$S = 'tests/support/rt14_stub_task.php';
$r = $run('agent/post/task.php', $edit(10, 'Wipe the CEO laptop'), 2, [], [], $S);
dsF_ok((string) $val("SELECT task_name FROM tasks WHERE task_id = 10") === 'Replace the switch' && str_contains($logs($r), 'without the level-3 permission'), '4a: level 2 cannot rename a task whose client approval was given (audited)');
$r = $run('agent/post/task.php', $edit(10, 'Replace the switch'), 2, [], [], $S);
dsF_ok(str_contains($flash($r), 'edited'), '4b: saving the same name (estimate only) is fine');
$r = $run('agent/post/task.php', $edit(11, 'Renamed plain'), 2, [], [], $S);
dsF_ok((string) $val("SELECT task_name FROM tasks WHERE task_id = 11") === 'Renamed plain', '4c: a task without an approval renames at level 2');
$r = $run('agent/post/task.php', $edit(10, 'Replace the switch (rack 2)'), 3, [], [], $S);
dsF_ok((string) $val("SELECT task_name FROM tasks WHERE task_id = 10") === 'Replace the switch (rack 2)', '4d: level 3 may');

echo "-- 5: anonymise redacts ticket_history\n";
$db->query("INSERT INTO contacts SET contact_id = 106, contact_name = 'Zed Quux', contact_email = 'zq@r15l.test', contact_client_id = 1");
$db->query("INSERT INTO tickets SET ticket_id = 2, ticket_client_id = 1, ticket_contact_id = 106, ticket_prefix = 'T', ticket_number = 2, ticket_subject = 'Quux printer', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'gk2'");
$db->query("INSERT INTO ticket_history SET ticket_history_status = 'Open', ticket_history_description = 'Contact changed: Zed Quux to Sam, watcher zq@r15l.test added', ticket_history_ticket_id = 2");
$r = $run('agent/post/contact.php', [], 3, ['anonymize_contact' => 106, 'csrf_token' => 'x']);
$h = (string) $val("SELECT ticket_history_description FROM ticket_history WHERE ticket_history_ticket_id = 2");
dsF_ok(!str_contains($h, 'Zed Quux') && !str_contains($h, 'zq@r15l.test') && str_contains($h, 'Sam'), '5: the history row no longer names the anonymised contact or the e-mail (' . $h . ')');

echo "-- 6: logDescriptionStored == what logAction stores\n";
foreach (['rivetLogClockSql', 'logOneLine', 'logDescriptionStored', 'logAction', 'logPlain'] as $fn) { rtB_load_functions($root . '/functions.php', [$fn]); }
$mysqli = $db; $session_name = 'Tech'; $session_ip = '127.0.0.1'; $session_user_agent = 'x'; $session_user_id = 0;
$db->query("SET NAMES utf8mb4");
$cases = ["Too many sign-in attempts for a\x1bb@x.com", "refused O\\'Neil and Ann \\\"Q\\\"", "tab\there \u{2028} line", str_repeat('x', 1200), "mixed O\\'Neil and a bare ' quote"];
$okAll = true;
foreach ($cases as $c) {
    $db->query("DELETE FROM logs");
    logAction('T', 'A', $c);
    $stored = (string) $db->query("SELECT log_description FROM logs ORDER BY log_id DESC LIMIT 1")->fetch_row()[0];
    if ($stored !== logDescriptionStored($c, true)) { $okAll = false; echo "  mismatch for " . json_encode(substr($c, 0, 40)) . ": " . json_encode(substr($stored, 0, 60)) . " vs " . json_encode(substr(logDescriptionStored($c, true), 0, 60)) . "\n"; }
}
dsF_ok($okAll, '6: for control characters, escaped quotes, U+2028, a 1200-byte text and mixed text, the helper equals the stored row');

echo "-- 7: training device pages\n";
foreach (['agent/training_device_setup.php', 'agent/training_device_bulk.php'] as $f) {
    dsF_ok(str_contains((string) file_get_contents("$root/$f"), '$access_permission_query'), "7: $f lists only the departments the user may access");
}
dsF_done();
