<?php
if (defined('FROM_POST_HANDLER')) return;
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';

header('Content-Type: application/json');

if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

enforceUserPermission('module_rmm_alerts');

$action   = sanitizeInput($_POST['action'] ?? '');
$alert_id = intval($_POST['alert_id'] ?? 0);

if (!$alert_id) {
    echo json_encode(['success' => false, 'error' => 'Missing alert_id']);
    exit;
}

$alert = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM rmm_alerts WHERE id=$alert_id"));
if (!$alert) {
    echo json_encode(['success' => false, 'error' => 'Alert not found']);
    exit;
}

$client_id = intval($alert['client_id']);
if ($client_id) { enforceClientAccess($client_id); }

require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_alert_actions.php';

// IT-DS-105: acknowledge/resolve live in rivetRmmAlertApply() (local row, log, RivetCore sync, vendor write-back), shared with api/v1/alerts.php
if ($action === 'acknowledge' || $action === 'resolve') {
    enforceUserPermission('module_rmm_alerts_ack');
    $vendor_warning = rivetRmmAlertApply($mysqli, $alert, $action, intval($session_user_id), (string) $session_name, '');
    $resp = ['success' => true];
    if ($vendor_warning) { $resp['vendor_warning'] = $vendor_warning; }
    echo json_encode($resp);
    exit;
}

if ($action === 'create_ticket') {
    enforceUserPermission('module_support', 2);
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_functions.php';

    $result = createTicketFromRmmAlert($mysqli, $alert, $session_user_id, 'RMM Alert');

    echo json_encode([
        'success'  => true,
        'existing' => $result['existing'],
        'ticket_id'=> $result['ticket_id'],
        'redirect' => $result['redirect'],
    ]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown action']);
