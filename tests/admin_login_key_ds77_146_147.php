<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/* IT-DS-77: login key secret is always encrypted (prefix-looking input refused). IT-DS-146/147: login.php static ordering checks. SCRATCH DB. */
$root = dirname(__DIR__);
if (($argv[1] ?? '') === 'child') {
    $sc = json_decode((string) base64_decode($argv[2]), true);
    chdir($root . '/admin');
    require_once $root . '/config.php'; require_once $root . '/functions.php';
    define('FROM_POST_HANDLER', true);
    $_SESSION = ['csrf_token' => 'tok']; $session_user_id = 1; $session_name = 'Actor'; $session_ip = '127.0.0.1'; $session_user_agent = 'cli'; $session_is_admin = true;
    $_POST = array_merge(['edit_security_settings' => '1', 'csrf_token' => 'tok', 'config_login_message' => '', 'config_login_key_required' => '1', 'config_login_remember_me_expire' => '30', 'config_log_retention' => '0'], $sc['post']);
    $_SERVER['HTTP_REFERER'] = '/admin/settings_security.php';
    require $root . '/admin/post/settings_security.php';
    exit(0);
}
$db = getenv('DSC_DB') ?: ''; $user = getenv('DSC_USER') ?: ''; $pass = getenv('DSC_PASS') ?: '';
if (!str_contains($db, 'scratch') || $user === '' || file_exists("$root/config.php")) { fwrite(STDERR, "Refusing: scratch DB required / config.php present.\n"); exit(1); }
file_put_contents("$root/config.php", "<?php\n\$dbhost='localhost';\n\$dbusername=" . var_export($user, true) . ";\n\$dbpassword=" . var_export($pass, true) . ";\n\$database=" . var_export($db, true) . ";\n\$mysqli=mysqli_connect(\$dbhost,\$dbusername,\$dbpassword,\$database);\n\$config_https_only=FALSE;\n\$config_base_url='localhost';\n\$config_settings_enc_key='" . bin2hex(random_bytes(32)) . "';\n");
register_shutdown_function(fn() => @unlink("$root/config.php"));
$m = mysqli_connect('localhost', $user, $pass, $db);
mysqli_query($m, "INSERT IGNORE INTO settings SET company_id = 1");
$run = fn(array $sc) => (string) shell_exec(sprintf('php %s child %s 2>&1', escapeshellarg(__FILE__), escapeshellarg(base64_encode(json_encode($sc)))));
$row = fn() => mysqli_fetch_assoc(mysqli_query($m, "SELECT config_login_key_required r, config_login_key_secret s FROM settings WHERE company_id = 1"));
$f = 0; $ok = function (bool $c, string $msg) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $msg . "\n"; if (!$c) { $f++; } };
mysqli_query($m, "UPDATE settings SET config_login_key_required = 0, config_login_key_secret = ''");
$run(['post' => ['config_login_key_secret' => 'ENC:forged']]);
$r = $row(); $ok($r['s'] === '' && (int) $r['r'] === 0, 'IT-DS-77: a value that looks already wrapped is refused, nothing stored');
$run(['post' => ['config_login_key_secret' => 'MYSECRET']]);
$r = $row(); $ok(str_starts_with($r['s'], 'v3:') || str_starts_with($r['s'], 'ENC') , 'a normal secret is stored wrapped') ; $ok((int) $r['r'] === 1, 'and the login key is required');
$l = (string) file_get_contents($root . '/login.php');
$a = strpos($l, 'hidden-login key is checked BEFORE'); $b = strpos($l, '// Only Step 1 checks password');
$ok($a !== false && $b !== false && $a < $b, 'IT-DS-147: login key checked before password_verify for agents');
$ok(str_contains($l, 'mysqli_num_rows($sql) === 0') && str_contains($l, 'secDummyPasswordVerify($password)'), 'IT-DS-146: dummy hash for an unknown e-mail (fixed precomputed hash, IR31)');
$ok(str_contains($l, '(string) $config_login_key_secret === ""'), 'IT-DS-77: empty secret never passes the login-key gate');
exit($f ? 1 : 0);
