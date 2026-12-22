<?php
/*
 * The scheduled (automatic) backup, in one place. cron/cron.php and cron/backup_cron.php (the runner for installs without the main cron)
 * both call rivetit_run_auto_backup(), so neither can drift: due check, build, prune, administrator notice and off-site copy.
 * The run record and the failure / recovery alerts come from build_backup() and backup_upload_to_s3() (src/Recovery/BackupStatus.php).
 *
 * The caller loads config.php, functions.php and the saved backup settings (includes/backup_cron_settings.php) first.
 */

/** Is an automatic backup due for this period? Judged by the *_auto.zip files, so a second run in the same day or week does nothing. */
function rivetit_auto_backup_due(string $backup_dir, string $frequency): bool
{
    // Backup files keep the pre-RivetIT name itflow_<YmdHis>_<manual|auto>.zip on purpose: the Backup
    // page lists, prunes and serves downloads by that exact pattern (admin/post/backup.php).
    if ($frequency === 'daily') {
        return empty(glob($backup_dir . '/itflow_' . date('Ymd') . '*_auto.zip'));
    }
    if ($frequency === 'weekly') {
        $week = date('YW'); // e.g. 202620
        foreach (glob($backup_dir . '/itflow_*_auto.zip') ?: [] as $f) {
            $d = substr(basename($f), 7, 8); // YYYYMMDD portion
            if (date('YW', mktime(0, 0, 0, (int) substr($d, 4, 2), (int) substr($d, 6, 2), (int) substr($d, 0, 4))) === $week) {
                return false;
            }
        }

        return true;
    }

    return false;
}

/**
 * @param string $caller prefix of the log lines ('cron' or 'backup_cron')
 * @return string built | not_due | busy | refused
 */
function rivetit_run_auto_backup(mysqli $mysqli, string $backup_dir, string $frequency, int $config_backup_retain_count, string $caller): string
{
    // One runner at a time, whichever script it is and with or without Redis (the lock is held by the database connection).
    $row = mysqli_query($mysqli, "SELECT GET_LOCK(CONCAT('auto_backup:', MD5(DATABASE())), 0)");
    if ($row && (string) (mysqli_fetch_row($row)[0] ?? '') === '0') {
        echo gmdate('Y-m-d\TH:i:s\Z') . " $caller: an auto-backup is already running, skipping\n";

        return 'busy';
    }
    try {
        if (!rivetit_auto_backup_due($backup_dir, $frequency)) {
            return 'not_due';
        }
        // backup.php guards against direct access -- mark this as an authorized include.
        if (!defined('FROM_POST_HANDLER')) {
            define('FROM_POST_HANDLER', true);
        }
        require_once dirname(__DIR__) . '/admin/post/backup.php';
        try {
            $result = build_backup($mysqli, 'auto', $backup_dir);
        } catch (BackupPassphraseRequired | BackupStoreFailed $e) {
            // No usable backup passphrase (or the RMM store could not be included): refuse loudly instead of writing a backup that cannot be relied on.
            logApp('Backup', 'error', 'Auto-backup refused: ' . $e->getMessage());
            // Both runners retry every run until this is fixed: the administrator hears it once a day.
            if (\ITFlow\Recovery\RecoveryAlerts::claim($mysqli, 'backup.refused', 'Automatic backup refused', 24)) {
                appNotify('Backup', $e instanceof BackupPassphraseRequired
                    ? 'Automatic backup was NOT taken: set a backup passphrase (16+ characters) in Admin > Backup.'
                    : 'Automatic backup was NOT taken. See Admin > Backup.', '/admin/backup.php');
            }
            echo gmdate('Y-m-d\TH:i:s\Z') . " $caller: auto-backup refused - " . $e->getMessage() . "\n";
            $result = null;
        }
        if ($result !== null) {
        \ITFlow\Recovery\RecoveryAlerts::clear($mysqli, 'backup.refused');
        prune_backups($backup_dir, $config_backup_retain_count);
        if (empty($result['restorable'])) {
            // IT-RT14: written, but the restore tools would refuse its db.sql (BackupStatus already recorded the run as failed): never announce it as a plain success
            logApp('Backup', 'error', "Auto-backup {$result['name']} would be refused by the restore tools: " . (string) ($result['restorable_reason'] ?? ''));
            appNotify('Backup', "Auto-backup {$result['name']} was written, but its database dump would be refused when you restore it. See Admin > Backup.", '/admin/backup.php');
        } else {
            logApp('Backup', 'info', "Auto-backup completed: {$result['name']}");
            appNotify('Backup', "Auto-backup saved: {$result['name']}", '/admin/backup.php');
        }
        // Only this new backup is copied off-site, never older ones. true: copied, null: nothing attempted, false: failed (alerted).
        $s3_uploaded = backup_upload_to_s3($result['path'], $result['name']);
        echo gmdate('Y-m-d\TH:i:s\Z') . " $caller: auto-backup built {$result['name']}" . (empty($result['restorable']) ? ' (WOULD BE REFUSED BY THE RESTORE TOOLS)' : '')
            . ($s3_uploaded === null ? ', ' . \ITFlow\Recovery\OffsiteStatus::offText((bool) ($GLOBALS['config_backup_s3_enabled'] ?? false), (string) ($GLOBALS['config_backup_s3_bucket'] ?? ''))
                : ($s3_uploaded ? ', uploaded to S3' : ', S3 upload FAILED: ' . $GLOBALS['backup_s3_last_reason'])) . "\n";
        }

        return $result === null ? 'refused' : 'built';
    } finally {
        mysqli_query($mysqli, "SELECT RELEASE_LOCK(CONCAT('auto_backup:', MD5(DATABASE())))");
    }
}
