<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* "Tickets this person may see" is one condition: their departments plus tickets without a department, used by the list, the dashboard,
 * search, the sidebar badge, the calendar and the CSAT page. No database. */

chdir(dirname(__DIR__));
require_once 'includes/ticket_access.php';
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$GLOBALS['client_access_string'] = '17,18';
$check(ticketAccessSql() === ' AND ticket_client_id IN (0,17,18)' && ticketAccessSql('t.ticket_client_id') === ' AND t.ticket_client_id IN (0,17,18)', 'departments plus none');
$GLOBALS['client_access_string'] = '';
$check(ticketAccessSql() === '', 'no department limit: everything');
foreach (['-1', '0'] as $none) {
    $GLOBALS['client_access_string'] = $none;
    $check(ticketAccessSql() === ' AND ticket_client_id IN (0)', "limited to no real department (\"$none\"): only tickets without one");
    $check(\ITFlow\Reports\ReportScope::ids($none, false) === [] && \ITFlow\Reports\ReportScope::clauseFor([], 'asset_client_id') === ' AND 1 = 0', "\"$none\" is restricted to nothing, not unrestricted");
}
$GLOBALS['client_access_string'] = '17';
$check(ticketAccessSql() === ' AND ticket_client_id IN (0,17)', 'one department plus none');
$GLOBALS['session_is_admin'] = true;
$check(ticketAccessSql() === '', 'an administrator with permission rows is not limited');
$GLOBALS['client_access_string'] = '';
$check(ticketAccessSql() === '', 'an administrator without rows is not limited');
$GLOBALS['session_is_admin'] = false;
foreach (['agent/tickets.php', 'agent/includes/dashboard_needs.php', 'agent/global_search.php', 'agent/ajax.php', 'agent/includes/get_side_nav_counts.php', 'agent/calendar.php', 'agent/csat.php'] as $file) {
    $check(str_contains(file_get_contents($file), 'ticketAccessSql('), "$file uses it");
}
$check(substr_count(file_get_contents('agent/csat.php'), 'ticketAccessSql(') === 2, 'the CSAT list and its summary are both limited');
$check(str_contains(file_get_contents('src/Reports/Widgets/WidgetContext.php'), "ReportScope::ticketClauseFor(\$this->scope, \$column)"), 'ticket widgets include tickets without a department');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
