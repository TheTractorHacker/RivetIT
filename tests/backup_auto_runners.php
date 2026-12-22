<?php
declare(strict_types=0);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * cron/cron.php and cron/backup_cron.php share one runner (includes/auto_backup.php): an install running both backs up, uploads and
 * notifies once a day, and only the new backup is copied off-site. The S3 client is a stand-in: no service is contacted.
 * Needs DSC_SOCK under /tmp and DSC_DB containing 'scratch' holding the full schema (as in CI).
 */
$sock = (string) getenv('DSC_SOCK'); $db = (string) getenv('DSC_DB');
if ($sock === '' || !str_starts_with($sock, '/tmp/') || !str_contains($db, 'scratch')) { echo "SKIP: needs the private scratch server\n"; exit(77); }
$mysqli = new mysqli('localhost', (string) getenv('DSC_USER'), (string) getenv('DSC_PASS'), $db, 0, $sock);
mysqli_report(MYSQLI_REPORT_OFF);
if (!$mysqli->query("SHOW TABLES LIKE 'backup_runs'")->num_rows) { echo "SKIP: needs the full schema\n"; exit(77); }
require_once __DIR__ . '/../vendor/autoload.php';
eval('namespace Aws\S3; class S3Client {
    public static $keys = [];
    public function __construct(array $a) {}
    public function putObject(array $a) { self::$keys[] = $a["Key"]; return []; }
}');
$GLOBALS['notes'] = [];
function appNotify($type, $details, $action = null) { $GLOBALS['notes'][] = (string) $details; }
function addToMailQueue($q) {}
function logApp($cat, $type, $details) {}
function logAction(...$a) {}
require_once __DIR__ . '/../includes/app_version.php';
require_once __DIR__ . '/../includes/auto_backup.php';

$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };

foreach (['cron/cron.php', 'cron/backup_cron.php'] as $f) {
    $src = (string) file_get_contents(__DIR__ . '/../' . $f);
    $ok(str_contains($src, 'rivetit_run_auto_backup(') && !str_contains($src, 'build_backup(') && !str_contains($src, 'backup_upload_to_s3('),
        "$f uses the shared runner and has no backup code of its own");
}

$config_backup_passphrase = 'a scratch passphrase for the test'; $config_settings_enc_key = bin2hex(random_bytes(32));
$installation_id = 'test'; $database = $db;
$config_backup_s3_enabled = 1; $config_backup_s3_bucket = 'b'; $config_backup_s3_endpoint = 'http://127.0.0.1:1'; $config_backup_s3_region = 'us-east-1';
$config_backup_s3_access_key = 'a'; $config_backup_s3_secret_key = 's'; $config_backup_s3_path_style = 1; $config_backup_s3_prefix = '';
$mysqli->query('DELETE FROM backup_runs'); $mysqli->query('DELETE FROM recovery_alerts');
$dir = sys_get_temp_dir() . '/auto-runners-' . bin2hex(random_bytes(4)); mkdir($dir, 0700);
file_put_contents("$dir/itflow_20200101000000_auto.zip", 'old'); file_put_contents("$dir/itflow_20200102000000_manual.zip", 'old');

$run = function (string $caller) use ($mysqli, $dir): string {
    $cwd = getcwd(); chdir(__DIR__ . '/../cron');
    ob_start();
    try { $r = rivetit_run_auto_backup($mysqli, $dir, 'daily', 7, $caller); } finally { $GLOBALS['out'] = ob_get_clean(); chdir($cwd); }
    return $r;
};

// Another runner holds the lock (a second connection, as a second cron process would).
$other = new mysqli('localhost', (string) getenv('DSC_USER'), (string) getenv('DSC_PASS'), $db, 0, $sock);
$other->query("SELECT GET_LOCK(CONCAT('auto_backup:', MD5(DATABASE())), 0)");
$ok($run('backup_cron') === 'busy' && \Aws\S3\S3Client::$keys === [] && $GLOBALS['notes'] === [], 'while one runner is at work the other does nothing');
// released explicitly: close() alone frees the lock only once the server has noticed the disconnect
$other->query("SELECT RELEASE_LOCK(CONCAT('auto_backup:', MD5(DATABASE())))");
$other->close();

$ok($run('cron') === 'built', 'the first run builds');
$ok(count(\Aws\S3\S3Client::$keys) === 1 && preg_match('/^itflow_\d{14}_auto\.zip$/', \Aws\S3\S3Client::$keys[0]) === 1
    && !str_starts_with(\Aws\S3\S3Client::$keys[0], 'itflow_2020'), 'only the new backup is uploaded, never older ones');
$ok($run('backup_cron') === 'not_due' && $run('cron') === 'not_due', 'the second runner finds nothing to do');
$ok(count(\Aws\S3\S3Client::$keys) === 1 && count($GLOBALS['notes']) === 1, 'one upload and one notification for the day');
$ok((int) $mysqli->query('SELECT COUNT(*) FROM backup_runs')->fetch_row()[0] === 1, 'one run recorded');

echo "-- refused (no passphrase)\n";
array_map('unlink', glob("$dir/itflow_*_auto.zip")); $GLOBALS['notes'] = []; $config_backup_passphrase = '';
$ok($run('cron') === 'refused' && $run('backup_cron') === 'refused' && count($GLOBALS['notes']) === 1, 'a refusal is notified once, not once per run');

array_map('unlink', glob("$dir/*")); rmdir($dir);
$mysqli->query('DELETE FROM backup_runs'); $mysqli->query('DELETE FROM recovery_alerts');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
