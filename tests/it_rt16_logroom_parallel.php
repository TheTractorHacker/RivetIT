<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT16 lane A: rivetLogRoom's lock was a ZERO wait with Redis down, so a request that met a parallel one from the same address bucket wrote no row and was not counted: the
 * endpoints whose brake IS these rows (Comet webhook, integration token) let through about as many guesses as the attacker had parallel connections. Now the lock waits (one
 * second). 24 parallel failures from ONE bucket against a cap of 10 rows; Redis down; real PHP server, scratch DB. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'RT16 Par'");
$router = sys_get_temp_dir() . '/rt16_par_router_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($router, "<?php define('FROM_API', 1); require " . var_export($root . '/tests/support/redis_isolation.php', true) . "; \$_SERVER['REMOTE_ADDR'] = \$_SERVER['HTTP_X_TEST_IP'] ?? '198.18.16.1'; require " . var_export($root . '/config.php', true) . "; require " . var_export($root . '/functions.php', true) . "; require " . var_export($root . '/includes/redis_guards.php', true) . ";
\$GLOBALS['session_ip'] = \$_SERVER['REMOTE_ADDR']; \$GLOBALS['session_user_id'] = 0; \$GLOBALS['session_user_agent'] = 'x';
\$ok = rivetLogRoom(\$mysqli, 'RT16 Par', 'Failed', \$_SERVER['REMOTE_ADDR'], 10, 300, null, 4000); if (\$ok) { logAction('RT16 Par', 'Failed', 'guess'); usleep(20000); } echo \$ok ? 'row' : 'none';");
register_shutdown_function(static function () use ($router): void { @unlink($router); });
[$port, $proc] = itrtStartServer($router, ['RIVETIT_RL_LOCAL_DIR' => (string) getenv('RIVETIT_RL_LOCAL_DIR')], $root);
$reqs = [];
for ($i = 0; $i < 24; $i++) { $reqs[] = ['url' => "http://127.0.0.1:$port/x", 'method' => 'GET', 'headers' => ['X-Test-Ip: 198.18.16.1']]; }
$res = itrtParallel($reqs);
$rows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type = 'RT16 Par'"))[0];
$won = count(array_filter($res, fn($r) => $r['body'] === 'row'));
itrtOk($rows === 10 && $won === 10, "P1: 24 parallel failures from one bucket with a cap of 10: exactly 10 rows are written and counted (rows $rows, granted $won; before: 9 or fewer)");
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'RT16 Par'");
@proc_terminate($proc);
itrtDone();
