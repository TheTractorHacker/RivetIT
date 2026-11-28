<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane D: agent/post/contact.php. (1) anonymise: a short ONE-word name ("Ed") and a first name no longer rewrite other people's / unrelated log rows; formatted phone numbers and
 * invalid UTF-8 are redacted; the contact's own rows still are. (2) move_contact_department: technical / billing flags do not follow the person, the old department's technical /
 * billing approval links they held are re-keyed, their watcher rows on old tickets go, and unlinked open tickets are counted and named. Scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tickets', 'ticket_replies', 'ticket_watchers', 'contacts', 'clients', 'logs', 'users', 'tasks', 'task_approvals', 'projects'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r14c.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$stub = ['tests/support/rt13_stub_contact.php'];
// ---- 1: anonymize "Ed" (one-word name) and "Al Smith"
$db->query("INSERT INTO contacts SET contact_id = 8, contact_name = 'Ed', contact_email = 'ed@r14c.test', contact_phone = '5551234567', contact_client_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Ticket', log_action = 'Edit', log_description = 'edited created tickets', log_client_id = 1, log_user_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Ticket', log_action = 'Edit', log_description = 'Ed Agent edited the printer; call (555) 123-4567 or 555.123.4567 or ed@r14c.test', log_client_id = 1, log_user_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Edit', log_description = 'edited contact Ed (ed@r14c.test)', log_client_id = 1, log_user_id = 1, log_entity_id = 8");
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Edit', log_description = 'caf\xe9 raw byte Ed ed@r14c.test', log_client_id = 1, log_user_id = 1");
$r = rtB_run('agent/post/contact.php', ['anonymize_contact' => 8, 'csrf_token' => 'x'], [], 1, true, $stub);
$l = $db->query("SELECT log_description FROM logs ORDER BY log_id")->fetch_all();
dsF_ok($l[0][0] === 'edited created tickets', '1a: the one-word name "Ed" does not rewrite "edited created" (' . $l[0][0] . ')');
dsF_ok(str_contains($l[1][0], 'Ed Agent edited') && !str_contains($l[1][0], 'ed@r14c.test'), '1b: another person\'s row ("Ed Agent") keeps the first name, but the e-mail is redacted (' . $l[1][0] . ')');
dsF_ok(!str_contains($l[1][0], '123-4567') && !str_contains($l[1][0], '123.4567') && !str_contains($l[1][0], '555) 123'), '1c: the phone number is redacted however it was formatted (' . $l[1][0] . ')');
dsF_ok(!preg_match('/\bEd\b/', $l[2][0]) && !str_contains($l[2][0], 'ed@'), '1d: the contact\'s own Contact row is redacted in full (' . $l[2][0] . ')');
dsF_ok(!str_contains($l[3][0], 'ed@r14c.test'), '1e: a row with an invalid UTF-8 byte is still redacted (' . bin2hex(substr($l[3][0], 0, 8)) . ' ... ' . $l[3][0] . ')');
// ---- 2: move_contact_department
$db->query("INSERT INTO contacts SET contact_id = 96, contact_name = 'Mover', contact_email = 'mover@r14c.test', contact_client_id = 1, contact_technical = 1, contact_billing = 1");
$db->query("INSERT INTO contacts SET contact_id = 97, contact_name = 'Stays', contact_email = 'stays@r14c.test', contact_client_id = 1, contact_technical = 1");
$db->query("INSERT INTO tickets SET ticket_id = 190, ticket_client_id = 1, ticket_contact_id = 96, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'g190'");
$db->query("INSERT INTO tickets SET ticket_id = 191, ticket_client_id = 1, ticket_contact_id = 97, ticket_subject = 'S2', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'g191'");
$db->query("INSERT INTO tasks SET task_id = 900, task_name = 't', task_ticket_id = 190");
$db->query("INSERT INTO tasks SET task_id = 901, task_name = 't2', task_ticket_id = 191");
$db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'technical', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'k-tech-191', approval_task_id = 901");
$db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'k-any-191', approval_task_id = 901");
$db->query("INSERT INTO ticket_watchers SET watcher_name = 'Mover', watcher_email = 'MOVER@r14c.test', watcher_ticket_id = 191");
putenv('RT12_LEVEL=3');   // IT-RT15: the move of a contact out of a department with a pending client approval is a level-3 action
$r = rtB_run('agent/post/contact.php', [], ['move_contact_department' => 1, 'csrf_token' => 'x', 'contact_id' => 96, 'new_client_id' => 2], 1, true, $stub);
dsF_ok((int) $val("SELECT contact_technical + contact_billing FROM contacts WHERE contact_id = 96") === 0, '2a: the technical / billing flags do not follow the person to the new department');
dsF_ok((string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_type = 'technical'") !== 'k-tech-191' && (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_type = 'any'") !== 'k-any-191', '2b: (IT-RT16) the old department\'s technical approval link he held is re-keyed, and so is the any-type approval a technical / primary contact saw in the portal');
dsF_ok((int) $val("SELECT COUNT(*) FROM ticket_watchers WHERE watcher_ticket_id = 191") === 0 && (string) $val("SELECT ticket_url_key FROM tickets WHERE ticket_id = 191") !== 'g191', '2c: he stops following the old department\'s tickets (watcher row gone, guest link rotated)');
$fl = json_encode($r['flashes'] ?? []); $lg = json_encode($r['logs'] ?? []);
dsF_ok(str_contains($fl, 'lost this contact') && str_contains($lg, '#190') && str_contains($fl, 'new contact'), '2d: the unlinked open ticket is counted and named, and the agent is told to set a contact (' . substr($fl, 0, 260) . ')');
dsF_done();
