<?php
require_once __DIR__ . '/task_approval_guard.php';   // IT-RT17: approvalsWithdrawForClosedTickets()
/*
 * IT-RT15: approve-time self-sign-off rule for CLIENT approvals answered in the department portal.
 *
 * An approval row carries who REQUESTED it (approval_created_by, an agent user id) but not who it was meant for (no migration here), so the portal cannot check "is this contact a
 * recipient". What it can check is identity: the person who answers must not be the agent who asked for the sign-off, nor ANY agent who may not do the sign-off themselves.
 * Refused when the portal contact's e-mail, or the e-mail / user id of the portal login (users row, type 2) it signs in with, belongs to an agent account (users row, type 1,
 * not archived) and
 *   - that agent is the one who requested the approval (approval_created_by), or
 *   - the requester holds module_support below level 3 (a level-2 technician could otherwise make himself a primary/technical contact, or name his own address, and answer
 *     his own gate), or the requester's role cannot be determined.
 * A requester with module_support level 3 (or an administrator role) may legitimately route a sign-off to a colleague who is also a department contact.
 *
 * @return string '' when the answer may stand, otherwise a short reason (audit text)
 */
function portalApprovalSelfSignoffReason(\mysqli $db, string $contactEmail, int $loginUserId, int $requestedBy): string
{
    try {
        $emails = [];
        $contactEmail = strtolower(trim($contactEmail));
        if ($contactEmail !== '') {
            $emails[] = $contactEmail;
        }
        if ($loginUserId > 0) {
            $q = $db->prepare('SELECT user_email FROM users WHERE user_id = ? LIMIT 1');
            $q->bind_param('i', $loginUserId);
            $q->execute();
            $row = $q->get_result()->fetch_row();
            $q->close();
            if ($row && trim((string) $row[0]) !== '') {
                $emails[] = strtolower(trim((string) $row[0]));
            }
        }
        $ids = [];
        $clauses = [];
        if ($emails !== []) {
            $emails = array_values(array_unique($emails));
            foreach ($emails as $e) {
                $clauses[] = "LOWER(user_email) = '" . $db->real_escape_string($e) . "'";
                // IT-RT18: plus-addressing: tech+x@corp.com is tech@corp.com's mailbox. Match the agent's own address with or without a +tag (LIKE metacharacters escaped)
                if (($v = approvalEmailVariants($e)) !== null) {
                    $esc = static fn (string $x): string => $db->real_escape_string(addcslashes($x, '%_\\'));
                    $clauses[] = "(LOWER(user_email) = '" . $db->real_escape_string($v[0] . '@' . $v[1]) . "' OR LOWER(user_email) LIKE '" . $esc($v[0]) . "+%@" . $esc($v[1]) . "')";
                }
                if (($g = approvalEmailGmailClause($db, 'user_email', $e)) !== null) {
                    $clauses[] = $g;   // IT-RT20: Gmail dots and googlemail.com
                }
            }
        }
        if ($loginUserId > 0) {
            $clauses[] = 'user_id = ' . $loginUserId;   // the portal login row itself being an agent row would be a mis-set contact_user_id
        }
        if ($clauses === []) {
            return '';
        }
        $res = $db->query('SELECT user_id, user_role_id FROM users WHERE user_type = 1 AND user_archived_at IS NULL AND (' . implode(' OR ', $clauses) . ')');
        if ($res === false) {
            return 'the identity check could not be completed';   // IT-RT16: a failed query is not "no agent" (fail closed; reachable with mysqli exceptions off)
        }
        $agents = [];
        while ($r = $res->fetch_assoc()) {
            $agents[(int) $r['user_id']] = (int) $r['user_role_id'];
        }
        if ($agents === []) {
            return '';
        }
        if (isset($agents[$requestedBy])) {
            return 'the account answering is the agent who requested the approval';
        }
        // the requester's own level (module_support): below 3, or unknown, an agent identity may not answer
        $level = portalApprovalRequesterLevel($db, $requestedBy);
        if ($level < 3) {
            return 'the account answering is an agent account and the approval was requested by a technician below full Support access';
        }
        // IT-RT17: whoever asked, an ACTIVE agent account below full Support access (level 3 / administrator) never answers a client's sign-off: a level-2 technician who staged his
        // own address on a department contact before a routine level-3 ask would otherwise approve his own work. The portal and the guest link both run this rule.
        foreach (array_keys($agents) as $agentId) {
            if (portalApprovalRequesterLevel($db, (int) $agentId) < 3) {
                return 'the account answering is an agent account below full Support access';
            }
        }

        return '';
    } catch (\Throwable $e) {
        return 'the identity check could not be completed';   // fail closed: the approval stays pending
    }
}

