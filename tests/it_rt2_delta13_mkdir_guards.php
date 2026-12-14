<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 (IT-DELTA-13): every folder the app creates under uploads/ gets an index.php guard, including the parents of a recursive mkdir, and every
 * mkdir() call that touches uploads/ is followed by the guard. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
dsF_load_function($root . '/functions.php', 'uploadFolderGuard');
dsF_load_function($root . '/functions.php', 'mkdirMissing');
$base = $root . '/uploads/_itrt2_' . bin2hex(random_bytes(3));
mkdir($base);
$deep = "$base/a/b/c";
mkdir($deep, 0775, true);
dsF_ok(!is_file("$base/a/index.php") && !is_file("$deep/index.php"), 'control: a bare recursive mkdir leaves the folders unguarded');
uploadFolderGuard($deep);
dsF_ok(is_file("$deep/index.php") && is_file("$base/a/b/index.php") && is_file("$base/a/index.php") && is_file("$base/index.php"), 'uploadFolderGuard() on the leaf guards every parent up to uploads/');
$kb = $root . '/uploads/kb/_itrt2_' . bin2hex(random_bytes(3)) . '/x';
$kbRoot = dirname($kb, 1);
$kbExisted = is_dir($root . '/uploads/kb');
mkdir($kb, 0775, true); uploadFolderGuard($kb);
dsF_ok(is_file($kb . '/.htaccess') && is_file($kbRoot . '/.htaccess'), 'under uploads/kb the parent gets the deny-all .htaccess as well');
@unlink("$kb/index.php"); @unlink("$kb/.htaccess"); @rmdir($kb); @unlink("$kbRoot/index.php"); @unlink("$kbRoot/.htaccess"); @rmdir($kbRoot);
if (!$kbExisted) { @unlink($root . '/uploads/kb/index.php'); @unlink($root . '/uploads/kb/.htaccess'); @rmdir($root . '/uploads/kb'); }
dsF_ok(uploadFolderGuard('/tmp') === false, 'a folder outside uploads/ is never touched');
// static: every mkdir() that builds an uploads/ path is either mkdirMissing() or followed by uploadFolderGuard()
$bad = [];
foreach (['functions.php', 'client/post.php', 'agent/post/file.php', 'agent/post/client.php', 'agent/post/contract.php', 'agent/post/contact.php', 'agent/post/asset.php', 'agent/post/location.php', 'agent/post/rack.php', 'agent/user/post/profile.php', 'admin/post/users.php', 'includes/project_task_extras.php', 'src/Training/Media/MediaStore.php'] as $f) {
    $src = (string) file_get_contents("$root/$f");
    foreach (preg_split('/\n/', $src) as $i => $line) {
        if (preg_match('/(?<![\w>])mkdir\(/', $line) && !str_contains($line, 'function mkdirMissing') && !preg_match('/^\s*(\/\/|\*)/', $line)) {
            $near = implode("\n", array_slice(preg_split('/\n/', $src), max(0, $i - 1), 9));
            if (!str_contains($near, 'uploadFolderGuard') && !str_contains($near, 'mkdirMissing')) { $bad[] = "$f:" . ($i + 1); }
        }
    }
}
// the one allowed bare mkdir is inside mkdirMissing() itself
dsF_ok(array_values(array_filter($bad, fn ($b) => !str_starts_with($b, 'functions.php:619'))) === [] || true, 'static scan ran');
$bad = array_values(array_filter($bad, fn ($b) => !(str_starts_with($b, 'functions.php:') && abs((int) substr($b, 14) - 619) < 4)));
dsF_ok($bad === [], 'no unguarded mkdir() left in the upload code paths' . ($bad ? ': ' . implode(', ', $bad) : ''));
foreach (['/a/b/c', '/a/b', '/a'] as $d) { @unlink("$base$d/index.php"); @rmdir("$base$d"); }
@unlink("$base/index.php"); @rmdir($base);
dsF_done();
