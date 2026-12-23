<?php
declare(strict_types=0);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * Off-site copy status (off / failed / recovered), the weekly reminder, the "no successful backup yet" alert and the
 * "backups are made outside RivetIT" setting. The S3 client is a stand-in: no service is contacted.
 * Needs DSC_SOCK under /tmp and DSC_DB containing 'scratch' (a private server, as in CI).
 */
$sock = (string) getenv('DSC_SOCK'); $db = (string) getenv('DSC_DB');
if ($sock === '' || !str_starts_with($sock, '/tmp/') || !str_contains($db, 'scratch')) { echo "SKIP: needs the private scratch server\n"; exit(77); }
$mysqli = new mysqli('localhost', (string) getenv('DSC_USER'), (string) getenv('DSC_PASS'), $db, 0, $sock);

mysqli_report(MYSQLI_REPORT_OFF);
require_once __DIR__ . '/../vendor/autoload.php';

// The transport: a stand-in declared before anything can autoload the real SDK client. No request leaves this process.
eval('namespace Aws\S3; class S3Client {
    public static $error = null; public static $puts = 0;
    public function __construct(array $a) {}
    public function putObject(array $a) { self::$puts++; if (self::$error) { throw self::$error; } return []; }
}');
class FakeAwsError extends RuntimeException { public function getAwsErrorCode() { return 'AccessDenied'; } public function getAwsErrorMessage() { return 'denied on bucket-SECRET'; } }

$GLOBALS['notes'] = []; $GLOBALS['mails'] = []; $GLOBALS['events'] = []; $GLOBALS['logs'] = [];
function appNotify($type, $details, $action = null) { $GLOBALS['notes'][] = (string) $details; }
function addToMailQueue($q) { $GLOBALS['mails'] = array_merge($GLOBALS['mails'], $q); }
function rivetEmitEvent($event, $payload = []) { $GLOBALS['events'][] = json_encode($payload); }
function logApp($cat, $type, $details) { $GLOBALS['logs'][] = (string) $details; }
use ITFlow\Recovery\BackupStatus;
use ITFlow\Recovery\OffsiteStatus;
use ITFlow\Recovery\RecoveryAlerts;
use ITFlow\Recovery\RecoverySettings;

$schema = (string) file_get_contents(__DIR__ . '/../db.sql');
foreach (['backup_runs', 'recovery_alerts', 'recovery_settings'] as $t) {
    preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $t . '` \(.*?\) ENGINE=[^;]*;/s', $schema, $mm) || exit("FAIL no DDL for $t\n");
    $mysqli->query("DROP TABLE IF EXISTS `$t`");
    $mysqli->query($mm[0]) || exit("FAIL create $t: {$mysqli->error}\n");
}
// Session-only stand-ins for the two tables the install date is read from.
$mysqli->query('CREATE TEMPORARY TABLE users (user_id int, user_email varchar(200), user_type int, user_status int, user_archived_at datetime, user_role_id int, user_created_at datetime)') || exit("FAIL temp users\n");
$mysqli->query('CREATE TEMPORARY TABLE companies (company_id int, company_created_at datetime)') || exit("FAIL temp companies\n");

$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$reset = function () { $GLOBALS['notes'] = []; $GLOBALS['mails'] = []; $GLOBALS['events'] = []; $GLOBALS['logs'] = []; };
$age = function (string $key, int $days) use ($mysqli) { $mysqli->query("UPDATE recovery_alerts SET alert_last_sent_at = alert_last_sent_at - INTERVAL $days DAY WHERE alert_key = '$key'"); };
$clean = fn (): bool => !preg_match('/SECRET/', implode("\n", array_merge($GLOBALS['notes'], $GLOBALS['events'], array_column($GLOBALS['mails'], 'subject'), array_column($GLOBALS['mails'], 'body'))));

// Load the backup handler the way the cron runners do.
define('FROM_POST_HANDLER', true);
$_SERVER['DOCUMENT_ROOT'] = sys_get_temp_dir();
$cwd = getcwd(); chdir(__DIR__ . '/../admin');
require __DIR__ . '/../admin/post/backup.php';
chdir($cwd);

