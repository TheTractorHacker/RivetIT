<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT16 lane D: the smaller fixes. REAL handlers (rtB child processes) and the real functions.php helpers on the scratch DB.
 *  logDescriptionStored(): the 1000-byte cut is the DEFAULT, so the dedupe callers compare the text logAction really stores; logAuth() / logApp() escape what they interpolate;
 *  bulk_edit_contact_role: one reason per skip, the audit row counts the contacts actually changed; add_contact: the flash names only the reasons that applied and the webhook
 *  carries the stored e-mail; edit_contact: a phone-only save of a contact with an agent-role login ends in no warning, a level-3 save with the portal switched off keeps the login's
 *  sign-in method; the signed outtake uses the RAW name for the PDF line, the note and the result. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
mysqli_report(MYSQLI_REPORT_OFF);
$root = dirname(__DIR__);
// -- functions.php helpers
$GLOBALS['mysqli'] = $db; $mysqli = $db; $session_name = 'Tester'; $session_ip = '203.0.113.5'; $session_user_agent = "UA'x"; $session_user_id = 0;
rtB_load_functions($root . '/functions.php', ['logPlain', 'logOneLine', 'logDescriptionStored', 'logAuth', 'logApp']);
$long = str_repeat('é', 700);   // 1400 bytes
dsF_ok(strlen(logDescriptionStored($long)) <= 1000 && strlen(logDescriptionStored($long, false)) === 1400, 'S1: logDescriptionStored() cuts to the 1000-byte column by default (the dedupe text matches the stored row); $cut = false keeps the audit text whole');
$db->query("DELETE FROM auth_logs"); $db->query("DELETE FROM app_logs");
logAuth("1", "it's a 'quoted' detail \\"); logApp("Cat'egory", "info", "details'x");
$a = $db->query("SELECT auth_log_details, auth_log_user_agent FROM auth_logs LIMIT 1")->fetch_row();
$b = $db->query("SELECT app_log_category, app_log_details FROM app_logs LIMIT 1")->fetch_row();
dsF_ok($a !== null && $a[0] === "it's a 'quoted' detail \\" && $a[1] === "UA'x" && $b !== null && $b[0] === "Cat'egory" && $b[1] === "details'x" && $session_user_agent === "UA'x", 'S2: logAuth() and logApp() escape every value they interpolate (quotes and a backslash stored as typed, the globals untouched)');
// -- contacts
foreach (['tasks', 'tickets', 'task_approvals', 'task_approval_recipients', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r16l.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO users SET user_id = 40, user_name = 'Login A', user_email = 'a@r16l.test', user_type = 2, user_status = 1, user_auth_method = 'local'");
$db->query("INSERT INTO users SET user_id = 41, user_name = 'Role Login', user_email = 'r@r16l.test', user_type = 2, user_status = 1, user_role_id = 2, user_auth_method = 'local'");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.239' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = 'smtp.r16l.test', config_client_portal_enable = 1 WHERE company_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'L1', contact_email = 'a@r16l.test', contact_client_id = 1, contact_user_id = 40");
$db->query("INSERT INTO contacts SET contact_id = 102, contact_name = 'L2', contact_email = 'b@r16l.test', contact_client_id = 1, contact_user_id = 40");
$db->query("INSERT INTO contacts SET contact_id = 103, contact_name = 'Role', contact_email = 'r@r16l.test', contact_client_id = 1, contact_user_id = 41");
$flash = fn(array $r) => json_encode($r['flashes'] ?? []);
$logs = fn(array $r) => json_encode($r['logs'] ?? []);
$ct = function (array $post, int $client, int $support) {
    putenv("RT16_CLIENT=$client"); putenv("RT16_SUPPORT=$support"); putenv('RT13_EMAIL=tester@r16l.test');
    $r = rtB_run('agent/post/contact.php', [], $post, 1, true, ['tests/it_rt16_stub_contact.php']);
    putenv('RT16_CLIENT'); putenv('RT16_SUPPORT'); putenv('RT13_EMAIL');
    return $r;
};
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$base = ['csrf_token' => 'x', 'name' => 'X', 'title' => 'new title', 'department' => '', 'phone_country_code' => '', 'phone' => '', 'extension' => '', 'mobile_country_code' => '', 'mobile' => '', 'notes' => '', 'pin' => ''];
$r = $ct(['bulk_edit_contact_role' => 1, 'csrf_token' => 'x', 'bulk_contact_important' => 0, 'bulk_contact_billing' => 1, 'bulk_contact_technical' => 0, 'contact_ids' => [101, 102]], 2, 2);
dsF_ok(str_contains($flash($r), 'portal login') && !str_contains($flash($r), 'sign-off') && str_contains($logs($r), 'for 0 of 2 contacts'), 'S3: bulk role change skipped by the portal-login rule (nothing pending): the flash says so and the audit row counts 0 of 2 (' . substr($flash($r), 0, 150) . ')');
$r = $ct($base + ['add_contact' => 1, 'client_id' => 1, 'name' => 'Fresh', 'email' => 'fresh@r16l.test', 'auth_method' => 'local', 'contact_password' => 'Known-Pass-123!'], 2, 2);
dsF_ok(str_contains($flash($r), 'ignored') && !str_contains($flash($r), 'sign-off approval is pending'), 'S4: add_contact below level 3 with nothing pending: the flash names the portal-login rule only (' . substr($flash($r), 0, 170) . ')');
$r = $ct($base + ['edit_contact' => 1, 'contact_id' => 103, 'phone' => '555-0100', 'email' => 'r@r16l.test'], 2, 2);
dsF_ok(!str_contains($flash($r), 'agent role') && str_contains($flash($r), 'updated'), 'S5: a phone-only save of a contact whose login has an agent role: no warning about the login (' . substr($flash($r), 0, 120) . ')');
$r = $ct($base + ['edit_contact' => 1, 'contact_id' => 103, 'email' => 'new-r@r16l.test'], 2, 2);
dsF_ok(str_contains($flash($r), 'agent role') || str_contains($flash($r), 'ignored'), 'S5b: ... while a changed login field still says so (' . substr($flash($r), 0, 120) . ')');
$r = $ct($base + ['edit_contact' => 1, 'contact_id' => 101, 'email' => 'a@r16l.test'], 3, 3);   // IT-RT17: portal off = no auth_method field at all
dsF_ok((string) $val("SELECT user_auth_method FROM users WHERE user_id = 40") === 'local', 'S6: a level-3 save with the portal switched off (no sign-in method posted) keeps the login\'s sign-in method');
// -- anonymise: a one-word name is redacted in the Ticket log rows of tickets HE raised (and only those), and in the history of his ticket that moved to another department
$db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO contacts SET contact_id = 120, contact_name = 'Pat', contact_email = 'pat@r16l.test', contact_client_id = 1");
$db->query("INSERT INTO tickets SET ticket_id = 301, ticket_client_id = 1, ticket_contact_id = 120, ticket_prefix = 'T', ticket_number = 1, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1");
$db->query("INSERT INTO tickets SET ticket_id = 302, ticket_client_id = 2, ticket_contact_id = 120, ticket_prefix = 'T', ticket_number = 2, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1");
$db->query("INSERT INTO tickets SET ticket_id = 303, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = 3, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1");
$db->query("DELETE FROM logs");
$db->query("INSERT INTO logs SET log_type = 'Ticket', log_action = 'Modify', log_description = 'Pat rang back about the printer', log_client_id = 1, log_entity_id = 301");
$db->query("INSERT INTO logs SET log_type = 'Ticket', log_action = 'Modify', log_description = 'Pat from the vendor rang', log_client_id = 1, log_entity_id = 303");
$db->query("INSERT INTO ticket_history SET ticket_history_status = 'Open', ticket_history_description = 'Contact changed: Pat to Sam', ticket_history_ticket_id = 302");
putenv('RT16_CLIENT=3'); putenv('RT16_SUPPORT=3');
$r = rtB_run('agent/post/contact.php', ['anonymize_contact' => 120, 'csrf_token' => 'x'], [], 1, true, ['tests/it_rt16_stub_contact.php']);
putenv('RT16_CLIENT'); putenv('RT16_SUPPORT');
dsF_ok(str_contains((string) $val("SELECT log_description FROM logs WHERE log_entity_id = 301"), '*****') && str_contains((string) $val("SELECT log_description FROM logs WHERE log_entity_id = 303"), 'Pat from the vendor'), 'S9: the one-word name is redacted in the Ticket log row of a ticket HE raised, not in another person\'s ticket row');
dsF_ok(str_contains((string) $val("SELECT ticket_history_description FROM ticket_history WHERE ticket_history_ticket_id = 302"), '*****') || !str_contains((string) $val("SELECT ticket_history_description FROM ticket_history WHERE ticket_history_ticket_id = 302"), 'Pat to'), 'S10: and in the history of his ticket that now sits in another department (' . $val("SELECT ticket_history_description FROM ticket_history WHERE ticket_history_ticket_id = 302") . ')');
// -- outtake: raw name
$o = (string) file_get_contents($root . '/includes/outtake_functions.php');
dsF_ok(str_contains($o, "['', \$signed_name_raw]") && str_contains($o, 'signed by $signed_name_raw on $signed_at_str') && str_contains($o, "'signed_name' => \$signed_name_raw") && str_contains($o, "outtake_signed_name = '\$signed_name_sql'"), 'S7: signOuttakeForm: SQL gets the escaped copy, the PDF line, the ticket note, the audit row and the result get the RAW name (source check: the PDF library is not run here)');
dsF_ok(!str_contains($o, 'sanitizeInputRaw'), 'S8: includes/outtake_functions.php does not call sanitizeInputRaw() (the reviewed head never did: the Medium was about a beta working tree)');
dsF_done();
