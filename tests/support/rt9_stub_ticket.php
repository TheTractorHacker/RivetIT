<?php
// IT-RT9 test stub: what agent/post/ticket.php's edit_ticket / change_client_ticket need beyond rtB_stub_ticket.php (the real helpers from functions.php where they
// are pure DB code, no-ops for the side effects).
require_once __DIR__ . '/rtB_stub_ticket.php';
if (!function_exists('lookupUserPermission')) { function lookupUserPermission($module) { return 3; } }   // IT-RT12: the department move asks whether the actor may withdraw approvals (level 3)
require_once dirname(__DIR__, 2) . '/includes/task_approval_guard.php';   // IT-RT15: approvalGateLockedFor()
function recalculateTicketSla($m, $id) {}
function queueWebhookEvent($e, $d) {}
function getWebhookTicketPayload($id) { return []; }
if (!function_exists('randomString')) { function randomString($n = 32) { return substr(bin2hex(random_bytes($n)), 0, $n); } }
function ticketCategoryApplyOnCategoryChange(...$a) { return []; }
function ticketBillableOverrideColumnExists($m) { return false; }
function ticketNotifyHooks(...$a) {}
// the vendor helpers are lifted too (not required: rtB_stub_ticket.php stubs enforceVendorAssignable(), which the include also declares)
$tok = token_get_all((string) file_get_contents(dirname(__DIR__, 2) . '/functions.php') . '?>' . (string) file_get_contents(dirname(__DIR__, 2) . '/includes/vendor_sharing.php'));
$want = ['ticketReferenceOutsideClient', 'ticketRotateGuestKey', 'ticketRotateClientApprovalKeys', 'ticketDetachTasksFromProject', 'ticketHistoryNote',
    'vendorSharedColumnExists', 'vendorSqlPrefix', 'vendorSharedCentralSql', 'vendorVisibleSql', 'vendorAssignableToClient'];   // IT-RT11: the real key rotation (it was a stub returning '')
for ($i = 0, $N = count($tok); $i < $N; $i++) {
    if (!is_array($tok[$i]) || $tok[$i][0] !== T_FUNCTION) { continue; }
    $j = $i + 1; while (is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) { $j++; }
    if (!is_array($tok[$j]) || $tok[$j][0] !== T_STRING || !in_array($tok[$j][1], $want, true)) { continue; }
    $code = ''; $d = 0; $started = false;
    for ($k = $i; $k < $N; $k++) {
        $t = $tok[$k]; $txt = is_array($t) ? $t[1] : $t; $code .= $txt;
        if ($txt === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $d++; $started = true; }
        elseif ($txt === '}') { $d--; if ($started && $d === 0) { break; } }
    }
    eval($code);
}
