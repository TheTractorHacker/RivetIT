<?php
/*
 * Demo data for the "Projects and tasks" guide page (group "work"): the bytes of the one file that
 * 41-work-tasks.sql attaches to a task ("ap-placement-plan.txt").
 *
 *   RIVETIT_APP_DIR=<app dir> php docs/user-guide/tools/seed/42-work-task-file.php
 *
 * Task files live in <app>/uploads/task_attachments/<40 hex characters>, with no extension. The SQL seed
 * stores that fixed reference, this script writes the matching file. Re-running overwrites the same file.
 * The text is invented.
 */

if (php_sapi_name() !== 'cli') {
    exit("Run this from the command line.\n");
}

$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
if (!is_dir($app)) {
    fwrite(STDERR, "42-work-task-file: cannot find the app directory '$app'. Set RIVETIT_APP_DIR.\n");
    exit(1);
}

const REFERENCE = 'a11ce5d0c0de00000000000000000000000f10e1';

$dir = $app . '/uploads/task_attachments';
if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
    fwrite(STDERR, "42-work-task-file: cannot create $dir\n");
    exit(1);
}

$text = "Access point placement plan - Plant 1 (example data)\n"
    . "AP-01 to AP-04: west wall, brackets at 3.2 m\n"
    . "AP-05 to AP-08: east wall, brackets at 3.2 m\n"
    . "AP-09: loading dock door 2\n"
    . "AP-10: loading dock door 4\n"
    . "Each access point gets its own PoE port; note the port number in the asset record.\n";
// Pad to the size the SQL seed records, so the file list shows the same size as the file on disk.
$text = str_pad($text, 412, ' ');
file_put_contents($dir . '/' . REFERENCE, substr($text, 0, 412));
@chmod($dir . '/' . REFERENCE, 0640);
echo "42-work-task-file: wrote the attachment file\n";
