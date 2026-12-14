<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * RMM device custom name: set (or, with an empty name, clear) the display name of one asset_rmm_links row.
 * POST link_id, display_name, csrf_token. Display only: nothing is sent to the device or the vendor RMM, and the hostname is untouched.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_display_name.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'error' => 'POST only.']);
    exit;
}
if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

enforceUserPermission('module_rmm', 2);

$link_id = intval($_POST['link_id'] ?? 0);
if ($link_id <= 0) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Missing link_id']);
    exit;
}

$clean = rivetRmmDisplayNameNormalize((string) ($_POST['display_name'] ?? ''));
if (!$clean['ok']) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => $clean['error']]);
    exit;
}

$link = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT arl.id, arl.asset_id, arl.hostname, arl.display_name, a.asset_client_id, a.asset_name FROM asset_rmm_links arl
     JOIN assets a ON a.asset_id = arl.asset_id
     WHERE arl.id = $link_id"
));
if (!$link) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'RMM device not found']);
    exit;
}

$client_id = intval($link['asset_client_id']);
$_GET['client_id'] = $client_id;
enforceClientAccess($client_id);

if (!rivetRmmDisplayNameSave($mysqli, $link_id, $clean['value'])) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not save the name.']);
    exit;
}

$old = trim((string) ($link['display_name'] ?? ''));
$host = (string) ($link['hostname'] ?? '');
$desc = $clean['value'] === null
    ? "$session_name cleared the custom name of RMM device \"$host\"" . ($old !== '' ? " (was \"" . $old . "\")" : '')
    : "$session_name set the custom name of RMM device \"$host\" to \"" . $clean['value'] . "\"" . ($old !== '' ? " (was \"" . $old . "\")" : '');
logAction('RMM', 'Device Custom Name', $desc, $client_id, intval($link['asset_id']));

echo json_encode([
    'success' => true,
    'display_name' => $clean['value'],
    'hostname' => (string) ($link['hostname'] ?? ''),
    'label' => rivetRmmDeviceLabel(['display_name' => $clean['value'], 'hostname' => $link['hostname']]),
]);
