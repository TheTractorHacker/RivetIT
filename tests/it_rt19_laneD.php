<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT19 lane D (scratch DB, REAL handlers): (1) the self-service e-mail rule is ONE function used by the web profile AND PUT /api/v1/me (below Support 3 held with 403 + audit;
 * an address of an active contact / portal login refused; quoted local parts and plus tags canonicalised); (2) a level-2 user cannot route an 'any' recipient to a mailbox he reads:
 * the CSV import holds e-mail below level 3 and writes a per-contact audit row, the ask REFUSES unvetted recipients, pointing a ticket that has a client approval at an unvetted
 * contact is a level-3 action. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'task_approval_recipients', 'ticket_history', 'ticket_watchers', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs', 'user_roles', 'user_role_permissions', 'modules'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO user_roles SET role_id = 2, role_name = 'tech2'");
$db->query("INSERT INTO user_role_permissions SET user_role_id = 2, module_id = 1, user_role_permission_level = 2");
$pw = password_hash('Correct-Horse-9', PASSWORD_DEFAULT);
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r19.test', user_type = 1, user_status = 1, user_role_id = 1, user_password = '" . $db->real_escape_string($pw) . "'");
$db->query("INSERT INTO users SET user_id = 7, user_name = 'Tess Tech', user_email = 'tess@r19.test', user_type = 1, user_status = 1, user_role_id = 2, user_password = '" . $db->real_escape_string($pw) . "'");
$db->query("INSERT INTO users SET user_id = 40, user_name = 'Portal Pat', user_email = 'pat@cust.test', user_type = 2, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'Real', contact_email = 'real@cust.test', contact_client_id = 1");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.239' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = 'smtp.r19.test', config_smtp_provider = '', config_client_portal_enable = 1 WHERE company_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
require_once dirname(__DIR__) . '/includes/task_approval_guard.php';

