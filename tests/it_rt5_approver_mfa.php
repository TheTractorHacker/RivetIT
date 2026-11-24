<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT5: an agent blocked by MFA enforcement (require-MFA flag, not enrolled) is never accepted as a task's specific approver (they are confined
 * to /agent/user/* and could never approve); the picker query in agent/ajax.php skips them too. Scratch DB, real taskApproverEligible(). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db(); $GLOBALS['mysqli'] = $db;
require_once $root . '/includes/access_guard.php';
require_once $root . '/includes/security_policy.php';
require_once $root . '/includes/task_approval_guard.php';
$db->query("INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$db->query("DELETE FROM users WHERE user_id >= 880100"); $db->query("DELETE FROM user_settings WHERE user_id >= 880100"); $db->query("DELETE FROM user_roles WHERE role_id = 880100");
$db->query("INSERT INTO user_roles SET role_id = 880100, role_name = 'rt5 admin', role_is_admin = 1");
foreach ([880101 => 0, 880102 => 1] as $id => $force) {
    $db->query("INSERT INTO users SET user_id = $id, user_name = 'rt5u$id', user_email = 'rt5u$id@example.test', user_password = 'x', user_type = 1, user_status = 1, user_role_id = 880100, user_auth_method = 'local', user_token = '', user_created_at = '2020-01-01 00:00:00'");
    $db->query("INSERT INTO user_settings SET user_id = $id, user_config_force_mfa = $force");
}
secSettingsAll($db, true);
dsF_ok(taskApproverEligible($db, 880101, 0) === true, 'control: an agent with no MFA requirement is an eligible approver');
dsF_ok(secMfaEnforcementState($db, 880102)['blocked'] === true, 'precondition: the require-MFA agent without an enrolled factor is blocked');
dsF_ok(taskApproverEligible($db, 880102, 0) === false, 'an MFA-blocked agent is not an eligible approver');
$db->query("UPDATE users SET user_token = 'ENROLLED' WHERE user_id = 880102");
dsF_ok(taskApproverEligible($db, 880102, 0) === true, 'once they enrol they are eligible again');
$src = (string) file_get_contents($root . '/agent/ajax.php');
dsF_ok(preg_match('~get_internal_users.*?secMfaEnforcementState\(\$mysqli, intval\(\$row\[.user_id.\]\)\)\[.blocked.\]~s', $src) === 1, 'the picker skips blocked agents');
$db->query("DELETE FROM users WHERE user_id >= 880100"); $db->query("DELETE FROM user_settings WHERE user_id >= 880100"); $db->query("DELETE FROM user_roles WHERE role_id = 880100");
dsF_done();
