<?php
/*
 * "What needs me now" for the dashboard on a phone: overdue and due-today tickets of mine, unassigned tickets, new alerts and SLAs about
 * to break. Fetched by the page only on a narrow screen (agent/my_dashboard.php?needs=1), so the wide dashboard runs no extra query.
 *
 * The ticket counts use the same conditions as the Tickets list (open by status, parked left out, department access), so a tile and the
 * list it opens show the same number. Expects $mysqli, $ctx (WidgetContext) and the session from check_login.php.
 */

use ITFlow\Reports\Widgets\WidgetRegistry;

require_once __DIR__ . '/../../includes/ticket_parked.php';

$needs_h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$needs_tile = static function (string $href, int $n, string $label, string $tone) use ($needs_h): string {
    return '<a class="dash-need' . ($n ? ' dash-need--' . $tone : '') . '" href="' . $needs_h($href) . '"><strong>' . $n . '</strong> <span>' . $needs_h($label) . '</span></a>';
};

$needs_html = '';
if (lookupUserPermission('module_support') >= 1) {
    $done = ticketClosingStatusIds($mysqli);
    $r = mysqli_query($mysqli, "SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_name IN ('Resolved', 'Closed')");
    while ($r && ($x = mysqli_fetch_row($r))) { $done[] = (int) $x[0]; }
    $done = implode(',', array_values(array_unique(array_map('intval', $done)))) ?: '0';
    $where = "(ticket_resolved_at IS NULL AND ticket_status NOT IN ($done))" . ticketNotParkedSql($mysqli);
    if (!empty($client_access_string)) {
        $where .= ' AND ticket_client_id IN (0,' . implode(',', array_map('intval', explode(',', (string) $client_access_string))) . ')';
    }
    $me = (int) $session_user_id;
    $counts = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT
            SUM(ticket_assigned_to = $me AND ticket_due_at IS NOT NULL AND ticket_due_at < NOW()) AS overdue,
            SUM(ticket_assigned_to = $me AND DATE(ticket_due_at) = CURDATE()) AS today,
            SUM(ticket_assigned_to = 0) AS unassigned
        FROM tickets WHERE $where")) ?: [];
    $needs_html .= $needs_tile("tickets.php?status=Open&assigned=$me&overdue=1", (int) ($counts['overdue'] ?? 0), 'My overdue', 'danger')
        . $needs_tile("tickets.php?status=Open&assigned=$me&due_today=1", (int) ($counts['today'] ?? 0), 'Due today', 'warning')
        . $needs_tile('tickets.php?status=Open&assigned=unassigned', (int) ($counts['unassigned'] ?? 0), 'Unassigned', 'primary');
}
if (lookupUserPermission('module_rmm_alerts') >= 1) {
    require_once __DIR__ . '/../../includes/alerts_central.php';
    $clients = (!empty($client_access_string) && empty($session_is_admin)) ? array_values(array_filter(array_map('intval', explode(',', (string) $client_access_string)))) : null;
    $new = array_sum(array_column(alertsCentralCounts($mysqli, $clients), 'new'));
    $needs_html .= $needs_tile('alerts.php', (int) $new, 'New alerts', 'danger');
}
// The Tickets list has no SLA filter, so these open here.
if (in_array('sla_at_risk', WidgetRegistry::available($ctx), true)) {
    $rows = WidgetRegistry::data('sla_at_risk', $mysqli, $ctx)['rows'] ?? [];
    $count = count($rows) >= 10 ? '10+' : (string) count($rows);
    $list = '';
    foreach ($rows as $row) {
        $list .= '<li><a href="' . $needs_h($row['href']) . '">' . $needs_h($row['cells'][0]) . ' ' . $needs_h($row['cells'][1]) . '</a></li>';
    }
    $needs_html .= '<details class="dash-need dash-need--sla' . ($rows ? ' dash-need--danger' : '') . '"><summary><strong>' . $count . '</strong> <span>SLA breached or about to</span></summary>'
        . ($list !== '' ? '<ul>' . $list . '</ul>' : '<p>Nothing is close to breaching its SLA.</p>') . '</details>';
}

echo $needs_html !== '' ? '<h2 class="dash-needs-title">Needs me now</h2><div class="dash-needs-grid">' . $needs_html . '</div>' : '';
