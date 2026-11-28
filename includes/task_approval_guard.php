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

/*
 * IT-RT15: THE ONE SIGN-OFF RULE. Round 14 closed the doors to a client sign-off gate one at a time (contact named, department move, portal login, ask again, ...) and every
 * round found the next one. They are replaced by ONE rule, answered from the database and called from every handler that can change who may answer, or who is mailed:
 *
 *   while a pending CLIENT approval exists in the scope a handler touches, a user below level 3 (module_support for ticket / task / project handlers, module_client for contact
 *   handlers) may not change the ticket's contact or department, move a contact or a project, edit the e-mail / role flags / portal login of a contact of that department,
 *   archive such a contact, or ask a NEW client approval. Level 3 (and administrators: lookupUserPermission() is 3 for them) is unaffected.
 *
 * approvalGatePending(mysqli, scope): the pure DB question, no permission involved. $scope keys (any combination, OR-ed; absent / 0 = not asked):
 *   'ticket'  => ticket id      any task of that ticket
 *   'project' => project id     any project-only task of that project (a task with no ticket)
 *   'client'  => client id      any task of any ticket of that department, and any task of any project of that department (the department-wide question)
 *   'tasks'   => list<int>      these task ids
 * "Pending" = approval_scope 'client' AND approval_status 'pending' on a task whose ticket is not closed (an answered approval, or one left on a closed ticket, no longer gates anything).
 *
 * approvalGateLockedFor(mysqli, scope, module = 'module_support'): true when the acting user's $module level is below 3 AND approvalGatePending(scope). The caller refuses (and
 * audits) when it returns true. $module is the permission that governs the handler (module_client for the contact handlers). Fails closed: a database error counts as pending.
 */
if (!function_exists('approvalGatePending')) {
    function approvalGatePending(\mysqli $mysqli, array $scope): bool
    {
        $parts = [];
        if (($t = intval($scope['ticket'] ?? 0)) > 0) {
            $parts[] = "tasks.task_ticket_id = $t";
        }
        if (($p = intval($scope['project'] ?? 0)) > 0) {
            $parts[] = "(tasks.task_project_id = $p AND (tasks.task_ticket_id IS NULL OR tasks.task_ticket_id = 0))";
        }
        if (($c = intval($scope['client'] ?? 0)) > 0) {
            $parts[] = "tasks.task_ticket_id IN (SELECT ticket_id FROM tickets WHERE ticket_client_id = $c)";
            $parts[] = "tasks.task_project_id IN (SELECT project_id FROM projects WHERE project_client_id = $c)";
        }
        $ids = array_values(array_filter(array_map('intval', (array) ($scope['tasks'] ?? []))));
        if ($ids) {
            $parts[] = 'tasks.task_id IN (' . implode(',', $ids) . ')';
        }
        if (!$parts) {
            return false;
        }
        $res = mysqli_query($mysqli, "SELECT 1 FROM task_approvals JOIN tasks ON tasks.task_id = approval_task_id WHERE approval_scope = 'client' AND approval_status = 'pending' AND (" . implode(' OR ', $parts) . ") AND NOT EXISTS (SELECT 1 FROM tickets ctk WHERE ctk.ticket_id = tasks.task_ticket_id AND ctk.ticket_closed_at IS NOT NULL) LIMIT 1");   // IT-RT16: an approval left on a CLOSED ticket no longer freezes the department's contacts for level 2
        if ($res === false) {
            return true;
        }

        return (bool) mysqli_fetch_row($res);
    }
}

if (!function_exists('approvalGateLockedFor')) {
    function approvalGateLockedFor(\mysqli $mysqli, array $scope, string $module = 'module_support'): bool
    {
        // IT-RT16: the contact handlers (module_client) decide who is mailed and who can sign in to answer, which is a Support matter as much as a Client one: a user with module_client 3
        // and module_support 2 re-addressed and answered a pending approval himself. For module_client the LOWER of the two levels governs.
        $level = lookupUserPermission($module);
        if ($module === 'module_client') {
            $level = min($level, lookupUserPermission('module_support'));
        }
        if ($level >= 3) {
            return false;
        }

        return approvalGatePending($mysqli, $scope);
    }
}

