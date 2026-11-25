<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-10 / IT-DS-54: mail values are escaped once, at the bound-parameter sink. No DB.  php tests/dsF_mail_escape.php */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
dsF_load_function($root . '/includes/mail_templates.php', 'mailTemplateUndoSqlEscape');
dsF_ok(mailTemplateUndoSqlEscape(mysqli_escape_string_stub("Pat O'Brien")) === "Pat O'Brien", 'a sanitizeInput-style escaped display name is stored unescaped');
function mysqli_escape_string_stub(string $s): string { return strtr($s, ["\\" => "\\\\", "'" => "\\'", '"' => '\\"', "\n" => "\\n", "\r" => "\\r", "\0" => "\\0", "\x1a" => "\\Z"]); }
dsF_ok(mailTemplateUndoSqlEscape('Plain Name') === 'Plain Name', 'a plain name is unchanged');
$q = (string) file_get_contents($root . '/functions.php');
dsF_ok(str_contains($q, "mailTemplateUndoSqlEscape(strval(\$email['recipient_name']))") && str_contains($q, "!empty(\$email['recipient_name_raw'])"), 'addToMailQueue undoes caller escaping of recipient_name unless the caller says it is raw (IT-RT12)');
$a = substr($q, strpos($q, 'function addReply('));
$a = substr($a, 0, strpos($a, "\nfunction ", 10) ?: strlen($a));
dsF_ok(!str_contains($a, '$message_esc";') && !preg_match('/\$(tech_name|tech_email|client_name|ticket_subject) = sanitizeInput/', $a), 'addReply no longer builds mail text from SQL-escaped values');
$t = substr($q, strpos($q, 'function addTicket('), 6000);
dsF_ok(!preg_match('/\$client_name = sanitizeInput/', $t), 'addTicket internal mail uses an unescaped department name');
dsF_done();
