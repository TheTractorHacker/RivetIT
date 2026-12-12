<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT16 lane A: PATCH /api/v1/tasks/{id} {name} renamed a task that has a client approval (pending or answered) with a token below Service Desk level 3, which
 * agent/post/task.php edit_project_task already refuses: the customer approved one wording and the task completed under another. Real API over HTTP, scratch DB, Redis down. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m; $mysqli = $m;
define('FROM_API', 1);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$GLOBALS['session_user_agent'] = 'x'; $GLOBALS['session_user_id'] = 0;
foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/*/*') as $f) { @unlink($f); }
foreach (['task_approvals', 'tasks', 'tickets', 'projects'] as $tb) { mysqli_query($m, "DELETE FROM $tb"); }
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'Task' AND log_description LIKE 'API tried to rename task %'");
mysqli_query($m, "INSERT INTO clients SET client_id = 1, client_name = 'R16 Dept A' ON DUPLICATE KEY UPDATE client_name = client_name");
mysqli_query($m, "INSERT INTO projects SET project_id = 40, project_name = 'A project', project_client_id = 1, project_prefix = 'P', project_number = 1");
mysqli_query($m, "INSERT INTO tasks SET task_id = 201, task_name = 'Reboot the print server', task_project_id = 40");
mysqli_query($m, "INSERT INTO tasks SET task_id = 202, task_name = 'Plain task', task_project_id = 40");
mysqli_query($m, "INSERT INTO task_approvals SET approval_task_id = 201, approval_scope = 'client', approval_status = 'approved', approval_type = 'any'");
$cl = \ITFlow\Integration\IntegrationAuth::createClient($m, 'R16 tasks', null, ['api:tasks:read', 'api:tasks:write'], '', null, 1, false, [1]);
[$port, $proc] = itrtStartServer($root . '/tests/support/oidc_router.php', ['RIVETIT_RL_LOCAL_DIR' => (string) getenv('RIVETIT_RL_LOCAL_DIR')], $root);
$b = "http://127.0.0.1:$port";
$tok = json_decode(itrtHttp($b . '/api/v1/oauth/token', 'POST', http_build_query(['grant_type' => 'client_credentials', 'client_id' => $cl['client_uid'], 'client_secret' => $cl['secret']]), ['Content-Type: application/x-www-form-urlencoded'])['body'], true)['access_token'] ?? '';
$api = fn(string $meth, string $path, $body = null) => (function ($r) { return [$r['code'], json_decode($r['body'], true)]; })(itrtHttp($b . '/api/v1/' . $path, $meth, $body === null ? null : json_encode($body), ['Authorization: Bearer ' . $tok, 'Content-Type: application/json']));
$name = fn(int $id) => (string) mysqli_fetch_row(mysqli_query($m, "SELECT task_name FROM tasks WHERE task_id = $id"))[0];
[$st] = $api('PATCH', 'tasks/201', ['name' => 'Wipe the finance file server']);
itrtOk($st === 403 && $name(201) === 'Reboot the print server', "T1: renaming a task that has a client approval is refused for a level-2 token (status $st, name '" . $name(201) . "')");
$refRows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type = 'Task' AND log_description LIKE 'API tried to rename task %(refused)'"))[0];
itrtOk($refRows >= 1, "T1b: IT-RT17: the refusal leaves its audit row (it was rolled back with the transaction; $refRows)");
[$st] = $api('PATCH', 'tasks/201', ['name' => 'Reboot the print server', 'progress' => 10]);
itrtOk($st === 200, "T2: a PATCH that keeps the same name (a GET object sent back) is accepted ($st)");
[$st] = $api('PATCH', 'tasks/202', ['name' => 'Renamed plain task']);
itrtOk($st === 200 && $name(202) === 'Renamed plain task', "T3: a task WITHOUT a client approval is renamed as before ($st)");
[$st] = $api('PATCH', 'tasks/201', ['progress' => 50]);
itrtOk($st === 200, "T4: other fields of the approved task are still writable ($st)");
foreach (['task_approvals', 'tasks', 'projects'] as $tb) { mysqli_query($m, "DELETE FROM $tb"); }
@proc_terminate($proc);
itrtDone();
