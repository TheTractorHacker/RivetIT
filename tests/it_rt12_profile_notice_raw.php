<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 lane D: the account-security notices in agent/user/post/profile.php (e-mail changed, password changed, 2FA disabled) queue RAW values: the sender, recipient, subject and
 * body were sanitizeInput() copies (O\'Brien) bound as they were, so the notice went to a mis-addressed recipient and showed backslashes. Source check + the undo they use. */
require __DIR__ . '/dsF_lib.php';
dsF_load_function(dirname(__DIR__) . '/includes/mail_templates.php', 'mailTemplateUndoSqlEscape');
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/user/post/profile.php');
dsF_ok(substr_count($src, 'addToMailQueue($data)') === 3, '1a: three notices');
dsF_ok(substr_count($src, "'recipient' => mailTemplateUndoSqlEscape((string)") === 3 && substr_count($src, "'subject' => mailTemplateUndoSqlEscape((string)") === 3 && substr_count($src, "'body' => mailTemplateUndoSqlEscape((string)") === 3 && substr_count($src, "'from_name' => mailTemplateUndoSqlEscape((string)") === 3 && substr_count($src, "'from' => mailTemplateUndoSqlEscape((string)") === 3, '1b: every notice undoes the sanitizeInput() escaping on recipient, sender, subject and body');
dsF_ok(mailTemplateUndoSqlEscape("o\\'brien@example.test") === "o'brien@example.test" && mailTemplateUndoSqlEscape("O\\'Neil Support") === "O'Neil Support", '1c: an apostrophe account / from-name comes out as typed');
dsF_done();
