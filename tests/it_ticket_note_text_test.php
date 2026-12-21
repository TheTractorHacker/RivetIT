<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Typed names and comments in ticket notes are shown as written. php tests/it_ticket_note_text_test.php
$root = dirname(__DIR__);
require_once $root . '/includes/ticket_note_text.php';
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail) { echo ($c ? '  ok   ' : '  FAIL ') . "$l\n"; $fail += $c ? 0 : 1; };
$ok(rivetNoteText('<em>Sam</em> "desk"') === '&lt;em&gt;Sam&lt;/em&gt; "desk"', 'markup is text and quotes are as typed');
$ok(str_contains((string) file_get_contents("$root/functions.php"), 'rivetNoteText($comment)'), 'the rating note uses it');
$ok(str_contains((string) file_get_contents("$root/api/v1/worksheets.php"), 'rivetNoteText('), 'the signing note uses it');
exit($fail ? 1 : 0);
