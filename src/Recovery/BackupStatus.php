<?php

namespace ITFlow\Recovery;

/**
 * The status record every backup run leaves behind (table backup_runs, DB 2.6.153): the in-app builder
 * (admin/post/backup.php build_backup, which cron/cron.php and cron/backup_cron.php both call) and deploy/backup.sh.
 *
 * A run is opened with begin() and closed with finish(). If the process dies in between (the builder ends with exit() on a
 * failed mkdir/zip, PHP can hit a fatal error) the shutdown hook closes it as failed, so a crashed backup is never silent.
 * A failed run raises the 'backup.failed' alert; the stale watcher (watchStale) raises 'backup.stale'.
 */
final class BackupStatus
{
    /** @var array<int,\mysqli> runs begun in this process and not yet finished */
    private static array $open = [];
    private static bool $hooked = false;

    /** An install this many days old with no good backup at all is told so. */
    public const NEVER_AFTER_DAYS = 3;

    /** Pure: ok | stale | none. $ageSeconds is the age of the newest good backup, null when there is none. */
    public static function staleState(?int $ageSeconds, int $staleHours): string
    {
        if ($ageSeconds === null) {
            return 'none';
        }

        return $ageSeconds > $staleHours * 3600 ? 'stale' : 'ok';
    }

    public static function available(\mysqli $db): bool
    {
        $r = @mysqli_query($db, "SHOW TABLES LIKE 'backup_runs'");

        return $r && mysqli_num_rows($r) > 0;
    }

    /** Opens a run record. Returns its id, or null when the table does not exist yet (nothing is recorded, the backup proceeds). */
    public static function begin(\mysqli $db, string $kind): ?int
    {
        if (!self::available($db)) {
            return null;
        }
        $k = mysqli_real_escape_string($db, substr($kind, 0, 20));
        if (!@mysqli_query($db, "INSERT INTO backup_runs (run_kind, run_started_at, run_ok) VALUES ('$k', NOW(), 0)")) {
            return null;
        }
        $id = (int) mysqli_insert_id($db);
        self::$open[$id] = $db;
        if (!self::$hooked) {
            self::$hooked = true;
            register_shutdown_function([self::class, 'closeOrphans']);
        }

        return $id;
    }

    /** True once DB 2.6.210 added the fact columns (run_stores, run_encrypted, run_retention_days); older installs record the run without them. */
    public static function hasFactColumns(\mysqli $db): bool
    {
        static $cache = [];
        $key = spl_object_id($db);
        if (!array_key_exists($key, $cache)) {
            $r = @mysqli_query($db, "SHOW COLUMNS FROM backup_runs LIKE 'run_stores'");
            $cache[$key] = $r && mysqli_num_rows($r) > 0;
        }

        return $cache[$key];
    }

