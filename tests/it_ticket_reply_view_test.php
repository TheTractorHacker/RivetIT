<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// The reply list: attachments grouped from one query, template indentation removed. php tests/it_ticket_reply_view_test.php
$root = dirname(__DIR__);
require_once $root . '/includes/ticket_reply_view.php';
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail) { echo ($c ? '  ok   ' : '  FAIL ') . "$l\n"; $fail += $c ? 0 : 1; };
$a = static fn (int $id, ?int $reply): array => ['ticket_attachment_id' => $id, 'ticket_attachment_reply_id' => $reply];
// newest first, as the query returns them: reply 2 has three, reply 3 (an internal note) has one, reply 1 has none, one belongs to the ticket itself
$by = rivetTicketAttachmentsByReply([$a(9, 3), $a(8, 2), $a(7, null), $a(6, 2), $a(5, 2)]);
$ok(!isset($by[1]), 'a reply without attachments has none');
$ok(array_column($by[2], 'ticket_attachment_id') === [5, 6, 8], 'a reply with several lists them oldest first');
$ok(array_column($by[3], 'ticket_attachment_id') === [9] && count($by) === 2, 'an internal note keeps its file; ticket files are not a reply\'s');
$ok(rivetSqueezeTemplate("<div>\n        <b>x</b>\n\t\t</div>") === "<div>\n<b>x</b>\n</div>", 'indentation goes, line breaks stay');
$t = (string) file_get_contents("$root/agent/ticket.php");
$ok(str_contains($t, 'echo rivetSqueezeTemplate(ob_get_clean()); echo $ticket_reply; ob_start();'), 'the reply text is printed outside the squeezed buffer');
$ok(!str_contains($t, 'WHERE ticket_attachment_reply_id = $ticket_reply_id'), 'no query per reply');
$js = (string) file_get_contents("$root/js/live_ticket.js");
$ok(str_contains($js, 'event.data !== undefined') && str_contains($js, '180000'), 'a stream that cannot work falls back to polling and is tried again');
exit($fail ? 1 : 0);
