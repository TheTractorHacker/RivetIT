<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * RivetIT needs MariaDB: the version texts, a real server behind a proxy that greets with a MySQL version, and that every way in asks
 * before it changes anything. SCRATCH DB (RIVETIT_TEST_DB_*, a socket).
 */
if (getenv('RIVETIT_TEST_DB') !== '1' || !preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: scratch DB required.\n"); exit(2); }
$root = dirname(__DIR__);
require_once "$root/includes/db_privileges.php";
require_once "$root/includes/db_engine.php";
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };

foreach (['10.6.28-MariaDB-ubu2204', '11.8.3-MariaDB-0+deb13u1', '5.5.5-10.11.6-MariaDB-0+deb12u1-log', '10.11.6-MariaDB-log', '12.0.1-mariadb'] as $v) {
    $ok(dbEngineKind($v, null, null) === 'mariadb', "MariaDB by its name: '$v'");
}
foreach (['8.0.36', '5.5.30 (ProxySQL)', 'our-database-1.0', ''] as $v) {
    $ok(dbEngineKind($v, '1', false) === 'mariadb' && dbEngineKind($v, '0', true) === 'mariadb', "MariaDB by what it can do, whatever it calls itself: '$v'");
}
foreach ([['8.0.36', null, null], ['8.0.36', '0', null], ['8.0.36', null, false], ['', '0', false]] as [$v, $e, $a]) {
    $ok(dbEngineKind($v, $e, $a) === 'unclear', "cannot be told, so not refused: '$v' " . var_export($e, true) . ' ' . var_export($a, true));
}
foreach (['8.0.46', '8.4.3', '5.7.44-log', '8.0.36-28.1 Percona Server', '5.5.30 (ProxySQL)', '8.0.11-TiDB-v7.5.0'] as $v) {
    $ok(dbEngineKind($v, '0', false) === 'mysql', "MySQL: answered, with nothing of MariaDB's: $v");
    $p = dbEngineProblemText($v);
    $ok(str_starts_with($p, DB_ENGINE_HEADLINE) && str_contains($p, $v) && str_contains($p, 'docs/DEPLOYMENT.md'), "refused, with the version and where to read: $v");
}
$ok(!str_contains(dbEngineProblemText("8.0<script>\n\x1b"), '<') && !str_contains(dbEngineProblemText("8.0\x1b]0;x"), "\x1b"), 'a version text is printed safely');

$sock = (string) getenv('RIVETIT_TEST_DB_SOCK');
$cred = [(string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), (string) getenv('RIVETIT_TEST_DB_NAME')];
$db = new mysqli('localhost', $cred[0], $cred[1], $cred[2], 0, $sock !== '' ? $sock : null);
$ok(dbEngineProblem($db) === '', 'the real MariaDB test server is accepted');
$ok((string) $db->query('SELECT 0 /*M! +1 */')->fetch_row()[0] === '1' && $db->query("SHOW VARIABLES LIKE 'aria_block_size'")->num_rows === 1,
    'and it answers both feature questions as MariaDB, so its name is not needed');

// a proxy in between: it greets the client with its own MySQL version, the queries still go to MariaDB
if ($sock !== '' && trim((string) shell_exec('command -v python3')) !== '') {
    $proxy = <<<'PY'
import socket, sys, threading
def pipe(a, b):
    while True:
        d = a.recv(65536)
        if not d: break
        b.sendall(d)
    b.close()
s = socket.socket(); s.bind(('127.0.0.1', 0)); s.listen(1); print(s.getsockname()[1], flush=True)
c, _ = s.accept(); u = socket.socket(socket.AF_UNIX); u.connect(sys.argv[1])
def read(n):
    d = b''
    while len(d) < n: d += u.recv(n - len(d))
    return d
h = read(4); body = read(int.from_bytes(h[:3], 'little'))
end = body.index(b'\0', 1)
body = body[:1] + b'8.0.36-proxy' + body[end:]
c.sendall(len(body).to_bytes(3, 'little') + h[3:4] + body)
threading.Thread(target=pipe, args=(u, c), daemon=True).start()
pipe(c, u)
PY;
    $p = proc_open(['python3', '-c', $proxy, $sock], [1 => ['pipe', 'w']], $pipes);
    $port = (int) fgets($pipes[1]);
    $via = new mysqli('127.0.0.1', $cred[0], $cred[1], $cred[2], $port);
    $ok(str_starts_with($via->server_info, '8.0.36'), 'through the proxy the greeting says MySQL (' . $via->server_info . ')');
    $ok(dbEngineProblem($via) === '', 'and the server behind it is still recognised as MariaDB');
    $via->close(); proc_close($p);
} else {
    echo "SKIP  the proxy case needs a database socket and python3\n";
}

// every way in, before anything changes
$at = static function (string $file, string $first, string $then) use ($root): bool {
    $s = (string) file_get_contents("$root/$file");
    $a = strpos($s, $first); $b = strpos($s, $then);
    return $a !== false && $b !== false && $a < $b;
};
$ok($at('setup/index.php', 'dbEngineProblem($conn)', 'file_put_contents'), 'setup: before config.php is written');
$ok($at('scripts/setup_cli.php', 'dbEngineProblem($conn)', 'db.sql'), 'setup_cli: before db.sql');
$ok($at('admin/database_updates.php', 'dbEngineProblem($mysqli)', '$rivetit_db_version'), 'database_updates.php: before the first step');
$ok($at('includes/db_privileges.php', 'dbEngineProblem($db)', 'mysqli_query($db, \'SHOW GRANTS\')'), 'the update preflight asks it first');
$ok($at('scripts/update_cli.php', 'dbPrivilegeProblem($mysqli)', 'require_once "../functions.php"'), 'update_cli: before a pull');
$ok($at('admin/post/update.php', 'dbPrivilegeProblem($mysqli)', 'updatePreflight'), 'Update App on the page: before the pull');
$ok($at('deploy/install.sh', "    refuse_mysql_server\n", "    setup_logging\n"), 'install.sh: before packages are installed');
$ok($at('deploy/install.sh', 'SELECT VERSION()', 'CREATE DATABASE IF NOT EXISTS'), 'install.sh: before the database is created');
exit($fails === 0 ? 0 : 1);
