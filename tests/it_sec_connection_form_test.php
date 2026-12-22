<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* Security connections: the settings form holds no second form (a browser drops the inner tag, so its "remove" action was sent by "Save changes"). No database. */

$src = file_get_contents(dirname(__DIR__) . '/includes/security_ui.php');
$start = strpos($src, 'class="secx-form"');
$end = $start === false ? false : strpos($src, '</form>', $start);
$inside = $end === false ? '' : substr($src, $start, $end - $start);
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};
$check($inside !== '' && str_contains($inside, "value=\"save_integration\""), 'the settings form is found');
$check(!str_contains($inside, 'rivetRmmAutoActionForm(') && !str_contains($inside, 'delete_integration'), 'no other form or action sits inside it');
$check(str_contains(substr($src, (int) $end), "'delete_integration'"), 'removing the connection is its own form');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
