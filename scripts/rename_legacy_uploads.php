#!/usr/bin/env php
<?php

/*
 * Rename uploads that still have the old guessable md5-based names (IT-DATA-1). Dry run unless --apply is given.
 *
 *   php scripts/rename_legacy_uploads.php            list what would be renamed and what would be skipped
 *   php scripts/rename_legacy_uploads.php --apply    do it
 *
 * Old URLs of the renamed files stop working. Take a backup first. Details: includes/legacy_upload_rename.php.
 */

if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.\n");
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
