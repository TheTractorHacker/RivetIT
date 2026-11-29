<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT16 lane D: answering a CLIENT approval (DB 2.6.239 recipient binding). REAL handler blocks: client/post.php approve_ticket_task (portal) and guest/guest_post.php
 * approve_ticket_task (e-mailed link), scratch DB. A bound approval is answered only by a recorded recipient (portal: the signed-in contact; guest: that recipient's own link key, never
 * the shared approval_url_key), whose e-mail and role flags are still the ones at the ask, who is still in the task's department, not archived, and not the agent who asked. An
 * unbound (pre-2.6.239) approval keeps the strictest old rule (guest: only when a level-3 user asked). The identity check fails closed. */
require __DIR__ . '/secauthz_bootstrap.php';
sec_fn(['nullable_htmlentities']);
function getIP() { return '203.0.113.9'; }
sec_reset_fixture();
foreach (['tasks', 'task_approvals', 'task_approval_recipients', 'notifications', 'user_roles', 'user_role_permissions', 'logs', 'tickets', 'contacts'] as $t) { $q("DELETE FROM $t"); }
$mid = (int) $one("SELECT module_id FROM modules WHERE module_name = 'module_support'");
$q("INSERT INTO user_roles SET role_id = 770, role_name = 'rt16 tech', role_is_admin = 0");
$q("INSERT INTO user_roles SET role_id = 771, role_name = 'rt16 admin', role_is_admin = 1");
$q("INSERT INTO user_role_permissions SET user_role_id = 770, module_id = $mid, user_role_permission_level = 2");
$q("DELETE FROM users WHERE user_id >= 700");
$q("INSERT INTO users SET user_id = 701, user_name = 'Tech2', user_email = 'tech2@msp.example', user_password = 'x', user_type = 1, user_role_id = 770");
$q("INSERT INTO users SET user_id = 702, user_name = 'Boss', user_email = 'boss@msp.example', user_password = 'x', user_type = 1, user_role_id = 771");
$q("INSERT INTO users SET user_id = 710, user_name = 'Portal Rec', user_email = 'rec@dept.example', user_password = 'x', user_type = 2");
$q("INSERT INTO tickets SET ticket_id = 55, ticket_client_id = 1, ticket_contact_id = 301, ticket_prefix = 'T', ticket_number = 5, ticket_subject = 's', ticket_details = 'd', ticket_status = 1");
$q("INSERT INTO tasks SET task_id = 801, task_name = 'Reboot the print server', task_ticket_id = 55, task_project_id = 0");
$mkc = function (int $id, string $email, int $client = 1, int $primary = 0, int $tech = 0) use ($q) { $q("DELETE FROM contacts WHERE contact_id = $id"); $q("INSERT INTO contacts SET contact_id = $id, contact_name = 'C$id', contact_email = '$email', contact_client_id = $client, contact_primary = $primary, contact_technical = $tech, contact_user_id = 0"); };
$n = 0;
/** a BOUND approval asked by $by, recipient contact 301 (key rk301) */
$mk = function (int $by, bool $bound = true) use ($q, $mkc, &$n): int {
    $n++; $id = 9100 + $n; $q("DELETE FROM task_approval_recipients"); $mkc(301, 'rec@dept.example'); $mkc(302, 'other@dept.example', 1, 1);
    $q("INSERT INTO task_approvals SET approval_id = $id, approval_task_id = 801, approval_url_key = 'shared$n', approval_status = 'pending', approval_scope = 'client', approval_type = 'any', approval_created_by = $by, approval_recipient_bound = " . ($bound ? 1 : 0));
    if ($bound) { $q("INSERT INTO task_approval_recipients SET recipient_approval_id = $id, recipient_contact_id = 301, recipient_email = 'rec@dept.example', recipient_key = 'rk$n'"); }
    return $id;
};
$status = fn(int $id) => (string) $one("SELECT approval_status FROM task_approvals WHERE approval_id = $id");
$portal = function (int $id, int $contactId, string $key, string $email = 'rec@dept.example', int $login = 710) {
    $GLOBALS['contact'] = ['contact_email' => $email];
    return sec_run('client/post.php', 'approve_ticket_task', ['__get' => ['approve_ticket_task' => 801, 'approval_id' => $id, 'approval_url_key' => $key, 'csrf_token' => 't']],
        ['session_client_id' => 1, 'session_contact_id' => $contactId, 'session_user_id' => $login, 'session_contact_email' => addslashes($email), 'contact' => ['contact_email' => $email]]);
};
$guest = fn(int $id, string $key) => sec_run('guest/guest_post.php', 'approve_ticket_task', ['__get' => ['approve_ticket_task' => 801, 'approval_id' => $id, 'approval_url_key' => $key]]);
$blocked = fn() => count(array_filter($GLOBALS['T_log'], fn($l) => ($l[1] ?? '') === 'Blocked'));
// the two "link opens nothing" cases end the handler in exit("Cannot find/approve that task"): each runs in a child of this script and prints its own verdict
if (in_array($argv[1] ?? '', ['g4', 'g8'], true)) {
    $a = $mk(702);
    $label = $argv[1] === 'g4' ? 'G4: a retired link key (a department / contact change rotated it) opens nothing' : 'G8: the SHARED approval_url_key (shown to portal contacts) does not open a bound approval on the guest link';
    if ($argv[1] === 'g4') { $q("UPDATE task_approval_recipients SET recipient_key = NULL"); }
    register_shutdown_function(function () use ($status, $a, $label) { echo ($status($a) === 'pending' ? 'PASS' : 'FAIL') . "  $label\n"; });
    $guest($a, $argv[1] === 'g4' ? "rk$n" : "shared$n");
    exit;
}

