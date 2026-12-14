<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT11: the install-window restore enforces its zip budget on the bytes ACTUALLY inflated, not on the sizes the zip declares. No database.
 * BEFORE (round-10 head 1f66143e7): setupZipBudgetReason() trusted statIndex()['size'] and extractTo() wrote the real inflated size
 *   (RIVETIT_RT11_BASE_ROOT=<that checkout> shows the declared-size check passing a patched zip; the new helpers do not exist there).
 */
$root = getenv('RIVETIT_RT11_BASE_ROOT') ?: dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
require_once $root . '/setup/setup_functions.php';
$tmp = sys_get_temp_dir() . '/rt11_zip_' . bin2hex(random_bytes(4)); mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($tmp);
});
$mk = function (string $name, array $entries) use ($tmp): string {
    $p = "$tmp/$name"; $z = new ZipArchive(); $z->open($p, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $en => $data) { $z->addFromString($en, $data); }
    $z->close(); return $p;
};
/** Patch the uncompressed size of every entry to $size in both the local headers and the central directory. */
$patch = function (string $p, int $size): void {
    $b = (string) file_get_contents($p);
    foreach (['PK' . "\x03\x04" => 22, 'PK' . "\x01\x02" => 24] as $sig => $off) {
        $pos = 0;
        while (($pos = strpos($b, $sig, $pos)) !== false) { $b = substr_replace($b, pack('V', $size), $pos + $off, 4); $pos += 4; }
    }
    file_put_contents($p, $b);
};
$dir = function (string $n) use ($tmp): string { $d = "$tmp/$n"; mkdir($d, 0700); return $d; };
$left = function (string $d): int { $n = 0; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS)) as $f) { $n += $f->getSize(); } return $n; };

if (!function_exists('setupExtractOuterZip')) {
    // BASE behaviour: show the declared-size check being fooled
    $p = $mk('lie.zip', ['db.sql' => str_repeat('0', 60 * 1024 * 1024)]); $patch($p, 1000);
    $z = new ZipArchive(); $z->open($p);
    $ok(false, 'BASE: declared size ' . (int) $z->statIndex(0)['size'] . ' passes setupZipBudgetReason=' . var_export(setupZipBudgetReason($z, (int) filesize($p), $tmp), true) . ' and extractTo would write 60 MB');
    echo "1 FAILED\n"; exit(1);
}

// --- 1. a zip that LIES about its size (patched in the local header and the central directory) ---------------------------------------------------------
$p = $mk('lie.zip', ['db.sql' => str_repeat('0', 200 * 1024 * 1024)]);   // ~200 KB of deflate
$patch($p, 1000);
$z = new ZipArchive(); $z->open($p);
$ok((int) $z->statIndex(0)['size'] === 1000, 'the patched zip declares 1000 bytes (central directory)');
$ok(setupZipBudgetReason($z, (int) filesize($p), $tmp) === null, 'the declared-size pre-check is fooled, as the reviewer reported (it stays only as an early refusal)');
$d = $dir('lie'); $b = new SetupDiskBudget($tmp, 6 * 1024 * 1024 * 1024);
$why = setupExtractOuterZip($z, $d, (int) filesize($p), $b); $b->release();
$w = $left($d);
$ok($why !== null && str_contains($why, 'out of proportion'), 'the streaming extractor refuses it on the real bytes: ' . (string) $why);
$ok($w <= 64 * (int) filesize($p) + 64 * 1024 * 1024 + 65536, 'and stops writing at the ratio ceiling (' . (int) ($w / 1048576) . ' MB written of 200 MB inflated)');

// --- 2. a lying size that stays under every ceiling is still refused (declared != real) -----------------------------------------------------------------
$p = $mk('lie2.zip', ['db.sql' => str_repeat("INSERT INTO t VALUES (1);\n", 800000)]);   // ~20 MB
$patch($p, 1000);
$z = new ZipArchive(); $z->open($p); $d = $dir('lie2'); $b = new SetupDiskBudget($tmp, 6 * 1024 * 1024 * 1024);
$why = setupExtractOuterZip($z, $d, (int) filesize($p), $b); $b->release();
$ok($why !== null && str_contains($why, 'declares'), 'a real size that differs from the declared one is a refusal: ' . (string) $why);

// --- 3. the hard byte ceiling is a real limit ------------------------------------------------------------------------------------------------------------
$p = $mk('cap.zip', ['db.sql' => str_repeat("INSERT INTO t VALUES (1);\n", 400000), 'uploads.zip' => random_bytes(4096)]);
$z = new ZipArchive(); $z->open($p); $d = $dir('cap'); $b = new SetupDiskBudget($tmp, 3 * 1024 * 1024);
$why = setupExtractOuterZip($z, $d, 10 * 1024 * 1024, $b); $b->release();
$ok($why !== null && str_contains($why, 'unpack here') && $left($d) <= 3 * 1024 * 1024 + 65536, 'a 3 MB request budget stops a 10 MB entry at about 3 MB (' . $left($d) . ' bytes written)');

// --- 4. only the entries the restore reads reach the temp dir; a good backup round-trips ---------------------------------------------------------------
$sql = str_repeat("INSERT INTO t VALUES (1);\n", 1000);
$p = $mk('good.zip', ['db.sql' => $sql, 'uploads.zip' => random_bytes(2048), 'version.txt' => "1.0\n", 'backup-manifest.json.enc' => 'x',
    'uploads_stage/evil.txt' => 'hi', 'uploads_stage/index.php' => '<?php echo 1;', 'index.php' => '<?php', 'rmm-postgres.dump' => 'p', 'dir/' => '']);
