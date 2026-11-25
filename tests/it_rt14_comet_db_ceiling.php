<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT14 lane A: comet_webhook.php had no limit once Redis was down and the source's local slice was full (X-Comet-Secret guessing). Now every wrong attempt is a
 * 'Comet Webhook'/'Failed' log row and an address bucket with 30 of them in 10 minutes is refused (429), whatever the local counters say. Scratch DB, Redis off. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'Comet Webhook'");
mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category = 'Webhook'");
foreach ((array) glob(rtrim((string) getenv('RIVETIT_RL_LOCAL_DIR'), '/') . '/rivetit-rl-*/*.rl') as $f) { @unlink($f); }
for ($i = 0; $i < 40; $i++) { rivetRateLimitLocal('portal_reset:acct:' . hash('sha256', 'f' . $i), 5, 3600, false, '127.0.0.1'); }   // the source's own slice is full: the local counter answers allowed
$router = sys_get_temp_dir() . '/rt14_comet_router_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($router, "<?php require " . var_export($root . '/tests/support/redis_isolation.php', true) . "; if (parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/comet_webhook.php') { require " . var_export($root . '/comet_webhook.php', true) . "; return true; } return false;");
register_shutdown_function(static function () use ($router): void { @unlink($router); });
[$port, $proc] = itrtStartServer($router, ['RIVETIT_RL_LOCAL_DIR' => (string) getenv('RIVETIT_RL_LOCAL_DIR')], $root);
$codes = [];
for ($i = 0; $i < 45; $i++) { $codes[] = itrtHttp("http://127.0.0.1:$port/comet_webhook.php", 'POST', '{}', ['Content-Type: application/json', 'X-Comet-Secret: wrong' . $i])['code']; }
$first = array_search(429, $codes, true);
itrtOk($first !== false && $first <= 31, 'C1: wrong secrets are refused with 429 from attempt ' . ($first === false ? 'never' : $first + 1) . ' although the local slice is full (' . implode(',', array_slice($codes, 28, 6)) . ')');
$rows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Comet Webhook' AND log_action='Failed'"))[0];
$app = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM app_logs WHERE app_log_category='Webhook'"))[0];
itrtOk($rows >= 25 && $rows <= 30, "C2: the failures are database rows, capped at 30 per bucket ($rows)");
itrtOk($app === 1, "C3: ONE application-log warning for the whole burst ($app; it was one per request)");
@proc_terminate($proc);
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'Comet Webhook'"); mysqli_query($m, "DELETE FROM app_logs WHERE app_log_category = 'Webhook'");
itrtDone();
