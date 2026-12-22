<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* Whole words in table cells: the stylesheet rule applies only to tables that js/app.js has marked as still fitting, and code and monospace
 * values may still break anywhere. No database. */

chdir(dirname(__DIR__));
$css = file_get_contents('css/itflow_design.edition.css');
$js = file_get_contents('js/app.js');
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$check(str_contains($css, 'main .table.words-whole :is(th, td)'), 'whole words only on a table marked words-whole');
$check((bool) preg_match('/\.words-whole :is\(th, td\) :is\(code, pre, \.font-monospace, \.text-break\)[^{]*\{ overflow-wrap: anywhere !important; \}/s', $css), 'code and monospace values still break anywhere');
$check(str_contains($js, "t.classList.add('words-whole')") && str_contains($js, "wide.filter(tooWide).forEach(function (t) { t.classList.remove('words-whole', 'words-tight'); });"), 'a table that would no longer fit loses the class');
$check(str_contains($js, 't.rows.length <= 151'), 'very long tables are not measured');
$check(str_contains($js, 'if (window.innerWidth === width) return;'), 'a resize that keeps the width measures nothing');
$check(str_contains(file_get_contents('agent/contacts.php'), "\$page_extra_css = ['/css/itflow_contacts.css']"), 'Contacts loads its own stylesheet');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
