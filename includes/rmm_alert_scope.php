<?php
declare(strict_types=1);

/**
 * IT-RT3-RMM-ALERT-SCOPE: the department scope of rmm_alerts rows for a restricted agent. The alert's own client_id is NULL (or 0) when the
 * device has no department (EndpointBridge::openAlert), so "client_id IN (...)" alone hid every alert of a department-less device that the same
 * agent's device lists show since IT-RT2-RMM-GLOBAL-DEVICES. Rule: the alert's department is one of the agent's, OR the alert has no department
 * and belongs to a department-less (client 0) asset. A NULL-client alert with no asset stays administrators' only.
 *
 * @param string          $prefix    '' or a table alias with its dot, e.g. 'a.' (a trusted literal, never user input)
 * @param list<int>|null  $clientIds the agent's departments; null = unrestricted (no condition)
 */
function rivetRmmAlertScopeSql(string $prefix, ?array $clientIds): string
{
    if ($clientIds === null) {
        return '';
    }
    if (!preg_match('/^[a-z_]*\.?$/i', $prefix)) {
        return ' AND 1=0';
    }
    $none = "(({$prefix}client_id IS NULL OR {$prefix}client_id = 0) AND {$prefix}asset_id IN (SELECT asset_id FROM assets WHERE asset_client_id = 0))";
    $ids = array_values(array_filter(array_map('intval', $clientIds), static fn (int $i): bool => $i > 0));

    return $ids === [] ? " AND $none" : " AND ({$prefix}client_id IN (" . implode(',', $ids) . ") OR $none)";
}
