<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-175 / 176 / 183 follow-up checks (the earlier fixes had no test for the guest twin, the cookie flags and the lock).
 * 175 runs real INSERTs on a SCRATCH database (table notifications only): RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch_y php tests/ds4h3_info_checks.php  (config.php -> same scratch DB)
 */
$root = dirname(__DIR__);
if (getenv('RIVETIT_TEST_DB') !== '1' || !preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "scratch DB only\n"); exit(2); }
$cfg = (string) @file_get_contents("$root/config.php");
if (!preg_match('/\$database\s*=\s*[\'"]' . preg_quote((string) getenv('RIVETIT_TEST_DB_NAME'), '/') . '[\'"]/', $cfg)) { fwrite(STDERR, "config.php must point at the same scratch DB\n"); exit(2); }
require "$root/config.php";
if (!preg_match('/scratch/i', (string) $mysqli->query('SELECT DATABASE()')->fetch_row()[0])) { exit(2); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli->query("SET SESSION sql_mode=''");
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };

// ---- IT-DS-175: a task name that ends in a backslash must not break the notification INSERT
function nullable_htmlentities($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
$name = nullable_htmlentities('Map share to \\\\fs01\\data\\');          // what the handlers hold: HTML-escaped, still ends in a backslash
$mysqli->query('DELETE FROM notifications');
$broke = false;
try { $mysqli->query("INSERT INTO notifications SET notification_type = 'Ticket', notification = 'x approved ticket task $name', notification_action = 'a', notification_user_id = 1"); } catch (\Throwable $e) { $broke = true; }
$ok($broke, '175 (control): the old pattern (HTML-escaped only) really fails on a trailing backslash');
$sql = mysqli_real_escape_string($mysqli, $name);
$mysqli->query("INSERT INTO notifications SET notification_type = 'Ticket', notification = 'x approved ticket task $sql', notification_action = 'a', notification_user_id = 1");
$stored = (string) $mysqli->query('SELECT notification FROM notifications')->fetch_row()[0];
$ok($stored === 'x approved ticket task ' . $name, '175: the SQL-escaped pattern stores the exact text');
foreach (['client/post.php', 'guest/guest_post.php'] as $h) {
    $src = (string) file_get_contents("$root/$h");
    $ok(((str_contains($src, 'mysqli_real_escape_string($mysqli, (string) $task_name)') && preg_match('/notification = \'[^\']*\$task_name_sql\'/', $src) === 1 && !preg_match('/notification = \'[^\']*\$task_name[^_]/', $src)) || ($h === 'guest/guest_post.php' && preg_match('/\$note_text = mysqli_real_escape_string\(\$mysqli, .Guest approved[^;]*(?:\$approval_row\[.task_name.\]|\$task_raw)/', $src) === 1 && str_contains($src, "notification = '\$note_text'"))
        // IT-RT15: client/post.php stores the notice from the RAW name, cut to fit and SQL-escaped as a whole ($note_text), in both branches
        || ($h === 'client/post.php' && substr_count($src, '$note_text = mysqli_real_escape_string($mysqli, mb_strcut(') === 2 && substr_count($src, "notification = '\$note_text'") === 2 && !preg_match('/notification = \'[^\']*\$task_name[^_]/', $src))), "175: $h inserts the SQL-escaped task name");
}

// ---- IT-DS-176: the passkey wrapping-key cookie
$fn = (string) file_get_contents("$root/functions.php");
$a = strpos($fn, 'function storePasskeyEncKey'); $b = strpos($fn, '// How long the user_passkey_enc_key cookie', (int) $a);
$body = substr($fn, (int) $a, (int) $b - (int) $a);
$ok(str_contains($body, "'httponly' => true") && str_contains($body, "'samesite' => 'Lax'") && !str_contains($body, "'None'") && substr_count($body, 'setcookie(') === 1, '176: the cookie is HttpOnly + SameSite=Lax on every install (one setcookie call, no plain-HTTP variant)');

// ---- IT-DS-183: the lazy Initial Issue insert is serialised and re-checks under the lock
$t = (string) file_get_contents("$root/agent/ticket.php");
$l = strpos($t, "rivet_initial_issue_"); $ins = strpos($t, 'ticket_reply_ticket_id = $ticket_id', (int) $l); $rel = strpos($t, 'RELEASE_LOCK', (int) $l);
$re = strpos($t, 'SELECT ticket_initial_issue_reply_id FROM tickets WHERE ticket_id', (int) $l);
$ok($l !== false && $re !== false && $re < $ins && $ins < $rel, '183: GET_LOCK, re-read of the pointer, insert, then RELEASE_LOCK in that order');
exit($f ? 1 : 0);
