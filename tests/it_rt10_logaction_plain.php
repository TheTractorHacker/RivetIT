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
mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE 'R10LOG%'");
itrtDone();
