<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * RR2-3b: every PHP test file / router under tests/ that starts a php process (php -S, proc_open/exec/shell_exec/passthru/popen/system of php
 * or PHP_BINARY), or is itself a `php -S` router/mock, or touches the Redis helpers, must load tests/support/redis_isolation.php,
 * so nothing reaches the LIVE Redis (127.0.0.1:6380). Also proves the helper itself: refuses the live default, defaults to an unreachable port.
 * A file that truly never loads app code may opt out with the marker `redis-isolation: not-applicable` (none do today).
 */
$root = dirname(__DIR__);
$f = 0;
$ok = static function (bool $c, string $m) use (&$f): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };

$launch = '~(php[0-9.]*[\'"]?\s*,?\s*[\'"]?-S\b|\[\s*PHP_BINARY\b|(proc_open|exec|shell_exec|passthru|popen|system)\s*\([^;]*((?<![.\w])php\b|PHP_BINARY)|php\s+-S\s|redis_functions\.php|RedisSettings|rivetRateLimit|new\s+(\\\\?Predis\\\\)?Client)~';
$count = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/tests', FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $p = $file->getPathname();
    if (!str_ends_with($p, '.php') || str_contains($p, '/tests/qa/') || $p === __FILE__ || str_ends_with($p, '/support/redis_isolation.php')) {
        continue;
    }
    $src = (string) file_get_contents($p);
    if (!preg_match($launch, $src)) {
        continue;
    }
    $count++;
    $rel = substr($p, strlen($root) + 1);
    $ok(str_contains($src, 'redis_isolation.php') || str_contains($src, 'redis-isolation: not-applicable'), "$rel loads redis_isolation.php");
}
$ok($count >= 25, "scan covered $count launching/redis-touching files");

// The helper: refusal and the unreachable default, run in a clean child each time.
$helper = $root . '/tests/support/redis_isolation.php';
$run = static function (array $env) use ($helper): array {
    $code = 'require ' . var_export($helper, true) . '; echo getenv("RIVETIT_REDIS_HOST"), ":", getenv("RIVETIT_REDIS_PORT");';
    $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + ['PATH' => (string) getenv('PATH')]);
    $out = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);

    return [trim($out), proc_close($p)];
};
[$o, $rc] = $run([]);
$ok($rc === 0 && $o === '127.0.0.1:1', "no target given -> unreachable 127.0.0.1:1 ($o)");
[$o, $rc] = $run(['RIVETIT_REDIS_PORT' => '6380']);
$ok($rc === 2, 'explicit live port 6380 -> refused (exit 2)');
[$o, $rc] = $run(['RIVETIT_REDIS_HOST' => 'localhost', 'RIVETIT_REDIS_PORT' => '6380']);
$ok($rc === 2, 'localhost:6380 -> refused');
// RR4-8: every spelling of a loopback / unspecified / v4-mapped host is the live Redis on port 6380
foreach (['0.0.0.0', '127.1', '127.0.0.2', 'localhost.', 'LOCALHOST', 'ip6-localhost', 'ip6-loopback', '::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:0.0.0.0', '2130706433', '0x7f.1', '017700000001', '0', '::', '[::1]', '::1', 'foo.localhost', '/run/redis/redis.sock', 'unix:///run/redis/redis.sock'] as $h) {
    [$o, $rc] = $run(['RIVETIT_REDIS_HOST' => $h, 'RIVETIT_REDIS_PORT' => '6380']);
    $ok($rc === 2, "host '$h' + port 6380 -> refused");
}
foreach (['10.1.2.3', '8.8.8.8', '::ffff:8.8.8.8', '2001:db8::1', '256.1.1.1'] as $h) {
    [$o, $rc] = $run(['RIVETIT_REDIS_HOST' => $h, 'RIVETIT_REDIS_PORT' => '6380']);
    $ok($rc === 0, "host '$h' (not loopback) is not mistaken for the live Redis");
}
foreach (['0.0.0.0', '127.1', '2130706433', '::ffff:127.0.0.1'] as $h) {
    [$o, $rc] = $run(['RIVETIT_REDIS_HOST' => $h, 'RIVETIT_REDIS_PORT' => '45123']);
    $ok($rc === 0 && $o === "$h:45123", "host '$h' on a private port is allowed");
}
[$o, $rc] = $run(['RIVETIT_REDIS_PORT' => '45123']);
$ok($rc === 0 && $o === '127.0.0.1:45123', 'explicit private port is kept');
// the OIDC router (the RR2-3 miss) is covered:
$ok(str_contains((string) file_get_contents($root . '/tests/support/oidc_router.php'), 'redis_isolation.php'), 'oidc_router.php (php -S router) loads the helper');

echo $f === 0 ? "ALL PASS\n" : "$f FAILED\n";
exit($f === 0 ? 0 : 1);
