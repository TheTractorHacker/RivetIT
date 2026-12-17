<?php

declare(strict_types=1);

namespace ITFlow\Core\Adapter\Endpoint;

use RivetCore\Contracts\AccessPolicyInterface;
use RivetCore\Database\DatabaseInterface;
use RivetCore\Rmm\Authz\RmmAbility;
use RivetCore\Security\SecurityAbility;

/**
 * Maps the rmm.* abilities onto RivetIT's role grants, with the SAME rules the old ITFlow\EndpointAgent\Authz applied (Administrator and
 * Technician behaviour does not change):
 *
 *   rmm.device.view                          module_rmm >= 1
 *   rmm.job.run_saved, rmm.job.reboot        view + module_rmm_scripts >= 2, and not a module-only login
 *   rmm.job.run_script                       view + module_rmm_scripts >= 3, and not a module-only login
 *   rmm.remote.launch                        view + module_rmm_remote_connect >= 1, and not a module-only login
 *   rmm.device.manage, rmm.token.manage, rmm.binary.publish, rmm.admin    role_is_admin
 *   rmm.job.approve (RMM Phase 2)            role_is_admin; plus a role with module_rmm_scripts >= 3 ONLY while the administrator has switched on
 *                                            "RMM scripts level 3 users may approve" (settings.config_rmm_approve_scripts_lvl3, off by default: the point
 *                                            of an approval is a second person, so it is not handed to everyone who may run scripts). Never a module-only login.
 *   rmm.alert.manage (RMM Phase 3)           role_is_admin, or module_rmm >= 2 (write) and not a module-only login: acknowledge/resolve alerts, maintenance windows
 *                                            of one department or device, a device's parent. A module-only login keeps view only.
 *
 *   rmm.remote.manage (RMM Phase 6)          role_is_admin; plus a role with module_rmm_scripts >= 3 AND module_rmm_remote_connect >= 1 ONLY while the administrator has switched on
 *                                            "RMM level 3 users with remote access may use the remote tools" (settings.config_rmm_remote_manage_lvl3, off by default):
 *                                            the service and process managers, downloading a file from a device and the Mesh terminal and files views. A stronger
 *                                            grant than rmm.remote.launch, so it is not handed to everyone who may open a desktop session. Never a module-only login.
 *                                            Sending a file TO a device and the remote-tools settings stay rmm.admin (administrators only, as always).
 *
 *   rmm.patch.view (RMM Phase 4)             like rmm.device.view: module_rmm >= 1 (a module-only login may read patch status, as it may read the device)
 *   rmm.patch.manage (RMM Phase 4)           like rmm.job.run_saved: view + module_rmm_scripts >= 2, and not a module-only login. Approve, decline, scan, dry run, approval rules,
 *                                            rings and patch policies (the last two also need access to every department; Core checks that).
 *   rmm.patch.install (RMM Phase 4)          a REAL installation: view + module_rmm_scripts >= 3, and not a module-only login. Stronger than rmm.job.reboot on purpose
 *                                            (it changes software on the machine); a level 2 script technician can approve and dry-run but not install.
 *                                            Administrators have all three (level 3 everywhere). Nothing existing changes: before RivetCore rc.20 these were unknown abilities.
 *
 *   rmm.change.view (rc.22)                  like rmm.job.run_saved: a change record can hold configuration text, so module_rmm_scripts >= 2 and never a module-only login
 *   rmm.change.manage (rc.22)                like rmm.alert.manage: module_rmm >= 2 and never a module-only login (presets, custom watches, rules)
 *   rmm.software.view (RMM Phase 5)          like rmm.device.view: module_rmm >= 1 (a module-only login may read the catalog, the deployment state and the report, as it may read the device)
 *   rmm.software.manage (RMM Phase 5)         like rmm.job.run_saved: view + module_rmm_scripts >= 2, and not a module-only login. Edit the catalog (packages and their immutable versions, fleet-wide,
 *                                             so Core also wants access to every department), ask a device what it has, run a DRY RUN. Changes nothing on a machine.
 *   rmm.software.deploy (RMM Phase 5)         changes machines, now or later: assignments, a REAL install or removal, and deciding a software approval: view + module_rmm_scripts >= 3, and never a
 *                                             module-only login. Stronger than rmm.job.reboot on purpose (same bar as rmm.patch.install); a level 2 script technician can edit the catalog and
 *                                             dry-run but not install. The allowed installer host list stays rmm.admin (administrators only). Lowering a package's two-person flag is rmm.admin too.
 *                                             Administrators have all three (level 3 everywhere). Nothing existing changes: before RivetCore rc.21 these were unknown abilities.
 *
 *   rmm.script.run_system (rc.80)            like rmm.job.run_saved: view + module_rmm_scripts >= 2. Asked only while exec_approval_enforcement is on; the legacy run abilities still gate the same actions.
 *   rmm.script.run_restricted (rc.80)        module_rmm_scripts >= 2 (a technician who runs saved scripts), never a module-only login. Administrators have it.
 *   rmm.script.run_current_user (rc.80)      module_rmm_scripts >= 3 (the context acts inside a user's session, so the same bar as an ad hoc script), never a module-only login.
 *   rmm.script.approve_final (rc.80)         role_is_admin, or a role with module_rmm_exec_final >= 1 (a separate grant an administrator hands to a named role without making it administrator).
 *   rmm.exec.suspend (rc.80)                 role_is_admin, or a role with module_rmm_exec_control >= 2 (the instance scope also needs rmm.admin; Core checks that).
 *   rmm.audit.read (rc.80)                   role_is_admin, or a role with module_rmm_exec_control >= 1 (auditors).
 *
 * An inactive account (disabled, archived, or not an agent user) is denied everything. The client scope (user_client_permissions) is the
 * tenancy adapter's job, not this policy's; an ability the policy does not know is denied.
 */
