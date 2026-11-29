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
$clean(); mysqli_query($m, "DELETE FROM chat_kv WHERE kv_key LIKE 'cks:%'");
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
// IT-RT17: the all-addresses "flood" rule is gone: 3000 failure rows from other buckets no longer refuse an unknown address's correct secret (a distributed flood could refuse every new Comet server on demand)
$clean();
$post($server, $secret);
$vals = [];
for ($i = 0; $i < 3000; $i++) { $vals[] = "('Comet Webhook','Failed','Wrong or missing X-Comet-Secret','2001:db8:16:" . dechex(0x1000 + $i) . "::1',0,UTC_TIMESTAMP())"; }
mysqli_query($m, "INSERT INTO logs (log_type,log_action,log_description,log_ip,log_user_id,log_created_at) VALUES " . implode(',', $vals));
itrtOk($post('198.18.16.200', 'a-guess') === 401, 'F1: 3000 failures elsewhere: a fresh address\'s wrong secret is still compared (401)');
itrtOk($post('198.18.16.201', $secret) === 200, 'F2: and a NEW Comet server (unknown address) with the correct secret is answered during the flood (200; before: 429 install-wide on demand)');
itrtOk($post($server, $secret) === 200, 'F3: the known sender is still answered during the flood (200)');
// IT-RT17: no anonymous request scans the logs table for the known sender: it is a chat_kv primary-key row
$clean(); mysqli_query($m, "DELETE FROM chat_kv WHERE kv_key LIKE 'cks:%'");
$post($server, $secret);
$cnt = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM chat_kv WHERE kv_key LIKE 'cks:%'"))[0];
itrtOk($cnt === 1, "S1: the correct secret creates ONE known-sender row (got $cnt)");
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'Comet Webhook'");   // no 'Accepted' log rows at all: the store alone decides
for ($i = 0; $i < 33; $i++) { $post('2001:db8:16:1::' . dechex(0x700 + $i), 'wrong' . $i); }
itrtOk($post($server, $secret) === 200, 'S2: known sender recognised from the store alone (no Accepted log rows, no logs scan)');
// IT-RT17: pre-store installs: a correct secret from an address with only an 'Accepted' LOG row (the old record) is honoured once and moved into the store
mysqli_query($m, "DELETE FROM chat_kv WHERE kv_key LIKE 'cks:%'");
mysqli_query($m, "INSERT INTO logs (log_type,log_action,log_description,log_ip,log_user_id,log_created_at) VALUES ('Comet Webhook','Accepted','Webhook accepted from $server','$server',0,UTC_TIMESTAMP())");
itrtOk($post($server, $secret) === 200, 'S3: an address that is only in the OLD Accepted log rows is still a known sender behind a blocked bucket (200)');
$cnt = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM chat_kv WHERE kv_key LIKE 'cks:%'"))[0];
itrtOk($cnt === 1, 'S3b: ...and was moved into the store');
// IT-RT17: a co-tenant of the known server's EXACT address cannot guess without limit and without a trace: 30 wrong secrets from that address used up its own budget, then even the correct secret is refused
$clean(); mysqli_query($m, "DELETE FROM chat_kv WHERE kv_key LIKE 'cks:%'");
$known2 = '203.0.113.77';
$post($known2, $secret);
for ($i = 0; $i < 20; $i++) { $post($known2, 'g' . $i); }
for ($i = 0; $i < 40; $i++) { $post($known2, 'h' . $i); }
itrtOk($post($known2, $secret) === 429, 'O1: after 30+ wrong secrets from the known sender\'s own address its CORRECT secret is refused (no unlimited, unlogged oracle; before: 200)');
$post('203.0.113.78', $secret);
itrtOk($post('203.0.113.78', $secret) === 200, 'O2: a different known address is unaffected');
// the store is bounded: 450 rows -> trimmed
$vals = [];
for ($i = 0; $i < 450; $i++) { $vals[] = "('cks:" . sprintf('%040d', $i) . "', '{}', NOW() - INTERVAL 1 DAY)"; }
mysqli_query($m, "INSERT INTO chat_kv (kv_key, kv_value, kv_updated_at) VALUES " . implode(',', $vals));
$post('203.0.113.79', $secret);
$cnt = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM chat_kv WHERE kv_key LIKE 'cks:%'"))[0];
itrtOk($cnt <= 400, "B1: the known-sender store stays bounded ($cnt rows)");
mysqli_query($m, "DELETE FROM chat_kv WHERE kv_key LIKE 'cks:%'");
$clean();
@proc_terminate($proc);
itrtDone();
