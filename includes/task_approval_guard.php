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

if (!function_exists('taskApproverEligible')) {
    /**
     * IT-RT2: who may be named the specific approver of a task? An active agent (not a portal login or service account) with a role who
     * can open the task's department. Same predicate as the picker (get_internal_users) plus the department check approve_ticket_task makes.
     */
    function taskApproverEligible(\mysqli $mysqli, int $approverId, int $clientId): bool
    {
        if ($approverId <= 0) {
            return false;
        }
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT u.user_id, COALESCE(r.role_is_admin, 0) AS is_admin
            FROM users u LEFT JOIN user_roles r ON r.role_id = u.user_role_id
            WHERE u.user_id = $approverId AND u.user_type = 1 AND u.user_status = 1 AND u.user_archived_at IS NULL AND u.user_role_id > 0 LIMIT 1"));
        if (!$row) {
            return false;
        }

        return userMayAccessClient($mysqli, $approverId, (bool) $row['is_admin'], $clientId);
    }
}