$z = new ZipArchive(); $z->open($p); $d = $dir('good'); $b = new SetupDiskBudget($tmp, 6 * 1024 * 1024 * 1024);
$why = setupExtractOuterZip($z, $d, (int) filesize($p), $b); $b->release();
$names = array_values(array_diff(scandir($d), ['.', '..'])); sort($names);
$ok($why === null, 'an ordinary backup is accepted' . ($why ? ': ' . $why : ''));
$ok($names === ['backup-manifest.json.enc', 'db.sql', 'uploads.zip', 'version.txt'], 'only the four entries the restore reads are written (' . implode(',', $names) . ')');
$ok(@file_get_contents("$d/db.sql") === $sql, 'db.sql is byte-identical');

// --- 5. concurrency: the reservation lives in a lock file shared by every request, and a free-space floor is enforced on the live disk ----------------
$lock = "$tmp/rivetit-setup-" . posix_geteuid() . '/inflight.json';
$b1 = new SetupDiskBudget($tmp, 1 << 30);
$ok($b1->account(1024) === null, 'a first request reserves its chunk');
$m = json_decode((string) file_get_contents($lock), true);
$ok(is_array($m) && count($m) === 1 && (int) array_values($m)[0]['ahead'] >= SetupDiskBudget::CHUNK - 1024 - 1, 'the lock file shows the bytes reserved ahead');
$free = (int) disk_free_space($tmp);
$b2 = new SetupDiskBudget($tmp, 1 << 30, $free - 8 * 1024 * 1024);   // a floor that leaves 8 MB: less than the 16 MB chunk b1 already holds + b2's own
$why2 = $b2->account(1024);
$ok($why2 !== null && str_contains($why2, 'free space'), 'a second request is refused when the first one\'s reservation plus its own chunk would cross the floor: ' . (string) $why2);
$b1->release(); $b2->release();
$m = json_decode((string) file_get_contents($lock), true);
$ok($m === [] || $m === null, 'release gives the reservation back (lock file empty)');
$b3 = new SetupDiskBudget($tmp, 1 << 30, PHP_INT_MAX >> 2);
$ok(($b3->account(10) ?? '') !== '', 'a floor above the free space refuses the first chunk'); $b3->release();

// --- 6. the uploads.zip staging: entry cap, counted budget, scratch files under the caller's temp dir ---------------------------------------------------
$blocked = ['php', 'phtml'];
$p = $mk('up.zip', ['a.txt' => 'hello', 'sub/b.txt' => 'world', 'sub/index.php' => '', 'sub/.htaccess' => "Options -ExecCGI\n"]);
$z = new ZipArchive(); $z->open($p); $s = $dir('stage_ok'); $sc = $dir('scratch1');
$r = extractUploadsZipWithValidationReport($z, "$s/o", ['blocked_exts' => $blocked, 'content_scan' => false, 'temp_dir' => $sc, 'budget' => new SetupDiskBudget($tmp, 1 << 30)]);
$ok($r['ok'] === true && is_file("$s/o/a.txt") && is_file("$s/o/sub/index.php"), 'a normal uploads.zip still stages (placeholders included)');
$ok(glob("$sc/uplscan_*") === [], 'no uplscan_ scratch file is left in the scratch dir after a successful stage');
$p = $mk('upmany.zip', ['a.txt' => 'x', 'b.txt' => 'y', 'c.txt' => 'z']);
$z = new ZipArchive(); $z->open($p);
$r = extractUploadsZipWithValidationReport($z, "$s/m", ['blocked_exts' => $blocked, 'content_scan' => false, 'max_entries' => 2]);
$ok($r['ok'] === false && str_contains($r['issues'][0]['reason'], 'too many'), 'an entry cap is enforced on uploads.zip');
$p = $mk('upbomb.zip', ['big.bin' => str_repeat('0', 12 * 1024 * 1024)]);
$z = new ZipArchive(); $z->open($p); $sc2 = $dir('scratch2');
$r = extractUploadsZipWithValidationReport($z, "$s/b", ['blocked_exts' => $blocked, 'content_scan' => false, 'temp_dir' => $sc2, 'budget' => new SetupDiskBudget($tmp, 2 * 1024 * 1024)]);
$ok($r['ok'] === false && str_contains(strtolower($r['issues'][0]['reason']), 'unpack here'), 'the counted budget stops a 12 MB entry in uploads.zip: ' . ($r['issues'][0]['reason'] ?? ''));
$ok(glob("$sc2/uplscan_*") === [] && !is_file("$s/b/big.bin"), 'and nothing is left in the scratch dir or the stage');
$p = $mk('upph.zip', ['index.php' => str_repeat('A', 5 * 1024 * 1024)]);
$z = new ZipArchive(); $z->open($p);
unset($p); gc_collect_cycles(); memory_reset_peak_usage(); $m0 = memory_get_usage();
$r = extractUploadsZipWithValidationReport($z, "$s/p", ['blocked_exts' => $blocked, 'content_scan' => false]);
$ok($r['ok'] === false && memory_get_peak_usage() - $m0 < 4 * 1024 * 1024, 'an oversized index.php entry is refused by extension without reading it whole into memory');

// --- 7. wiring ----------------------------------------------------------------------------------------------------------------------------------------------
$idx = (string) file_get_contents($root . '/setup/index.php');
$ok(!str_contains($idx, '->extractTo('), 'setup/index.php no longer calls extractTo()');
$ok(str_contains($idx, 'setupExtractOuterZip(') && str_contains($idx, "'temp_dir' => \$tempDir") && str_contains($idx, '$diskBudget->release()'), 'index.php streams the outer zip, stages uploads.zip under $tempDir and releases the reservation');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
