<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3: web MFA step with Redis down. (a) 30 parallel wrong codes (30 pending-MFA sessions, password known) all read the same failure count
 * before any wrote a row and checked 11-14 codes against the budget of 10: count/verify/record is now serialised per account. (b) A throttled
 * attempt checked no code, so it writes no 'MFA Failed' row and queues no e-mail (those rows are what the budget counts, so each retry during a
 * lock used to extend it). Real login.php on a scratch DB/config; no Redis (unreachable port). */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_proxy_hops = 1, config_timezone = 'UTC', config_smtp_host = NULL, config_smtp_provider = NULL WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'mb@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='mb', user_email='mb@example.test', user_type=1, user_status=1, user_role_id=3, user_token='JBSWY3DPEHPK3PXP', user_password='" . password_hash('Correct-Horse-1!', PASSWORD_DEFAULT) . "'");
$uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO user_settings SET user_id=$uid");
mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.51.100.%'");
// IT-RT4: Redis forced OFF for the server and this process even when the environment names a reachable one (the per-account Redis limiter would answer 429 after 10 sign-ins)
putenv('RIVETIT_REDIS_PORT=1');
[$web] = itrtStartServer('', ['RIVETIT_REDIS_PORT' => '1'], $root);
$cookies = [];
for ($i = 0; $i < 30; $i++) {
    $ip = '198.51.100.' . (10 + $i);
    $r = itrtHttp("http://127.0.0.1:$web/login.php", 'POST', http_build_query(['login' => 1, 'email' => 'mb@example.test', 'password' => 'Correct-Horse-1!']), ["X-Forwarded-For: $ip"]);
    preg_match_all('/^Set-Cookie: ([^=]+=[^;]+)/mi', $r['headers'], $cm);
    preg_match('/name=[\'"]pending_mfa_token[\'"][^>]*value=[\'"]([^\'"]+)|value=[\'"]([^\'"]+)[\'"][^>]*name=[\'"]pending_mfa_token/', $r['body'], $tm);
    $cookies[$i] = [$ip, implode('; ', $cm[1] ?? []), $tm[1] ?: ($tm[2] ?? '')];
}
$ok = count(array_filter($cookies, fn($c) => $c[1] !== ''));
itrtOk($ok === 30 && str_contains($r['body'], 'current_code') && !in_array('', array_column($cookies, 2), true), "30 pending-MFA sessions opened (password step shows the code form)");
$reqs = [];
foreach ($cookies as [$ip, $ck, $tok]) { $reqs[] = ['url' => "http://127.0.0.1:$web/login.php", 'method' => 'POST', 'body' => http_build_query(['mfa_login' => 1, 'pending_mfa_token' => $tok, 'current_code' => '123456']), 'headers' => ["X-Forwarded-For: $ip", "Cookie: $ck"]]; }
$res = itrtParallel($reqs);
$codes = array_count_values(array_column($res, 'code'));
$fails = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='MFA Failed' AND log_user_id = $uid"))[0];
$thr = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='Throttled' AND log_description LIKE '%mb@example.test%'"))[0];
echo "  codes: " . json_encode($codes) . "  MFA Failed rows: $fails  Throttled rows: $thr\n";
itrtOk($fails <= 10, "no more than the budget of 10 codes were checked in a 30-way burst (MFA Failed rows: $fails)");
itrtOk($fails === 10 && ($codes[429] ?? 0) === 20, 'exactly 10 verified, 20 throttled (429)');
// a retry during the lock writes nothing new
$before = $fails;
itrtHttp("http://127.0.0.1:$web/login.php", 'POST', http_build_query(['mfa_login' => 1, 'pending_mfa_token' => $cookies[0][2], 'current_code' => '123456']), ["X-Forwarded-For: {$cookies[0][0]}", "Cookie: {$cookies[0][1]}"]);
$after = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='MFA Failed' AND log_user_id = $uid"))[0];
itrtOk($after === $before, "a throttled retry writes no 'MFA Failed' row (still $after) so the window does not extend");
mysqli_query($m, "DELETE FROM user_settings WHERE user_id=$uid"); mysqli_query($m, "DELETE FROM users WHERE user_id=$uid"); mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.51.100.%'");
itrtDone();
