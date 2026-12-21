<?php
// GET /api/v1/dashboard
defined('FROM_API') || require __DIR__ . '/includes/direct_call.php';
require_once __DIR__ . '/includes/api_permissions.php';
if ($method !== 'GET') api_error(405, 'Method not allowed');

$uid = $api_user_id;

// Roles audit P1g/F8: ticket numbers need Tickets/assets/docs. Without it every ticket count is 0 and the
// queue is empty (the response keeps its shape so the app's home screen still renders).
$dash_tickets_sql = api_has_module_permission($mysqli, $uid, 'module_support') ? '' : ' AND 1 = 0';
// Every count and the queue below are attention surfaces: tickets in a Parked status are left out (they stay in search and the ticket list).
require_once dirname(__DIR__, 2) . '/includes/ticket_parked.php';
$dash_tickets_sql .= ticketNotParkedSql($mysqli, 'ticket_status');
// The unread count follows the same notification rules as the bell (includes/module_access.php).
$dash_notif_sql = itflow_notification_type_sql(intval($uid));

// IT-DS-108: my_open and the queue were the only counts without a department scope, so a restricted technician saw tickets assigned to them
// in departments they cannot open. Same rule as the web list: a client-less ticket (client 0) stays visible to a restricted user, but not to
// an integration client limited to departments.
$dash_scope = fn(string $col): string => api_key_allowed_client_ids() === null
    ? "($col = 0 OR " . api_client_scope_sql($col) . ")"
    : api_client_scope_sql($col);

$my_open = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT COUNT(*) AS c FROM tickets
     WHERE ticket_assigned_to = $uid AND ticket_resolved_at IS NULL AND ticket_archived_at IS NULL AND " . $dash_scope('ticket_client_id') . " $dash_tickets_sql"))['c'];

$all_open = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT COUNT(*) AS c FROM tickets
     WHERE ticket_resolved_at IS NULL AND ticket_archived_at IS NULL
     AND " . api_client_scope_sql('ticket_client_id') . $dash_tickets_sql))['c'];

$unread = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT COUNT(*) AS c FROM notifications
     WHERE " . api_notification_scope_sql($uid) . "
     AND notification_dismissed_at IS NULL $dash_notif_sql"))['c'];

$overdue = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT COUNT(*) AS c FROM tickets
     WHERE ticket_due_at < NOW() AND ticket_resolved_at IS NULL AND ticket_archived_at IS NULL
     AND " . api_client_scope_sql('ticket_client_id') . $dash_tickets_sql))['c'];

$due_today = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT COUNT(*) AS c FROM tickets
     WHERE ticket_due_at IS NOT NULL AND DATE(ticket_due_at) = CURDATE()
     AND ticket_resolved_at IS NULL AND ticket_archived_at IS NULL
     AND " . api_client_scope_sql('ticket_client_id') . $dash_tickets_sql))['c'];

$onsite_open = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT COUNT(*) AS c FROM tickets
     WHERE ticket_onsite = 1 AND ticket_resolved_at IS NULL AND ticket_archived_at IS NULL
     AND " . api_client_scope_sql('ticket_client_id') . $dash_tickets_sql))['c'];

// My queue - recent open tickets assigned to me
$queue = [];
$sql = mysqli_query($mysqli,
    "SELECT t.ticket_id, t.ticket_number, t.ticket_subject, t.ticket_priority,
            t.ticket_status, t.ticket_created_at, t.ticket_due_at,
            c.client_name, ts.ticket_status_name, ts.ticket_status_color
     FROM tickets t
     LEFT JOIN clients c ON t.ticket_client_id = c.client_id
     LEFT JOIN ticket_statuses ts ON t.ticket_status = ts.ticket_status_id
     WHERE t.ticket_assigned_to = $uid AND t.ticket_resolved_at IS NULL AND t.ticket_archived_at IS NULL AND " . $dash_scope('t.ticket_client_id') . " $dash_tickets_sql
     ORDER BY t.ticket_due_at ASC, t.ticket_created_at DESC
     LIMIT 10"
);
while ($row = mysqli_fetch_assoc($sql)) {
    $queue[] = [
        'id'          => intval($row['ticket_id']),
        'number'      => intval($row['ticket_number']),
        'subject'     => $row['ticket_subject'],
        'priority'    => $row['ticket_priority'],
        'status'      => $row['ticket_status_name'],
        'status_color'=> $row['ticket_status_color'],
        'client'      => $row['client_name'],
        'created_at'  => $row['ticket_created_at'],
        'due_at'      => $row['ticket_due_at'],
    ];
}

api_response(200, [
    'my_open'     => intval($my_open),
    'all_open'    => intval($all_open),
    'unread'      => intval($unread),
    'overdue'     => intval($overdue),
    'due_today'   => intval($due_today),
    'onsite_open' => intval($onsite_open),
    'queue'       => $queue,
]);
