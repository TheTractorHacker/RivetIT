<?php
declare(strict_types=1);

/*
 * Department (client) access helpers for handlers that must answer with JSON or a message instead of the redirect that
 * enforceClientAccess() performs. Same rule as enforceClientAccess(): administrators and department 0 always; a user with no
 * user_client_permissions rows may reach every department; otherwise the row must exist.
 *
 * IT-DS-2: rmm_sync.php assign_client moved any department's asset into the caller's department.
 */

if (!function_exists('userMayAccessClient')) {
    function userMayAccessClient(\mysqli $mysqli, int $userId, bool $isAdmin, int $clientId): bool
    {
        if ($isAdmin || $clientId === 0) {
            return true;
        }
        if ($clientId < 0 || $userId <= 0) {
            return false;
        }
        $any = mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM user_client_permissions WHERE user_id = $userId LIMIT 1"));
        if (!$any) {
            return true;
        }

        return (bool) mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM user_client_permissions WHERE user_id = $userId AND client_id = $clientId LIMIT 1"));
    }

    /**
     * May this caller move an RMM asset into $targetClientId?
     *  - the asset must exist and be RMM-managed (a vendor link or a built-in agent device);
     *  - the caller must be able to reach the asset's CURRENT department (when it has one) and the target department;
     *  - taking over an asset that already belongs to a department needs RMM sync level 2 (an unassigned asset needs level 1).
     *
     * @return array{ok: bool, error: string, current: int}
     */
    function rmmAssignClientDecision(\mysqli $mysqli, int $userId, bool $isAdmin, int $syncLevel, int $assetId, int $targetClientId): array
    {
        $fail = static fn (string $e, int $cur = 0): array => ['ok' => false, 'error' => $e, 'current' => $cur];

        $stmt = mysqli_prepare($mysqli, 'SELECT asset_client_id FROM assets WHERE asset_id = ? AND asset_archived_at IS NULL');
        mysqli_stmt_bind_param($stmt, 'i', $assetId);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$row) {
            return $fail('Asset not found');
        }
        $current = (int) $row[0];

        $managed = mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM asset_rmm_links WHERE asset_id = $assetId LIMIT 1"));
        if (!$managed) {
            $managed = mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM endpoint_agent_devices WHERE asset_id = $assetId LIMIT 1"));
        }
        if (!$managed) {
            return $fail('That asset is not managed by RMM', $current);
        }
        if (!userMayAccessClient($mysqli, $userId, $isAdmin, $targetClientId)) {
            return $fail('No access to the target department', $current);
        }
        if ($current !== 0) {
            if (!userMayAccessClient($mysqli, $userId, $isAdmin, $current)) {
                return $fail('That asset belongs to a department you cannot access', $current);
            }
            if ($current !== $targetClientId && !$isAdmin && $syncLevel < 2) {
                return $fail('Moving an asset that already belongs to a department needs RMM sync level 2', $current);
            }
        }

        return ['ok' => true, 'error' => '', 'current' => $current];
    }

    /**
     * IT-DS-93: the contact archive / restore / delete / anonymise actions touch a linked login only when it is a plain department
     * (portal) login: user_type 2 and no agent role. Returns the user id to act on, or 0 (leave the user alone).
     */
    function contactPlainPortalLogin(\mysqli $mysqli, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $r = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_type, user_role_id FROM users WHERE user_id = $userId"));

        return (is_array($r) && (int) $r['user_type'] === 2 && (int) $r['user_role_id'] === 0) ? $userId : 0;
    }

    /**
     * IT-DS-93: may the contact form rewrite this linked login? Only a department login (user_type 2); one that also holds an agent role
     * (user_role_id > 0) only for an administrator.
     *
     * @param array{user_type?: mixed, user_role_id?: mixed}|null|false $linkedLogin
     */
    function contactLoginEditable($linkedLogin, bool $isAdmin): bool
    {
        if (!is_array($linkedLogin) || (int) ($linkedLogin['user_type'] ?? 0) !== 2) {
            return false;
        }

        return (int) ($linkedLogin['user_role_id'] ?? 0) === 0 || $isAdmin;
    }

    /** IT-DS-96: a KB category's parent must be the top level, a global category, or in the same department. */
    function kbCategoryParentOk(\mysqli $mysqli, int $parentId, int $clientId): bool
    {
        if ($parentId === 0) {
            return true;
        }
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT kb_category_client_id FROM kb_categories WHERE kb_category_id = $parentId"));
        if (!$row) {
            return false;
        }
        $parentClient = (int) $row[0];

        return $parentClient === 0 || $parentClient === $clientId;
    }

    /**
     * IT-RT2 (IT-TENANT-6): which category may an article be filed under? Returns the category id to store, or null to refuse.
     * A category is usable when it is global or in a department the caller may access. A restricted agent never sees a category of
     * another department in the picker, so a posted 0 on an edit keeps the article's current (hidden) category instead of wiping it,
     * and posting the current category back unchanged is allowed.
     */
    function kbArticleCategoryResolve(\mysqli $mysqli, int $userId, bool $isAdmin, int $posted, int $current = 0): ?int
    {
        $accessible = function (int $categoryId) use ($mysqli, $userId, $isAdmin): ?bool {
            $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT kb_category_client_id FROM kb_categories WHERE kb_category_id = $categoryId"));
            if (!$row) {
                return null;
            }

            return userMayAccessClient($mysqli, $userId, $isAdmin, (int) $row[0]);
        };
        if ($posted > 0) {
            $ok = $accessible($posted);
            if ($ok === null) {
                return null;
            }

            return ($ok || $posted === $current) ? $posted : null;
        }
        if ($current > 0 && $accessible($current) === false) {
            return $current;
        }

        return 0;
    }

    /** IT-DS-97: an administrator, or an agent with no department restriction rows (may reach every department). */
    function userIsDepartmentUnrestricted(\mysqli $mysqli, int $userId, bool $isAdmin): bool
    {
        if ($isAdmin) {
            return true;
        }
        if ($userId <= 0) {
            return false;
        }

        return !mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM user_client_permissions WHERE user_id = $userId LIMIT 1"));
    }

    /**
     * IT-DS-98: ids posted next to a record must belong to that record's department. $refs maps a label to
     * [table, id column, client column, ids, global (client 0) allowed]. Returns the label of the first reference that is not in
     * $clientId (or global where allowed), else null. Empty id lists and 0 are ignored. Table and column names are trusted literals.
     *
     * @param array<string, array{0:string,1:string,2:string,3:array<int|string>,4:bool}> $refs
     */
    function referencesOutsideClient(\mysqli $mysqli, int $clientId, array $refs): ?string
    {
        foreach ($refs as $label => [$table, $idCol, $clientCol, $ids, $allowGlobal]) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if (!$ids) {
                continue;
            }
            $in = implode(',', $ids);
            $allowed = $allowGlobal ? "($clientCol = $clientId OR $clientCol = 0)" : "$clientCol = $clientId";
            if ($table === 'locations') {
                // IT-DS-98 / IR1: same rule as contact.php (and the asset modals' dropdown): own, company-wide (0) or shared through department_sites
                $allowed = "($clientCol = $clientId OR $clientCol = 0 OR EXISTS (SELECT 1 FROM department_sites ds WHERE ds.location_id = locations.location_id AND ds.client_id = $clientId))";
            }
            $ok = (int) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM $table WHERE $idCol IN ($in) AND $allowed"))[0] ?? 0);
            if ($ok !== count($ids)) {
                return (string) $label;
            }
        }

        return null;
    }

    /** IR1: an id the target department cannot use becomes 0 (cleared); an id it can use is returned unchanged. */
    function assetMoveClearForeign(\mysqli $mysqli, int $clientId, string $table, string $idCol, string $clientCol, int $id, bool $allowGlobal): int
    {
        if ($id === 0) {
            return 0;
        }

        return referencesOutsideClient($mysqli, $clientId, ['x' => [$table, $idCol, $clientCol, [$id], $allowGlobal]]) === null ? $id : 0;
    }

    /** The references a service form can link, in the shape referencesOutsideClient() takes. */
    function serviceLinkRefs(array $post): array
    {
        $ids = static fn (string $k): array => array_map('intval', (array) ($post[$k] ?? []));

        return [
            'contact'     => ['contacts', 'contact_id', 'contact_client_id', $ids('contacts'), false],
            'vendor'      => ['vendors', 'vendor_id', 'vendor_client_id', $ids('vendors'), true],
            'document'    => ['documents', 'document_id', 'document_client_id', $ids('documents'), false],
            'asset'       => ['assets', 'asset_id', 'asset_client_id', $ids('assets'), false],
            'credential'  => ['credentials', 'credential_id', 'credential_client_id', $ids('credentials'), false],
            'domain'      => ['domains', 'domain_id', 'domain_client_id', $ids('domains'), false],
            'certificate' => ['certificates', 'certificate_id', 'certificate_client_id', $ids('certificates'), false],
        ];
    }

    /** IT-DS-101: a project may be linked to a ticket only when it is global (client 0) or in the ticket's department. 0 (clear the link) is fine. */
    function ticketProjectOutsideClient(\mysqli $mysqli, int $ticketClientId, int $projectId): bool
    {
        if ($projectId === 0) {
            return false;
        }
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT project_client_id FROM projects WHERE project_id = $projectId"));
        if (!$row) {
            return true;
        }
        $pc = (int) $row[0];

        return $pc !== 0 && $pc !== $ticketClientId;
    }
}

/*
 * IT-RT8: moving a ticket OUT of its current project. A ticket that sits in another project (it can be a global ticket linked into one department's project by the
 * pre-IT-RT6 handler) may be moved or unlinked only by someone who may reach that project's department; every handler that sets tickets.ticket_project_id calls
 * this. True = refuse. A ticket in no project, or being set to the project it already has, is never refused here.
 */
if (!function_exists('ticketMoveOutOfProjectBlocked')) {
    function ticketMoveOutOfProjectBlocked(\mysqli $mysqli, int $ticketId, int $targetProjectId): bool
    {
        global $session_user_id, $session_is_admin;
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT ticket_project_id FROM tickets WHERE ticket_id = $ticketId"));
        $current = (int) ($row[0] ?? 0);
        if ($current === 0 || $current === $targetProjectId) {
            return false;
        }
        $p = mysqli_fetch_row(mysqli_query($mysqli, "SELECT project_client_id FROM projects WHERE project_id = $current"));
        if (!$p) {
            return false;   // the project is gone: nothing to protect
        }

        return !userMayAccessClient($mysqli, (int) ($session_user_id ?? 0), (bool) ($session_is_admin ?? false), (int) $p[0]);
    }
}
