<?php
// IT-RT12 test stub for the department-move handler: the real helpers (rt9 stub) plus an actor whose module_support level comes from RT12_LEVEL, an optional long agent
// name (RT12_NAME) and, with RT12_STRICT=1, what production runs: strict sql_mode AND mysqli exceptions (the generic runner turns both off).
function lookupUserPermission($module) { return (int) getenv('RT12_LEVEL'); }
require_once __DIR__ . '/rt9_stub_ticket.php';
if (getenv('RT12_NAME') !== false && getenv('RT12_NAME') !== '') { $session_name = (string) getenv('RT12_NAME'); }
if (getenv('RT12_STRICT') === '1') {
    $mysqli->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
}
if (getenv('RT13_EMAIL') !== false && getenv('RT13_EMAIL') !== '') { $session_email = (string) getenv('RT13_EMAIL'); }
