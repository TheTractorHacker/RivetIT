<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT10: the install-window restore (unauthenticated) must not be a memory / disk exhaustion lever. No database.
 *   - the check pass refuses a statement longer than max_allowed_packet WHILE reading it (peak memory stays near the limit, not the statement size)
 *   - a zip bomb is refused from the central directory, before extractTo(); entry-count and 4 GB ceilings; a normal backup passes
 * BEFORE: RIVETIT_RT10_BASE_ROOT=<checkout of c417cfc66> (the memory probe then reads the whole statement; the zip helper does not exist).
 */
$root = getenv('RIVETIT_RT10_BASE_ROOT') ?: dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
require_once $root . '/deploy/lib/sql_dump_filter.php';
require_once $root . '/setup/setup_functions.php';
$tmp = sys_get_temp_dir() . '/rt10_lim_' . bin2hex(random_bytes(4)); mkdir($tmp);
register_shutdown_function(static function () use ($tmp): void { foreach (glob("$tmp/*") ?: [] as $f) { @unlink($f); } @rmdir($tmp); });

// --- memory ---------------------------------------------------------------------------------------------------------------------------------------------
$big = "$tmp/big.sql";
$h = fopen($big, 'wb'); fwrite($h, "CREATE TABLE `a` (`x` longtext);\nINSERT INTO `a` VALUES ('"); for ($i = 0; $i < 48; $i++) { fwrite($h, str_repeat('a', 1 << 20)); } fwrite($h, "');\n"); fclose($h);
$run = function (?int $max) use ($big): array {
    $fh = fopen($big, 'rb');
    $f = new RivetSqlDumpFilter(['victim'], '11.8.2-MariaDB');
    if ($max !== null) { $f->setSinkMaxBytes($max); }
    $n = 0; $f->setStatementSink(static function (string $s) use (&$n): void { $n = max($n, strlen($s)); });
    $base = memory_get_usage(); $err = null;
    try { $f->run($fh); } catch (RuntimeException $e) { $err = $e->getMessage(); }
    fclose($fh);
    return [$err, memory_get_peak_usage() - $base, $n];
};
if (method_exists('RivetSqlDumpFilter', 'setSinkMaxBytes')) {
    [$err, $peak] = $run(4 * 1024 * 1024);
    $ok($err !== null && str_contains($err, 'max_allowed_packet'), 'a 48 MB statement against a 4 MB packet limit is refused while reading (' . substr((string) $err, 0, 80) . ')');
    $ok($peak < 24 * 1024 * 1024, 'peak memory stays near the limit, not near the statement size (' . (int) ($peak / 1048576) . ' MB)');
    [$err, $peak, $n] = $run(64 * 1024 * 1024);
    $ok($err === null && $n > 48 * 1024 * 1024, 'a statement under the limit still passes whole (' . (int) ($n / 1048576) . ' MB)');
} else {
    [$err, $peak] = $run(null);
    $ok(false, 'BASE: no limit on the capture; peak memory ' . (int) ($peak / 1048576) . ' MB for a 48 MB statement');
}

// --- zip budget -----------------------------------------------------------------------------------------------------------------------------------------
if (!function_exists('setupZipBudgetReason')) {
    $ok(false, 'BASE: no zip budget helper (extractTo writes whatever the archive expands to)');
} else {
    $mk = function (string $name, array $entries) use ($tmp): ZipArchive {
        $p = "$tmp/$name"; $z = new ZipArchive(); $z->open($p, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $en => $data) { $z->addFromString($en, $data); }
        $z->close(); $z = new ZipArchive(); $z->open($p); return $z;
    };
    $z = $mk('good.zip', ['db.sql' => str_repeat("INSERT INTO t VALUES (1);\n", 1000), 'uploads.zip' => random_bytes(2048)]);
    $ok(setupZipBudgetReason($z, (int) filesize("$tmp/good.zip"), $tmp) === null, 'an ordinary backup passes');
    $z = $mk('bomb.zip', ['db.sql' => str_repeat('0', 80 * 1024 * 1024)]);   // a few KB of deflate
    $sz = (int) filesize("$tmp/bomb.zip");
    $why = setupZipBudgetReason($z, $sz, $tmp);
    $ok($why !== null && str_contains($why, 'out of proportion'), "an 80 MB entry in a {$sz}-byte upload is refused as a bomb (" . (string) $why . ')');
    $entries = []; for ($i = 0; $i < 20001; $i++) { $entries["f$i"] = ''; }
    $z = $mk('many.zip', $entries);
    $why = setupZipBudgetReason($z, (int) filesize("$tmp/many.zip"), $tmp);
    $ok($why !== null && str_contains($why, 'too many'), 'more than 20000 entries are refused');
}
$idx = (string) file_get_contents($root . '/setup/index.php');
// IT-RT11: the outer zip is no longer extracted with extractTo() (see it_rt11_setup_zip_real_bytes.php); the declared-size budget stays as the early refusal
$ok(!function_exists('setupZipBudgetReason') || (str_contains($idx, 'setupZipBudgetReason') && str_contains($idx, 'register_shutdown_function') && (strpos($idx, 'setupZipBudgetReason') < (strpos($idx, 'extractTo($tempDir)') ?: strpos($idx, 'setupExtractOuterZip')))), 'setup/index.php checks the budget before it extracts and registers a shutdown cleanup of the temp dir');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
