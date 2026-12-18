<?php
/*
 * Administration > Settings > Security connections (RivetCore rc.86): how the company, and each department that wants its own, connects to the security tools (today: a Wazuh manager and optional indexer).
 * All configuration for connecting lives here, next to the Security module switches (Administration > Endpoint agent > Security module); the Security menu stays operational.
 * Reads and writes go through RivetCore's technician API as the signed-in administrator (includes/security_ui.php), which applies the switch, the department scope and the
 * abilities (security.manage, wazuh.manager.edit). Secrets are write-only: the form shows "Set" and a Replace box, never a value.
 */

require_once "includes/inc_all_admin.php";
require_once dirname(__DIR__) . '/includes/rmm_bootstrap.php';
require_once dirname(__DIR__) . '/includes/security_ui.php';

mysqli_report(MYSQLI_REPORT_OFF);

if (!rivetRmmEnabled($mysqli) || !rivetRmmFeatureOn('security_config', $mysqli) || !rivetRmmFeatureOn('security_providers', $mysqli)) {
    echo '<div class="card"><div class="card-body"><h3 class="h4">Security connections</h3><p class="text-muted mb-2">The Security module is switched off. Turn on <em>Security</em> and <em>Provider connections and findings</em> under Administration &gt; Endpoint agent &gt; Security module first.</p>'
        . '<a class="btn btn-primary" href="/admin/settings_endpoint_agent.php#secmodule">Open the Security module switches</a></div></div>';
    require_once "../includes/footer.php";
    return;
}
$ctx = rivetSecPage($mysqli, (int) $session_user_id, (string) $session_name, 'security_providers');   // renders the notice and returns null when not allowed
if ($ctx === null) {
    require_once "../includes/footer.php";
    return;
}
if (!rivetRmmFeatureOn('wazuh', $mysqli)) {
    echo '<div class="alert alert-info">Wazuh is switched off (Administration &gt; Endpoint agent &gt; Security module). ClamAV needs no connection: it runs through the endpoint agent.</div>';
    require_once "../includes/footer.php";
    return;
}
$sel = rivetSecClient($ctx, $_GET);
// Company-wide is the default scope (Core rc.88); a department is picked with ?client_id=N and may override it with a connection of its own.
$global = !isset($_GET['client_id']) || $_GET['client_id'] === '0' || $_GET['client_id'] === '';
echo rivetSecWazuhPage(rivetSecWazuhView($ctx, $global ? 0 : $sel['id'], $global), $ctx, $sel['clients'], true);

require_once "../includes/footer.php";
