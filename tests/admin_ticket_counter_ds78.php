<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/* IT-DS-78: saving Settings > Ticketing with a stale Next Number must not rewind the live counter. SCRATCH DB. */
$root = dirname(__DIR__);
if (($argv[1] ?? '') === 'child') {
    $sc = json_decode((string) base64_decode($argv[2]), true);
    chdir($root . '/admin');
    require_once $root . '/config.php'; require_once $root . '/functions.php';
    define('FROM_POST_HANDLER', true);
    $_SESSION = ['csrf_token' => 'tok']; $session_user_id = 1; $session_name = 'Actor'; $session_ip = '127.0.0.1'; $session_user_agent = 'cli'; $session_is_admin = true;
    $_POST = ['edit_ticket_settings' => '1', 'csrf_token' => 'tok', 'config_ticket_prefix' => 'TCK-', 'config_ticket_next_number' => (string) $sc['posted'], 'config_ticket_autoclose_hours' => '0'];
    $_SERVER['HTTP_REFERER'] = '/admin/settings_ticket.php';
    require $root . '/admin/post/settings_ticket.php';
    exit(0);
}
$db = getenv('DSC_DB') ?: ''; $user = getenv('DSC_USER') ?: ''; $pass = getenv('DSC_PASS') ?: '';
if (!str_contains($db, 'scratch') || $user === '' || file_exists("$root/config.php")) { fwrite(STDERR, "Refusing: scratch DB required / config.php present.\n"); exit(1); }
file_put_contents("$root/config.php", "<?php\n\$dbhost='localhost';\n\$dbusername=" . var_export($user, true) . ";\n\$dbpassword=" . var_export($pass, true) . ";\n\$database=" . var_export($db, true) . ";\n\$mysqli=mysqli_connect(\$dbhost,\$dbusername,\$dbpassword,\$database);\n\$config_https_only=FALSE;\n\$config_base_url='localhost';\n");
register_shutdown_function(fn() => @unlink("$root/config.php"));
$m = mysqli_connect('localhost', $user, $pass, $db);
mysqli_query($m, "INSERT IGNORE INTO settings SET company_id = 1");
// db.sql is a schema snapshot older than the migrations: add the columns this handler writes if the scratch copy lacks them.
foreach (['config_terms_url' => "VARCHAR(500) NULL", 'config_avg_resolution_exclude_projects' => "TINYINT(1) NOT NULL DEFAULT 0", 'config_dashboard_avg_resolution_enable' => "TINYINT(1) NOT NULL DEFAULT 0", 'config_ticket_csat_google_review_url' => "VARCHAR(500) NULL"] as $col => $def) {
    if (!mysqli_num_rows(mysqli_query($m, "SHOW COLUMNS FROM settings LIKE '$col'"))) { mysqli_query($m, "ALTER TABLE settings ADD `$col` $def"); }
}
$run = fn(int $p) => shell_exec(sprintf('php %s child %s 2>&1', escapeshellarg(__FILE__), escapeshellarg(base64_encode(json_encode(['posted' => $p])))));
$n = fn() => (int) mysqli_fetch_row(mysqli_query($m, "SELECT config_ticket_next_number FROM settings WHERE company_id = 1"))[0];
$f = 0; $ok = function (bool $c, string $msg) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $msg . "\n"; if (!$c) { $f++; } };
mysqli_query($m, "UPDATE settings SET config_ticket_next_number = 1050");
$run(1040); $ok($n() === 1050, 'IT-DS-78: a stale (lower) posted number does not rewind the counter');
$run(2000); $ok($n() === 2000, 'a higher number is still applied');
exit($f ? 1 : 0);
