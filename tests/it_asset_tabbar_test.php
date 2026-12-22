<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)

/* The asset page's tab row (includes/rmm_ui_render.php rivetRmmUiTabBar): less used tabs sit under "More", every tab keeps its id and pane,
 * and each agent tab can still be opened by its name in the address. No database. */

chdir(dirname(__DIR__));
$src = file_get_contents('includes/rmm_ui_render.php');
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

// the renderer alone, without loading the pages' dependencies
$from = strpos($src, 'function rivetRmmUiTabBar(');
$to = strpos($src, "\n}\n", $from);
eval(substr($src, $from, $to - $from + 3));

$tab = static fn (string $id, bool $row, int $count = 0, bool $active = false): array => ['id' => "t-$id", 'target' => "p-$id", 'icon' => 'x', 'label' => ucfirst($id), 'row' => $row, 'count' => $count, 'active' => $active];
$html = rivetRmmUiTabBar([$tab('overview', true, 0, true), $tab('alerts', true, 2), $tab('logs', false), $tab('changes', false, 3)]);
$check(substr_count($html, 'class="nav-link small') === 3 && substr_count($html, 'class="dropdown-item small') === 2, 'two row tabs and More, the rest are menu items');
$check(str_contains($html, 'id="t-logs"') && str_contains($html, 'data-bs-target="#p-logs"'), 'a tab under More keeps its id and pane');
$check(str_contains($html, '>More <span class="badge text-bg-secondary ms-1">3</span>'), 'More shows what is waiting inside it');
$check(str_contains($html, 'Alerts <span class="badge text-bg-danger ms-1">2</span>'), 'a row tab shows its count');
$check(!str_contains(rivetRmmUiTabBar([$tab('overview', true, 0, true)]), 'dropdown'), 'no More menu when everything fits the row');

preg_match_all("/^\s+\['([a-z]+)', '[a-z-]+', '[^']+', [^\n]*\],$/m", substr($src, strpos($src, 'function rivetRmmUiTabs(')), $m);
preg_match('/\^rmm-\(([a-z|]+)\)\$/', file_get_contents('js/rmm_panel.js'), $re);
$missing = array_diff($m[1], explode('|', $re[1] ?? ''));
$check(count($m[1]) >= 13 && $missing === [], 'every agent tab opens from the address: ' . implode(',', $missing));

$css = file_get_contents('plugins/fontawesome-free/css/all.min.css');
$used = [];
foreach (['agent/includes/asset/header.php', 'agent/includes/asset/details_column.php', 'agent/asset_details.php', 'includes/rmm_ui_render.php'] as $f) {
    preg_match_all('/(?<![\w-])fa-([a-z0-9]+(?:-[a-z0-9]+)*)(?![\w-])/', file_get_contents($f), $names);
    $used = array_merge($used, $names[1]);
}
$tabs = substr($src, strpos($src, 'function rivetRmmUiTabs('));
preg_match_all("/\['[a-z]+', '([a-z-]+)', '[A-Z][^']*'/", $tabs . file_get_contents('agent/asset_details.php'), $icons);
$used = array_unique(array_merge($used, $icons[1]));
$unknown = array_filter($used, static fn ($n) => !preg_match('/\.fa-' . preg_quote($n, '/') . '(?![\w-])/', $css));
$check(count($used) > 40 && $unknown === [], 'every Font Awesome name used exists: ' . implode(', ', $unknown));

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
