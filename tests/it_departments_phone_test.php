<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* Departments: the row's cells are named so the narrow layout can place them, and the page loads its own stylesheet. No database. */

chdir(dirname(__DIR__));
$src = file_get_contents('agent/clients.php');
$css = file_get_contents('css/itflow_departments.css');
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$cells = ['d-name', 'd-contact', 'd-loc', 'd-health', 'd-rec', 'd-act'];
$check(!array_filter($cells, static fn (string $c): bool => !str_contains($src, $c) || !str_contains($css, ".$c")), 'every cell is named and placed');
$check(str_contains($src, "\$page_extra_css = ['/css/itflow_departments.css'];"), 'the page loads its own stylesheet');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
