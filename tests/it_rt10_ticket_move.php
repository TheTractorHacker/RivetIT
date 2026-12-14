<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT10 lane A: agent/post/ticket.php. Source-level checks (the handlers need a logged-in agent and a scratch DB; they could not be run end to end in this session):
 *  - change_client_ticket: a department change rotates pending client-approval keys, drops watchers, and (project dropped) clears the tasks' milestone and project labels;
 *    the vendor ticket number is erased only together with a vendor that is let go
 *  - bulk_add_ticket_project: its skip counters are initialised in its own handler and it sets ONE flash message */
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/post/ticket.php');
$ok = true;
$chk = function (bool $c, string $m) use (&$ok): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $ok = false; } };
$a = strpos($src, "isset(\$_POST['change_client_ticket'])");
$blk = substr($src, $a, strpos($src, "customAction('ticket_update'", $a) - $a);
$chk(str_contains($blk, 'ticketRotateClientApprovalKeys(') && str_contains($blk, '$moved_department'), 'T1: client approval links are re-keyed on a department move (IT-RT11: every client approval, with randomString(), by ticketRotateClientApprovalKeys)');
$chk(str_contains($blk, 'DELETE FROM ticket_watchers WHERE watcher_ticket_id'), 'T2: the old department\'s watchers are dropped');
$chk(str_contains($blk, 'SET task_milestone_id = NULL') && str_contains($blk, 'label_project_id IS NOT NULL'), 'T3: a dropped project takes its milestone and project labels off the tasks');
$chk(str_contains($blk, "&& !\$keep_vendor ? ', ticket_vendor_ticket_number = NULL'"), 'T4: the vendor ticket number goes only with a dropped vendor');
$b = strpos($src, "isset(\$_POST['bulk_add_ticket_project'])");
$bulk = substr($src, $b, strpos($src, "isset(\$_POST['bulk_add_asset_ticket'])", $b) - $b);
$chk(str_contains($bulk, '$skip_other_dept = 0;') && str_contains($bulk, '$skip_foreign_project = [];'), 'T5: the bulk project handler initialises its own counters');
$chk(substr_count($bulk, 'flash_alert(') === 2, 'T6: one success/warning message and one error message (never two flashes on the success path)');
$modal = (string) file_get_contents(dirname(__DIR__) . '/agent/modals/ticket/ticket_edit.php');
$chk(str_contains($modal, "\$lp_known ? \$project_id : 'keep'") && str_contains($src, "\$_POST['project_id'] !== 'keep'"), 'T7: a project the user may not name is posted as "keep", never by its id');
$chk(str_contains($modal, 'OR location_id = ') && str_contains($modal, 'OR vendor_id = '), 'T8: the edit form keeps the ticket\'s current shared location and vendor');
echo $ok ? "ALL PASS\n" : "FAILED\n";
exit($ok ? 0 : 1);
