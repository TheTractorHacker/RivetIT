<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT8-host-db-guard: the test bootstrap pins the default mysqli socket away from the host's database for EVERY CLI test (not just RIVETIT_TEST_DB=1 ones) and gives
 * children a private session.save_path that is removed afterwards. Each probe runs the bootstrap in a child with a clean environment. */
$root = dirname(__DIR__);
$f = 0;
$ok = static function (bool $c, string $m) use (&$f): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$tmp = sys_get_temp_dir() . '/rt8bg_' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp): void { exec('rm -rf ' . escapeshellarg($tmp)); });
$probe = "$tmp/probe.php";
file_put_contents($probe, '<?php require ' . var_export($root . '/tests/support/test_bootstrap.php', true) . ';'
    . 'echo json_encode(["sock" => ini_get("mysqli.default_socket"), "sess" => ini_get("session.save_path"), "scan" => getenv("PHP_INI_SCAN_DIR")]);'
    . 'echo "\n"; $c = shell_exec(escapeshellarg(PHP_BINARY) . " -r " . escapeshellarg("echo json_encode([ini_get(\"mysqli.default_socket\"), ini_get(\"session.save_path\")]);")); echo $c;');
$run = function (array $env, array $ini = []) use ($probe): array {
    $cmd = array_merge([PHP_BINARY], $ini, [$probe]);
    $base = ['PATH' => (string) getenv('PATH'), 'RIVETIT_REDIS_PORT' => '1', 'TMPDIR' => sys_get_temp_dir(), 'RIVETIT_KEYFILE' => sys_get_temp_dir() . '/rt8bg-scratch-keys.json'];   // IT-RT17: DSC_SOCK makes it a database run: a scratch key path (never opened here)
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + $base);
    $out = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($p);
    $l = explode("\n", trim($out));
    return [json_decode($l[0] ?? '', true) ?: [], json_decode($l[1] ?? '', true) ?: []];
};
$before = glob(sys_get_temp_dir() . '/rivetit-test-sess-*') ?: [];
// 1. no RIVETIT_TEST_* at all, php.ini default = the host's socket (when this box has one)
$hostSock = '';
foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/run/mysqld/mariadb.sock'] as $c) { if (file_exists($c)) { $hostSock = $c; break; } }
if ($hostSock !== '') {
    [$self, $child] = $run([], ['-d', "mysqli.default_socket=$hostSock"]);
    $ok(str_contains((string) ($self['sock'] ?? ''), 'nonexistent'), 'no RIVETIT_TEST_DB: a host default socket is pinned to a nonexistent path (' . ($self['sock'] ?? '?') . ')');
    $ok(str_contains((string) ($child[0] ?? ''), 'nonexistent'), 'and so is a plain child process (through PHP_INI_SCAN_DIR)');
    [$self] = $run(['RIVETIT_TEST_ALLOW_HOST_DB' => '1'], ['-d', "mysqli.default_socket=$hostSock"]);
    $ok(($self['sock'] ?? '') === $hostSock, 'RIVETIT_TEST_ALLOW_HOST_DB=1 leaves the host socket alone, on purpose');
} else { echo "SKIP  no host MariaDB socket on this box: the host-pin probes are not run\n"; }
[$self] = $run([], ['-d', 'mysqli.default_socket=' . $tmp . '/private.sock']);
$ok(($self['sock'] ?? '') === $tmp . '/private.sock', 'a private default socket given with -d is not touched');
[$self] = $run(['RIVETIT_TEST_DB_SOCK' => $tmp . '/priv2.sock']);
$ok(($self['sock'] ?? '') === $tmp . '/priv2.sock', 'RIVETIT_TEST_DB_SOCK (no RIVETIT_TEST_DB=1 needed) points the default socket at the private server');
[$self] = $run(['DSC_SOCK' => $tmp . '/dsc.sock']);
$ok(($self['sock'] ?? '') === $tmp . '/dsc.sock', 'DSC_SOCK (the DSC_* tests\' private server) becomes the default socket for the test and its children');
// 2. sessions
[$self, $child] = $run([]);
$ok(str_contains((string) ($self['sess'] ?? ''), 'rivetit-test-sess-') && ($child[1] ?? '') === ($self['sess'] ?? 'x'), 'session.save_path is a private folder, the same one in a child process (' . basename((string) dirname((string) ($self['sess'] ?? ''))) . ')');
$after = glob(sys_get_temp_dir() . '/rivetit-test-sess-*') ?: [];
$ok(array_diff($after, $before) === [], 'the private session folders are removed when the process ends');
// 3. the guard is in the file every test requires, with no RIVETIT_TEST_DB gate on the pin
$src = (string) file_get_contents($root . '/tests/support/test_bootstrap.php');
$ok(str_contains($src, 'IT-RT8') && str_contains($src, "rivetitTestHostDbReason('', '', null) !== null"), 'the unconditional pin is in tests/support/test_bootstrap.php');
echo $f ? "FAILURES: $f\n" : "ALL PASS\n";
exit($f ? 1 : 0);
