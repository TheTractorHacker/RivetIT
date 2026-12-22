<?php
/*
 * Patch compliance (RMM Phase 4): which devices miss critical or security updates, by department, site or group, the devices to look at and the ring distribution.
 * Needs the RMM module and the `patching` sub-switch (Administration > Endpoint agent > Patch management). Every read and write goes through RivetCore's technician API as the
 * signed-in user (includes/rmm_pat_ui.php), which applies the abilities and the department scope.
 */

$page_extra_css = ['/css/itflow_patching.css'];   // this page's own rules (includes/header.php)

require_once "includes/inc_all.php";
enforceUserPermission('module_rmm');
require_once dirname(__DIR__) . '/includes/rmm_pat_ui.php';

mysqli_report(MYSQLI_REPORT_OFF);

$ctx = rivetRmmPatPage($mysqli, (int) $session_user_id, (string) $session_name);   // renders the module-off / switch-off / no-access notice and returns null
if ($ctx === null) {
    return;
}
// .rv-stack: the view's tables become one card per row on a phone (js/app.js labels them, css/itflow_patching.css).
echo '<div class="rv-stack">';
echo rivetRmmPatFleetPage(rivetRmmPatFleetView($ctx, $_GET));
echo '</div>';

require_once "../includes/footer.php";
