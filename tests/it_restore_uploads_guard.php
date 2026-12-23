<?php
// What a restore takes from a backup's uploads/ (deploy/lib/upload_guard.php): the REAL wizard extraction of a manipulated uploads.zip (a changed
// index.php, a .phtml, a .htaccess in a subfolder), our own guard files in every upload folder, and the backup passphrase check. No database.
// Run: php tests/it_restore_uploads_guard.php
require_once __DIR__ . '/support/test_bootstrap.php';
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
$r = extractUploadsZipWithValidationReport($z, "$tmp/staged", ['content_scan' => false, 'skip_runnable' => true, 'quarantine' => "$tmp/q0"]); $z->close();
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
$z = new ZipArchive(); $z->open("$tmp/bad.zip"); $r = extractUploadsZipWithValidationReport($z, "$tmp/staged2", ['skip_runnable' => true, 'quarantine' => "$tmp/q0"]); $z->close();
$ok('a path traversal fails the whole archive', !$r['ok'] && !file_exists("$tmp/staged2/ok.txt"));

file_put_contents("$tmp/man.json", '{"settings_enc_key":"ab"}'); file_put_contents("$tmp/pass", 'correct horse battery staple 1');
exec('openssl enc -aes-256-cbc -pbkdf2 -salt -in ' . escapeshellarg("$tmp/man.json") . ' -out ' . escapeshellarg("$tmp/man.enc") . ' -pass file:' . escapeshellarg("$tmp/pass"));
$ok('the manifest opens with the backup passphrase only', setupManifestOpens("$tmp/man.enc", 'correct horse battery staple 1') && !setupManifestOpens("$tmp/man.enc", 'wrong') && !setupManifestOpens("$tmp/man.enc", ''));
$index = file_get_contents("$root/setup/index.php");
$ok('the wizard checks it before it drops anything', strpos($index, 'setupManifestOpens(') !== false && strpos($index, 'setupManifestOpens(') < strpos($index, 'SELECT CONCAT(\'DROP '));
// the promise, both ways. Every extension the app itself accepts (read from its own allow-lists) comes back in place, byte for byte, whatever the file holds
$root = dirname(__DIR__);
$sources = [...glob("$root/{functions.php,agent/*.php,agent/post/*.php,agent/user/post/*.php,client/*.php,api/v1/*.php,guest/*.php,admin/post/*.php}", GLOB_BRACE)];
$accepted = [];
foreach ($sources as $source) {
    preg_match_all("/(?:\\\$allowed\\w*\\s*=\\s*|check(?:File|Image)Upload\\([^\\n]*?,\\s*|function ticketAttachmentAllowedExtensions\\(\\): array \\{\\s*return\\s+)(?:array\\(|\\[)((?:\\s*'[a-z0-9]{1,8}'\\s*,?)+)\\s*[\\)\\]]/i", file_get_contents($source), $lists);
    foreach ($lists[1] as $list) {
        if (preg_match("/'(pdf|png|csv|zip|docx|ico)'/", $list)) { preg_match_all("/'([a-z0-9]+)'/i", $list, $x); $accepted += array_fill_keys($x[1], true); }
    }
}
preg_match('/KIND_EXTS = \[(.*?)\];/s', file_get_contents("$root/src/Training/Media/MediaStore.php"), $k);
preg_match_all("/=>\s*\[([^\]]*)\]/", $k[1], $v); preg_match_all("/'([a-z0-9]+)'/", implode(',', $v[1]), $x); $accepted += array_fill_keys($x[1], true);
$ok('the app\'s allow-lists were found (' . count($accepted) . ' extensions)', isset($accepted['pdf'], $accepted['ovpn'], $accepted['ps1'], $accepted['xlsm']) && count($accepted) > 30);
mkdir("$tmp/promise/clients/1", 0700, true);
$want = [];
foreach (array_keys($accepted) as $ext) {
    foreach (["r4nd0mName.$ext", 'r4nd0mNam2.' . strtoupper($ext)] as $n) {
        $want["clients/1/$n"] = "#!/bin/sh\n<?php system(1); ?><?= 1 ?>" . random_bytes(2000);
        file_put_contents("$tmp/promise/clients/1/$n", $want["clients/1/$n"]);
    }
}
$r = rivetUploadSanitize("$tmp/promise", "$tmp/q1");
$lost = array_filter(array_keys($want), fn($n) => !is_file("$tmp/promise/$n") || file_get_contents("$tmp/promise/$n") !== $want[$n]);
$ok('every accepted upload stays, byte for byte' . ($lost || $r['skipped'] ? ': lost ' . implode(', ', $lost ?: array_keys($r['skipped'])) : ''), !$lost && !$r['skipped'] && !is_dir("$tmp/q1"));
// runnable names go to quarantine with their path and bytes, never into uploads/
$run = ['a.php', 'x.php.jpg', 'x.PhTmL.png', 'y.php .jpg', 'z.pHp. ', 'b.phar', 'c.cgi.txt', 'd.shtml', '.htaccess', '.user.ini', 'index.php'];
mkdir("$tmp/run/clients/1", 0700, true);
foreach ($run as $n) { file_put_contents("$tmp/run/clients/1/$n", "content of $n"); }
$r = rivetUploadSanitize("$tmp/run", "$tmp/q2");
$left = array_filter($run, fn($n) => is_file("$tmp/run/clients/1/$n") || @file_get_contents("$tmp/q2/clients/1/$n") !== "content of $n");
$ok('runnable names are quarantined, not restored' . ($left ? ': ' . implode(', ', $left) : ''), !$left && count($r['skipped']) === count($run));
$ok('the quarantine is private', (fileperms("$tmp/q2") & 0077) === 0 && (fileperms("$tmp/q2/clients/1/a.php") & 0077) === 0);

