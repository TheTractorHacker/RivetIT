<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT2: (1) the account-proof advisory lock name carries a digest of the database name (GET_LOCK is server-wide); (2) POST enable_mfa with verify_code[]
 * (an array) is refused gracefully, not HTTP 500. Real agent/user/post.php over php -S with a signed-in agent, scratch DB. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
require_once $root . '/includes/api_account_proof.php';
$other = itrtDb();
itrtOk(apiAccountProofLockAcquire($m, 4242), 'the account-proof lock is taken');
$digest = substr(sha1(itrtDbName()), 0, 12);
itrtOk((int) mysqli_fetch_row(mysqli_query($other, "SELECT IS_FREE_LOCK('acctproof:4242')"))[0] === 1, 'the old server-global name (acctproof:4242) is NOT the one held');
itrtOk((int) mysqli_fetch_row(mysqli_query($other, "SELECT IS_FREE_LOCK('$digest:acctproof:4242')"))[0] === 0, 'the lock held is namespaced with the database digest');
mysqli_query($m, "SELECT RELEASE_LOCK('$digest:acctproof:4242')");

mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_client_portal_enable = 1 WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'ag@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='ag', user_email='ag@example.test', user_type=1, user_status=1, user_role_id=3, user_password='" . password_hash('Agent-Pass-1234!', PASSWORD_DEFAULT) . "'"); $uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO user_settings SET user_id=$uid");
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
$r = $req('/login.php', ['login' => 1, 'email' => 'ag@example.test', 'password' => 'Agent-Pass-1234!']);
itrtOk($r['code'] === 302, 'agent signs in (302): HTTP ' . $r['code']);
$page = $req('/agent/user/user_security.php');
preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $cm);
itrtOk(!empty($cm[1]), 'the profile page carries a CSRF token (HTTP ' . $page['code'] . ')');
$ref = ["Referer: http://127.0.0.1:$port/agent/user/user_security.php"];
$a = $req('/agent/user/post.php', ['enable_mfa' => 1, 'csrf_token' => $cm[1] ?? '', 'verify_code' => ['123456']], $ref);
itrtOk($a['code'] !== 500 && $a['code'] === 302, 'enable_mfa with verify_code[] is answered with a redirect, not HTTP 500 (got ' . $a['code'] . ')');
$b = $req('/agent/user/post.php', ['enable_mfa' => 1, 'csrf_token' => $cm[1] ?? '', 'verify_code' => '123456'], $ref);
itrtOk($b['code'] === 302, 'enable_mfa with a plain wrong code still redirects (got ' . $b['code'] . ')');
$tok = (string) mysqli_fetch_row(mysqli_query($m, "SELECT COALESCE(user_token,'') FROM users WHERE user_id = $uid"))[0];
itrtOk($tok === '', 'no authenticator was enrolled');
mysqli_query($m, "DELETE FROM user_settings WHERE user_id=$uid"); mysqli_query($m, "DELETE FROM users WHERE user_id=$uid"); @unlink($jar);
itrtDone();
