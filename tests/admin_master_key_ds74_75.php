<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/* IT-DS-74/75: backup master-key reveal throttles guesses and never prints/logs an empty key. SCRATCH DB (see admin_users_ds16_83.php for the setup). */
$root = dirname(__DIR__);
if (($argv[1] ?? '') === 'child') {
    $sc = json_decode((string) base64_decode($argv[2]), true);
    chdir($root . '/admin');
    require_once $root . '/config.php'; require_once $root . '/functions.php';
    define('FROM_POST_HANDLER', true);
    $_SESSION = ['csrf_token' => 'tok']; $session_user_id = $sc['uid']; $session_name = 'Actor'; $session_ip = '127.0.0.1'; $session_user_agent = 'cli'; $session_is_admin = true;
    $_POST = ['backup_master_key' => '1', 'csrf_token' => 'tok', 'password' => $sc['pw']]; $_SERVER['HTTP_REFERER'] = '/admin/backup.php';
    require $root . '/admin/post/backup.php';
    exit(0);
}
$db = getenv('DSC_DB') ?: ''; $user = getenv('DSC_USER') ?: ''; $pass = getenv('DSC_PASS') ?: '';
if (!str_contains($db, 'scratch') || $user === '' || file_exists("$root/config.php")) { fwrite(STDERR, "Refusing: scratch DB required / config.php present.\n"); exit(1); }
file_put_contents("$root/config.php", "<?php\n\$dbhost='localhost';\n\$dbusername=" . var_export($user, true) . ";\n\$dbpassword=" . var_export($pass, true) . ";\n\$database=" . var_export($db, true) . ";\n\$mysqli=mysqli_connect(\$dbhost,\$dbusername,\$dbpassword,\$database);\n\$config_https_only=FALSE;\n\$config_base_url='localhost';\n");
register_shutdown_function(fn() => @unlink("$root/config.php"));
$m = mysqli_connect('localhost', $user, $pass, $db);
$run = fn(array $sc) => (string) shell_exec(sprintf('php %s child %s 2>&1', escapeshellarg(__FILE__), escapeshellarg(base64_encode(json_encode($sc)))));
$f = 0; $ok = function (bool $c, string $msg) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $msg . "\n"; if (!$c) { $f++; } };
$sfx = bin2hex(random_bytes(3));
mysqli_query($m, "INSERT INTO user_roles SET role_name = 'MK$sfx', role_type = 1, role_is_admin = 1"); $role = (int) mysqli_insert_id($m);
$hash = password_hash('correct-horse-battery', PASSWORD_DEFAULT);
mysqli_query($m, "INSERT INTO users SET user_name='MK', user_email='mk-$sfx@example.test', user_password='$hash', user_role_id=$role, user_type=1, user_status=1, user_specific_encryption_ciphertext='vw3:not-a-legacy-wrap'");
$uid = (int) mysqli_insert_id($m);
$out = $run(['uid' => $uid, 'pw' => 'correct-horse-battery']);
$ok(!str_contains($out, 'Master Encryption Key'), 'IT-DS-75: a vault-v3 wrap prints no (empty) key');
$ok((int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Master Key' AND log_description LIKE '%retrieved the master%' AND log_user_id=$uid"))[0] === 0, 'and is not logged as retrieved');
for ($i = 0; $i < 5; $i++) { $run(['uid' => $uid, 'pw' => "wrong-$i"]); }
mysqli_query($m, "UPDATE users SET user_specific_encryption_ciphertext='' WHERE user_id=$uid");
$before = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Master Key' AND log_user_id=$uid AND log_description LIKE '%failed%'"))[0];
$run(['uid' => $uid, 'pw' => 'wrong-6']);
$after = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='Master Key' AND log_user_id=$uid AND log_description LIKE '%failed%'"))[0];
$ok($before >= 5 && $after === $before, 'IT-DS-74: after five failures further guesses are refused without being verified');
exit($f ? 1 : 0);
