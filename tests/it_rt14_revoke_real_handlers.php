<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane A: the R13 "keep recognition on the owner's own password change" branch was dead code on the agent web (agent/user/post/profile.php) and the department portal
 * (client/post.php edit_profile): rivetAddressBucket() lives in includes/redis_guards.php, which neither path loads. This test runs the REAL handler blocks (secauthz harness)
 * WITHOUT redis_guards.php loaded, as in production, and checks (1) a change from a recognised address keeps that address only (an attacker's address is dropped), (2) a change from
 * an unrecognised address / a row older than 30 days clears all. Scratch DB only. */
require __DIR__ . '/secauthz_bootstrap.php';
if (function_exists('rivetAddressBucket')) { echo "FAIL  precondition: redis_guards.php must not be loaded yet\n"; exit(1); }
require_once SECAUTHZ_ROOT . '/includes/user_credentials_revoke.php';
$_SESSION = []; $q("DELETE FROM users"); $q("DELETE FROM login_recognition");
foreach (['secSessionsOnPasswordChange' => 'includes/security_sessions.php'] as $f => $file) { if (!function_exists($f)) { require_once SECAUTHZ_ROOT . '/' . $file; } }
require_once SECAUTHZ_ROOT . '/includes/reauth_throttle.php';
require_once SECAUTHZ_ROOT . '/includes/portal_guard.php';
sec_fn(['encryptUserSpecificKey', 'getIP', 'getNetworkPathSettings'], SECAUTHZ_ROOT . '/functions.php');
$hash = password_hash('Old-Pass-1234!x', PASSWORD_BCRYPT);
$q("INSERT INTO users SET user_id = 71, user_name = 'Agent', user_email = 'a71@r14.test', user_password = '" . mysqli_real_escape_string($mysqli, $hash) . "', user_type = 1, user_status = 1, user_auth_method = 'local'");
$q("INSERT INTO users SET user_id = 72, user_name = 'Portal', user_email = 'p72@r14.test', user_password = '" . mysqli_real_escape_string($mysqli, $hash) . "', user_type = 2, user_status = 1, user_auth_method = 'local'");
$rows = fn(int $u): string => implode(',', array_column(mysqli_fetch_all($q("SELECT bucket FROM login_recognition WHERE user_id = $u ORDER BY bucket"), MYSQLI_ASSOC), 'bucket'));
$seed = function (int $u, int $ageDays = 0) use ($q): void {
    $q("DELETE FROM login_recognition WHERE user_id = $u");
    $q("INSERT INTO login_recognition (user_id, bucket, last_seen) VALUES ($u, '198.19.113.1', UTC_TIMESTAMP() - INTERVAL $ageDays DAY), ($u, '203.0.113.99', UTC_TIMESTAMP())");
};
$agent = function (string $ip, int $age = 0) use ($seed, $q, $mysqli): string {
    $seed(71, $age);
    $GLOBALS['session_ip'] = $ip; $GLOBALS['session_email'] = 'a71@r14.test'; $GLOBALS['session_company_name'] = 'Co'; $GLOBALS['config_app_name'] = 'RivetIT';
    foreach (['config_smtp_host', 'config_smtp_provider', 'config_mail_from_name', 'config_mail_from_email'] as $g) { $GLOBALS[$g] = ''; }
    chdir(SECAUTHZ_ROOT . '/agent/user');   // the handler's own relative requires, as post.php runs it
    try { return sec_run('agent/user/post/profile.php', 'edit_your_user_password', ['edit_your_user_password' => 1, 'edit_profile' => 1, 'csrf_token' => 't', 'current_password' => 'Old-Pass-1234!x', 'new_password' => 'New-Pass-9876!zq'], ['session_user_id' => 71, 'session_name' => 'Agent', 'session_ip' => $ip, 'session_email' => 'a71@r14.test', 'session_company_name' => 'Co']); }
    catch (\Throwable $e) { return 'end:' . get_class($e); }   // after the revoke the handler signs the browser out (logoutAuthorise(); require post/logout.php): not part of this test
};
$r = $agent('198.19.113.1');
$ok(function_exists('rivetAddressBucket'), "agent: the revoke code loads the bucket helper itself ($r)");
$ok($rows(71) === '198.19.113.1', 'agent: own change from a recognised address keeps ONLY that address (' . $rows(71) . ')');
$q("UPDATE users SET user_password = '" . mysqli_real_escape_string($mysqli, $hash) . "' WHERE user_id = 71");
$agent('198.51.100.7');
$ok($rows(71) === '', 'agent: change from an unrecognised address clears them (' . $rows(71) . ')');
$q("UPDATE users SET user_password = '" . mysqli_real_escape_string($mysqli, $hash) . "' WHERE user_id = 71");
$agent('198.19.113.1', 40);
$ok($rows(71) === '', 'agent: a recognition row older than 30 days does not count: all cleared (' . $rows(71) . ')');

$portal = function (string $ip, int $age = 0) use ($seed, $q, $mysqli, $hash): string {
    $seed(72, $age);
    $q("UPDATE users SET user_password = '" . mysqli_real_escape_string($mysqli, $hash) . "' WHERE user_id = 72");
    $_SERVER['REMOTE_ADDR'] = $ip;
    $GLOBALS['session_ip'] = $ip;
    $_SESSION = ['sec_row' => 0];
    chdir(SECAUTHZ_ROOT . '/client');
    try { return sec_run('client/post.php', 'edit_profile', ['edit_your_user_password' => 1, 'edit_profile' => 1, 'csrf_token' => 't', 'current_password' => 'Old-Pass-1234!x', 'new_password' => 'New-Pass-9876!zq'], ['session_user_id' => 72, 'session_client_id' => 1, 'session_contact_id' => 1, 'session_contact_name' => 'Portal', 'session_ip' => $ip]); }
    catch (\Throwable $e) { return 'end:' . get_class($e) . ':' . $e->getMessage(); }
};
$r = $portal('198.19.113.1');
$ok($rows(72) === '198.19.113.1', "portal: own change from a recognised address keeps ONLY that address (" . $rows(72) . ") [$r]");
$portal('198.51.100.7');
$ok($rows(72) === '', 'portal: unrecognised address clears all (' . $rows(72) . ')');
$q("DELETE FROM login_recognition WHERE user_id IN (71,72)"); $q("DELETE FROM users WHERE user_id IN (71,72)");
exit($T_fails ? 1 : 0);
