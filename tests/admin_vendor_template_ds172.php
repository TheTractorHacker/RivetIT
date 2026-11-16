<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/* IT-DS-172: 'update vendors' with no field ticked must not fire `UPDATE vendors SET  WHERE`. SCRATCH DB. */
$root = dirname(__DIR__);
if (($argv[1] ?? '') === 'child') {
    chdir($root . '/admin');
    require_once $root . '/config.php'; require_once $root . '/functions.php';
    define('FROM_POST_HANDLER', true);
    $_SESSION = ['csrf_token' => 'tok']; $session_user_id = 1; $session_name = 'Actor'; $session_ip = '127.0.0.1'; $session_user_agent = 'cli'; $session_is_admin = true;
    $_POST = ['edit_vendor_template' => '1', 'csrf_token' => 'tok', 'vendor_template_id' => (int) $argv[2], 'update_base_vendors' => '1', 'name' => 'T', 'description' => '', 'account_number' => '', 'contact_name' => '', 'phone_country_code' => '', 'phone' => '', 'extension' => '', 'email' => '', 'website' => '', 'hours' => '', 'sla' => '', 'code' => '', 'notes' => ''];
    $_SERVER['HTTP_REFERER'] = '/admin/vendor_templates.php';
    require $root . '/admin/post/vendor_template.php';
    exit(0);
}
$db = getenv('DSC_DB') ?: ''; $user = getenv('DSC_USER') ?: ''; $pass = getenv('DSC_PASS') ?: '';
if (!str_contains($db, 'scratch') || $user === '' || file_exists("$root/config.php")) { fwrite(STDERR, "Refusing: scratch DB required / config.php present.\n"); exit(1); }
file_put_contents("$root/config.php", "<?php\n\$dbhost='localhost';\n\$dbusername=" . var_export($user, true) . ";\n\$dbpassword=" . var_export($pass, true) . ";\n\$database=" . var_export($db, true) . ";\n\$mysqli=mysqli_connect(\$dbhost,\$dbusername,\$dbpassword,\$database);\n\$config_https_only=FALSE;\n\$config_base_url='localhost';\n");
register_shutdown_function(fn() => @unlink("$root/config.php"));
$m = mysqli_connect('localhost', $user, $pass, $db);
mysqli_query($m, "INSERT INTO vendor_templates SET vendor_template_name = 'T0'"); $id = (int) mysqli_insert_id($m);
$out = (string) shell_exec(sprintf('php %s child %d 2>&1', escapeshellarg(__FILE__), $id));
$name = mysqli_fetch_row(mysqli_query($m, "SELECT vendor_template_name FROM vendor_templates WHERE vendor_template_id = $id"))[0];
$fail = (str_contains($out, 'Fatal error') || str_contains($out, 'mysqli_sql_exception')) ? 1 : 0;
echo ($fail ? 'FAIL  ' : 'PASS  ') . "no SQL exception with nothing ticked (template saved as '$name')\n";
exit($fail);
