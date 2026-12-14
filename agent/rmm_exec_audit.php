<?php
/*
 * Execution audit: a read-only, filterable view of the execution audit trail (who ran which script where, in which context, with what result; approvals,
 * denials, refusals, suspensions). Needs the RMM module, the `scripts` sub-switch and rmm.audit.read (or rmm.admin); Core decides on every read.
 */

require_once "includes/inc_all.php";
enforceUserPermission('module_rmm');
require_once dirname(__DIR__) . '/includes/rmm_exec_pages.php';

mysqli_report(MYSQLI_REPORT_OFF);

$ctx = rivetRmmAutoPage($mysqli, 'scripts', (int) $session_user_id, (string) $session_name);
if ($ctx === null) {
    return;
}
if (!rivetRmmModule($mysqli)->authorizer()->allowed((int) $session_user_id, \RivetCore\Rmm\Authz\RmmAbility::AUDIT_READ, 0) && !$ctx['perm']['admin']) {
    itflow_render_denied('Your role cannot read the execution audit trail. An administrator can grant it under Administration > Roles (RMM execution control).', 'No access');
    return;
}
echo rivetRmmExecAuditPage(rivetRmmExecAuditView($ctx, $_GET), $ctx);

require_once "../includes/footer.php";
