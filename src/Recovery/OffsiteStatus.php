<?php

namespace ITFlow\Recovery;

/**
 * Is there a copy of the backups anywhere but this server? Behind the "Backups are only on this server" notice on Admin > Backup
 * and the administrator's "Backups are made outside RivetIT" setting (recovery_settings, key external_backups).
 */
final class OffsiteStatus
{
    /** A successful off-site copy counts for this long (long enough for a weekly schedule with some slack). */
    public const RECENT_DAYS = 35;

    /** The reason shown when the newest off-site copy was made of a backup that has no uploads/. */
    public const NO_UPLOADS_REASON = 'the off-site copy does not hold the files in uploads/';

    /** The administrator says this install is backed up by something outside the application. */
    public static function externalDeclared(\mysqli $db): bool
    {
        return RecoverySettings::get($db, 'external_backups') === '1';
    }

    /**
     * True when a run in the last RECENT_DAYS recorded a successful off-site copy: the in-app S3 upload or the off-site step of
     * deploy/backup.sh (run_offsite_result "ok: ..."). Configured storage that has never received a copy does not count.
     */
    public static function hasRecentCopy(\mysqli $db): bool
    {
        if (!BackupStatus::available($db)) {
            return false;
        }
        $days = self::RECENT_DAYS;
        $r = @mysqli_query($db, "SELECT 1 FROM backup_runs WHERE run_offsite_result LIKE 'ok:%' AND run_started_at > NOW() - INTERVAL $days DAY LIMIT 1");

        return (bool) ($r && mysqli_num_rows($r) > 0);
    }

    /** What to say when no in-app upload is attempted: switched off, or switched on with nowhere to send it. */
    public static function offText(bool $enabled, string $bucket): string
    {
        return $enabled && $bucket === '' ? 'off-site copy is on, but no bucket is set' : 'off-site copy is off';
    }

    /**
     * The newest off-site copy attempt of the last RECENT_DAYS, when it failed: ['at' => datetime, 'reason' => safe text,
     * 'raw' => the stored result, 'file' => backup file name]. Null when the newest attempt worked or there was none.
     * Runs with no attempt (switched off, not configured) are not attempts and do not hide an earlier failure.
     *
     * @return array{at:string,reason:string,raw:string,file:string}|null
     */
    public static function lastFailure(\mysqli $db): ?array
    {
        if (!BackupStatus::available($db)) {
            return null;
        }
        $days = self::RECENT_DAYS;
        $r = @mysqli_query($db, "SELECT run_offsite_result, run_file, COALESCE(run_finished_at, run_started_at) AS at FROM backup_runs
                                 WHERE (run_offsite_result LIKE 'ok:%' OR run_offsite_result LIKE 'failed%') AND run_started_at > NOW() - INTERVAL $days DAY
                                 ORDER BY run_id DESC LIMIT 1");
        $row = $r ? mysqli_fetch_assoc($r) : null;
        if (!$row || !str_starts_with((string) $row['run_offsite_result'], 'failed')) {
            return null;
        }
        $raw = (string) $row['run_offsite_result'];

        return ['at' => (string) $row['at'], 'reason' => self::storedReason($raw), 'raw' => $raw, 'file' => (string) $row['run_file']];
    }

    /**
     * The safe wording for a stored 'failed: ...' result (from the in-app upload or deploy/backup.sh). The stored text can name the
     * endpoint, the bucket or the file, so nothing from it is repeated except a storage service error code.
     */
    public static function storedReason(string $result): string
    {
        $text = trim((string) preg_replace('/^failed:?/', '', $result));
        if (str_starts_with($text, 'uploads/ is not in this backup')) {
            return self::NO_UPLOADS_REASON;
        }
        if (preg_match('/^(AccessDenied|InvalidAccessKeyId|SignatureDoesNotMatch|Forbidden):/', $text)) {
            return 'the storage service rejected the credentials or permissions';
        }
        if (str_starts_with($text, 'NoSuchBucket:')) {
            return 'the storage service says the bucket does not exist';
        }
        if (preg_match('/^([A-Z][A-Za-z]{2,39}):/', $text, $m) && !preg_match('/(Error|Exception)$/', $m[1])) {
            return "the storage service returned {$m[1]}";
        }
        if (preg_match('/^could not copy /', $text)) {
            return 'the copy to off-site storage failed (see the backup script log)';
        }
        if (preg_match('/ bytes at the destination, expected /', $text)) {
            return 'the copy at the destination is missing or incomplete';
        }
        if (preg_match('/cURL error|could not resolve|connection|timed out/i', $text)) {
            return 'the storage service could not be reached';
        }

        return 'the upload did not complete (see the app log)';
    }

    /** Should the "only on this server" notice be shown? */
    public static function localOnly(\mysqli $db): bool
    {
        return !self::externalDeclared($db) && !self::hasRecentCopy($db);
    }

    /**
     * A short reason for a failed upload that is safe to put in a notification: never the SDK's message, which can carry the
     * endpoint, the bucket name or a key id.
     */
    public static function failureReason(\Throwable $e): string
    {
        $code = method_exists($e, 'getAwsErrorCode') ? (string) $e->getAwsErrorCode() : '';
        if (in_array($code, ['AccessDenied', 'InvalidAccessKeyId', 'SignatureDoesNotMatch', 'Forbidden'], true)) {
            return 'the storage service rejected the credentials or permissions';
        }
        if ($code === 'NoSuchBucket') {
            return 'the storage service says the bucket does not exist';
        }
        if (preg_match('/^[A-Za-z]{3,40}$/', $code)) {
            return "the storage service returned $code";
        }
        if (preg_match('/cURL error|could not resolve|connection|timed out/i', $e->getMessage())) {
            return 'the storage service could not be reached';
        }

        return 'the upload did not complete (see the app log)';
    }
}
