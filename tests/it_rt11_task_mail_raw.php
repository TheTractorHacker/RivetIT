<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT11 lane A: the approval e-mail (agent/post/task.php add_ticket_task_approver) is built from RAW values and escaped per sink: no backslash-quote in the subject, in the
 * approve / View ticket links, in the sender or recipient names; HTML text is escaped in the body. Test names: O'Neil. Scratch DB; the handler runs in a child process. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs', 'projects', 'companies'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r11t.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO companies SET company_id = 1, company_name = \"O'Neil & Sons\"");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = 'smtp.example.test', config_smtp_provider = '' WHERE company_id = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = \"Pat O'Neil\", contact_email = \"pat.o'neil@r11t.test\", contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 102, contact_name = \"Tec O'Neil\", contact_email = 'tech@r11t.test', contact_client_id = 1, contact_technical = 1");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = 7, ticket_subject = \"O'Neil's <printer>\", ticket_details = 'd', ticket_status = 1, ticket_url_key = 'guestkey1'");
$db->query("INSERT INTO tasks SET task_id = 1, task_name = \"Fix O'Neil's <b>laptop</b>\", task_ticket_id = 1");
$run = fn(array $post) => rtB_run('agent/post/task.php', [], $post, 1, true, ['tests/support/rt11_stub_task_mail.php']);
$r = $run(['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => 1, 'approval_scope' => 'client', 'approval_type' => 'any', 'recipients_confirm' => 1]);
$m = $r['mails'][0] ?? null;
dsF_ok($m !== null && ($r['outcome'] ?? '') === 'redirect', '1a: the approval mail is queued for the ticket contact (' . ($r['outcome'] ?? '?') . ', ' . count($r['mails'] ?? []) . ' mail)');
$all = json_encode($m);
dsF_ok($m !== null && !str_contains($m['subject'], "\\") && str_contains($m['subject'], "O'Neil's <printer>"), "1b: the subject is plain text with the apostrophe, no backslash-quote (" . ($m['subject'] ?? '') . ')');
dsF_ok($m !== null && !str_contains($m['body'], "\\'") && !str_contains($m['body'], '\\"'), '1c: no backslash-quote anywhere in the body');
dsF_ok($m !== null && preg_match('~<a href="https://[^"\\\\]+/guest/guest_approve_ticket_task\.php\?task_approval_id=\d+&url_key=[0-9a-f]{32}">here</a>~', $m['body']) === 1, '1d: the approve link is a clean URL in a double-quoted href');
dsF_ok($m !== null && str_contains($m['body'], 'guest_view_ticket.php?ticket_id=1&url_key=guestkey1">View ticket</a>'), '1e: the View ticket link is clean');
dsF_ok($m !== null && str_contains($m['body'], "Subject: O&#039;Neil&#039;s &lt;printer&gt;") && str_contains($m['body'], 'Task name: Fix O&#039;Neil&#039;s &lt;b&gt;laptop&lt;/b&gt;'), '1f: HTML text in the body is escaped for HTML (not for SQL)');
dsF_ok($m !== null && $m['from_name'] === "O'Neil Support" && $m['from'] === "o'neil.support@example.test" && $m['recipient'] === "pat.o'neil@r11t.test" && $m['recipient_name'] === "Pat O'Neil", '1g: sender and recipient name / address are raw (' . ($m['from_name'] ?? '') . ' / ' . ($m['recipient_name'] ?? '') . ')');
dsF_ok($m !== null && str_contains($m['body'], 'O&#039;Neil &amp; Sons - Support'), '1h: the company name in the signature is escaped for HTML only');
// technical approval: the flagged contact
$db->query("INSERT INTO tasks SET task_id = 2, task_name = 'second', task_ticket_id = 1");
$r2 = $run(['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => 2, 'approval_scope' => 'client', 'approval_type' => 'technical', 'recipients_confirm' => 1]);
$m2 = $r2['mails'][0] ?? null;
dsF_ok($m2 !== null && $m2['recipient_name'] === "Tec O'Neil" && $m2['recipient'] === 'tech@r11t.test' && !str_contains(json_encode($m2), "\\\\'"), '2: the technical contact\'s name reaches the mail raw');
// host '' + provider (OAuth mail) counts as mail on: the approval is accepted and mailed
$db->query("UPDATE settings SET config_smtp_host = '', config_smtp_provider = 'microsoft_oauth' WHERE company_id = 1");
$db->query("INSERT INTO tasks SET task_id = 3, task_name = 'third', task_ticket_id = 1");
$r3 = $run(['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => 3, 'approval_scope' => 'client', 'approval_type' => 'any', 'recipients_confirm' => 1]);
dsF_ok(count($r3['mails'] ?? []) === 1, '3: host empty + provider microsoft_oauth: the approval is accepted and mailed (OAuth-provider mail counts)');
// no mail, no portal login: refused (the no-mail portal rule)
$db->query("UPDATE settings SET config_smtp_host = '', config_smtp_provider = '' WHERE company_id = 1");
$db->query("INSERT INTO tasks SET task_id = 4, task_name = 'fourth', task_ticket_id = 1");
$r4 = $run(['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => 4, 'approval_scope' => 'client', 'approval_type' => 'any', 'recipients_confirm' => 1]);
dsF_ok((int) $db->query("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 4")->fetch_row()[0] === 0 && str_contains(json_encode($r4['flashes'] ?? []), 'Nobody can receive'), '4: mail off and the contact has no portal login: the approval is refused ("Nobody can receive")');
// ---- 5: the same class elsewhere (static): the security e-mails of login.php undo the SQL escape of the subject, body and sender name; the bulk priority reply names the old priority;
// cron/mail_queue.php sends for a host-only (provider NULL) install
$lg = (string) file_get_contents(dirname(__DIR__) . '/login.php');
dsF_ok(substr_count($lg, "mailTemplateUndoSqlEscape((string) \$config_mail_from_name)") === 3 && substr_count($lg, "'subject'        => mailTemplateUndoSqlEscape(") >= 3 && substr_count($lg, "'body'           => mailTemplateUndoSqlEscape(") >= 3, '5a: login.php: the three security mails (new login, recovery code, failed 2FA) hand over raw subject, body and sender name');
$tk = (string) file_get_contents(dirname(__DIR__) . '/agent/post/ticket.php');
dsF_ok(str_contains($tk, 'updated the priority from $original_ticket_priority to $priority\', ticket_reply_type'), '5b: the bulk priority reply names the old priority (it said "from  to")');
$cr = (string) file_get_contents(dirname(__DIR__) . '/cron/mail_queue.php');
dsF_ok(str_contains($cr, 'if (empty($config_smtp_provider) && empty($config_smtp_host)) {'), '5c: cron/mail_queue.php skips only when host AND provider are empty (a host-only install sends as standard SMTP; mailConfigured() counts it as on)');
foreach (['tasks', 'tickets', 'task_approvals', 'users', 'contacts', 'clients', 'logs', 'companies'] as $t) { $db->query("DELETE FROM `$t`"); }
dsF_done();
