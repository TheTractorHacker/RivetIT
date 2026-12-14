<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT17 lane D: answering a CLIENT approval, REAL handler blocks (client/post.php approve_ticket_task and guest/guest_post.php approve_ticket_task), scratch DB.
 *  (1) CODE BEFORE MIGRATION: Update App deploys the code before Update Database; with DB 2.6.238 (no approval_recipient_bound column, no task_approval_recipients table) every approval is
 *      UNBOUND (the strictest pre-2.6.239 rule) and answering must still work: the old code refused EVERY answer, portal and guest. The scratch DB is put into the 2.6.238 shape for the
 *      run and restored at the end (and repaired at the start if a killed run left it half way).
 *  (2) closed ticket: an approval on a CLOSED ticket cannot be answered, in both channels, and the attempt withdraws it.
 *  (3) an ACTIVE agent account below level 3 never answers, whoever asked (a level-2 technician who staged his own address on a contact before a routine level-3 ask).
 * The guest handler ends some paths with exit(): every guest call runs in its OWN child process and prints a verdict line; the main run fails when a verdict is missing. */
require __DIR__ . '/secauthz_bootstrap.php';
sec_fn(['nullable_htmlentities']);
function getIP() { return '203.0.113.9'; }

/** put the scratch DB into the 2.6.238 shape (down) or the 2.6.239 shape (up); idempotent either way */
function rt17_schema(bool $migrated): void
{
    global $mysqli;
    $hasCol = (int) mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_approvals' AND COLUMN_NAME = 'approval_recipient_bound'"))[0];
    $hasTab = (int) mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_approval_recipients'"))[0];
    $hasOld = (int) mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rt17_tar_parked'"))[0];
    if ($migrated) {
        if (!$hasCol) { mysqli_query($mysqli, "ALTER TABLE task_approvals ADD COLUMN approval_recipient_bound tinyint(1) NOT NULL DEFAULT 0"); }
        if (!$hasTab && $hasOld) { mysqli_query($mysqli, "RENAME TABLE rt17_tar_parked TO task_approval_recipients"); }
    } else {
        if ($hasCol) { mysqli_query($mysqli, "ALTER TABLE task_approvals DROP COLUMN approval_recipient_bound"); }
        if ($hasTab && !$hasOld) { mysqli_query($mysqli, "RENAME TABLE task_approval_recipients TO rt17_tar_parked"); }
    }
}

rt17_schema(true);   // repair a run that was killed half way
foreach (['tasks', 'task_approvals', 'task_approval_recipients', 'notifications', 'user_roles', 'user_role_permissions', 'logs', 'tickets', 'contacts'] as $t) { $q("DELETE FROM $t"); }
sec_reset_fixture();
$mid = (int) $one("SELECT module_id FROM modules WHERE module_name = 'module_support'");
$q("INSERT INTO user_roles SET role_id = 770, role_name = 'rt17 tech', role_is_admin = 0");
$q("INSERT INTO user_roles SET role_id = 771, role_name = 'rt17 admin', role_is_admin = 1");
$q("INSERT INTO user_role_permissions SET user_role_id = 770, module_id = $mid, user_role_permission_level = 2");
$q("DELETE FROM users WHERE user_id >= 700");
$q("INSERT INTO users SET user_id = 701, user_name = 'Tech2', user_email = 'tech2@msp.example', user_password = 'x', user_type = 1, user_role_id = 770");
$q("INSERT INTO users SET user_id = 702, user_name = 'Boss', user_email = 'boss@msp.example', user_password = 'x', user_type = 1, user_role_id = 771");
$q("INSERT INTO users SET user_id = 703, user_name = 'Senior', user_email = 'senior@msp.example', user_password = 'x', user_type = 1, user_role_id = 771");
$q("INSERT INTO users SET user_id = 710, user_name = 'Portal Rec', user_email = 'rec@dept.example', user_password = 'x', user_type = 2");
$q("INSERT INTO tickets SET ticket_id = 55, ticket_client_id = 1, ticket_contact_id = 301, ticket_prefix = 'T', ticket_number = 5, ticket_subject = 's', ticket_details = 'd', ticket_status = 1");
$q("INSERT INTO tasks SET task_id = 801, task_name = 'Reboot the print server', task_ticket_id = 55, task_project_id = 0");
$mkc = function (int $id, string $email) use ($q) { $q("DELETE FROM contacts WHERE contact_id = $id"); $q("INSERT INTO contacts SET contact_id = $id, contact_name = 'C$id', contact_email = '$email', contact_client_id = 1, contact_user_id = 0"); };
$n = 0;
/** an approval asked by $by on task 801. $bound = recorded recipient contact 301 (key rk<n>); only possible in the 2.6.239 shape. */
$mk = function (int $by, bool $bound, string $recipientEmail = 'rec@dept.example') use ($q, $mkc, &$n): int {
    $n++; $id = 9500 + $n; $mkc(301, $recipientEmail);
    $q("INSERT INTO task_approvals SET approval_id = $id, approval_task_id = 801, approval_url_key = 'shared$n', approval_status = 'pending', approval_scope = 'client', approval_type = 'any', approval_created_by = $by" . ($bound ? ', approval_recipient_bound = 1' : ''));
    if ($bound) { $q("INSERT INTO task_approval_recipients SET recipient_approval_id = $id, recipient_contact_id = 301, recipient_email = '$recipientEmail', recipient_key = 'rk$n'"); }
    return $id;
};
$status = fn(int $id) => (string) ($one("SELECT approval_status FROM task_approvals WHERE approval_id = $id") ?? 'GONE');
$portal = function (int $id, string $key, string $email = 'rec@dept.example', int $login = 710) {
    $GLOBALS['contact'] = ['contact_email' => $email];
    return sec_run('client/post.php', 'approve_ticket_task', ['__get' => ['approve_ticket_task' => 801, 'approval_id' => $id, 'approval_url_key' => $key, 'csrf_token' => 't']],
        ['session_client_id' => 1, 'session_contact_id' => 301, 'session_user_id' => $login, 'session_contact_email' => addslashes($email), 'contact' => ['contact_email' => $email]]);
};
$guest = fn(int $id, string $key) => sec_run('guest/guest_post.php', 'approve_ticket_task', ['__get' => ['approve_ticket_task' => 801, 'approval_id' => $id, 'approval_url_key' => $key]]);

