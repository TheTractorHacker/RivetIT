<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane D: agent/post/contact.php. A level-2 Technician (module_client 2) cannot create or reset a department contact's portal login: new login, password, the e-mail of a
 * contact that has a login, the sign-in method are all level 3; the other contact fields still save; every held change is named in ONE final flash and an audit row; level 3
 * changes them and the change is audited. Driven through the real handler (child process). Scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tickets', 'contacts', 'clients', 'logs', 'users', 'tasks', 'task_approvals'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r14d.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO users SET user_id = 20, user_name = 'Pat', user_email = 'pat@r14d.test', user_password = 'orig-hash', user_auth_method = 'local', user_type = 2, user_status = 1");
$db->query("INSERT INTO contacts SET contact_id = 70, contact_name = 'Pat', contact_email = 'pat@r14d.test', contact_client_id = 1, contact_user_id = 20, contact_title = 'old title'");
$db->query("INSERT INTO contacts SET contact_id = 71, contact_name = 'Nologin', contact_email = 'nl@r14d.test', contact_client_id = 1, contact_user_id = 0");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$run = function (array $post, int $level): array {
    putenv("RT12_LEVEL=$level");
    $r = rtB_run('agent/post/contact.php', [], $post, 1, true, ['tests/support/rt13_stub_contact.php']);
    putenv('RT12_LEVEL');
    return $r;
};
$base = ['csrf_token' => 'x', 'name' => 'Pat', 'title' => 'new title', 'department' => '', 'phone_country_code' => '', 'phone' => '', 'extension' => '', 'mobile_country_code' => '', 'mobile' => '', 'notes' => '', 'pin' => ''];
// ---- 1: level 2 edits the login-bearing contact: e-mail redirect + method change + password
$r = $run($base + ['edit_contact' => 1, 'contact_id' => 70, 'email' => 'attacker@r14d.test', 'auth_method' => 'azure', 'contact_password' => 'Known-Pass-1!'], 2);
dsF_ok((string) $val("SELECT user_email FROM users WHERE user_id = 20") === 'pat@r14d.test', '1a: level 2: the portal login e-mail is NOT changed');
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 70") === 'pat@r14d.test', '1b: nor the contact e-mail of a contact with a login (approval mail and login reset stay with the real owner)');
dsF_ok((string) $val("SELECT user_auth_method FROM users WHERE user_id = 20") === 'local' && (string) $val("SELECT user_password FROM users WHERE user_id = 20") === 'orig-hash', '1c: sign-in method and password unchanged');
dsF_ok((string) $val("SELECT contact_title FROM contacts WHERE contact_id = 70") === 'new title', '1d: other contact fields still save at level 2');
$flash = json_encode($r['flashes'] ?? []);
dsF_ok(count($r['flashes'] ?? []) === 1 && str_contains($flash, 'level-3') && str_contains($flash, 'e-mail') && str_contains($flash, 'password'), '1e: ONE final flash names what was ignored (' . substr($flash, 0, 230) . ')');
dsF_ok(str_contains(json_encode($r['logs'] ?? []), 'below level 3') , '1f: an audit row records the refused attempt');
// same e-mail (no change) at level 2: no "held" noise for e-mail
$r = $run($base + ['edit_contact' => 1, 'contact_id' => 70, 'email' => 'PAT@r14d.test', 'auth_method' => 'local'], 2);
dsF_ok(!str_contains(json_encode($r['flashes'] ?? []), 'ignored'), '1g: an unchanged e-mail / method at level 2 saves quietly (' . substr(json_encode($r['flashes'] ?? []), 0, 100) . ')');
// ---- 2: level 2 on a contact without a login: no login is created
$r = $run($base + ['edit_contact' => 1, 'contact_id' => 71, 'name' => 'Nologin', 'email' => 'nl@r14d.test', 'auth_method' => 'local', 'contact_password' => 'Known-Pass-2!'], 2);
dsF_ok((int) $val("SELECT contact_user_id FROM contacts WHERE contact_id = 71") === 0 && (int) $val("SELECT COUNT(*) FROM users WHERE user_email = 'nl@r14d.test'") === 0, '2a: level 2 cannot create a portal login for an existing contact');
dsF_ok(str_contains(json_encode($r['flashes'] ?? []), 'portal login'), '2b: and is told');
// 2c: add_contact at level 2: contact yes, login no
$r = $run($base + ['add_contact' => 1, 'client_id' => 1, 'name' => 'Fresh', 'email' => 'fresh@r14d.test', 'auth_method' => 'local', 'contact_password' => 'Known-Pass-3!'], 2);
dsF_ok((int) $val("SELECT COUNT(*) FROM contacts WHERE contact_email = 'fresh@r14d.test'") === 1 && (int) $val("SELECT COUNT(*) FROM users WHERE user_email = 'fresh@r14d.test'") === 0, '2c: add_contact at level 2 creates the contact but no login');
// ---- 3: level 3 does all of it, audited
$r = $run($base + ['edit_contact' => 1, 'contact_id' => 70, 'email' => 'pat2@r14d.test', 'auth_method' => 'azure'], 3);
dsF_ok((string) $val("SELECT user_email FROM users WHERE user_id = 20") === 'pat2@r14d.test' && (string) $val("SELECT user_auth_method FROM users WHERE user_id = 20") === 'azure', '3a: level 3 changes the login e-mail and sign-in method');
dsF_ok(str_contains(json_encode($r['logs'] ?? []), 'changed the portal login') && str_contains(json_encode($r['logs'] ?? []), 'e-mail and sign-in method'), '3b: audited (' . substr(json_encode($r['logs'] ?? []), 0, 220) . ')');
$r = $run($base + ['edit_contact' => 1, 'contact_id' => 71, 'name' => 'Nologin', 'email' => 'nl@r14d.test', 'auth_method' => 'local'], 3);
dsF_ok((int) $val("SELECT contact_user_id FROM contacts WHERE contact_id = 71") > 0 && str_contains(json_encode($r['logs'] ?? []), 'created the portal login'), '3c: level 3 creates a login and it is audited');
dsF_done();
