<?php
/*
 * Device groups: create, rename and delete groups of endpoint agent devices, see their members, add devices and remove the ones added by hand.
 * Needs the RMM module (no sub-switch). Every read and write goes through RivetCore's technician API as the signed-in user; see includes/rmm_grp_ui.php.
 */

require_once "includes/inc_all.php";
enforceUserPermission('module_rmm');
require_once dirname(__DIR__) . '/includes/rmm_grp_ui.php';

mysqli_report(MYSQLI_REPORT_OFF);

$ctx = rivetRmmAutoPage($mysqli, '', (int) $session_user_id, (string) $session_name);   // renders the module-off / no-access notice and returns null
if ($ctx === null) {
    return;
}
echo rivetRmmGrpPage(rivetRmmGrpView($ctx, $_GET), $ctx);

require_once "../includes/footer.php";
