<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 lane D: addToMailQueue() stores a recipient name as handed over when the caller says it is raw ('recipient_name_raw'); the legacy path still undoes sanitizeInput().
 * Real addToMailQueue + real email_queue table on the scratch DB; every agent/post/task.php approval mail passes the flag. */
require __DIR__ . '/dsF_lib.php';
$db = dsF_db();
$mysqli = $db;
require_once dirname(__DIR__) . '/src/Mail/MessageId.php';
dsF_load_function(dirname(__DIR__) . '/includes/mail_templates.php', 'mailTemplateUndoSqlEscape');
foreach (['addToMailQueue', 'sanitizeInput'] as $fn) { dsF_load_function(dirname(__DIR__) . '/functions.php', $fn); }
$db->query("DELETE FROM email_queue");
$base = ['from' => 'a@r12d.test', 'from_name' => 'F', 'recipient' => 'r@r12d.test', 'subject' => 's', 'body' => 'b'];
addToMailQueue([$base + ['recipient_name' => 'ACME\\nobody']]);
addToMailQueue([$base + ['recipient_name' => 'ACME\\nobody', 'recipient_name_raw' => true]]);
addToMailQueue([$base + ['recipient_name' => "Pat O\\'Neil"]]);
$names = array_column($db->query("SELECT email_recipient_name FROM email_queue ORDER BY email_id")->fetch_all(MYSQLI_ASSOC), 'email_recipient_name');
dsF_ok(($names[0] ?? '') === "ACME\nobody", '1a: without the flag the legacy undo still turns \\n into a newline (before: every raw name was mangled this way)');
dsF_ok(($names[1] ?? '') === 'ACME\\nobody', '1b: with the flag a raw DOMAIN\\user-style name is stored as typed');
dsF_ok(($names[2] ?? '') === "Pat O'Neil", '1c: a sanitizeInput() name without the flag still comes out plain');
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/post/task.php');
dsF_ok(substr_count($src, "'recipient_name' =>") === substr_count($src, "'recipient_name_raw' => true"), '1d: every recipient_name in task.php carries the raw flag');
$db->query("DELETE FROM email_queue");
dsF_done();
