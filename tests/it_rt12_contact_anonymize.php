<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 lane D: anonymising a contact whose name / e-mail holds an apostrophe also redacts the RAW text in log rows, ticket subjects, details and replies (logAction now
 * stores an apostrophe name as typed; the needles were the sanitizeInput() copies, O\'Brien, which matched nothing). Scratch DB; handler in a child process. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tickets', 'ticket_replies', 'contacts', 'clients', 'logs', 'users'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r12c.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO contacts SET contact_id = 7, contact_name = \"Pat O'Brien\", contact_email = \"pat.o'brien@r12c.test\", contact_phone = '555-0100', contact_client_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Edit', log_description = \"adm edited contact Pat O'Brien (pat.o'brien@r12c.test)\", log_client_id = 1, log_user_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Edit', log_description = 'old row Pat O\\\\\\'Brien', log_client_id = 1, log_user_id = 1");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_contact_id = 7, ticket_subject = \"Help from Pat O'Brien\", ticket_details = \"mail pat.o'brien@r12c.test\", ticket_status = 1");
$db->query("INSERT INTO ticket_replies SET ticket_reply_ticket_id = 1, ticket_reply = \"thanks, Pat O'Brien\", ticket_reply_type = 'Public', ticket_reply_by = 0");
$pre = 'tests/support/rt12_stub_anon.php';
file_put_contents(dirname(__DIR__) . "/$pre", "<?php\nrequire_once __DIR__ . '/rt9_stub_ticket.php';\nif (!function_exists('contactPlainPortalLogin')) { function contactPlainPortalLogin(\$m, \$id) { return 0; } }\nif (!function_exists('userRevokeBearerCredentials')) { function userRevokeBearerCredentials(...\$a) {} }\n");
$r = rtB_run('agent/post/contact.php', ['anonymize_contact' => 7, 'csrf_token' => 'x'], [], 1, true, [$pre]);
@unlink(dirname(__DIR__) . "/$pre");
$all = json_encode($db->query("SELECT log_description FROM logs")->fetch_all()) . json_encode($db->query("SELECT ticket_subject, ticket_details FROM tickets")->fetch_all()) . json_encode($db->query("SELECT ticket_reply FROM ticket_replies")->fetch_all());
dsF_ok(!stripos($all, "O'Brien") && !stripos($all, "O\\\\'Brien") && !stripos($all, "pat.o'brien") && !stripos($all, 'Brien'), '1: no form of the name or e-mail survives in logs, ticket subject / details or replies (' . ($r['outcome'] ?? '?') . ': ' . $all . ')');
dsF_done();
