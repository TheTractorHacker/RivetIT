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
