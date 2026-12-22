<?php
// What a restore takes from a backup's uploads/ (deploy/lib/upload_guard.php): the REAL wizard extraction of a manipulated uploads.zip (a changed
// index.php, a .phtml, a .htaccess in a subfolder), our own guard files in every upload folder, and the backup passphrase check. No database.
// Run: php tests/it_restore_uploads_guard.php
require __DIR__ . '/../setup/setup_functions.php';
$fail = 0; $ok = function (string $n, bool $c) use (&$fail) { echo ($c ? 'ok   ' : 'FAIL ') . $n . "\n"; $fail += $c ? 0 : 1; };
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/itupl_' . bin2hex(random_bytes(4)); mkdir($tmp, 0700);
$deny = RIVET_UPLOAD_PRIVATE_HTACCESS;
$ok('uploads.htaccess is the repository\'s uploads/.htaccess', file_get_contents("$root/deploy/lib/uploads.htaccess") === file_get_contents("$root/uploads/.htaccess"));
preg_match('/^UPLOAD_SUBDIRS=\(([^)]*)\)/m', file_get_contents("$root/deploy/install.sh"), $mm);
$ok('the folder list is install.sh\'s', explode(' ', $mm[1]) === RIVET_UPLOAD_FOLDERS);

$z = new ZipArchive(); $z->open("$tmp/u.zip", ZipArchive::CREATE);
foreach (['index.php' => "\n", 'clients/index.php' => "<?php system(\$_GET['c']);", 'clients/1/a.txt' => 'hello', 'clients/1/fix.sh' => "#!/bin/sh\n",
          'clients/1/x.phtml' => '<?= 1 ?>', 'clients/1/.htaccess' => "AddHandler application/x-httpd-php .txt\n", 'kb/3/doc.pdf' => '%PDF'] as $n => $c) {
    $z->addFromString($n, $c);
}
$z->close();
$z = new ZipArchive(); $z->open("$tmp/u.zip");
$r = extractUploadsZipWithValidationReport($z, "$tmp/staged", ['content_scan' => false, 'skip_runnable' => true]); $z->close();
$ok('the archive is accepted', $r['ok']);
$left = array_keys($r['skipped']); sort($left);
$ok('left out and reported: ' . implode(', ', $left), $left === ['clients/1/.htaccess', 'clients/1/x.phtml', 'clients/index.php']);
mkdir("$tmp/dst", 0700);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$tmp/staged", FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $i) {
    $to = "$tmp/dst" . substr($i->getPathname(), strlen(realpath("$tmp/staged")));
    $i->isDir() ? @mkdir($to, 0700, true) : copy($i->getPathname(), $to);
}
rivetUploadWriteGuards("$tmp/dst", $r['guards']);
$ok('documents restored, nothing that runs', file_get_contents("$tmp/dst/clients/1/a.txt") === 'hello' && file_exists("$tmp/dst/clients/1/fix.sh")
    && !file_exists("$tmp/dst/clients/1/x.phtml") && !file_exists("$tmp/dst/clients/1/.htaccess"));
$ok('our own guard files', file_get_contents("$tmp/dst/clients/index.php") === '' && file_get_contents("$tmp/dst/index.php") === "\n"
    && file_get_contents("$tmp/dst/.htaccess") === file_get_contents("$root/uploads/.htaccess"));
$ok('every upload folder has one, private folders deny access', array_filter(RIVET_UPLOAD_FOLDERS, fn($f) => !is_file("$tmp/dst/$f/index.php")) === []
    && file_get_contents("$tmp/dst/kb/3/.htaccess") === $deny && file_get_contents("$tmp/dst/training/.htaccess") === $deny);
$z = new ZipArchive(); $z->open("$tmp/bad.zip", ZipArchive::CREATE); $z->addFromString('ok.txt', 'a'); $z->addFromString('a/../up.txt', 'a'); $z->close();
$z = new ZipArchive(); $z->open("$tmp/bad.zip"); $r = extractUploadsZipWithValidationReport($z, "$tmp/staged2", ['skip_runnable' => true]); $z->close();
$ok('a path traversal fails the whole archive', !$r['ok'] && !file_exists("$tmp/staged2/ok.txt"));

file_put_contents("$tmp/man.json", '{"settings_enc_key":"ab"}'); file_put_contents("$tmp/pass", 'correct horse battery staple 1');
exec('openssl enc -aes-256-cbc -pbkdf2 -salt -in ' . escapeshellarg("$tmp/man.json") . ' -out ' . escapeshellarg("$tmp/man.enc") . ' -pass file:' . escapeshellarg("$tmp/pass"));
$ok('the manifest opens with the backup passphrase only', setupManifestOpens("$tmp/man.enc", 'correct horse battery staple 1') && !setupManifestOpens("$tmp/man.enc", 'wrong') && !setupManifestOpens("$tmp/man.enc", ''));
$index = file_get_contents("$root/setup/index.php");
$ok('the wizard checks it before it drops anything', strpos($index, 'setupManifestOpens(') !== false && strpos($index, 'setupManifestOpens(') < strpos($index, 'SELECT CONCAT(\'DROP '));
// names and contents that could run, against ones that only look alike
$cases = ['x.php.jpg' => 'a', 'x.PhTmL.png' => 'a', 'y.php .jpg' => 'a', 'z.pHp. ' => 'a', 'note.txt' => '<?= system($_GET["c"]) ?>', 'short.txt' => "<?\nsystem('id');",
    'photo.jpg' => "\xff\xd8\x00<?php echo 1;"];
$kept = ['data.xml' => '<?xml version="1.0"?><a/>', 'logo.svg' => '<?xml version="1.0"?><?xml-stylesheet href="a.css"?><svg/>',
    'meta.jpg' => "\xff\xd8\x00<?xpacket begin='' id='W5M0'?>", 'www.acme.com.pdf' => '%PDF', 'noise.png' => "\x89PNG\x00<?=\x00\x01<? \x02"];
mkdir("$tmp/names", 0700);
foreach ($cases + $kept as $n => $c) { file_put_contents("$tmp/names/$n", $c); }
$r = rivetUploadSanitize("$tmp/names");
$left = array_keys($r['skipped']); sort($left); $want = array_keys($cases); sort($want);
$ok('left out: ' . implode(', ', $left), $left === $want);
$ok('XML, SVG, metadata and picture bytes are kept', array_filter(array_keys($kept), fn($n) => !is_file("$tmp/names/$n")) === []);
deleteDir($tmp);
exit($fail ? 1 : 0);
