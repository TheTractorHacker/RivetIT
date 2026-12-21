<?php
// GET  /api/v1/notifications               list unread
// POST /api/v1/notifications/{id}/read     mark read
// POST /api/v1/notifications/read-all      mark all read
defined('FROM_API') || require __DIR__ . '/includes/direct_call.php';
require_once __DIR__ . '/includes/api_permissions.php';

$uid = $api_user_id;

// Roles audit P0/F7: a module-only (limited) login sees only its own modules' notification types, and any
// other role loses the categories whose module it lacks ('' for admins and the Technician - unchanged).
$notif_types_sql = itflow_notification_type_sql(intval($uid));

if ($method === 'GET') {
    $page   = max(1, intval($_GET['page'] ?? 1));
    $limit  = min(50, max(1, intval($_GET['limit'] ?? 20)));
    $offset = ($page - 1) * $limit;

    $total = intval(mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT COUNT(*) AS c FROM notifications
         WHERE " . api_notification_scope_sql($uid) . "
         AND notification_dismissed_at IS NULL $notif_types_sql"))['c']);

    $notifs = [];
    $sql    = mysqli_query($mysqli,
        "SELECT * FROM notifications
         WHERE " . api_notification_scope_sql($uid) . "
         AND notification_dismissed_at IS NULL $notif_types_sql
         ORDER BY notification_timestamp DESC LIMIT $limit OFFSET $offset"
    );
    while ($row = mysqli_fetch_assoc($sql)) {
        $item = [
            'id'        => intval($row['notification_id']),
            'type'      => $row['notification_type'],
            'message'   => $row['notification'],
            'action'    => $row['notification_action'],
            'timestamp' => $row['notification_timestamp'],
        ];
        // An approval REQUEST is routed by the app on type "approval" (+ kind and the approval id), the same values the push carries.
        $approval_route = approvalRouteFromAction($row['notification_action']);
        if ($approval_route) {
            $item['type'] = 'approval';
            $item['kind'] = $approval_route['kind'];
            $item['ref_id'] = $approval_route['id'];
        }
        $notifs[] = $item;
    }
    api_response(200, ['data' => $notifs, 'total' => $total]);
}

if ($method === 'POST') {
    if ($sub === 'read-all' || (isset($segments[1]) && $segments[1] === 'read-all')) {
        mysqli_query($mysqli,
            "UPDATE notifications SET notification_dismissed_at = NOW(), notification_dismissed_by = $uid
             WHERE " . api_notification_dismiss_scope_sql($uid) . "
             AND notification_dismissed_at IS NULL $notif_types_sql"
        );
        api_response(200, ['ok' => true]);
    }

    if ($id !== null && $sub === 'read') {
        mysqli_query($mysqli,
            "UPDATE notifications SET notification_dismissed_at = NOW(), notification_dismissed_by = $uid
             WHERE notification_id = $id AND " . api_notification_dismiss_scope_sql($uid) . " $notif_types_sql"
        );
        api_response(200, ['ok' => true]);
    }
}

api_error(404, 'Not found');
