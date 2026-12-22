<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)

/* The Tickets list (agent/ticket_list.php) reuses $row for each ticket's last reply and task count. The cells drawn after those queries must
 * read the ticket's own row, or the SLA badge, the "Merged" label and the category colour silently disappear. No database. */

chdir(dirname(__DIR__));
$src = file_get_contents('agent/ticket_list.php');
$cells = substr($src, strpos($src, '<tr class="<?php'), strpos($src, '</form>') - strpos($src, '<tr class="<?php'));
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$check(str_contains($src, '$ticket_row = $row;'), 'the ticket row is kept before $row is reused');
$check(!preg_match('/\$row\[|slaDueState\(\$mysqli, \$row,/', $cells), 'no cell reads the reused $row');
$check(str_contains($cells, "slaDueState(\$mysqli, \$ticket_row,") && str_contains($cells, "\$ticket_row['ticket_merged_into_id']"), 'SLA badge and Merged label use the ticket row');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
