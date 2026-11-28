<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT16 lane A: comet_webhook.php. (1) a neighbour in the Comet server's /64 that spends the bucket's 30 wrong secrets no longer refuses the server's CORRECT deliveries (the exact address
 * that delivered before is a known sender); an unknown address with the correct secret is still refused (no oracle). (2) once 3000 'Failed' rows exist across all addresses (the room that
 * made the per-bucket brake blind for fresh buckets) an unknown address is refused before its secret is compared, so guessing from fresh buckets is not free. Real handler over HTTP,
 * scratch DB, Redis unreachable (database brake only). */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$secret = 'rt16-correct-secret-value-0123456789';
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC', config_comet_webhook_secret = '" . mysqli_real_escape_string($m, encryptSetting($secret)) . "' WHERE company_id = 1");
$clean = fn() => mysqli_query($m, "DELETE FROM logs WHERE log_type = 'Comet Webhook'");
$clean();
$router = sys_get_temp_dir() . '/rt16_comet_router_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($router, "<?php if (isset(\$_SERVER['HTTP_X_TEST_IP'])) { \$_SERVER['REMOTE_ADDR'] = \$_SERVER['HTTP_X_TEST_IP']; } require " . var_export($root . '/tests/support/redis_isolation.php', true) . "; if (parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/comet_webhook.php') { require " . var_export($root . '/comet_webhook.php', true) . "; return true; } return false;");
register_shutdown_function(static function () use ($router): void { @unlink($router); });
[$port, $proc] = itrtStartServer($router, [], $root);
$post = static fn(string $ip, string $sec): int => itrtHttp("http://127.0.0.1:$port/comet_webhook.php", 'POST', '{"Type":1}', ['Content-Type: application/json', 'X-Comet-Secret: ' . $sec, 'X-Test-Ip: ' . $ip])['code'];
$server = '2001:db8:16:1::10';
itrtOk($post($server, $secret) === 200, 'K1: the Comet server delivers with the correct secret (200) and becomes a known sender');
$rows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type = 'Comet Webhook' AND log_action = 'Accepted'"))[0];
$post($server, $secret);
$rows2 = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type = 'Comet Webhook' AND log_action = 'Accepted'"))[0];
itrtOk($rows === 1 && $rows2 === 1, "K1b: one 'Accepted' row per address per day ($rows, $rows2)");
for ($i = 0; $i < 33; $i++) { $post('2001:db8:16:1::' . dechex(0x500 + $i), 'wrong' . $i); }   // a neighbour in the same /64
itrtOk($post('2001:db8:16:1::ffff', 'wrong-again') === 429, 'K2: the neighbour has spent the /64: another wrong secret is refused (429)');
itrtOk($post($server, $secret) === 200, 'K3: the known Comet server with the CORRECT secret is still answered (200) (before: 429 for 10 minutes)');
itrtOk($post('2001:db8:16:1::9999', $secret) === 429, 'K4: an UNKNOWN address of that /64 with the correct secret is refused (no oracle)');
itrtOk($post($server, 'wrong-from-known') === 429, 'K5: a known sender\'s WRONG secret is refused like anybody\'s');
// flood across all addresses
$clean();
$post($server, $secret);
$vals = [];
for ($i = 0; $i < 3000; $i++) { $vals[] = "('Comet Webhook','Failed','Wrong or missing X-Comet-Secret','2001:db8:16:" . dechex(0x1000 + $i) . "::1',0,UTC_TIMESTAMP())"; }
mysqli_query($m, "INSERT INTO logs (log_type,log_action,log_description,log_ip,log_user_id,log_created_at) VALUES " . implode(',', $vals));
itrtOk($post('198.18.16.200', 'a-guess') === 429, 'F1: all-addresses room spent: a fresh unknown address is refused BEFORE its guess is compared (429, not 401)');
itrtOk($post('198.18.16.201', $secret) === 429, 'F2: and a correct secret from a fresh unknown address is refused too (no guess is free, no oracle)');
itrtOk($post($server, $secret) === 200, 'F3: the known sender is still answered during the flood (200)');
$clean();
@proc_terminate($proc);
itrtDone();
