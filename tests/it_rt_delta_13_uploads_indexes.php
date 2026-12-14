<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-13 (IT-DS-34): uploads/.htaccess disables listings, and every folder mkdirMissing() creates gets an index.php guard. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$h = (string) file_get_contents($root . '/uploads/.htaccess');
dsF_ok(preg_match('/^Options\s.*-Indexes/m', $h) === 1, 'uploads/.htaccess carries -Indexes');
dsF_ok(preg_match('/^Options\s.*-ExecCGI/m', $h) === 1, '... and -ExecCGI');
dsF_load_function($root . '/functions.php', 'uploadFolderGuard');
dsF_load_function($root . '/functions.php', 'mkdirMissing');
$base = sys_get_temp_dir() . '/itrt13_' . bin2hex(random_bytes(4));
mkdir($base);
// uploadFolderGuard only acts inside uploads/: point the check at a real uploads subfolder of a scratch copy is not possible, so exercise the real folder name rules
$dir = $root . '/uploads/_itrt13_' . bin2hex(random_bytes(3));
mkdirMissing($dir);
dsF_ok(is_dir($dir) && is_file("$dir/index.php"), 'a folder created at runtime under uploads/ gets an index.php');
@unlink("$dir/index.php"); @unlink("$dir/.htaccess"); @rmdir($dir); @rmdir($base);
dsF_done();
