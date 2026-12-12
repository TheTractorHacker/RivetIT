<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT2: enrolling a portal (department) authenticator needs the current password, and a portal bcrypt hash is moved to Argon2id on a successful
 * web sign-in. Real login.php + client/post.php + client/profile.php over php -S, a cookie jar, scratch DB (config.php -> scratch). */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "UPDATE settings SET config_client_portal_enable = 1, config_login_key_required = 0, config_smtp_host = '' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'pm@example.test'");
mysqli_query($m, "INSERT INTO clients SET client_name = 'PmCo'"); $cid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO users SET user_name='pm', user_email='pm@example.test', user_type=2, user_status=1, user_auth_method='local', user_password='" . password_hash('Portal-Pass-1234!', PASSWORD_BCRYPT) . "'"); $uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO contacts SET contact_name='PM', contact_email='pm@example.test', contact_client_id=$cid, contact_user_id=$uid, contact_portal_role='user'");
[$port] = itrtStartServer('', [], $root);
$jar = tempnam(sys_get_temp_dir(), 'jar');
$req = function (string $path, ?array $post = null) use ($port, $jar): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = (string) curl_exec($ch); $hl = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $r = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => substr($raw, 0, $hl), 'body' => substr($raw, $hl)];
    curl_close($ch);
    return $r;
};
$hashOf = fn() => (string) mysqli_fetch_row(mysqli_query($m, "SELECT user_password FROM users WHERE user_id = $uid"))[0];
itrtOk(str_starts_with($hashOf(), '$2y$'), 'before: the portal hash is bcrypt');
$req('/login.php');
$r = $req('/login.php', ['login' => 1, 'email' => 'pm@example.test', 'password' => 'Portal-Pass-1234!']);
itrtOk($r['code'] === 302, 'portal contact signs in (302): HTTP ' . $r['code']);
itrtOk(str_starts_with($hashOf(), '$argon2id$'), 'IT-RT2-AUTH-6: the portal hash moved to Argon2id on the successful sign-in');
$page = $req('/client/profile.php');
preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $cm);
itrtOk(!empty($cm[1]) && str_contains($page['body'], 'name="current_password"') && str_contains($page['body'], 'enable_portal_mfa'), 'the enrolment form asks for the current password');
require_once $root . '/plugins/totp/totp.php';
preg_match('/<code>([A-Z2-7]+)<\/code>/', $page['body'], $sm);
$secret = $sm[1] ?? '';
$code = $secret !== '' ? TokenAuth6238::getTokenCode($secret) : '000000';
$token = fn() => (string) mysqli_fetch_row(mysqli_query($m, "SELECT COALESCE(user_token,'') FROM users WHERE user_id = $uid"))[0];
$req('/client/post.php', ['enable_portal_mfa' => 1, 'csrf_token' => $cm[1] ?? '', 'verify_code' => $code]);
itrtOk($token() === '', 'a valid code with NO password does not enrol the authenticator');
$req('/client/post.php', ['enable_portal_mfa' => 1, 'csrf_token' => $cm[1] ?? '', 'verify_code' => $code, 'current_password' => 'wrong-password']);
itrtOk($token() === '', 'a valid code with the WRONG password does not enrol it');
$r = $req('/client/post.php', ['enable_portal_mfa' => 1, 'csrf_token' => $cm[1] ?? '', 'verify_code' => $code, 'current_password' => 'Portal-Pass-1234!']);
itrtOk($token() !== '', 'with the right password and a valid code the authenticator is enrolled (' . $r['code'] . ')');
mysqli_query($m, "DELETE FROM contacts WHERE contact_user_id=$uid"); mysqli_query($m, "DELETE FROM users WHERE user_id=$uid"); mysqli_query($m, "DELETE FROM clients WHERE client_id=$cid"); @unlink($jar);
itrtDone();
