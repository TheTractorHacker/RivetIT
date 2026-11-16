<?php

declare(strict_types=1);

/*
 * IT-DS-85: "cannot resolve or close while an outtake form is unsigned or an outtake worksheet is not finalized" lived only in
 * agent/post/ticket.php resolve_ticket / close_ticket. The ticket-board drag (agent/ajax.php update_kanban_ticket) closed tickets
 * without it and also wrote any integer as the status. These two helpers give that path the same rule.
 */

/** Why a ticket may not be resolved or closed yet, or null when it may. */
function ticketOuttakeBlockReason(mysqli $mysqli, int $ticketId): ?string
{
    $r = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM ticket_outtake_forms WHERE outtake_ticket_id = $ticketId AND outtake_signed_at IS NULL"));
    if ((int) ($r[0] ?? 0) > 0) {
        return 'there is an unsigned outtake form';
    }
    $r = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM ticket_worksheets WHERE worksheet_ticket_id = $ticketId AND worksheet_is_outtake = 1 AND worksheet_completed_at IS NULL"));
    if ((int) ($r[0] ?? 0) > 0) {
        return 'there is an unfinalized outtake worksheet';
    }
    return null;
}

/**
 * IR22 / RR2-4: does applying this status close or resolve the ticket? Decided by what the status IS, not by its id (status ids are per
 * install): a status named Resolved or Closed, or one marked "Counts as closed" (ticket_status_closes_ticket), does. This is the same
 * rule api/v1/tickets.php uses to stamp the close (it tests the NAME), so the gate and the close branch cannot disagree. Each of those
 * paths must pass ticketOuttakeBlockReason() first. Only when the status row cannot be read at all do the stock ids 4 and 5 apply.
 */
function ticketStatusClosesTicket(mysqli $mysqli, int $statusId): bool
{
    if ($statusId <= 0) {
        return false;
    }
    $row = mysqli_query($mysqli, "SELECT ticket_status_name FROM ticket_statuses WHERE ticket_status_id = $statusId LIMIT 1");
    $row = $row ? mysqli_fetch_assoc($row) : null;
    if (is_array($row)) {
        if (in_array(trim((string) $row['ticket_status_name']), ['Resolved', 'Closed'], true)) {
            return true;
        }
    } elseif ($statusId === 4 || $statusId === 5) {
        return true;   // no status table to ask: fail closed on the stock ids
    }

    return function_exists('ticketClosingStatusIds') && in_array($statusId, ticketClosingStatusIds($mysqli), true);
}

/** Is this an existing, active ticket status id? */
function ticketStatusIdIsActive(mysqli $mysqli, int $statusId): bool
{
    if ($statusId <= 0) {
        return false;
    }
    $r = mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM ticket_statuses WHERE ticket_status_id = $statusId AND ticket_status_active = 1 LIMIT 1"));
    return (bool) $r;
}
