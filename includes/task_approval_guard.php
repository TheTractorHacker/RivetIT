<?php
declare(strict_types=1);

/*
 * IT-DS-99: a task with a pending or declined approval is only hidden from the "Mark complete" link in agent/ticket.php; the
 * server paths that complete a task never looked at task_approvals. Every completion path must call taskApprovalBlocks() or use
 * TASK_APPROVAL_BLOCK_SQL.
 */

/** IT-RT18: approval_approved_by of a client approval that was WITHDRAWN when its ticket closed (status 'declined'; see approvalsWithdrawForClosedTickets). */
const APPROVAL_WITHDRAWN_MARKER = 'withdrawn: ticket closed';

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
 * "Pending" = approval_scope 'client' AND approval_status 'pending'. IT-RT17: closing a ticket WITHDRAWS its pending client approvals (approvalsWithdrawForClosedTickets: audited, the approval is kept as
 * 'declined' + APPROVAL_WITHDRAWN_MARKER (still blocks the task, IT-RT18) and its recipient rows are deleted, reopening does not resurrect them), so a closed ticket never freezes a department; until a closer has withdrawn them (a path that does not call the
 * helper) they still COUNT as pending, and approvalGatePending() withdraws them itself before it answers, so "close, re-address, reopen, answer" is not a way round the gate.
 *
 * approvalGateLockedFor(mysqli, scope, module = 'module_support'): true when the acting user's $module level is below 3 AND approvalGatePending(scope). The caller refuses (and
 * audits) when it returns true. $module is the permission that governs the handler (module_client for the contact handlers). Fails closed: a database error counts as pending.
 */
