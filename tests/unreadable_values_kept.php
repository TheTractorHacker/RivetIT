<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/* A stored value that cannot be opened is shown as an empty field: saving that form keeps it. SCRATCH DB, config.php must point at it. */
if (getenv('RIVETIT_TEST_DB') !== '1' || !preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: scratch DB required.\n"); exit(2); }
$root = dirname(__DIR__);
if (($argv[1] ?? '') === 'child') {
    [$handler, $dir, $post] = json_decode((string) base64_decode($argv[2]), true);
    chdir("$root/$dir");
    require_once "$root/config.php"; require_once "$root/functions.php"; require_once "$root/includes/load_global_settings.php";
    define('FROM_POST_HANDLER', true);
    $_SESSION = ['csrf_token' => 'tok']; $session_user_id = 1; $session_name = 'Actor'; $session_ip = '127.0.0.1'; $session_user_agent = 'cli';
    $session_is_admin = true; $session_user_role = 3; $client_access_string = ''; $access_permission_query = '';
    $_POST = ['csrf_token' => 'tok'] + $post;
    $_SERVER['HTTP_REFERER'] = "/$handler";
    require "$root/$handler";
    exit(0);
}
require "$root/config.php";
$run = static fn (string $handler, array $post) => (string) shell_exec(sprintf('%s %s child %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg(__FILE__),
    escapeshellarg(base64_encode(json_encode([$handler, dirname($handler, 2), $post])))));
$one = static function (string $sql) use ($mysqli) { $r = mysqli_query($mysqli, $sql); return $r ? (mysqli_fetch_row($r)[0] ?? null) : null; };
$fails = 0;
$ok = function (bool $c, string $l, string $said = '') use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; echo '      ' . substr($said, 0, 600) . "\n"; } };
$lost = 'v3:gone:' . base64_encode(random_bytes(48));   // sealed with a key the key file does not hold

mysqli_query($mysqli, "UPDATE settings SET config_login_key_required = 1, config_login_key_secret = '$lost', config_comet_webhook_secret = '$lost' WHERE company_id = 1");
$security = ['edit_security_settings' => '1', 'config_login_message' => '', 'config_login_key_required' => '1', 'config_login_key_secret' => '', 'config_login_remember_me_expire' => '30', 'config_log_retention' => '0'];
$said = $run('admin/post/settings_security.php', $security);
$ok($one('SELECT config_login_key_secret FROM settings WHERE company_id = 1') === $lost && (int) $one('SELECT config_login_key_required FROM settings WHERE company_id = 1') === 1,
    'login key secret: an empty field keeps the unreadable value and the switch', $said);
$said = $run('admin/post/settings_security.php', ['config_login_key_secret' => 'MYSECRET'] + $security);
$ok($one('SELECT config_login_key_secret FROM settings WHERE company_id = 1') !== $lost, 'login key secret: a typed value replaces it', $said);
$said = $run('admin/post/settings_security.php', $security);
$ok($one('SELECT config_login_key_secret FROM settings WHERE company_id = 1') === '', 'login key secret: clearing a readable value still clears it', $said);

$comet = ['save_comet_settings' => '1', 'config_comet_server_url' => '', 'config_comet_admin_user' => '', 'config_comet_admin_pass' => '', 'config_comet_totp_secret' => '', 'config_comet_webhook_secret' => ''];
$said = $run('admin/post/settings_comet.php', $comet);
$ok($one('SELECT config_comet_webhook_secret FROM settings WHERE company_id = 1') === $lost, 'Comet webhook secret: an empty field keeps the unreadable value', $said);
$said = $run('admin/post/settings_comet.php', ['config_comet_webhook_secret' => 'new-secret'] + $comet);
$ok($one('SELECT config_comet_webhook_secret FROM settings WHERE company_id = 1') !== $lost, 'Comet webhook secret: a typed value replaces it', $said);

mysqli_query($mysqli, "INSERT INTO software SET software_name = 'Unreadable test', software_type = 'Other', software_license_type = 'Device', software_key = '$lost', software_client_id = 0, software_seats = 1");
$id = (int) mysqli_insert_id($mysqli);
$soft = ['edit_software' => '1', 'software_id' => (string) $id, 'name' => 'Unreadable test', 'version' => '', 'description' => '', 'type' => 'Other', 'license_type' => 'Device', 'notes' => '',
    'key' => '', 'seats' => '1', 'purchase_reference' => '', 'purchase' => '', 'expire' => '', 'vendor' => '0'];
$said = $run('agent/post/software.php', $soft);
$ok($one("SELECT software_key FROM software WHERE software_id = $id") === $lost, 'license key: an empty field keeps the unreadable value', $said);
$said = $run('agent/post/software.php', ['key' => 'AAAA-BBBB'] + $soft);
$ok($one("SELECT software_key FROM software WHERE software_id = $id") !== $lost, 'license key: a typed value replaces it', $said);
exit($fails === 0 ? 0 : 1);
