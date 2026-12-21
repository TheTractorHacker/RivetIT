<?php
/*
 * Who may post to Configuration management: an administrator, or a manager (Core's SecurityRoles: an RMM-scripts level 3 role while "level 3 may approve" is on).
 * Technicians never. agent/post/config_mgmt.php uses this; RivetCore still decides every action by its own abilities and department scope.
 */

require_once __DIR__ . '/event_bus.php';   // rivetCoreDb()

function rivetSecConfigAllowed(\mysqli $mysqli, int $userId): bool
{
    return in_array((new \ITFlow\Core\Adapter\Security\SecurityRoles(rivetCoreDb($mysqli)))->roleOf($userId, 0), ['super_admin', 'manager'], true);
}

/** The same rule for the REST API: everything under security_config, reads included, needs an administrator or a manager. @param list<string|int> $segments */
function rivetSecApiConfigAllowed(\mysqli $mysqli, int $userId, string $method, array $segments): bool
{
    if (strtolower(trim((string) ($segments[0] ?? ''))) !== 'security_config' || strtoupper($method) === 'OPTIONS') {
        return true;
    }

    return rivetSecConfigAllowed($mysqli, $userId);
}

/** Asking a computer for its ClamAV status is an action: read-only remote management may not, over the API as on the page. @param list<string|int> $segments */
function rivetSecApiStatusCheck(string $method, array $segments): bool
{
    return strtoupper($method) === 'POST' && count($segments) === 4 && strtolower((string) $segments[0]) === 'clamav' && strtolower((string) $segments[1]) === 'devices' && strtolower((string) $segments[3]) === 'status';
}

function rivetSecApiStatusAllowed(int $userId, string $method, array $segments): bool
{
    if (!rivetSecApiStatusCheck($method, $segments)) {
        return true;
    }
    require_once __DIR__ . '/module_access.php';
    $p = itflow_user_access_profile($userId);

    return !empty($p['admin']) || itflow_profile_level($p, 'module_rmm') >= 2;
}
