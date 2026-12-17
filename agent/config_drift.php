<?php
/*
 * Configuration management > Drift. Needs the RMM module, `security_config` and `config_management`. Everything goes through RivetCore's technician API as the signed-in user (includes/security_ui.php).
 */

ob_start();   // buffer the page: a denial can then still answer 403 after the app shell has started
$page_required_module = 'module_rmm';

require_once "includes/inc_all.php";
if (lookupUserPermission('module_rmm') < 1) {
    http_response_code(403);
}
enforceUserPermission('module_rmm');
require_once dirname(__DIR__) . '/includes/security_ui.php';

mysqli_report(MYSQLI_REPORT_OFF);

$ctx = rivetSecPage($mysqli, (int) $session_user_id, (string) $session_name, 'config_management');   // renders the notice and returns null when off or not allowed
if ($ctx === null) {
    require_once "../includes/footer.php";
    return;
}
$sel = rivetSecClient($ctx, $_GET);
$int = static fn (string $k): int => isset($_GET[$k]) && is_string($_GET[$k]) && ctype_digit($_GET[$k]) ? (int) $_GET[$k] : 0;
echo rivetSecCfgDriftPage($ctx, $sel['clients'], $sel['id'], is_string($_GET['status'] ?? null) ? $_GET['status'] : 'open');

require_once "../includes/footer.php";
