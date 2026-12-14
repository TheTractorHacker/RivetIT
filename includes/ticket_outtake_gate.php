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

/**
 * RR3-5: the web close branches used to decide "this closes the ticket" by the literal ids 4 (Resolved) and 5 (Closed). Status ids are per
 * install, so where 4/5 are named something else they closed a ticket WITHOUT the outtake gate (which asks the status NAME). These helpers
 * resolve the same questions by name; the literal stock ids apply only when the status row cannot be read at all (fail closed, as in the gate).
 */

/** The name of a status id, or null when there is no such row / no table. */
function ticketStatusNameById(mysqli $mysqli, int $statusId): ?string
{
    if ($statusId <= 0) {
        return null;
    }
    $r = @mysqli_query($mysqli, "SELECT ticket_status_name FROM ticket_statuses WHERE ticket_status_id = $statusId LIMIT 1");
    $row = $r ? mysqli_fetch_assoc($r) : null;

    return is_array($row) ? trim((string) $row['ticket_status_name']) : null;
}

/** Is this the "Resolved" status, which the app treats as an immediate alias for Closed? */
function ticketStatusIsResolvedAlias(mysqli $mysqli, int $statusId): bool
{
    $name = ticketStatusNameById($mysqli, $statusId);

    return $name !== null ? $name === 'Resolved' : $statusId === 4;
}

/** Is this the "Closed" status (the one whose selection stamps resolved/closed)? */
function ticketStatusIsClosedName(mysqli $mysqli, int $statusId): bool
{
    $name = ticketStatusNameById($mysqli, $statusId);

    return $name !== null ? $name === 'Closed' : $statusId === 5;
}

/** The install's "Closed" status id by name (active first, lowest id), 5 only when the status table cannot be read. */
function ticketClosedStatusId(mysqli $mysqli): int
{
    $r = @mysqli_query($mysqli, "SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_name = 'Closed' ORDER BY ticket_status_active DESC, ticket_status_id LIMIT 1");
    $row = $r ? mysqli_fetch_row($r) : null;

    return $row ? (int) $row[0] : 5;
}

/** The status a selection really becomes: a "Resolved" selection is an alias for Closed; anything else is unchanged. */
function ticketCloseTargetStatusId(mysqli $mysqli, int $statusId): int
{
    return ticketStatusIsResolvedAlias($mysqli, $statusId) ? ticketClosedStatusId($mysqli) : $statusId;
}

/** Does a selection close the ticket, as chosen OR after the Resolved->Closed alias? The outtake gate asks this. */
function ticketSelectionClosesTicket(mysqli $mysqli, int $statusId): bool
{
    return ticketStatusClosesTicket($mysqli, $statusId) || ticketStatusClosesTicket($mysqli, ticketCloseTargetStatusId($mysqli, $statusId));
}


/**
 * RR4-1..3: SET fragment that closes a ticket by NAME for the system-side closers (automation, cron, portal, guest, comet, RMM) and keeps the
 * stamps consistent with the web handler: the install's Closed status id, resolved_at and closed_at (never overwriting an earlier stamp),
 * and the closer when one is known. Never writes a literal 4/5.
 */
function ticketCloseSetSql(mysqli $mysqli, ?int $closedBy = null, ?int $statusId = null): string
{
    $id = $statusId !== null && $statusId > 0 ? $statusId : ticketClosedStatusId($mysqli);
    $sql = "ticket_status = $id, ticket_resolved_at = COALESCE(ticket_resolved_at, NOW()), ticket_closed_at = COALESCE(ticket_closed_at, NOW())";
    if ($closedBy !== null) {
        $sql .= ', ticket_closed_by = ' . $closedBy;
    }

    return $sql;
}

/** Ids of every status named Resolved (the cron auto-closes tickets sitting in one). Empty when the table cannot be read. */
function ticketResolvedStatusIds(mysqli $mysqli): array
{
    $ids = [];
    $r = @mysqli_query($mysqli, "SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_name = 'Resolved'");
    while ($r && ($row = mysqli_fetch_row($r))) {
        $ids[] = (int) $row[0];
    }

    return $ids;
}

/** The ids of the statuses named Resolved as a comma list for IN (...) / NOT IN (...); '0' (matches nothing) when there is none. */
function ticketResolvedIdsCsv(mysqli $mysqli): string
{
    $ids = ticketResolvedStatusIds($mysqli);

    return $ids ? implode(',', array_map('intval', $ids)) : '0';
}

/**
 * RR4-2b: the system-side closers (cron auto-close, Comet, RMM, automation) never close a ticket whose outtake form is unsigned or whose
 * outtake worksheet is not finalized. Returns true when the ticket is blocked: it is then left open, and ONE internal 'Auto-close skipped'
 * note plus a log entry are recorded (never duplicated on a later run). Returns false when the ticket may be closed.
 */
function ticketSystemCloseBlocked(mysqli $mysqli, int $ticketId): bool
{
    $reason = ticketOuttakeBlockReason($mysqli, $ticketId);
    if ($reason === null) {
        return false;
    }
    $marker = "Auto-close skipped: $reason. The ticket stays open until the outtake is completed.";
    $marker_sql = mysqli_real_escape_string($mysqli, $marker);
    $already = mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM ticket_replies WHERE ticket_reply_ticket_id = $ticketId AND ticket_reply = '$marker_sql' LIMIT 1"));
    if (!$already) {
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$marker_sql', ticket_reply_type = 'Internal', ticket_reply_time_worked = '00:00:00', ticket_reply_by = 0, ticket_reply_ticket_id = $ticketId");
        $t = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_client_id FROM tickets WHERE ticket_id = $ticketId LIMIT 1")) ?: [];
        $ref = (string) ($t['ticket_prefix'] ?? '') . (int) ($t['ticket_number'] ?? 0);
        logAction("Ticket", "Auto-close skipped", "$ref was not auto closed: $reason", (int) ($t['ticket_client_id'] ?? 0), $ticketId);
    }

    return true;
}
