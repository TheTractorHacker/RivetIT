<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT17 lane D, REAL handlers (child processes, scratch DB): the sign-off closure.
 *  (1) WITHDRAW-ON-CLOSE: closing a ticket withdraws its pending CLIENT approvals (row + recipient rows deleted, one audit row each) in the close handlers of agent/post/ticket.php
 *      (close_ticket, resolve_ticket, quick_status_ticket, bulk_resolve_tickets, edit_ticket_status), ticketSyncClosingStatus() (functions.php) and, as the backstop for closers this
 *      lane does not own, approvalGatePending() itself; reopening does not bring them back; approvals on OTHER tickets and INTERNAL approvals are untouched.
 *  (2) FLAGGED CONTACTS ARE ALWAYS LEVEL 3 (nothing pending needed): e-mail change, primary / technical / billing flags (edit_contact, add_contact, bulk_edit_contact_role), moving a
 *      flagged or portal-login contact (move_contact_department); level 2 keeps name / phone / title and adding UNFLAGGED contacts; the LOWER of module_client / module_support governs.
 *  (3) edit_contact: the select's "No Access" (auth_method posted as '') revokes the portal sign-in and ends the API tokens; a form WITHOUT the field (portal switched off) changes nothing;
 *      a level-2 user posting '' is held.
 *  (4) the ask: a client approval is confirmed by the asker (recipients_confirm), a stale list (recipients_digest) is refused, the confirmed list with who last changed each contact is in
 *      the audit row, and a closed ticket is refused. */
