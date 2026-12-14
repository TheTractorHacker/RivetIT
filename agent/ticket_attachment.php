<?php
/**
 * Authenticated serve endpoint for ticket attachments (agent side).
 *
 * URL: /agent/ticket_attachment.php?id=<ticket_attachment_id>[&download=1]
 *
 * WHY: nginx stamps `Content-Disposition: attachment` on everything under /uploads/ on purpose (it is what stops an uploaded .svg or .html running script
 * at this origin), so a link straight at /uploads/tickets/<id>/<name> can only ever download. The ticket page's "View" therefore has to go through PHP,
 * behind the session, with a type this code decides from the real bytes. That decision (inline allow-list of PDF, raster images and video; never html,
 * xhtml, svg or xml; nosniff, CSP, no-store, Range support) lives once, in agent/includes/kb_media_serve.php, shared with the Knowledge Base. Read the rule
 * there; it is reused here, not re-derived.
 *
 * Authorization mirrors agent/ticket.php: module_support (read) AND the ticket must be one the agent may open - when the agent is restricted to some
 * departments (client_access_string) the ticket's department must be one of them, or 0 (no department). The id selects a row; nothing else in the
 * request reaches the filesystem. Every refusal is the same 404 so an id's existence is not disclosed.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';

define('FROM_KB_MEDIA', true);
require_once $_SERVER['DOCUMENT_ROOT'] . '/agent/includes/kb_media_serve.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/agent/includes/ticket_attachment_lookup.php';

// Same module gate as agent/ticket.php, but a binary fetch must answer with a status code, not the app's HTML 403 page.
$support_level = lookupUserPermission('module_support');
if (!$support_level || $support_level < 1) {
    kbMediaFail(404, 'Not found');
}

$attachment_id = intval($_GET['id'] ?? 0);
if ($attachment_id < 1) {
    kbMediaFail(404, 'Not found');
}

$row = ticketAttachmentFindForAgent($mysqli, $attachment_id, (string) ($client_access_string ?? ''));
if ($row === null) {
    kbMediaFail(404, 'Not found');
}

// A row is not a trust boundary: validate the stored name again, then prove containment under uploads/tickets with realpath().
$reference_name = (string) $row['ticket_attachment_reference_name'];
if (!ticketAttachmentSafeReferenceName($reference_name)) {
    kbMediaFail(404, 'Not found');
}
$file_path = kbMediaResolve(intval($row['ticket_attachment_ticket_id']) . '/' . $reference_name, 'tickets');

kbMediaServe($file_path, (string) $row['ticket_attachment_name'], !empty($_GET['download']));
