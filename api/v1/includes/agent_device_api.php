<?php
defined('FROM_API') || die();

/**
 * Bridge for the DEVICE-facing endpoints (agent_enroll, agent_checkin, agent_jobs, agent_update, agent_installer, agent_transfer, agent_logs, agent_changes).
 *
 * These are dispatched from api/v1/index.php ABOVE the Bearer/legacy-key parsing and above its pre-auth request-body read: a device
 * credential is not an api_tokens row, and that early body read has no size ceiling. The handlers themselves live in rivet/rivet-core
 * (RivetCore\Rmm\Http\DeviceApi, wire protocol: docs/rmm/PROTOCOL.md there); this file only builds the request from the superglobals,
 * supplies RivetIT's rate limiter, and emits the response. TLS and proxy trust are decided here (rivetRmmRequest()).
 *
 * Errors are {"error": "...", "code": "..."}; 401 codes are invalid_token, revoked and expired. The URL space, request and response formats
 * are frozen: agents in the field depend on them.
 */

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/includes/rmm_bootstrap.php';
require_once dirname(__DIR__, 3) . '/includes/rmm_longpoll_guard.php';

function ea_dispatch(string $endpoint): void
{
    global $session_user_id, $session_ip, $session_user_agent;
    // Audit entries made on behalf of a device have no session user.
    $session_user_id = 0;
    $session_ip = getIP();
    $session_user_agent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);
    mysqli_report(MYSQLI_REPORT_OFF);

    // IT-RMM-7: one concurrent long poll per device credential.
    rivetRmmLongPollGate($endpoint, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));

    try {
        // Compatibility answer: a disabled service still answers 403 forbidden here, as it always did (agents in the field). The 503 module_disabled
        // answer comes from the pre-bootstrap gate (api/v1/rmm_gate.php) once the state file says the module is off.
        $api = rivetRmmModule()->deviceApi(static fn (string $bucket, int $limit, int $window): bool => api_rate_limit($bucket, $limit, $window), true, null, null, \RivetCore\Rmm\Http\DeviceApi::DISABLED_COMPAT);
        $response = $api->handle(rivetRmmRequest($endpoint));
    } catch (\Throwable $e) {
        error_log('endpoint agent: ' . get_class($e) . ': ' . $e->getMessage());
        $response = \RivetCore\Rmm\Http\RmmResponse::json(500, ['error' => 'Internal error.', 'code' => 'internal']);
    }
    (new \RivetCore\Rmm\Http\SapiEmitter())->emit($response);
    exit;
}

/**
 * The hosted-installer download, `GET /api/v1/agent_software/{job_id}/{secret}` (RivetCore 1.0.0-rc.26, migration 0033): not part of the frozen device protocol,
 * a separate RmmModule API (hostedFileApi, not deviceApi) because the credential is the path secret, not a bearer token. Same no-session, no-rate-limit-sharing
 * treatment as ea_dispatch(); every refusal is the module's own 404 (RivetCore\Rmm\Http\HostedFileApi::handle()).
 *
 * @param list<string> $pathSegments [job_id, secret]
 */
function ea_dispatch_hosted(array $pathSegments): void
{
    global $session_user_id, $session_ip, $session_user_agent;
    $session_user_id = 0;
    $session_ip = getIP();
    $session_user_agent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);
    mysqli_report(MYSQLI_REPORT_OFF);

    try {
        $api = rivetRmmModule()->hostedFileApi(static fn (string $bucket, int $limit, int $window): bool => api_rate_limit($bucket, $limit, $window));
        $response = $api->handle(rivetRmmRequest('agent_software', $pathSegments));
    } catch (\Throwable $e) {
        error_log('endpoint agent (hosted file): ' . get_class($e) . ': ' . $e->getMessage());
        $response = \RivetCore\Rmm\Http\RmmResponse::json(500, ['error' => 'Internal error.', 'code' => 'internal']);
    }
    (new \RivetCore\Rmm\Http\SapiEmitter())->emit($response);
    exit;
}
