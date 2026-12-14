<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT15 lane A: client/post.php approve_ticket_task (REAL handler block, secauthz harness). The portal answer is refused when the answering contact / portal login IS an agent account
 * and the approval was requested by that same agent or by a technician below full Support access (level 2 could make himself a department contact or name his own address and
 * answer his own sign-off). Also: a click that matches no pending row no longer reports success; the notice is stored from the raw name and cut to fit (an entity-heavy name used to
 * overflow notifications.notification after the approval had committed). Scratch DB only. */
require __DIR__ . '/secauthz_bootstrap.php';
sec_fn(['nullable_htmlentities']);
sec_reset_fixture();
foreach (['tasks', 'task_approvals', 'notifications', 'user_roles', 'user_role_permissions', 'logs'] as $t) { $q("DELETE FROM $t"); }
$mid = (int) $one("SELECT module_id FROM modules WHERE module_name = 'module_support'");
$q("INSERT INTO user_roles SET role_id = 770, role_name = 'rt15 tech', role_is_admin = 0");
$q("INSERT INTO user_roles SET role_id = 771, role_name = 'rt15 admin', role_is_admin = 1");
$q("INSERT INTO user_role_permissions SET user_role_id = 770, module_id = $mid, user_role_permission_level = 2");
$q("DELETE FROM users WHERE user_id >= 700");
$q("INSERT INTO users SET user_id = 701, user_name = 'Tech2', user_email = 'tech2@msp.example', user_password = 'x', user_type = 1, user_role_id = 770");     // level-2 requester
$q("INSERT INTO users SET user_id = 702, user_name = 'Boss', user_email = 'boss@msp.example', user_password = 'x', user_type = 1, user_role_id = 771");      // level-3 requester (admin role)
$q("INSERT INTO users SET user_id = 703, user_name = 'Other', user_email = 'other.agent@msp.example', user_password = 'x', user_type = 1, user_role_id = 770");
$q("INSERT INTO users SET user_id = 710, user_name = 'Portal Login', user_email = 'portal.login@dept.example', user_password = 'x', user_type = 2");
$q("INSERT INTO users SET user_id = 711, user_name = 'Portal Login2', user_email = 'tech2@msp.example', user_password = 'x', user_type = 2");   // a portal login using an agent's address
$q("DELETE FROM tickets"); $q("INSERT INTO tickets SET ticket_id = 55, ticket_client_id = 1, ticket_prefix = 'T', ticket_number = 5, ticket_subject = 's', ticket_details = 'd', ticket_status = 1");   // IT-RT16: the portal answer checks the task's department against the session's
$q("INSERT INTO tasks SET task_id = 801, task_name = 'T1', task_ticket_id = 55, task_project_id = 0");
$n = 0;
$mk = function (int $by, string $key) use ($q, &$n): int { $n++; $id = 9000 + $n; $q("INSERT INTO task_approvals SET approval_id = $id, approval_task_id = 801, approval_url_key = '$key', approval_status = 'pending', approval_scope = 'client', approval_type = 'any', approval_created_by = $by"); return $id; };
$status = fn(int $id) => (string) $one("SELECT approval_status FROM task_approvals WHERE approval_id = $id");
$run = function (int $id, string $key, string $contactEmail, int $loginId) {
    $GLOBALS['contact'] = ['contact_email' => $contactEmail];
    return sec_run('client/post.php', 'approve_ticket_task', ['__get' => ['approve_ticket_task' => 801, 'approval_id' => $id, 'approval_url_key' => $key, 'csrf_token' => 't']],
        ['session_client_id' => 1, 'session_contact_id' => 3, 'session_user_id' => $loginId, 'session_contact_email' => addslashes($contactEmail), 'contact' => ['contact_email' => $contactEmail]]);
};
$noteCount = fn() => (int) $one('SELECT COUNT(*) FROM notifications');

$a = $mk(701, 'ka');   // requested by the level-2 technician; answered by a contact whose e-mail is that technician's
$run($a, 'ka', 'tech2@msp.example', 710);
$ok($status($a) === 'pending', "A: contact e-mail = the requesting level-2 technician's account: refused, approval stays pending");
$b = $mk(701, 'kb');   // answered by a different level-2 agent's address
$run($b, 'kb', 'other.agent@msp.example', 710);
$ok($status($b) === 'pending', 'B: contact e-mail = ANOTHER agent account, requester below level 3: refused');
$c = $mk(701, 'kc');   // the PORTAL LOGIN uses an agent e-mail while the contact e-mail is ordinary
$run($c, 'kc', 'ordinary@dept.example', 711);
$ok($status($c) === 'pending', 'C: portal login e-mail is an agent account (contact e-mail ordinary): refused');
$d = $mk(702, 'kd');   // requested by an admin; answered by the admin himself
$run($d, 'kd', 'boss@msp.example', 710);
$ok($status($d) === 'pending', 'D: even a level-3 requester cannot answer his OWN sign-off');
$ok((int) $one("SELECT COUNT(*) FROM task_approvals WHERE approval_status <> 'pending'") === 0 && $noteCount() === 0, 'E: no approval changed and no notification written by any refusal');
$audit = count(array_filter($GLOBALS['T_log'], fn($l) => ($l[1] ?? '') === 'Blocked'));
$ok($audit === 1, "F: the last refusal was audited as Task/Blocked ($audit)");
$e = $mk(702, 'ke');   // level-3 requester routes to a colleague who is also a department contact
$run($e, 'ke', 'other.agent@msp.example', 710);
$ok($status($e) === 'pending', 'G: IT-RT17: even when a level-3 user asked, a colleague who is a level-2 agent account may NOT answer (agent identities below level 3 never sign off for a customer)');
$q("INSERT INTO users SET user_id = 704, user_name = 'Senior', user_email = 'senior.agent@msp.example', user_password = 'x', user_type = 1, user_role_id = 771");
$e2 = $mk(702, 'ke2');
$run($e2, 'ke2', 'senior.agent@msp.example', 710);
$ok($status($e2) === 'approved', 'G2: a level-3 colleague (administrator role) who is also a department contact may answer (legitimate colleague routing)');
$f = $mk(701, 'kf');   // an ordinary client contact
$run($f, 'kf', 'ordinary@dept.example', 710);
$ok($status($f) === 'approved', 'H: an ordinary client contact answers a level-2 technician\'s request (control)');
$before = $noteCount();
$r = $run($f, 'kf', 'ordinary@dept.example', 710);
$ok($noteCount() === $before && str_contains(json_encode($GLOBALS['T_flash']), 'not find') , 'I: the same link used twice: no second notification (answered by the already-approved check)');
$g = $mk(701, 'kg');
$q("UPDATE tasks SET task_name = '" . $mysqli->real_escape_string(str_repeat('"<&>', 200) . " O'Neil\\") . "' WHERE task_id = 801");
$run($g, 'kg', 'ordinary@dept.example', 710);
$ok($status($g) === 'approved' && $noteCount() === $before + 1, 'J: an entity-heavy / quote-and-backslash task name still approves AND notifies (was: the encoded name overflowed notifications.notification after commit)');
$len = (int) $one('SELECT MAX(CHAR_LENGTH(notification)) FROM notifications');
$ok($len > 0 && $len <= 1000, "K: stored notice fits the column ($len)");
foreach (['tasks', 'task_approvals', 'notifications', 'user_roles', 'user_role_permissions'] as $t) { $q("DELETE FROM $t"); }
$q("DELETE FROM users WHERE user_id >= 700");
exit($T_fails ? 1 : 0);
