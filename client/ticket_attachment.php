<?php
/**
 * Authenticated serve endpoint for ticket attachments (department portal side).
 *
 * URL: /client/ticket_attachment.php?id=<ticket_attachment_id>[&download=1]
 *
 * Twin of agent/ticket_attachment.php; see its header for why a straight /uploads/ link cannot "View". The serving rule (inline allow-list, nosniff, CSP,
 * Range) is the shared core in agent/includes/kb_media_serve.php.
 *
 * Authorization mirrors client/ticket.php exactly: the ticket must belong to the signed-in contact's department, and a contact who is neither the primary
 * nor a technical contact only sees tickets they raised. On top of that, the portal only ever shows Public and Client replies, so an attachment that hangs
 * off an Internal / System / archived reply is not reachable here either (it would otherwise be fetchable by guessing ids). Every refusal is the same 404.
 */

// Binary endpoint: portal session + function library without the page chrome (same prefix as client/kb_media.php).
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';

define('FROM_KB_MEDIA', true);
require_once $_SERVER['DOCUMENT_ROOT'] . '/agent/includes/kb_media_serve.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/agent/includes/ticket_attachment_lookup.php';

require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/client/includes/check_login.php';

if (!isset($session_client_id)) {
    kbMediaFail(404, 'Not found');
}
$session_client_id = intval($session_client_id);

$attachment_id = intval($_GET['id'] ?? 0);
if ($attachment_id < 1) {
    kbMediaFail(404, 'Not found');
}

$row = ticketAttachmentFindForPortal(
    $mysqli,
    $attachment_id,
    $session_client_id,
    intval($session_contact_id ?? 0),
    !empty($session_contact_primary) || !empty($session_contact_is_technical_contact)
);
if ($row === null) {
    kbMediaFail(404, 'Not found');
}

$reference_name = (string) $row['ticket_attachment_reference_name'];
if (!ticketAttachmentSafeReferenceName($reference_name)) {
    kbMediaFail(404, 'Not found');
}
$file_path = kbMediaResolve(intval($row['ticket_attachment_ticket_id']) . '/' . $reference_name, 'tickets');

kbMediaServe($file_path, (string) $row['ticket_attachment_name'], !empty($_GET['download']));
