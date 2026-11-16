<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-34: folders the app creates under uploads/ get an empty index.php; kb/training/task_attachments also get a deny file.
 * php tests/upload_folder_guard_ds34.php  (filesystem only, in a temp dir) */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
foreach (['mkdirMissing', 'uploadFolderGuard'] as $fn) { dsF_load_function($root . '/functions.php', $fn); }

$base = sys_get_temp_dir() . '/rivetit_ds34_' . bin2hex(random_bytes(4));
mkdir($base);
register_shutdown_function(static function () use ($base): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($base);
});
$u = $base . '/uploads';
mkdirMissing($u);
mkdirMissing("$u/tickets/");
mkdirMissing("$u/tickets/42");
dsF_ok(is_file("$u/index.php") && is_file("$u/tickets/index.php") && is_file("$u/tickets/42/index.php"), 'new upload folders (top level, per-type, per-object) each get an index.php');
dsF_ok(filesize("$u/tickets/42/index.php") === 0, 'the index.php is empty (nothing to execute)');
dsF_ok(!is_file("$u/tickets/42/.htaccess"), 'ticket attachment folders are not denied (they are linked directly)');
foreach (['kb', 'training', 'task_attachments'] as $t) {
    mkdirMissing("$u/$t/");
    mkdirMissing("$u/$t/7");
    dsF_ok(is_file("$u/$t/.htaccess") && is_file("$u/$t/7/.htaccess") && str_contains((string) file_get_contents("$u/$t/7/.htaccess"), 'Require all denied') && is_file("$u/$t/7/index.php"), "uploads/$t and its object folders get index.php + Require all denied");
}
mkdirMissing("$u/mail_requests/"); mkdirMissing("$u/mail_requests/9");
dsF_ok(is_file("$u/mail_requests/9/index.php") && !is_file("$u/mail_requests/9/.htaccess"), 'mail_requests / contracts folders get index.php only (their files are linked directly)');
// an existing folder without an index (created before this fix) is guarded the next time the app touches it
mkdir("$u/tickets/old");
mkdirMissing("$u/tickets/old");
dsF_ok(is_file("$u/tickets/old/index.php"), 'an older folder without index.php gets one when next used');
// an existing index.php is never overwritten
file_put_contents("$u/tickets/keep/../old/index.php", 'x');
mkdirMissing("$u/tickets/old");
dsF_ok(file_get_contents("$u/tickets/old/index.php") === 'x', 'an existing index.php is left alone');
// folders outside uploads/ are untouched
mkdirMissing("$base/elsewhere");
dsF_ok(is_dir("$base/elsewhere") && !is_file("$base/elsewhere/index.php"), 'folders outside uploads/ get nothing');
// every call site of mkdirMissing for upload folders goes through the function
$fn = (string) file_get_contents($root . '/functions.php');
dsF_ok(str_contains($fn, "uploadFolderGuard(\$dir);\n}"), 'mkdirMissing calls the guard');
dsF_done();
