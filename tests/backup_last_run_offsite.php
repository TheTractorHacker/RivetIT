<?php
declare(strict_types=0);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * Admin > Backup, "Last backup run": a failed off-site copy is a warning with a safe reason; the raw error is collapsed.
 * Needs DSC_SOCK under /tmp and DSC_DB containing 'scratch' (a private server, as in CI).
 */
$sock = (string) getenv('DSC_SOCK'); $db = (string) getenv('DSC_DB');
if ($sock === '' || !str_starts_with($sock, '/tmp/') || !str_contains($db, 'scratch')) { echo "SKIP: needs the private scratch server\n"; exit(77); }
$mysqli = new mysqli('localhost', (string) getenv('DSC_USER'), (string) getenv('DSC_PASS'), $db, 0, $sock);

mysqli_report(MYSQLI_REPORT_OFF);
require_once __DIR__ . '/../vendor/autoload.php';

use ITFlow\Recovery\BackupStatus;
use ITFlow\Recovery\OffsiteStatus;

$schema = (string) file_get_contents(__DIR__ . '/../db.sql');
preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`backup_runs` \(.*?\) ENGINE=[^;]*;/s', $schema, $mm) || exit("FAIL no DDL for backup_runs\n");
$mysqli->query('DROP TABLE IF EXISTS backup_runs');
$mysqli->query($mm[0]) || exit("FAIL create backup_runs: {$mysqli->error}\n");

function nullable_htmlentities($v) { return htmlentities((string) $v, ENT_QUOTES, 'UTF-8'); }

$fail = 0;
$ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };

echo "-- safe reasons\n";
$cases = [
    'failed: AccessDenied: denied on bucket-SECRET' => 'the storage service rejected the credentials or permissions',
    'failed: NoSuchBucket: The bucket bucket-SECRET does not exist' => 'the storage service says the bucket does not exist',
    'failed: SlowDown: bucket-SECRET is busy' => 'the storage service returned SlowDown',
    'failed: Error executing "PutObject" on "https://endpoint-SECRET.invalid/bucket-SECRET/file-SECRET.zip"; AWS HTTP error: cURL error 6: x' => 'the storage service could not be reached',
    'failed: could not copy backup-SECRET.tar.gz.enc with rclone' => 'the copy to off-site storage failed (see the backup script log)',
    'failed: backup-SECRET.tar.gz.enc is missing bytes at the destination, expected 10' => 'the copy at the destination is missing or incomplete',
    'failed: something about bucket-SECRET' => 'the upload did not complete (see the app log)',
];
foreach ($cases as $raw => $want) {
    $ok(OffsiteStatus::storedReason($raw) === $want, $want);
}

echo "-- the last-run value on the Recovery status card\n";
$add = function (int $good, ?string $offsite, int $daysAgo = 0) use ($mysqli) {
    $o = $offsite === null ? 'NULL' : "'" . $mysqli->real_escape_string($offsite) . "'";
    $mysqli->query("INSERT INTO backup_runs (run_kind, run_started_at, run_finished_at, run_ok, run_file, run_offsite_result)
                    VALUES ('app_auto', NOW() - INTERVAL $daysAgo DAY, NOW() - INTERVAL $daysAgo DAY, $good, 'file-SECRET.zip', $o)") || exit("FAIL insert: {$mysqli->error}\n");
};
$render = function () use ($mysqli): string {
    $rec_last_run = BackupStatus::last($mysqli);
    $rec_offsite_failure = OffsiteStatus::lastFailure($mysqli);
    $rec_ago = fn (?int $s): string => 'just now';
    ob_start();
    require __DIR__ . '/../admin/backup_last_run.php';

    return (string) ob_get_clean();
};
$outside = fn (string $html): string => (string) preg_replace('~<details.*?</details>~s', '', $html);

$ok(str_contains($render(), 'none recorded yet'), 'no run yet');
$add(1, 'ok: s3://bucket/key');
$html = $render();
$ok(str_contains($html, 'text-bg-success') && !str_contains($html, 'off-site copy failed'), 'a good copy is a plain green OK');

$add(1, 'failed: AccessDenied: denied on bucket-SECRET');
$html = $render();
$ok(str_contains($html, 'text-bg-warning') && !str_contains($html, 'text-bg-success') && str_contains($html, 'alert-warning'), 'a failed copy is a warning, not a green OK');
$ok((bool) preg_match('/Backup OK, last off-site copy failed on \d{4}-\d\d-\d\d \d\d:\d\d: the storage service rejected the credentials or permissions\./', $html), 'it says when and why');
$ok(!str_contains($outside($html), 'SECRET'), 'the raw error and file name are not shown outside Technical details');
$ok(str_contains($html, '<details class="mt-1">') && str_contains($html, '<summary>Technical details</summary>') && str_contains($html, 'denied on bucket-SECRET'), 'the raw error is in a collapsed Technical details part');

$add(1, null);
$html = $render();
$ok(str_contains($html, 'off-site copy failed') && !str_contains($html, 'text-bg-success'), 'a later run with no off-site attempt does not hide it');
$add(0, null);
$html = $render();
$ok(str_contains($html, 'text-bg-danger') && str_contains($html, 'Last off-site copy failed') && !str_contains($html, 'Backup OK'), 'a failed backup is not called OK');
$add(1, 'ok: s3://bucket/key');
$ok(OffsiteStatus::lastFailure($mysqli) === null, 'a later good copy clears it');
$mysqli->query('DELETE FROM backup_runs');
$add(1, 'failed: could not copy x with rclone', OffsiteStatus::RECENT_DAYS + 1);
$ok(OffsiteStatus::lastFailure($mysqli) === null, 'an old failure is not repeated for ever');

echo "-- the lost-server page\n";
ob_start();
require __DIR__ . '/../admin/recover_server_body.php';
$page = (string) ob_get_clean();
$ok(str_contains($page, 'Do this today, while the server still works') && str_contains($page, 'systemctl disable --now cron'), 'the page is served from the installed document');
$ok(str_contains($page, '&lt;domain&gt;') && !str_contains($page, '<domain>'), 'its text is escaped');
$ok(str_contains((string) file_get_contents(__DIR__ . '/../admin/backup.php'), 'href="recover_server.php"') && is_file(__DIR__ . '/../admin/recover_server.php'), 'Admin > Backup links to it');

$mysqli->query('DROP TABLE backup_runs');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
