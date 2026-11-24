<?php
declare(strict_types=1);

/*
 * IT-DS-99: a task with a pending or declined approval is only hidden from the "Mark complete" link in agent/ticket.php; the
 * server paths that complete a task never looked at task_approvals. Every completion path must call taskApprovalBlocks() or use
 * TASK_APPROVAL_BLOCK_SQL.
 */

/** SQL fragment: true when the task row aliased/named `tasks` has a pending or declined approval. */
const TASK_APPROVAL_BLOCK_SQL = "EXISTS (SELECT 1 FROM task_approvals WHERE approval_task_id = tasks.task_id AND approval_status IN ('pending','declined'))";

if (!function_exists('taskApprovalBlocks')) {
    function taskApprovalBlocks(\mysqli $mysqli, int $taskId): bool
    {
        $stmt = mysqli_prepare($mysqli, "SELECT 1 FROM task_approvals WHERE approval_task_id = ? AND approval_status IN ('pending','declined') LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'i', $taskId);
        mysqli_stmt_execute($stmt);
        $blocked = (bool) mysqli_fetch_row(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        return $blocked;
    }
}

/**
 * IT-RT3-APPROVER-LEVEL: SQL predicate (users aliased u, user_roles aliased r) for "this agent can actually press Approve":
 * approve_ticket_task needs Tickets (module_support) level 2, or an administrator role. Accepting anyone else as the named approver
 * leaves the task blocked for good (they get 403, and the requester cannot delete the approval below level 3).
 */
const TASK_APPROVER_CAN_APPROVE_SQL = "(COALESCE(r.role_is_admin, 0) = 1 OR EXISTS (SELECT 1 FROM user_role_permissions urp JOIN modules m ON m.module_id = urp.module_id WHERE urp.user_role_id = u.user_role_id AND m.module_name = 'module_support' AND urp.user_role_permission_level >= 2))";

if (!function_exists('taskApproverEligible')) {
    /**
     * IT-RT2: who may be named the specific approver of a task? An active agent (not a portal login or service account) with a role who
     * can open the task's department and hold the approval level (IT-RT3). Same predicate as the picker (get_internal_users) plus the department check approve_ticket_task makes.
     */
    function taskApproverEligible(\mysqli $mysqli, int $approverId, int $clientId): bool
    {
        if ($approverId <= 0) {
            return false;
        }
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT u.user_id, COALESCE(r.role_is_admin, 0) AS is_admin
            FROM users u LEFT JOIN user_roles r ON r.role_id = u.user_role_id
            WHERE u.user_id = $approverId AND u.user_type = 1 AND u.user_status = 1 AND u.user_archived_at IS NULL AND u.user_role_id > 0 AND " . TASK_APPROVER_CAN_APPROVE_SQL . " LIMIT 1"));
        if (!$row) {
            return false;
        }
        // IT-RT5: an agent blocked by MFA enforcement is confined to /agent/user/* and can never open the ticket to approve: do not offer or accept them
        require_once __DIR__ . '/security_policy.php';
        if (secMfaEnforcementState($mysqli, $approverId)['blocked']) {
            return false;
        }

        return userMayAccessClient($mysqli, $approverId, (bool) $row['is_admin'], $clientId);
    }
}
