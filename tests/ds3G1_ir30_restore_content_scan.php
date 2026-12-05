<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IR30: browser-restore uploads validation: ordinary text/script attachments pass, server-executable types still fail. Real function, real zips. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
require_once "$root/setup/setup_functions.php";
$tmp = sys_get_temp_dir() . '/ds3g1_ir30_' . bin2hex(random_bytes(4)); mkdir($tmp);
$mk = function (array $files) use ($tmp): ZipArchive { $p = $tmp . '/' . bin2hex(random_bytes(3)) . '.zip'; $z = new ZipArchive; $z->open($p, ZipArchive::CREATE); foreach ($files as $n => $c) { $z->addFromString($n, $c); } $z->close(); $z = new ZipArchive; $z->open($p); return $z; };
$restoreOpts = ['blocked_exts' => ['php','php3','php4','php5','php7','php8','phps','phtml','phar','cgi','pl','jsp','asp','aspx','htaccess','user.ini'], 'content_scan' => false];
$legit = ['files/12/backup_script.sh' => "#!/bin/bash\necho hi\n", 'files/12/notes.txt' => 'the call to system( failed', 'files/12/tool.js' => 'var x = eval("1");', 'files/12/err.txt' => "PHP Warning: <?php in line 3", 'files/12/readme.md' => "```php\n<?php base64_decode('x');\n```"];
$r = extractUploadsZipWithValidationReport($mk($legit), "$tmp/a", $restoreOpts);
$ok($r['ok'] === true && is_file("$tmp/a/files/12/notes.txt") && is_file("$tmp/a/files/12/backup_script.sh"), 'restore options: .sh/.txt/.js/.md with script-looking text extract');
$r = extractUploadsZipWithValidationReport($mk($legit), "$tmp/b", ['blocked_exts' => $restoreOpts['blocked_exts']]);
$ok($r['ok'] === false, 'control: with the content heuristic ON (old behaviour) the same backup is refused');
foreach (['files/1/shell.php' => '<?php system($_GET[0]);', 'files/1/x.phtml' => 'x', 'files/1/x.phps' => 'x', 'files/1/.user.ini' => 'auto_prepend_file=x', 'files/1/.htaccess' => 'AddType x', 'files/1/a.jpg.php' => 'x', 'files/1/x.phar' => 'x', 'files/1/x.shtml' => 'x'] as $n => $c) {
    $r = extractUploadsZipWithValidationReport($mk([$n => $c]), "$tmp/c" . md5($n), $restoreOpts);
    $ok($r['ok'] === false, "server-executable type still refused: $n");
}
$r = extractUploadsZipWithValidationReport($mk(['../evil.txt' => 'x']), "$tmp/d", $restoreOpts);
$ok($r['ok'] === false, 'path traversal still refused');
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails === 0 ? 0 : 1);