// IT-RT17: the guest handler ends some paths with exit(): an exit anywhere in this process used to end the test with status 0 and the launch gate reported PASS while the guest section never
// ran. The sentinel below turns "the script ended before its last line" into a FAIL, and every assertion is counted so a skipped section is a FAIL too (the two paths that really exit run in
// children above and print their own verdict).
$ran = 0; $finished = false;
$okc = function (bool $c, string $l) use ($ok, &$ran): void { $ran++; $ok($c, $l); };
register_shutdown_function(function () use (&$finished): void {
    if (!$finished) { echo "FAIL  the test ended before its last section (a handler called exit): not a pass\n"; exit(1); }
});

echo "-- portal\n";
$a = $mk(702); $portal($a, 301, "shared$n");
$okc($status($a) === 'approved', 'P1: a bound approval is answered by its recorded recipient (portal)');
$a = $mk(702); $portal($a, 302, "shared$n", 'other@dept.example');
$okc($status($a) === 'pending' && $blocked() === 1, 'P2: another contact of the department (a primary contact that is NOT a recorded recipient) is refused and audited');
$a = $mk(702); $q("UPDATE contacts SET contact_email = 'tech.home@evil.example' WHERE contact_id = 301"); $portal($a, 301, "shared$n", 'tech.home@evil.example');
$okc($status($a) === 'pending' && $blocked() === 1, 'P3: the recipient\'s e-mail changed after the ask: refused, approval stays pending');
$a = $mk(702); $q("UPDATE contacts SET contact_technical = 1 WHERE contact_id = 301"); $portal($a, 301, "shared$n");
$okc($status($a) === 'pending', 'P4: a role flag changed after the ask: refused');
$a = $mk(702); $q("UPDATE contacts SET contact_archived_at = NOW() WHERE contact_id = 301"); $portal($a, 301, "shared$n");
$okc($status($a) === 'pending', 'P5: the recipient contact was archived: refused');
$a = $mk(702); $q("UPDATE contacts SET contact_client_id = 2 WHERE contact_id = 301"); $portal($a, 301, "shared$n");
$okc($status($a) === 'pending', 'P6: the recipient contact was moved to another department: refused');
$a = $mk(702); $q("UPDATE contacts SET contact_email = 'boss@msp.example' WHERE contact_id = 301"); $q("UPDATE task_approval_recipients SET recipient_email = 'boss@msp.example'"); $portal($a, 301, "shared$n", 'boss@msp.example');
$okc($status($a) === 'pending', 'P7: the recipient is the agent who asked (same address): refused even though it was recorded');
$a = $mk(702); $q("UPDATE contacts SET contact_email = 'REC@Dept.Example ' WHERE contact_id = 301"); $portal($a, 301, "shared$n");
$okc($status($a) === 'approved', 'P8: only a case / blank difference in the e-mail is not a change');

$a = $mk(701, false);
$GLOBALS['contact'] = ['contact_email' => 'someone@deptb.example'];
sec_run('client/post.php', 'approve_ticket_task', ['__get' => ['approve_ticket_task' => 801, 'approval_id' => $a, 'approval_url_key' => "shared$n", 'csrf_token' => 't']],
    ['session_client_id' => 2, 'session_contact_id' => 399, 'session_user_id' => 710, 'session_contact_email' => 'someone@deptb.example', 'contact' => ['contact_email' => 'someone@deptb.example']]);
