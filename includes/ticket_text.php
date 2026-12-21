<?php
/*
 * Text from outside the app (an alert, a computer, its agent or the person at it) on its way into a ticket. Ticket details and replies are stored as HTML,
 * so such text is escaped before it is stored; a subject is plain text that some e-mails print unescaped, so it loses its angle brackets.
 */

/** @param list<string> $lines plain lines @return string HTML, one line per entry */
function rivetTicketLinesHtml(array $lines): string
{
    return implode("<br>\n", array_map(static fn (string $l): string => nl2br(htmlspecialchars(mb_scrub($l, 'UTF-8'), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), false), $lines));
}

/** A multi-line plain text as ticket HTML. */
function rivetTicketTextHtml(string $text): string
{
    return nl2br(htmlspecialchars(mb_scrub($text, 'UTF-8'), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
}

/** Ticket HTML as plain text, for the places that show no HTML (prompts, calendar bodies, signing pages, PDFs). Escape the result again before it goes into HTML. */
function rivetTicketPlain(?string $html): string
{
    return trim(html_entity_decode(strip_tags((string) preg_replace('~<br\s*/?>\r?\n?|</(p|div|li|h[1-6]|tr)>~i', "\n", (string) $html)), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
}

/** A ticket subject made from outside text. */
function rivetTicketSubjectText(string $subject): string
{
    return str_replace(['<', '>'], ['(', ')'], mb_scrub($subject, 'UTF-8'));
}
