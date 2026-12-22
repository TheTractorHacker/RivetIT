<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* Ticket reports and tickets without a department: a person limited to departments sees them, as on the Tickets list; breakdowns by
 * department give them their own row; other records keep the department-only rule. No database. */

chdir(dirname(__DIR__));
require_once 'src/Reports/ReportScope.php';
require_once 'src/Reports/ReportFilters.php';
use ITFlow\Reports\ReportScope;

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$GLOBALS['client_access_string'] = '2,3';
$GLOBALS['session_is_admin'] = false;
$check(ReportScope::clause('t.ticket_client_id') === ' AND t.ticket_client_id IN (0,2,3)', 'ticket reports include tickets without a department');
$check(ReportScope::clause('asset_client_id') === ' AND asset_client_id IN (2,3)' && ReportScope::clause('client_id') === ' AND client_id IN (2,3)', 'other records keep the department-only rule');
$GLOBALS['session_is_admin'] = true;
$check(ReportScope::clause('ticket_client_id') === '', 'administrators are not limited');

$byClient = file_get_contents('agent/reports/ticket_by_client.php');
$detail = file_get_contents('agent/reports/client_ticket_time_detail.php');
$check(str_contains($byClient, "['client_id' => 0, 'client_name' => 'No department']") && str_contains($byClient, 'LEFT JOIN clients c'), 'Tickets by department has a No department row');
$check(str_contains($detail, "COALESCE(c.client_name, 'No department')") && !str_contains($detail, 'INNER JOIN clients'), 'the time detail keeps tickets without a department');
$functions = file_get_contents('functions.php');
$check(str_contains($functions, "getCsatAggregateByGroup(\$mysqli, 'ticket_client_id', \$from_dt, \$to_dt, null, 4, \$include_no_department)"), 'CSAT by department passes the flag after the satisfied threshold');
$check(!str_contains(implode('', array_map('file_get_contents', glob('api/v1/reports/*.php'))), 'include_no_department'), 'the API answers are unchanged');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
