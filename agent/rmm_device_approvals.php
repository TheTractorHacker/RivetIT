<?php
/*
 * Device approvals: the enrolled devices waiting for an administrator, why each waits, and approve (link to an asset / new asset) or reject, one by one or "Approve selected".
 * Needs the RMM module (no sub-switch). The list and every decision are RivetCore's, as the signed-in user; see includes/rmm_dapp_ui.php.
 */

require_once "includes/inc_all.php";
enforceUserPermission('module_rmm');
require_once dirname(__DIR__) . '/includes/rmm_dapp_ui.php';

mysqli_report(MYSQLI_REPORT_OFF);

$ctx = rivetRmmAutoPage($mysqli, '', (int) $session_user_id, (string) $session_name);
if ($ctx === null) {
    return;
}
echo rivetRmmDappPage(rivetRmmDappView($ctx), $ctx);

require_once "../includes/footer.php";
