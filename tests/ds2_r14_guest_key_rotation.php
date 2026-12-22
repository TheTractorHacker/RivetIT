<?php
declare(strict_types=1);
// CI-EMPTY-DB: needs a database with no tables (it creates its own)
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-twin-R14: every path that changes a ticket's contact (or department) or removes a watcher rotates ticket_url_key, so the
 * previous contact's emailed guest link stops working. Needs only a scratch table `tickets` (ticket_id, ticket_url_key):
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=<scratch db> RIVETIT_TEST_DB_USER=.. RIVETIT_TEST_DB_PASS=.. php tests/ds2_r14_guest_key_rotation.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

$src = (string) file_get_contents("$root/agent/post/ticket.php");
// handler bodies by marker
$body = function (string $marker) use ($src): string {
    $i = strpos($src, $marker);
    if ($i === false) { return ''; }
    $j = strpos($src, "\nif (isset(\$_POST[", $i + 20);
    $k = strpos($src, "\nif (isset(\$_GET[", $i + 20);
    $e = min($j === false ? PHP_INT_MAX : $j, $k === false ? PHP_INT_MAX : $k);
    return substr($src, $i, $e === PHP_INT_MAX ? null : $e - $i);
};
foreach (['edit_ticket' => "isset(\$_POST['edit_ticket'])", 'edit_ticket_contact' => "isset(\$_POST['edit_ticket_contact'])",
          'change_client_ticket' => "isset(\$_POST['change_client_ticket'])", 'delete_ticket_watcher' => "isset(\$_GET['delete_ticket_watcher'])"] as $name => $m) {
    $b = $body($m);
    $ok($b !== '' && str_contains($b, 'ticketRotateGuestKey($mysqli, $ticket_id)'), "$name rotates the guest key");
}
$b = $body("isset(\$_POST['edit_ticket'])");
$ok(strpos($b, 'ticketRotateGuestKey') > strpos($b, 'UPDATE tickets SET ticket_category') && strpos($b, 'ticketRotateGuestKey') < strpos($b, '$url_key = sanitizeInput('), 'edit_ticket rotates BEFORE it reads the key for the notification (new contact gets the new link)');
$ok(str_contains($b, '$previous_contact_id !== $contact_id'), 'edit_ticket rotates only when the contact really changed');

if (getenv('RIVETIT_TEST_DB') === '1') {
    $dbn = (string) getenv('RIVETIT_TEST_DB_NAME');
    if (!preg_match('/scratch/i', $dbn)) { fwrite(STDERR, "Refusing: DB name must contain 'scratch'\n"); exit(2); }
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $dbn);
    if ($mysqli->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
    $mysqli->query('CREATE TABLE IF NOT EXISTS tickets (ticket_id INT PRIMARY KEY, ticket_url_key VARCHAR(64) NOT NULL DEFAULT "")');
    $mysqli->query('DELETE FROM tickets');
    $mysqli->query("INSERT INTO tickets VALUES (1, 'oldkey1'), (2, 'oldkey2')");
    require_once "$root/includes/branding.php";
    $f = (string) file_get_contents("$root/functions.php");
    preg_match('/function randomString\(.*?\n\}\n/s', $f, $m1);
    preg_match('/function ticketRotateGuestKey\(.*?\n\}\n/s', $f, $m2);
    eval($m1[0]); eval($m2[0]);
    $new = ticketRotateGuestKey($mysqli, 1);
    $row1 = $mysqli->query('SELECT ticket_url_key FROM tickets WHERE ticket_id = 1')->fetch_row()[0];
    $row2 = $mysqli->query('SELECT ticket_url_key FROM tickets WHERE ticket_id = 2')->fetch_row()[0];
    $ok($new === $row1 && $new !== 'oldkey1' && strlen($new) === 32, 'helper stores and returns a fresh 32-character key');
    $ok($row2 === 'oldkey2', 'only the named ticket is rotated');
    $mysqli->query('DROP TABLE tickets');
}
exit($fails === 0 ? 0 : 1);
