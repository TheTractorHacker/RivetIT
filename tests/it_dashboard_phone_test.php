<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* My dashboard on a phone: "Needs me now" is fetched only on a narrow screen (no extra queries on a wide one), its ticket counts use the
 * Tickets list's conditions and permission gates, and long lists are cut without changing anyone's layout. No database. */

chdir(dirname(__DIR__));
$page = file_get_contents('agent/my_dashboard.php');
$needs = file_get_contents('agent/includes/dashboard_needs.php');
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$check(strpos($page, "isset(\$_GET['needs'])") < strpos($page, 'require_once "includes/inc_all.php";') && str_contains($page, 'if (!box || asked || !phone.matches)'), 'the block is a separate request, made only on a phone');
$check(str_contains($needs, "lookupUserPermission('module_support') >= 1") && str_contains($needs, "lookupUserPermission('module_rmm_alerts') >= 1"), 'tiles need the same modules as their lists');
$check(str_contains($needs, 'ticketNotParkedSql($mysqli)') && str_contains($needs, 'ticket_client_id IN (0,'), 'ticket counts leave out parked tickets and follow department access, like the list');
$check(str_contains($page, "classList.add('dash-extra')"), 'long lists are cut with a class, not removed');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
