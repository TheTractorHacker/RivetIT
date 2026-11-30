<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3: agent/user/post/profile.php: (a) array-valued new_password / current_code (new_password[]=x) were a TypeError / HTTP 500; (b) enable_mfa verified (and for a
 * recovery code CONSUMED) the current second factor before it checked the account password, and the factor check had no throttle: a request with a wrong password
 * burned a single-use recovery code; now password first, then the factor, and wrong factors count toward the same 5-in-10-minutes lock as wrong passwords.
 * Real agent pages over php -S on the scratch config. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php'; require_once $root . '/config.php'; require_once $root . '/functions.php';
require_once $root . '/includes/security_policy.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'pm@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='pm', user_email='pm@example.test', user_type=1, user_status=1, user_role_id=3, user_auth_method='local', user_token='', user_password='" . password_hash('Agent-Pass-1234!', PASSWORD_DEFAULT) . "'");
$u = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO user_settings SET user_id = $u");
mysqli_query($m, "DELETE FROM audit_events WHERE actor_user_id = $u");
[$port] = itrtStartServer('', [], $root);
$jar = tempnam(sys_get_temp_dir(), 'jar');
$req = function (string $path, ?array $post = null, array $hdr = []) use ($port, $jar): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = (string) curl_exec($ch); $hl = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $r = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => substr($raw, 0, $hl), 'body' => substr($raw, $hl)];
    curl_close($ch);
    return $r;
};
$req('/login.php');
$r = $req('/login.php', ['login' => 1, 'email' => 'pm@example.test', 'password' => 'Agent-Pass-1234!']);
itrtOk($r['code'] === 302, 'agent signs in');
$page = $req('/agent/user/user_security.php');
preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $cm);
$tok = $cm[1] ?? '';
itrtOk($tok !== '', 'CSRF token found');
$ref = ["Referer: http://127.0.0.1:$port/agent/user/user_security.php"];
$p = fn(array $f) => $req('/agent/user/post.php', $f + ['csrf_token' => $tok], $ref);
itrtOk($p(['edit_your_user_password' => 1, 'new_password' => ['x'], 'current_password' => 'a'])['code'] === 302, 'new_password[] is refused gracefully (302, not 500)');
itrtOk($p(['edit_your_user_password' => 1, 'new_password' => 'x', 'current_password' => ['a']])['code'] === 302, 'current_password[] is refused gracefully');
itrtOk($p(['enable_mfa' => 1, 'verify_code' => '123456', 'current_code' => ['1']])['code'] === 302, 'enable_mfa with current_code[] is refused gracefully');
// MFA already on, a recovery code in hand: a wrong password must not burn it
mysqli_query($m, "UPDATE users SET user_token = 'JBSWY3DPEHPK3PXP' WHERE user_id = $u");
$codes = secRecoveryCodesGenerate($m, $u);
$unused = fn() => secRecoveryCodesRemaining($m, $u);
$before = $unused();
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$p(['enable_mfa' => 1, 'verify_code' => '123456', 'current_code' => $codes[0], 'current_password' => 'WRONG-password']);
itrtOk($unused() === $before, "a wrong password does not consume the recovery code ($before unused before, {$unused()} after)");
$page = $req('/agent/user/user_security.php'); preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $cm); $tok = $cm[1] ?? $tok;
// guessing the current code is throttled together with wrong passwords: 5 wrong factors (password right) lock the check
for ($i = 0; $i < 5; $i++) { $p(['enable_mfa' => 1, 'verify_code' => '123456', 'current_code' => '00000' . $i, 'current_password' => 'Agent-Pass-1234!']); }
$fails = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM audit_events WHERE event_type = 'auth.reauth_failed' AND actor_user_id = $u"))[0];
itrtOk($fails >= 5, "5 wrong current codes are recorded as re-auth failures ($fails)");
$p(['enable_mfa' => 1, 'verify_code' => '123456', 'current_code' => $codes[1], 'current_password' => 'Agent-Pass-1234!']);
itrtOk($unused() === $before, 'once locked, even a valid recovery code is not looked at (still ' . $unused() . ' unused)');
mysqli_query($m, "DELETE FROM user_recovery_codes WHERE code_user_id = $u"); mysqli_query($m, "DELETE FROM audit_events WHERE actor_user_id = $u"); mysqli_query($m, "DELETE FROM user_settings WHERE user_id = $u"); mysqli_query($m, "DELETE FROM users WHERE user_id = $u"); @unlink($jar);
itrtDone();