$run = function (string $file) use ($mysqli) {
    $id = BackupStatus::begin($mysqli, 'app_auto');
    BackupStatus::finish($mysqli, $id, ['ok' => true, 'file' => $file]);
};
$upload = function (string $file) use ($run) { $run($file); return backup_upload_to_s3("/nonexistent/$file", $file); };
$key = BackupStatus::OFFSITE_KEY_APP;
$config_backup_s3_endpoint = 'https://endpoint-SECRET.invalid'; $config_backup_s3_region = 'us-east-1';
$config_backup_s3_access_key = 'AK-SECRET'; $config_backup_s3_secret_key = 'SK-SECRET'; $config_backup_s3_path_style = 1; $config_backup_s3_prefix = '';

echo "-- off / not set up\n";
$config_backup_s3_enabled = 0; $config_backup_s3_bucket = 'bucket-SECRET';
$ok($upload('a.zip') === null, 'switched off returns null, not false');
$config_backup_s3_enabled = 1; $config_backup_s3_bucket = '';
$ok($upload('b.zip') === null, 'no bucket returns null');
$ok(OffsiteStatus::offText(true, '') === 'off-site copy is on, but no bucket is set' && OffsiteStatus::offText(false, '') === 'off-site copy is off', 'on with no bucket is not called off');
$ok(RecoveryAlerts::windowText(RecoveryAlerts::WEEKLY_HOURS) === '7 days' && RecoveryAlerts::windowText(24) === '24 hours', 'a weekly reminder is worded as 7 days');
$ok(\Aws\S3\S3Client::$puts === 0 && $GLOBALS['notes'] === [] && !preg_grep('/FAILED/', $GLOBALS['logs']), 'nothing was sent, notified or logged as FAILED');
$ok(OffsiteStatus::localOnly($mysqli), 'backups are only on this server');

echo "-- failure, continuing failure, recovery\n";
$config_backup_s3_bucket = 'bucket-SECRET';
\Aws\S3\S3Client::$error = new RuntimeException('cURL error 6: Could not resolve host endpoint-SECRET.invalid/bucket-SECRET');
$reset();
$ok($upload('c.zip') === false, 'a failed upload returns false');
$ok($GLOBALS['backup_s3_last_reason'] === 'the storage service could not be reached', 'short reason');
$ok((bool) preg_grep('/FAILED.*could not be reached/', $GLOBALS['logs']), 'logged as FAILED with the reason');
$ok(count($GLOBALS['notes']) === 1 && $clean(), 'one notification, naming no endpoint, bucket or key');
$reset();
$upload('d.zip'); $age($key, 2); $upload('e.zip');
$ok($GLOBALS['notes'] === [], 'no repeat within the week');
$age($key, 6); $upload('f.zip');
$ok(count($GLOBALS['notes']) === 1, 'weekly reminder while it keeps failing');
\Aws\S3\S3Client::$error = new FakeAwsError('x');
$upload('g.zip');
$ok($GLOBALS['backup_s3_last_reason'] === 'the storage service rejected the credentials or permissions', 'service error codes get a fixed reason');
\Aws\S3\S3Client::$error = null; $reset();
$ok($upload('h.zip') === true, 'a good upload returns true');
$ok(count($GLOBALS['notes']) === 1 && str_contains($GLOBALS['notes'][0], 'working again') && $clean(), 'one notice when it works again');
$reset(); $upload('i.zip');
$ok($GLOBALS['notes'] === [], 'and only one');
$ok(!OffsiteStatus::localOnly($mysqli), 'a recorded copy counts as off-site');

echo "-- deploy/backup.sh off-site results\n";
$mysqli->query('DELETE FROM backup_runs'); $reset();
$ext = fn (string $off) => BackupStatus::recordExternal($mysqli, 'cli', time() - 5, ['ok' => true, 'file' => 'backup-' . bin2hex(random_bytes(3)) . '.enc', 'offsite' => $off]);
$ext('failed: could not copy to remote-SECRET with rclone');
$ok(count($GLOBALS['notes']) === 1 && $clean() && OffsiteStatus::localOnly($mysqli), 'a failed script copy alerts without the destination');
$reset(); $ext('ok: rclone backup.enc + checksum');
$ok(count($GLOBALS['notes']) === 1 && str_contains($GLOBALS['notes'][0], 'working again') && !OffsiteStatus::localOnly($mysqli), 'it recovers and counts as off-site');

