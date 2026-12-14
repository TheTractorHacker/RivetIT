<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (r3-auth-misc #8): a department login's 'require 2FA' flag set AFTER a token was issued did not touch that token: portal_api_require_employee()
 * checked only the token, the account and the portal state, so portal_home / devices / checklist / announcements / notifications stayed open (the web portal
 * confines the same login to the profile page). A required-but-not-enrolled login now gets 403 mfa_required; an enrolled one, or one without the flag, is unchanged.
 * The real portal_api_require_employee() on the scratch DB with the API's response helpers stubbed. */
define('FROM_API', 1);
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
class ItrtApiStop extends Exception { public int $status = 0; public array $payload = []; }
function api_error(int $c, string $m) { $e = new ItrtApiStop($m); $e->status = $c; $e->payload = ['error' => $m]; throw $e; }
function api_response(int $c, $d) { $e = new ItrtApiStop('resp'); $e->status = $c; $e->payload = (array) $d; throw $e; }
function api_rate_limit(...$a) { return true; }
function api_rate_limit_retry_after() { return 1; }
$m = itrtDb();
$GLOBALS['mysqli'] = $mysqli = $m;
$config_client_portal_enable = 1;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once $root . '/api/v1/includes/portal_api.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('pa1@example.test','pa2@example.test')");
mysqli_query($m, "INSERT INTO clients SET client_name='ItrtDept'");
$cl = (int) mysqli_insert_id($m);
$mk = function (string $email, string $totp) use ($m, $cl): array {
    mysqli_query($m, "INSERT INTO users SET user_name='" . explode('@', $email)[0] . "', user_email='$email', user_type=2, user_status=1, user_role_id=0, user_auth_method='local', user_token='$totp', user_password='x'");
    $uid = (int) mysqli_insert_id($m);
    mysqli_query($m, "INSERT INTO contacts SET contact_name='c', contact_client_id=$cl, contact_user_id=$uid");
    $cid = (int) mysqli_insert_id($m);
    $raw = bin2hex(random_bytes(32));
    mysqli_query($m, "INSERT INTO portal_api_tokens SET token_user_id=$uid, token_contact_id=$cid, token_hash='" . hash('sha256', $raw) . "', token_created_at=NOW()");
    return [$uid, $raw];
};
$call = function (string $raw): array {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $raw;
    try { $r = portal_api_require_employee(); return [200, $r]; } catch (ItrtApiStop $e) { return [$e->status, $e->payload]; }
};
[$u1, $t1] = $mk('pa1@example.test', '');
mysqli_query($m, "DELETE FROM user_settings WHERE user_id=$u1"); mysqli_query($m, "INSERT INTO user_settings SET user_id=$u1, user_config_force_mfa=0");
itrtOk($call($t1)[0] === 200, 'token issued before the flag: accepted while the login is not required to have 2FA');
mysqli_query($m, "UPDATE user_settings SET user_config_force_mfa=1 WHERE user_id=$u1");   // the admin turns on "require 2FA" afterwards
[$st, $pl] = $call($t1);
itrtOk($st === 403 && ($pl['code'] ?? '') === 'mfa_required', "the same token after 'require 2FA' is set and nothing is enrolled: 403 mfa_required (HTTP $st)");
mysqli_query($m, "UPDATE users SET user_token='JBSWY3DPEHPK3PXP' WHERE user_id=$u1");   // the person enrols
itrtOk($call($t1)[0] === 200, 'once the login has enrolled 2FA the same token works again');
mysqli_query($m, "DELETE FROM portal_api_tokens WHERE token_user_id IN ($u1)"); mysqli_query($m, "DELETE FROM contacts WHERE contact_client_id=$cl"); mysqli_query($m, "DELETE FROM user_settings WHERE user_id=$u1"); mysqli_query($m, "DELETE FROM users WHERE user_id=$u1"); mysqli_query($m, "DELETE FROM clients WHERE client_id=$cl");
itrtDone();