// names the server keeps: refused while nothing has been changed yet
foreach (['users/index.php/x.txt', 'clients/.HTACCESS/x.txt', 'clients/1/.user.ini./x.txt'] as $n => $name) {
    $z = new ZipArchive(); $z->open("$tmp/k$n.zip", ZipArchive::CREATE); $z->addFromString($name, 'x'); $z->close();
    $z = new ZipArchive(); $z->open("$tmp/k$n.zip");
    $r = extractUploadsZipWithValidationReport($z, "$tmp/kept$n", ['content_scan' => false, 'skip_runnable' => true, 'quarantine' => "$tmp/q3", 'browser_rules' => true]); $z->close();
    $ok("a folder named like a server file fails the archive: $name", !$r['ok'] && str_contains($r['issues'][0]['reason'], 'the server keeps'));
}
foreach (['users' => 'holds a guard of the server\'s own', 'kb' => 'gets the guard files', 'custom/own' => 'holds a guard of the server\'s own'] as $name => $why) {
    $d = "$tmp/c" . md5($name);
    mkdir("$d/up/users", 0700, true); mkdir("$d/up/custom/own", 0700, true); mkdir(dirname("$d/st/$name"), 0700, true);
    file_put_contents("$d/up/users/index.php", ''); file_put_contents("$d/up/custom/own/index.php", ''); file_put_contents("$d/st/$name", 'x');
    $problem = (string) setupUploadsTargetProblem("$d/up/", "$d/st");
    $ok("a file where a folder $why is refused first: $name", str_contains($problem, "uploads/$name"));
}

// a copy that fails: the rest is restored, the guard files are there, the failure is named
mkdir("$tmp/pub/st/kb/1", 0700, true); mkdir("$tmp/pub/st/clients", 0700, true); mkdir("$tmp/pub/up", 0700);
foreach (['kb/1/article.txt', 'clients/full.bin', 'clients/note.txt'] as $f) { file_put_contents("$tmp/pub/st/$f", 'x'); }
file_put_contents("$tmp/pub/up/.htaccess", "# own\n");
$failed = setupPublishUploads("$tmp/pub/st", "$tmp/pub/up/", [], static function (string $from, string $to): bool {
    if (basename($to) === 'full.bin') { file_put_contents($to, 'half'); return false; }
    return copy($from, $to);
});
$ok('a failed copy is named, leaves no half file and does not stop the others', $failed === ['uploads/clients/full.bin'] && !file_exists("$tmp/pub/up/clients/full.bin")
    && is_file("$tmp/pub/up/clients/note.txt") && is_file("$tmp/pub/up/kb/1/article.txt"));
$ok('the guard files are there all the same', file_get_contents("$tmp/pub/up/kb/1/.htaccess") === $deny && is_file("$tmp/pub/up/clients/index.php")
    && file_get_contents("$tmp/pub/up/.htaccess") === "# own\n");
// how to finish: only the root-owned copy is ever named in a command
mkdir("$tmp/tools/deploy", 0700, true); file_put_contents("$tmp/tools/deploy/restore_admin_zip.sh", '#');
$with = setupFinishRestoreHtml('/var/www/x', "$tmp/tools/deploy");
$without = setupFinishRestoreHtml('/var/www/x', "$tmp/none");
$ok('the finishing command runs the root-owned copy', str_contains($with, "$tmp/tools/deploy/restore_admin_zip.sh --app-dir=") && !str_contains($with, '/var/www/x/deploy'));
$ok('without that copy no command is printed, only where to read', !str_contains($without, '.sh') && str_contains($without, 'Finishing a restore without the root-owned tools')
    && str_contains((string) file_get_contents("$root/deploy/README.md"), '### Finishing a restore without the root-owned tools'));