if (!function_exists('approvalsWithdrawForClosedTickets')) {
    /**
     * IT-RT17: WITHDRAW-ON-CLOSE. Withdraws (IT-RT18: marks 'declined', does NOT delete) every pending CLIENT approval, deletes its recipient rows, on a task of a CLOSED ticket (ticket_closed_at set) and writes one audit row per approval.
     * $scope is the approvalGatePending() scope (empty = every closed ticket). Called by every closer this lane owns (agent/post/ticket.php, ticketSyncClosingStatus) and, as the
     * backstop for the closers it does not own (API, portal, cron, automation, MCP, chat), by approvalGatePending(), by the answer rule (clientApprovalAnswerReason).
     * Never throws; returns the number of approvals withdrawn.
     */
    function approvalsWithdrawForClosedTickets(\mysqli $mysqli, array $scope = [], string $why = 'the ticket was closed'): int
    {
        try {
            $parts = [];
            if (($t = intval($scope['ticket'] ?? 0)) > 0) {
                $parts[] = "tasks.task_ticket_id = $t";
            }
            if (($c = intval($scope['client'] ?? 0)) > 0) {
                $parts[] = "tasks.task_ticket_id IN (SELECT ticket_id FROM tickets WHERE ticket_client_id = $c)";
            }
            $ids = array_values(array_filter(array_map('intval', (array) ($scope['tasks'] ?? []))));
            if ($ids) {
                $parts[] = 'tasks.task_id IN (' . implode(',', $ids) . ')';
            }
            if ($scope !== [] && !$parts) {
                return 0;   // a scope with only project keys: project-only tasks have no ticket to close
            }
            $res = mysqli_query($mysqli, "SELECT approval_id, tasks.task_id, tasks.task_ticket_id, tickets.ticket_client_id FROM task_approvals JOIN tasks ON tasks.task_id = approval_task_id JOIN tickets ON tickets.ticket_id = tasks.task_ticket_id
                WHERE approval_scope = 'client' AND approval_status = 'pending' AND tickets.ticket_closed_at IS NOT NULL" . ($parts ? ' AND (' . implode(' OR ', $parts) . ')' : '') . ' LIMIT 200');
            if (!$res) {
                return 0;
            }
            $rows = [];
            while ($r = mysqli_fetch_row($res)) {
                $rows[] = $r;
            }
            $n = 0;
            foreach ($rows as [$aid, $tid, $ticketId, $clientId]) {
                $aid = (int) $aid;
                // IT-RT18: the row is KEPT, marked 'declined' + the withdrawn marker (no migration: the status enum has no 'withdrawn'). 'declined' is terminal (not answerable) and is in
                // TASK_APPROVAL_BLOCK_SQL / taskApprovalBlocks(), so a level-2 technician who closed the ticket still cannot complete the gated task; only a level-3 user clears it
                // (delete the approval, or ask again: the ask drops the task's withdrawn rows). The old key is retired and the recipient rows (addresses, link keys) are deleted.
                mysqli_query($mysqli, "UPDATE task_approvals SET approval_status = 'declined', approval_approved_by = '" . APPROVAL_WITHDRAWN_MARKER . "', approval_url_key = '" . mysqli_real_escape_string($mysqli, bin2hex(random_bytes(16))) . "', approval_recipient_bound = 0 WHERE approval_id = $aid AND approval_status = 'pending' AND approval_scope = 'client'");
                if (mysqli_affected_rows($mysqli) < 1) {
                    continue;
                }
                try {
                    mysqli_query($mysqli, "DELETE FROM task_approval_recipients WHERE recipient_approval_id = $aid");
                } catch (\Throwable $e) { /* DB 2.6.239 not applied yet: no recipient rows */ }
                $n++;
                if (function_exists('logAction')) {
                    logAction('Task', 'Modify', "Client approval #$aid of task #" . (int) $tid . " withdrawn: ticket #" . (int) $ticketId . " is closed ($why); a closed ticket's sign-off is not answerable and reopening does not bring it back; the task stays blocked (declined) until a level-3 user deletes the approval or asks again", (int) $clientId, (int) $ticketId);
                }
            }

            return $n;
        } catch (\RivetCore\Database\TransactionLostException $lost) { throw $lost; } catch (\Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('approvalRecipientsPurge')) {
    /**
     * IT-RT17: delete the recipient rows (contact e-mail addresses and live link keys) whose approval no longer exists. Every path that deletes an approval (withdraw, delete, ask again,
     * task / ticket delete, department move) calls this so no row outlives its approval. Never throws (DB 2.6.239 may not be applied yet).
     */
    function approvalRecipientsPurge(\mysqli $mysqli): void
    {
        try {
            mysqli_query($mysqli, "DELETE r FROM task_approval_recipients r LEFT JOIN task_approvals a ON a.approval_id = r.recipient_approval_id WHERE a.approval_id IS NULL");
        } catch (\Throwable $e) { /* DB 2.6.239 not applied yet */ }
    }
}

if (!function_exists('approvalContactEditsLocked')) {
    /**
     * IT-RT17: who may change WHO is asked to sign off for a department, ALWAYS (not only while an approval is pending): a contact's e-mail address, its primary / technical / billing
     * role, adding a contact WITH such a role, and moving a flagged or portal-login contact between departments. Locked below level 3: the LOWER of module_client and module_support
     * governs (a user with Client 3 but Support 2 re-addressed and answered a gate himself). Level 2 keeps name / phone / title / notes / location and adding UNFLAGGED contacts. Pure
     * permission question; callers audit what they hold back.
     */
    function approvalContactEditsLocked(): bool
    {
        return min(lookupUserPermission('module_client'), lookupUserPermission('module_support')) < 3;
    }
}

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
        approvalsWithdrawForClosedTickets($mysqli, $scope, 'the sign-off gate was checked');   // IT-RT17: a closed ticket's approvals are withdrawn, not counted
        $res = mysqli_query($mysqli, "SELECT 1 FROM task_approvals JOIN tasks ON tasks.task_id = approval_task_id WHERE approval_scope = 'client' AND approval_status = 'pending' AND (" . implode(' OR ', $parts) . ") LIMIT 1");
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
        $GLOBALS['approval_gate_last_scope'] = $scope;   // IT-RT17: approvalGateDeny() names what blocks

        return approvalGatePending($mysqli, $scope);
    }
}

if (!function_exists('approvalGateBlockers')) {
    /**
     * IT-RT17: which pending client approvals hold a gate, for the refusal message ("ticket T-12 'subject', task 'Reboot'"): up to 3, no ids of other departments (the scope already is the
     * acting user's own). A short plain string, '' when none or on a database error.
     */
    function approvalGateBlockers(\mysqli $mysqli, array $scope): string
    {
        try {
            $parts = [];
            if (($t = intval($scope['ticket'] ?? 0)) > 0) { $parts[] = "tasks.task_ticket_id = $t"; }
            if (($p = intval($scope['project'] ?? 0)) > 0) { $parts[] = "(tasks.task_project_id = $p AND (tasks.task_ticket_id IS NULL OR tasks.task_ticket_id = 0))"; }
            if (($c = intval($scope['client'] ?? 0)) > 0) {
                $parts[] = "tasks.task_ticket_id IN (SELECT ticket_id FROM tickets WHERE ticket_client_id = $c)";
                $parts[] = "tasks.task_project_id IN (SELECT project_id FROM projects WHERE project_client_id = $c)";
            }
            $ids = array_values(array_filter(array_map('intval', (array) ($scope['tasks'] ?? []))));
            if ($ids) { $parts[] = 'tasks.task_id IN (' . implode(',', $ids) . ')'; }
            if (!$parts) { return ''; }
            $res = mysqli_query($mysqli, "SELECT tasks.task_name, tickets.ticket_prefix, tickets.ticket_number FROM task_approvals JOIN tasks ON tasks.task_id = approval_task_id LEFT JOIN tickets ON tickets.ticket_id = tasks.task_ticket_id
                WHERE approval_scope = 'client' AND approval_status = 'pending' AND (" . implode(' OR ', $parts) . ") ORDER BY approval_id LIMIT 3");
            $out = [];
            while ($res && ($r = mysqli_fetch_row($res))) {
                $out[] = ($r[1] !== null ? 'ticket ' . $r[1] . $r[2] . ', ' : '') . "task '" . mb_strimwidth((string) $r[0], 0, 40, '...', 'UTF-8') . "'";
            }

            return implode('; ', $out);
        } catch (\Throwable $e) {
            return '';
        }
    }
}

if (!function_exists('approvalContactFlagged')) {
    /** IT-RT17: is the contact flagged primary / technical / billing or does it have a portal login? (restoring such an archived contact brings the role and the login back: level 3). Fails closed. */
    function approvalContactFlagged(\mysqli $mysqli, int $contact_id): bool
    {
        try {
            $res = mysqli_query($mysqli, "SELECT contact_primary + contact_technical + contact_billing, contact_user_id FROM contacts WHERE contact_id = $contact_id");
            $c = $res ? mysqli_fetch_row($res) : null;

            return !$c || (int) $c[0] > 0 || (int) $c[1] > 0;
        } catch (\Throwable $e) {
            return true;
        }
    }
}

if (!function_exists('approvalContactInvolved')) {
    /**
     * IT-RT17: does this contact have anything to do with a client sign-off? True when it is flagged primary / technical / billing, has a portal login, is a RECORDED recipient of a
     * pending client approval, or is the contact of a ticket that has one. Archiving a contact that is none of these cannot change who may sign off, so it is not held by a pending
     * approval of the department (the department-wide freeze used to refuse the archive of a plain leaver). Fails closed: a database error counts as involved.
     */
    function approvalContactInvolved(\mysqli $mysqli, int $contact_id): bool
    {
        try {
            $res = mysqli_query($mysqli, "SELECT contact_primary, contact_technical, contact_billing, contact_user_id FROM contacts WHERE contact_id = $contact_id");
            $c = $res ? mysqli_fetch_row($res) : null;
            if (!$c) {
                return true;
            }
            if ((int) $c[0] || (int) $c[1] || (int) $c[2] || (int) $c[3] > 0) {
                return true;
            }
            $res = mysqli_query($mysqli, "SELECT 1 FROM tickets JOIN tasks ON tasks.task_ticket_id = tickets.ticket_id JOIN task_approvals ON approval_task_id = tasks.task_id AND approval_scope = 'client' AND approval_status = 'pending' WHERE tickets.ticket_contact_id = $contact_id LIMIT 1");
            if ($res === false || mysqli_fetch_row($res)) {
                return true;
            }
            try {
                $res = mysqli_query($mysqli, "SELECT 1 FROM task_approval_recipients JOIN task_approvals ON approval_id = recipient_approval_id AND approval_scope = 'client' AND approval_status = 'pending' WHERE recipient_contact_id = $contact_id LIMIT 1");
                if ($res === false || mysqli_fetch_row($res)) {
                    return true;
                }
            } catch (\Throwable $e) { /* DB 2.6.239 not applied yet: no recipient rows */ }

            return false;
        } catch (\Throwable $e) {
            return true;
        }
    }
}

if (!function_exists('approvalGateDeny')) {
    /**
     * IT-RT15: the common refusal of approvalGateLockedFor(): writes the audit row (always), flashes the reason and redirects. $what is a short RAW phrase ("change this ticket's
     * contact"); the flash and the log say that a client sign-off is pending and that a level-3 user must do it. Never returns.
     */
    function approvalGateDeny(string $what, int $client_id = 0, int $entity_id = 0, string $log_type = 'Ticket', bool $nothingPending = false, string $reason = ''): void
    {
        global $session_name, $mysqli;   // IT-RT20: $nothingPending (callers already pass it) was missing from the signature; $reason replaces the 'pending' wording (the unvetted-contact denial)
        $blockers = isset($GLOBALS['approval_gate_last_scope']) && $mysqli instanceof \mysqli ? approvalGateBlockers($mysqli, (array) $GLOBALS['approval_gate_last_scope']) : '';   // IT-RT17: which approval holds it
        // IT-RT18: $nothingPending = the always-on rule (a flagged or portal-login contact): the message must not claim an approval is pending
        $nothingPending = $nothingPending || $reason !== '';
        $because = $reason !== '' ? $reason : ($nothingPending ? 'it is a level-3 action for a contact with a role or a portal login' : 'a client sign-off approval is pending');
        logAction($log_type, 'Modify', ($session_name ?? '') . " tried to $what" . ($reason !== '' ? ' (' . $reason . ')' : ($nothingPending ? ' (a contact with a role or a portal login)' : ' while a client sign-off approval is pending')) . ", without the level-3 permission (refused)" . (!$nothingPending && $blockers !== '' ? " [pending: $blockers]" : ''), $client_id, $entity_id);
        flash_alert("You cannot $what: $because" . (!$nothingPending && $blockers !== '' ? " ($blockers)" : '') . "; ask a level-3 user to do this.", 'error');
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
    function approvalRotateKey(\mysqli $mysqli, int $approval_id, ?int $onlyContactId = null): void
    {
        mysqli_query($mysqli, "UPDATE task_approvals SET approval_url_key = '" . mysqli_real_escape_string($mysqli, randomString(32)) . "' WHERE approval_id = $approval_id");
        try {
            // IT-RT17: $onlyContactId = ONE person left (a contact moved to another department): only HIS e-mailed link is retired, the other recipients' links keep working
            mysqli_query($mysqli, "UPDATE task_approval_recipients SET recipient_key = NULL WHERE recipient_approval_id = $approval_id" . ($onlyContactId !== null ? ' AND recipient_contact_id = ' . $onlyContactId : ''));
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

if (!function_exists('agentSelfEmailChangeHeld')) {
    /**
     * IT-RT18: the sign-off identity rule (portalApprovalSelfSignoffReason) recognises an agent by his CURRENT users.user_email, and every agent could change his own address in the
     * profile with no level check (change it, answer a client's sign-off from a contact that carries the old address, change it back). An agent below Support level 3 (and not an
     * administrator role) therefore keeps his address: name / title / phone / signature still save, a changed address is held and audited; level 3 or an administrator changes it
     * (here or in the user admin). Pure question; the caller applies and audits it.
     */
    function agentSelfEmailChangeHeld(string $oldEmail, string $newEmail, int $supportLevel): bool
    {
        return $supportLevel < 3 && strcasecmp(trim($oldEmail), trim($newEmail)) !== 0;
    }
}

if (!function_exists('userSelfEmailChange')) {
    /**
     * IT-RT19: THE self-service e-mail rule, one function for every door that lets an agent change his OWN users.user_email (agent profile, PUT /api/v1/me; the user admin is
     * administrator-only and not a self-service door). Returns ['ok' => true] or ['ok' => false, 'code' => 'held'|'clash', 'message' => ...]. 'held': below Support level 3 the address
     * stays (agentSelfEmailChangeHeld). 'clash': the new address (plus-tag / quoted local part / case folded) equals an ACTIVE customer contact's address or a portal login's, at any level
     * (an agent who adopts a recipient's address would be refused every ask to that contact and every answer from it, which denies the sign-off). Staff-vs-staff clashes stay in
     * accountIdentifierClash(). The caller audits and answers (403 / flash); an unchanged address is always ok.
     * @return array{ok:bool,code?:string,message?:string}
     */
    function userSelfEmailChange(\mysqli $db, string $oldEmail, string $newEmail, int $supportLevel): array
    {
        if (strcasecmp(trim($oldEmail), trim($newEmail)) === 0) {
            return ['ok' => true];
        }
        if (agentSelfEmailChangeHeld($oldEmail, $newEmail, $supportLevel)) {
            return ['ok' => false, 'code' => 'held', 'message' => 'below full Support access an administrator or a level-3 user changes your e-mail address'];
        }
        $e = strtolower(trim($newEmail));
        $eq = ["LOWER({c}) = '" . $db->real_escape_string($e) . "'"];
        if (($v = approvalEmailVariants($e)) !== null) {
            $esc = static fn (string $x): string => $db->real_escape_string(addcslashes($x, '%_\\'));
            $eq[] = "LOWER({c}) = '" . $db->real_escape_string($v[0] . '@' . $v[1]) . "'";
            $eq[] = "LOWER({c}) = '" . $db->real_escape_string('"' . $v[0] . '"@' . $v[1]) . "'";
            $eq[] = "LOWER({c}) LIKE '" . $esc($v[0]) . "+%@" . $esc($v[1]) . "'";
        }
        $where = static fn (string $col): string => '(' . implode(' OR ', array_map(static fn (string $c): string => str_replace('{c}', $col, $c), $eq)) . (($g = approvalEmailGmailClause($db, $col, $e)) !== null ? ' OR ' . $g : '') . ')';
        $clash = false;
        try {
            $r1 = $db->query('SELECT 1 FROM contacts WHERE contact_archived_at IS NULL AND ' . $where('contact_email') . ' LIMIT 1');
            $r2 = $db->query('SELECT 1 FROM users WHERE user_type = 2 AND user_archived_at IS NULL AND ' . $where('user_email') . ' LIMIT 1');
            $clash = $r1 === false || $r2 === false || (bool) $r1->fetch_row() || (bool) $r2->fetch_row();   // fails closed
        } catch (\Throwable $x) {
            $clash = true;
        }
        if ($clash) {
            return ['ok' => false, 'code' => 'clash', 'message' => 'that address belongs to a customer contact or portal login'];
        }

        return ['ok' => true];
    }
}

if (!function_exists('approvalContactVetColumns')) {
    /**
     * IT-RT20 (DB 2.6.240): are the explicit vetting columns of contacts there? Positive answers are cached for the request; a missing column is asked again (a code-before-migration
     * deployment starts using them the moment the migration is applied). A failed lookup reads as "not there" (the log-based rule below, never a refusal of everything).
     */
    function approvalContactVetColumns(\mysqli $mysqli): bool
    {
        static $yes = false;
        if ($yes) {
            return true;
        }
        try {
            $res = mysqli_query($mysqli, "SHOW COLUMNS FROM contacts LIKE 'contact_vetted_hash'");
            $yes = $res !== false && (bool) mysqli_fetch_row($res);
        } catch (\Throwable $e) {
            return false;
        }

        return $yes;
    }
}

if (!function_exists('approvalContactEmailHash')) {
    /** IT-RT20: what a vet is bound to: sha256 of the lower-cased, trimmed address (64 hex characters). */
    function approvalContactEmailHash(string $email): string
    {
        return hash('sha256', strtolower(trim($email)));
    }
}

if (!function_exists('approvalContactVetStamp')) {
    /**
     * IT-RT20: record that a LEVEL-3 / administrator user saved this contact and saw its e-mail address. ONLY add_contact, edit_contact and the level-3 CSV import call this;
     * notes, tags, bulk edits, workflow, the mail-request converter, the e-mail parser, the portal and directory sync never do. A below-level-3 caller or an empty address clears the
     * vet. No-op before DB 2.6.240. Returns true when the contact is vetted afterwards. Never throws.
     */
    function approvalContactVetStamp(\mysqli $mysqli, int $contact_id, int $user_id, ?string $saved_sql_email = null): bool
    {
        try {
            if ($contact_id < 1 || !approvalContactVetColumns($mysqli)) {
                return false;
            }
            require_once __DIR__ . '/portal_approval_guard.php';
            // IT-RT21: $saved_sql_email is the (SQL-escaped) address the caller's own INSERT/UPDATE wrote: the vet is stamped only when the stored address still IS that address,
            // so an edit by someone else between the handler's UPDATE and this read can never be vetted by this save. null = read whatever is stored (old behaviour).
            $res = mysqli_query($mysqli, "SELECT contact_email FROM contacts WHERE contact_id = $contact_id");
            $row = $res ? mysqli_fetch_row($res) : null;
            // IT-RT21: compare in PHP (the caller's escaped string is NEVER interpolated into SQL): the stored address, escaped the same way, must equal what the caller wrote.
            // A mismatch means another save changed the address in between: do nothing at all (a clear here would wipe a different level-3 user's valid vet).
            if ($saved_sql_email !== null && (!$row || $mysqli->real_escape_string((string) $row[0]) !== $saved_sql_email)) {
                return false;
            }
            $email = $row ? trim((string) $row[0]) : '';
            if (!$row || $email === '' || $user_id < 1 || portalApprovalRequesterLevel($mysqli, $user_id) < 3) {
                mysqli_query($mysqli, "UPDATE contacts SET contact_vetted_by = NULL, contact_vetted_hash = NULL, contact_vetted_at = NULL WHERE contact_id = $contact_id AND contact_vetted_hash IS NOT NULL" . ($row && $email !== '' ? " AND contact_vetted_hash <> '" . approvalContactEmailHash($email) . "'" : ''));

                return false;
            }
            mysqli_query($mysqli, "UPDATE contacts SET contact_vetted_by = $user_id, contact_vetted_hash = '" . approvalContactEmailHash($email) . "', contact_vetted_at = NOW() WHERE contact_id = $contact_id");

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('approvalContactVetting')) {
    /**
     * IT-RT20 (DB 2.6.240): EXPLICIT vetting. Vetted = a level-3 / administrator user saved this contact (contacts.contact_vetted_*, approvalContactVetStamp) and the address the vet
     * recorded (sha256 of the lower-cased, trimmed e-mail) is the contact's CURRENT address. Only an e-mail change un-vets; names, phones, tags, notes, workflow steps, the nightly
     * log purge and a customer's own portal edit do not. Contacts the mail converter, the e-mail parser, the portal or a directory sync made are unvetted until a level-3 save. The vetter
     * must still be level 3 today. Before DB 2.6.240 the old rule applies: the newest Contact Create / Edit / Modify audit row exists and was written by a level-3 user. Fails closed.
     * @return array{vetted:bool,reason:string,by:string,at:string}
     */
    function approvalContactVetting(\mysqli $mysqli, int $contact_id): array
    {
        try {
            require_once __DIR__ . '/portal_approval_guard.php';
            if (approvalContactVetColumns($mysqli)) {
                $res = mysqli_query($mysqli, "SELECT c.contact_email, c.contact_vetted_by, c.contact_vetted_hash, c.contact_vetted_at, COALESCE(u.user_name, '') FROM contacts c LEFT JOIN users u ON u.user_id = c.contact_vetted_by WHERE c.contact_id = $contact_id");
                $row = $res ? mysqli_fetch_row($res) : null;
                if (!$row) {
                    return ['vetted' => false, 'reason' => 'the contact could not be read', 'by' => '', 'at' => ''];
                }
                if ((string) $row[2] === '' || (int) $row[1] < 1) {
                    return ['vetted' => false, 'reason' => 'no level-3 user has checked this contact\'s e-mail address', 'by' => '', 'at' => ''];
                }
                if (trim((string) $row[0]) === '' || !hash_equals((string) $row[2], approvalContactEmailHash((string) $row[0]))) {
                    return ['vetted' => false, 'reason' => 'the e-mail address changed after a level-3 user checked it', 'by' => (string) $row[4], 'at' => (string) $row[3]];
                }
                if (portalApprovalRequesterLevel($mysqli, (int) $row[1]) < 3) {
                    return ['vetted' => false, 'reason' => 'the user who checked the address is no longer level 3', 'by' => (string) $row[4], 'at' => (string) $row[3]];
                }

                return ['vetted' => true, 'reason' => '', 'by' => (string) $row[4], 'at' => (string) $row[3]];
            }
            // code before database (2.6.240 not applied yet): the inferred rule
            $res = mysqli_query($mysqli, "SELECT l.log_created_at, COALESCE(u.user_name, ''), l.log_user_id FROM logs l LEFT JOIN users u ON u.user_id = l.log_user_id WHERE l.log_type = 'Contact' AND l.log_action IN ('Create', 'Edit', 'Modify') AND l.log_entity_id = $contact_id ORDER BY l.log_id DESC LIMIT 1");
            $row = $res ? mysqli_fetch_row($res) : null;
            if (!$row) {
                return ['vetted' => false, 'reason' => 'no audit record of who created or changed this contact', 'by' => '', 'at' => ''];
            }
            if ((int) $row[2] < 1 || portalApprovalRequesterLevel($mysqli, (int) $row[2]) < 3) {
                return ['vetted' => false, 'reason' => 'last changed by a user below level 3', 'by' => (string) $row[1], 'at' => (string) $row[0]];
            }

            return ['vetted' => true, 'reason' => '', 'by' => (string) $row[1], 'at' => (string) $row[0]];
        } catch (\Throwable $e) {
            return ['vetted' => false, 'reason' => 'the vetting record could not be read', 'by' => '', 'at' => ''];
        }
    }
}

if (!function_exists('approvalTicketContactSetDenied')) {
    /**
     * IT-RT19: below Support level 3, pointing a ticket that has (or had) a client approval at a contact that is not vetted (approvalContactVetting) is a level-3 action: the 'any'
     * recipient IS the ticket contact. True = refuse. Level 3 / administrator, no contact, an unchanged contact, or a ticket with no client approval: false.
     */
    function approvalTicketContactSetDenied(\mysqli $mysqli, int $ticket_id, int $previous_contact_id, int $contact_id, int $supportLevel): bool
    {
        if ($supportLevel >= 3 || $contact_id < 1 || $contact_id === $previous_contact_id) {
            return false;
        }
        try {
            $res = mysqli_query($mysqli, "SELECT 1 FROM task_approvals JOIN tasks ON tasks.task_id = approval_task_id WHERE approval_scope = 'client' AND tasks.task_ticket_id = " . (int) $ticket_id . " LIMIT 1");
            if ($res !== false && !mysqli_fetch_row($res)) {
                return false;
            }
        } catch (\Throwable $e) { /* fail closed: treat as having an approval */ }

        return !approvalContactVetting($mysqli, $contact_id)['vetted'];
    }
}

if (!function_exists('approvalEmailGmailClause')) {
    /**
     * IT-RT20: Gmail ignores dots in the local part and googlemail.com is gmail.com. For such an address returns a SQL condition on $col matching every spelling of the same mailbox
     * (dots, +tag, googlemail.com); null for any other domain (hyphens and other providers' aliases are NOT folded: that would be a guess). $col is a trusted column name.
     */
    function approvalEmailGmailClause(\mysqli $db, string $col, string $email): ?string
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false || $at < 1 || !in_array(substr($email, $at + 1), ['gmail.com', 'googlemail.com'], true)) {
            return null;
        }
        $local = substr($email, 0, $at);
        if (strlen($local) > 2 && $local[0] === '"' && substr($local, -1) === '"') {
            $local = substr($local, 1, -1);   // IT-RT21: only a quote pair that wraps the WHOLE local part: "a.b"@gmail.com is the mailbox a.b
        }
        if (($p = strpos($local, '+')) !== false && $p > 0) {
            $local = substr($local, 0, $p);
        }
        $local = str_replace('.', '', $local);
        if ($local === '') {
            return null;
        }

        // the local part of the STORED address = everything before its LAST @, minus a quote pair that wraps all of it
        $l = "SUBSTRING(LOWER($col), 1, CHAR_LENGTH($col) - CHAR_LENGTH(SUBSTRING_INDEX($col, '@', -1)) - 1)";
        $unq = "IF(CHAR_LENGTH($l) > 2 AND LEFT($l, 1) = '\"' AND RIGHT($l, 1) = '\"', SUBSTRING($l, 2, CHAR_LENGTH($l) - 2), $l)";

        return "(LOWER($col) REGEXP '@(gmail|googlemail)\\\\.com\$' AND REPLACE(SUBSTRING_INDEX($unq, '+', 1), '.', '') = '" . $db->real_escape_string($local) . "')";
    }
}

if (!function_exists('approvalEmailVariants')) {
    /**
     * IT-RT18: the SQL-safe-to-LIKE pieces of an address for the agent identity match: [local-part without a +tag, domain]. 'tech+x@Corp.com' and 'tech@corp.com' reach the same mailbox
     * on every common provider, so both are the same agent. Returns null for something that is not local@domain.
     * @return array{0:string,1:string}|null
     */
    function approvalEmailVariants(string $email): ?array
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false || $at < 1 || $at === strlen($email) - 1) {
            return null;
        }
        $local = substr($email, 0, $at);
        if (strlen($local) > 2 && $local[0] === '"' && substr($local, -1) === '"') {   // IT-RT19: "tech_all"@x.test is the mailbox tech_all@x.test (a quoted local part)
            $local = stripslashes(substr($local, 1, -1));
        }
        $plus = strpos($local, '+');
        if ($plus !== false && $plus > 0) {
            $local = substr($local, 0, $plus);
        }

        return [$local, substr($email, $at + 1)];
    }
}