if (!function_exists('approvalGateDeny')) {
    /**
     * IT-RT15: the common refusal of approvalGateLockedFor(): writes the audit row (always), flashes the reason and redirects. $what is a short RAW phrase ("change this ticket's
     * contact"); the flash and the log say that a client sign-off is pending and that a level-3 user must do it. Never returns.
     */
    function approvalGateDeny(string $what, int $client_id = 0, int $entity_id = 0, string $log_type = 'Ticket'): void
    {
        global $session_name;
        logAction($log_type, 'Modify', ($session_name ?? '') . " tried to $what while a client sign-off approval is pending, without the level-3 permission (refused)", $client_id, $entity_id);
        flash_alert("You cannot $what while a client sign-off approval is pending; ask a level-3 user to do this.", 'error');
        redirect();
    }
}

if (!function_exists('taskNameLockedByClientApproval')) {
    /**
     * IT-RT16: a client approval is an answer to THIS wording of the task. True when the task has ANY client-scope approval (pending, approved or declined). A pure database
     * question (no permission involved): the caller applies it to users below level 3 (agent: lookupUserPermission('module_support') < 3; API token: its own level). Used by
     * edit_ticket_task, edit_project_task and PATCH /api/v1/tasks/{id}. Fails closed: a database error counts as locked.
     */
    function taskNameLockedByClientApproval(\mysqli $mysqli, int $task_id): bool
    {
        try {
            $stmt = $mysqli->prepare("SELECT 1 FROM task_approvals WHERE approval_task_id = ? AND approval_scope = 'client' LIMIT 1");
            if (!$stmt) {
                return true;
            }
            $stmt->bind_param('i', $task_id);
            if (!$stmt->execute()) {
                $stmt->close();
                return true;
            }
            $locked = (bool) $stmt->get_result()->fetch_row();
            $stmt->close();

            return $locked;
        } catch (\Throwable $e) {
            return true;
        }
    }
}

if (!function_exists('approvalRotateKey')) {
    /**
     * IT-RT16: replace the shared key of a client approval AND retire the per-recipient e-mailed links (task_approval_recipients.recipient_key). A department or contact change
     * used to re-key only approval_url_key; the recorded recipient links would have kept working. The recipient rows themselves stay (the portal answer is bound to them).
     */
    function approvalRotateKey(\mysqli $mysqli, int $approval_id): void
    {
        mysqli_query($mysqli, "UPDATE task_approvals SET approval_url_key = '" . mysqli_real_escape_string($mysqli, randomString(32)) . "' WHERE approval_id = $approval_id");
        try {
            mysqli_query($mysqli, "UPDATE task_approval_recipients SET recipient_key = NULL WHERE recipient_approval_id = $approval_id");
        } catch (\Throwable $e) { /* DB 2.6.239 not applied yet: there are no recipient links */ }
    }
}

if (!function_exists('taskRenameRequested')) {
    /**
     * IT-RT16: is the posted name a RENAME of the stored one? Both sides go through the normalisation the save applies (strip_tags + trim, no SQL escaping), so a task named by
     * another path (an API call, an import: tags, edge spaces) does not look renamed when a form re-posts it unchanged, and the quote / backslash escaping of sanitizeInput()
     * is not part of the comparison.
     */
    function taskRenameRequested(string $storedRaw, string $postedRaw): bool
    {
        return trim(strip_tags($storedRaw)) !== trim(strip_tags($postedRaw));
    }
}

if (!function_exists('taskRenameDeny')) {
    /** IT-RT16: audit row + flash + redirect for a refused rename (below level 3, task with a client approval). Never returns. */
    function taskRenameDeny(string $storedRaw, int $client_id, int $task_id): void
    {
        global $session_name;
        logAction("Task", "Modify", ($session_name ?? '') . " tried to rename task " . $storedRaw . " that has a client approval, without the level-3 permission (refused)", $client_id, $task_id);
        flash_alert("This task has a client approval, which was given for its current wording. Only a level-3 user can rename it.", 'error');
        redirect();
    }
}