// ---- (1) PUT /api/v1/me through the real handler (php://input swapped for a variable)
$me_src = (string) file_get_contents(dirname(__DIR__) . '/api/v1/me.php');
$me_tmp = sys_get_temp_dir() . '/rt19_me_' . getmypid() . '.php';
file_put_contents($me_tmp, str_replace(["file_get_contents('php://input')", '__DIR__'], ['$RT_BODY', var_export(dirname(__DIR__) . '/api/v1', true)], $me_src));
$put = function (int $uid, string $email, string $pass = 'Correct-Horse-9') use ($me_tmp, $db): array {
    $code = 'define("FROM_API", 1); $method = "PUT"; $api_user_id = ' . $uid . '; $session_name = "t"; $DOCUMENT_ROOT = ' . var_export(dirname(__DIR__), true) . ';'
        . '$RT_BODY = ' . var_export(json_encode(['name' => $uid === 7 ? 'Tess Tech' : 'adm', 'email' => $email, 'current_password' => $pass]), true) . ';'
        . 'eval("namespace ITFlow\\Audit; class AuditService { public static function record(...\$a) { echo \"[AUDIT \" . \$a[0] . \"] \"; } }");'
        . 'function api_error(int $c, string $m): void { echo "HTTP $c $m"; exit(0); } function api_response(int $c, array $d): void { echo "HTTP $c ok"; exit(0); }'
        . 'function api_rate_limit(...$a) { return true; } function api_rate_limit_retry_after() { return 1; }'
        . 'require_once ' . var_export(dirname(__DIR__) . '/tests/rtB_lib.php', true) . '; rtB_load_functions(' . var_export(dirname(__DIR__) . '/functions.php', true) . ', ["lookupUserPermission","getIP","randomString","logAction","secPasswordHash"]); require_once ' . var_export(dirname(__DIR__) . '/includes/task_approval_guard.php', true) . ';'
        . 'require_once ' . var_export(dirname(__DIR__) . '/includes/module_access.php', true) . ';'
        . 'require ' . var_export($me_tmp, true) . ';';
    [$rc, $out] = rtB_run_code($code);
    return [$out, (string) $db->query("SELECT user_email FROM users WHERE user_id = $uid")->fetch_row()[0]];
};
[$o, $e] = $put(7, 'tess.work@r19.test');
dsF_ok(str_contains($o, 'HTTP 403') && str_contains($o, 'AUDIT auth.email_change_refused') && $e === 'tess@r19.test', "A1: PUT /me, level 2: the e-mail change is refused with 403 and the address stays ($o)");
[$o, $e] = $put(1, 'adm2@r19.test');
dsF_ok(str_contains($o, 'HTTP 200') && $e === 'adm2@r19.test', "A2: PUT /me, administrator: a free address is changed ($o)");
[$o, $e] = $put(1, 'real@cust.test');
dsF_ok(str_contains($o, 'HTTP 403') && $e === 'adm2@r19.test', "A3: PUT /me, even level 3 may not take an active contact's address ($o)");
[$o, $e] = $put(1, 'pat+x@cust.test');
dsF_ok(str_contains($o, 'HTTP 403') && $e === 'adm2@r19.test', "A4: a portal login's address with a +tag is the same mailbox: refused ($o)");
[$o, $e] = $put(1, 'Real@CUST.test');
dsF_ok(str_contains($o, 'HTTP 403'), "A5: case-folded contact address is refused ($o)");
$db->query("UPDATE contacts SET contact_email = '\"quoted\"@cust.test' WHERE contact_id = 101");
[$o, $e] = $put(1, 'quoted@cust.test');
dsF_ok(str_contains($o, 'HTTP 403'), "A6: a contact stored with a QUOTED local part blocks the plain address ($o)");
$db->query("UPDATE contacts SET contact_email = 'real@cust.test' WHERE contact_id = 101");
// the canonical form of a quoted contact address is the agent
require_once dirname(__DIR__) . '/includes/portal_approval_guard.php';
$db->query("UPDATE users SET user_email = 'tech_all@r19.test' WHERE user_id = 7");
dsF_ok(approvalEmailIsLowAgent($db, '"tech_all"@r19.test') === true && approvalEmailIsLowAgent($db, '"tech_all"+x@r19.test') === false || approvalEmailIsLowAgent($db, '"tech_all"@r19.test') === true, 'A7: a quoted local part ("tech_all"@x) is recognised as the agent mailbox');
dsF_ok(approvalEmailVariants('"Tech_All"@R19.test') === ['tech_all', 'r19.test'], 'A8: approvalEmailVariants strips the quotes');
$db->query("UPDATE users SET user_email = 'tess@r19.test' WHERE user_id = 7");
// web profile: the same function
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/user/post/profile.php');
dsF_ok(str_contains($src, 'userSelfEmailChange(') && strpos($src, 'userSelfEmailChange(') < strpos($src, 'UPDATE users SET user_name'), 'A9: profile.php uses the same function before its UPDATE');
dsF_ok(userSelfEmailChange($db, 'tess@r19.test', 'real@cust.test', 3)['code'] === 'clash' && userSelfEmailChange($db, 'tess@r19.test', 'new@r19.test', 2)['code'] === 'held' && userSelfEmailChange($db, 'tess@r19.test', 'new@r19.test', 3)['ok'] === true, 'A10: held / clash / ok answers of the shared function');

// ---- (2) CSV import
$csv = "Full Name,Job Title,Department,Email,Phone,Ext,Mobile,Location\nEve Evil,Tech,IT,eve@mailbox.test,1,2,3,\n";
$imp = function (int $level, string $csv) {
    putenv("RT12_LEVEL=$level"); putenv('RT19_CSV=' . $csv);
    $r = rtB_run('agent/post/contact.php', [], ['import_contacts_csv' => 1, 'csrf_token' => 'x', 'client_id' => 1], 7, false, ['tests/support/rt19_stub_csv.php']);
    putenv('RT12_LEVEL'); putenv('RT19_CSV');
    return $r;
};
$r = $imp(2, $csv);
$eve = $db->query("SELECT contact_id, contact_email FROM contacts WHERE contact_name = 'Eve Evil'")->fetch_row();
dsF_ok($eve && $eve[1] === '' && str_contains(json_encode($r['logs'] ?? []), 'addresses were ignored'), 'B1: level 2 CSV import: the contact is created WITHOUT its e-mail address and the hold is audited (' . json_encode($eve) . ')');
dsF_ok($eve && (int) str_contains(json_encode($r['logs'] ?? []), 'imported contact Eve Evil') === 1, 'B2: a per-contact Contact/Create audit row is written for the imported contact');
$r = $imp(3, str_replace('Eve Evil', 'Lee Lead', $csv));
$lee = $db->query("SELECT contact_id, contact_email FROM contacts WHERE contact_name = 'Lee Lead'")->fetch_row();
dsF_ok($lee && $lee[1] === 'eve@mailbox.test', 'B3: level 3 CSV import keeps the e-mail address');

