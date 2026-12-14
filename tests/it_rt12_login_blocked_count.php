<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT12 lane A: a blocked address's repeated POSTs to login.php are counted into the ONE 'Blocked' row per bucket per window ("at least N refused in this window"): it used to
 * carry no count (no description was passed, so the dedupe never noted the repeats). Real login.php, scratch DB, Redis down. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC', config_proxy_hops = 1, config_login_key_required = 0 WHERE company_id = 1");
$ip = '203.0.113.88';
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }
mysqli_query($m, "DELETE FROM logs WHERE log_ip = '$ip'");
for ($i = 0; $i < 20; $i++) { mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Failed', log_description='Failed login attempt using x$i@r12.test', log_ip='$ip'"); }
[$web] = itrtStartServer('', ['RIVETIT_REDIS_PORT' => '1', 'RIVETIT_RL_LOCAL_DIR' => $base], $root);
$codes = [];
for ($i = 0; $i < 6; $i++) { $codes[] = itrtHttp("http://127.0.0.1:$web/login.php", 'POST', http_build_query(['login' => 1, 'email' => 'nobody@r12.test', 'password' => 'x']), ["X-Forwarded-For: $ip"])['code']; }
itrtOk($codes === [429, 429, 429, 429, 429, 429], 'A1: the blocked address is refused with 429 (' . implode(',', $codes) . ')');
$rows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Login' AND log_action='Blocked' AND log_ip='$ip'"))[0];
$desc = (string) (mysqli_fetch_row(mysqli_query($m, "SELECT log_description FROM logs WHERE log_type='Login' AND log_action='Blocked' AND log_ip='$ip' ORDER BY log_id DESC LIMIT 1"))[0] ?? '');
itrtOk($rows === 1, "A2: still ONE 'Blocked' row for the window ($rows)");
itrtOk((bool) preg_match('/\(at least (\d+) refused in this window\)/', $desc, $mm) && (int) $mm[1] >= 4, 'A3: that row says how many were refused (' . $desc . ')');
mysqli_query($m, "DELETE FROM logs WHERE log_ip = '$ip'");
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }
itrtDone();