// ---- guest cases run in their own process: `php this-file <case>`; the child builds the fixture, runs the REAL guest handler and prints "VERDICT PASS|FAIL <label>"
$guestCases = [
    // case => [schema migrated?, requester, bound?, recipient e-mail, key to use, expected status after, label]
    'gm1' => [false, 702, false, 'rec@dept.example', 'shared', 'approved', 'M2: DB 2.6.238 (no bound column, no recipient table): the e-mailed link of an approval a level-3 user asked is ANSWERED (old code refused every guest answer)'],
    'gm2' => [false, 701, false, 'rec@dept.example', 'shared', 'pending', 'M3: DB 2.6.238: an approval asked by a level-2 technician is still NOT answerable from the e-mailed link (the strict pre-2.6.239 rule)'],
    'gm3' => [true, 702, true, 'rec@dept.example', 'rk', 'approved', 'M4: DB 2.6.239 applied: the same link of a bound approval still works through the recipient key (the fallback ends with the migration)'],
    'gc1' => [true, 702, true, 'rec@dept.example', 'rk', 'declined', 'C2: closed ticket: the mailed link of a bound approval answers nothing and the approval is WITHDRAWN (kept as declined + marker, IT-RT18)'],
    'ga1' => [true, 702, true, 'tech2@msp.example', 'rk', 'pending', 'A2: the recipient\'s own address is an ACTIVE level-2 agent account: the link is refused even though a level-3 user asked'],
    'ga2' => [true, 702, true, 'senior@msp.example', 'rk', 'approved', 'A3: ... while a level-3 colleague (administrator role) who is also a recipient answers (legitimate routing)'],
];
if (isset($argv[1], $guestCases[$argv[1]])) {
    [$migrated, $by, $bound, $email, $keyKind, $want, $label] = $guestCases[$argv[1]];
    rt17_schema($migrated);
    $a = $mk($by, $bound, $email);
    if ($argv[1] === 'gc1') { $q("UPDATE tickets SET ticket_closed_at = NOW() WHERE ticket_id = 55"); }
    register_shutdown_function(function () use ($status, $a, $want, $label) { echo 'VERDICT ' . ($status($a) === $want ? 'PASS' : 'FAIL') . "  $label\n"; });
    $guest($a, $keyKind === 'rk' ? "rk$n" : "shared$n");
    exit;
}

