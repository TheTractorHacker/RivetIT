<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT15 lane A: comet_webhook.php counted wrong secrets per EXACT address (an IPv6 client rotating interface ids inside its /64 had a fresh 30-guess budget per address) and skipped the
 * database count whenever Redis answered. Now the counters are per address bucket and the database count is always applied. Scratch DB + a private Redis (Redis UP), then Redis flushed. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$redis = function_exists('rivetitTestStartRedis') ? rivetitTestStartRedis() : null;
if ($redis === null) { echo "SKIP  it_rt15_comet_bucket_db: no redis-server available\n"; exit(77); }
$m = itrtDb();
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'Comet Webhook'");
$router = sys_get_temp_dir() . '/rt15_comet_router_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($router, "<?php if (isset(\$_SERVER['HTTP_X_TEST_IP'])) { \$_SERVER['REMOTE_ADDR'] = \$_SERVER['HTTP_X_TEST_IP']; } require " . var_export($root . '/tests/support/redis_isolation.php', true) . "; if (parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/comet_webhook.php') { require " . var_export($root . '/comet_webhook.php', true) . "; return true; } return false;");
register_shutdown_function(static function () use ($router): void { @unlink($router); });
[$port, $proc] = itrtStartServer($router, $redis['env'], $root);
$post = static fn(string $ip, string $secret): int => itrtHttp("http://127.0.0.1:$port/comet_webhook.php", 'POST', '{}', ['Content-Type: application/json', 'X-Comet-Secret: ' . $secret, 'X-Test-Ip: ' . $ip])['code'];
$codes = [];
for ($i = 0; $i < 45; $i++) { $codes[] = $post('2001:db8:15:1:' . dechex(0x100 + $i) . '::7', 'wrong' . $i); }   // 45 DIFFERENT addresses of one /64, Redis answering
$first = array_search(429, $codes, true);
itrtOk($first !== false && $first <= 31, 'C1: Redis UP: rotating addresses inside one /64 share ONE 30-guess budget (first 429 at attempt ' . ($first === false ? 'never' : $first + 1) . ')');
itrtOk($post('2001:db8:15:1:ffff::9', 'wrong-again') === 429, 'C2: another address of the same /64 is refused too');
itrtOk($post('2001:db8:15:2::1', 'wrong-other') === 401, 'C3: a different /64 still has its own budget (401, not 429)');
// the database count is applied even though Redis answers: wipe Redis, the rows still block the bucket
(new Predis\Client(['host' => '127.0.0.1', 'port' => (int) $redis['port']]))->flushall();
itrtOk($post('2001:db8:15:1:abcd::1', 'wrong-after-flush') === 429, 'C4: Redis counters wiped (Redis still answering): the database rows alone refuse the bucket');
@proc_terminate($proc);
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'Comet Webhook'");
itrtDone();
