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
}
