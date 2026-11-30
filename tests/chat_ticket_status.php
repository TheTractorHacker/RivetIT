<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-65: chat-created tickets start in a status resolved by name / admin default, never literal ids 1/2. Scratch DB only. */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) exit(2);
mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($db->connect_errno) exit(2);
$db->query("SET SESSION sql_mode=''");
require __DIR__ . '/../vendor/autoload.php';
use ITFlow\Chat\TicketStatusResolver as R;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$db->query('DELETE FROM ticket_statuses');
foreach ([[7, 'New', 1], [8, 'Open', 1], [9, 'Assigned', 1], [10, 'Hold', 1]] as [$i, $n, $a]) $db->query("INSERT INTO ticket_statuses SET ticket_status_id=$i, ticket_status_name='$n', ticket_status_color='#000', ticket_status_active=$a");
$ok(R::resolve($db, 0) === 7, 'unassigned: New by name (id 7, not literal 1)');
$ok(R::resolve($db, 5) === 9, 'assigned: Assigned by name (id 9, not literal 2)');
$ok(R::resolve($db, 5, 10) === 10, 'admin default status wins');
$ok(R::resolve($db, 5, 999) === 9, 'a default that no longer exists falls back to the name rule');
$db->query("UPDATE ticket_statuses SET ticket_status_active=0 WHERE ticket_status_id=9");
$ok(R::resolve($db, 5) === 8, 'inactive Assigned is skipped: Open');
exit($fails ? 1 : 0);
