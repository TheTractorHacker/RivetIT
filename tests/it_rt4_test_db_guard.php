<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT4 (#91, #94): the host-DB guard runs for EVERY test that opens a database, and every helper a test requires is tracked in git.
 * No database needed: the guard is exercised in child php processes (no connection is ever made to the host server). */
$root = dirname(__DIR__);
$f = 0;
$ok = static function (bool $c, string $m) use (&$f): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$boot = $root . '/tests/support/test_bootstrap.php';
$hostIni = file_exists('/run/mysqld/mysqld.sock') ? '/run/mysqld/mysqld.sock' : '/tmp/mysql.sock';   // what php.ini's default socket would be on the host
$probe = static function (array $env, string $extra = '') use ($boot, $hostIni): array {
    $e = array_merge(['PATH' => (string) getenv('PATH'), 'RIVETIT_REDIS_PORT' => '1', 'RIVETIT_KEYFILE' => sys_get_temp_dir() . '/rt4guard-scratch-keys.json'], $env);   // IT-RT17: a database test run needs a scratch key path (never opened here)
    $code = 'require ' . var_export($boot, true) . '; echo "default_socket=", ini_get("mysqli.default_socket"), "\n";' . $extra;
    $p = proc_open([PHP_BINARY, '-d', 'mysqli.default_socket=' . $hostIni, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $e);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);

    return [proc_close($p), $out];
};
$priv = sys_get_temp_dir() . '/rt4guard_' . bin2hex(random_bytes(3)) . '.sock';
@touch($priv);
$db = ['RIVETIT_TEST_DB' => '1', 'RIVETIT_TEST_DB_NAME' => 'x_scratch'];
// IT-RT5: the guard only recognises a host socket that EXISTS (a missing one just fails to connect). A box without /run/mysqld/mysqld.sock (CI, a container)
// has no host server to protect, so the two "is the host" probes are skipped there, with a message, instead of failing falsely.
// A box without a host server can stand one in at /tmp/mysql.sock (also on the guard's list): the guard only looks, it never connects.
$hostSock = file_exists('/run/mysqld/mysqld.sock') ? '/run/mysqld/mysqld.sock' : '/tmp/mysql.sock';
$hasHostSock = file_exists($hostSock);
if ($hasHostSock) {
    [$rc, $o] = $probe($db + ['RIVETIT_TEST_DB_SOCK' => $hostSock]);
    $ok($rc === 2 && str_contains($o, "host's database server"), 'RIVETIT_TEST_DB=1 with the host socket: every test exits 2 at the bootstrap');
    [$rc, $o] = $probe($db);
    $ok($rc === 2, 'RIVETIT_TEST_DB=1 and nothing private chosen (php.ini default = host socket): exit 2');
} else {
    echo "SKIP  host-socket probes: no /run/mysqld/mysqld.sock (or /tmp/mysql.sock) on this box\n";
}
[$rc, $o] = $probe($db + ['RIVETIT_TEST_DB_SOCK' => $priv]);
$ok($rc === 0 && str_contains($o, "default_socket=$priv"), 'a private socket: allowed, and direct new mysqli("localhost") connects are pointed at it (was: the host socket)');
[$rc, $o] = $probe($db + ['RIVETIT_TEST_DB_HOST' => '127.0.0.1']);
$ok($rc === 2 && str_contains($o, 'over TCP'), 'loopback:3306 over TCP is the host server: exit 2');
[$rc, $o] = $probe($db + ['RIVETIT_TEST_DB_HOST' => '127.0.0.1', 'RIVETIT_TEST_DB_PORT' => '3999']);
$ok($rc === 0 && str_contains($o, 'default_socket=/nonexistent/'), 'a private TCP port: allowed, and a stray "localhost" connect goes nowhere instead of the host socket');
[$rc, $o] = $probe($db + ['RIVETIT_TEST_DB_SOCK' => $hostSock, 'RIVETIT_TEST_ALLOW_HOST_DB' => '1']);
$ok($rc === 0, 'RIVETIT_TEST_ALLOW_HOST_DB=1 is the explicit override');
[$rc, $o] = $probe([]);
$ok($rc === 0 && (str_contains($o, "default_socket=$hostIni") || str_contains($o, 'default_socket=/nonexistent/rivetit-test-no-host-socket')), 'a test that does not use a database (RIVETIT_TEST_DB unset) is unaffected');
@unlink($priv);

// every tests/*.php that connects directly requires the bootstrap first (tests/redis_isolation_scan.php enforces the "first statement" form for all)
$direct = 0; $bad = [];
foreach (glob($root . '/tests/*.php') ?: [] as $p) {
    $s = (string) file_get_contents($p);
    if (!preg_match('/new\s+mysqli\s*\(|mysqli_connect\s*\(/', $s)) { continue; }
    $direct++;
    if (!preg_match('~support/test_bootstrap\.php~', $s) && !preg_match('~require(_once)?\s+[^;]*(dsF_lib|endpoint_agent_lib|reports_bootstrap|security_lib|it_rt_d|rtB_lib|i34_bootstrap)~', $s)) { $bad[] = basename($p); }
}
$ok($direct > 50 && $bad === [], "all $direct tests that connect with new mysqli()/mysqli_connect() load the bootstrap (directly or through a helper that does)" . ($bad ? ': ' . implode(', ', $bad) : ''));

// #94: every helper a tracked test requires from tests/ is itself tracked (a clean checkout must not die on a missing require)
$tracked = array_flip(array_filter(explode("\n", (string) shell_exec('cd ' . escapeshellarg($root) . ' && git ls-files tests 2>/dev/null'))));
$missing = [];
if ($tracked === []) {
    echo "SKIP  tracked-helpers check: git ls-files returned nothing (not a git checkout)\n";
}
foreach (array_keys($tracked) as $t) {
    if (!str_ends_with($t, '.php')) { continue; }
    $s = (string) file_get_contents($root . '/' . $t);
    if (preg_match_all('~^\s*@?require(?:_once)?\s*\(?\s*(?:__DIR__|dirname\(__FILE__\))\s*\.\s*[\'"]/([^\'"]+)[\'"]~m', $s, $m)) {
        foreach ($m[1] as $rel) {
            $abs = dirname($root . '/' . $t) . '/' . $rel;
            $parts = [];
            foreach (explode('/', $abs) as $seg) { if ($seg === '..') { array_pop($parts); } elseif ($seg !== '.' && $seg !== '') { $parts[] = $seg; } }
            $abs = '/' . implode('/', $parts);
            $rp = realpath($abs);
            if ($rp === false) {
                // IT-RT5: a required file under tests/ that is not even present is the worst case of "untracked" (it used to pass silently)
                if (str_starts_with(dirname($abs), $root . '/tests')) { $missing[$t . ' -> ' . $rel . ' (absent)'] = true; }
                continue;
            }
            if (!str_starts_with($rp, $root . '/tests/')) { continue; }   // outside tests/ (the app)
            if (!isset($tracked[substr($rp, strlen($root) + 1)])) { $missing[$t . ' -> ' . substr($rp, strlen($root) + 1)] = true; }
        }
    }
}
if ($tracked !== []) $ok($missing === [], 'every tests/ file that a tracked test requires is tracked' . ($missing ? ': ' . implode('; ', array_slice(array_keys($missing), 0, 5)) : ''));
exit($f ? 1 : 0);
