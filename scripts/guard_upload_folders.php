#!/usr/bin/env php
<?php

/*
 * Put the empty index.php guard (IT-DS-34 / IT-DELTA-13) into every folder under uploads/ that lacks one, and the "Require all denied"
 * .htaccess into uploads/kb, uploads/training and uploads/task_attachments. Idempotent; no database or config needed.
 *
 *   php scripts/guard_upload_folders.php [--dry-run] [uploads-dir]
 *
 * Run it once on an existing install (folders created before the guard existed), and after any restore that copies uploads/ from a backup
 * (the backup keeps whatever guards it held when it was taken). Symlinks are never followed. Exit 0 when done, 2 on a bad argument.
 */

if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.\n");
}
$dry = in_array('--dry-run', $argv, true);
$args = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '--dry-run'));
$root = $args[0] ?? dirname(__DIR__) . '/uploads';
if (!is_dir($root) || is_link($root)) {
    fwrite(STDERR, "Error: $root is not a directory (or is a symlink).\n");
    exit(2);
}
$denied = "# IT-DS-34: never served directly; files are delivered by a PHP script after an access check.\nRequire all denied\n";
$made = 0;
$walk = function (string $dir) use (&$walk, $dry, $denied, $root, &$made): void {
    // IT-RT4: a symlink named index.php / .htaccess (dangling or not) is reported and never written through
    foreach (['index.php', '.htaccess'] as $guard) {
        if (is_link($dir . '/' . $guard)) {
            fwrite(STDERR, "warning: $dir/$guard is a symlink, left alone\n");
        }
    }
    if (!is_file($dir . '/index.php') && !is_link($dir . '/index.php')) {
        echo ($dry ? 'would guard  ' : 'guarded      ') . $dir . "\n";
        if (!$dry && @file_put_contents($dir . '/index.php', '') === false) {
            fwrite(STDERR, "warning: cannot write $dir/index.php\n");
        }
        $made++;
    }
    $rel = trim(substr($dir, strlen($root)), '/');
    if (preg_match('#^(kb|training|task_attachments)(/|$)#', $rel) && !is_file($dir . '/.htaccess') && !is_link($dir . '/.htaccess')) {
        echo ($dry ? 'would deny   ' : 'denied       ') . $dir . "\n";
        if (!$dry) {
            @file_put_contents($dir . '/.htaccess', $denied);
        }
        $made++;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        if (is_dir($p) && !is_link($p)) {
            $walk($p);
        }
    }
};
$walk(rtrim($root, '/'));
echo $made . ($dry ? " change(s) would be made.\n" : " change(s) made.\n");
exit(0);
