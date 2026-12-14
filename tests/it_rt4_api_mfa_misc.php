<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (r3-auth-misc #10, #11 / reg-api #47): for a token of an MFA-blocked user (a) the crash-reports / csat exemption no longer refreshes
 * token_last_used_at (the token aged out only after 90 days of NO use, and a reporting app kept it alive for ever), and (b) api/v2 answers
 * {error, code:'mfa_required'} like api/v1 so the app can tell it from a permission 403. Real api/v1/index.php and api/v2/index.php, scratch DB. */
if (getenv('ITRT_CHILD') === '1') {
    $u = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    require getenv('ITRT_ROOT') . (str_starts_with($u, '/api/v2') ? '/api/v2/index.php' : '/api/v1/index.php');
    exit;
}
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "INSERT IGNORE INTO user_roles SET role_id = 9001, role_name = 'ItrtAdmin', role_is_admin = 1");
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'am@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='am', user_email='am@example.test', user_type=1, user_status=1, user_role_id=9001, user_auth_method='local', user_token='', user_password='x'");
$id = (int) mysqli_insert_id($m);
mysqli_query($m, "DELETE FROM user_settings WHERE user_id = $id"); mysqli_query($m, "INSERT INTO user_settings SET user_id = $id, user_config_force_mfa = 1");
$raw = bin2hex(random_bytes(32));
mysqli_query($m, "INSERT INTO api_tokens SET token_user_id = $id, token_hash = '" . hash('sha256', $raw) . "', token_name = 't', token_enc_master_key = '', token_enc_master_iv = '', token_created_at = NOW() - INTERVAL 10 DAY, token_last_used_at = NOW() - INTERVAL 10 DAY");
[$port] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'RIVETIT_REDIS_PORT' => '1']);
$get = fn(string $path, string $method = 'GET', $body = null) => itrtHttp("http://127.0.0.1:$port$path", $method, $body, ["Authorization: Bearer $raw", 'Content-Type: application/json']);
$age = fn() => (int) mysqli_fetch_row(mysqli_query($m, "SELECT TIMESTAMPDIFF(DAY, token_last_used_at, NOW()) FROM api_tokens WHERE token_user_id = $id"))[0];
$r = $get('/api/v1/crash-reports', 'POST', json_encode(['stack_trace' => 'java.lang.Boom at x']));
itrtOk($r['code'] !== 403 && $r['code'] < 500, 'the blocked user\'s app can still send a crash report (HTTP ' . $r['code'] . ')');
$r = $get('/api/v1/csat');
itrtOk($r['code'] < 500, 'csat route reached (HTTP ' . $r['code'] . ')');
itrtOk($age() >= 10, "...and token_last_used_at was NOT refreshed (still {$age()} days old)");
$r = $get('/api/v2/workflow-runs');
$j = json_decode($r['body'], true) ?: [];
itrtOk($r['code'] === 403 && ($j['code'] ?? '') === 'mfa_required', "api/v2 refusal carries code 'mfa_required' (HTTP {$r['code']})");
$r = $get('/api/v1/me');
itrtOk($r['code'] === 403 && (json_decode($r['body'], true)['code'] ?? '') === 'mfa_required', 'api/v1 refusal unchanged');
mysqli_query($m, "UPDATE user_settings SET user_config_force_mfa = 0 WHERE user_id = $id");
$get('/api/v1/me');
itrtOk($age() === 0, 'control: once the user is not blocked a normal call does refresh token_last_used_at');
mysqli_query($m, "DELETE FROM api_tokens WHERE token_user_id = $id"); mysqli_query($m, "DELETE FROM user_settings WHERE user_id = $id"); mysqli_query($m, "DELETE FROM users WHERE user_id = $id"); mysqli_query($m, "DELETE FROM user_roles WHERE role_id = 9001");
itrtDone();
