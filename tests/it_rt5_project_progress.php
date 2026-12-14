<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT5: project_details.php computes progress and the Close condition over ALL of a project's tickets/tasks, not the department-visible subset;
 * ticket.php hides a project of a department the viewer cannot open. Scratch DB: the page's own count queries (taken from the source) run on seeded rows. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db(); $GLOBALS['mysqli'] = $db;
$src = (string) file_get_contents($root . '/agent/project_details.php');
foreach (['tickets', 'tasks', 'projects', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t WHERE " . ['tickets' => 'ticket_id', 'tasks' => 'task_id', 'projects' => 'project_id', 'user_client_permissions' => 'user_id'][$t] . ' >= 880000'); }
$db->query("INSERT INTO projects SET project_id = 880001, project_name = 'rt5 A', project_client_id = 1");
$db->query("INSERT INTO tickets SET ticket_id = 880010, ticket_client_id = 1, ticket_project_id = 880001, ticket_subject = 'A closed', ticket_closed_at = NOW()");
$db->query("INSERT INTO tickets SET ticket_id = 880011, ticket_client_id = 2, ticket_project_id = 880001, ticket_subject = 'B open'");
$db->query("INSERT INTO tasks SET task_id = 880020, task_name = 'on B ticket', task_ticket_id = 880011");
$db->query("INSERT INTO tasks SET task_id = 880021, task_name = 'proj task done', task_project_id = 880001, task_completed_at = NOW()");
// the page's two aggregate queries, lifted from the source with $project_id substituted
dsF_ok(preg_match('~SELECT COUNT\(\*\) AS n, SUM\(ticket_closed_at IS NOT NULL\) AS closed.*?FROM tickets WHERE ticket_project_id = \$project_id"~', $src, $m1) === 1
    && preg_match('~SELECT COUNT\(\*\) AS n, SUM\(tasks\.task_completed_at IS NOT NULL\) AS done FROM tasks\s+LEFT JOIN tickets.*?\$project_id\)"~s', $src, $m2) === 1, 'the page counts tickets and tasks with unscoped aggregate queries');
$q = fn(string $m) => $db->query(str_replace('$project_id', '880001', rtrim(substr($m, 0, -1))))->fetch_assoc();
$t = $q($m1[0]); $k = $q($m2[0]);
dsF_ok((int) $t['n'] === 2 && (int) $t['closed'] === 1, 'ticket totals include the other department\'s open ticket (1 / 2 closed, not 1 / 1)');
dsF_ok((int) $k['n'] === 2 && (int) $k['done'] === 1, 'task totals include the task on the other department\'s ticket');
dsF_ok(!preg_match('~\$ticket_count\s*=\s*mysqli_num_rows~', $src) && str_contains($src, '$ticket_count_visible = mysqli_num_rows($sql_tickets)'), 'only the visible-rows count comes from the scoped list query');
dsF_ok(preg_match('~\$task_scope_snippet\s*\n\s*ORDER BY task_order~', $src) === 1, 'the listed task rows are still department-scoped');
$tk = (string) file_get_contents($root . '/agent/ticket.php');
dsF_ok(str_contains($tk, 'projectTaskVisibleProjectId($mysqli, intval($session_user_id)') && strpos($tk, 'projectTaskVisibleProjectId') < strpos($tk, '$project_name = nullable_htmlentities'), 'ticket.php resolves the project through projectTaskVisibleProjectId before using it (project card hidden for another department)');
function getFieldById($t, $id, $f) { return $GLOBALS['mysqli']->query("SELECT `$f` FROM `$t` WHERE `" . rtrim($t, "s") . "_id` = " . (int) $id)->fetch_row()[0] ?? 0; }
require_once $root . '/includes/access_guard.php'; require_once $root . '/includes/project_tasks.php';
$db->query("INSERT INTO user_client_permissions SET user_id = 880005, client_id = 2");
dsF_ok(projectTaskVisibleProjectId($db, 880005, false, 880001) === 0 && projectTaskVisibleProjectId($db, 880005, true, 880001) === 880001, 'projectTaskVisibleProjectId: a Dept-B-only agent gets 0 for the Dept A project, an admin gets it');
foreach (['tickets', 'tasks', 'projects', 'user_client_permissions'] as $tb) { $db->query("DELETE FROM $tb WHERE " . ['tickets' => 'ticket_id', 'tasks' => 'task_id', 'projects' => 'project_id', 'user_client_permissions' => 'user_id'][$tb] . ' >= 880000'); }
dsF_done();
