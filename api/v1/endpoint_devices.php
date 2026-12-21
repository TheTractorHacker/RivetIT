<?php
// Technician API for the built-in endpoint agent (user API token required; the legacy shared X-Api-Key is refused).
//   GET  /api/v1/endpoint_devices                      list devices in the caller's departments   (module_rmm >= 1)
//   GET  /api/v1/endpoint_devices/{id}                 device detail, checks, recent jobs
//   GET  /api/v1/endpoint_devices/{id}/jobs            job history (output only with module_rmm_scripts >= 2)
//   POST /api/v1/endpoint_devices/{id}/jobs            {type: powershell|reboot|collect, script|script_id, params, timeout_s, destructive, confirm}
//   POST /api/v1/endpoint_devices/{id}/jobs/{job}/cancel
//   POST /api/v1/endpoint_devices/{id}/remote          {force?} -> {url, session_id}              (module_rmm_remote_connect >= 1)
// Routing, authorization (role, then department, decided on every call) and the responses are RivetCore\Rmm\Http\TechnicianApi in rivet/rivet-core;
// this file authenticates the user token and hands the principal over.
defined('FROM_API') || require __DIR__ . '/includes/direct_call.php';
require_once __DIR__ . '/includes/api_permissions.php';
require_once __DIR__ . '/includes/api_mobile.php';
require_once $DOCUMENT_ROOT . '/vendor/autoload.php';
require_once $DOCUMENT_ROOT . '/includes/rmm_bootstrap.php';

mysqli_report(MYSQLI_REPORT_OFF);
api_mobile_require_user_token();
api_mobile_audit_context();

// IT-RMM-4 interim guard: a client-restricted technician may not create fleet-wide library scripts (Core 0215a7e not yet released).
if (rivetRmmScriptCreateBlocked($mysqli, intval($api_user_id), (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), array_slice($segments, 1))) {
    http_response_code(403);
    echo json_encode(['error' => 'Library scripts are fleet-wide: a client-restricted account cannot create them.', 'code' => 'forbidden']);
    exit;
}

// Configuration management has one permission rule on every route (the pages'): administrators and managers only, for reading and changing.
require_once $DOCUMENT_ROOT . '/includes/security_roles_guard.php';
if (!rivetSecApiConfigAllowed($mysqli, intval($api_user_id), (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), array_slice($segments, 1))) {
    http_response_code(403);
    echo json_encode(['error' => 'Configuration management needs an administrator or a manager.', 'code' => 'forbidden']);
    exit;
}

if (!rivetSecApiStatusAllowed(intval($api_user_id), (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), array_slice($segments, 1))) {
    http_response_code(403);
    echo json_encode(['error' => 'Checking a computer needs more than read-only remote management access.', 'code' => 'forbidden']);
    exit;
}

$ea_response = rivetRmmModule()->technicianApi()->handle(
    rivetRmmRequest('endpoint_devices', array_slice($segments, 1)),
    rivetRmmPrincipal(intval($api_user_id), (string) $session_name)
);
(new \RivetCore\Rmm\Http\SapiEmitter())->emit($ea_response);
exit;
