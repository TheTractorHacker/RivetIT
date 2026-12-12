<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT12 lane A: the Linux file download no longer locks a valid install key out when its address bucket has spent its failure budget (a neighbour on the same NAT
 * address or /64 used to block a whole fleet's installs): a valid key is still answered (404 here: the file is not hosted in the scratch DB), a failing request is 429.
 * Real api/v1/agent_linux_file.php over HTTP, scratch DB, Redis down. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC', config_proxy_hops = 1, config_module_enable_rmm = 1 WHERE company_id = 1");
mysqli_query($m, "UPDATE endpoint_agent_settings SET enabled = 1 WHERE id = 1");   // the master switch of the RMM module (restored below)
@unlink($root . '/backups/rmm-state/rmm_state.json');   // IT-RT12: a state file left by an earlier test (module off) would answer 503 before the DB switch above is read
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }
$sel = 'abcdef012345'; $hash = str_repeat('ab', 32); $exp = time() + 3600; $name = 'install-linux.sh'; $ver = '1.2.3';
mysqli_query($m, "DELETE FROM endpoint_agent_enrollment_tokens WHERE token_selector = '$sel'");
mysqli_query($m, "INSERT INTO endpoint_agent_enrollment_tokens SET token_selector='$sel', token_hash='$hash', client_id=1, expires_at = NOW() + INTERVAL 1 HOUR");
$cred = "rvdl1.$sel.$exp." . hash_hmac('sha256', implode('|', ['rivetit-linux-dl', 'v1', $sel, $name, $ver, (string) $exp]), $hash);
[$web] = itrtStartServer('', ['RIVETIT_REDIS_PORT' => '1', 'RIVETIT_RL_LOCAL_DIR' => $base], $root);
$get = fn(string $ip, string $key) => itrtHttp("http://127.0.0.1:$web/api/v1/agent_linux_file?name=$name&version=$ver", 'GET', null, ["X-Forwarded-For: $ip", "X-Install-Key: $key"]);
$bad = 'rvdl1.' . $sel . '.' . $exp . '.' . str_repeat('0', 64);
$codes = []; for ($i = 0; $i < 12; $i++) { $codes[] = $get('203.0.113.50', $bad)['code']; }
itrtOk(in_array(429, $codes, true) && $codes[0] === 401, 'A1: 12 bad keys from one address: 401s, then 429 (' . implode(',', $codes) . ')');
$r = $get('203.0.113.50', $bad);
itrtOk($r['code'] === 429, 'A2: a failing request from the spent bucket is refused (429)');
$r = $get('203.0.113.50', $cred);
itrtOk($r['code'] === 404, 'A3: a VALID key from the same spent bucket is NOT refused: it gets past the failure budget (' . $r['code'] . ' ' . substr($r['body'], 0, 60) . '; 404 = valid key, file not hosted; it was 429)');
$r = $get('198.51.100.60', $cred);
itrtOk($r['code'] === 404, 'A4: a valid key from another address is unaffected (' . $r['code'] . ')');
mysqli_query($m, "DELETE FROM endpoint_agent_enrollment_tokens WHERE token_selector = '$sel'");
mysqli_query($m, "UPDATE endpoint_agent_settings SET enabled = 0 WHERE id = 1");
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }
itrtDone();
