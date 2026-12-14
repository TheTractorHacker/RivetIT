<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (reg-api #49, #51): (a) an orphan task (its ticket was deleted) is reachable by an administrator on the web (projectTaskContext) but the API
 * answered 404 to administrators too; (b) the mobile passkey sign-in issued a token (carrying the wrapped vault key) to an account that MFA enforcement
 * blocks, where the password sign-in refuses it with 403 mfa_required. Real api/v1/index.php on the scratch DB (a); (b) is a source-order check because a
 * valid WebAuthn assertion cannot be forged here. */
if (getenv('ITRT_CHILD') === '1') {
    require getenv('ITRT_ROOT') . '/api/v1/index.php';
    exit;
}
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "INSERT IGNORE INTO user_roles SET role_id = 9001, role_name = 'ItrtAdmin', role_is_admin = 1");
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'ad@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='ad', user_email='ad@example.test', user_type=1, user_status=1, user_role_id=9001, user_auth_method='local', user_token='JBSWY3DPEHPK3PXP', user_password='x'");
$id = (int) mysqli_insert_id($m);
$raw = bin2hex(random_bytes(32));
mysqli_query($m, "INSERT INTO api_tokens SET token_user_id = $id, token_hash = '" . hash('sha256', $raw) . "', token_name = 't', token_enc_master_key = '', token_enc_master_iv = '', token_created_at = NOW()");
mysqli_query($m, "DELETE FROM tasks WHERE task_id = 7771");
mysqli_query($m, "INSERT INTO tasks SET task_id = 7771, task_name = 'orphan', task_ticket_id = 987654");
[$port] = itrtStartServer(__FILE__, ['ITRT_CHILD' => '1', 'ITRT_ROOT' => $root, 'RIVETIT_REDIS_PORT' => '1']);
$r = itrtHttp("http://127.0.0.1:$port/api/v1/tasks/7771/checklist", 'GET', null, ["Authorization: Bearer $raw"]);
itrtOk($r['code'] !== 404 && $r['code'] < 500, "an administrator reaches an orphan task through the API like on the web (HTTP {$r['code']}; was 404)");
$r = itrtHttp("http://127.0.0.1:$port/api/v1/tasks/7771/checklist", 'GET', null, ['Authorization: Bearer ' . str_repeat('0', 64)]);
itrtOk($r['code'] === 401, 'control: an unknown token is still 401');
$src = (string) file_get_contents($root . '/api/v1/auth.php');
$a = strpos($src, 'wa_verify_assertion('); $g = strpos($src, "secMfaEnforcementState(\$mysqli, \$userId)['blocked']", (int) $a); $i = strpos($src, 'INSERT INTO api_tokens', (int) $a);
itrtOk($a !== false && $g !== false && $i !== false && $a < $g && $g < $i, 'passkey sign-in: the MFA-enforcement refusal sits after the assertion and before the token is issued');
mysqli_query($m, "DELETE FROM tasks WHERE task_id = 7771"); mysqli_query($m, "DELETE FROM api_tokens WHERE token_user_id = $id"); mysqli_query($m, "DELETE FROM users WHERE user_id = $id"); mysqli_query($m, "DELETE FROM user_roles WHERE role_id = 9001");
itrtDone();
