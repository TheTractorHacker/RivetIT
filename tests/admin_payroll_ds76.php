<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/* IT-DS-76: payroll period overlap, finalize into a locked period, hours into another period. SCRATCH DB. */
$root = dirname(__DIR__);
if (($argv[1] ?? '') === 'child') {
    $sc = json_decode((string) base64_decode($argv[2]), true);
    chdir($root . '/admin');
    require_once $root . '/config.php'; require_once $root . '/functions.php';
    require_once $root . '/includes/payroll_functions.php';
    define('FROM_POST_HANDLER', true);
    $_SESSION = ['csrf_token' => 'tok']; $session_user_id = 1; $session_name = 'Actor'; $session_ip = '127.0.0.1'; $session_user_agent = 'cli'; $session_is_admin = true;
    $_POST = array_merge($sc['post'], ['csrf_token' => 'tok']); $_SERVER['HTTP_REFERER'] = '/admin/' . $sc['page'];
    require $root . '/admin/post/' . $sc['file'];
    exit(0);
}
$db = getenv('DSC_DB') ?: ''; $user = getenv('DSC_USER') ?: ''; $pass = getenv('DSC_PASS') ?: '';
if (!str_contains($db, 'scratch') || $user === '' || file_exists("$root/config.php")) { fwrite(STDERR, "Refusing: scratch DB required / config.php present.\n"); exit(1); }
file_put_contents("$root/config.php", "<?php\n\$dbhost='localhost';\n\$dbusername=" . var_export($user, true) . ";\n\$dbpassword=" . var_export($pass, true) . ";\n\$database=" . var_export($db, true) . ";\n\$mysqli=mysqli_connect(\$dbhost,\$dbusername,\$dbpassword,\$database);\n\$config_https_only=FALSE;\n\$config_base_url='localhost';\n");
register_shutdown_function(fn() => @unlink("$root/config.php"));
$m = mysqli_connect('localhost', $user, $pass, $db);
$run = fn(array $sc) => shell_exec(sprintf('php %s child %s 2>&1', escapeshellarg(__FILE__), escapeshellarg(base64_encode(json_encode($sc)))));
$one = fn(string $q) => mysqli_fetch_row(mysqli_query($m, $q))[0];
$f = 0; $ok = function (bool $c, string $msg) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $msg . "\n"; if (!$c) { $f++; } };
mysqli_query($m, "DELETE FROM payroll_periods");
$run(['file' => 'payroll_periods.php', 'page' => 'payroll_periods.php', 'post' => ['add_payroll_period' => '1', 'start_date' => '2031-01-01', 'end_date' => '2031-01-14']]);
$run(['file' => 'payroll_periods.php', 'page' => 'payroll_periods.php', 'post' => ['add_payroll_period' => '1', 'start_date' => '2031-01-08', 'end_date' => '2031-01-21']]);
$ok((int) $one("SELECT COUNT(*) FROM payroll_periods") === 1, 'IT-DS-76: an overlapping pay period is refused');
$run(['file' => 'payroll_periods.php', 'page' => 'payroll_periods.php', 'post' => ['add_payroll_period' => '1', 'start_date' => '2031-01-15', 'end_date' => '2031-01-28']]);
$ok((int) $one("SELECT COUNT(*) FROM payroll_periods") === 2, 'a following, non-overlapping period is accepted');
$pid = (int) $one("SELECT MIN(payroll_period_id) FROM payroll_periods");
mysqli_query($m, "UPDATE payroll_periods SET payroll_period_status = 'locked' WHERE payroll_period_id = $pid");
mysqli_query($m, "INSERT INTO payroll_runs SET payroll_run_period_id = $pid, payroll_run_status = 'draft', payroll_run_created_by = 1, payroll_run_currency_code = 'USD'");
$rid = (int) mysqli_insert_id($m);
$run(['file' => 'payroll_run.php', 'page' => 'payroll_run.php', 'post' => ['finalize_payroll_run' => '1', 'run_id' => $rid]]);
$ok((string) $one("SELECT payroll_run_status FROM payroll_runs WHERE payroll_run_id = $rid") === 'draft', 'a second run cannot be finalized into a locked period');
$out = (string) $run(['file' => 'payroll_run.php', 'page' => 'payroll_run.php', 'post' => ['edit_payroll_run_hours' => '1', 'run_id' => $rid, 'user_id' => 1, 'period_id' => 999999, 'weeks' => ['2031-01-01' => ['h' => '5', 'm' => '0']]]]);
$ok((int) $one("SELECT COUNT(*) FROM payroll_runs WHERE payroll_run_id = $rid") === 1 && !str_contains($out, 'Fatal'), 'hours edit uses the run\'s own (locked) period and is refused');
exit($f ? 1 : 0);
