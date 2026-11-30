<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3: the portal's current-password checks (enrol 2FA, change password, turn 2FA off) were throttled in Redis only and counted every attempt:
 * with Redis unreachable a stolen portal session could guess the password without limit (12 wrong enrolment attempts were all checked), and with Redis up
 * a correct password still spent budget. Now only FAILED checks count, in the database (5 in 10 minutes). No Redis here (unreachable port).
 * Real login.php + client/post.php over php -S, scratch DB/config. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_client_portal_enable = 1, config_login_key_required = 0, config_smtp_host = '', config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'pr@example.test'");
mysqli_query($m, "INSERT INTO clients SET client_name = 'PrCo'"); $cid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO users SET user_name='pr', user_email='pr@example.test', user_type=2, user_status=1, user_auth_method='local', user_password='" . password_hash('Portal-Pass-1234!', PASSWORD_ARGON2ID) . "'"); $uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO contacts SET contact_name='PR', contact_email='pr@example.test', contact_client_id=$cid, contact_user_id=$uid, contact_portal_role='user'");
mysqli_query($m, "DELETE FROM audit_events WHERE actor_user_id = $uid");
[$port] = itrtStartServer('', [], $root);
$jar = tempnam(sys_get_temp_dir(), 'jar');
$req = function (string $path, ?array $post = null) use ($port, $jar): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = (string) curl_exec($ch); $hl = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $r = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => substr($raw, 0, $hl), 'body' => substr($raw, $hl)];
    curl_close($ch);
    return $r;
};
$req('/login.php');
$r = $req('/login.php', ['login' => 1, 'email' => 'pr@example.test', 'password' => 'Portal-Pass-1234!']);
itrtOk($r['code'] === 302, 'portal contact signs in');
$page = $req('/client/profile.php'); preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $cm); $tok = $cm[1] ?? '';
itrtOk($tok !== '', 'CSRF token found');
$fails = fn() => (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM audit_events WHERE event_type = 'auth.reauth_failed' AND actor_user_id = $uid"))[0];
$checked = 0;
for ($i = 0; $i < 12; $i++) {
    $before = $fails();
    $req('/client/post.php', ['enable_portal_mfa' => 1, 'csrf_token' => $tok, 'current_password' => "wrong-$i", 'verify_code' => '123456']);
    if ($fails() > $before) { $checked++; }
}
itrtOk($checked === 5, "only the first 5 wrong passwords were checked with Redis down; the rest were refused ($checked checked of 12)");
// a correct password does not spend budget: a fresh account state (clear the failures) then 6 correct-password change attempts with a policy-failing new password
mysqli_query($m, "DELETE FROM audit_events WHERE actor_user_id = $uid");
for ($i = 0; $i < 7; $i++) { $req('/client/post.php', ['edit_profile' => 1, 'csrf_token' => $tok, 'current_password' => 'Portal-Pass-1234!', 'new_password' => 'a']); }
$req('/client/post.php', ['enable_portal_mfa' => 1, 'csrf_token' => $tok, 'current_password' => 'wrong', 'verify_code' => '123456']);
itrtOk($fails() === 1, 'correct passwords did not spend the budget (one wrong guess = ' . $fails() . ' failure recorded, not locked)');
mysqli_query($m, "DELETE FROM audit_events WHERE actor_user_id = $uid"); mysqli_query($m, "DELETE FROM contacts WHERE contact_user_id = $uid"); mysqli_query($m, "DELETE FROM users WHERE user_id = $uid"); mysqli_query($m, "DELETE FROM clients WHERE client_id = $cid"); @unlink($jar);
itrtDone();
