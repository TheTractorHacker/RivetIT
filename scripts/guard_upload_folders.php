#!/usr/bin/env php
<?php

/*
 * Put the empty index.php guard (IT-DS-34 / IT-DELTA-13) into every folder under uploads/ that lacks one, and the "Require all denied"
 * .htaccess into uploads/kb, uploads/training and uploads/task_attachments. Idempotent; no database or config needed.
 *
 *   php scripts/guard_upload_folders.php [--dry-run] [uploads-dir]
 *
 * Run it once on an existing install (folders created before the guard existed), and after any restore that copies uploads/ from a backup
 * (the backup keeps whatever guards it held when it was taken). Symlinks are never followed, and a name that already exists (a planted link,
 * even a dangling one) is never written through: the files are created with fopen(..., 'x') (O_CREAT|O_EXCL). Run it as the web user
 * (sudo -u www-data php scripts/guard_upload_folders.php); it refuses to run as root. Exit 0 when done, 1 when a write failed, 2 on a bad argument.
 */

if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.\n");
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "Error: do not run this as root (the web user can plant links in uploads/ and root would write through them). Run: sudo -u www-data php scripts/guard_upload_folders.php\n");
    exit(2);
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
$failed = 0;
/** Create $path with $data only when nothing exists under that name (a symlink, dangling or not, counts as existing). */
$create = function (string $path, string $data) use (&$failed): bool {
    $h = @fopen($path, 'x');
    if ($h === false) {
        if (!is_link($path) && !file_exists($path)) {
            fwrite(STDERR, "warning: cannot write $path\n");
            $failed++;
        } else {
            fwrite(STDERR, "warning: $path already exists as a link or file I did not create; left alone\n");
            $failed++;
        }
        return false;
    }
    fwrite($h, $data);
    fclose($h);
    return true;
};
$walk = function (string $dir) use (&$walk, $dry, $denied, $root, &$made, &$failed, $create): void {
    if (is_link($dir . '/index.php')) {
        fwrite(STDERR, "warning: $dir/index.php is a symlink; left alone\n");
        $failed++;
    } elseif (!file_exists($dir . '/index.php')) {
        echo ($dry ? 'would guard  ' : 'guarded      ') . $dir . "\n";
        if (!$dry) {
            $create($dir . '/index.php', '');
        }
        $made++;
    }
    $rel = trim(substr($dir, strlen($root)), '/');
    if (preg_match('#^(kb|training|task_attachments)(/|$)#', $rel)) {
        if (is_link($dir . '/.htaccess')) {
            fwrite(STDERR, "warning: $dir/.htaccess is a symlink; left alone\n");
            $failed++;
        } elseif (!file_exists($dir . '/.htaccess')) {
            echo ($dry ? 'would deny   ' : 'denied       ') . $dir . "\n";
            if (!$dry) {
                $create($dir . '/.htaccess', $denied);
            }
            $made++;
        }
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
exit($failed > 0 ? 1 : 0);
