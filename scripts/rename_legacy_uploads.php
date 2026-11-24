#!/usr/bin/env php
<?php

/*
 * Rename uploads that still have the old guessable md5-based names (IT-DATA-1). Dry run unless --apply is given.
 *
 *   sudo -u www-data php scripts/rename_legacy_uploads.php            list what would be renamed and what would be skipped
 *   sudo -u www-data php scripts/rename_legacy_uploads.php --apply    do it (refuses to run as root)
 *
 * Old URLs of the renamed files stop working. Take a backup first. Details: includes/legacy_upload_rename.php.
 */

if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.\n");
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    // IT-RT5: this loads config.php, functions.php and includes/ from a folder the web user can rewrite, so as root it would run that user's code
    fwrite(STDERR, "Error: do not run this as root (it loads the application code, which the web user can rewrite). Run: sudo -u www-data php scripts/rename_legacy_uploads.php\n");
    exit(2);
}
$root = dirname(__DIR__);
chdir($root);
$apply = in_array('--apply', $argv, true);
if (in_array('--help', $argv, true)) {
    echo "Usage: php scripts/rename_legacy_uploads.php [--apply]\n";
    exit(0);
}
require_once $root . '/config.php';
require_once $root . '/functions.php';
require_once $root . '/includes/legacy_upload_rename.php';
$conn = $GLOBALS['mysqli'] ?? null;
if (!$conn instanceof mysqli) {
    fwrite(STDERR, "Error: no database connection.\n");
    exit(2);
}
$r = rivetRenameLegacyUploads($conn, $root . '/uploads', $apply);
foreach ($r['planned'] as $l) { echo "would rename  $l\n"; }
foreach ($r['mapping'] as $l) { echo "renamed       $l\n"; }
foreach ($r['skipped'] as $l) { echo "skipped       $l\n"; }
echo $apply ? "Renamed {$r['renamed']} file(s), skipped " . count($r['skipped']) . ".\n" : count($r['planned']) . ' file(s) would be renamed, ' . count($r['skipped']) . " skipped. Re-run with --apply.\n";
exit(0);
