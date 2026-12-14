<?php
declare(strict_types=1);

/*
 * IT-DS-22: the worksheet handlers authorised on a POSTed ticket_id but acted on any worksheet_id. A worksheet is only
 * addressable through the ticket it belongs to, and a customer-signed worksheet is read-only for save / complete / delete.
 */

if (!function_exists('worksheetForTicket')) {
    /**
     * @return array{worksheet_id:int, ticket_id:int, template_id:int, signed:bool}|null  null when the worksheet does not exist or belongs to another ticket
     */
    function worksheetForTicket(\mysqli $mysqli, int $worksheetId, int $ticketId): ?array
    {
        if ($worksheetId <= 0 || $ticketId <= 0) {
            return null;
        }
        $stmt = mysqli_prepare($mysqli, 'SELECT worksheet_id, worksheet_ticket_id, worksheet_template_id, worksheet_signed_at FROM ticket_worksheets WHERE worksheet_id = ? AND worksheet_ticket_id = ? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'ii', $worksheetId, $ticketId);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$row) {
            return null;
        }

        return [
            'worksheet_id' => (int) $row['worksheet_id'],
            'ticket_id'    => (int) $row['worksheet_ticket_id'],
            'template_id'  => (int) $row['worksheet_template_id'],
            'signed'       => $row['worksheet_signed_at'] !== null,
        ];
    }
}
