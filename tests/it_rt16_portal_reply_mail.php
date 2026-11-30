<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (tests/redis_isolation_scan.php requires it as the first statement)
/* IT-RT16 lane A: client/post.php add_ticket_comment (REAL handler block, secauthz harness). The notice and the mail to the assigned technician were built from sanitizeInput() copies
 * (SQL escapes: O\'Brien) and the notice was escaped a second time by notifyUser(); the HTML body carried the subject and department name unescaped. They now use the raw text, and the
 * body is HTML-escaped. Scratch DB only. */
require __DIR__ . '/secauthz_bootstrap.php';
sec_fn(['nullable_htmlentities']);
require_once SECAUTHZ_ROOT . '/includes/mail_templates.php';
function verifyContactTicketAccess($id, $st = '') { return true; }
function publishTicketEvent(...$a) { return true; }
function getTicketStatusInfo(...$a) { return ['id' => 2, 'name' => 'Open', 'color' => '#000']; }
function notifyUser($uid, $type, $details, ...$rest) { $GLOBALS['T_notify'][] = (string) $details; }
define('APP_NAME', 'Rivet');
$_SERVER['DOCUMENT_ROOT'] = SECAUTHZ_ROOT;
$GLOBALS['T_notify'] = [];
sec_reset_fixture();
foreach (['tasks', 'ticket_replies', 'notifications'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO users SET user_id = 20, user_name = 'Tech O\\'Neil', user_email = 'tech.oneil@msp.example', user_password = 'x', user_type = 1");
$q("INSERT INTO clients SET client_id = 3, client_name = 'Dept <b>&</b> O\\'Brien'");
$q("INSERT INTO tickets SET ticket_id = 77, ticket_number = 7001, ticket_prefix = 'TCK-', ticket_subject = 'Printer <b>x</b> & O\\'Brien\\'s \"queue\"', ticket_client_id = 3, ticket_assigned_to = 20");
$r = sec_run('client/post.php', 'add_ticket_comment', ['add_ticket_comment' => 1, 'ticket_id' => 77, 'comment' => 'hello', 'csrf_token' => 't'],
    ['session_client_id' => 3, 'session_contact_id' => 5, 'session_user_id' => 30, 'session_contact_name' => "Pat O\\'Hara", 'config_ticket_prefix' => 'TCK-', 'config_base_url' => 'rivet.example', 'config_app_name' => 'Rivet', 'config_ticket_from_email' => 'noreply@msp.example', 'config_ticket_from_name' => 'Desk']);
$mail = $GLOBALS['T_queue'][0] ?? null;
$ok($mail !== null, 'M0: a mail to the assigned technician is queued (' . $r . ')');
$body = (string) ($mail['body'] ?? ''); $subj = (string) ($mail['subject'] ?? '');
$ok(!str_contains($subj, "\\'") && str_contains($subj, "O'Brien's"), "M1: the subject carries the raw text, no SQL escape backslashes ($subj)");
$ok(!str_contains($body, "\\'") && str_contains($body, 'O&#039;Brien'), 'M2: the body has no backslashes and HTML-escapes the quote');
$ok(!str_contains($body, '<b>x</b>') && !str_contains($body, 'Dept <b>'), 'M3: markup in the subject / department name reaches the body escaped, not as HTML');
$ok(str_contains($body, 'Hello Tech O&#039;Neil'), 'M4: the technician name is escaped for HTML, not slash-escaped');
$ok(($mail['recipient_name'] ?? '') === "Tech O'Neil" && !empty($mail['recipient_name_raw']), 'M5: the recipient name is raw and marked raw (queued once-unescaped)');
$n = $GLOBALS['T_notify'][0] ?? '';
$ok(!str_contains($n, "\\") && str_contains($n, "Pat O'Hara replied to Ticket TCK-7001") && str_contains($n, "O'Brien's"), "M6: the in-app notice is raw text, no backslashes ($n)");
// IT-RT17: the ticket prefix and base URL reach the handler (the harness did not pass them: the test ran with undefined variables and the prefix-less text it asserted was wrong)
$ok(str_contains($body, 'Ticket: TCK-7001') && str_contains($body, 'https://rivet.example/agent/ticket.php?ticket_id=77&client_id=3'), 'M7 (IT-RT17): the body names TCK-7001 and links https://rivet.example/agent/ticket.php?ticket_id=77&client_id=3 (no https:/// link)');
$q("DELETE FROM tickets WHERE ticket_id = 77"); $q("DELETE FROM clients WHERE client_id = 3"); $q("DELETE FROM users WHERE user_id = 20");
exit($T_fails ? 1 : 0);
