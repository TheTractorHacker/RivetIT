<?php
/**
 * Authorization + lookup for the ticket attachment serve endpoints (agent/ticket_attachment.php, client/ticket_attachment.php).
 *
 * Split out of the endpoints so the "may this principal open this attachment" rule is a plain function a test can run against a scratch database.
 * Nothing here touches the filesystem or sends output; the endpoints hand the result to the shared serving core (agent/includes/kb_media_serve.php).
 * Both functions return the attachment row (name, reference name, ticket id) or null, and null is the ONLY failure signal, so a caller cannot tell
 * "no such id" from "not yours" and the endpoint answers an identical 404 for both.
 */

/**
 * Agent side. Mirrors agent/ticket.php: when the agent is restricted to some departments ($client_access_string, e.g. "3,7") the ticket's department must
 * be one of them or 0 (a ticket with no department). An empty string means unrestricted. The module_support permission is checked by the caller.
 */
function ticketAttachmentFindForAgent(mysqli $mysqli, int $attachment_id, string $client_access_string): ?array
{
    if ($attachment_id < 1) {
        return null;
    }
    $scope_sql = '';
    if ($client_access_string !== '') {
        $ids = array_map('intval', explode(',', $client_access_string));
        $scope_sql = 'AND tickets.ticket_client_id IN (0,' . implode(',', $ids) . ')';
    }
    $res = mysqli_query(
        $mysqli,
        "SELECT ticket_attachments.ticket_attachment_name,
                ticket_attachments.ticket_attachment_reference_name,
                ticket_attachments.ticket_attachment_ticket_id
         FROM ticket_attachments
         INNER JOIN tickets ON tickets.ticket_id = ticket_attachments.ticket_attachment_ticket_id
         WHERE ticket_attachments.ticket_attachment_id = $attachment_id
         $scope_sql
         LIMIT 1"
    );
    $row = $res ? mysqli_fetch_assoc($res) : null;
    return $row ?: null;
}

/**
 * Portal side. Mirrors client/ticket.php: the ticket belongs to the contact's department, and a contact who is neither the primary nor a technical contact
 * only sees tickets they raised. The portal also only ever shows Public and Client replies, so an attachment hanging off an Internal / System / archived
 * reply (or off a reply of another ticket) is refused too.
 */
function ticketAttachmentFindForPortal(mysqli $mysqli, int $attachment_id, int $client_id, int $contact_id, bool $sees_all_department_tickets): ?array
{
    if ($attachment_id < 1 || $client_id < 1) {
        return null;
    }
    $contact_sql = $sees_all_department_tickets ? '' : "AND tickets.ticket_contact_id = $contact_id";
    $res = mysqli_query(
        $mysqli,
        "SELECT ticket_attachments.ticket_attachment_name,
                ticket_attachments.ticket_attachment_reference_name,
                ticket_attachments.ticket_attachment_ticket_id
         FROM ticket_attachments
         INNER JOIN tickets ON tickets.ticket_id = ticket_attachments.ticket_attachment_ticket_id
         LEFT JOIN ticket_replies ON ticket_replies.ticket_reply_id = ticket_attachments.ticket_attachment_reply_id
         WHERE ticket_attachments.ticket_attachment_id = $attachment_id
           AND tickets.ticket_client_id = $client_id
           $contact_sql
           AND (ticket_attachments.ticket_attachment_reply_id IS NULL
                OR (ticket_replies.ticket_reply_id IS NOT NULL
                    AND ticket_replies.ticket_reply_ticket_id = tickets.ticket_id
                    AND ticket_replies.ticket_reply_archived_at IS NULL
                    AND ticket_replies.ticket_reply_type IN ('Public', 'Client')))
         LIMIT 1"
    );
    $row = $res ? mysqli_fetch_assoc($res) : null;
    return $row ?: null;
}

/**
 * Is this stored reference name a bare file name? Ticket reference names come from several writers (upload, email-in, outtake, API), so the strict KB
 * pattern is not applied; instead refuse anything that is not a plain name (separators, control bytes, a leading dot). kbMediaResolve()'s realpath
 * containment still has the last word.
 */
function ticketAttachmentSafeReferenceName(string $name): bool
{
    return $name !== '' && strlen($name) <= 255 && $name[0] !== '.' && !preg_match('/[\/\\\\\x00-\x1F\x7F]/', $name);
}
