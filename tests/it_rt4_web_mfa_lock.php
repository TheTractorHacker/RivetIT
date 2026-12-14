<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (r3-lockout #1 / #6): the web second-factor step took its per-account lock BEFORE the throttle and held it to the end of the request, so a
 * password holder flooding the step after the 10-code budget was spent made the real user (recognised address, right code) wait out the 3 s lock
 * (429 Retry-After 30). Now the cheap refusal runs without the lock, the lock is released at once when the counters refuse, and a busy lock answers a short
 * "retry" that is not logged as Throttled. The API second-factor step and the web step use the same lock key. Real login.php, scratch DB, no Redis. */
// IT-RT7: this test is about the database counters, so Redis is forced OFF in this process and in the server it starts (a reachable Redis in the environment changed the outcome)
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/plugins/totp/totp.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
$secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC', config_proxy_hops = 1, config_smtp_host = NULL, config_smtp_provider = NULL WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'ml@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='ml', user_email='ml@example.test', user_type=1, user_status=1, user_role_id=3, user_token='$secret', user_password='" . password_hash('Correct-Horse-1!', PASSWORD_DEFAULT) . "'");
$uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO user_settings SET user_id=$uid");
$clean = fn() => mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.51.100.%' OR log_user_id = $uid");
$clean();
// the victim signed in from 198.51.100.5 before: a recognised address
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x', log_ip='198.51.100.5', log_user_id=$uid");
itrtSeedRecognition($m);   // IT-RT11: the recognition table is what the lookup reads
[$web] = itrtStartServer('', ['RIVETIT_REDIS_PORT' => '1'], $root);
$session = function (string $ip) use ($web): array {
    $r = itrtHttp("http://127.0.0.1:$web/login.php", 'POST', http_build_query(['login' => 1, 'email' => 'ml@example.test', 'password' => 'Correct-Horse-1!']), ["X-Forwarded-For: $ip"]);
    preg_match_all('/^Set-Cookie: ([^=]+=[^;]+)/mi', $r['headers'], $cm);
    preg_match('/name=[\'"]pending_mfa_token[\'"][^>]*value=[\'"]([^\'"]+)|value=[\'"]([^\'"]+)[\'"][^>]*name=[\'"]pending_mfa_token/', $r['body'], $tm);
    return [$ip, implode('; ', $cm[1] ?? []), $tm[1] ?: ($tm[2] ?? '')];
};
$victim = $session('198.51.100.5');
$att = [];
for ($i = 0; $i < 40; $i++) { $att[] = $session('198.51.100.' . (100 + $i)); }
// the attacker has already spent the 10-code budget (from another address)
for ($i = 0; $i < 10; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='MFA Failed', log_description='x', log_ip='198.51.100.201', log_user_id=$uid"); }
$mk = fn(array $s, string $code) => ['url' => "http://127.0.0.1:$web/login.php", 'method' => 'POST', 'body' => http_build_query(['mfa_login' => 1, 'pending_mfa_token' => $s[2], 'current_code' => $code]), 'headers' => ["X-Forwarded-For: {$s[0]}", "Cookie: {$s[1]}"]];
$reqs = [];
foreach ($att as $a) { $reqs[] = $mk($a, '123456'); }
$reqs[] = $mk($victim, (string) TokenAuth6238::getTokenCode($secret));   // the victim's correct code, in the middle of the flood
$t0 = microtime(true);
$res = itrtParallel($reqs);
$took = microtime(true) - $t0;
$v = $res[count($res) - 1];
itrtOk($v['code'] === 302, 'the victim (recognised address, correct code) gets through in the middle of the flood: HTTP ' . $v['code'] . ' (was 429 on 2 of 5 tries)');
$codes = array_count_values(array_column(array_slice($res, 0, 40), 'code'));
echo '  attacker responses: ' . json_encode($codes) . sprintf("  batch took %.1fs\n", $took);
itrtOk(($codes[429] ?? 0) === 40, 'every attacker guess is refused (429)');
$thr = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='Throttled' AND log_ip BETWEEN '198.51.100.100' AND '198.51.100.139'"))[0];   // IT-RT10: the attacker range (the old query looked at .200, which nobody uses: always 0)
$perIp = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COALESCE(MAX(c),0) FROM (SELECT COUNT(*) c FROM logs WHERE log_type='Login' AND log_action='Throttled' AND log_ip BETWEEN '198.51.100.100' AND '198.51.100.139' GROUP BY log_ip) t"))[0];
itrtOk($thr >= 1 && $thr <= 2 && $perIp <= 1, "...and the flood from 40 addresses wrote $thr 'Throttled' row(s) in all (IT-RT11: the first row for the account plus ONE summary row per window, not one row per attacker address; at most $perIp per address)");
// the web and the API second-factor steps share one lock key
itrtOk(rivetMfaLockKey(7) === 'apisignin:u7:mfa', 'web lock key == the API gate lock key for the same account (' . rivetMfaLockKey(7) . ')');
$clean(); mysqli_query($m, "DELETE FROM user_settings WHERE user_id=$uid"); mysqli_query($m, "DELETE FROM users WHERE user_id=$uid");
itrtDone();
