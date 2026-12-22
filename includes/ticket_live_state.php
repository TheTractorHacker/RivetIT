<?php
/*
 * What a ticket page needs to know when it has no live stream: the status and the newest reply and chat message. A customer never learns about internal notes.
 */

/** @return array{status_id:int,status_name:string,status_color:string,reply_id:int,chat_id:int} */
function rivetTicketLiveState(\mysqli $mysqli, int $ticketId, bool $portal): array
{
    $one = static function (string $sql) use ($mysqli): array {
        $r = mysqli_query($mysqli, $sql);

        return ($r ? mysqli_fetch_assoc($r) : null) ?: [];
    };
    $s = $one("SELECT ticket_status_id, ticket_status_name, ticket_status_color FROM tickets LEFT JOIN ticket_statuses ON ticket_status_id = ticket_status WHERE ticket_id = $ticketId");
    $visible = $portal ? " AND ticket_reply_type <> 'Internal'" : '';
    $reply = $one("SELECT COALESCE(MAX(ticket_reply_id), 0) AS n FROM ticket_replies WHERE ticket_reply_ticket_id = $ticketId AND ticket_reply_archived_at IS NULL$visible");
    $chat = $one("SELECT COALESCE(MAX(id), 0) AS n FROM ticket_chat_messages WHERE ticket_id = $ticketId");

    return ['status_id' => (int) ($s['ticket_status_id'] ?? 0), 'status_name' => (string) ($s['ticket_status_name'] ?? ''), 'status_color' => (string) ($s['ticket_status_color'] ?? ''),
        'reply_id' => (int) ($reply['n'] ?? 0), 'chat_id' => (int) ($chat['n'] ?? 0)];
}
