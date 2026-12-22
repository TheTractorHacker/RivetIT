<?php
/*
 * Small helpers for the reply list on the ticket page.
 */

/**
 * The attachments of each reply, from the ticket's one attachment query (already limited to this ticket), oldest first.
 *
 * @param iterable<array<string,mixed>> $rows the ticket's attachments, newest first
 * @return array<int,list<array<string,mixed>>> reply id => attachments
 */
function rivetTicketAttachmentsByReply(iterable $rows): array
{
    $out = [];
    foreach ($rows as $a) {
        $reply = (int) ($a['ticket_attachment_reply_id'] ?? 0);
        if ($reply > 0) {
            $out[$reply][] = $a;
        }
    }

    return array_map('array_reverse', $out);
}

/** The template's own indentation removed (a long ticket was half spaces). Only ever given template output, never a reply's text. */
function rivetSqueezeTemplate(string $html): string
{
    return (string) preg_replace('/\n[ \t]+/', "\n", $html);
}
