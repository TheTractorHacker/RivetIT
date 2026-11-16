<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-22: worksheet is addressable only through its own ticket; signed worksheets are read-only (scratch DB). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/worksheet_guard.php';
$db = dsF_db();
$db->query("DELETE FROM ticket_worksheets");
$db->query("INSERT INTO ticket_worksheets SET worksheet_id = 7, worksheet_ticket_id = 100, worksheet_template_id = 3");               // dept B's, unsigned
$db->query("INSERT INTO ticket_worksheets SET worksheet_id = 8, worksheet_ticket_id = 100, worksheet_template_id = 3, worksheet_signed_at = NOW()");
$own = worksheetForTicket($db, 7, 100);
dsF_ok($own !== null && $own['template_id'] === 3 && $own['signed'] === false, 'worksheet found through its own ticket');
dsF_ok(worksheetForTicket($db, 7, 55) === null, 'the reported exploit: Dept B worksheet via the attacker\'s own ticket id is refused');
dsF_ok(worksheetForTicket($db, 8, 100)['signed'] === true, 'signed worksheet is reported signed');
dsF_ok(worksheetForTicket($db, 999, 100) === null && worksheetForTicket($db, 0, 0) === null, 'unknown / zero ids refused');
$src = (string) file_get_contents($root . '/agent/post/worksheet.php');
dsF_ok(substr_count($src, 'worksheetForTicket(') === 3, 'save/complete, unfinalize and delete all go through worksheetForTicket');
dsF_ok(preg_match('/\$ws\[\'signed\'\].*?can no longer be changed.*?\$ws\[\'signed\'\].*?cannot be deleted/s', $src) === 1, 'save/complete and delete refuse signed worksheets');
$db->query("DELETE FROM ticket_worksheets");
dsF_done();
