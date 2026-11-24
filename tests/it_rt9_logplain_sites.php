<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT9 lane C: audit-log descriptions of ticket/task handlers carry the plain name (no doubled backslash). Real logAction rows + a static check of the call sites. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m; $mysqli = $m;
define('FROM_API', 1);
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.237' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$GLOBALS['session_user_agent'] = 'x'; $GLOBALS['session_user_id'] = 0; $GLOBALS['session_ip'] = '127.0.0.1'; $GLOBALS['session_name'] = 'Tester';
mysqli_query($m, "INSERT INTO projects SET project_name = 'R9 O\\'Brien \\\\ Co', project_client_id = 0, project_prefix = 'R', project_number = 9");
$pid = (int) mysqli_insert_id($m);
$once = (string) getFieldById('projects', $pid, 'project_name');   // escaped once, as the handlers get it
$twice = sanitizeInput($once);                                       // the shape edit_ticket_project had
mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE 'R9LOG%'");
logAction('Ticket', 'Edit', 'R9LOG old ' . $twice);
logAction('Ticket', 'Edit', 'R9LOG new ' . logPlain($once));
logAction('Task', 'Edit', 'R9LOG task ' . logPlain(sanitizeInput("Bob's \\ task")));
$row = fn(string $like) => (string) (mysqli_fetch_row(mysqli_query($m, "SELECT log_description FROM logs WHERE log_description LIKE '$like' ORDER BY log_id DESC LIMIT 1"))[0] ?? '');
itrtOk(row_ok($row('R9LOG new%'), "R9LOG new R9 O'Brien \\ Co"), 'A1: the project name is logged plain (' . $row('R9LOG new%') . ')');
itrtOk($row('R9LOG old%') !== "R9LOG old R9 O'Brien \\ Co", 'A2: control: the double-escaped shape is what used to be written (' . $row('R9LOG old%') . ')');
itrtOk(row_ok($row('R9LOG task%'), "R9LOG task Bob's \\ task"), 'A3: a task name is logged plain (' . $row('R9LOG task%') . ')');
function row_ok(string $a, string $b): bool { return $a === $b; }
foreach (['agent/post/ticket.php' => 2, 'api/v1/tasks.php' => 5] as $f => $n) {
    $c = preg_match_all('/logAction\([^;]*logPlain\(/', (string) file_get_contents("$root/$f"));
    itrtOk($c >= $n, "B: $f logs its names through logPlain at $c call sites (>= $n)");
}
mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE 'R9LOG%'");
mysqli_query($m, "DELETE FROM projects WHERE project_id = $pid");
itrtDone();
