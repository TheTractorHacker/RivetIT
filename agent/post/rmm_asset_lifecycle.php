<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Asset page: Archive / Unarchive, Delete, Retire device, Revoke device. Form post of agent/modals/asset/asset_lifecycle.php.
 *
 * A direct endpoint like agent/post/rmm_groups.php. The decisions are in includes/rmm_asset_lifecycle.php (asset permission levels as the existing
 * archive/delete handlers in agent/post/asset.php, the user's departments, and RivetCore's TechnicianActions retire/revoke as the signed-in user).
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_asset_lifecycle.php';

mysqli_report(MYSQLI_REPORT_OFF);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
    exit;   // validateCSRFToken() already redirected with the standard message
}

$lc_asset_id = intval($_POST['asset_id'] ?? 0);
$lc_do = is_string($_POST['do'] ?? null) ? $_POST['do'] : '';
$lc_uid = (int) $session_user_id;
$lc_caps = [
    'edit' => itflow_can_assets(2),
    'delete' => itflow_can_assets(3),
    'client_ok' => static fn (int $cid): bool => rivetAssetLcClientOk($mysqli, $lc_uid, (bool) $session_is_admin, $cid),
];
$lc_rmm = null;
try {
    $lc_rmm = rivetRmmEnabled($mysqli) ? rivetRmmModule($mysqli) : null;
} catch (\Throwable $e) {
    $lc_rmm = null;
}
$lc_r = rivetAssetLcApply($mysqli, $lc_rmm, rivetRmmPrincipal($lc_uid, (string) $session_name), $lc_caps, $lc_do, $lc_asset_id, [
    'reason' => is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '',
    'confirm_name' => is_string($_POST['confirm_name'] ?? null) ? $_POST['confirm_name'] : '',
]);

flash_alert(htmlspecialchars($lc_r['message'], ENT_QUOTES, 'UTF-8'), $lc_r['ok'] ? 'success' : 'error');
if ($lc_r['ok'] && $lc_r['to'] === 'list') {
    redirect('/agent/assets.php' . ($lc_r['client_id'] > 0 ? '?client_id=' . $lc_r['client_id'] : '?scope=company'));
}
redirect('/agent/asset_details.php?asset_id=' . $lc_asset_id . ($lc_r['client_id'] > 0 ? '&client_id=' . $lc_r['client_id'] : ''));