final class EndpointAccessPolicy implements AccessPolicyInterface
{
    /**
     * @var array<int,?array<string,mixed>> the user row each check needs, read once per request (an asset page asks about a dozen abilities). Per request only: a
     * disabled, archived or demoted account is refused by its next request, with no time window. Not cached at all under the CLI SAPI.
     */
    private static array $userRows = [];

    /** Forget every cached user row (the start of a request, or of a unit of work in a worker). */
    public static function resetRequestCache(): void
    {
        self::$userRows = [];
    }

    public function __construct(private DatabaseInterface $database)
    {
    }

    public function can(?int $userId, string $ability, ?string $subjectType = null, string|int|null $subjectId = null, array $context = []): bool
    {
        try {
            return $this->decide($userId, $ability);
        } catch (\Throwable) {
            return false;
        }
    }

    private function decide(?int $userId, string $ability): bool
    {
        if ($userId === null || $userId <= 0 || !in_array($ability, [...RmmAbility::all(), ...SecurityAbility::all()], true)) {
            return false;
        }
        // Cached per request under a web SAPI only; a CLI process (cron, workers, tests) can outlive many units of work, so it always reads.
        $cache = PHP_SAPI !== 'cli';
        if (!$cache || !array_key_exists($userId, self::$userRows)) {
            $row = $this->database->fetchOne('SELECT user_status, user_archived_at, user_type FROM users WHERE user_id = ?', [$userId]);
            if ($cache) {
                self::$userRows[$userId] = $row;
            }
        } else {
            $row = self::$userRows[$userId];
        }
        $u = $row;
        if ($u === null || (int) $u['user_status'] !== 1 || $u['user_archived_at'] !== null || (int) $u['user_type'] !== 1) {
            return false;
        }
        $p = itflow_user_access_profile($userId);
        if (RmmAbility::isAdministrative($ability) || $ability === SecurityAbility::WAZUH_MANAGER_EDIT) {
            return !empty($p['admin']);   // wazuh.manager.edit (the networks a Wazuh manager may live in): administrators only
        }
        if (!empty($p['admin']) && in_array($ability, SecurityAbility::all(), true)) {
            return true;   // Security module (rc.86): an administrator holds every ability; the client scope and the author-never-approves rule are Core's
        }
        if (!empty($p['admin']) && in_array($ability, [RmmAbility::SCRIPT_RUN_SYSTEM, RmmAbility::SCRIPT_RUN_RESTRICTED, RmmAbility::SCRIPT_RUN_CURRENT_USER, RmmAbility::SCRIPT_APPROVE_FINAL, RmmAbility::EXEC_SUSPEND, RmmAbility::AUDIT_READ], true)) {
            return true;   // execution contexts, final approval, suspension and the execution audit: administrators hold all six (rc.80)
        }
        if (($ability === RmmAbility::JOB_APPROVE || $ability === RmmAbility::REMOTE_MANAGE) && !empty($p['admin'])) {
            return true;   // an administrator approves and uses the remote tools without needing the module grant of the technician roles
        }
        if ($ability === RmmAbility::SCRIPT_APPROVE_FINAL || $ability === RmmAbility::EXEC_SUSPEND || $ability === RmmAbility::AUDIT_READ) {
            // Separate grants (modules), not tied to the technician's RMM levels: an approver or an auditor need not run anything. Approving and suspending are never
            // for a module-only login; reading the audit trail may be (Core still scopes it to the clients the user may see).
            if ($ability !== RmmAbility::AUDIT_READ && itflow_profile_is_limited($p)) {
                return false;
            }
            return match ($ability) {
                RmmAbility::SCRIPT_APPROVE_FINAL => itflow_profile_level($p, 'module_rmm_exec_final') >= 1,
                RmmAbility::EXEC_SUSPEND => itflow_profile_level($p, 'module_rmm_exec_control') >= 2,
                default => itflow_profile_level($p, 'module_rmm_exec_control') >= 1,
            };
        }
        if (itflow_profile_level($p, 'module_rmm') < 1) {
            return false;
        }
        if ($ability === RmmAbility::DEVICE_VIEW || $ability === RmmAbility::PATCH_VIEW || $ability === RmmAbility::SOFTWARE_VIEW || $ability === RmmAbility::HYPERVISOR_VIEW) {
            return true;
        }
        if (itflow_profile_is_limited($p)) {
            return false;   // module-only logins may view, but never run, reboot or open a remote session
        }

        return match ($ability) {
            RmmAbility::JOB_RUN_SCRIPT, RmmAbility::SCRIPT_RUN_CURRENT_USER => itflow_profile_level($p, 'module_rmm_scripts') >= 3,
            RmmAbility::SCRIPT_RUN_SYSTEM, RmmAbility::SCRIPT_RUN_RESTRICTED,
            RmmAbility::JOB_RUN_SAVED, RmmAbility::JOB_REBOOT, RmmAbility::PATCH_MANAGE, RmmAbility::SOFTWARE_MANAGE, RmmAbility::CHANGE_VIEW => itflow_profile_level($p, 'module_rmm_scripts') >= 2,
            RmmAbility::PATCH_INSTALL, RmmAbility::SOFTWARE_DEPLOY => itflow_profile_level($p, 'module_rmm_scripts') >= 3,
            RmmAbility::REMOTE_LAUNCH => itflow_profile_level($p, 'module_rmm_remote_connect') >= 1,
            RmmAbility::ALERT_MANAGE, RmmAbility::CHANGE_MANAGE, RmmAbility::HYPERVISOR_MANAGE => itflow_profile_level($p, 'module_rmm') >= 2,
            RmmAbility::REMOTE_MANAGE => itflow_profile_level($p, 'module_rmm_scripts') >= 3 && itflow_profile_level($p, 'module_rmm_remote_connect') >= 1 && $this->level3MayManageRemote(),
            SecurityAbility::VIEW => true,   // module_rmm >= 1 was checked above (like rmm.device.view)
            SecurityAbility::MANAGE => itflow_profile_level($p, 'module_rmm') >= 2,
            SecurityAbility::CONFIG_EDIT => itflow_profile_level($p, 'module_rmm_scripts') >= 2,
            SecurityAbility::CONFIG_APPROVE => itflow_profile_level($p, 'module_rmm_scripts') >= 3 && $this->level3MayApprove(),
            SecurityAbility::CONFIG_DEPLOY => itflow_profile_level($p, 'module_rmm_scripts') >= 3,
            RmmAbility::JOB_APPROVE => !empty($p['admin']) || (itflow_profile_level($p, 'module_rmm_scripts') >= 3 && $this->level3MayApprove()),
            default => false,
        };
    }

    /** The administrator's switch for the remote tools (Administration > Endpoint agent > Remote tools). A missing column (code newer than the schema) means off. */
    private function level3MayManageRemote(): bool
    {
        $r = $this->database->fetchOne('SELECT config_rmm_remote_manage_lvl3 AS v FROM settings WHERE company_id = 1');

        return $r !== null && (int) $r['v'] === 1;
    }

    /** The administrator's switch for level 3 script users (Administration > Endpoint agent > Approvals). A missing column (code newer than the schema) means off. */
    private function level3MayApprove(): bool
    {
        $r = $this->database->fetchOne('SELECT config_rmm_approve_scripts_lvl3 AS v FROM settings WHERE company_id = 1');

        return $r !== null && (int) $r['v'] === 1;
    }
}
