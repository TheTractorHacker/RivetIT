<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT15 lane A: client/login_reset.php redirected to /login.php whenever smtp_host was empty, so on installs that send mail through a Google / Microsoft OAuth provider (host empty,
 * provider set) the portal password reset was unreachable. Real page over HTTP against the scratch DB, Redis off. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "INSERT INTO companies (company_id, company_name) SELECT 1, 'Scratch Co' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM companies WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC', config_client_portal_enable = 1 WHERE company_id = 1");
$router = sys_get_temp_dir() . '/rt15_reset_router_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($router, "<?php require " . var_export($root . '/tests/support/redis_isolation.php', true) . "; if (parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/client/login_reset.php') { chdir(" . var_export($root . '/client', true) . "); \$_SERVER['SCRIPT_NAME'] = '/client/login_reset.php'; require " . var_export($root . '/client/login_reset.php', true) . "; return true; } return false;");
register_shutdown_function(static function () use ($router): void { @unlink($router); });
[$port, $proc] = itrtStartServer($router, [], $root);
$get = fn(): array => itrtHttp("http://127.0.0.1:$port/client/login_reset.php", 'GET');
$cases = [['', '', 'no mail at all'], ['', 'microsoft_oauth', 'OAuth provider, empty host'], ['smtp.example.test', '', 'SMTP host']];
$res = [];
foreach ($cases as [$host, $prov, $label]) {
    $h = mysqli_real_escape_string($m, $host); $p = mysqli_real_escape_string($m, $prov);
    mysqli_query($m, "UPDATE settings SET config_smtp_host = '$h', config_smtp_provider = '$p' WHERE company_id = 1");
    $r = $get(); $res[$label] = $r;
}
itrtOk(in_array($res['no mail at all']['code'], [301, 302], true), 'R1: no mail configured: redirected to the sign-in page (' . $res['no mail at all']['code'] . ')');
itrtOk($res['OAuth provider, empty host']['code'] === 200, 'R2: OAuth mail provider with an empty SMTP host: the reset page is served (' . $res['OAuth provider, empty host']['code'] . ')');
itrtOk($res['SMTP host']['code'] === 200, 'R3: SMTP host configured: served (control, ' . $res['SMTP host']['code'] . ')');
mysqli_query($m, "UPDATE settings SET config_smtp_host = '', config_smtp_provider = '' WHERE company_id = 1");
@proc_terminate($proc);
itrtDone();
