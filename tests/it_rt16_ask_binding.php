<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT16 lane D: agent/post/task.php add_ticket_task_approver records WHO a client approval was asked of (DB 2.6.239: task_approval_recipients + approval_recipient_bound), each MAILED
 * recipient gets its OWN link key (not the shared approval_url_key), a level-2 technician cannot ask a client approval at all, and asking again drops the superseded row's
 * recipients. REAL handler (child process), scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'task_approval_recipients', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs', 'projects', 'companies'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r16.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO users SET user_id = 40, user_name = 'Portal Primary', user_email = 'prim@r16.test', user_type = 2, user_status = 1");
$db->query("INSERT INTO companies SET company_id = 1, company_name = 'Co'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.239' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = 'smtp.example.test', config_smtp_provider = '', config_client_portal_enable = 1 WHERE company_id = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'Pat', contact_email = 'pat@r16.test', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 102, contact_name = 'Tech', contact_email = 'tech@r16.test', contact_client_id = 1, contact_technical = 1");
$db->query("INSERT INTO contacts SET contact_id = 103, contact_name = 'Prim', contact_email = 'prim@r16.test', contact_client_id = 1, contact_primary = 1, contact_user_id = 40");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = 7, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'guestkey1'");
$db->query("INSERT INTO tasks SET task_id = 1, task_name = 'Reboot the print server', task_ticket_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$ask = fn(string $type, int $level) => (function () use ($type, $level) { putenv("RT12_LEVEL=$level"); $r = rtB_run('agent/post/task.php', [], ['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => 1, 'approval_scope' => 'client', 'recipients_confirm' => 1, 'approval_type' => $type], 1, true, ['tests/support/rt14_stub_task.php']); putenv('RT12_LEVEL'); return $r; })();

$r = $ask('any', 2);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals") === 0, '1: a level-2 technician cannot ask a client approval (no row) even when nothing is pending');

$r = $ask('any', 3);
$aid = (int) $val("SELECT approval_id FROM task_approvals WHERE approval_task_id = 1");
dsF_ok($aid > 0 && (int) $val("SELECT approval_recipient_bound FROM task_approvals WHERE approval_id = $aid") === 1, '2: a level-3 ask is saved and marked bound');
$rows = $db->query("SELECT recipient_contact_id, recipient_email, recipient_primary, recipient_technical, recipient_key FROM task_approval_recipients WHERE recipient_approval_id = $aid ORDER BY recipient_contact_id")->fetch_all(MYSQLI_ASSOC);
$ids = array_map(fn($x) => (int) $x['recipient_contact_id'], $rows);
dsF_ok($ids === [101, 103], "3: 'any': recipients are the ticket contact + the primary / technical contacts with a portal login (a technical contact with no login cannot answer anywhere) (" . implode(',', $ids) . ')');
dsF_ok($rows[0]['recipient_email'] === 'pat@r16.test' && strlen((string) $rows[0]['recipient_key']) >= 20 && $rows[1]['recipient_key'] === null, '4: the e-mail is recorded as it was; only the MAILED recipient (the ticket contact) has a link key');
$shared = (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = $aid");
$mails = $r['mails'] ?? [];
$body = json_encode($mails);
dsF_ok(count($mails) === 1 && str_contains($body, (string) $rows[0]['recipient_key']) && !str_contains($body, $shared), '5: the mail carries the recipient\'s OWN key, not the shared approval_url_key (' . count($mails) . ' mail)');

// technical: flagged contact 102 is mailed (own key); the portal side adds the primary 103
$db->query("DELETE FROM task_approvals"); $db->query("DELETE FROM task_approval_recipients");
$r = $ask('technical', 3);
$aid2 = (int) $val("SELECT approval_id FROM task_approvals WHERE approval_task_id = 1");
$keys = $db->query("SELECT recipient_contact_id, recipient_key IS NOT NULL FROM task_approval_recipients WHERE recipient_approval_id = $aid2 ORDER BY recipient_contact_id")->fetch_all();
dsF_ok(json_encode($keys) === '[["102","1"],["103","0"]]', '6: technical: the flagged contact (mailed, key) and the primary portal login (no key): ' . json_encode($keys));

// ask again by level 3: the superseded row and ITS recipients are gone
$r = $ask('technical', 3);
$aid3 = (int) $val("SELECT approval_id FROM task_approvals WHERE approval_task_id = 1");
dsF_ok($aid3 !== $aid2 && (int) $val("SELECT COUNT(*) FROM task_approval_recipients WHERE recipient_approval_id = $aid2") === 0 && (int) $val("SELECT COUNT(*) FROM task_approval_recipients WHERE recipient_approval_id = $aid3") === 2, '7: asking again supersedes: the old approval\'s recipients are removed, the new one has its own');
dsF_done();
