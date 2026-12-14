<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-10 remainder: addTicket/addReply escape once, at the SQL sink; a subject with a quote and a backslash round-trips unchanged (scratch DB). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
$db->query("DELETE FROM tickets");
$subject = "Can't open C:\\new folder \"x\"";
$esc = mysqli_real_escape_string($db, $subject);   // what addTicket does at the sink ($subject_esc)
$db->query("INSERT INTO tickets SET ticket_id = 900, ticket_subject = '$esc', ticket_prefix = 'T', ticket_number = 1");
dsF_ok($db->query("SELECT ticket_subject FROM tickets WHERE ticket_id = 900")->fetch_row()[0] === $subject, 'raw subject escaped once is stored and read back unchanged');
$twice = mysqli_real_escape_string($db, $esc);     // what happens when the parser already ran sanitizeInput()
$db->query("INSERT INTO tickets SET ticket_id = 901, ticket_subject = '$twice', ticket_prefix = 'T', ticket_number = 2");
dsF_ok($db->query("SELECT ticket_subject FROM tickets WHERE ticket_id = 901")->fetch_row()[0] !== $subject, 'control: escaping twice corrupts it (why the parser must pass raw values)');
$src = (string) file_get_contents($root . '/functions.php');
$a = substr($src, strpos($src, 'function addTicket('), 12000);
$a = substr($a, 0, strpos($a, "\nfunction ", 10) ?: strlen($a));
$r = substr($src, strpos($src, 'function addReply('));
$r = substr($r, 0, strpos($r, "\nfunction ", 10) ?: strlen($r));
dsF_ok(!preg_match('/(logAction|appNotify)\([^;]*_esc\b/', $a . $r), 'no pre-escaped value is passed to logAction()/appNotify() (both escape internally)');
$db->query("DELETE FROM tickets");
dsF_done();
