<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT10: logAction() stores a sanitizeInput()'d value (ticket, task, project, contact, asset, vendor names) in the audit log as plain text, whether or not the call site wrapped it in logPlain(). */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m; $mysqli = $m;
define('FROM_API', 1);
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.237' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$GLOBALS['session_user_agent'] = 'x'; $GLOBALS['session_user_id'] = 0; $GLOBALS['session_ip'] = '127.0.0.1'; $GLOBALS['session_name'] = 'Tester';
mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE 'R10LOG%'");
$subject = sanitizeInput("O'Neil's \"quoted\" printer");        // what agent/post/ticket.php interpolates (ticket_subject, asset_name, vendor_name, ...)
logAction('Ticket', 'Edit', "R10LOG ticket $subject updated");
logAction('Task', 'Edit', "R10LOG task $subject for " . sanitizeInput("D'Arcy"));
logAction('Asset', 'Edit', 'R10LOG raw ' . "Raw O'Brien");        // a raw value (no escaping before): still plain
logAction('Asset', 'Edit', 'R10LOG unc \\\\server\\share');       // no escaped quote in it: a raw UNC path is left as it is
logAction('Ticket', 'Edit', 'R10LOG plain ' . logPlain($subject)); // a call site that already uses logPlain
$row = fn(string $like) => (string) (mysqli_fetch_row(mysqli_query($m, "SELECT log_description FROM logs WHERE log_description LIKE '$like' ORDER BY log_id DESC LIMIT 1"))[0] ?? '');
itrtOk($row('R10LOG ticket%') === "R10LOG ticket O'Neil's \"quoted\" printer updated", 'A1: an unwrapped sanitizeInput value is logged plain (' . $row('R10LOG ticket%') . ')');
itrtOk($row('R10LOG task%') === "R10LOG task O'Neil's \"quoted\" printer for D'Arcy", 'A2: two escaped values in one description are both plain (' . $row('R10LOG task%') . ')');
itrtOk($row('R10LOG raw%') === "R10LOG raw Raw O'Brien", 'A3: a raw value with an apostrophe is stored as it is');
itrtOk($row('R10LOG unc%') === 'R10LOG unc \\\\server\\share', 'A4: a description with no escaped quote keeps its backslashes (' . $row('R10LOG unc%') . ')');
itrtOk($row('R10LOG plain%') === "R10LOG plain O'Neil's \"quoted\" printer", 'A5: a call site that already used logPlain is unchanged (' . $row('R10LOG plain%') . ')');
// IT-RT11: no per-description guessing. Raw text next to (or instead of) escaped text is never turned into control characters or halved.
logAction('Task', 'Edit', 'R10LOG mix it\'s a \\\' mix');                                  // a bare quote and an escaped one: mixed, stored as it is
logAction('Task', 'Edit', 'R10LOG ctl x\\\'\\nForged\\0z\\Zq\\r');                         // literal backslash-n / -0 / -Z / -r next to an escaped quote
logAction('Task', 'Edit', 'R10LOG json API says {\\"err\\":1} on C:\\new\\temp');          // JSON-in-a-subject: quotes undone, \n and \t left as typed
logAction('Task', 'Edit', 'R10LOG uncB \\\\fs01\\new-share for ' . sanitizeInput("O'Neil")); // a raw UNC path beside an escaped name keeps every backslash
logAction('Task', 'Edit', 'R10LOG bs ' . sanitizeInput('C:\\Temp share'));                  // a backslash-only value is left as it was (no quote to trigger anything)
itrtOk($row('R10LOG mix%') === 'R10LOG mix it\'s a \\\' mix', 'B1: a description with a bare and an escaped quote is stored unchanged (' . $row('R10LOG mix%') . ')');
itrtOk($row('R10LOG ctl%') === 'R10LOG ctl x\'\\nForged\\0z\\Zq\\r', 'B2: literal \\n \\0 \\Z \\r typed next to an escaped quote stay literal (no CR/LF/NUL/0x1a): ' . json_encode($row('R10LOG ctl%')));
itrtOk(!preg_match('/[\x00-\x09\x0b-\x1f]/', $row('R10LOG ctl%')), 'B3: no control byte reached the log row');
itrtOk($row('R10LOG json%') === 'R10LOG json API says {"err":1} on C:\\new\\temp', 'B4: escaped double quotes undone, \\n and \\t of a Windows path untouched: ' . $row('R10LOG json%'));
itrtOk($row('R10LOG uncB%') === 'R10LOG uncB \\\\fs01\\new-share for O\'Neil', 'B5: a raw UNC path beside an escaped name keeps its backslashes: ' . $row('R10LOG uncB%'));
itrtOk($row('R10LOG bs%') === 'R10LOG bs C:\\\\Temp share', 'B6: a backslash-only escaped value is left as the escaped text (cosmetic, as before IT-RT10): ' . $row('R10LOG bs%'));
// IT-RT11: the two approval handlers logged the task name through nullable_htmlentities (an apostrophe was stored as &#039;): they log the raw name now
foreach (['client/post.php', 'guest/guest_post.php'] as $f) {
    $src = (string) file_get_contents("$root/$f");
    preg_match_all('/logAction\("Task", "Edit", [^\n]*approved task[^\n]*\n/', $src, $mm);
    itrtOk($mm[0] !== [] && !preg_grep('/\$task_name\b/', $mm[0]), "C1: $f logs the raw task name, not the htmlentities'd \$task_name");
}
logAction('Task', 'Edit', 'R10LOG appr Contact ' . logPlain(sanitizeInput("o'neil@example.test")) . " approved task Bob's \\ task (approval 1)");
itrtOk($row('R10LOG appr%') === "R10LOG appr Contact o'neil@example.test approved task Bob's \\ task (approval 1)", 'C2: an approval log line with an apostrophe e-mail and a raw task name is stored as typed: ' . $row('R10LOG appr%'));
mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE 'R10LOG%'");
itrtDone();
