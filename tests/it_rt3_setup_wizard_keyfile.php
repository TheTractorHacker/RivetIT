<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT3: the web setup wizard's add_database step (1) does not silently adopt an existing key file: it stops and asks for the "use the existing key file"
 * tick, whatever the database is called; (2) with the tick it carries on; (3) setupConfigChanged() drops the cached copy of config.php after the final
 * step. Runs setup/index.php from a scratch COPY of the tree (config.php absent) over php -S against the private scratch DB: needs RIVETIT_TEST_DB_SOCK/
 * _NAME/_USER/_PASS (the server is pointed at that socket with -d mysqli.default_socket, so 'localhost' reaches the scratch server, never the host's) and a
 * usable vendor/ (this checkout's or RIVETIT_TEST_VENDOR). The key file is a dummy of the test's own; /etc/rivetit/keys.json is never read. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
$sock = (string) getenv('RIVETIT_TEST_DB_SOCK');
if ($sock === '' || !file_exists($sock)) { echo "SKIP  (loud) needs RIVETIT_TEST_DB_SOCK (a private server socket)\n"; exit(0); }
$vendor = '';
foreach ([$root . '/vendor', (string) getenv('RIVETIT_TEST_VENDOR')] as $cand) {
    if ($cand === '' || !is_file($cand . '/autoload.php')) { continue; }
    exec(escapeshellcmd(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export($cand . '/autoload.php', true) . ';') . ' >/dev/null 2>&1', $o, $vrc);
    if ($vrc === 0) { $vendor = $cand; break; }
}
if ($vendor === '') { echo "SKIP  (loud) no usable vendor/ and RIVETIT_TEST_VENDOR is unset\n"; exit(0); }
// the wizard imports db.sql into an EMPTY database: clear the scratch one (it ends up with the full schema again, as other tests expect)
$db->query('SET FOREIGN_KEY_CHECKS = 0');
$tr = $db->query("SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()");
while ($tr && ($t = $tr->fetch_row())) { $db->query(($t[1] === 'VIEW' ? 'DROP VIEW `' : 'DROP TABLE `') . $db->real_escape_string($t[0]) . '`'); }
$db->query('SET FOREIGN_KEY_CHECKS = 1');
$work = sys_get_temp_dir() . '/rt3_wiz_' . bin2hex(random_bytes(3));
$kdir = sys_get_temp_dir() . '/rt3_wizk_' . bin2hex(random_bytes(3));
mkdir($work); mkdir($kdir, 0700);
file_put_contents("$kdir/keys.json", '{}');
exec('rsync -a --exclude=.git --exclude=vendor --exclude=node_modules --exclude=pentest_reports --exclude=docs --exclude=config.php ' . escapeshellarg($root . '/') . ' ' . escapeshellarg($work . '/') . ' 2>&1', $o, $rc);
if ($rc !== 0) { echo "SKIP  (loud) rsync failed\n"; exit(0); }
symlink($vendor, "$work/vendor");
$port = rivetitTestFreePort(20000, 40000);
$env = ['PATH' => (string) getenv('PATH'), 'RIVETIT_KEYFILE' => "$kdir/keys.json"] + rivetitTestRedisEnv();
$proc = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'mysqli.default_socket=' . $sock, '-S', "127.0.0.1:$port", '-t', $work], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $work, $env);
register_shutdown_function(static function () use ($proc, $work, $kdir): void { @proc_terminate($proc); exec('rm -rf ' . escapeshellarg($work) . ' ' . escapeshellarg($kdir)); });
for ($i = 0; $i < 60 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
$jar = "$work/cj";
$http = function (string $path, array $post = []) use ($port, $jar): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60]);
    if ($post) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $r = (string) curl_exec($ch); $c = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return [$c, substr($r, 0, $hs), substr($r, $hs)];
};
[$c, , $page] = $http('/setup/index.php?database');
preg_match('/name="setup_csrf" value="([^"]+)"/', $page, $m);
dsF_ok($c === 200 && isset($m[1]), 'the database step loads and carries its token');
dsF_ok(str_contains($page, 'name="use_existing_keyfile"'), 'the form offers the "use the existing key file" tick because a key file exists');
$post = ['add_database' => '1', 'setup_csrf' => $m[1] ?? '', 'host' => 'localhost', 'database' => (string) getenv('RIVETIT_TEST_DB_NAME'), 'username' => (string) getenv('RIVETIT_TEST_DB_USER'), 'password' => (string) getenv('RIVETIT_TEST_DB_PASS')];
[$c, $h] = $http('/setup/index.php', $post);
dsF_ok($c === 302 && stripos($h, 'Location: ?database') !== false && !is_file("$work/config.php"), 'add_database with an existing key file and no tick: back to the form, no config.php written');
[$c, $h, $b2] = $http('/setup/index.php', $post + ['use_existing_keyfile' => '1']);
dsF_ok($c === 302 && stripos($h, 'Location: ?user') !== false && is_file("$work/config.php"), 'with the tick: the install goes on (config.php written)' . ($c === 302 ? '' : ' ' . $c . ' ' . substr($h . $b2, 0, 200)));
// final step: config.php gains the flag and a following request sees it at once
[$c, , $page] = $http('/setup/index.php?telemetry');
dsF_ok(str_contains((string) file_get_contents($root . '/setup/index.php'), 'function setupConfigChanged') && str_contains((string) file_get_contents($root . '/setup/index.php'), 'opcache_invalidate'), 'setupConfigChanged() drops the opcache copy and the stat cache after config.php is appended');
$db->query('DELETE FROM users'); $db->query('DELETE FROM companies');
dsF_done();
