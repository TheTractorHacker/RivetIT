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

// IT-RT5-CALENDAR-FEED: the iCal feed token is a bearer credential; it must not outlive MFA enforcement. The real agent/calendar_feed.php runs in a
// child PHP against a throwaway docroot (config.php -> this scratch DB) that symlinks the worktree's includes/ and the feed script.
require_once $root . '/includes/calendar_token.php';
$tok = calendarFeedToken($db, 880102);
dsF_ok(preg_match('/^[a-f0-9]{64}$/', $tok) === 1, 'precondition: a feed token was minted');
$dr = sys_get_temp_dir() . '/rt5feed_' . bin2hex(random_bytes(4));
register_shutdown_function(function () use ($dr) { if (is_dir($dr)) { exec('rm -rf ' . escapeshellarg($dr)); } });
mkdir("$dr/agent", 0777, true);
symlink($root . '/includes', "$dr/includes"); symlink($root . '/agent/calendar_feed.php', "$dr/agent/calendar_feed.php");
// IT-RT8: the child opens the DB the same way the parent did: TCP when RIVETIT_TEST_DB_HOST is set (+ _PORT), the named socket otherwise
$cx = getenv('RIVETIT_TEST_DB_HOST') !== false && getenv('RIVETIT_TEST_DB_HOST') !== ''
    ? 'new mysqli(' . var_export((string) getenv('RIVETIT_TEST_DB_HOST'), true) . ', ' . var_export((string) getenv('RIVETIT_TEST_DB_USER'), true) . ', ' . var_export((string) getenv('RIVETIT_TEST_DB_PASS'), true) . ', ' . var_export((string) getenv('RIVETIT_TEST_DB_NAME'), true) . ', ' . (int) (getenv('RIVETIT_TEST_DB_PORT') ?: 3306) . ')'
    : "new mysqli('localhost', " . var_export((string) getenv('RIVETIT_TEST_DB_USER'), true) . ', ' . var_export((string) getenv('RIVETIT_TEST_DB_PASS'), true) . ', ' . var_export((string) getenv('RIVETIT_TEST_DB_NAME'), true) . ', 0, ' . var_export((string) getenv('RIVETIT_TEST_DB_SOCK'), true) . ')';
dsF_ok(str_contains($cx, getenv('RIVETIT_TEST_DB_HOST') ? (string) getenv('RIVETIT_TEST_DB_HOST') : "'localhost'"), 'IT-RT8: the feed child config follows the parent\'s connection mode (' . (getenv('RIVETIT_TEST_DB_HOST') ? 'TCP' : 'socket') . ')');
file_put_contents("$dr/config.php", "<?php\nmysqli_report(MYSQLI_REPORT_OFF);\n\$mysqli = $cx;\n");
file_put_contents("$dr/run.php", "<?php\n\$_SERVER['DOCUMENT_ROOT'] = " . var_export($dr, true) . "; \$_GET['token'] = \$argv[1];\nregister_shutdown_function(function () { echo '[' . http_response_code() . ']'; });\ninclude " . var_export("$dr/agent/calendar_feed.php", true) . ";\n");
$feed = fn(string $t): string => (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$dr/run.php") . ' ' . escapeshellarg($t) . ' 2>&1');
$db->query("UPDATE users SET user_token = '' WHERE user_id = 880102");
$o = $feed($tok);
dsF_ok(str_contains($o, '[403]') && !str_contains($o, 'BEGIN:VCALENDAR'), 'an MFA-blocked agent token gets 403 and no calendar (was 200 with the iCal)');
$db->query("UPDATE users SET user_token = 'ENROLLED' WHERE user_id = 880102");
$o = $feed($tok);
dsF_ok(str_contains($o, 'BEGIN:VCALENDAR'), 'control: an unblocked agent still gets the feed');
$db->query("DELETE FROM user_calendar_tokens WHERE user_id >= 880100");
$db->query("DELETE FROM users WHERE user_id >= 880100"); $db->query("DELETE FROM user_settings WHERE user_id >= 880100"); $db->query("DELETE FROM user_roles WHERE role_id = 880100");
dsF_done();
