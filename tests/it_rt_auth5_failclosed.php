<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/redis_isolation.php';
/* IT-RT-IT-AUTH-5: rivetRateLimit(..., failClosed=true) refuses when Redis is down (RivetCore's RateLimiter::hit() swallows the error and
 * answers "allowed", so the fail-closed flag did nothing). Starts its OWN redis-server on a free port, then stops it. Never the live Redis. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $m) use (&$fails): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fails++; } };
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) explode(':', (string) stream_socket_get_name($sock, false))[1]; fclose($sock);
if ($port === 6380) { exit(2); }
$proc = proc_open(['redis-server', '--port', (string) $port, '--save', '', '--appendonly', 'no', '--bind', '127.0.0.1'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
foreach (['RIVETIT_REDIS_HOST' => '127.0.0.1', 'RIVETIT_REDIS_PORT' => (string) $port] as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; }
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
$GLOBALS['mysqli'] = null;
require_once $root . '/includes/redis_guards.php';
if (!rivetRedisGuardsOn()) { echo "SKIP: RivetCore redis module not available\n"; proc_terminate($proc); exit(77); }   // IT-RT9: 77 = SKIPPED, not passed
$a = [];
for ($i = 0; $i < 4; $i++) { $a[] = rivetRateLimit('it_rt_auth5:t', 3, 60, true)['allowed']; }
$ok($a === [true, true, true, false], 'with Redis up the fail-closed limiter counts normally (3 allowed, 4th refused)');
proc_terminate($proc); proc_close($proc);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
$ok(@fsockopen('127.0.0.1', $port) === false, 'private Redis is stopped');
$closed = rivetRateLimit('it_rt_auth5:down', 3, 60, true);
$open = rivetRateLimit('it_rt_auth5:down2', 3, 60, false);
$ok($closed['allowed'] === false && $closed['retry_after'] > 0, 'Redis down + failClosed=true: refused');
$ok($open['allowed'] === true, 'Redis down + failClosed=false: still allowed (rest of the app keeps its fail-open posture)');
exit($fails === 0 ? 0 : 1);
