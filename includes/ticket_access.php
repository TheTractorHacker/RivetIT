<?php
/*
 * One condition for "tickets this person may see", used wherever tickets are listed or counted (the Tickets list, the dashboard,
 * search, the sidebar badge, the calendar and the CSAT page) so they cannot drift apart: their departments plus tickets without a
 * department; everything for an administrator or someone with no department limit. Someone limited to no real department sees only tickets
 * without one. It follows the Tickets list and the ticket page.
 */
require_once __DIR__ . '/../src/Reports/ReportScope.php';

/** " AND ..." for the signed-in person, or ''. $column is a trusted column reference. */
function ticketAccessSql(string $column = 'ticket_client_id'): string
{
    $limit = (string) ($GLOBALS['client_access_string'] ?? '');

    return \ITFlow\Reports\ReportScope::ticketClauseFor(\ITFlow\Reports\ReportScope::ids($limit, !empty($GLOBALS['session_is_admin'])), $column);
}