require __DIR__ . '/rtB_lib.php';
require_once dirname(__DIR__) . '/includes/task_approval_guard.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'task_approval_recipients', 'ticket_history', 'ticket_replies', 'ticket_statuses', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs', 'ticket_outtake_forms', 'ticket_worksheets'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO ticket_statuses (ticket_status_id, ticket_status_name, ticket_status_color, ticket_status_active) VALUES (1, 'New', '#000', 1), (4, 'Resolved', '#000', 1), (5, 'Closed', '#000', 1)");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.239' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = 'smtp.r17d.test', config_smtp_provider = '', config_client_portal_enable = 1 WHERE company_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$flash = fn(array $r) => json_encode($r['flashes'] ?? []);
$logs = fn(array $r) => json_encode($r['logs'] ?? []);
$seed = function () use ($db): void {
    foreach (['tasks', 'tickets', 'task_approvals', 'task_approval_recipients', 'contacts', 'logs', 'users'] as $t) { $db->query("DELETE FROM `$t`"); }
    $db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r17d.test', user_type = 1, user_status = 1");
    $db->query("INSERT INTO users SET user_id = 40, user_name = 'Portal Pat', user_email = 'pat@r17d.test', user_type = 2, user_status = 1, user_auth_method = 'local'");
    $db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'Ticket Contact', contact_email = 'tc@r17d.test', contact_client_id = 1");
    $db->query("INSERT INTO contacts SET contact_id = 102, contact_name = 'Other A', contact_email = 'oa@r17d.test', contact_client_id = 1");
    $db->query("INSERT INTO contacts SET contact_id = 103, contact_name = 'Login A', contact_email = 'pat@r17d.test', contact_client_id = 1, contact_user_id = 40");
    $db->query("INSERT INTO contacts SET contact_id = 105, contact_name = 'Flagged T', contact_email = 'ft@r17d.test', contact_client_id = 1, contact_technical = 1");
    $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B' ON DUPLICATE KEY UPDATE client_name = 'Dept B'");
    $db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = 1, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'gk1'");
    $db->query("INSERT INTO tickets SET ticket_id = 2, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = 2, ticket_subject = 'S2', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'gk2'");
    $db->query("INSERT INTO tasks SET task_id = 10, task_name = 'Reboot', task_ticket_id = 1, task_completed_at = NOW()");
    $db->query("INSERT INTO tasks SET task_id = 20, task_name = 'Other ticket task', task_ticket_id = 2, task_completed_at = NOW()");
    $db->query("INSERT INTO task_approvals SET approval_id = 501, approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'ak1', approval_task_id = 10, approval_recipient_bound = 1");
    $db->query("INSERT INTO task_approval_recipients SET recipient_approval_id = 501, recipient_contact_id = 101, recipient_email = 'tc@r17d.test', recipient_key = 'rkA'");
    $db->query("INSERT INTO task_approvals SET approval_id = 502, approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'ak2', approval_task_id = 20");
    $db->query("INSERT INTO task_approvals SET approval_id = 503, approval_scope = 'internal', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'ak3', approval_task_id = 10");
};
$T = 'agent/post/ticket.php';
$close = function (array $get, array $post, string $handler = 'agent/post/ticket.php') {
    putenv('RT12_LEVEL=3');
    $r = rtB_run($handler, $get, $post, 1, true, ['tests/support/rt17_stub_close.php']);
    putenv('RT12_LEVEL');
    return $r;
};
$left = fn() => (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = 501 AND approval_status = 'pending'");   // IT-RT18: withdrawn rows are kept as declined, so "left" counts PENDING ones
$kept = fn() => (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = 501 AND approval_status = 'declined' AND approval_approved_by = 'withdrawn: ticket closed'");
$recs = fn() => (int) $val("SELECT COUNT(*) FROM task_approval_recipients WHERE recipient_approval_id = 501");

echo "-- (1) withdraw-on-close: every close handler\n";
$cases = [
    'close_ticket' => [['close_ticket' => 1, 'csrf_token' => 'x'], []],
    'resolve_ticket' => [['resolve_ticket' => 1, 'csrf_token' => 'x'], []],
    'quick_status_ticket (Closed)' => [[], ['quick_status_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'ticket_status_id' => 5]],
    'edit_ticket_status (Closed)' => [[], ['edit_ticket_status' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'ticket_status_id' => 5, 'client_id' => 1]],
];
foreach ($cases as $name => [$get, $post]) {
    $seed();
    $before = $left();
    $r = $close($get, $post);
    $closed = $val("SELECT ticket_closed_at FROM tickets WHERE ticket_id = 1") !== null;
    dsF_ok($before === 1 && $closed && $left() === 0 && $recs() === 0, "W1 $name: the ticket is closed and its pending client approval AND recipient rows are gone (closed " . ($closed ? 'yes' : 'NO') . ', outcome ' . ($r['outcome'] ?? '?') . ')');
    dsF_ok($kept() === 1 && $val("SELECT COUNT(*) FROM tasks WHERE task_id = 10 AND " . TASK_APPROVAL_BLOCK_SQL) === '1', "W4 $name: IT-RT18 the approval row is KEPT (declined + withdrawn marker) and still blocks completing the task");
    dsF_ok(str_contains($logs($r), 'withdrawn: ticket #1 is closed'), "W2 $name: one audit row names the approval and the ticket");
    dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id IN (502, 503)") === 2, "W3 $name: the approval of ANOTHER ticket and the INTERNAL approval are untouched");
}
$seed();
$r = $close([], ['bulk_resolve_tickets' => 1, 'csrf_token' => 'x', 'ticket_ids' => [1], 'bulk_details' => 'done', 'time' => '', 'ticket_reply_type' => 'Internal']);
dsF_ok($val("SELECT ticket_closed_at FROM tickets WHERE ticket_id = 1") !== null && $left() === 0 && $recs() === 0, 'W1 bulk_resolve_tickets: closed, approval and recipient rows gone (outcome ' . ($r['outcome'] ?? '?') . ')');

echo "-- (1b) the backstop: a closer this lane does not own (API / portal / cron / automation) only stamps ticket_closed_at\n";
$seed();
$db->query("UPDATE tickets SET ticket_closed_at = NOW(), ticket_status = 5 WHERE ticket_id = 1");
require_once dirname(__DIR__) . '/includes/task_approval_guard.php';
function lookupUserPermission($m) { return (int) getenv('RT17_LEVEL'); }
function logAction(...$a) { $GLOBALS['rt17logs'][] = $a; }
putenv('RT17_LEVEL=2');
dsF_ok($left() === 1, 'B0: precondition: nothing has withdrawn it yet (a foreign closer set ticket_closed_at only)');
$locked = approvalGateLockedFor($db, ['client' => 1], 'module_support');
dsF_ok($left() === 0 && $recs() === 0, 'B1: the gate check withdraws the closed ticket\'s approval before it answers (so close, re-address, reopen, answer is not a way round)');
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = 502") === 1 && $locked === true, 'B2: the OTHER ticket\'s pending approval still holds the department gate for level 2 (' . var_export($locked, true) . ')');
$db->query("UPDATE tickets SET ticket_closed_at = NULL, ticket_status = 1 WHERE ticket_id = 1");
dsF_ok($left() === 0, 'B3: reopening does not resurrect it');

echo "-- (1c) ticketSyncClosingStatus (functions.php): a status change into a 'Counts as closed' status\n";
$seed();
$tok = token_get_all((string) file_get_contents(dirname(__DIR__) . '/functions.php'));
foreach (['ticketSyncClosingStatus', 'ticketClosingStatusIds', 'ticketReopenSql', 'ticketResolutionColumnExists', 'ticketStatusClosesColumnExists'] as $want) {
    foreach ($tok as $i => $t) {
        if (!is_array($t) || $t[0] !== T_FUNCTION) { continue; }
        $j = $i + 1; while (is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) { $j++; }
        if (!is_array($tok[$j]) || $tok[$j][1] !== $want || function_exists($want)) { continue; }
        $code = ''; $d = 0; $started = false;
        for ($k = $i, $N = count($tok); $k < $N; $k++) {
            $x = $tok[$k]; $txt = is_array($x) ? $x[1] : $x; $code .= $txt;
            if ($txt === '{' || (is_array($x) && in_array($x[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $d++; $started = true; }
            elseif ($txt === '}') { $d--; if ($started && $d === 0) { break; } }
        }
        eval($code);
    }
}
if (function_exists('ticketSyncClosingStatus')) {
    $db->query("UPDATE ticket_statuses SET ticket_status_name = 'Parked', ticket_status_closes_ticket = 1 WHERE ticket_status_id = 4");
    $had = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_statuses' AND COLUMN_NAME = 'ticket_status_closes_ticket'")->fetch_row()[0];
    if ($had) {
        $GLOBALS['mysqli'] = $db;
        $res = ticketSyncClosingStatus($db, 1, 1, 4, 1);
        dsF_ok($res === true && $left() === 0 && $recs() === 0, 'S1: ticketSyncClosingStatus into a closing status withdraws the ticket\'s client approval (' . var_export($res, true) . ')');
    } else {
        echo "SKIP  S1: this schema has no ticket_statuses.ticket_status_closes_ticket column\n";
    }
} else { echo "FAIL  S1: ticketSyncClosingStatus could not be loaded\n"; dsF_ok(false, 'S1 load'); }

echo "-- (2) flagged contacts are level 3 ALWAYS (nothing pending)\n";
$contact = function (array $post, int $client, int $support, array $get = []) {
    putenv("RT16_CLIENT=$client"); putenv("RT16_SUPPORT=$support"); putenv('RT13_EMAIL=tester@r17d.test');
    $r = rtB_run('agent/post/contact.php', $get, $post, 1, true, ['tests/support/rt17_stub_contact.php']);
    putenv('RT16_CLIENT'); putenv('RT16_SUPPORT'); putenv('RT13_EMAIL');
    return $r;
};
$base = ['csrf_token' => 'x', 'name' => 'X', 'title' => 'new title', 'department' => '', 'phone_country_code' => '', 'phone' => '', 'extension' => '', 'mobile_country_code' => '', 'mobile' => '', 'notes' => '', 'pin' => ''];
$seed(); $db->query("DELETE FROM task_approvals");
$r = $contact($base + ['edit_contact' => 1, 'contact_id' => 102, 'name' => 'Other A', 'email' => 'private@evil.test', 'contact_technical' => 1], 2, 2);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102") === 'oa@r17d.test' && (int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 102") === 0 && (string) $val("SELECT contact_title FROM contacts WHERE contact_id = 102") === 'new title', 'C1: level 2, NOTHING pending: e-mail and technical flag held, the title still saves');
dsF_ok(str_contains($flash($r), 'ignored') && str_contains($logs($r), 'level 3 changes who signs off'), 'C2: ... flashed once and audited');
$r = $contact($base + ['edit_contact' => 1, 'contact_id' => 102, 'name' => 'Other A', 'email' => 'oa@r17d.test', 'contact_primary' => 1, 'contact_billing' => 1], 2, 2);
dsF_ok((int) $val("SELECT contact_primary + contact_billing FROM contacts WHERE contact_id = 102") === 0, 'C3: primary / billing held too');
$r = $contact($base + ['edit_contact' => 1, 'contact_id' => 102, 'name' => 'Other A', 'email' => 'oa@r17d.test'], 2, 2);
dsF_ok(!str_contains($flash($r), 'ignored'), 'C4: a save that changes neither e-mail nor roles is not "held" (name / phone / title edits stay level 2)');
$r = $contact($base + ['edit_contact' => 1, 'contact_id' => 102, 'name' => 'Other A', 'email' => 'private@evil.test'], 3, 2);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102") === 'oa@r17d.test', 'C5: Client 3 / Support 2: the LOWER of the two governs: held');
$r = $contact($base + ['edit_contact' => 1, 'contact_id' => 102, 'name' => 'Other A', 'email' => 'new@r17d.test', 'contact_technical' => 1], 3, 3);
dsF_ok((string) $val("SELECT contact_email FROM contacts WHERE contact_id = 102") === 'new@r17d.test' && (int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 102") === 1, 'C6: level 3 may');
$r = $contact(['name' => 'Fresh Flagged'] + $base + ['add_contact' => 1, 'client_id' => 1, 'email' => 'ff@r17d.test', 'contact_technical' => 1, 'contact_billing' => 1], 2, 2);
dsF_ok((int) $val("SELECT COUNT(*) FROM contacts WHERE contact_name = 'Fresh Flagged' AND contact_technical = 0 AND contact_billing = 0 AND contact_email = 'ff@r17d.test'") === 1 && str_contains($flash($r), 'ignored'), 'C7: add_contact WITH a role at level 2: created WITHOUT the role (the e-mail of an unflagged contact stays), and told');
$r = $contact(['name' => 'Fresh Plain'] + $base + ['add_contact' => 1, 'client_id' => 1, 'email' => 'fp@r17d.test'], 2, 2);
dsF_ok((int) $val("SELECT COUNT(*) FROM contacts WHERE contact_name = 'Fresh Plain' AND contact_email = 'fp@r17d.test'") === 1 && !str_contains($flash($r), 'ignored'), 'C8: level 2 still adds an UNFLAGGED contact');
$r = $contact(['name' => 'Fresh L3'] + $base + ['add_contact' => 1, 'client_id' => 1, 'email' => 'f3@r17d.test', 'contact_technical' => 1], 3, 3);
dsF_ok((int) $val("SELECT COUNT(*) FROM contacts WHERE contact_name = 'Fresh L3' AND contact_technical = 1") === 1, 'C9: level 3 adds a flagged contact');
$r = $contact(['bulk_edit_contact_role' => 1, 'csrf_token' => 'x', 'bulk_contact_important' => 0, 'bulk_contact_billing' => 1, 'bulk_contact_technical' => 1, 'contact_ids' => [101]], 2, 2);
dsF_ok((int) $val("SELECT contact_technical FROM contacts WHERE contact_id = 101") === 0, 'C10: bulk_edit_contact_role at level 2 changes nothing');
// moving
$r = $contact(['move_contact_department' => 1, 'csrf_token' => 'x', 'contact_id' => 105, 'new_client_id' => 2], 2, 2);
dsF_ok((int) $val("SELECT contact_client_id FROM contacts WHERE contact_id = 105") === 1 && str_contains($logs($r), 'tried to move'), 'M1: level 2 cannot move a FLAGGED (technical) contact to another department (nothing pending), audited');
$r = $contact(['move_contact_department' => 1, 'csrf_token' => 'x', 'contact_id' => 103, 'new_client_id' => 2], 2, 2);
dsF_ok((int) $val("SELECT contact_client_id FROM contacts WHERE contact_id = 103") === 1, 'M2: ... nor a contact with a portal login');
$r = $contact(['move_contact_department' => 1, 'csrf_token' => 'x', 'contact_id' => 101, 'new_client_id' => 2], 2, 2);
dsF_ok((int) $val("SELECT contact_client_id FROM contacts WHERE contact_id = 101") === 2, 'M3: an ordinary contact (no flag, no login) still moves at level 2');
$r = $contact(['move_contact_department' => 1, 'csrf_token' => 'x', 'contact_id' => 105, 'new_client_id' => 2], 3, 3);
dsF_ok((int) $val("SELECT contact_client_id FROM contacts WHERE contact_id = 105") === 2, 'M4: level 3 moves the flagged contact');

echo "-- (3) No Access\n";
$seed(); $db->query("DELETE FROM task_approvals");
$edit = $base + ['edit_contact' => 1, 'contact_id' => 103, 'name' => 'Login A', 'email' => 'pat@r17d.test'];
$r = $contact($edit, 3, 3);
dsF_ok((string) $val("SELECT user_auth_method FROM users WHERE user_id = 40") === 'local' && !in_array('revoke:40', $r['extra'] ?? [], true), 'N1: a form WITHOUT the sign-in field (portal switched off) changes nothing and ends no tokens');
$r = $contact($edit + ['auth_method' => 'local'], 3, 3);
dsF_ok((string) $val("SELECT user_auth_method FROM users WHERE user_id = 40") === 'local' && !in_array('revoke:40', $r['extra'] ?? [], true), 'N2: an unchanged method changes nothing');
$r = $contact($edit + ['auth_method' => ''], 2, 2);
dsF_ok((string) $val("SELECT user_auth_method FROM users WHERE user_id = 40") === 'local' && str_contains($flash($r), 'sign-in method'), 'N3: a level-2 user posting "No Access" is held (the method stays), and told');
$r = $contact($edit + ['auth_method' => ''], 3, 3);
dsF_ok((string) $val("SELECT user_auth_method FROM users WHERE user_id = 40") === '' && in_array('revoke:40', $r['extra'] ?? [], true) && str_contains($logs($r), 'sign-in method'), 'N4: a level-3 "No Access" (auth_method posted as \'\') revokes the portal sign-in, ends the API tokens and is audited');

foreach (['oidc', 'odoo'] as $m) {   // IT-RT18: the select only offers local / azure and posts '' for the others
    $db->query("UPDATE users SET user_auth_method = '$m' WHERE user_id = 40");
    $r = $contact($edit + ['auth_method' => ''], 3, 3);
    dsF_ok((string) $val("SELECT user_auth_method FROM users WHERE user_id = 40") === $m && !in_array('revoke:40', $r['extra'] ?? [], true), "N5 $m: a level-3 save of a contact whose login uses $m (form posts '') keeps the method and ends no API tokens");
    $r = $contact($edit + ['auth_method' => $m], 3, 3);
    dsF_ok((string) $val("SELECT user_auth_method FROM users WHERE user_id = 40") === $m && !in_array('revoke:40', $r['extra'] ?? [], true), "N6 $m: the modal's own value (the method itself) is also a no-op");
}
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/modals/contact/contact_edit.php');
dsF_ok(str_contains($src, "Using <?php echo strtoupper(\$auth_method); ?> sign-in (unchanged)"), 'N7: the edit modal renders a non-local/azure method as the selected option');
$db->query("UPDATE users SET user_auth_method = '' WHERE user_id = 40");

require_once dirname(__DIR__) . '/includes/project_tasks.php';
echo "-- (4) the ask: the asker confirms the recipient list\n";
$seed(); $db->query("DELETE FROM task_approvals"); $db->query("DELETE FROM task_approval_recipients");
$db->query("INSERT INTO users SET user_id = 2, user_name = 'Tina Tech', user_email = 'tina@r17d.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Edit', log_description = 'Tina Tech edited contact Ticket Contact', log_user_id = 2, log_entity_id = 101, log_client_id = 1, log_created_at = NOW()");
$digest = function (string $type = 'any') use ($db): string {   // IT-RT18: the digest is required: what the modal would carry
    $GLOBALS['mysqli'] = $db;
    $set = taskClientApprovalRecipientSet($db, $type, 1, 101, true);
    return taskApprovalRecipientDigest($set);
};
$ask = function (array $extra, int $level = 3, int $task = 10) use ($digest) {
    if (!empty($extra['recipients_confirm']) && !array_key_exists('recipients_digest', $extra)) { $extra['recipients_digest'] = $digest(); }
    putenv("RT12_LEVEL=$level"); putenv('RT13_EMAIL=tester@r17d.test');
    $r = rtB_run('agent/post/task.php', [], ['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => $task, 'approval_scope' => 'client', 'approval_type' => 'any'] + $extra, 1, true, ['tests/support/rt14_stub_task.php']);
    putenv('RT12_LEVEL'); putenv('RT13_EMAIL');
    return $r;
};
$n = fn() => (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_scope = 'client'");
$r = $ask([]);
dsF_ok($n() === 0 && str_contains($logs($r), 'did not confirm'), 'Q1: no confirmation: nothing is asked, refused and audited');
$r = $ask(['recipients_confirm' => 1, 'recipients_digest' => 'stale']);
dsF_ok($n() === 0 && str_contains($logs($r), 'changed since it was shown'), 'Q2: a stale / forged recipient digest is refused');
$r = $ask(['recipients_confirm' => 1, 'recipients_digest' => null]);
dsF_ok($n() === 0 && str_contains($logs($r), 'did not confirm'), 'Q2b: IT-RT18 a confirmed ask WITHOUT the digest field is refused (the list-changed check is not optional)');
$r = $ask(['recipients_confirm' => 1]);
dsF_ok($n() === 0 && str_contains($logs($r), 'not vetted by a level-3 user'), 'Q2c: IT-RT19 a recipient last changed by a user below level 3 is REFUSED at the ask (not only flagged)');
$db->query("INSERT INTO user_roles SET role_id = 91, role_name = 'adm19', role_is_admin = 1"); $db->query("UPDATE users SET user_role_id = 91 WHERE user_id = 1");
$db->query("INSERT INTO logs SET log_type = 'Contact', log_action = 'Edit', log_description = 'Adm edited contact Ticket Contact', log_user_id = 1, log_entity_id = 101, log_client_id = 1, log_created_at = NOW()");   // (IT-RT20: plus the explicit vet below) a level-3 (administrator role) user vets it
$r = $ask(['recipients_confirm' => 1]);
dsF_ok($n() === 1 && (int) $val("SELECT approval_recipient_bound FROM task_approvals WHERE approval_scope = 'client'") === 1, 'Q3: confirmed: the approval is asked and bound');
$audit = (string) $val("SELECT log_description FROM logs WHERE log_description LIKE '%confirmed the recipients%' ORDER BY log_id DESC LIMIT 1");
$auditStub = json_encode($r['logs'] ?? []);
dsF_ok(str_contains($auditStub, 'confirmed the recipients') && str_contains($auditStub, 'tc@r17d.test') && str_contains($auditStub, 'last changed by ' . (string) $val('SELECT user_name FROM users WHERE user_id = 1')), 'Q4: the audit row lists the recipient (name, e-mail, roles, mailed / portal) and who changed the contact last (' . substr($auditStub, 0, 40) . '...)');
$db->query("DELETE FROM task_approvals"); $db->query("DELETE FROM task_approval_recipients");
$db->query("UPDATE tickets SET ticket_closed_at = NOW() WHERE ticket_id = 1");
$r = $ask(['recipients_confirm' => 1]);
dsF_ok($n() === 0 && str_contains($flash($r), 'closed'), 'Q5: a closed ticket cannot be asked a sign-off (it would be withdrawn at once)');
$db->query("UPDATE tickets SET ticket_closed_at = NULL WHERE ticket_id = 1");
// IT-RT18: a withdrawn (declined + marker) approval is cleared by a level-3 re-ask
$db->query("INSERT INTO task_approvals SET approval_id = 600, approval_scope = 'client', approval_type = 'any', approval_status = 'declined', approval_approved_by = 'withdrawn: ticket closed', approval_created_by = 1, approval_url_key = 'wk', approval_task_id = 10");
$r = $ask(['recipients_confirm' => 1]);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_id = 600") === 0 && $n() === 1, 'Q5b: IT-RT18 a level-3 re-ask replaces the withdrawn approval (the task is blocked only by the new pending one)');
$db->query("DELETE FROM task_approvals"); $db->query("DELETE FROM task_approval_recipients");
// IT-RT18: a recipient whose address is an ACTIVE agent account below level 3 (plus-tag included) is refused at the ask
$db->query("UPDATE contacts SET contact_email = 'tina+mine@r17d.test' WHERE contact_id = 101");
$r = $ask(['recipients_confirm' => 1]);
dsF_ok($n() === 0 && str_contains($logs($r), 'below level 3 (refused)'), 'Q5c: IT-RT18 a client sign-off addressed to a low-level agent\'s mailbox (plus-tag too) is refused at the ask');
$db->query("UPDATE contacts SET contact_email = 'tc@r17d.test' WHERE contact_id = 101");
$r = $ask(['recipients_confirm' => 1], 2);
dsF_ok($n() === 0, 'Q6: level 2 still cannot ask a client approval');

echo "-- (5) lows: names, archive scope, restore, rotate, blockers, ask without a department\n";
// keep the approved wording byte for byte (a non-rename save by level 2)
$seed(); $db->query("UPDATE tasks SET task_name = 'Reboot <b>now</b>' WHERE task_id = 10"); $db->query("UPDATE task_approvals SET approval_status = 'approved' WHERE approval_id = 501");
putenv('RT12_LEVEL=2'); $r = rtB_run('agent/post/task.php', [], ['edit_ticket_task' => 1, 'csrf_token' => 'x', 'task_id' => 10, 'name' => 'Reboot <b>now</b>', 'completion_estimate' => 5], 1, true, ['tests/support/rt14_stub_task.php']); putenv('RT12_LEVEL');
dsF_ok((string) $val("SELECT task_name FROM tasks WHERE task_id = 10") === 'Reboot <b>now</b>' && (int) $val("SELECT task_completion_estimate FROM tasks WHERE task_id = 10") === 5, 'T1: a level-2 save that is NOT a rename leaves the approved wording as stored (no strip_tags rewrite) and still saves the other fields');
putenv('RT12_LEVEL=2'); $r = rtB_run('agent/post/task.php', [], ['edit_ticket_task' => 1, 'csrf_token' => 'x', 'task_id' => 10, 'name' => 'Something else', 'completion_estimate' => 5], 1, true, ['tests/support/rt14_stub_task.php']); putenv('RT12_LEVEL');
dsF_ok((string) $val("SELECT task_name FROM tasks WHERE task_id = 10") === 'Reboot <b>now</b>', 'T1b: a real rename is still refused');
// ask on a ticket with no department
$seed(); $db->query("DELETE FROM task_approvals"); $db->query("UPDATE tickets SET ticket_client_id = 0 WHERE ticket_id = 1");
$r = $ask(['recipients_confirm' => 1]);
dsF_ok($n() === 0 && str_contains($flash($r), 'no department'), 'T2: a client approval on a department-less ticket is refused at the ask (it could never be answered)');
// archive scope: a plain leaver is not frozen by a pending approval, a flagged contact is, with the blocker named
$seed(); $db->query("INSERT INTO contacts SET contact_id = 110, contact_name = 'Plain Leaver', contact_email = 'pl@r17d.test', contact_client_id = 1");
$r = $contact([], 2, 2, ['archive_contact' => 110, 'csrf_token' => 'x']);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 110") !== null, 'T3: a PLAIN contact (no flag, no login, not a recipient) is archived by level 2 although the department has a pending approval');
$r = $contact([], 2, 2, ['archive_contact' => 105, 'csrf_token' => 'x']);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 105") === null && str_contains($flash($r), "ticket T1, task 'Reboot'"), 'T3b: a flagged contact is held and the refusal NAMES the blocking approval (' . substr($flash($r), 0, 120) . ')');
$r = $contact([], 2, 2, ['archive_contact' => 101, 'csrf_token' => 'x']);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 101") === null, 'T3c: the ticket contact of the pending approval is held too');
// restore of a flagged archived contact at level 2 with nothing pending
$seed(); $db->query("DELETE FROM task_approvals"); $db->query("UPDATE contacts SET contact_archived_at = NOW() WHERE contact_id IN (102, 105)");
$r = $contact([], 2, 2, ['restore_contact' => 105, 'csrf_token' => 'x']);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 105") !== null, 'T4: level 2 cannot restore an archived FLAGGED contact (nothing pending): the role comes back with it');
$r = $contact([], 2, 2, ['restore_contact' => 102, 'csrf_token' => 'x']);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 102") === null, 'T4b: a plain archived contact is restored by level 2');
// bulk archive: a primary contact is skipped AND keeps its login
$seed(); $db->query("DELETE FROM task_approvals"); $db->query("UPDATE contacts SET contact_primary = 1 WHERE contact_id = 103");
$r = $contact(['bulk_archive_contacts' => 1, 'csrf_token' => 'x', 'contact_ids' => [103]], 3, 3);
dsF_ok($val("SELECT contact_archived_at FROM contacts WHERE contact_id = 103") === null && $val("SELECT user_archived_at FROM users WHERE user_id = 40") === null, 'T5: bulk_archive_contacts skips the primary contact AND no longer archives its portal login');
// key rotation retires the per-recipient links (the claim had no test); a contact move retires only the moved person's own link
require_once dirname(__DIR__) . '/includes/task_approval_guard.php';
if (!function_exists('randomString')) { function randomString($n = 32) { return substr(bin2hex(random_bytes($n)), 0, $n); } }
$seed(); $db->query("INSERT INTO task_approval_recipients SET recipient_approval_id = 501, recipient_contact_id = 105, recipient_email = 'ft@r17d.test', recipient_key = 'rkB'");
$k0 = (string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = 501");
approvalRotateKey($db, 501, 105);
dsF_ok((string) $val("SELECT approval_url_key FROM task_approvals WHERE approval_id = 501") !== $k0 && $val("SELECT recipient_key FROM task_approval_recipients WHERE recipient_contact_id = 105") === null && (string) $val("SELECT recipient_key FROM task_approval_recipients WHERE recipient_contact_id = 101") === 'rkA', 'K1: approvalRotateKey($id, $contactId) retires the shared key and ONLY that contact\'s link (the other recipient keeps rkA)');
approvalRotateKey($db, 501);
dsF_ok($val("SELECT COUNT(*) FROM task_approval_recipients WHERE recipient_approval_id = 501 AND recipient_key IS NOT NULL") === '0', 'K2: approvalRotateKey($id) retires every recipient link (the department / contact change)');
// recipient rows do not outlive the approval
$seed(); approvalsWithdrawForClosedTickets($db, [], 'test');
$db->query("UPDATE tickets SET ticket_closed_at = NOW() WHERE ticket_id = 1"); $db->query("DELETE FROM task_approvals WHERE approval_id = 502");
approvalRecipientsPurge($db);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approval_recipients WHERE recipient_approval_id = 501") === 1, 'K3: approvalRecipientsPurge keeps the rows of a live approval');
$db->query("DELETE FROM task_approvals WHERE approval_id = 501"); approvalRecipientsPurge($db);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approval_recipients") === 0, 'K4: ... and removes the rows whose approval is gone');
// the outtake log text keeps a raw backslash-quote name
$src = (string) file_get_contents(dirname(__DIR__) . '/functions.php');
foreach (['logOneLine', 'logDescriptionStored'] as $fn) { if (!function_exists($fn) && preg_match('/^function ' . $fn . '\(.*?^}\n/ms', $src, $m)) { eval($m[0]); } }
$session_name = 'x'; $GLOBALS['session_name'] = 'x';
$raw = "Outtake form signed by x\\'y \u{2014} PDF attached (f.pdf)";
$esc = preg_replace('/([\'"])/', '\\\\$1', $raw);
dsF_ok(logDescriptionStored($raw, false) !== $raw && logDescriptionStored($esc, false) === $raw && str_contains((string) file_get_contents(dirname(__DIR__) . '/includes/outtake_functions.php'), "logAction(\"Outtake\", \"Sign\", preg_replace('/(["), 'O1: a raw signer name with a backslash-quote is stored as typed once the outtake call escapes every quote (before, logAction un-escaped it)');

dsF_done();
