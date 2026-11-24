<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * IT-DS-151/152/153/63: setup wizard hardening. Needs a SCRATCH database (name must contain "scratch"):
 *   DSC_DB=... DSC_USER=... DSC_PASS=... php tests/setup_wizard_ds151.php
 * Writes a temporary config.php in the worktree root pointing at the scratch DB and removes it at the end.
 */
$root = dirname(__DIR__);
$db = getenv('DSC_DB') ?: ''; $user = getenv('DSC_USER') ?: ''; $pass = getenv('DSC_PASS') ?: '';
if (!str_contains($db, 'scratch') || $user === '') { fwrite(STDERR, "Refusing: need a scratch database.\n"); exit(1); }
if (file_exists("$root/config.php")) { fwrite(STDERR, "Refusing: config.php exists in the worktree.\n"); exit(1); }
$fails = 0;
$ok = function (bool $c, string $m) use (&$fails): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fails++; } };

// ---- 153 / 152: extraction function (no DB) ----
require_once "$root/setup/setup_functions.php";
$tmp = sys_get_temp_dir() . '/dsc153_' . bin2hex(random_bytes(4));
mkdir("$tmp/uploads", 0700, true);
$mkzip = function (array $files) use ($tmp): ZipArchive {
    $p = $tmp . '/z' . bin2hex(random_bytes(3)) . '.zip';
    $z = new ZipArchive(); $z->open($p, ZipArchive::CREATE);
    foreach ($files as $n => $c) { $z->addFromString($n, $c); }
    $z->close(); $z->open($p); return $z;
};
$z = $mkzip(['../uploads_x/a.txt' => 'hello']);
$r = extractUploadsZipWithValidationReport($z, "$tmp/uploads");
$ok(!$r['ok'] && !is_dir("$tmp/uploads_x"), 'IT-DS-153: ../ entry rejected and no sibling directory created');
$z = $mkzip(['docs/a.txt' => 'hello']);
$ok(extractUploadsZipWithValidationReport($z, "$tmp/uploads")['ok'] && is_file("$tmp/uploads/docs/a.txt"), 'a normal entry still extracts');
$z = $mkzip(['scripts/run.ps1' => "Write-Host hi\n"]);
$r = extractUploadsZipWithValidationReport($z, "$tmp/uploads2", ['blocked_exts' => ['php', 'phtml', 'phar']]);
$ok($r['ok'] && is_file("$tmp/uploads2/scripts/run.ps1"), 'IT-DS-152: a stored .ps1 is accepted by the restore list');

// ---- wizard over HTTP with a scratch DB ----
file_put_contents("$root/config.php", "<?php\n\$dbhost='localhost';\n\$dbusername=" . var_export($user, true) . ";\n\$dbpassword=" . var_export($pass, true) . ";\n\$database=" . var_export($db, true) . ";\n\$mysqli=mysqli_connect(\$dbhost,\$dbusername,\$dbpassword,\$database) or die('x');\n\$config_enable_setup = 1;\n\$config_https_only = FALSE;\n\$config_base_url='localhost';\n");
$port = rivetitTestFreePort(20000, 40000);
$pid = (int) trim((string) shell_exec(sprintf('php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', $port, escapeshellarg($root))));
register_shutdown_function(function () use ($root, $pid, $tmp) { @unlink("$root/config.php"); if ($pid > 0) { posix_kill($pid, SIGTERM); } shell_exec('rm -rf ' . escapeshellarg($tmp)); });
usleep(700000);
$mysqli = mysqli_connect('localhost', $user, $pass, $db);
$jar = "$tmp/jar.txt";
$curl = function (array $post, ?string $file = null) use ($port, $jar): array {
    $ch = curl_init("http://127.0.0.1:$port/setup/index.php");
    $data = $post; if ($file !== null) { $data['backup_zip'] = new CURLFile($file, 'application/zip', 'b.zip'); }
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $data, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60]);
    $b = (string) curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$c, $b];
};
$get = function () use ($port, $jar): string {
    $ch = curl_init("http://127.0.0.1:$port/setup/index.php?user");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $b = (string) curl_exec($ch); curl_close($ch); return $b;
};
// a zip a wizard restore would accept
$bz = "$tmp/backup.zip"; $bzo = new ZipArchive(); $bzo->open($bz, ZipArchive::CREATE);
$bzo->addFromString('db.sql', "CREATE TABLE zz_marker (id INT);\n");
$up = $tmp . '/u.zip'; $uz = new ZipArchive(); $uz->open($up, ZipArchive::CREATE); $uz->addFromString('a.txt', 'x'); $uz->close();
$bzo->addFile($up, 'uploads.zip'); $bzo->close();

[$code] = $curl(['restore' => '1'], $bz);
$ok($code === 403, "POST without the wizard token is refused ($code)");
$page = $get();
preg_match('/name="setup_csrf" value="([0-9a-f]{64})"/', $page, $m);
$ok(isset($m[1]), 'wizard forms carry a setup_csrf token');
$tok = $m[1] ?? '';
[$code, $body] = $curl(['setup_csrf' => $tok, 'add_company_settings' => '1', 'name' => 'x', 'country' => 'US', 'address' => '', 'city' => '', 'state' => '', 'zip' => '', 'phone' => '', 'email' => '', 'website' => '', 'tax_id' => '']);
$ok($code === 403 && str_contains($body, 'only available'), 'company step refused without a first-user session');
mysqli_query($mysqli, "INSERT INTO users SET user_name='ds151', user_email='a@example.test', user_password='x', user_role_id=3");
[$code, $body] = $curl(['setup_csrf' => $tok, 'restore' => '1'], $bz);
$ok($code === 403 && str_contains($body, 'Users already exist'), 'restore refused once users exist');
$r = mysqli_query($mysqli, "SHOW TABLES LIKE 'zz_marker'");
$ok($r && mysqli_num_rows($r) === 0 && mysqli_num_rows(mysqli_query($mysqli, 'SELECT 1 FROM users LIMIT 1')) === 1, 'nothing was dropped or imported');
mysqli_query($mysqli, 'DELETE FROM users');
// 63: password containing special characters reaches mysqli unmangled (add_database refuses because config.php exists, so check the source)
$src = (string) file_get_contents("$root/setup/index.php");
$ok(!str_contains($src, 'FILTER_SANITIZE_STRING'), 'IT-DS-63: credentials are not run through FILTER_SANITIZE_STRING');
exit($fails ? 1 : 0);
