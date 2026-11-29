<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT18 lane D (scratch DB): agent identity by e-mail survives plus-addressing; below level 3 an agent cannot change his own address (profile.php);
 * the transient-schema-error answer is refused; No Access ends portal sessions. */
require __DIR__ . '/dsF_lib.php';
$db = dsF_db();
require_once dirname(__DIR__) . '/includes/portal_approval_guard.php';
foreach (['users', 'user_roles', 'user_role_permissions'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 7, user_name = 'Tess Tech', user_email = 'tess@corp.test', user_type = 1, user_status = 1, user_role_id = 0");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@corp.test', user_type = 1, user_status = 1, user_role_id = 0");

// helper: pure
dsF_ok(agentSelfEmailChangeHeld('a@x.test', 'b@x.test', 2) === true, 'E1: level 2 changing the address is held');
dsF_ok(agentSelfEmailChangeHeld('a@x.test', 'A@x.test ', 2) === false, 'E2: a case / whitespace-only difference is not a change');
dsF_ok(agentSelfEmailChangeHeld('a@x.test', 'b@x.test', 3) === false, 'E3: level 3 may change it');
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/user/post/profile.php');
dsF_ok(str_contains($src, 'agentSelfEmailChangeHeld(') && strpos($src, 'agentSelfEmailChangeHeld(') < strpos($src, 'UPDATE users SET user_name'), 'E4: profile.php consults the hold before the UPDATE');

// plus-addressing: a contact carrying tess+x@corp.test is the agent Tess
foreach (['tess+portal@corp.test' => true, 'TESS@corp.test' => true, 'tess@corp.test' => true, 'tessa@corp.test' => false, 'tess+a%@corp.test' => true, 'tess@other.test' => false, 'te_s@corp.test' => false] as $mail => $agent) {
    $reason = portalApprovalSelfSignoffReason($db, $mail, 0, 1);   // requester 1 has no Support level (a role-less user): an agent match is refused
    dsF_ok(($reason !== '') === $agent, "P: contact $mail " . ($agent ? 'is' : 'is not') . " recognised as the agent (reason '" . $reason . "')");
}
dsF_ok(approvalEmailVariants('not-an-address') === null && approvalEmailVariants('a+b@C.test') === ['a', 'c.test'], 'P2: approvalEmailVariants');
// transient schema lookup failure fails closed
$bad = new class($db) { public function __construct(public \mysqli $r) {} };
$thrown = false;
$stub = new class extends \mysqli { public function __construct() {} #[\ReturnTypeWillChange] public function query($q, $m = 0) { return false; } };
try { approvalBindingSchemaAvailable($stub); } catch (\Throwable $e) { $thrown = true; }
dsF_ok($thrown, 'S1: a failed information_schema lookup throws (callers fail closed) instead of reading as "unbound"');
dsF_ok(guestApprovalKeyCondition($stub, 'k') === '1 = 0', 'S2: the guest key condition opens nothing when the lookup fails');
dsF_ok(clientApprovalAnswerReason($stub, ['approval_id' => 5, 'approval_created_by' => 1, 'approval_task_id' => 1], 'portal', ['contact_id' => 1]) !== '', 'S3: the answer rule refuses when the lookup fails');
dsF_ok(approvalBindingSchemaAvailable($db) === true || approvalBindingSchemaAvailable($db) === false, 'S4: a healthy lookup still answers true / false');
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/post/contact.php');
dsF_ok(str_contains($src, "secSessionsOnPasswordChange(\$mysqli, (int) \$contact_user_id, null);\n                    userRevokeBearerCredentials(\$mysqli, (int) \$contact_user_id);") , 'N1: No Access ends the login\'s portal sessions and bearer credentials');
dsF_ok(str_contains((string) file_get_contents(dirname(__DIR__) . '/agent/modals/contact/contact_edit.php'), "min(lookupUserPermission('module_client'), lookupUserPermission('module_support')) >= 3"), 'M1: the contact modal offers the login fields only when the server will honour them (lower of client / support)');
// deferred doors (source-level: these run inside the portal / Training API / workflow engine, which have no harness here)
$read = fn(string $f): string => (string) file_get_contents(dirname(__DIR__) . '/' . $f);
dsF_ok(str_contains($read('client/ticket.php'), "clientApprovalAnswerReason(\$mysqli, ['approval_id' => \$approval_id") && str_contains($read('client/ticket.php'), "Waiting for an authorised"), 'D1: client/ticket.php offers Approve only to an acceptable answerer');
dsF_ok(str_contains($read('src/Training/Api/PeopleActions.php'), 'approvalContactFlagged($mysqliG, $contactId)') && str_contains($read('src/Training/Api/PeopleActions.php'), 'approvalContactInvolved($mysqliG, $contactId)'), 'D2: roster archive / restore follow the sign-off contact rules');
dsF_ok(str_contains($read('src/Workflow/LiveActionGateway.php'), 'approvalContactInvolved($this->mysqli, $contactId)'), 'D3: the lifecycle workflow does not archive a person involved in a pending client sign-off');
dsF_ok(approvalEmailIsLowAgent($db, 'tess+x@corp.test') === true && approvalEmailIsLowAgent($db, 'nobody@corp.test') === false, 'D4: approvalEmailIsLowAgent (plus-tag aware)');
dsF_done();
