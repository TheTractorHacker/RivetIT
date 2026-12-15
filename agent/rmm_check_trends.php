<?php
/*
 * The 24 hour check trends of the asset page's Checks card, on demand. The page itself carries a "Loading history" placeholder per check and
 * js/rmm_panel.js fetches the cells here once the card is visible, so building the page no longer reads up to 20 check histories first.
 * A read-only JSON endpoint on the session, like agent/rmm_job_output.php.
 *
 *   GET /agent/rmm_check_trends.php?device_id=ID&keys[]=KEY&keys[]=KEY ...   (1 to RIVET_RMM_UI_TREND_MAX keys of letters, digits and _ . : -; anything else is 400)
 *
 * Authorization is RivetCore's: the device must be visible to the user (outside their departments looks exactly like missing: 404). The module being
 * off answers 404 without a query. History is read per device and key, so an unknown key just comes back as "no history yet".
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_bootstrap.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_ui_render.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
mysqli_report(MYSQLI_REPORT_OFF);

$fail = static function (int $code, string $error): void {
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $error]);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    $fail(405, 'Use GET.');
}
if (!rivetRmmEnabled($mysqli) || lookupUserPermission('module_rmm') < 1) {
    $fail(404, 'Not found.');
}
$uid = (int) $session_user_id;
$deviceId = intval($_GET['device_id'] ?? 0);
if ($deviceId <= 0) {
    $fail(404, 'Not found.');
}
$keys = $_GET['keys'] ?? null;
if (!is_array($keys) || $keys === [] || count($keys) > RIVET_RMM_UI_TREND_MAX) {
    $fail(400, 'Ask for 1 to ' . RIVET_RMM_UI_TREND_MAX . ' check keys.');
}
$want = [];
foreach ($keys as $k) {
    if (!is_string($k) || preg_match('/^[A-Za-z0-9_.:-]{1,100}$/', $k) !== 1) {
        $fail(400, 'A check key is not valid.');
    }
    $want[$k] = true;
}
$rmm = rivetRmmModule($mysqli);
if ($rmm->technician()->visibleDevice($uid, $deviceId) === null) {
    $fail(404, 'Not found.');
}
$days = (int) ($rmm->settings()->limits()['check_history_days'] ?? 0);
if ($days <= 0) {
    echo json_encode(['success' => true, 'cells' => new stdClass()]);
    exit;
}
$hours = max(1, min(24, $days * 24));
$read = $rmm->readModel();
$now = time();
$cells = [];
foreach (array_keys($want) as $key) {
    $cells[$key] = rivetRmmUiTrendCell($key, rivetRmmUiTrend($read->checkHistory($deviceId, $key, $hours, 200), $now), false);
}
echo json_encode(['success' => true, 'cells' => (object) $cells], JSON_INVALID_UTF8_SUBSTITUTE);
