<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* Credential CSV: username, password and OTP are formula guarded on export and restored exactly on import. No DB.
 *   php tests/credential_csv_formula_roundtrip.php */
$root = dirname(__DIR__);
require $root . '/src/Reports/ReportExport.php';
use ITFlow\Reports\ReportExport as RE;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

$values = ['=HYPERLINK("x")', '+Zq7', '-Kx9#aP!', '@home', '|cmd', "\tx", "'=abc", "''+1a", "'", "'plain", '-5', '+123', "'-5", 'a"b,c\\', 'pa=ss', ''];
$fh = fopen('php://memory', 'w+');
foreach ($values as $v) { fputcsv($fh, ['n', 'd', RE::secretCell($v), RE::secretCell($v), RE::secretCell($v), 'u'], ',', '"', ''); }
rewind($fh);
$cells = []; $back = [];
while (($r = fgetcsv($fh, 1000, ',', '"', '')) !== false) { $cells[] = $r[3]; $back[] = RE::secretFromCell($r[3]); }
$ok($back === $values, 'export then import restores every value byte for byte');
$ok(!array_filter($cells, static fn ($c) => $c !== '' && !is_numeric($c) && in_array($c[0], ['=', '+', '-', '@', '|', "\t", "\r"], true)), 'no exported cell starts with a formula trigger');
$ok(RE::secretFromCell('=typed-by-hand') === '=typed-by-hand' && RE::secretFromCell("'quoted'") === "'quoted'", 'a hand-written file is left alone unless it looks guarded');

$cred = (string) file_get_contents("$root/agent/post/credential.php");
$ok(substr_count($cred, 'ReportExport::secretCell(') === 3, 'export guards username, password and OTP');
$ok(substr_count($cred, 'ReportExport::secretFromCell(') === 3, 'import strips username, password and OTP');
exit($fails === 0 ? 0 : 1);