$ran = 0; $finished = false;
$okc = function (bool $c, string $l) use ($ok, &$ran): void { $ran++; $ok($c, $l); };
register_shutdown_function(function () use (&$finished): void {
    rt17_schema(true);   // always leave the scratch DB in the migrated shape
    if (!$finished) { echo "FAIL  the test ended before its last section (a handler called exit): not a pass\n"; exit(1); }
});

echo "-- (1) code before migration (DB 2.6.238), portal\n";
rt17_schema(false);
$a = $mk(702, false); $portal($a, "shared$n");
$okc($status($a) === 'approved', 'M1: DB 2.6.238: an ordinary department contact answers an approval in the portal (old code refused every portal answer: the SELECT on the missing column ran outside its try)');
$a = $mk(701, false); $portal($a, "shared$n", 'tech2@msp.example');
$okc($status($a) === 'pending', 'M5: DB 2.6.238: the strict identity rule still applies (a level-2 technician\'s own address on an approval he asked is refused)');
rt17_schema(true);

echo "-- (2) closed ticket, portal\n";
$a = $mk(702, true); $q("UPDATE tickets SET ticket_closed_at = NOW() WHERE ticket_id = 55");
$portal($a, "shared$n");
$okc($status($a) === 'declined' && (int) $one("SELECT COUNT(*) FROM task_approval_recipients WHERE recipient_approval_id = $a") === 0, 'C1: the approval of a CLOSED ticket cannot be answered in the portal and is withdrawn with its recipient rows');
$okc(count(array_filter($GLOBALS['T_log'], fn($l) => ($l[1] ?? '') === 'Modify' && str_contains((string) ($l[2] ?? ''), "approval #$a of task #801 withdrawn: ticket #55 is closed"))) === 1, 'C3: the withdrawal is audited (Task / Delete naming the approval and the ticket)');
$q("UPDATE tickets SET ticket_closed_at = NULL WHERE ticket_id = 55");
$okc($status($a) === 'declined', 'C4: reopening the ticket does not bring the approval back');

echo "-- (3) agent identities, portal\n";
$a = $mk(702, true, 'tech2@msp.example'); $portal($a, "shared$n", 'tech2@msp.example');
$okc($status($a) === 'pending', 'A1: the recipient is an ACTIVE level-2 agent account and a level-3 user asked: the portal answer is refused');
$a = $mk(702, true, 'senior@msp.example'); $portal($a, "shared$n", 'senior@msp.example');
$okc($status($a) === 'approved', 'A4: a level-3 colleague who is also a recipient answers in the portal');
$q("UPDATE users SET user_archived_at = NOW() WHERE user_id = 701");
$a = $mk(702, true, 'tech2@msp.example'); $portal($a, "shared$n", 'tech2@msp.example');
$okc($status($a) === 'approved', 'A5: an ARCHIVED agent account is not an agent identity any more');
$q("UPDATE users SET user_archived_at = NULL WHERE user_id = 701");

echo "-- (4) flags: a LOST role does not lock the recipient out, a GAINED one still does\n";
$a = $mk(702, true); $q("UPDATE task_approval_recipients SET recipient_primary = 1 WHERE recipient_approval_id = $a"); $q("UPDATE contacts SET contact_primary = 0 WHERE contact_id = 301");
$portal($a, "shared$n");
$okc($status($a) === 'approved', 'L1: the recipient was a primary contact at the ask and someone else became primary since (the implicit reset): still answers');
$a = $mk(702, true); $q("UPDATE contacts SET contact_billing = 1 WHERE contact_id = 301"); $portal($a, "shared$n");
$okc($status($a) === 'pending', 'L2: a role GAINED since the ask (billing) refuses the answer');

echo "-- guest link (each call in its own process)\n";
$expect = count($guestCases); $seen = 0;
foreach (array_keys($guestCases) as $case) {
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $case . ' 2>&1');
    if (preg_match('/^VERDICT (PASS|FAIL)  (.*)$/m', $out, $m)) {
        $seen++;
        echo $m[1] . '  ' . $m[2] . "\n";
        if ($m[1] !== 'PASS') { $T_fails++; }
    } else {
        echo "FAIL  $case: the guest child printed no verdict (" . substr(trim($out), 0, 160) . ")\n"; $T_fails++;
    }
}
if ($seen !== $expect) { echo "FAIL  only $seen of $expect guest sections reported a verdict\n"; $T_fails++; }
if ($ran !== 10) { echo "FAIL  $ran in-process assertions ran (10 expected): a section was skipped\n"; $T_fails++; }
$finished = true;
exit($T_fails ? 1 : 0);
