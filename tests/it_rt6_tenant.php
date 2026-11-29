<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT6 lane A, tenant / project / task items (scratch DB; handlers run in rtB child processes, the API files run in-process):
 *  - GET /api/v1/projects: one count rule with the web (all rows) + hidden counts; a client limited to departments gets no global-ticket carve-out (SO-8, ND-11, ND-18)
 *  - PATCH/PUT /tasks/{id}: an unchanged milestone / label set is not refused (ND-12)
 *  - web edit_project_task: a dropped milestone / label is said so; the edit form does not offer the fields (SO-9, SO-10)
 *  - add_ticket_task_approver: a department approval nobody can receive is refused (ND-13, ND-14), project-only mail has no ticket 0 text
 *  - link_ticket_to_project: another project's ticket, or another department's, is refused (ND-15)
 *  - edit_ticket keeps the project link when the form has no project field (ND-16)
 *  - project_details.php milestone totals are over every task (ND-17)
 *  - logAction does not double-escape the agent's own name (ND-19) */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$GLOBALS['mysqli'] = $db;
$root = dirname(__DIR__);
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$tables = ['tasks', 'tickets', 'projects', 'project_milestones', 'task_approvals', 'task_labels', 'task_label_links', 'contacts', 'user_client_permissions', 'users', 'user_roles', 'ticket_statuses', 'ticket_replies', 'email_queue', 'logs'];
foreach ($tables as $t) { $db->query("DELETE FROM $t"); }
// IT-RT12: own precondition: the UPDATE settings statements below need the row (a db.sql-only scratch database has none: 7 'accepted' controls failed for that reason alone)
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");

// ---------------------------------------------------------------- A: API projects
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'rt6 admin', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 7, user_name = 'api7', user_email = 'api7@example.test', user_type = 1, user_status = 1, user_role_id = 1, user_password = 'x'");
$db->query("INSERT INTO user_client_permissions SET user_id = 7, client_id = 1");
$db->query("INSERT INTO projects SET project_id = 11, project_name = 'deptA', project_client_id = 1");
$db->query("INSERT INTO tickets SET ticket_id = 21, ticket_client_id = 1, ticket_project_id = 11, ticket_subject = 'A closed', ticket_closed_at = NOW()");
$db->query("INSERT INTO tickets SET ticket_id = 22, ticket_client_id = 2, ticket_project_id = 11, ticket_subject = 'B open'");
$db->query("INSERT INTO tickets SET ticket_id = 23, ticket_client_id = 0, ticket_project_id = 11, ticket_subject = 'global open'");
$db->query("INSERT INTO project_milestones SET milestone_id = 31, milestone_project_id = 11, milestone_name = 'ms'");
$db->query("INSERT INTO tasks SET task_id = 41, task_name = 'on A', task_ticket_id = 21, task_completed_at = NOW(), task_milestone_id = 31");
$db->query("INSERT INTO tasks SET task_id = 42, task_name = 'on B', task_ticket_id = 22, task_milestone_id = 31, task_completion_estimate = 60");
$db->query("INSERT INTO tasks SET task_id = 43, task_name = 'on global', task_ticket_id = 23");
$db->query("INSERT INTO tasks SET task_id = 44, task_name = 'project task', task_project_id = 11, task_completed_at = NOW()");
if (!defined('FROM_API')) { define('FROM_API', true); }
if (!class_exists('ApiOut')) { class ApiOut extends Exception { public $code2; public $data; } }
function api_response(int $c, $d) { $e = new ApiOut('out'); $e->code2 = $c; $e->data = $d; throw $e; }
function api_error(int $c, string $m) { api_response($c, ['error' => $m]); }
function getFieldById($t, $id, $f) { return $GLOBALS['mysqli']->query("SELECT `$f` FROM `$t` WHERE `" . rtrim($t, 's') . "_id` = " . (int) $id)->fetch_row()[0] ?? 0; }
function sanitizeInput($v) { return mysqli_real_escape_string($GLOBALS['mysqli'], (string) $v); }
$callApi = function (string $file, string $method, ?int $id, array $keyIds = null, array $get = [], ?string $body = null) use ($db, $root): array {
    $GLOBALS['api_user_id'] = 7; $GLOBALS['api_key_client_ids'] = $keyIds; $GLOBALS['api_key_client_id'] = null;
    $_GET = $get;
    $run = function () use ($db, $root, $file, $method, $id) {
        $mysqli = $db; $api_user_id = 7; $uid = 7; $sub = null; $segments = [];
        require $root . '/api/v1/' . $file;
    };
    try { $run(); } catch (ApiOut $e) { return [$e->code2, $e->data]; }
    return [0, null];
};
[$c, $list] = $callApi('projects.php', 'GET', null, null, ['status' => 'all']);
$p = $list['data'][0] ?? [];
dsF_ok($c === 200 && ($p['ticket_count'] ?? -1) === 3 && ($p['ticket_closed_count'] ?? -1) === 1 && ($p['task_count'] ?? -1) === 4 && ($p['task_completed_count'] ?? -1) === 2,
    'ND-11/18: the list counts every ticket and task of the project, like the web (tickets ' . ($p['ticket_closed_count'] ?? '?') . '/' . ($p['ticket_count'] ?? '?') . ', tasks ' . ($p['task_completed_count'] ?? '?') . '/' . ($p['task_count'] ?? '?') . '; was 2 and 3 for a restricted agent)');
