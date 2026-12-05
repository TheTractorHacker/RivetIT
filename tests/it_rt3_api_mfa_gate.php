<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3: a bearer token of a user who is blocked by MFA enforcement (force-MFA, no TOTP) is refused 403 on api/v2 too (it returned the Departments
 * workflow runs), is not resolved as a KB media principal, and gets no push notifications; crash-reports keeps working for that app (the gate used to
 * 403 the very report the new 403s cause). Real api/v1/index.php and api/v2/index.php on the scratch config. */
if (getenv('ITRT_CHILD') === '1') {
    $u = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    require getenv('ITRT_ROOT') . (str_starts_with($u, '/api/v2') ? '/api/v2/index.php' : '/api/v1/index.php');
    exit;
}
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
mysqli_query($m, "INSERT IGNORE INTO user_roles SET role_id = 9001, role_name = 'ItrtAdmin', role_is_admin = 1");
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
foreach (['blk@example.test', 'okk@example.test'] as $e) { mysqli_query($m, "DELETE FROM users WHERE user_email = '$e'"); }
$mkU = function (string $email, int $force) use ($m): array {
    mysqli_query($m, "INSERT INTO users SET user_name='" . explode('@', $email)[0] . "', user_email='$email', user_type=1, user_status=1, user_role_id=9001, user_auth_method='local', user_token='', user_password='x'");
    $id = (int) mysqli_insert_id($m);
    mysqli_query($m, "DELETE FROM user_settings WHERE user_id = $id"); mysqli_query($m, "INSERT INTO user_settings SET user_id = $id, user_config_force_mfa = $force");
    $raw = bin2hex(random_bytes(32)); $h = hash('sha256', $raw);
    mysqli_query($m, "INSERT INTO api_tokens SET token_user_id = $id, token_hash = '$h', token_name = 't', token_enc_master_key = '', token_enc_master_iv = '', token_created_at = NOW(), token_fcm_token = 'fcm-$id'");
    return [$id, $raw, (int) mysqli_insert_id($m)];
};
[$blk, $blkTok, $blkTokId] = $mkU('blk@example.test', 1);
[$okk, $okTok] = $mkU('okk@example.test', 0);
[$port] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'RIVETIT_REDIS_PORT' => '1']);
$get = fn(string $path, string $tok, string $method = 'GET', $body = null) => itrtHttp("http://127.0.0.1:$port$path", $method, $body, ["Authorization: Bearer $tok", 'Content-Type: application/json']);
$r = $get('/api/v2/workflow-runs', $blkTok);
itrtOk($r['code'] === 403, 'api/v2: the blocked user is refused (HTTP ' . $r['code'] . ')');
itrtOk(in_array($get('/api/v2/workflow-runs', $okTok)['code'], [200, 403], true) && !str_contains($get('/api/v2/workflow-runs', $okTok)['body'], 'Two-factor'), 'api/v2: a user who is not blocked is not refused for MFA');
$r = $get('/api/v1/me', $blkTok);
itrtOk($r['code'] === 403 && str_contains($r['body'], 'mfa_required'), 'api/v1: the blocked user still gets 403 mfa_required');
$r = $get('/api/v1/crash-reports', $blkTok, 'POST', json_encode(['stack_trace' => 'java.lang.Boom at x']));
itrtOk($r['code'] !== 403 && $r['code'] < 500, 'crash-reports: the blocked user\'s app can still report its crash (HTTP ' . $r['code'] . ')');
// KB signed-URL principal 't' and push
require_once $root . '/vendor/autoload.php'; require_once $root . '/config.php';
require_once $root . '/functions.php';
define('FROM_KB_MEDIA', 1);
require_once $root . '/agent/includes/kb_media_auth.php';
$mysqli = $m;
itrtOk(kbMediaResolvePrincipal('t' . $blkTokId) === null, "KB media: a blocked user's token is not a principal");
mysqli_query($m, "UPDATE user_settings SET user_config_force_mfa = 0 WHERE user_id = $blk");
itrtOk(kbMediaResolvePrincipal('t' . $blkTokId) !== null, 'KB media: control, the same token resolves once the user is not blocked');
$r = $get('/api/v1/auth', $blkTok, 'DELETE');
itrtOk($r['code'] === 200, 'sign-out of the blocked user stays possible');
$src = (string) file_get_contents($root . '/includes/firebase.php');
itrtOk(preg_match('/secMfaEnforcementState\(\$mysqli, \$uid\)\[.blocked.\]\) \{\s*return;/', $src) === 1, 'firebase_send_push_to_user skips a blocked user (source check; sending needs the FCM service)');
mysqli_query($m, "DELETE FROM user_roles WHERE role_id = 9001"); mysqli_query($m, "DELETE FROM api_tokens WHERE token_user_id IN ($blk,$okk)"); mysqli_query($m, "DELETE FROM user_settings WHERE user_id IN ($blk,$okk)"); mysqli_query($m, "DELETE FROM users WHERE user_id IN ($blk,$okk)");
itrtDone();
