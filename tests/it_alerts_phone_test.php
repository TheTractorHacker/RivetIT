<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* Alerts: the row's cells are named so the phone layout can place them, the filters open from one button, and the page loads its own
 * stylesheet. No database. */

chdir(dirname(__DIR__));
$src = file_get_contents('agent/alerts.php');
$css = file_get_contents('css/itflow_alerts.css');
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$cells = ['al-pick', 'al-sev', 'al-state', 'al-device', 'al-dept', 'al-check', 'al-msg', 'al-age', 'al-source', 'al-actions'];
$check(!array_filter($cells, static fn (string $c): bool => !str_contains($src, $c) || !str_contains($css, ".$c")), 'every cell is named and placed');
$check(str_contains($src, 'id="alertsFilters"') && str_contains($src, "count(\$chips)"), 'one Filters button shows how many are on');
$check(str_contains($src, "\$page_extra_css = ['/css/itflow_alerts.css'];"), 'the page loads its own stylesheet');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
