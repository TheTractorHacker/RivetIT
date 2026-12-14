<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT13: uploads.zip staging charges every ordinary file a block + inode (4 KB) on top of its bytes, and the directory cap no longer refuses a real tree.
 * No database. BEFORE: RIVETIT_RT13_BASE_ROOT=<checkout of 23cd440bc (only setup/ is needed)>.
 */
$root = getenv('RIVETIT_RT13_BASE_ROOT') ?: dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
require_once $root . '/setup/setup_functions.php';
$tmp = '/tmp/rt13B_stg_' . bin2hex(random_bytes(4)); mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp): void {
    if (!is_dir($tmp)) { return; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { ($f->isDir() && !$f->isLink()) ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($tmp);
});
$mk = function (string $name, array $entries) use ($tmp): string {
    $p = "$tmp/$name"; $z = new ZipArchive(); $z->open($p, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $en => $data) { $z->addFromString($en, $data); }
    $z->close(); return $p;
};
$dir = function (string $n) use ($tmp): string { $d = "$tmp/$n"; mkdir($d, 0700); return $d; };
$count = function (string $d): int { $n = 0; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) { $n++; } return $n; };
$opts = fn (string $sc, $b) => ['blocked_exts' => ['php', 'phtml'], 'content_scan' => false, 'temp_dir' => $sc, 'budget' => $b];

// 1. 60,000 one-byte files (and zero-byte ones) at a 100 MB cap: 60,000 x 4 KB = 240 MB must be refused, and the scratch dir stays small
foreach (['one-byte' => 'x', 'zero-byte' => ''] as $label => $payload) {
    $e = []; for ($i = 0; $i < 60000; $i++) { $e["f$i.txt"] = $payload; }
    $p = $mk("tiny_$label.zip", $e); $z = new ZipArchive(); $z->open($p); $sc = $dir("sc_$label"); $st = $dir("st_$label");
    $r = extractUploadsZipWithValidationReport($z, "$st/o", $opts($sc, new SetupDiskBudget($tmp, 100 * 1024 * 1024, 1024)));
    $n = $count($sc);
    $ok($r['ok'] === false && stripos((string) ($r['issues'][0]['reason'] ?? ''), 'unpack') !== false, "60,000 $label files are refused at a 100 MB cap (" . ($r['issues'][0]['reason'] ?? 'staged') . ')');
    $ok($n === 0, "the scratch dir is cleaned after the refusal: $n files left");
    $z->close();
}
// 2. a modest set still stages and the files arrive
$e = []; for ($i = 0; $i < 500; $i++) { $e["u/f$i.txt"] = 'data'; }
$p = $mk('ok.zip', $e); $z = new ZipArchive(); $z->open($p); $sc = $dir('sc_ok'); $st = $dir('st_ok');
$r = extractUploadsZipWithValidationReport($z, "$st/o", $opts($sc, new SetupDiskBudget($tmp, 100 * 1024 * 1024, 1024)));
$ok($r['ok'] === true && is_file("$st/o/u/f499.txt") && $count($sc) === 0, '500 small files still stage and the scratch dir is emptied');
$z->close();
// 3. a real tree with one directory per ticket: 60,000 directories (was refused at 50,000) with a big enough budget
$e = []; for ($i = 0; $i < 60000; $i++) { $e["tickets/$i/a.txt"] = 'x'; }
$p = $mk('dirs.zip', $e); $z = new ZipArchive(); $z->open($p); $sc = $dir('sc_d'); $st = $dir('st_d');
$r = extractUploadsZipWithValidationReport($z, "$st/o", $opts($sc, new SetupDiskBudget($tmp, 4 * 1024 * 1024 * 1024, 1024)));
$ok($r['ok'] === true && is_file("$st/o/tickets/59999/a.txt"), '60,000 ticket directories restore with a sufficient budget (' . ($r['issues'][0]['reason'] ?? 'ok') . ')');
$z->close();
// 4. a squatted lock directory no longer blocks the restore (R13); the live free-space floor still applies
$t6 = $dir('lk_sq'); mkdir("$tmp/victim2", 0700); symlink("$tmp/victim2", "$t6/rivetit-setup-" . posix_geteuid());
$b = new SetupDiskBudget($t6, 1 << 30, 1024);
$ok($b->account(10) === null && !file_exists("$tmp/victim2/inflight.json"), 'a symlink squatting the lock directory: the restore goes on (before: refused), nothing is followed');
$b->release();
$t7 = $dir('lk_sq2'); mkdir("$t7/rivetit-setup-" . posix_geteuid(), 0777); chmod("$t7/rivetit-setup-" . posix_geteuid(), 0777);
$b = new SetupDiskBudget($t7, 1 << 30, 1024);
$ok($b->account(10) === null, 'a world-writable squatted lock directory: the restore goes on (before: refused)');
$b->release();
$b = new SetupDiskBudget($t6, 1 << 30, PHP_INT_MAX >> 2);
$ok($b->account(10) !== null, 'with the lock directory unusable the free-space floor still refuses a request that would cross it');
$b->release();
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