echo "-- a copy of a backup without uploads/\n";
$line = static function () use ($mysqli): array {
    require_once dirname(__DIR__) . '/src/Ops/ServerStatus.php';
    $m = new ReflectionMethod(\ITFlow\Ops\ServerStatus::class, 'offsiteCheck');

    return $m->invoke(new \ITFlow\Ops\ServerStatus($mysqli, sys_get_temp_dir()));
};
$mysqli->query('DELETE FROM recovery_alerts'); $reset();
$ext('failed: uploads/ is not in this backup; only the database was copied off-site');
$ok(count($GLOBALS['notes']) === 1 && str_contains($GLOBALS['notes'][0], OffsiteStatus::NO_UPLOADS_REASON), 'the notification says the files are not in the copy');
$ok((OffsiteStatus::lastFailure($mysqli)['reason'] ?? '') === OffsiteStatus::NO_UPLOADS_REASON, 'it is the newest off-site failure');
$ok($line()['status'] === 'warn' && str_contains(json_encode($line()), 'uploads'), 'server status warns although an older complete copy is recent');
$reset(); $ext('ok: rclone backup.enc + checksum');
$ok($line()['status'] === 'ok' && OffsiteStatus::lastFailure($mysqli) === null, 'a complete copy clears it');

echo "-- no successful backup ever\n";
$dir = sys_get_temp_dir() . '/offsite-status-' . bin2hex(random_bytes(4)); mkdir($dir, 0700);
$mysqli->query('DELETE FROM backup_runs'); $mysqli->query('DELETE FROM recovery_alerts'); $reset();
BackupStatus::watchStale($mysqli, $dir, false);
$ok($GLOBALS['notes'] === [] && RecoverySettings::int($mysqli, 'backup_watch_since') > 0, 'no install date: counting starts at the first run, nothing is sent');
RecoverySettings::set($mysqli, 'backup_watch_since', (string) (time() - 4 * 86400));
BackupStatus::watchStale($mysqli, $dir, false);
$ok(count($GLOBALS['notes']) === 1 && str_contains($GLOBALS['notes'][0], 'No successful backup has been made'), 'alerted after 3 days, scheduled backups on or not');
BackupStatus::watchStale($mysqli, $dir, true); $age('backup.never', 2); BackupStatus::watchStale($mysqli, $dir, true);
$ok(count($GLOBALS['notes']) === 1, 'not repeated within the week');
$age('backup.never', 6); BackupStatus::watchStale($mysqli, $dir, true);
$ok(count($GLOBALS['notes']) === 2, 'weekly reminder');
$mysqli->query('INSERT INTO companies VALUES (1, NOW() - INTERVAL 1 DAY)'); $mysqli->query('DELETE FROM recovery_alerts'); $reset();
BackupStatus::watchStale($mysqli, $dir, true);
$ok($GLOBALS['notes'] === [], 'a one-day-old install is left alone');
$mysqli->query("INSERT INTO users (user_id, user_created_at) VALUES (1, NOW() - INTERVAL 10 DAY)");
BackupStatus::watchStale($mysqli, $dir, true);
$ok(count($GLOBALS['notes']) === 1, 'the oldest user record dates the install');

echo "-- backups made outside the application\n";
RecoverySettings::set($mysqli, 'external_backups', '1'); $reset(); $age('backup.never', 30);
BackupStatus::watchStale($mysqli, $dir, true);
$ok($GLOBALS['notes'] === [] && !OffsiteStatus::localOnly($mysqli), 'the setting silences the alert and the notice');
require_once dirname(__DIR__) . '/src/Ops/ServerStatus.php';
$line = static function () use ($mysqli): array {
    $m = new ReflectionMethod(\ITFlow\Ops\ServerStatus::class, 'offsiteCheck');

    return $m->invoke(new \ITFlow\Ops\ServerStatus($mysqli, sys_get_temp_dir()));
};
$ok($line()['status'] === 'ok', 'server status: marked as backed up elsewhere is fine');
RecoverySettings::set($mysqli, 'external_backups', '0');
$ok($line()['status'] === (OffsiteStatus::hasRecentCopy($mysqli) ? 'ok' : 'warn'), 'server status: says when the only copy is on this server');
RecoverySettings::set($mysqli, 'external_backups', '1');
RecoverySettings::set($mysqli, 'external_backups', '0');
$run('j.zip'); $reset();
BackupStatus::watchStale($mysqli, $dir, true);
$ok($GLOBALS['notes'] === [] && (int) $mysqli->query("SELECT COUNT(*) FROM recovery_alerts WHERE alert_key = 'backup.never'")->fetch_row()[0] === 0, 'a good backup of any kind ends it');

rmdir($dir);
foreach (['backup_runs', 'recovery_alerts', 'recovery_settings'] as $t) { $mysqli->query("DROP TABLE `$t`"); }
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
