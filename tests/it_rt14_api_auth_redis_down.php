<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT14 lane A (Info): with Redis down POST /api/v1/auth was refused 429 on the FIRST request (api_rate_limit(..., fail_closed=true) with no local fallback), a recognised owner's
 * too, contradicting the release note. Now a local burst counter counts and the database-counted gate in auth.php is the limit. Scratch DB, Redis off, real HTTP. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%r14auth%'");
foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/rivetit-rl-*/*.rl') as $f) { @unlink($f); }
[$port] = itrtStartServer($root . '/tests/support/oidc_router.php', ['RIVETIT_RL_LOCAL_DIR' => (string) getenv('RIVETIT_RL_LOCAL_DIR')], $root);
$post = fn() => itrtHttp("http://127.0.0.1:$port/api/v1/auth", 'POST', json_encode(['username' => 'nobody@r14auth.test', 'password' => 'wrong-pass-1']), ['Content-Type: application/json']);
$c = []; for ($i = 0; $i < 3; $i++) { $c[] = $post()['code']; }
itrtOk(!in_array(429, $c, true), 'A1: the first sign-in requests with Redis down are answered (not 429): ' . implode(',', $c));
$c2 = []; for ($i = 0; $i < 40; $i++) { $c2[] = $post()['code']; }
itrtOk(in_array(429, $c2, true), 'A2: the burst is still limited (local counter and database gate): 429 appears (' . implode(',', array_unique($c2)) . ')');
mysqli_query($m, "DELETE FROM logs WHERE log_description LIKE '%r14auth%' OR log_type IN ('API Login')");
itrtDone();
