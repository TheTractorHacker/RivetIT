<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT11: the wizard's CHECK pass measures statements instead of capturing them (length-only sink); the import pass captures at most min(packet-16, 256 MB).
 * No database. BEFORE: RIVETIT_RT11_BASE_ROOT=<checkout of 1f66143e7> (no length sink: the same probe through the text sink shows the memory it pins).
 */
$root = getenv('RIVETIT_RT11_BASE_ROOT') ?: dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
require_once $root . '/deploy/lib/sql_dump_filter.php';
$tmp = sys_get_temp_dir() . '/rt11_chk_' . bin2hex(random_bytes(4)); mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp): void { foreach (glob("$tmp/*") ?: [] as $f) { @unlink($f); } @rmdir($tmp); });
$big = "$tmp/big.sql";
$h = fopen($big, 'wb'); fwrite($h, "CREATE TABLE `a` (`x` longtext);\nINSERT INTO `a` VALUES ('"); for ($i = 0; $i < 96; $i++) { fwrite($h, str_repeat('a', 1 << 20)); } fwrite($h, "');\nINSERT INTO `a` VALUES ('b');\n"); fclose($h);
$probe = function (bool $lenOnly) use ($big): array {
    $fh = fopen($big, 'rb'); $f = new RivetSqlDumpFilter(['victim'], '11.8.2-MariaDB'); $max = 0; $n = 0;
    $cb = static function ($s) use (&$max, &$n): void { $n++; $max = max($max, is_int($s) ? $s : strlen($s)); };
    if ($lenOnly) { $f->setStatementLengthSink($cb); } else { $f->setStatementSink($cb); }
    gc_collect_cycles(); memory_reset_peak_usage(); $base = memory_get_usage();
    $f->run($fh); fclose($fh);
    return [$max, $n, memory_get_peak_usage() - $base];
};
if (!method_exists('RivetSqlDumpFilter', 'setStatementLengthSink')) {
    [$max, $n, $peak] = $probe(false);
    $ok(false, 'BASE: no length-only sink; the text sink pins ' . (int) ($peak / 1048576) . ' MB for a 96 MB statement');
    echo "1 FAILED\n"; exit(1);
}
[$maxT, $nT, $peakT] = $probe(false);
[$maxL, $nL, $peakL] = $probe(true);
$ok($nL === $nT && $nL === 3, "the same three statements are seen ($nL)");
$ok(abs($maxL - $maxT) <= 4 && $maxL > 96 * 1048576, "the longest statement measures the same ($maxL vs $maxT bytes, delimiter excluded)");
$ok($peakL < 24 * 1048576, 'length-only peak memory stays small (' . (int) ($peakL / 1048576) . ' MB) where the text sink holds ' . (int) ($peakT / 1048576) . ' MB');
// the packet limit still applies in length-only mode
$fh = fopen($big, 'rb'); $f = new RivetSqlDumpFilter(['victim'], '11.8.2-MariaDB'); $f->setSinkMaxBytes(16 * 1048576); $f->setStatementLengthSink(static function ($l): void {});
$err = null; try { $f->run($fh); } catch (RuntimeException $e) { $err = $e->getMessage(); } fclose($fh);
$ok($err !== null && str_contains($err, 'max_allowed_packet'), 'a 96 MB statement against a 16 MB limit is refused while it is read (length-only too)');
// DELIMITER block and a last statement without a delimiter keep their lengths
$d = "$tmp/d.sql"; file_put_contents($d, "DELIMITER \$\$\nCREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; END\$\$\nDELIMITER ;\nINSERT INTO t VALUES (1)");
$fh = fopen($d, 'rb'); $f = new RivetSqlDumpFilter(['victim'], '11.8.2-MariaDB'); $ls = []; $f->setStatementLengthSink(static function ($l) use (&$ls): void { $ls[] = $l; }); $f->run($fh); fclose($fh);
$ok(count($ls) === 2 && $ls[1] >= strlen('INSERT INTO t VALUES (1)') && $ls[1] <= strlen('INSERT INTO t VALUES (1)') + 4, 'a trigger body and an unterminated last statement are measured, untrimmed (a few bytes of surrounding whitespace at most) (' . implode(',', $ls) . ')');
$sf = (string) file_get_contents($root . '/setup/setup_functions.php');
$ok(str_contains($sf, 'setStatementLengthSink(') && str_contains($sf, '256 * 1024 * 1024'), 'setupCheckRestoreSql uses the length sink; the import pass caps capture at 256 MB');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
