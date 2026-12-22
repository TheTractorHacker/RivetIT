<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* Two links that led nowhere for a technician with one department: a licence of another department on an asset, and the (empty) department
 * link of a ticket that has no department. No database. */

chdir(dirname(__DIR__));
$asset = file_get_contents('agent/asset_details.php');
$list = file_get_contents('agent/ticket_list.php');
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$check(str_contains($asset, "\$software_open = \$session_is_admin || !\$client_access_string || \$software_client === 0") && str_contains($asset, '<?php if ($software_open) { ?>'), 'a licence is a link only when its department can be opened');
$check(str_contains($list, 'if (!$client_url && $client_id)'), 'a ticket without a department has no department link');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
