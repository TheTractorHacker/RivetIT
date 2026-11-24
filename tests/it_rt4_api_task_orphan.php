<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT4 (round-3 new defect 63): api_task_context() refused an orphan task (its ticket/project is gone) to administrators too, unlike the web rule
 * (taskEnforceAccess): an admin token must be able to read and DELETE an orphan, a non-admin gets 404. The real function and the real projectTaskContext()
 * run against the scratch DB; the API plumbing (api_error and the department-scope checks) is stubbed. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db(); $mysqli = $db; $GLOBALS['mysqli'] = $db;
class RtApiErr extends RuntimeException { public function __construct(public int $status, string $m) { parent::__construct($m); } }
function api_error(int $status, string $msg): never { throw new RtApiErr($status, $msg); }
function api_client_scope_or_internal_ok($c): bool { return true; }
function api_client_scope_ok($c): bool { return true; }
function api_internal_records_ok(): bool { return true; }
function api_mobile_is_admin(): bool { return projectTaskUserIsAdmin($GLOBALS['mysqli'], intval($GLOBALS['api_user_id'] ?? 0)); }
function getFieldById($t, $id, $f) { return 0; }
require_once $root . '/includes/project_tasks.php';
require_once $root . '/includes/project_task_extras.php';
// the function pulls includes/api_mobile.php relative to its own file; the stubs above stand in for it
$fnSrc = preg_replace('~^\s*//.*$~m', '', dsF_function_source($root . '/api/v1/tasks.php', 'api_task_context'));
$fnSrc = preg_replace('~require_once __DIR__ \. \'/includes/api_mobile\.php\';~', '', (string) $fnSrc);
eval($fnSrc);
foreach (['tasks', 'tickets', 'users'] as $t) { $db->query("DELETE FROM $t WHERE " . ['tasks' => 'task_id', 'tickets' => 'ticket_id', 'users' => 'user_id'][$t] . ' >= 880000'); }
// IT-RT5: own role rows (a fresh scratch schema has none), so the admin/non-admin split does not depend on seeded data
$db->query("DELETE FROM user_roles WHERE role_id >= 880000");
$db->query("INSERT INTO user_roles SET role_id = 880003, role_name = 'rt5 admin', role_is_admin = 1");
$db->query("INSERT INTO user_roles SET role_id = 880040, role_name = 'rt5 tech', role_is_admin = 0");
$db->query("INSERT INTO users SET user_id = 880001, user_name = 'rt4 admin', user_email = 'rt4a@example.test', user_password = 'x', user_role_id = 880003");
$db->query("INSERT INTO users SET user_id = 880002, user_name = 'rt4 tech', user_email = 'rt4t@example.test', user_password = 'x', user_role_id = 880040");
$db->query("INSERT INTO tasks SET task_id = 880010, task_name = 'orphan', task_ticket_id = 889999, task_project_id = 0");
$db->query("INSERT INTO tickets SET ticket_id = 880020, ticket_subject = 'real', ticket_client_id = 0");
$db->query("INSERT INTO tasks SET task_id = 880011, task_name = 'real', task_ticket_id = 880020, task_project_id = 0");
$call = function (int $uid, int $task): array {
    $GLOBALS['api_user_id'] = $uid;
    try { $c = api_task_context($GLOBALS['mysqli'], $task); return [200, $c]; } catch (RtApiErr $e) { return [$e->status, null]; }
};
[$st, $ctx] = $call(880001, 880010);
dsF_ok($st === 200 && !empty($ctx['orphan']), 'an administrator token reaches an orphan task (was 404)');
[$st] = $call(880002, 880010);
dsF_ok($st === 404, 'a non-administrator token still gets 404 for an orphan task');
[$st] = $call(880002, 880011);
dsF_ok($st === 200, 'a task with a real ticket is reachable by the non-administrator (control)');
[$st] = $call(880001, 880099);
dsF_ok($st === 404, 'a task that does not exist is 404 for everyone');
$src = (string) file_get_contents($root . '/api/v1/tasks.php');
dsF_ok(substr_count($src, 'api_task_context($mysqli') >= 3, 'the orphan rule is in the one shared function every task route calls');
$db->query("DELETE FROM tasks WHERE task_id >= 880000"); $db->query("DELETE FROM tickets WHERE ticket_id >= 880000"); $db->query("DELETE FROM users WHERE user_id >= 880000"); $db->query("DELETE FROM user_roles WHERE role_id >= 880000");
dsF_done();
