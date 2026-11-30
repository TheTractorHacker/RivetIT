<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT8-logaction-escape: names that went through sanitizeInput() reach the log description once-escaped (no literal backslash). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$GLOBALS['mysqli'] = $db;
$root = dirname(__DIR__);
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
foreach (['rivetLogClockSql', 'logOneLine', 'logDescriptionStored', 'logAction', 'logPlain'] as $fn) { rtB_load_functions($root . '/functions.php', [$fn]); }
if (!function_exists('mb_scrub')) { function mb_scrub($s, $e = null) { return $s; } }
$mysqli = $db; $session_name = 'Tech'; $session_ip = '127.0.0.1'; $session_user_agent = 'x'; $session_user_id = 0;

foreach (["Bob's task", 'say "hi"', 'C:\\temp\\new', "line\nbreak", ''] as $raw) {
    $esc = mysqli_real_escape_string($db, $raw);
    dsF_ok(logPlain($esc) === $raw, 'logPlain undoes mysqli_real_escape_string for ' . json_encode($raw));
    $db->query("DELETE FROM logs");
    logAction('Task', 'Edit', "$session_name edited task " . logPlain($esc));
    $d = (string) $val("SELECT log_description FROM logs ORDER BY log_id DESC LIMIT 1");
    dsF_ok($d === "Tech edited task " . preg_replace('/[\x00-\x08\x0a-\x1f\x7f]/', ' ', $raw), 'stored once (IT-RT12: a control character becomes a space), matching the typed name for ' . json_encode($raw) . ' (got ' . json_encode($d) . ')');
}
$db->query("DELETE FROM logs");
logAction('Task', 'Edit', "Tech edited task " . mysqli_real_escape_string($db, "Bob's task"));
dsF_ok((string) $val("SELECT log_description FROM logs ORDER BY log_id DESC LIMIT 1") === "Tech edited task Bob's task", 'IT-RT10: logAction puts a description with an escaped quote back to plain once');

// IT-RT12: round trips of RAW typed text through logAction(). A bare quote means the text is raw (or mixed): stored exactly as typed, backslashes included. The one ambiguous shape,
// a raw backslash-quote with NO bare quote (it\'s), is indistinguishable from an escaped it's: it is stored as it's (the backslash is lost). Documented here so a change in either
// direction is noticed; call sites that need exact control wrap their escaped values in logPlain().
$logOf = function (string $d) use ($db, $val): string { $db->query("DELETE FROM logs"); logAction('Task', 'Edit', $d); return (string) $val("SELECT log_description FROM logs ORDER BY log_id DESC LIMIT 1"); };
dsF_ok($logOf("raw it's fine") === "raw it's fine", 'RT12: a raw bare quote is stored as typed');
dsF_ok($logOf("raw it\\'s and a 'bare' one") === "raw it\\'s and a 'bare' one", 'RT12: text with a bare quote AND a backslash-quote is stored exactly as typed');
dsF_ok($logOf('raw C:\\temp\\new') === 'raw C:\\temp\\new', 'RT12: a raw path with backslashes and no quotes is stored as typed');
dsF_ok($logOf("raw it\\'s") === "raw it's", 'RT12 (documented limitation): a raw backslash-quote with no bare quote reads as an escaped quote and loses its backslash');
dsF_ok($logOf("x\\'\\nForged") === "x'\\nForged", 'RT12: an escaped quote is undone but a typed \\n is never turned into a line feed');

// the handlers wrap their sanitizeInput() values
foreach (['agent/post/task.php', 'agent/post/project.php'] as $f) {
    $src = (string) file_get_contents("$root/$f");
    preg_match_all('/logAction\([^\n]*\$(task_name|project_name|milestone_name|ticket_subject)\b[^\n]*\n/', $src, $m);
    $bare = array_filter($m[0], fn($l) => !str_contains($l, 'logPlain(') && !str_contains($l, 'approved task'));
    dsF_ok(!$bare, "$f: every logAction that names a task, project, milestone or ticket subject goes through logPlain()" . ($bare ? ' [' . trim(reset($bare)) . ']' : ''));
}
// end to end: rename a task to Bob's task through the real handler
$db->query("DELETE FROM tasks"); $db->query("DELETE FROM tickets"); $db->query("DELETE FROM projects"); $db->query("DELETE FROM logs");
$db->query("INSERT INTO projects SET project_id = 11, project_name = 'P', project_client_id = 0");
$db->query("INSERT INTO tasks SET task_id = 3, task_name = 'old', task_project_id = 11");
$r = rtB_run('agent/post/task.php', [], ['edit_project_task' => 1, 'task_id' => 3, 'name' => "Bob's task", 'csrf_token' => 'x'], 1, true, ['tests/support/rtB_stub_task.php']);
$d = (string) ($r['logs'][0][3] ?? '');
dsF_ok(str_contains($d, "edited task Bob's task") && !str_contains($d, '\\'), 'edit_project_task logs the name with no literal backslash (' . json_encode($d) . ')');
$db->query("DELETE FROM tasks"); $db->query("DELETE FROM projects"); $db->query("DELETE FROM logs");
dsF_done();
