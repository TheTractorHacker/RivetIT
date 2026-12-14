<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Form posts of the Device approvals page: link (to the chosen asset), create_asset, reject, approve_selected. Each decision is TechnicianActions::resolvePending() as the signed-in user:
 * Core checks rmm.device.manage for the device's department, refuses a device that is no longer waiting and writes the audit line. Core's message is shown as it is, with Core's mesh_note when it
 * returns one (a device's own Mesh node is approved with it from a later Core release; nothing here depends on that).
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_bootstrap.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_dapp_ui.php';

$ctx = rivetRmmAutoPostBegin($mysqli, '', (int) $session_user_id, (string) $session_name);
$ret = '/agent/rmm_device_approvals.php';
$rmm = rivetRmmModule($mysqli);
$who = rivetRmmPrincipal($ctx['uid'], $ctx['name']);
$resolve = static function (int $deviceId, string $action, ?int $assetId) use ($rmm, $who): array {
    $r = $rmm->technician()->resolvePending($who, $deviceId, $action, $assetId);

    return ['ok' => $r->ok, 'message' => $r->message, 'status' => $r->http, 'mesh_note' => is_string($r->data['mesh_note'] ?? null) ? $r->data['mesh_note'] : ''];
};

$action = rivetRmmAutoStr('action', 40);
if (!in_array($action, ['link', 'create_asset', 'reject', 'approve_selected'], true)) {
    rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Unknown action.'], '', $ret);
}
if (!$ctx['perm']['manage']) {
    rivetRmmAutoDone(['ok' => false, 'status' => 403, 'error' => 'Only an administrator can approve or reject devices.'], '', $ret);
}
if ($action === 'approve_selected') {
    $ids = rivetRmmGrpIds($_POST['device_ids'] ?? []);
    if ($ids === []) {
        rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Tick at least one device.'], '', $ret);
    }
    if (count($ids) > RIVET_RMM_DAPP_BULK_MAX) {
        rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Approve at most ' . RIVET_RMM_DAPP_BULK_MAX . ' devices at a time (you ticked ' . count($ids) . ').'], '', $ret);
    }
    $view = rivetRmmDappView($ctx + ['mysqli' => $mysqli, 'csrf' => '']);
    $res = rivetRmmDappApproveMany($view['items'], $ids, $resolve);
    $c = rivetRmmGrpCounts($res);
    $notes = array_values(array_filter($res, static fn (array $x): bool => $x['status'] !== 'done'));
    $msg = $c['done'] . ' approved' . ($c['skipped'] ? ', ' . $c['skipped'] . ' left for you to choose' : '') . ($c['failed'] ? ', ' . $c['failed'] . ' failed' : '') . '.'
        . ($notes ? ' ' . $notes[0]['hostname'] . ': ' . $notes[0]['message'] : '');
    rivetRmmAutoDone(['ok' => $c['failed'] === 0 && $c['done'] > 0, 'status' => 422, 'error' => $msg], $msg, $ret);
}
$deviceId = (int) (rivetRmmAutoInt('device_id') ?? 0);
$assetId = $action === 'link' ? (int) (rivetRmmAutoInt('asset_id') ?? 0) : null;
if ($action === 'link' && $assetId <= 0) {
    rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Choose the asset to link it to.'], '', $ret);
}
$r = $resolve($deviceId, $action, $assetId);
rivetRmmAutoDone(['ok' => $r['ok'], 'status' => $r['status'], 'error' => $r['message']], trim($r['message'] . ' ' . $r['mesh_note']), $ret);
