<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * RR2-3b / RR4-9: no test may reach the LIVE Redis (127.0.0.1:6380). Detecting "this file starts php / touches Redis" by pattern misses wrapper
 * launchers, backticks, binaries in variables, multi-line exec and in-process loads of functions.php / rmm_bootstrap.php, so the rule is
 * structural instead:
 *   - EVERY PHP file under tests/ requires tests/support/test_bootstrap.php (-> redis_isolation.php) as its first statement (after the
 *     opening tag, declare() and namespace), except the explicit allow-list below;
 *   - every .sh that runs php / redis-server / node sources tests/support/test_env.sh (or sets RIVETIT_REDIS_PORT itself);
 *   - every .js / .mjs that spawns php / redis-server / node sets RIVETIT_REDIS_PORT.
 * Also proves the helper itself: refuses the live default in every spelling, defaults to an unreachable port.
 */
$root = dirname(__DIR__);
$f = 0;
$ok = static function (bool $c, string $m) use (&$f): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };

// The allow-list: helpers/mocks that are only ever loaded BY a test or run inside a server a test starts, the fixtures and the QA harness.
// Nothing else is exempt.
// tests/drill/ runs only on a throwaway GitHub runner as root, against the server it has just installed (with that server's own Redis).
$exemptDirs = ['/tests/support/', '/tests/mock/', '/tests/qa/', '/tests/fixtures/', '/tests/drill/'];
$comment = '(?:\s*(?:/\*.*?\*/|//[^\n]*\n|#(?!\[)[^\n]*\n))*\s*';
$first = '~\A(?:#![^\n]*\n)?<\?php' . $comment . '(?:declare\s*\([^)]*\)\s*;' . $comment . ')?(?:namespace\s+[\w\\\\]+\s*;' . $comment . ')?require(?:_once)?\s+[^;]*support/test_bootstrap\.php[\'"]\s*;~s';
$phpCount = 0; $shCount = 0; $jsCount = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/tests', FilesystemIterator::SKIP_DOTS));
$files = [];
foreach ($it as $file) { $files[] = $file->getPathname(); }
sort($files);
foreach ($files as $p) {
    $rel = substr($p, strlen($root));
    foreach ($exemptDirs as $d) { if (str_starts_with($rel, $d)) { continue 2; } }
    $src = (string) file_get_contents($p);
    if (str_ends_with($p, '.php')) {
        $phpCount++;
        $ok(preg_match($first, $src) === 1, "$rel requires support/test_bootstrap.php as its first statement");
    } elseif (str_ends_with($p, '.sh')) {
        $body = implode("\n", array_filter(explode("\n", $src), static fn (string $l): bool => !str_starts_with(ltrim($l), '#')));
        if (preg_match('~(^|[\s;&|(`"\'=])(php[0-9.]*|redis-server|node(js)?)(\s|$)~m', $body)) {
            $shCount++;
            $ok(str_contains($src, 'support/test_env.sh') || str_contains($src, 'RIVETIT_REDIS_PORT'), "$rel runs php/redis/node and sets the isolation env");
        }
    } elseif (preg_match('~\.(m?js)$~', $p) && preg_match('~(spawn|exec|execFile)(Sync)?\s*\(\s*[\'"`](php|redis-server|node)~', $src)) {
        $jsCount++;
        $ok(str_contains($src, 'RIVETIT_REDIS_PORT'), "$rel spawns php/redis/node and sets RIVETIT_REDIS_PORT");
    }
}
$ok($phpCount >= 200, "scan covered $phpCount PHP test files");
$ok($shCount >= 8, "scan covered $shCount launching shell tests");
$ok(is_file($root . '/tests/support/test_env.sh'), 'tests/support/test_env.sh exists');
$ok(str_contains((string) file_get_contents($root . '/tests/support/test_bootstrap.php'), 'redis_isolation.php'), 'the bootstrap loads redis_isolation.php');
// the scan sees the misses the review named: these two used to load the app without the helper
foreach (['tests/compliance_framework.php', 'tests/rmm_asset_moved.php'] as $named) {
    $ok(preg_match($first, (string) file_get_contents($root . '/' . $named)) === 1, "$named (was a RR3 miss) now requires the bootstrap first");
}
// negative control: the matcher rejects a file without it, one that loads it late, and one that only mentions it in a comment
$ok(preg_match($first, "<?php\ndeclare(strict_types=1);\nrequire __DIR__ . '/x.php';\n") === 0, 'matcher: no bootstrap -> not accepted');
$ok(preg_match($first, "<?php\n\$a = 1;\nrequire_once __DIR__ . '/support/test_bootstrap.php';\n") === 0, 'matcher: loaded after other code -> not accepted');
$ok(preg_match($first, "<?php\n// require_once __DIR__ . '/support/test_bootstrap.php';\n\$a = 1;\n") === 0, 'matcher: only in a comment -> not accepted');
$ok(preg_match($first, "<?php\ndeclare(strict_types=1);\n/* c */\nnamespace T;\nrequire_once __DIR__ . '/support/test_bootstrap.php';\n") === 1, 'matcher: after declare + namespace -> accepted');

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
// the php -S routers / mocks (exempt from the first-statement rule: they run inside a server a test starts) still load the helper:
foreach (['tests/support/oidc_router.php', 'tests/browser/employee_portal_i32_router.php'] as $r) { $ok(str_contains((string) file_get_contents($root . '/' . $r), 'redis_isolation.php'), "$r (php -S router) loads the helper"); }

echo $f === 0 ? "ALL PASS\n" : "$f FAILED\n";
exit($f === 0 ? 0 : 1);
