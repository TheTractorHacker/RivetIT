<?php
/** A typed name or comment on its way into a ticket note, which is stored as HTML: shown as written. */
function rivetNoteText(string $text): string
{
    return nl2br(htmlspecialchars(mb_scrub($text, 'UTF-8'), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
}
