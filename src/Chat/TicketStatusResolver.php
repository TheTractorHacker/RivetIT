<?php

declare(strict_types=1);

namespace ITFlow\Chat;

/**
 * The status a ticket created from chat starts in (IT-DS-65). Same rule as resolveTicketCreationStatus() in functions.php (which needs the
 * app shell's globals): the admin's default status when one is set, else by NAME (ids are per-install): an assigned ticket prefers
 * "Assigned" then "Open", an unassigned one "New" then "Open", else the first active status. Never a hard-coded id.
 */
final class TicketStatusResolver
{
    public static function resolve(\mysqli $db, int $assignedTo, int $configuredDefault = 0): int
    {
        if ($configuredDefault > 0) {
            $stmt = mysqli_prepare($db, 'SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_id = ? AND ticket_status_active = 1');
            mysqli_stmt_bind_param($stmt, 'i', $configuredDefault);
            mysqli_stmt_execute($stmt);
            $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if ($row) {
                return $configuredDefault;
            }
        }
        foreach ($assignedTo > 0 ? ['Assigned', 'Open'] : ['New', 'Open'] as $name) {
            $stmt = mysqli_prepare($db, 'SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_name = ? AND ticket_status_active = 1 ORDER BY ticket_status_id ASC LIMIT 1');
            mysqli_stmt_bind_param($stmt, 's', $name);
            mysqli_stmt_execute($stmt);
            $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if ($row) {
                return (int) $row['ticket_status_id'];
            }
        }
        $row = mysqli_fetch_assoc(mysqli_query($db, 'SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_active = 1 ORDER BY ticket_status_order ASC, ticket_status_id ASC LIMIT 1'));

        return $row ? (int) $row['ticket_status_id'] : 0;
    }

    /** The active status named "Open" (by name, ids are per-install), or 0 when the install has none. Used when a customer reply reopens a ticket. */
    public static function openStatusId(\mysqli $db): int
    {
        $row = mysqli_fetch_assoc(mysqli_query($db, "SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_name = 'Open' AND ticket_status_active = 1 ORDER BY ticket_status_id ASC LIMIT 1"));

        return $row ? (int) $row['ticket_status_id'] : 0;
    }
}
