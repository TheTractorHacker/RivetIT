<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT12: uploads.zip staging in the install-window restore. No database. BEFORE: RIVETIT_RT12_BASE_ROOT=<checkout of 3ccb57380>.
 *  - placeholder entries (index.php/.htaccess of whitespace) are counted by the budget (2000 x 64 KB used to bypass every cap);
 *  - directory chains are bounded and charged; - the staging has its own allowance (uploads were counted twice);
 *  - the lock file lives in a private 0700 directory (a symlinked/forged one refuses instead of following); a failed write does not fail open;
 *  - the declared-size pre-check ignores entries setup never unpacks.
 */
$root = getenv('RIVETIT_RT12_BASE_ROOT') ?: dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
require_once $root . '/setup/setup_functions.php';
$tmp = '/tmp/rt12B_stg_' . bin2hex(random_bytes(4)); mkdir($tmp, 0700);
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
$blocked = ['php', 'phtml'];
$opts = fn (string $sc, $b) => ['blocked_exts' => $blocked, 'content_scan' => false, 'temp_dir' => $sc, 'budget' => $b];

// 1. placeholders are counted
$e = []; for ($i = 0; $i < 2000; $i++) { $e["d$i/index.php"] = str_repeat("\n", 60000); }
$p = $mk('ph.zip', $e); $z = new ZipArchive(); $z->open($p); $sc = $dir('sc1'); $st = $dir('st1');
$r = extractUploadsZipWithValidationReport($z, "$st/o", $opts($sc, new SetupDiskBudget($tmp, 4 * 1024 * 1024, 1024)));
$ok($r['ok'] === false, '2000 whitespace index.php entries of 60 KB are refused at a 4 MB cap (before: staged without counting)');
$ok($count($sc) < 200, 'and the scratch dir holds almost nothing (' . $count($sc) . ' files)');
// a normal small placeholder set still stages
$p = $mk('ph2.zip', ['a/index.php' => '', 'a/.htaccess' => "Options -ExecCGI\n", 'a/f.txt' => 'x']); $z = new ZipArchive(); $z->open($p); $sc = $dir('sc2'); $st = $dir('st2');
$r = extractUploadsZipWithValidationReport($z, "$st/o", $opts($sc, new SetupDiskBudget($tmp, 1 << 30)));
$ok($r['ok'] === true && is_file("$st/o/a/index.php") && is_file("$st/o/a/.htaccess"), 'ordinary placeholders still stage');

// 2. directory chains
$deep = implode('/', array_fill(0, 40, 'a')) . '/f.txt';
$p = $mk('deep.zip', ['u/' . $deep => 'x']); $z = new ZipArchive(); $z->open($p); $sc = $dir('sc3'); $st = $dir('st3');
$r = extractUploadsZipWithValidationReport($z, "$st/o", $opts($sc, new SetupDiskBudget($tmp, 1 << 30)));
$ok($r['ok'] === false && $count("$st/o") === 0, 'a 40-level directory chain is refused and nothing is created (' . ($r['issues'][0]['reason'] ?? '') . ')');
$e = []; for ($i = 0; $i < 3000; $i++) { $e["u$i/a/b/f.txt"] = 'x'; }
$p = $mk('dirs.zip', $e); $z = new ZipArchive(); $z->open($p); $sc = $dir('sc4'); $st = $dir('st4');
$r = extractUploadsZipWithValidationReport($z, "$st/o", $opts($sc, new SetupDiskBudget($tmp, 4 * 1024 * 1024, 1024)));
$ok($r['ok'] === false && stripos($r['issues'][0]['reason'], 'unpack') !== false, 'directories are charged 4 KB each: 9000 directories exceed a 4 MB cap (' . ($r['issues'][0]['reason'] ?? '') . ')');

// 3. second phase has its own allowance
if (method_exists('SetupDiskBudget', 'startPhase')) {
    $b = new SetupDiskBudget($tmp, 3 * 1024 * 1024, 1024);
    $ok($b->account(2 * 1024 * 1024) === null, 'phase 1 uses 2 of 3 MB');
    $ok($b->account(2 * 1024 * 1024) !== null, 'a second 2 MB in the same phase is over the cap');
    $b->release(); $b = new SetupDiskBudget($tmp, 3 * 1024 * 1024, 1024);
    $b->account(2 * 1024 * 1024); $b->startPhase(3 * 1024 * 1024);
    $ok($b->account(2 * 1024 * 1024) === null, 'after startPhase the staging gets its own 3 MB (uploads no longer counted twice)');
    $b->release();
} else { $ok(false, 'startPhase exists'); }

// 4. private lock directory
$t2 = $dir('lk'); $b = new SetupDiskBudget($t2, 1 << 30, 1024);
$ok($b->account(10) === null, 'a normal reservation works');
$lockDir = glob("$t2/rivetit-setup-*"); 
$ok(count($lockDir) === 1 && (fileperms($lockDir[0]) & 0777) === 0700 && is_dir($lockDir[0]), 'the lock lives in a private 0700 directory');
$b->release();
$t3 = $dir('lk2'); mkdir("$tmp/victim", 0700);
symlink("$tmp/victim", "$t3/rivetit-setup-" . posix_geteuid());
$b = new SetupDiskBudget($t3, 1 << 30, 1024);
$why = $b->account(10);
$b->release();
$ok($why === null && !file_exists("$tmp/victim/inflight.json"), 'a symlinked lock directory is never followed or written (IT-RT13: the request falls back to the free-space floor instead of being refused)');
$t4 = $dir('lk3'); mkdir("$t4/rivetit-setup-" . posix_geteuid(), 0777); chmod("$t4/rivetit-setup-" . posix_geteuid(), 0777);
$b = new SetupDiskBudget($t4, 1 << 30, 1024);
$ok(is_file("$t4/rivetit-setup-" . posix_geteuid() . '/inflight.json') === false, 'a world-writable lock directory is not trusted (IT-RT13: nothing is written into it; the request is not refused)');
$b->release();
$t5 = $dir('lk4'); $b = new SetupDiskBudget($t5, 1 << 30, 1024); $b->release();
$ok(glob("$t5/rivetit-setup-*") === [], 'release() never creates the lock file or its directory');

// 5. floor default
$ref = new ReflectionProperty('SetupDiskBudget', 'floor'); $b = new SetupDiskBudget($tmp, 1 << 30);
$fl = $ref->getValue($b);
$ok($fl >= 256 * 1024 * 1024 && $fl <= 1024 * 1024 * 1024, 'default free-space floor is between 256 MB and 1 GB (' . (int) ($fl / 1048576) . ' MB)');

// 6. declared-size pre-check ignores entries setup never unpacks
$big = str_repeat('0', 40000000);
$p = $mk('outer.zip', ['db.sql' => 'x', 'uploads.zip' => 'y', 'rmm-postgres.dump' => $big, 'table-snapshot.json' => $big]);
$z = new ZipArchive(); $z->open($p);
$ok(setupZipBudgetReason($z, 1000, $tmp) === null, 'entries setup never writes (2 x 40 MB declared) do not trip the ratio check');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