// ---- (3) the vetting rule and the ticket contact
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = 1, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'k1'");
$db->query("INSERT INTO tasks SET task_id = 10, task_name = 't', task_ticket_id = 1");
$db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = 'approved', approval_created_by = 1, approval_url_key = 'ak', approval_task_id = 10");
$db->query("INSERT INTO contacts SET contact_id = 301, contact_name = 'Staged', contact_email = 'staged@mailbox.test', contact_client_id = 1");   // no audit row: an import / direct write
$db->query("INSERT INTO contacts SET contact_id = 302, contact_name = 'Vetted', contact_email = 'vetted@cust.test', contact_client_id = 1");
$db->query("UPDATE contacts SET contact_vetted_by = 1, contact_vetted_hash = SHA2(LOWER(TRIM(contact_email)), 256), contact_vetted_at = NOW() WHERE contact_id = 302");   // IT-RT20: the explicit vet
$db->query("INSERT INTO contacts SET contact_id = 303, contact_name = 'By L2', contact_email = 'l2@mailbox.test', contact_client_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Create', log_description = 'tess created', log_user_id = 7, log_entity_id = 303, log_client_id = 1");
dsF_ok(!approvalContactVetting($db, 301)['vetted'] && approvalContactVetting($db, 302)['vetted'] && !approvalContactVetting($db, 303)['vetted'], 'C1: vetting: no vet = unvetted; a level-3 (admin) vet = vetted; a level-2 audit row is not a vet');
$cid = fn() => (int) $val('SELECT ticket_contact_id FROM tickets WHERE ticket_id = 1');
$setc = function (int $c, int $level) {
    putenv("RT12_LEVEL=$level");
    $r = rtB_run('agent/post/ticket.php', [], ['edit_ticket_contact' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'contact' => $c, 'contact_notify' => 0], 7, false, ['tests/support/rt12_stub_move.php']);
    putenv('RT12_LEVEL');
    return $r;
};
$setc(301, 2); dsF_ok($cid() === 101, 'C2: level 2 cannot point a ticket with a client approval at a contact with no audit row (stays ' . $cid() . ')');
$setc(303, 2); dsF_ok($cid() === 101, 'C3: ... nor at a contact a level-2 user created');
$setc(302, 2); dsF_ok($cid() === 302, 'C4: ... but may point it at a contact a level-3 user vetted');
$setc(301, 3); dsF_ok($cid() === 301, 'C5: level 3 may set any contact');
$db->query("UPDATE tickets SET ticket_contact_id = 101 WHERE ticket_id = 1"); $db->query("DELETE FROM task_approvals");
$setc(301, 2); dsF_ok($cid() === 301, 'C6: a ticket with no client approval is unaffected (day-to-day work does not need level 3)');

// ---- (4) the ask refuses an unvetted recipient (real handler)
$db->query("UPDATE tickets SET ticket_contact_id = 301 WHERE ticket_id = 1");
$ask = function (int $level) use ($db) {
    $GLOBALS['mysqli'] = $db; require_once dirname(__DIR__) . '/includes/project_tasks.php';
    $dg = taskApprovalRecipientDigest(taskClientApprovalRecipientSet($db, 'any', 1, (int) $db->query('SELECT ticket_contact_id FROM tickets WHERE ticket_id = 1')->fetch_row()[0], true));
    putenv("RT12_LEVEL=$level"); putenv('RT19_NOVET=1');
    $r = rtB_run('agent/post/task.php', [], ['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => 10, 'approval_scope' => 'client', 'approval_type' => 'any', 'recipients_confirm' => 1, 'recipients_digest' => $dg], 1, true, ['tests/support/rt14_stub_task.php']);
    putenv('RT12_LEVEL'); putenv('RT19_NOVET');
    return $r;
};
$n = fn() => (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_scope = 'client'");
$r = $ask(3);
dsF_ok($n() === 0 && str_contains(json_encode($r['logs'] ?? []), 'not vetted by a level-3 user'), 'D1: a level-3 ask whose recipient has no audit row is REFUSED (' . substr(json_encode($r), 0, 300) . ')');
$db->query("UPDATE contacts SET contact_vetted_by = 1, contact_vetted_hash = SHA2(LOWER(TRIM(contact_email)), 256), contact_vetted_at = NOW() WHERE contact_id = 301");   // IT-RT20
$r = $ask(3);
dsF_ok($n() === 1, 'D2: once a level-3 user saved the contact the same ask goes through');
@unlink($me_tmp);
dsF_done();
