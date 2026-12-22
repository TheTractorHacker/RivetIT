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
