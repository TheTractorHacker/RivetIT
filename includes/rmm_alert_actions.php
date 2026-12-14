<?php

declare(strict_types=1);

/*
 * IT-DS-105: the ONE place an RMM alert is acknowledged or resolved. agent/post/rmm_alert.php (web) and api/v1/alerts.php (mobile) both call
 * rivetRmmAlertApply(), so the API does exactly what the web does: the edition's row, the audit line, the RivetCore alert record (an acknowledged alert
 * stops escalating) and the best-effort vendor write-back. The caller has already checked the permission (module_rmm_alerts_ack) and the department.
 */

/**
 * Best-effort vendor write-back after a local ack/resolve. A vendor failure (no live integration, unsupported by the vendor, network/API error) is
 * logged and returned as a warning string; it never breaks the local action. Null when it worked or there was nothing to push.
 */
function rivetRmmAlertPushToVendor(\mysqli $mysqli, array $alert, string $vendorAction): ?string
{
    $alertId = (int) $alert['id'];
    $clientId = (int) ($alert['client_id'] ?? 0);
    $integrationId = (int) ($alert['integration_id'] ?? 0);
    $vendorAlertId = trim((string) ($alert['tactical_alert_id'] ?? ''));
    if (!$integrationId || $vendorAlertId === '') {
        return null; // nothing to push (e.g. a manually-created alert)
    }
    try {
        if (!function_exists('getRmmClient')) {
            require_once __DIR__ . '/rmm_client_factory.php';
        }
        $client = getRmmClient($integrationId);
        $method = $vendorAction === 'acknowledge' ? 'ackAlert' : 'resolveAlert';
        if (!method_exists($client, $method)) {
            throw new \RuntimeException('This RMM integration does not support ' . ($vendorAction === 'acknowledge' ? 'acknowledging' : 'resolving') . ' alerts via the API. Do it in the RMM console.');
        }
        $vendorAction === 'acknowledge' ? $client->ackAlert($vendorAlertId) : $client->resolveAlert($vendorAlertId);

        return null;
    } catch (\Throwable $e) {
        logAction('RMM', 'Vendor Write-back Failed', "Could not $vendorAction RMM alert ID $alertId at the vendor: " . $e->getMessage(), $clientId, (int) ($alert['asset_id'] ?? 0));

        return $e->getMessage();
    }
}

/**
 * RivetCore keeps its own record of an endpoint agent alert (state, events, the escalation clock). Bring it in line with the edition's row. Never throws
 * and never changes the answer; with the module or the `alerting` switch off nothing is built or asked.
 */
function rivetRmmAlertSyncCore(\mysqli $mysqli, array $alert, string $what, int $userId): void
{
    $alertId = (int) $alert['id'];
    try {
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        require_once __DIR__ . '/rmm_bootstrap.php';
        if (!rivetRmmFeatureOn('alerting', $mysqli)) {
            return;
        }
        $integrationId = (int) ($alert['integration_id'] ?? 0);
        $type = $integrationId ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT type FROM rmm_integrations WHERE id = $integrationId")) : null;
        if (!$type || ($type['type'] ?? '') !== 'rivetit_agent') {
            return;
        }
        $alerts = rivetRmmModule($mysqli)->alerts();
        $what === 'acknowledge' ? $alerts->acknowledge($alertId, $userId) : $alerts->resolveExternal($alertId, $userId);
    } catch (\Throwable $e) {
        logAction('RMM', 'Core Alert Sync Failed', "Could not $what alert ID $alertId in RivetCore: " . $e->getMessage(), (int) ($alert['client_id'] ?? 0), (int) ($alert['asset_id'] ?? 0));
    }
}

/**
 * Acknowledge or resolve an RMM alert row (the full rmm_alerts row). Returns the vendor warning (or null).
 *
 * @param 'acknowledge'|'resolve' $action
 * @param string $logSuffix appended to the audit line, e.g. ' (mobile)'
 */
function rivetRmmAlertApply(\mysqli $mysqli, array $alert, string $action, int $userId, string $userName, string $logSuffix = ''): ?string
{
    $alertId = (int) $alert['id'];
    $clientId = (int) ($alert['client_id'] ?? 0);
    if ($action === 'acknowledge') {
        $stmt = mysqli_prepare($mysqli, "UPDATE rmm_alerts SET status='acknowledged', acknowledged_by=?, acknowledged_at=NOW() WHERE id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $userId, $alertId);
    } else {
        $stmt = mysqli_prepare($mysqli, "UPDATE rmm_alerts SET status='resolved', resolved_at=NOW() WHERE id=?");
        mysqli_stmt_bind_param($stmt, 'i', $alertId);
    }
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    logAction('RMM', $action === 'acknowledge' ? 'Alert Acknowledged' : 'Alert Resolved', "$userName " . ($action === 'acknowledge' ? 'acknowledged' : 'resolved') . " RMM alert ID $alertId$logSuffix", $clientId, (int) ($alert['asset_id'] ?? 0));
    rivetRmmAlertSyncCore($mysqli, $alert, $action, $userId);

    return rivetRmmAlertPushToVendor($mysqli, $alert, $action);
}