    /**
     * @param array{file?:?string,size?:?int,sha256?:?string,ok:bool,error?:?string,offsite?:?string,stores?:list<string>,encrypted?:?bool,retention_days?:?int} $r
     *        stores: which RivetCore BackupStore ids this run really contained ('control_db', 'rmm_postgres'); encrypted: true only when every file was encrypted
     *        (null = unknown, the file is then the evidence); retention_days: how long the writer keeps backup sets.
     */
    public static function finish(\mysqli $db, ?int $id, array $r): void
    {
        if ($id === null) {
            return;
        }
        unset(self::$open[$id]);
        $ok = !empty($r['ok']) ? 1 : 0;
        $file = isset($r['file']) ? "'" . mysqli_real_escape_string($db, substr(basename((string) $r['file']), 0, 255)) . "'" : 'NULL';
        $size = isset($r['size']) ? max(0, (int) $r['size']) : 'NULL';
        $sha = isset($r['sha256']) && preg_match('/^[0-9a-f]{64}$/', (string) $r['sha256']) ? "'" . $r['sha256'] . "'" : 'NULL';
        $err = isset($r['error']) && $r['error'] !== '' ? "'" . mysqli_real_escape_string($db, substr((string) $r['error'], 0, 2000)) . "'" : 'NULL';
        $off = isset($r['offsite']) ? "'" . mysqli_real_escape_string($db, substr((string) $r['offsite'], 0, 255)) . "'" : 'NULL';
        @mysqli_query($db, "UPDATE backup_runs SET run_finished_at = NOW(), run_ok = $ok, run_file = $file, run_size = $size, run_sha256 = $sha,
                            run_error = $err, run_offsite_result = $off WHERE run_id = " . (int) $id);
        if (self::hasFactColumns($db)) {
            $validStores = array_values(array_intersect((array) ($r['stores'] ?? []), ['control_db', 'rmm_postgres']));
            $stores = $validStores === [] ? 'NULL' : "'" . implode(',', $validStores) . "'";
            $enc = !array_key_exists('encrypted', $r) || $r['encrypted'] === null ? 'NULL' : ($r['encrypted'] ? '1' : '0');
            $ret = isset($r['retention_days']) ? max(0, (int) $r['retention_days']) : 'NULL';
            @mysqli_query($db, "UPDATE backup_runs SET run_stores = $stores, run_encrypted = $enc, run_retention_days = $ret WHERE run_id = " . (int) $id);
        }
        if ($ok) {
            RecoveryAlerts::clear($db, 'backup.failed');
            RecoveryAlerts::clear($db, 'backup.stale');
            RecoveryAlerts::clear($db, 'backup.never');

            return;
        }
        $msg = 'Backup failed' . ($r['error'] ?? '' ? ': ' . $r['error'] : '.');
        // IT-RT10: a backup that was written but whose dump the restore tools would refuse needs a different instruction than a full disk
        $hint = str_contains((string) ($r['error'] ?? ''), 'would be refused by the restore tools')
            ? "The backup file exists, but its database dump would be refused when you restore it (the reason above names the line and the statement). Fix that object and run a manual backup to confirm."
            : "Open Admin > Backup to check the history, free disk space and permissions on the backups folder, then run a manual backup to confirm.";
        RecoveryAlerts::raise($db, 'backup.failed', substr($msg, 0, 200),
            ("A " . (defined('APP_NAME') ? APP_NAME : 'RivetIT') . " backup run did not complete.\n\n") . $msg . "\n\n" . $hint,
            'backup.failed', ['error' => (string) ($r['error'] ?? ''), 'file' => (string) ($r['file'] ?? '')]);
    }

    /**
     * One call for a run that already happened elsewhere (deploy/backup.sh, run as root, reports through deploy/lib/backup_status.php):
     * records the row with its real start time and raises the same failure alert as an in-app failure. The off-site result
     * ('ok: ...', 'failed: ...', 'not configured') is part of the record; an off-site failure on an otherwise good backup also alerts.
     *
     * @param array{file?:?string,size?:?int,sha256?:?string,ok:bool,error?:?string,offsite?:?string} $r
     */
    public static function recordExternal(\mysqli $db, string $kind, int $startedAt, array $r): ?int
    {
        $id = self::begin($db, $kind);
        if ($id === null) {
            return null;
        }
        @mysqli_query($db, 'UPDATE backup_runs SET run_started_at = FROM_UNIXTIME(' . max(0, $startedAt) . ') WHERE run_id = ' . (int) $id);
        $offsite = $r['offsite'] ?? null;
        self::finish($db, $id, $r);
        if (is_string($offsite)) {   // IT-RT14: whatever ok is (a refused dump is ok=0 and its off-site copy can fail too)
            require_once __DIR__ . '/OffsiteStatus.php';   // some callers load these classes by file
            $reason = OffsiteStatus::storedReason($offsite) === OffsiteStatus::NO_UPLOADS_REASON ? OffsiteStatus::NO_UPLOADS_REASON : null;
            self::noteOffsite($db, (string) ($r['file'] ?? ''), $offsite, self::OFFSITE_KEY_SCRIPT, $reason);
        }

        return $id;
    }

    /** Shutdown hook: any run still open here never reached finish(). */
    public static function closeOrphans(): void
    {
        foreach (self::$open as $id => $db) {
            try {
                self::finish($db, $id, ['ok' => false, 'error' => 'the backup process ended before it finished (see the PHP error log)']);
            } catch (\Throwable) {
                // shutting down: nothing more can be done
            }
        }
    }

    /** Alert keys: the in-app S3 upload and the off-site step of deploy/backup.sh fail and recover independently. */
    public const OFFSITE_KEY_APP = 'backup.offsite_failed.s3';
    public const OFFSITE_KEY_SCRIPT = 'backup.offsite_failed';

    /**
     * Records the off-site outcome ('ok: ...', 'failed: ...') on the newest run for this file and alerts: once when it starts
     * failing, weekly while it stays failing, once when it works again. $reason is the text used in the notification; the raw
     * $result stays in the run record only, because it can name the storage endpoint or bucket.
     */
    public static function noteOffsite(\mysqli $db, string $file, string $result, string $key = self::OFFSITE_KEY_SCRIPT, ?string $reason = null): void
    {
        if (!self::available($db)) {
            return;
        }
        $f = mysqli_real_escape_string($db, basename($file));
        $r = mysqli_real_escape_string($db, substr($result, 0, 255));
        @mysqli_query($db, "UPDATE backup_runs SET run_offsite_result = '$r' WHERE run_file = '$f' ORDER BY run_id DESC LIMIT 1");
        if (str_starts_with($result, 'failed')) {
            $reason ??= 'the off-site step of deploy/backup.sh reported an error (see its log)';
            RecoveryAlerts::raiseWeekly($db, $key, "Off-site backup copy failed: $reason",
                "The backup was saved on this server, but copying it off-site failed: $reason.\n\nCheck Admin > Backup. You will be reminded weekly while this continues.",
                'backup.failed', ['error' => $reason, 'file' => basename($file), 'stage' => 'offsite']);
        } elseif (str_starts_with($result, 'ok')) {
            RecoveryAlerts::recovered($db, $key, 'Off-site backup copy is working again', 'A backup has been copied off-site again.');
        }
    }

    /**
     * When this install came into use, as a unix timestamp: the oldest user or company record. Without either, the first time
     * this ran (remembered in recovery_settings), so the count starts then.
     */
    public static function installedSince(\mysqli $db): int
    {
        $oldest = null;
        foreach (['SELECT UNIX_TIMESTAMP(MIN(user_created_at)) FROM users', 'SELECT UNIX_TIMESTAMP(MIN(company_created_at)) FROM companies'] as $sql) {
            try {
                $r = @mysqli_query($db, $sql);
            } catch (\Throwable) {
                continue;
            }
            $v = $r ? (mysqli_fetch_row($r)[0] ?? null) : null;
            if ($v !== null && (int) $v > 0) {
                $oldest = $oldest === null ? (int) $v : min($oldest, (int) $v);
            }
        }
        if ($oldest !== null) {
            return $oldest;
        }
        $seen = RecoverySettings::int($db, 'backup_watch_since');
        if ($seen <= 0) {
            $seen = time();
            RecoverySettings::set($db, 'backup_watch_since', (string) $seen);
        }

        return $seen;
    }

    /**
     * The "no successful backup has ever been made" alert, for an install more than NEVER_AFTER_DAYS old: once, then weekly.
     * Silent when the administrator has said backups are made outside the application.
     *
     * @return bool true when an alert was sent now
     */
    public static function watchNever(\mysqli $db, ?int $newestGoodAge): bool
    {
        // Without these tables the alert could not be de-duplicated or switched off.
        if (!RecoverySettings::ready($db)) {
            return false;
        }
        if ($newestGoodAge !== null || OffsiteStatus::externalDeclared($db)) {
            RecoveryAlerts::clear($db, 'backup.never');

            return false;
        }
        if (time() - self::installedSince($db) <= self::NEVER_AFTER_DAYS * 86400) {
            return false;
        }
        $what = 'No successful backup has been made on this server yet';

        return RecoveryAlerts::raiseWeekly($db, 'backup.never', $what,
            "$what.\n\nOpen Admin > Backup, set a backup passphrase and take a backup. If this server runs deploy/backup.sh on a schedule, check its log and see Administration > Server for the root-owned tools. If backups are made outside RivetIT, say so on Admin > Backup to stop this reminder.",
            'backup.stale', ['age_seconds' => null]);
    }

    /**
     * Age in seconds of the newest good backup: the newer of the newest ok run record and the newest backup file on disk
     * (files count so a fresh upgrade, before any run is recorded, is judged by what is really there). Null when neither exists.
     */
    public static function newestGoodAge(\mysqli $db, string $backupDir): ?int
    {
        $ages = [];
        if (self::available($db)) {
            $r = @mysqli_query($db, 'SELECT TIMESTAMPDIFF(SECOND, MAX(run_finished_at), NOW()) AS age FROM backup_runs WHERE run_ok = 1 AND run_finished_at IS NOT NULL');
            $row = $r ? mysqli_fetch_assoc($r) : null;
            if ($row && $row['age'] !== null) {
                $ages[] = max(0, (int) $row['age']);
            }
        }
        $newest = 0;
        foreach (array_merge(glob($backupDir . '/itflow_*.zip') ?: [], glob($backupDir . '/backup-*.enc') ?: []) as $f) {
            // IT-RT15: an archive marked "<file>.unrestorable" (the restore tools refuse its dump) is not a good backup: it used to keep the stale watcher quiet
            if (is_file($f . '.unrestorable') && !is_link($f . '.unrestorable')) {
                continue;
            }
            $newest = max($newest, (int) @filemtime($f));
        }
        if ($newest > 0) {
            $ages[] = max(0, time() - $newest);
        }

        return $ages === [] ? null : min($ages);
    }

    /** @return array<string,mixed>|null the newest finished run row, with age_seconds */
    public static function last(\mysqli $db): ?array
    {
        if (!self::available($db)) {
            return null;
        }
        $r = @mysqli_query($db, 'SELECT *, TIMESTAMPDIFF(SECOND, run_finished_at, NOW()) AS age_seconds FROM backup_runs WHERE run_finished_at IS NOT NULL ORDER BY run_id DESC LIMIT 1');

        return ($r ? mysqli_fetch_assoc($r) : null) ?: null;
    }

    /**
     * The stale watcher: alert when the newest good backup is older than the threshold. Only when backups are expected at all
     * (scheduled backups on, or at least one backup / run has ever existed).
     *
     * @return string ok | stale | none | not_expected
     */
    public static function watchStale(\mysqli $db, string $backupDir, bool $scheduledOn): string
    {
        $age = self::newestGoodAge($db, $backupDir);
        $hours = max(1, RecoverySettings::int($db, 'backup_stale_hours'));
        $state = self::staleState($age, $hours);
        self::watchNever($db, $age);   // "never backed up" has its own rule and cadence, scheduled or not
        if ($state === 'none') {
            return $scheduledOn ? 'none' : 'not_expected';
        }
        if ($state === 'ok') {
            RecoveryAlerts::clear($db, 'backup.stale');

            return 'ok';
        }
        $what = 'The newest successful backup is ' . round($age / 3600, 1) . ' hours old';
        RecoveryAlerts::raise($db, 'backup.stale', $what . " (limit $hours h)",
            "$what, and the limit is $hours hours.\n\nA backup that is not recent is a backup you cannot restore from. Check that the scheduled backup cron job is running (Admin > Server Status), look at Admin > Backup for the last error, and run a manual backup.",
            'backup.stale', ['age_seconds' => $age, 'limit_hours' => $hours]);

        return $state;
    }
}
