<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (IT-AUTH-3 / r3-lockout #0 / reg-api #42): every throttled POST to login.php wrote a 'Login/Throttled' row (373 rows/s from one address), which
 * fills the disk and pushes a user's recognised 'Success' row out of the newest-400000-rows window of rivetLoginRecognisedIp(). Now: one Throttled row
 * per (address, account) per window (10 per address), and every sign-in is also remembered in Redis for 30 days. Real login.php, scratch DB.
 * Part A runs without Redis (database fallback); part B starts a private Redis (skipped, said loudly, when redis-server is not available). */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC', config_proxy_hops = 1, config_smtp_host = NULL, config_smtp_provider = NULL WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'tf@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='tf', user_email='tf@example.test', user_type=1, user_status=1, user_role_id=3, user_password='" . password_hash('Correct-Horse-1!', PASSWORD_DEFAULT) . "'");
$u = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO user_settings SET user_id=$u");
$clean = fn() => mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '203.0.113.%' OR log_user_id = $u OR log_type = 'Noise'");
$clean();
// 60 failed passwords for the account from 6 other addresses: the account-wide ceiling is spent (database counter, works without Redis)
for ($i = 0; $i < 60; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='x', log_ip='203.0.113." . (100 + $i % 6) . "', log_user_id=$u"); }
[$web] = itrtStartServer('', ['RIVETIT_REDIS_PORT' => '1'], $root);   // IT-RT9: part A is a Redis-down test: say so, whatever the runner's environment offers
$post = fn(string $ip, string $email = 'tf@example.test') => itrtHttp("http://127.0.0.1:$web/login.php", 'POST', http_build_query(['login' => 1, 'email' => $email, 'password' => 'wrong-password-1']), ["X-Forwarded-For: $ip"]);
$codes = [];
for ($i = 0; $i < 150; $i++) { $codes[] = $post('203.0.113.7')['code']; }
$thr = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='Throttled' AND log_ip='203.0.113.7'"))[0];
itrtOk(count(array_filter($codes, fn($c) => $c === 429)) >= 140, 'A: the flood is refused (429) ' . count(array_filter($codes, fn($c) => $c === 429)) . ' of 150');
itrtOk($thr >= 1 && $thr <= 2, "A: ...and wrote $thr 'Throttled' row(s) for the same address+account (was one per request)");
// a flood that varies the e-mail per request is capped per address
for ($i = 0; $i < 60; $i++) { $post('203.0.113.8', "v$i@example.test"); }
$thr2 = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='Throttled' AND log_ip='203.0.113.8'"))[0];
itrtOk($thr2 <= 10, "A: 60 requests with 60 different e-mails wrote $thr2 'Throttled' rows (cap 10 per address per 5 min)");
$clean();

// B: Redis remembers the sign-in address for 30 days, even when the Success row is long gone from the log window
$redis = rivetitTestStartRedis();
if ($redis === null) {
    echo "SKIP  B: redis-server is not available here; the 30-day Redis address cache was not tested\n";
    mysqli_query($m, "DELETE FROM user_settings WHERE user_id=$u"); mysqli_query($m, "DELETE FROM users WHERE user_id=$u");
    itrtDone();
}
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
$session_ip = '203.0.113.50'; $session_user_agent = 'x'; $session_user_id = $u;
$GLOBALS['session_ip'] = $session_ip; $GLOBALS['session_user_agent'] = 'x'; $GLOBALS['session_user_id'] = $u;
itrtOk(rivetLoginRecognisedIp('tf@example.test', '203.0.113.50') === false, 'B: before any sign-in the address is not recognised');
logAction('Login', 'Success', 'probe sign-in');
itrtOk(rivetLoginRecognisedIp('tf@example.test', '203.0.113.50') === true, 'B: after a successful sign-in the address is recognised');
mysqli_query($m, "DELETE FROM logs WHERE log_user_id = $u");   // the Success row is evicted from the window (the flood scenario)
itrtOk(rivetLoginRecognisedIp('tf@example.test', '203.0.113.50') === true, 'B: ...and STILL recognised with the log row gone (30-day Redis cache)');
itrtOk(rivetLoginRecognisedIp('tf@example.test', '203.0.113.51') === false, 'B: a different address is not recognised');
$ttl = (int) rivetRedisProvider()->client()->ttl(rivetRecognisedKey($u, '203.0.113.50'));
itrtOk($ttl > 29 * 86400, "B: the cache entry lives ~30 days (ttl $ttl s)");
// C: the SSO callbacks wrote one 'Client Login/Failed' row per anonymous GET even with SSO disabled
mysqli_query($m, "UPDATE settings SET config_oidc_enabled = 0 WHERE company_id = 1");
foreach (['/client/login_oidc.php', '/client/login_odoo.php'] as $path) {
    for ($i = 0; $i < 60; $i++) { itrtHttp("http://127.0.0.1:$web$path", 'GET', null, ['X-Forwarded-For: 203.0.113.11', 'X-Forwarded-Proto: https']); }
}
$sso = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Client Login' AND log_action='Failed' AND log_ip='203.0.113.11'"))[0];
itrtOk($sso >= 1 && $sso <= 10, "C: 120 anonymous GETs of the OIDC / Odoo callbacks wrote $sso 'Client Login/Failed' rows (cap 10; was 120)");
mysqli_query($m, "DELETE FROM logs WHERE log_ip = '203.0.113.11'");
$clean();
mysqli_query($m, "DELETE FROM user_settings WHERE user_id=$u"); mysqli_query($m, "DELETE FROM users WHERE user_id=$u");
itrtDone();
