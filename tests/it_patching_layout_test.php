<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* Software catalog and Patch compliance: the pages wrap Core's view in .rv-stack and load their own stylesheet, and js/app.js turns the
 * wrapped tables into cards on a phone. No database. */

chdir(dirname(__DIR__));
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

foreach (['agent/rmm_software.php', 'agent/rmm_patches.php'] as $page) {
    $src = file_get_contents($page);
    $check(str_contains($src, "\$page_extra_css = ['/css/itflow_patching.css'];") && str_contains($src, "echo '<div class=\"rv-stack\">';"), "$page wraps its view and loads the stylesheet");
    $check(strpos($src, 'return;') < strpos($src, "echo '<div class=\"rv-stack\">';"), "$page opens the wrapper only after the access notices have returned");
}
$check(str_contains(file_get_contents('js/app.js'), "querySelectorAll('.rv-stack table.table')"), 'wrapped tables are labelled as phone cards');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
