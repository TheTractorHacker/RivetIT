<?php

declare(strict_types=1);

namespace ITFlow\Core\Adapter\Security;

use RivetCore\Database\DatabaseInterface;
use RivetCore\Security\SecurityRoleResolver;

/**
 * Which approval role a user holds (Core's ApprovalPolicy applies the rule: a super admin needs no second approval, a technician's change needs a
 * super admin or a manager, the author never approves their own). ITFlow has no manager role: the closest is the scripts-level-3 role, and it counts as
 * "manager" ONLY while the administrator has switched on "RMM scripts level 3 users may approve" (the same switch that decides config.approve in
 * EndpointAccessPolicy, so the two never disagree). Anything else is a technician, including every unknown or inactive account.
 *
 *   role_is_admin                          super_admin
 *   module_rmm_scripts >= 3 + the switch   manager
 *   everyone else                          technician
 */
final class SecurityRoles implements SecurityRoleResolver
{
    public function __construct(private DatabaseInterface $database)
    {
    }

    public function roleOf(int $userId, int $clientId): string
    {
        try {
            $u = $this->database->fetchOne(
                'SELECT u.user_status, u.user_archived_at, u.user_type, u.user_role_id, r.role_is_admin
                 FROM users u LEFT JOIN user_roles r ON r.role_id = u.user_role_id WHERE u.user_id = ?',
                [$userId]
            );
            if ($u === null || (int) $u['user_status'] !== 1 || $u['user_archived_at'] !== null || (int) $u['user_type'] !== 1) {
                return 'technician';
            }
            if ((int) ($u['role_is_admin'] ?? 0) === 1) {
                return 'super_admin';
            }
            $s = $this->database->fetchOne('SELECT config_rmm_approve_scripts_lvl3 AS v FROM settings WHERE company_id = 1');
            if ($s === null || (int) $s['v'] !== 1 || (int) $u['user_role_id'] <= 0) {
                return 'technician';
            }
            $p = $this->database->fetchOne(
                'SELECT p.user_role_permission_level AS lvl FROM user_role_permissions p JOIN modules m ON m.module_id = p.module_id
                 WHERE p.user_role_id = ? AND m.module_name = ?',
                [(int) $u['user_role_id'], 'module_rmm_scripts']
            );

            return $p !== null && (int) $p['lvl'] >= 3 ? 'manager' : 'technician';
        } catch (\Throwable) {
            return 'technician';
        }
    }
}
