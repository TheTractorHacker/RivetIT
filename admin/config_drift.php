<?php
/*
 * Administration > Configuration management > Drift. Needs the RMM module, `security_config` and `config_management`. Everything goes through RivetCore's technician API as the signed-in user (includes/security_ui.php).
 */

require_once "includes/inc_all_config.php";   // administrators and managers; Core still checks the Configuration management abilities on every read and write
require_once dirname(__DIR__) . '/includes/rmm_bootstrap.php';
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
