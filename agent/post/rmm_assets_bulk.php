<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Bulk actions of the RMM Assets page, on the devices behind the ticked assets: group_add (an existing group, or a name that is reused or created), group_remove, policy_assign.
 * A direct JSON endpoint like agent/post/rmm_agent.php. Each action runs through RivetCore's technician API as the signed-in user, one call per device, so Core's abilities, client scope and audit
 * apply to every device and one refusal never undoes the others. An asset the person may not see, or that has no RivetIT agent, is reported and left alone. Nothing destructive is offered here.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_bootstrap.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_grp_ui.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
mysqli_report(MYSQLI_REPORT_OFF);

$json = static function (int $http, array $body): never {
    http_response_code($http);
    echo json_encode($body);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $json(405, ['success' => false, 'code' => 'method', 'error' => 'POST only.']);
}
if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
    $json(403, ['success' => false, 'code' => 'csrf', 'error' => 'Invalid CSRF token']);
}
if (lookupUserPermission('module_rmm') < 1) {
    $json(403, ['success' => false, 'code' => 'forbidden', 'error' => 'You do not have access to RMM.']);
}
if (!rivetRmmEnabled($mysqli)) {
    $json(404, ['success' => false, 'code' => 'module_off', 'error' => 'Remote management is turned off.']);
}
$uid = (int) $session_user_id;
$perm = rivetRmmAutoPerm($mysqli, $uid);
if (!$perm['view']) {
    $json(403, ['success' => false, 'code' => 'forbidden', 'error' => 'Your role cannot view agent devices.']);
}
$api = static fn (string $method, array $seg, array $query = [], ?array $body = null): array => rivetRmmAutoApi($mysqli, $uid, (string) $session_name, $method, $seg, $query, $body);

$op = (string) ($_POST['action'] ?? '');
if (!in_array($op, ['group_add', 'group_remove', 'policy_assign'], true)) {
    $json(422, ['success' => false, 'code' => 'invalid', 'error' => 'Unknown action.']);
}
// Asked first so a hand-written request gets one clear refusal, not a list of identical per-device ones. Core asks again for every device.
if ($op === 'policy_assign' ? !$perm['admin'] : !$perm['manage']) {
    $json(403, ['success' => false, 'code' => 'forbidden', 'error' => $op === 'policy_assign' ? 'Only an administrator can assign a policy.' : 'Only an administrator can change device groups.']);
}
if ($op === 'policy_assign' && !rivetRmmFeatureOn('policies', $mysqli)) {
    $json(404, ['success' => false, 'code' => 'switch_off', 'error' => 'Policies are switched off.']);
}
$assetIds = rivetRmmGrpIds($_POST['asset_ids'] ?? []);
if ($assetIds === []) {
    $json(422, ['success' => false, 'code' => 'invalid', 'error' => 'Tick at least one device.']);
}
if (count($assetIds) > RIVET_RMM_GRP_BULK_MAX) {
    $json(422, ['success' => false, 'code' => 'too_many', 'error' => 'Select at most ' . RIVET_RMM_GRP_BULK_MAX . ' devices at a time (you selected ' . count($assetIds) . ').']);
}
$params = [];
$extra = [];
if ($op === 'policy_assign') {
    $params['policy_id'] = (int) ($_POST['policy_id'] ?? 0);
    if ($params['policy_id'] <= 0) {
        $json(422, ['success' => false, 'code' => 'invalid', 'error' => 'Choose a policy.']);
    }
} else {
    $g = rivetRmmGrpResolveGroup($api, (int) ($_POST['group_id'] ?? 0), $op === 'group_add' ? (string) ($_POST['new_name'] ?? '') : '');
    if (!$g['ok'] || ($op === 'group_remove' && $g['created'])) {
        $json($g['ok'] ? 422 : max(400, (int) $g['status']), ['success' => false, 'code' => 'group', 'error' => $g['ok'] ? 'Choose a group.' : $g['error']]);
    }
    $params['group_id'] = $g['group_id'];
    $extra = ['group_id' => $g['group_id'], 'group_name' => $g['name'], 'group_created' => $g['created']];
}

$map = rivetRmmGrpAssetDevices($mysqli, $assetIds, (string) ($client_access_string ?? ''), (bool) $session_is_admin);
$results = rivetRmmGrpRunDevices($api, $op, $params, $map['devices']);
foreach ($map['no_agent'] as $n) {
    $results[] = ['asset_id' => $n['asset_id'], 'device_id' => 0, 'hostname' => $n['hostname'], 'status' => 'skipped', 'message' => 'No RivetIT agent on this computer, so it cannot be grouped or given a policy.'];
}
foreach ($map['unknown'] as $id) {
    $results[] = ['asset_id' => $id, 'device_id' => 0, 'hostname' => 'asset ' . $id, 'status' => 'failed', 'message' => 'Not found, or outside your departments.'];
}
$counts = rivetRmmGrpCounts($results);
if ($op !== 'policy_assign' && $extra !== [] && $counts['done'] + $counts['skipped'] > 0) {
    logAction('RMM', 'Bulk', "$session_name ran \"$op\" on " . count($assetIds) . " selected asset(s) for group \"" . sanitizeInput($extra['group_name']) . "\": {$counts['done']} done, {$counts['skipped']} skipped, {$counts['failed']} failed");
}
$json(200, ['success' => $counts['failed'] === 0 && $counts['done'] + $counts['skipped'] > 0, 'code' => 'ok', 'counts' => $counts, 'results' => $results] + $extra);
