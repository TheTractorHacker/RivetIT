<?php
/*
 * Execution control: the emergency suspension of script execution (suspend / resume with a reason) and the execution policy (the approval chain switch).
 * Needs the RMM module and the `scripts` sub-switch. Every read and write goes through RivetCore's technician API as the signed-in user; see includes/rmm_exec_pages.php.
 */

require_once "includes/inc_all.php";
enforceUserPermission('module_rmm');
require_once dirname(__DIR__) . '/includes/rmm_exec_pages.php';

mysqli_report(MYSQLI_REPORT_OFF);

$ctx = rivetRmmAutoPage($mysqli, 'scripts', (int) $session_user_id, (string) $session_name);   // renders the module-off / switch-off / no-access notice and returns null
if ($ctx === null) {
    return;
}
$rmm_auto_extra_js = ['rmm_scr.js'];
echo rivetRmmExecControlPage(rivetRmmExecControlView($ctx), $ctx);

require_once "../includes/footer.php";