dsF_ok(($p['ticket_hidden_count'] ?? -1) === 1 && ($p['task_hidden_count'] ?? -1) === 1, 'ND-11/18: ticket_hidden_count / task_hidden_count say what sits in departments the agent cannot open (' . ($p['ticket_hidden_count'] ?? '?') . ' / ' . ($p['task_hidden_count'] ?? '?') . ')');
[$c, $det] = $callApi('projects.php', 'GET', 11, null);
$subs = array_column($det['tickets'] ?? [], 'subject'); $tn = array_column($det['tasks'] ?? [], 'name');
dsF_ok($c === 200 && in_array('A closed', $subs, true) && in_array('global open', $subs, true) && !in_array('B open', $subs, true) && !in_array('on B', $tn, true) && ($det['ticket_hidden_count'] ?? -1) === 1 && ($det['task_hidden_count'] ?? -1) === 1,
    'detail for a restricted agent: the other department\'s rows stay hidden, the global ticket stays (staff), hidden counts 1 / 1');
// SO-8: an integration client limited to department 1
[$c, $list2] = $callApi('projects.php', 'GET', null, [1], ['status' => 'all']);
$p2 = $list2['data'][0] ?? [];
dsF_ok($c === 200 && ($p2['ticket_count'] ?? -1) === 1 && ($p2['task_count'] ?? -1) === 2 && ($p2['ticket_hidden_count'] ?? -1) === 0 && ($p2['task_hidden_count'] ?? -1) === 0,
    'SO-8: a Dept-A-only integration client: counts are exactly its own rows, no global-ticket carve-out, no hidden totals (tickets ' . ($p2['ticket_count'] ?? '?') . ', tasks ' . ($p2['task_count'] ?? '?') . ')');
[$c, $det2] = $callApi('projects.php', 'GET', 11, [1]);
$subs2 = array_column($det2['tickets'] ?? [], 'subject'); $tn2 = array_column($det2['tasks'] ?? [], 'name');
dsF_ok($c === 200 && $subs2 === ['A closed'] && !in_array('on global', $tn2, true) && in_array('project task', $tn2, true) && in_array('on A', $tn2, true),
    'SO-8: its detail lists neither the global ticket nor its task (tickets ' . implode('|', $subs2) . '; tasks ' . implode('|', $tn2) . ')');

