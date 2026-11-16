<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-84: the share-link key (#ek=...) does not stay in email_queue.
 * php tests/mail_share_key_ds84.php   (pure checks run without a DB; the DB part needs RIVETIT_TEST_DB_NAME/USER/PASS, name must contain "scratch") */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
foreach (['mailQueueScrubShareKey', 'mailQueueScrubSentShareKey', 'mailQueueScrubStoredShareKeys'] as $fn) { dsF_load_function($root . '/functions.php', $fn); }
// MAX_ATTEMPTS comes from a real class file.
require_once $root . '/src/Mail/MailQueuePolicy.php';

$key = 'AbC123_-xyzXYZ09';
$body = "Hello,<br><a href=\\'https://x.example/guest/guest_view_item.php?id=5&key=abc#ek=$key\\'>Click here</a><br>--";
$clean = mailQueueScrubShareKey($body);
dsF_ok(!str_contains($clean, $key) && str_contains($clean, '#ek=REDACTED') && str_contains($clean, 'id=5&key=abc'), 'the key is replaced, the rest of the link kept');
dsF_ok(mailQueueScrubShareKey($clean) === $clean, 'scrubbing is idempotent');
dsF_ok(mailQueueScrubShareKey('no key here') === 'no key here', 'a body without a key is unchanged');
$src = (string) file_get_contents($root . '/cron/mail_queue.php');
$send = strpos($src, 'UPDATE email_queue SET email_status = 3');
$scrub = strpos($src, 'mailQueueScrubSentShareKey(');
dsF_ok($scrub !== false && $send !== false && $scrub > strpos($src, '(string)$row[\'email_content\']') && $scrub > $send, 'cron/mail_queue.php scrubs once the message is out and marked sent (the clean-up in cron.php catches a crash in between)');
dsF_ok(str_contains((string) file_get_contents($root . '/cron/cron.php'), 'mailQueueScrubStoredShareKeys($mysqli)'), 'cron.php runs the one-time clean-up');

if (getenv('RIVETIT_TEST_DB_NAME')) {
    $db = dsF_db();
    $ins = function (int $status, int $attempts, string $content) use ($db): int {
        $s = mysqli_prepare($db, "INSERT INTO email_queue (email_recipient, email_recipient_name, email_from, email_from_name, email_subject, email_content, email_status, email_attempts) VALUES ('a@b.test','A','f@b.test','F','s',?,?,?)");
        mysqli_stmt_bind_param($s, 'sii', $content, $status, $attempts);
        mysqli_stmt_execute($s);
        return (int) $db->insert_id;
    };
    $get = fn (int $id): string => (string) mysqli_fetch_row(mysqli_query($db, "SELECT email_content FROM email_queue WHERE email_id = $id"))[0];
    $queued = $ins(0, 0, $body); $sent = $ins(3, 1, $body); $retry = $ins(2, 2, $body); $dead = $ins(2, 5, $body); $perm = $ins(2, 99, $body); $plain = $ins(3, 1, 'x');
    $n = mailQueueScrubStoredShareKeys($db);
    dsF_ok($n === 3, "clean-up changed the sent + exhausted + permanently failed rows (changed $n)");
    dsF_ok(str_contains($get($queued), $key), 'a queued message keeps the real link (it still has to be sent)');
    dsF_ok(str_contains($get($retry), $key), 'a message that will be retried keeps the real link');
    dsF_ok(!str_contains($get($sent), $key) && !str_contains($get($dead), $key) && !str_contains($get($perm), $key), 'sent / given-up rows no longer contain the key');
    dsF_ok($get($plain) === 'x', 'unrelated rows are untouched');
    dsF_ok(mailQueueScrubStoredShareKeys($db) === 0, 'second run changes nothing (idempotent)');
    dsF_ok(mailQueueScrubSentShareKey($db, $queued, $get($queued)) === true && !str_contains($get($queued), $key), 'the per-message scrub used by the sender removes the key');
    mysqli_query($db, "DELETE FROM email_queue WHERE email_recipient = 'a@b.test'");
} else {
    echo "SKIP  DB part (RIVETIT_TEST_DB_NAME not set)\n";
}
dsF_done();
