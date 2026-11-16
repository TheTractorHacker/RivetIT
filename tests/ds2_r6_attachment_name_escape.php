<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-10: e-mail attachment names are raw until the single escape at the INSERT (no stray backslash for an apostrophe). */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$src = (string) file_get_contents("$root/functions.php");
preg_match('/function ticketAttachmentRawName\(.*?\n}\n/s', $src, $m);
$ok(isset($m[0]), 'helper present');
eval($m[0]);
$ok(ticketAttachmentRawName("O'Brien report.pdf") === "O'Brien report.pdf", "apostrophe name stays raw");
$ok(ticketAttachmentRawName("  <b>x</b>.pdf ") === 'x.pdf', 'tags stripped, trimmed');
$ok(ticketAttachmentRawName("caf\xe9.pdf") === 'café.pdf', 'non-UTF-8 name converted');
// what reaches SQL is escaped exactly once
$esc = addcslashes(ticketAttachmentRawName("O'Brien.pdf"), "'\\");
$ok($esc === "O\\'Brien.pdf" && stripslashes($esc) === "O'Brien.pdf", 'one escape round-trips to the original name');
$ok(substr_count($src, '$ticket_attachment_name = ticketAttachmentRawName($att_name);') >= 4, 'addTicket and addReply (saved and blocked branches) use the raw helper');
$ok(!preg_match('/ticket_attachment_name = sanitizeInput\(/', $src), 'no sanitizeInput() before mysqli_real_escape_string on attachment names');
exit($fails === 0 ? 0 : 1);