$okc($status($a) === 'pending', 'P9: a portal session of ANOTHER department holding the key cannot answer (department check, bound or not)');

echo "-- guest link\n";
$a = $mk(702); $guest($a, "rk$n");
$okc($status($a) === 'approved' && str_starts_with((string) $one("SELECT approval_approved_by FROM task_approvals WHERE approval_id = $a"), 'Guest link ('), 'G1: the recipient\'s own link key approves a bound approval');
$a = $mk(702); $q("UPDATE contacts SET contact_email = 'tech.home@evil.example' WHERE contact_id = 301"); $guest($a, "rk$n");
$okc($status($a) === 'pending' && $blocked() === 1, 'G2: the recipient\'s e-mail changed after the ask: the mailed link is refused, audited, approval pending');
$a = $mk(702); $q("UPDATE contacts SET contact_technical = 1 WHERE contact_id = 301"); $guest($a, "rk$n");
$okc($status($a) === 'pending', 'G3: a role flag changed after the ask: refused');
$a = $mk(701, false); $guest($a, "shared$n");
$okc($status($a) === 'pending' && $blocked() === 1, 'G5: an UNBOUND approval asked by a level-2 technician cannot be answered through the guest link (portal only)');
$a = $mk(702, false); $guest($a, "shared$n");
$okc($status($a) === 'approved', 'G6: an unbound approval asked by a level-3 user still works through the old shared link (compatibility)');
$a = $mk(702); $q("UPDATE contacts SET contact_user_id = 0 WHERE contact_id = 301"); $q("UPDATE users SET user_email = 'rec@dept.example' WHERE user_id = 701"); $q("UPDATE users SET user_email = 'tech2@msp.example' WHERE user_id = 701");
$a2 = $mk(701); $q("UPDATE contacts SET contact_email = 'tech2@msp.example' WHERE contact_id = 301"); $q("UPDATE task_approval_recipients SET recipient_email = 'tech2@msp.example'"); $guest($a2, "rk$n");
$okc($status($a2) === 'pending', 'G7: a bound approval whose recipient is the requesting technician\'s own address (even recorded that way) is refused');

echo "-- portal, unbound\n";
$a = $mk(701, false); $portal($a, 301, "shared$n", 'tech2@msp.example');
$okc($status($a) === 'pending', 'U1: an unbound approval keeps the IT-RT15 portal identity rule (agent address, level-2 requester)');
$a = $mk(701, false); $portal($a, 301, "shared$n");
$okc($status($a) === 'approved', 'U2: an unbound approval is still answered by an ordinary department contact');

echo "-- fail closed\n";
$q("RENAME TABLE users TO users_rt16x");
require_once SECAUTHZ_ROOT . '/includes/portal_approval_guard.php';
$reason = portalApprovalSelfSignoffReason($mysqli, 'someone@dept.example', 0, 702);
$q("RENAME TABLE users_rt16x TO users");
$okc($reason !== '', 'F1: a failed agent lookup (query returns false) refuses instead of reading as "no agent" (' . $reason . ')');
$a = $mk(702); $q("ALTER TABLE task_approval_recipients CHANGE recipient_key recipient_keyx varchar(64) DEFAULT NULL"); $r = clientApprovalAnswerReason($mysqli, ['approval_id' => $a, 'approval_created_by' => 702, 'approval_task_id' => 801], 'guest', ['recipient_key' => "rk$n"]); $q("ALTER TABLE task_approval_recipients CHANGE recipient_keyx recipient_key varchar(64) DEFAULT NULL");   // IT-RT17: the table is still there (a MISSING table now means "not migrated yet" = unbound), so break the lookup itself
$okc($r !== '', 'F2: a failed recipient lookup on a bound approval refuses (' . $r . ')');

foreach (['g4', 'g8'] as $mode) {
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $mode . ' 2>&1');
    preg_match('/(PASS|FAIL)  G[48]:[^\n]*/', $out, $m);
    echo ($m[0] ?? "FAIL  $mode: no verdict from the child (" . substr($out, 0, 120) . ')') . "\n";
    if (!isset($m[1]) || $m[1] !== 'PASS') { $T_fails++; }
}
if ($ran !== 19) { echo "FAIL  $ran in-process assertions ran (19 expected): a section was skipped\n"; $T_fails++; }
$finished = true;
exit($T_fails ? 1 : 0);
