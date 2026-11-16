<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-twin-R6: the stored recurring-ticket frequency is the canonical display case the edit modal preselects with (not lower-cased). */
require dirname(__DIR__) . '/includes/recurring_validation.php';
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
foreach (['monthly' => 'Monthly', 'MONTHLY' => 'Monthly', ' three days ' => 'Three Days', 'Biannually' => 'Biannually'] as $in => $want) {
    $ok(recurringTicketFrequencyCanonical($in) === $want, "'$in' is stored as '$want'");
}
$ok(recurringTicketFrequencyCanonical('daily') === null && recurringTicketFrequencyCanonical('') === null, 'unknown values are refused');
$edit = (string) file_get_contents(dirname(__DIR__) . '/agent/modals/recurring_ticket/recurring_ticket_edit.php');
preg_match_all('/== "([A-Za-z ]+)"\) \{ echo "selected"/', $edit, $m);
$ok(array_slice($m[1], -7) === ['Three Days', 'Weekly', 'Biweekly', 'Monthly', 'Quarterly', 'Biannually', 'Annually'], 'edit modal preselects with exactly the canonical strings');
exit($fails === 0 ? 0 : 1);
