<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT12 lane A: api/v1/tasks.php read -> modify -> write round trip. (1) a task with NO status (web-created checklist tasks) is shown as status null and the whole object
 * can be PATCHed back (it answered 400 'status must be one of'); (2) the labels {id, name, color} of GET sent back keep the GLOBAL label (it was looked up by name in the
 * task's project scope only and became a project-local duplicate on every round trip). Real API over HTTP, scratch DB, Redis down. */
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
$tbls = ['task_label_links', 'task_labels', 'tasks', 'tickets', 'project_milestones', 'projects'];
foreach ($tbls as $tb) { mysqli_query($m, "DELETE FROM $tb"); }
mysqli_query($m, "INSERT INTO clients SET client_id = 1, client_name = 'R12 Dept A' ON DUPLICATE KEY UPDATE client_name = client_name");
mysqli_query($m, "INSERT INTO projects SET project_id = 40, project_name = 'A project', project_client_id = 1, project_prefix = 'P', project_number = 1");
mysqli_query($m, "INSERT INTO task_labels SET label_id = 51, label_name = 'global_label', label_color = '#206bc4', label_project_id = NULL");
mysqli_query($m, "INSERT INTO tasks SET task_id = 101, task_name = 'web task', task_project_id = 40");   // no task_status: NULL, as the web creates them
mysqli_query($m, "INSERT INTO task_label_links SET task_id = 101, label_id = 51");
$cl = \ITFlow\Integration\IntegrationAuth::createClient($m, 'R12 tasks', null, ['api:tasks:read', 'api:tasks:write'], '', null, 1, false, [1]);
[$port, $proc] = itrtStartServer($root . '/tests/support/oidc_router.php', ['RIVETIT_RL_LOCAL_DIR' => (string) getenv('RIVETIT_RL_LOCAL_DIR')], $root);
$b = "http://127.0.0.1:$port";
$tok = json_decode(itrtHttp($b . '/api/v1/oauth/token', 'POST', http_build_query(['grant_type' => 'client_credentials', 'client_id' => $cl['client_uid'], 'client_secret' => $cl['secret']]), ['Content-Type: application/x-www-form-urlencoded'])['body'], true)['access_token'] ?? '';
$api = fn(string $meth, string $path, $body = null) => (function ($r) { return [$r['code'], json_decode($r['body'], true)]; })(itrtHttp($b . '/api/v1/' . $path, $meth, $body === null ? null : json_encode($body), ['Authorization: Bearer ' . $tok, 'Content-Type: application/json']));
[$st, $got] = $api('GET', 'tasks/101');
itrtOk($st === 200 && array_key_exists('status', (array) $got) && $got['status'] === null, 'A0: GET shows the web-created task with status null (' . $st . ')');
[$stL] = $api('PATCH', 'tasks/101', ['labels' => $got['labels'] ?? []]);   // the labels alone, as GET shows them
$dup0 = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM task_labels WHERE label_name = 'global_label'"))[0];
itrtOk($stL === 200 && $dup0 === 1, "A0b: the labels of GET sent back alone: 200 and no project-local duplicate of the global label ($stL, $dup0 label rows; it was 2)");
[$st, $j] = $api('PATCH', 'tasks/101', $got);
itrtOk($st === 200, "A1: the whole GET object PATCHed back is accepted ($st " . ($st === 200 ? '' : json_encode($j)) . '; it was 400 status must be one of)');
$dup = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM task_labels WHERE label_name = 'global_label'"))[0];
itrtOk($dup === 1, "B1: the GET labels sent back did not create a project-local duplicate of the global label ($dup label rows; it was 2)");
$names = array_map(fn($l) => $l['name'], (array) ($j['labels'] ?? []));
itrtOk($names === ['global_label'], 'B2: the task still carries the global label (' . json_encode($names) . ')');
[$st, $j] = $api('PATCH', 'tasks/101', ['labels' => [['name' => 'brand new']]]);
$names = array_map(fn($l) => $l['name'], (array) ($j['labels'] ?? []));
itrtOk($st === 200 && $names === ['brand new'], 'B3: a plain name still creates / selects by name (' . json_encode($names) . ')');
[$st] = $api('PATCH', 'tasks/101', ['status' => 'Nonsense']);
itrtOk($st === 400, "B4: a real but invalid status is still refused ($st)");
@proc_terminate($proc);
foreach ($tbls as $tb) { mysqli_query($m, "DELETE FROM $tb"); }
itrtDone();
