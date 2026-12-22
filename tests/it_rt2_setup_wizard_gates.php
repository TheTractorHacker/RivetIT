<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2: setup wizard: (1) add_telemetry (the step that writes $config_enable_setup = 0) needs the session that created the first user, (2) the
 * "finished" 403 tells the truth on an install with a user but no company. Runs setup/index.php from a scratch COPY of the tree (rsync, stub vendor/,
 * generated config.php) over php -S against the private scratch DB. Needs RIVETIT_TEST_DB_SOCK/_NAME/_USER/_PASS. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
$sock = (string) getenv('RIVETIT_TEST_DB_SOCK');
if ($sock === '' || !file_exists($sock)) { echo "SKIP  needs RIVETIT_TEST_DB_SOCK (a private server socket)\n"; exit(77); }
$work = sys_get_temp_dir() . '/rt2_setup_' . bin2hex(random_bytes(3));
mkdir($work);
exec('rsync -a --exclude=.git --exclude=vendor --exclude=node_modules --exclude=pentest_reports --exclude=docs ' . escapeshellarg($root . '/') . ' ' . escapeshellarg($work . '/') . ' 2>&1', $o, $rc);
if ($rc !== 0) { echo "SKIP  rsync failed\n"; exit(77); }
mkdir("$work/vendor/composer", 0777, true);   // the two files includes/vendor_autoload.php looks for
file_put_contents("$work/vendor/autoload.php", "<?php\n"); file_put_contents("$work/vendor/composer/autoload_real.php", "<?php\n");
$cfg = "<?php\n\$dbhost='localhost'; \$dbusername=" . var_export((string) getenv('RIVETIT_TEST_DB_USER'), true) . "; \$dbpassword=" . var_export((string) getenv('RIVETIT_TEST_DB_PASS'), true)
    . "; \$database=" . var_export((string) getenv('RIVETIT_TEST_DB_NAME'), true) . ";\n\$mysqli = mysqli_connect(\$dbhost,\$dbusername,\$dbpassword,\$database,0," . var_export($sock, true) . ") or die('db');\n"
    . "\$config_app_name=''; \$config_base_url='localhost'; \$config_https_only=FALSE; \$repo_branch='production'; \$installation_id='x';\n\$config_settings_enc_key='" . str_repeat('ab', 32) . "';\n\$config_keyfile='" . $work . "/keys.json';\n";
file_put_contents("$work/config.php", $cfg);
$db->query('DELETE FROM users'); $db->query('DELETE FROM companies');
$port = rivetitTestFreePort(20000, 40000);
$env = ['PATH' => (string) getenv('PATH'), 'PHP_CLI_SERVER_WORKERS' => '2'] + rivetitTestRedisEnv();
$proc = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-S', "127.0.0.1:$port", '-t', $work], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $work, $env);
register_shutdown_function(static function () use ($proc, $work): void { @proc_terminate($proc); exec('rm -rf ' . escapeshellarg($work)); });
for ($i = 0; $i < 60 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
$jar = "$work/cj";
$http = function (string $path, array $post = []) use ($port, $jar): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 30]);
    if ($post) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $b = (string) curl_exec($ch); $c = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return [$c, $b];
};
[$c, $page] = $http('/setup/index.php?telemetry');
preg_match('/name="setup_csrf" value="([^"]+)"/', $page, $m);
dsF_ok($c === 200 && isset($m[1]), 'the wizard page loads and carries its token');
$before = file_get_contents("$work/config.php");
[$c, $b] = $http('/setup/index.php', ['add_telemetry' => '1', 'setup_csrf' => $m[1] ?? '']);
dsF_ok($c === 403 && str_contains($b, 'Only the browser session'), 'add_telemetry without the first-user session: 403');
dsF_ok(file_get_contents("$work/config.php") === $before, '... and config.php is not touched ($config_enable_setup stays unset)');
$db->query("INSERT INTO users SET user_id = 9301, user_name = 'x', user_email = 'x@x.test', user_password = 'x', user_role_id = 1");
[$c, $b] = $http('/setup/index.php');
dsF_ok($c === 403 && str_contains($b, 'not finished') && !str_contains($b, 'Setup is finished'), 'a user but no company: the 403 says setup is NOT finished and what to do');
$db->query("INSERT INTO companies SET company_id = 1, company_name = 'Co'");
[$c, $b] = $http('/setup/index.php');
dsF_ok($c === 403 && str_contains($b, 'Setup is finished'), 'a user and a company: the original "finished" wording');
$db->query('DELETE FROM users'); $db->query('DELETE FROM companies');
dsF_done();
