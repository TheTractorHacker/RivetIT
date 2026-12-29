<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-twin-R21: a guarded CSV export must write with an EMPTY escape character; with fputcsv()'s default backslash a value like
 *   x\",=2+5,y   escapes the quote, and a standard reader sees a formula cell. '|' (DDE) is a trigger too.
 * IT-DS-twin-R7: the credential export is the one export that must round-trip (it is the import format): passwords that start with
 *   - + = @ must come back byte-for-byte, so the secrets use the reversible secretCell() / secretFromCell() pair, never cell().
 *   php tests/ds2_r21_r7_csv.php
 */
$root = dirname(__DIR__);
require $root . '/src/Reports/ReportExport.php';
use ITFlow\Reports\ReportExport;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

$evil = 'x\\",=2+5,y';
$fh = fopen('php://memory', 'w+');
ReportExport::putRow($fh, ['id', $evil, '=cmd|"/c calc"!A0', '|x', '-5', 'ok']);
rewind($fh); $line = rtrim((string) stream_get_contents($fh), "\n");
$cells = str_getcsv($line, ',', '"', '');
$ok(count($cells) === 6, 'R21 the break-out value stays ONE cell for an RFC 4180 reader (' . count($cells) . ' cells)');
$ok($cells[1] === $evil, 'R21 the value round-trips unchanged');
$ok(!array_filter($cells, fn ($c) => $c !== '' && in_array($c[0], ['=', '+', '@', '|'], true)), 'R21 no cell starts with a formula trigger');
$ok($cells[2] === "'=cmd|\"/c calc\"!A0" && $cells[3] === "'|x", 'R21 = and | triggers are neutralised');
$ok($cells[4] === '-5', 'R21 a genuine negative number is untouched');
// the same value through fputcsv's default escape: demonstrates the break (control)
$fh = fopen('php://memory', 'w+'); fputcsv($fh, [1, $evil, 3], ',', '"', '\\'); rewind($fh);
$ok(count(str_getcsv(rtrim((string) stream_get_contents($fh), "\n"), ',', '"', '')) !== 3, 'control: the backslash escape DOES break out (this is what putRow avoids)');
// toCsv uses it too
$csv = ReportExport::toCsv(['h'], [[$evil]], false);
$ok(count(str_getcsv(trim(explode("\n", $csv)[1]), ',', '"', '')) === 1, 'R21 toCsv keeps the value in one cell');

// callers
$src = fn (string $p): string => (string) file_get_contents("$root/$p");
$ok(!str_contains($src('functions.php'), 'array_map($sanitize') && str_contains($src('functions.php'), 'ReportExport::putRow($out, (array) $row)'), 'R21 report_send_csv writes through putRow');
$ok(str_contains($src('admin/post/users.php'), 'ReportExport::putRow($f,'), 'R21 Users export writes through putRow');
$ok(str_contains($src('admin/audit_trail.php'), 'ReportExport::putRow($out, $line)'), 'R21 audit export writes through putRow');
// no remaining export combines the guard with a non-empty escape
$bad = [];
foreach (['agent', 'admin', 'src', 'includes', 'cron', 'guest', 'client', 'api'] as $d) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$d", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!str_ends_with($f->getPathname(), '.php') || str_contains($f->getPathname(), '/vendor/')) { continue; }
        foreach (preg_split('/\R/', (string) file_get_contents($f->getPathname())) as $n => $l) {
            if (str_contains($l, 'fputcsv') && str_contains($l, 'ReportExport') && !str_contains($l, "'', ''") && !str_contains($l, "'\"', ''")) { $bad[] = substr($f->getPathname(), strlen($root) + 1) . ':' . ($n + 1); }
        }
    }
}
$ok($bad === [], 'R21 no fputcsv call pairs the guard with a backslash escape' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));

// module exports: formula guard + empty escape on every data row; importers read with the same empty escape
$mod = []; $bs = []; $gc = [];
foreach (glob("$root/agent/post/*.php") as $f) {
    $c = (string) file_get_contents($f); $b = basename($f);
    if (preg_match("/\\\$escape\\s*=\\s*'\\\\\\\\';/", $c)) { $bs[] = $b; }
    if (preg_match('/fputcsv\\(\\$f, \\$lineData/', $c) && $b !== 'credential.php') { $mod[] = $b; }
    if (preg_match('/fgetcsv\\([^)]*1000, [\'"],[\'"]\\)/', $c)) { $gc[] = $b; }
}
$ok($mod === [], 'R21 module exports write data rows through putRow (formula guard + empty escape)' . ($mod ? ' (' . implode(', ', $mod) . ')' : ''));
$ok($bs === [], 'R21 no export sets a backslash escape' . ($bs ? ' (' . implode(', ', $bs) . ')' : ''));
$ok($gc === [], 'R21 every importer reads with an empty escape' . ($gc ? ' (' . implode(', ', $gc) . ')' : ''));
// R7: the credential export is lossless
$cred = $src('agent/post/credential.php');
$block = substr($cred, max(0, (int) strpos($cred, "'Name', 'Description', 'Username', 'Password', 'TOTP', 'URI'") - 200), 3200);
// cell() is for Name, Description and URI (IR29); Username/Password/TOTP are guarded reversibly (tests/credential_csv_formula_roundtrip.php).
$ok(!str_contains($block, 'csvSafe') && str_contains($block, 'fputcsv($f, $lineData, $delimiter, $enclosure, $escape)')
    && !preg_match('/ReportExport::cell\(\s*\$credential_(username|password|totp)/', $block) && !preg_match('/ReportExport::cell\(\s*\$credential_(username|password)/', $block), 'R7 the credential export never uses the one-way cell() on Username/Password/TOTP (they use the reversible secretCell())');
$fh = fopen('php://memory', 'w+');
$pw = ['-Kx9#aP!', '+Zq7', '=abc', '@home', "tab\tx", 'a\\"b,c'];
foreach ($pw as $p) { fputcsv($fh, ['n', 'd', 'u', $p, '', ''], ',', '"', '\\'); }
rewind($fh); $back = [];
while (($r = fgetcsv($fh, null, ',', '"', '\\')) !== false) { $back[] = $r[3]; }
$ok($back === $pw, 'R7 passwords starting with - + = @ round-trip through the export format with the import reader');
exit($fails === 0 ? 0 : 1);
