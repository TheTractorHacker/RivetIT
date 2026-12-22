<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT13: an in-app backup whose dump the restore tools would refuse (build_backup returns restorable=false, BackupStatus already recorded the run as failed) is
 * not reported as a success: the pre-update backup aborts the update; the scheduled runner notifies an error; the S3-now flash and the download say so.
 * BEFORE: RIVETIT_RT13_BASE_ROOT=<checkout of 23cd440bc>. No database (build_backup and the helpers are stubs).
 */
$root = getenv('RIVETIT_RT13_BASE_ROOT') ?: dirname(__DIR__);
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$src = (string) file_get_contents($root . '/admin/post/update.php');
$a = strpos($src, 'function update_pre_backup('); $b = strpos($src, '// Choose the release channel');
$code = substr($src, $a, $b - $a);
$dir = '/tmp/rt13B_upd_' . bin2hex(random_bytes(4)); mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void { foreach (glob($dir . '/*') ?: [] as $f) { @unlink($f); } @rmdir($dir); });
$logs = [];
function build_backup($m, $type, $d): array { return ['path' => $GLOBALS['dir'] . '/x.zip', 'name' => 'x.zip', 'restorable' => $GLOBALS['restorable'], 'restorable_reason' => 'line 9: CONVERT_TZ() ...']; }
function logAction(...$a): void {}
function logApp(...$a): void { $GLOBALS['logs'][] = implode('|', array_map('strval', $a)); }
function backup_upload_to_s3(...$a): bool { return true; }
eval($code);
$mysqli = null; $BACKUP_DIR = $dir; $session_name = 'tester'; $_GET = [];
$restorable = false;
$r = update_pre_backup();
$ok($r !== null && str_contains($r, 'would be refused') && str_contains($r, 'update was not run'), 'a restorable=false pre-update backup aborts the update with an explanation: ' . substr((string) $r, 0, 80));
$ok(count($logs) === 1 && str_contains($logs[0], 'error'), 'and an error is logged');
$restorable = true; $logs = [];
$ok(update_pre_backup() === null, 'a restorable backup lets the update go on');
$_GET['no_backup'] = '1'; $restorable = false;
$ok(update_pre_backup() === null, 'the explicit "Back up first" off switch still skips it');
// source-level: the other paths
$cron = (string) file_get_contents($root . '/includes/auto_backup.php');   // shared by cron/cron.php and cron/backup_cron.php
$ok(str_contains($cron, "empty(\$result['restorable'])") && str_contains($cron, 'would be refused when you restore it'), 'the auto-backup runner: a refused dump is notified as an error, not "Auto-backup saved"');
$bk = (string) file_get_contents($root . '/admin/post/backup.php');
$ok(substr_count($bk, "empty(\$result['restorable'])") >= 4, 'admin/post/backup.php: save, S3-now, download and cron_backup all look at restorable');
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