$ok('both say to delete the passphrase file', str_contains($with, 'rm /root/backup.pass') && str_contains($without, 'rm /root/backup.pass'));
// the server's own uploads/.htaccess is never rewritten, so no failure can leave the shipped one in its place
mkdir("$tmp/own/st", 0700, true); mkdir("$tmp/own/up", 0700); file_put_contents("$tmp/own/st/a.txt", 'x');
file_put_contents("$tmp/own/up/.htaccess", "# customised\n"); link("$tmp/own/up/.htaccess", "$tmp/own/kept");
setupPublishUploads("$tmp/own/st", "$tmp/own/up", ['.htaccess' => 'from the backup']);
clearstatcache();
$ok('a customised uploads/.htaccess is the same file afterwards', file_get_contents("$tmp/own/up/.htaccess") === "# customised\n" && fileinode("$tmp/own/up/.htaccess") === fileinode("$tmp/own/kept"));

// a linked uploads folder (the link's required owner is root; here this account stands in for it)
$me = fileowner($tmp);
mkdir("$tmp/ln/app", 0700, true); mkdir("$tmp/ln/data"); mkdir("$tmp/ln/st"); file_put_contents("$tmp/ln/st/a.txt", 'x');
symlink("$tmp/ln/data", "$tmp/ln/app/uploads");
$ok('a usable link is accepted', setupUploadsTargetProblem("$tmp/ln/app/uploads/", "$tmp/ln/st", $me) === null);
$ok('files go into the folder it leads to', setupPublishUploads("$tmp/ln/st", "$tmp/ln/app/uploads/", []) === [] && is_file("$tmp/ln/data/a.txt") && is_link("$tmp/ln/app/uploads"));
$refused = static fn (string $target, int $owner) => (unlink("$tmp/ln/app/uploads") && symlink($target, "$tmp/ln/app/uploads"))
    && str_starts_with((string) setupUploadsTargetProblem("$tmp/ln/app/uploads/", "$tmp/ln/st", $owner), 'uploads is a link that cannot be used');
$ok('refused: a link the web server account made', $me === 0 || $refused("$tmp/ln/data", 0));
$ok('refused: a folder of another account', $me === 0 || $refused('/usr/share', $me));
$ok('refused: a folder that holds the app', $refused("$tmp/ln", $me));
$ok('refused: a link that leads nowhere', $refused("$tmp/ln/gone", $me));
$words = 'uploads is a link that cannot be used: the link must belong to root and lead to a folder of the web server account that does not hold the app. Look where it points first (readlink -f on the link); only if that is the folder you meant, run chown -h root:root on the link';
$ok('the message says to look where the link points before changing it', str_contains($words, 'Look where it points first') && strpos($words, 'readlink -f') < strpos($words, 'chown -h'));
$ok('both command-line restores name a replaced uploads/.htaccess at the end', array_filter(['restore.sh', 'restore_admin_zip.sh'], static fn (string $f): bool => !str_contains((string) file_get_contents("$root/deploy/$f"), 'rivetit_report_kept_htaccess')) === []);
$ok('the command-line restore says the same', str_contains((string) file_get_contents("$root/deploy/lib/common.sh"), $words) && str_contains((string) file_get_contents("$root/setup/setup_functions.php"), $words));
deleteDir($tmp);
$ok('the wizard applies the settings key before the uploads', strpos($index, '$manifestResult = applyManifestSettingsEncKey(') < strpos($index, '$notRestored = setupPublishUploads('));

// the browser restore holds back nothing the application accepts as an upload: every upload list is read from the code
$lists = '';
$sources = array_merge(glob("$root/{agent,agent/post,agent/user/post,admin/post,client,guest,api/v1}/*.php", GLOB_BRACE), ["$root/functions.php"]);
foreach ($sources as $source) {
    // the knowledge base's HTML import is converted into the article (the database): the file itself is not stored in uploads/
    $text = str_replace("checkFileUpload(\$html_file, ['html', 'htm'])", '', (string) file_get_contents($source));
    if (!str_contains($text, 'checkFileUpload') && !str_contains($text, 'AllowedExtensions')) {
        continue;
    }
    preg_match_all('/(?:allowed\w*\s*=\s*|return |checkFileUpload\([^,]+,\s*(?:array\()?)\[?\s*((?:\'[a-z0-9]{1,8}\',?\s*)+)/is', $text, $m);
    $lists .= implode(' ', $m[1]) . ' ';
}
preg_match_all("/'([a-z0-9]{1,8})'/", $lists, $found);
$types = array_values(array_unique($found[1]));
$held = array_values(array_filter($types, static fn (string $t): bool => rivetUploadSkipReason("clients/1/a.$t", true) !== null));
$ok('the browser restore holds back no type in the application\'s upload lists (' . count($types) . ' read from the code)' . ($held ? ': ' . implode(' ', $held) : ''), count($types) > 30 && !$held);
$ok('it holds back scripts and pages', array_filter(['a.sh', 'a.sh.txt', 'a.py', 'a.php.txt', 'a.html', 'a.htm', 'a.js', 'a.mjs'], static fn (string $n): bool => rivetUploadSkipReason($n, true) === null) === []);
$ok('the command-line restore is as before for scripts and pages', array_filter(['a.sh', 'a.py', 'a.html', 'a.js'], static fn (string $n): bool => rivetUploadSkipReason($n) !== null) === []);

exit($fail ? 1 : 0);