// ---------------------------------------------------------------- B: API task PATCH round trip (ND-12)
$db->query("INSERT INTO projects SET project_id = 12, project_name = 'deptB', project_client_id = 2");
$db->query("INSERT INTO project_milestones SET milestone_id = 32, milestone_project_id = 12, milestone_name = 'msB'");
$db->query("INSERT INTO task_labels SET label_id = 50, label_name = 'ZQB_secret', label_project_id = 12");
$db->query("INSERT INTO tickets SET ticket_id = 24, ticket_client_id = 0, ticket_project_id = 12, ticket_subject = 'global in B'");
$db->query("INSERT INTO tasks SET task_id = 45, task_name = 'checklist', task_ticket_id = 24, task_milestone_id = 32");
$db->query("INSERT INTO task_label_links SET task_id = 45, label_id = 50");
$patch = function (array $body) use ($callApi, $db) {
    $tmp = tempnam(sys_get_temp_dir(), 'rt6body'); file_put_contents($tmp, json_encode($body));
    // tasks.php reads php://input; run it in a child so the body can be fed on stdin
    $code = '<?php require ' . var_export(__DIR__ . '/support/test_bootstrap.php', true) . '; require ' . var_export(__DIR__ . '/support/rtB_db.php', true) . ';'
        . 'class RtBody { public $context; private $d; private $p = 0; function stream_open($path) { $this->d = (string) file_get_contents(' . var_export($tmp, true) . '); return true; } function stream_read($n) { $r = substr($this->d, $this->p, $n); $this->p += strlen($r); return $r; } function stream_eof() { return $this->p >= strlen($this->d); } function stream_stat() { return []; } }'
        . 'stream_wrapper_unregister("php"); stream_wrapper_register("php", "RtBody");'   // CLI has no php://input: feed the body through a wrapper
        . 'define("FROM_API", true); $mysqli = rtB_open_db(); $GLOBALS["mysqli"] = $mysqli; $GLOBALS["api_user_id"] = 7; $GLOBALS["api_key_client_ids"] = null; $uid = 7; $api_user_id = 7; $method = "PATCH"; $id = 45; $sub = null; $segments = ["tasks", "45"];'
        . 'function api_response(int $c, $d) { echo json_encode([$c, $d]); exit; } function api_error(int $c, string $m) { api_response($c, ["error" => $m]); }'
        . 'function getFieldById($t, $i, $f) { global $mysqli; return $mysqli->query("SELECT `$f` FROM `$t` WHERE `" . rtrim($t, "s") . "_id` = " . (int) $i)->fetch_row()[0] ?? 0; }'
        . 'function sanitizeInput($v) { global $mysqli; return mysqli_real_escape_string($mysqli, (string) $v); } function logAction(...$a) {} function logPlain($s) { return (string) $s; }'
        . 'require ' . var_export(dirname(__DIR__) . '/api/v1/tasks.php', true) . ';';
    $f0 = tempnam(sys_get_temp_dir(), 'rt6run'); $f = $f0 . '.php'; file_put_contents($f, $code);
    $p = proc_open([PHP_BINARY, '-d', 'mysqli.default_socket=' . rtB_db_socket(), $f], [0 => ['file', $tmp, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); proc_close($p); @unlink($f); @unlink($f0); @unlink($tmp);
    return json_decode($out, true) ?: ['raw' => $out];
};
$r = $patch(['name' => 'renamed', 'milestone_id' => 0, 'label_ids' => []]);   // IT-RT10: what GET shows a restricted caller (hidden milestone null, labels gone)
dsF_ok(($r[0] ?? 0) === 200 && $val("SELECT task_name FROM tasks WHERE task_id = 45") === 'renamed', 'ND-12: sending the task back with the SAME milestone and labels edits it (HTTP ' . ($r[0] ?? '?') . (isset($r['raw']) ? ' ' . substr($r['raw'], 0, 200) : '') . ')');
$r = $patch(['name' => 'again', 'labels' => [], 'milestone_id' => null]);
dsF_ok(($r[0] ?? 0) === 200, 'ND-12: the labels array exactly as GET returns it is accepted too (HTTP ' . ($r[0] ?? '?') . ')');
$r = $patch(['name' => 'x', 'milestone_id' => 32]);
dsF_ok(($r[0] ?? 0) === 403 && ($r[1]['code'] ?? '') === 'project_not_accessible' && (int) $val("SELECT task_milestone_id FROM tasks WHERE task_id = 45") === 32, 'a changed milestone is still refused with project_not_accessible and nothing is saved');
$r = $patch(['name' => 'x', 'label_ids' => [50]]);
dsF_ok(($r[0] ?? 0) === 403 && (int) $val("SELECT COUNT(*) FROM task_label_links WHERE task_id = 45") === 1, 'naming a hidden label is a change: refused');
$r = $patch(['name' => 'x', 'labels' => ['brand new']]);
dsF_ok(($r[0] ?? 0) === 403, 'a new label name is a change: refused');
$r = $patch(['name' => 'plain']);
dsF_ok(($r[0] ?? 0) === 200 && $val("SELECT task_name FROM tasks WHERE task_id = 45") === 'plain', 'control: a plain field edit still works');

// ---------------------------------------------------------------- C: web edit_project_task (SO-9 / SO-10) and the form
$db->query("INSERT INTO users SET user_id = 5, user_name = 'tech_a', user_email = 'a@example.test'");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$run = fn(array $p, int $u = 5, bool $admin = false, array $pre = ['tests/support/rtB_stub_task.php']) => rtB_run('agent/post/task.php', [], $p + ['csrf_token' => 'x'], $u, $admin, $pre);
$r = $run(['edit_project_task' => 1, 'task_id' => 45, 'name' => 'e1', 'milestone_id' => 0, 'labels_present' => 1, 'label_ids' => [50]]);
$fl = $r['flashes'][0] ?? ['', ''];
dsF_ok($fl[0] === 'warning' && str_contains($fl[1], 'not changed'), 'SO-9/10: a posted milestone / label that is dropped is said so (' . $fl[0] . ': ' . $fl[1] . ')');
$r = $run(['edit_project_task' => 1, 'task_id' => 45, 'name' => 'e2']);
$fl = $r['flashes'][0] ?? ['', ''];
dsF_ok($fl[0] === 'success' && !str_contains($fl[1], 'not changed') && (int) $val("SELECT task_milestone_id FROM tasks WHERE task_id = 45") === 32, 'a post without the two fields (what the form now sends) is a plain success and keeps them');
$form = (string) file_get_contents($root . '/includes/project_task_form.php');
dsF_ok(str_contains($form, "array_key_exists('project_hidden', \$tf)") && str_contains($form, 'projectTaskProjectHidden(') && substr_count($form, 'if ($project_hidden)') === 2, 'SO-9/10: the shared task form hides the Labels block and the Milestone select for such a task (a note stands in)');
// render the form for the restricted agent and for an admin
$render = function (int $uid, bool $admin, string $tf = '["project_id" => 12, "task" => $t]') use ($root) {
    $code = '<?php require ' . var_export(__DIR__ . '/support/test_bootstrap.php', true) . '; require ' . var_export(__DIR__ . '/support/rtB_db.php', true) . ';'
        . '$mysqli = rtB_open_db(); $session_user_id = ' . $uid . '; $session_is_admin = ' . ($admin ? 'true' : 'false') . ';'
        . 'function nullable_htmlentities($v) { return htmlentities((string) $v, ENT_QUOTES); } function lookupUserPermission($m) { return 3; }'
        . 'function getFieldById($t, $i, $f) { global $mysqli; return $mysqli->query("SELECT `$f` FROM `$t` WHERE `" . rtrim($t, "s") . "_id` = " . (int) $i)->fetch_row()[0] ?? 0; }'
        . 'require ' . var_export($root . '/includes/access_guard.php', true) . '; require ' . var_export($root . '/includes/project_tasks.php', true) . '; require ' . var_export($root . '/includes/project_task_form.php', true) . ';'
        . '$t = $mysqli->query("SELECT * FROM tasks WHERE task_id = 45")->fetch_assoc(); projectTaskRenderFields($mysqli, ' . $tf . ');';
    $f0 = tempnam(sys_get_temp_dir(), 'rt6form'); $f = $f0 . '.php'; file_put_contents($f, $code);
    $p = proc_open([PHP_BINARY, '-d', 'mysqli.default_socket=' . rtB_db_socket(), $f], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); proc_close($p); @unlink($f); @unlink($f0);
    return $out;
};
$html = $render(5, false);
dsF_ok(!str_contains($html, 'name="milestone_id"') && !str_contains($html, 'ZQB_secret') && !str_contains($html, 'name="label_ids[]"') && str_contains($html, 'name="name"'), 'SO-9/10: the restricted agent\'s task form shows no milestone select, no label picker and none of the other department\'s label names');
// IT-RT8: what task_edit.php / task_detail.php really pass: the project already replaced by 0, plus the flag they computed first
$html = $render(5, false, '["project_id" => 0, "task" => $t, "project_hidden" => true]');
dsF_ok(!str_contains($html, 'name="milestone_id"') && !str_contains($html, 'ZQB_secret') && !str_contains($html, 'name="label_ids[]"') && str_contains($html, 'name="name"'), 'IT-RT8: the modal call shape (project_id 0 + project_hidden) hides the milestone select and label picker too');
foreach (['task_edit', 'task_detail'] as $m) {
    $src = (string) file_get_contents($root . "/agent/modals/project/$m.php");
    dsF_ok(preg_match('/\$task_project_hidden = projectTaskProjectHidden\([^;]*\$ctx\);.*projectTaskVisibleProjectId.*\'project_hidden\' => \$task_project_hidden/s', $src) === 1, "IT-RT8: $m.php works out the hidden flag from the real project before the 0 substitution and passes it");
}
$html = $render(1, true);
dsF_ok(str_contains($html, 'name="milestone_id"') && str_contains($html, 'ZQB_secret'), 'control: an administrator still gets both fields');

// ---------------------------------------------------------------- D: approvals nobody can receive (ND-13 / ND-14)
$db->query("INSERT INTO contacts SET contact_id = 61, contact_name = 'a tech', contact_email = 'a_tech@example.test', contact_technical = 1, contact_billing = 1, contact_client_id = 1");
// IT-RT19: the ask refuses an unvetted recipient: a Contact/Create audit row by a level-3 (administrator) user vets the seeded contact, like one made in the UI
$db->query("INSERT INTO user_roles SET role_id = 991, role_name = 'rt19 seed admin', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 991, user_name = 'rt19 seed admin', user_email = 'rt19admin@example.test', user_role_id = 991");
$db->query("INSERT INTO logs (log_type, log_action, log_description, log_user_id, log_entity_id) VALUES ('Contact', 'Create', 'seed', 991, 61)"); $db->query("UPDATE contacts SET contact_vetted_by = 991, contact_vetted_hash = SHA2(LOWER(TRIM(contact_email)), 256), contact_vetted_at = NOW() WHERE contact_id = 61");   // IT-RT20: the explicit vet
$db->query("INSERT INTO tickets SET ticket_id = 25, ticket_client_id = 1, ticket_project_id = 0, ticket_contact_id = 61, ticket_subject = 'A ticket'");
$db->query("INSERT INTO tasks SET task_id = 46, task_name = 'A checklist', task_ticket_id = 25");
$db->query("INSERT INTO tasks SET task_id = 47, task_name = 'A project task', task_project_id = 11");
$db->query("INSERT INTO projects SET project_id = 13, project_name = 'global project', project_client_id = 0");
$db->query("INSERT INTO tasks SET task_id = 48, task_name = 'global project task', task_project_id = 13");
$appr = fn(int $task, string $scope, string $type, int $u = 1, bool $admin = true) => $run(['add_ticket_task_approver' => 1, 'task_id' => $task, 'approval_scope' => $scope, 'approval_type' => $type, 'recipients_confirm' => 1], $u, $admin);
$n = fn() => (int) $val("SELECT COUNT(*) FROM task_approvals");
mysqli_query($db, "UPDATE settings SET config_smtp_host = 'smtp.example.test' WHERE company_id = 1");   // IT-RT10: the whole section runs with mail on (the no-mail rules have their own block below)
$cases = [[45, 'client', 'technical', 'global ticket, technical'], [45, 'client', 'billing', 'global ticket, billing'], [45, 'client', 'any', 'global ticket, ticket contact (none)'],
    [47, 'client', 'any', 'project-only task, ticket contact'], [48, 'client', 'technical', 'global project task, technical']];
foreach ($cases as [$tk, $sc, $ty, $label]) {
    $b = $n(); $r = $appr($tk, $sc, $ty);
    dsF_ok($n() === $b && ($r['flashes'][0][0] ?? '') === 'error', "ND-13/14: $label: refused, no approval row is written (" . ($r['flashes'][0][1] ?? '') . ')');
}
// IT-RT10: mail is switched on BEFORE the first control (the technical approval below needs a mailable contact or a portal login)
mysqli_query($db, "UPDATE settings SET config_smtp_host = 'smtp.example.test' WHERE company_id = 1");   // mail on; the no-mail portal rules are tested in it_rt9_approval_recipients
$b = $n(); $r = $appr(46, 'client', 'technical'); dsF_ok($n() === $b + 1, 'control: a department ticket\'s technical approval is accepted');
$b = $n(); $r = $appr(46, 'client', 'any'); dsF_ok($n() === $b + 1, 'control: the ticket contact approval is accepted when the ticket has a contact');
$b = $n(); $r = $appr(47, 'client', 'technical'); dsF_ok($n() === $b + 1, 'control: a project-only task of a department may ask that department\'s technical contacts');
$b = $n(); $r = $appr(45, 'internal', 'any'); dsF_ok($n() === $b + 1, 'control: an internal approval on a global ticket is accepted');
// IT-RT10: mail OFF = the approval is answerable only through the portal: an ACTIVE department login, the portal switched on, and (billing) a contact the portal lets open the ticket
mysqli_query($db, "UPDATE settings SET config_smtp_host = '', config_smtp_provider = '', config_client_portal_enable = 1 WHERE company_id = 1");
$db->query("INSERT IGNORE INTO clients SET client_id = 1, client_name = 'rt6 dept'");   // IT-RT11: the portal gate needs a live department row (check_login.php refuses an archived or missing one)
$db->query("INSERT INTO users SET user_id = 70, user_name = 'p70', user_email = 'p70@example.test', user_type = 2, user_status = 1, user_password = 'x'");
$db->query("INSERT INTO users SET user_id = 71, user_name = 'p71', user_email = 'p71@example.test', user_type = 2, user_status = 1, user_password = 'x'");
$db->query("INSERT INTO contacts SET contact_id = 62, contact_name = 'billing only', contact_email = 'b62@example.test', contact_billing = 1, contact_client_id = 1, contact_user_id = 71");
$db->query("INSERT INTO logs (log_type, log_action, log_description, log_user_id, log_entity_id) VALUES ('Contact', 'Create', 'seed', 991, 62)"); $db->query("UPDATE contacts SET contact_vetted_by = 991, contact_vetted_hash = SHA2(LOWER(TRIM(contact_email)), 256), contact_vetted_at = NOW() WHERE contact_id = 62");   // IT-RT20   // IT-RT19: vetted like contact 61
// IT-RT13: asking again SUPERSEDES the older pending approval of the same type (the row count does not grow), so "accepted" is a NEW approval id, not one more row
$nomail = function (string $type, string $label, bool $want) use ($appr, $val) { $b = (int) $val("SELECT COALESCE(MAX(approval_id), 0) FROM task_approvals"); $appr(46, 'client', $type); dsF_ok(((int) $val("SELECT COALESCE(MAX(approval_id), 0) FROM task_approvals") > $b) === $want, "IT-RT10 no mail: $label " . ($want ? 'accepted' : 'refused')); };
$nomail('technical', 'technical, the technical contact has no portal login:', false);
$db->query("UPDATE contacts SET contact_user_id = 70 WHERE contact_id = 61");
$nomail('technical', 'technical, active portal login:', true);
$nomail('billing', 'billing, the ticket\'s own technical+billing contact has a login:', true);
$db->query("UPDATE contacts SET contact_billing = 0 WHERE contact_id = 61");
$nomail('billing', 'billing, only a billing-flagged login that cannot open the ticket (not primary / technical / ticket contact):', false);
$db->query("UPDATE contacts SET contact_billing = 1 WHERE contact_id = 61");
$db->query("UPDATE users SET user_status = 0 WHERE user_id = 70");
$nomail('technical', 'technical, the login is disabled:', false);
$db->query("UPDATE users SET user_status = 1, user_archived_at = NOW() WHERE user_id = 70");
$nomail('any', 'ticket contact, the login is archived:', false);
$db->query("UPDATE users SET user_archived_at = NULL WHERE user_id = 70");
$nomail('any', 'ticket contact with an active login:', true);
$db->query("UPDATE contacts SET contact_user_id = 9999 WHERE contact_id = 61");
$nomail('technical', 'technical, contact_user_id points at no user:', false);
$db->query("UPDATE contacts SET contact_user_id = 70 WHERE contact_id = 61");
mysqli_query($db, "UPDATE settings SET config_client_portal_enable = 0 WHERE company_id = 1");
$nomail('technical', 'technical, the client portal is switched off:', false);
$nomail('any', 'ticket contact, the client portal is switched off:', false);
mysqli_query($db, "UPDATE settings SET config_client_portal_enable = 1 WHERE company_id = 1");
$nomail('technical', 'technical again with the portal on:', true);
mysqli_query($db, "UPDATE settings SET config_smtp_host = 'smtp.example.test' WHERE company_id = 1");
$src = (string) file_get_contents($root . '/agent/post/task.php');
dsF_ok(str_contains($src, '$project_only_task = $ticket_id < 1;') && str_contains($src, 'project_details.php?project_id=$approval_project_id'), 'ND-14: a project-only task\'s mail is built from the project and the task, not "[0] - " and ticket 0');

// ---------------------------------------------------------------- E: link_ticket_to_project (ND-15)
$db->query("DELETE FROM tickets WHERE ticket_id IN (31,32,33,34)");
$db->query("INSERT INTO tickets SET ticket_id = 31, ticket_client_id = 1, ticket_project_id = 0, ticket_subject = 'A free'");
$db->query("INSERT INTO tickets SET ticket_id = 32, ticket_client_id = 2, ticket_project_id = 0, ticket_subject = 'B free'");
$db->query("INSERT INTO tickets SET ticket_id = 33, ticket_client_id = 0, ticket_project_id = 12, ticket_subject = 'global in B project'");
$db->query("INSERT INTO tickets SET ticket_id = 34, ticket_client_id = 0, ticket_project_id = 0, ticket_subject = 'global free'");
$link = fn(array $ids, int $pid, int $u = 5, bool $admin = false) => rtB_run('agent/post/project.php', [], ['link_ticket_to_project' => 1, 'project_id' => $pid, 'tickets' => $ids, 'csrf_token' => 'x'], $u, $admin, ['tests/support/rtB_stub_task.php']);
$pj = fn(int $t) => (int) $val("SELECT ticket_project_id FROM tickets WHERE ticket_id = $t");
$link([33], 11); dsF_ok($pj(33) === 12, 'ND-15: a global ticket that sits in another department\'s project is NOT moved out of it by a Dept-A agent');
$link([32], 11, 1, true); dsF_ok($pj(32) === 0, 'ND-15: even an administrator cannot link a Dept B ticket into a Dept A project');
$link([31, 32], 11); dsF_ok($pj(31) === 0 && $pj(32) === 0, 'ND-15: one bad ticket in the batch links nothing');
$link([31], 11); dsF_ok($pj(31) === 11, 'control: a free ticket of the project\'s own department is linked');
$link([34], 11); dsF_ok($pj(34) === 0, 'a global ticket is not linked into a department project (the rule edit_ticket applies)');
$link([32], 13, 1, true); dsF_ok($pj(32) === 13, 'control: any department\'s ticket can join a company-wide project');
$modal = (string) file_get_contents($root . '/agent/modals/project/project_link_ticket.php');
dsF_ok(str_contains($modal, "clientAccessScopeSql('ticket_client_id')") && str_contains($modal, 'AND ticket_client_id = $project_client_id'), 'ND-15: the picker lists only the project\'s department and the agent\'s own departments');

// ---------------------------------------------------------------- F: edit_ticket keeps the project (ND-16)
$ticketSrc = (string) file_get_contents($root . '/agent/post/ticket.php');
dsF_ok(str_contains($ticketSrc, "\$project_id = array_key_exists('project_id', \$_POST) && \$_POST['project_id'] !== 'keep' ? intval(\$_POST['project_id']) : \$current_project_id;") && str_contains($ticketSrc, 'if ($project_id !== $current_project_id && ticketProjectOutsideClient('), 'ND-16: edit_ticket keeps the current project when the form has no project field, and does not re-judge an unchanged link');
$editModal = (string) file_get_contents($root . '/agent/modals/ticket/ticket_edit.php');
dsF_ok(str_contains($editModal, '$project_id > 0 && !$project_listed') && str_contains($editModal, 'Linked project (another department)'), 'ND-16: the edit form keeps a link to another department\'s project selected (name not shown)');

// ---------------------------------------------------------------- G: project_details milestone totals (ND-17)
$pd = (string) file_get_contents($root . '/agent/project_details.php');
dsF_ok(preg_match('~\$ms_totals\[intval\(\$ms_r\[.m.\]\)\]~', $pd) === 1 && str_contains($pd, "\$ms_total = \$ms_totals[\$ms_id]['n']") && str_contains($pd, '$all_tasks_estimate_minutes / 60'), 'ND-17: milestone progress and the estimated-hours fallback use totals over every task of the project');
if (preg_match('~\$ms_q = mysqli_query\(\$mysqli, "(SELECT tasks\.task_milestone_id.*?GROUP BY tasks\.task_milestone_id)"\);~s', $pd, $mm) === 1) {
    $r = $db->query(str_replace('$project_id', '11', $mm[1]))->fetch_all(MYSQLI_ASSOC);
    $t = array_column($r, null, 'm');
    dsF_ok((int) ($t[31]['n'] ?? 0) === 2 && (int) ($t[31]['done'] ?? 0) === 1, 'ND-17: the milestone totals query counts the other department\'s open task (1 of 2 done, not 1 of 1)');
} else { dsF_ok(false, 'ND-17: the milestone totals query was not found'); }

// ---------------------------------------------------------------- H: logAction does not double-escape the agent's name (ND-19)
$tok = token_get_all((string) file_get_contents($root . '/functions.php'));
foreach (['rivetLogClockSql', 'logOneLine', 'logDescriptionStored', 'logAction'] as $fn) { rtB_load_functions($root . '/functions.php', [$fn]); }
if (!function_exists('mb_scrub')) { function mb_scrub($s, $e = null) { return $s; } }
$mysqli = $db;
$session_name = mysqli_real_escape_string($db, "Tech O'All");   // what load_user_session.php stores: sanitizeInput()'d
$session_ip = '127.0.0.1'; $session_user_agent = 'x'; $session_user_id = 0;
$db->query("DELETE FROM logs");
logAction('Ticket', 'Edit', "$session_name removed asset Bob's PC from ticket TCK-1");
$d = (string) $val("SELECT log_description FROM logs ORDER BY log_id DESC LIMIT 1");
dsF_ok($d === "Tech O'All removed asset Bob's PC from ticket TCK-1", 'ND-19: the agent\'s name is stored once-escaped, no literal backslash (' . $d . ')');
logAction('Ticket', 'Edit', "plain description with no name O'Brien");
$d = (string) $val("SELECT log_description FROM logs ORDER BY log_id DESC LIMIT 1");
dsF_ok($d === "plain description with no name O'Brien", 'control: other descriptions are unchanged');

foreach ($tables as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
