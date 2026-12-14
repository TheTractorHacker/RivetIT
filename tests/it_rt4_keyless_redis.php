<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (r3-lockout #5 / reg-api #43): with the hidden login key required, web attempts that never presented the key spent the Redis per-account bucket
 * (login:acct, 60 / 5 min), so strangers without the key could lock key-holding agents out of the web from a new network (Redis up only; the DB rows carry
 * user id 0). Keyless attempts now spend the per-address buckets only. Real login.php, scratch DB, private Redis (skipped, loudly, when not available). */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$redis = rivetitTestStartRedis();
if ($redis === null) { echo "SKIP  redis-server is not available here; the keyless-vs-Redis-bucket test did not run\n"; exit(77); }   // IT-RT9: 77 = SKIPPED, not passed
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 1, config_login_key_secret = 'S3cretKey', config_timezone = 'UTC', config_proxy_hops = 1, config_smtp_host = NULL, config_smtp_provider = NULL WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email = 'kr@example.test'");
mysqli_query($m, "INSERT INTO users SET user_name='kr', user_email='kr@example.test', user_type=1, user_status=1, user_role_id=3, user_password='" . password_hash('Correct-Horse-1!', PASSWORD_DEFAULT) . "'");
$uid = (int) mysqli_insert_id($m);
mysqli_query($m, "INSERT INTO user_settings SET user_id=$uid");
mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '203.0.113.%'");
[$web] = itrtStartServer('', [], $root);
$post = fn(string $ip, string $pw, bool $key) => itrtHttp("http://127.0.0.1:$web/login.php" . ($key ? '?key=S3cretKey' : ''), 'POST', http_build_query(['login' => 1, 'email' => 'kr@example.test', 'password' => $pw]), ["X-Forwarded-For: $ip"]);
$codes = [];
for ($a = 0; $a < 7; $a++) { for ($i = 0; $i < 9; $i++) { $codes[] = $post('203.0.113.' . (10 + $a), 'wrong-guess-1', false)['code']; } }
echo '  63 keyless POSTs: ' . json_encode(array_count_values($codes)) . "\n";
mysqli_query($m, "UPDATE settings SET config_login_key_secret = 'S3cretKey' WHERE company_id = 1");
$r = $post('203.0.113.99', 'Correct-Horse-1!', true);
itrtOk($r['code'] !== 429, 'the agent WITH the key and the correct password from a new network is not locked out by the keyless flood (HTTP ' . $r['code'] . '; was 429)');
// the per-address bucket still stops the flooding address itself
$c = [];
for ($i = 0; $i < 40; $i++) { $c[] = $post('203.0.113.60', 'wrong-guess-1', false)['code']; }
itrtOk(in_array(429, $c, true), 'a keyless flood from ONE address is still refused (per-address bucket / address lockout)');
mysqli_query($m, "DELETE FROM user_settings WHERE user_id=$uid"); mysqli_query($m, "DELETE FROM users WHERE user_id = $uid"); mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '203.0.113.%'");
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_login_key_secret = NULL WHERE company_id = 1");
itrtDone();