/**
 * IT-RT16: the Support level (0-3) of the agent who asked an approval; 3 for an administrator role, 0 when the user is unknown. Throws on a database error (callers fail closed).
 */
function portalApprovalRequesterLevel(\mysqli $db, int $requestedBy): int
{
    if ($requestedBy <= 0) {
        return 0;
    }
    $q = $db->prepare("SELECT COALESCE(MAX(CASE WHEN r.role_is_admin = 1 THEN 3 ELSE 0 END), 0), COALESCE(MAX(p.user_role_permission_level), 0)
        FROM users u LEFT JOIN user_roles r ON r.role_id = u.user_role_id
        LEFT JOIN modules m ON m.module_name = 'module_support'
        LEFT JOIN user_role_permissions p ON p.user_role_id = u.user_role_id AND p.module_id = m.module_id
        WHERE u.user_id = ?");
    $q->bind_param('i', $requestedBy);
    $q->execute();
    $lr = $q->get_result()->fetch_row();
    $q->close();

    return $lr ? max((int) $lr[0], (int) $lr[1]) : 0;
}

/**
 * IT-RT17 (DB 2.6.239): are the recipient table and the bound column there? Not cached: it is asked once per answer click, and a code-before-migration deployment (Update App runs
 * before Update Database) must start binding the moment the migration is applied. A failed lookup reads as "not there" (the strictest pre-2.6.239 rule applies, never a refusal of
 * every answer).
 */
function approvalBindingSchemaAvailable(\mysqli $db): bool
{
    // IT-RT18: "the column / table is not there" (a count of 0) is the pre-migration answer; a FAILED lookup is not: it throws, so the answer rule refuses (fail closed) and the guest key
    // condition matches nothing, instead of reading a migrated install as unbound for that one request
    $a = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_approvals' AND COLUMN_NAME = 'approval_recipient_bound'");
    $b = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_approval_recipients'");
    if (!$a || !$b) {
        throw new \RuntimeException('the schema lookup failed');
    }

    return (int) $a->fetch_row()[0] === 1 && (int) $b->fetch_row()[0] === 1;
}

/**
 * IT-RT16: THE answer rule for a CLIENT approval, used by the portal (client/post.php) and the e-mailed guest link (guest/guest_post.php) so they cannot drift apart.
 * $approval is the task_approvals row (with the approval_recipient_bound column when DB 2.6.239 is applied).
 *
 * A BOUND approval (asked after 2.6.239: its recipients were recorded in task_approval_recipients) is answered only by one of its recipients:
 *   portal: the signed-in contact ($contactId) is a recorded recipient;   guest: $recipientKey is the key of that recipient's own e-mailed link (the shared approval_url_key
 *   is NOT accepted, it is shown to portal contacts);
 *   and the recipient contact still exists, is not archived, still sits in the task's department and has the SAME e-mail and primary / technical / billing flags as at the ask
 *   (an e-mail or role change after the ask re-addresses the sign-off: refused, the approval stays pending, an agent asks again);
 *   and the person is not the agent who asked (portalApprovalSelfSignoffReason).
 * An UNBOUND approval (asked before the update) keeps the strictest pre-2.6.239 rule: the portal runs portalApprovalSelfSignoffReason(); the guest link, which has no identity,
 * answers only an approval requested by a level-3 user.
 * Fails closed: any database error is a refusal.
 *
 * @param array{contact_id?:int,contact_email?:string,login_user_id?:int,client_id?:int,recipient_key?:string} $who   client_id (portal): the session's department, required to be the task's
 * @return string '' when the answer may stand, otherwise a short reason (audit text)
 */
function clientApprovalAnswerReason(\mysqli $db, array $approval, string $channel, array $who): string
{
    try {
        $approvalId = (int) ($approval['approval_id'] ?? 0);
        $requestedBy = (int) ($approval['approval_created_by'] ?? 0);
        if ($approvalId <= 0) {
            return 'the approval could not be identified';
        }
        // the bound flag is read from the database, not from the caller's row (a stale or hand-built row must not read as unbound)
        // IT-RT17: the code is deployed (Update App) before the database is (Update Database): until 2.6.239 is applied there is no bound column and no recipient table, and EVERY approval
        // is unbound (the strictest pre-2.6.239 rule below). The old code ran the SELECT on the missing column outside its try and refused every answer in the portal and the guest link.
        $hasColumn = approvalBindingSchemaAvailable($db);
        $bound = 0;
        if ($hasColumn) {
            $q = $db->prepare('SELECT approval_recipient_bound FROM task_approvals WHERE approval_id = ?');
            $q->bind_param('i', $approvalId);
            $q->execute();
            $r = $q->get_result()->fetch_row();
            $q->close();
            if (!$r) {
                return 'the approval could not be identified';
            }
            $bound = (int) $r[0];
        }
        // the department of the task (a ticket task: the ticket's department; a project-only task: the project's). The portal session must belong to it (the key alone is not a
        // department check: a contact of another department that holds a key, or a moved contact whose old links were not all rotated, could answer)
        $q = $db->prepare('SELECT COALESCE(tk.ticket_client_id, pr.project_client_id, 0), tk.ticket_closed_at FROM tasks t LEFT JOIN tickets tk ON tk.ticket_id = t.task_ticket_id LEFT JOIN projects pr ON pr.project_id = t.task_project_id WHERE t.task_id = ?');
        $tid = (int) ($approval['approval_task_id'] ?? 0);
        $q->bind_param('i', $tid);
        $q->execute();
        $d = $q->get_result()->fetch_row();
        $q->close();
        $taskDept = $d ? (int) $d[0] : 0;
        // IT-RT17: a sign-off is for an open ticket: closing a ticket withdraws its pending client approvals (approvalsWithdrawForClosedTickets), and one that is still there (closed by a
        // path that did not withdraw, or reopened since) is not answerable
        if ($d && $d[1] !== null) {
            if (function_exists('approvalsWithdrawForClosedTickets')) {
                approvalsWithdrawForClosedTickets($db, ['tasks' => [$tid]], 'a client tried to answer it');
            }

            return 'the ticket of this task is closed (its client approvals were withdrawn)';
        }
        if ($channel === 'portal' && isset($who['client_id']) && ($taskDept <= 0 || (int) $who['client_id'] !== $taskDept)) {
            return 'the task does not belong to the department of this portal session';
        }
        if (!$hasColumn || $bound !== 1) {
            if ($channel === 'portal') {
                return portalApprovalSelfSignoffReason($db, (string) ($who['contact_email'] ?? ''), (int) ($who['login_user_id'] ?? 0), $requestedBy);
            }

            return portalApprovalRequesterLevel($db, $requestedBy) >= 3 ? '' : 'this approval was asked by a technician below full Support access and can only be answered in the signed-in portal';
        }
        if ($channel === 'portal') {
            $contactId = (int) ($who['contact_id'] ?? 0);
            if ($contactId <= 0) {
                return 'the account answering is not a recipient of this approval';
            }
            $q = $db->prepare('SELECT recipient_contact_id, recipient_email, recipient_primary, recipient_technical, recipient_billing FROM task_approval_recipients WHERE recipient_approval_id = ? AND recipient_contact_id = ? LIMIT 1');
            $q->bind_param('ii', $approvalId, $contactId);
        } else {
            $key = (string) ($who['recipient_key'] ?? '');
            if ($key === '') {
                return 'this link does not belong to a recipient of the approval';
            }
            $q = $db->prepare('SELECT recipient_contact_id, recipient_email, recipient_primary, recipient_technical, recipient_billing FROM task_approval_recipients WHERE recipient_approval_id = ? AND recipient_key = ? LIMIT 1');
            $q->bind_param('is', $approvalId, $key);
        }
        $q->execute();
        $rec = $q->get_result()->fetch_assoc();
        $q->close();
        if (!$rec) {
            return $channel === 'portal' ? 'the account answering is not a recipient of this approval' : 'this link does not belong to a recipient of the approval';
        }
        $q = $db->prepare('SELECT contact_email, contact_primary, contact_technical, contact_billing, contact_archived_at, contact_user_id, contact_client_id FROM contacts WHERE contact_id = ?');
        $cid = (int) $rec['recipient_contact_id'];
        $q->bind_param('i', $cid);
        $q->execute();
        $c = $q->get_result()->fetch_assoc();
        $q->close();
        if (!$c || $c['contact_archived_at'] !== null) {
            return 'the recipient contact no longer exists or was archived';
        }
        // IT-RT17: a role GAINED since the ask (or a new e-mail address) re-addresses the sign-off; a role that was only LOST (somebody else became the primary contact and the implicit
        // reset cleared this one's flag, a flag was removed) changes nothing about who may be asked and no longer locks the recipient out
        if (strtolower(trim((string) $c['contact_email'])) !== strtolower(trim((string) $rec['recipient_email']))
            || (int) $c['contact_primary'] > (int) $rec['recipient_primary'] || (int) $c['contact_technical'] > (int) $rec['recipient_technical'] || (int) $c['contact_billing'] > (int) $rec['recipient_billing']) {
            return 'the recipient contact\'s e-mail address or role changed after the approval was asked';
        }
        // the recipient must still belong to the task's department
        if ($taskDept <= 0 || $taskDept !== (int) $c['contact_client_id']) {
            return 'the recipient contact is not in the department of the task';
        }
        // the person answering is not the agent who asked (portal: the signed-in login; guest: the contact's own login)
        $login = $channel === 'portal' ? (int) ($who['login_user_id'] ?? 0) : (int) $c['contact_user_id'];

        return portalApprovalSelfSignoffReason($db, (string) $c['contact_email'], $login, $requestedBy);
    } catch (\Throwable $e) {
        return 'the identity check could not be completed';
    }
}

/**
 * IT-RT16: the SQL condition "this link key opens this approval" for the e-mailed guest links (task_approvals joined as-is, so the columns are unqualified). A BOUND approval
 * (DB 2.6.239) is opened only by the key of one of its recipients; the shared approval_url_key is the portal's key (shown to portal contacts) and opens only an unbound approval.
 * Before the update every approval is unbound. $keyEscaped is the already SQL-escaped key.
 */
function guestApprovalKeyCondition(\mysqli $db, string $keyEscaped): string
{
    try {
        $avail = approvalBindingSchemaAvailable($db);
    } catch (\Throwable $e) {
        return '1 = 0';   // IT-RT18: a failed schema lookup opens nothing
    }
    if (!$avail) {
        return "approval_url_key = '$keyEscaped'";
    }

    return "((approval_url_key = '$keyEscaped' AND approval_recipient_bound = 0) OR EXISTS (SELECT 1 FROM task_approval_recipients WHERE recipient_approval_id = approval_id AND recipient_key = '$keyEscaped'))";
}

/**
 * IT-RT18: does this e-mail address belong to an ACTIVE agent account below full Support access (same match as portalApprovalSelfSignoffReason, plus-tags included)? Such a recipient could
 * never answer (the answer rule refuses it), so a sign-off addressed to him is dead on arrival and is the shape of a technician staging his own mailbox. Fails closed (true).
 */
function approvalEmailIsLowAgent(\mysqli $db, string $email): bool
{
    try {
        $email = strtolower(trim($email));
        if ($email === '') {
            return false;
        }
        $clauses = ["LOWER(user_email) = '" . $db->real_escape_string($email) . "'"];
        if (($v = approvalEmailVariants($email)) !== null) {
            $esc = static fn (string $x): string => $db->real_escape_string(addcslashes($x, '%_\\'));
            $clauses[] = "(LOWER(user_email) = '" . $db->real_escape_string($v[0] . '@' . $v[1]) . "' OR LOWER(user_email) LIKE '" . $esc($v[0]) . "+%@" . $esc($v[1]) . "')";
        }
        if (($g = approvalEmailGmailClause($db, 'user_email', $email)) !== null) {
            $clauses[] = $g;   // IT-RT20
        }
        $res = $db->query('SELECT user_id FROM users WHERE user_type = 1 AND user_archived_at IS NULL AND (' . implode(' OR ', $clauses) . ')');
        if ($res === false) {
            return true;
        }
        while ($r = $res->fetch_row()) {
            if (portalApprovalRequesterLevel($db, (int) $r[0]) < 3) {
                return true;
            }
        }

        return false;
    } catch (\Throwable $e) {
        return true;
    }
}
