<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Asset Trash page: Restore selected / Delete selected permanently. Form post of agent/asset_trash.php.
 *
 * A direct endpoint like agent/post/rmm_asset_lifecycle.php. Each asset goes through rivetAssetLcApplyAsSession() (trash_restore / purge), the same function as
 * the single actions: same permission (delete level), same department scope, and a permanent delete revokes the computer agent first and stops for that asset
 * when Core refuses. Deleting permanently needs the word DELETE typed (checked here too).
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
enforceAssetPermission(3);

$tb_do = ($_POST['do'] ?? '') === 'purge' ? 'purge' : (($_POST['do'] ?? '') === 'restore' ? 'trash_restore' : '');
$tb_ids = is_array($_POST['asset_ids'] ?? null) ? array_slice(array_unique(array_map('intval', $_POST['asset_ids'])), 0, 200) : [];
if ($tb_do === '' || $tb_ids === []) {
    flash_alert('Select at least one asset.', 'error');
    redirect('/agent/asset_trash.php');
}
if ($tb_do === 'purge' && trim((string) ($_POST['confirm_word'] ?? '')) !== 'DELETE') {
    flash_alert('Type DELETE to confirm. Nothing was deleted.', 'error');
    redirect('/agent/asset_trash.php');
}

$tb_done = 0;
$tb_failed = [];
foreach ($tb_ids as $tb_id) {
    $tb_r = rivetAssetLcApplyAsSession($mysqli, $tb_do, $tb_id, ['confirmed' => true]);
    if ($tb_r['ok']) {
        $tb_done++;
    } else {
        $tb_failed[] = $tb_r['message'];
    }
}
if ($tb_done > 0) {
    logAction('Asset', $tb_do === 'purge' ? 'Bulk Delete' : 'Bulk Restore', "$session_name " . ($tb_do === 'purge' ? 'permanently deleted' : 'restored from the Trash') . " $tb_done assets");
}
$tb_msg = "<strong>$tb_done</strong> asset(s) " . ($tb_do === 'purge' ? 'deleted permanently' : 'restored from the Trash')
    . ($tb_failed ? ' - ' . count($tb_failed) . ' not changed: ' . htmlspecialchars(implode(' ', array_slice(array_values(array_unique($tb_failed)), 0, 3)), ENT_QUOTES, 'UTF-8') : '');
flash_alert($tb_msg, $tb_failed ? 'error' : 'success');
redirect('/agent/asset_trash.php');
