<?php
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
            }
        }
        if ($loginUserId > 0) {
            $clauses[] = 'user_id = ' . $loginUserId;   // the portal login row itself being an agent row would be a mis-set contact_user_id
        }
        if ($clauses === []) {
            return '';
        }
        $res = $db->query('SELECT user_id, user_role_id FROM users WHERE user_type = 1 AND user_archived_at IS NULL AND (' . implode(' OR ', $clauses) . ')');
        $agents = [];
        while ($res && ($r = $res->fetch_assoc())) {
            $agents[(int) $r['user_id']] = (int) $r['user_role_id'];
        }
        if ($agents === []) {
            return '';
        }
        if (isset($agents[$requestedBy])) {
            return 'the account answering is the agent who requested the approval';
        }
        // the requester's own level (module_support): below 3, or unknown, an agent identity may not answer
        $level = 0;
        if ($requestedBy > 0) {
            $q = $db->prepare("SELECT COALESCE(MAX(CASE WHEN r.role_is_admin = 1 THEN 3 ELSE 0 END), 0), COALESCE(MAX(p.user_role_permission_level), 0)
                FROM users u LEFT JOIN user_roles r ON r.role_id = u.user_role_id
                LEFT JOIN modules m ON m.module_name = 'module_support'
                LEFT JOIN user_role_permissions p ON p.user_role_id = u.user_role_id AND p.module_id = m.module_id
                WHERE u.user_id = ?");
            $q->bind_param('i', $requestedBy);
            $q->execute();
            $lr = $q->get_result()->fetch_row();
            $q->close();
            $level = $lr ? max((int) $lr[0], (int) $lr[1]) : 0;
        }
        if ($level < 3) {
            return 'the account answering is an agent account and the approval was requested by a technician below full Support access';
        }

        return '';
    } catch (\Throwable $e) {
        return 'the identity check could not be completed';   // fail closed: the approval stays pending
    }
}
