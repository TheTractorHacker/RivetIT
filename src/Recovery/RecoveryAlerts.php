<?php

namespace ITFlow\Recovery;

/**
 * One way to raise a recovery alert: an in-app notification, an email to the administrator address, and (when the event bus is
 * loaded) a webhook/automation event. Alerts are de-duplicated per key for alert_repeat_hours (default 24, a recovery setting) so a
 * problem that stays broken produces one message a day, not one per cron tick. The first occurrence is always immediate.
 */
final class RecoveryAlerts
{
    /** The default of the alert_repeat_hours setting (was 6 before 26.10.43). */
    public const DEDUPE_HOURS = 24;

    /** The configured repeat window in hours (1 to 720). */
    public static function repeatHours(\mysqli $db): int
    {
        return max(1, min(720, RecoverySettings::int($db, 'alert_repeat_hours')));
    }

    /** Reminder interval for backup problems that stay as they are (off-site copy failing, no backup ever made). */
    public const WEEKLY_HOURS = 168;

    /** The repeat window as the mail footer words it. */
    public static function windowText(int $hours): string
    {
        return $hours === self::WEEKLY_HOURS ? '7 days' : "$hours hours";
    }

    /** One alert when the problem starts, then a weekly reminder while it continues. */
    public static function raiseWeekly(\mysqli $db, string $key, string $subject, string $body, string $event, array $payload = []): bool
    {
        return self::raise($db, $key, $subject, $body, $event, $payload, '/admin/backup.php', self::WEEKLY_HOURS);
    }

    /** Pure: may an alert whose last send was $lastSentTs be sent again at $nowTs? */
    public static function dueAgain(?int $lastSentTs, int $nowTs, int $dedupeHours = self::DEDUPE_HOURS): bool
    {
        return $lastSentTs === null || ($nowTs - $lastSentTs) >= $dedupeHours * 3600;
    }

    /**
     * Claims the right to send $key (atomic: only the caller whose UPDATE/INSERT changes the row proceeds), returning true when
     * this call should send. Fails open to "send" when the table is missing, so an alert is never lost to a missing migration.
     */
    public static function claim(\mysqli $db, string $key, string $message, ?int $hours = null): bool
    {
        $r = @mysqli_query($db, "SHOW TABLES LIKE 'recovery_alerts'");
        if (!$r || mysqli_num_rows($r) === 0) {
            return true;
        }
        $hours = max(1, $hours ?? self::repeatHours($db));
        $k = mysqli_real_escape_string($db, substr($key, 0, 120));
        $m = mysqli_real_escape_string($db, substr($message, 0, 500));
        // First alert for this key.
        if (@mysqli_query($db, "INSERT IGNORE INTO recovery_alerts (alert_key, alert_last_sent_at, alert_last_message) VALUES ('$k', NOW(), '$m')")
            && mysqli_affected_rows($db) === 1) {
            return true;
        }
        // Existing row: re-arm only when the dedupe window has passed. The conditional UPDATE is the atomic claim.
        @mysqli_query($db, "UPDATE recovery_alerts SET alert_last_sent_at = NOW(), alert_last_message = '$m', alert_send_count = alert_send_count + 1
                            WHERE alert_key = '$k' AND alert_last_sent_at <= NOW() - INTERVAL $hours HOUR");

        return mysqli_affected_rows($db) === 1;
    }

    /** Is there alert state for this key (an alert was sent and the condition has not cleared)? */
    public static function exists(\mysqli $db, string $key): bool
    {
        $k = mysqli_real_escape_string($db, substr($key, 0, 120));
        $r = @mysqli_query($db, "SELECT 1 FROM recovery_alerts WHERE alert_key = '$k' LIMIT 1");

        return (bool) ($r && mysqli_num_rows($r) > 0);
    }

    /**
     * A one-off informational notice (for example "recovered"): in-app notification and email, no de-dupe, no event.
     */
    public static function notice(\mysqli $db, string $subject, string $body, string $link = '/admin/backup.php'): void
    {
        if (function_exists('appNotify')) {
            try {
                appNotify('Recovery', $subject, $link);
            } catch (\Throwable $e) {
                error_log('RecoveryAlerts: appNotify failed: ' . $e->getMessage());
            }
        }
        self::email($db, $subject, $body, ('Sent by the ' . (defined('APP_NAME') ? APP_NAME : 'RivetIT') . ' recovery monitor. This notice is sent once.'));
        if (function_exists('logApp')) {
            logApp('Recovery', 'info', $subject);
        }
    }

    /** Forget a key so the next failure alerts immediately (used when the condition clears). True when there was alert state. */
    public static function clear(\mysqli $db, string $key): bool
    {
        $k = mysqli_real_escape_string($db, substr($key, 0, 120));
        @mysqli_query($db, "DELETE FROM recovery_alerts WHERE alert_key = '$k'");

        return mysqli_affected_rows($db) > 0;
    }

    /** Announces a recovery once: only when an alert for $key had been raised; its state is removed so the next failure alerts at once. */
    public static function recovered(\mysqli $db, string $key, string $subject, string $body, string $link = '/admin/backup.php'): bool
    {
        if (!self::clear($db, $key)) {
            return false;
        }
        self::notice($db, $subject, $body, $link);

        return true;
    }

    /** @return list<string> distinct recipient addresses */
    public static function recipients(\mysqli $db): array
    {
        $explicit = trim(RecoverySettings::get($db, 'alert_email'));
        $list = [];
        if ($explicit !== '') {
            foreach (preg_split('/[,;\s]+/', $explicit) ?: [] as $a) {
                if (filter_var($a, FILTER_VALIDATE_EMAIL)) {
                    $list[strtolower($a)] = $a;
                }
            }
        }
        if ($list === []) {
            $res = @mysqli_query($db, "SELECT u.user_email FROM users u JOIN user_roles r ON r.role_id = u.user_role_id
                                      WHERE u.user_type = 1 AND u.user_status = 1 AND u.user_archived_at IS NULL AND r.role_is_admin = 1 AND u.user_email <> ''");
            while ($res && ($row = mysqli_fetch_assoc($res))) {
                if (filter_var($row['user_email'], FILTER_VALIDATE_EMAIL)) {
                    $list[strtolower($row['user_email'])] = $row['user_email'];
                }
            }
        }

        return array_values($list);
    }

    /**
     * @param string               $key     de-dupe key, e.g. 'backup.failed' or 'sync.rmm.3'
     * @param string               $event   event-bus id (backup.failed, backup.stale, restore_drill.failed, integration.sync_failed ...)
     * @param array<string,mixed>  $payload event data
     * @return bool true when the alert was sent, false when suppressed by the de-dupe window
     */
    public static function raise(\mysqli $db, string $key, string $subject, string $body, string $event, array $payload = [], string $link = '/admin/backup.php', ?int $repeatHours = null): bool
    {
        if (!self::claim($db, $key, $subject, $repeatHours)) {
            return false;
        }
        if (function_exists('appNotify')) {
            try {
                appNotify('Recovery', $subject, $link);
            } catch (\Throwable $e) {
                error_log('RecoveryAlerts: appNotify failed: ' . $e->getMessage());
            }
        }
        self::email($db, $subject, $body, ('Sent by the ' . (defined('APP_NAME') ? APP_NAME : 'RivetIT') . ' recovery monitor. The same alert is not repeated for ') . self::windowText($repeatHours ?? self::repeatHours($db)) . '.');
        if (!function_exists('rivetEmitEvent') && is_file(dirname(__DIR__, 2) . '/includes/event_bus.php')) {
            require_once dirname(__DIR__, 2) . '/includes/event_bus.php';   // the same lazy load queueWebhookEvent() does
        }
        if (function_exists('rivetEmitEvent')) {
            try {
                rivetEmitEvent($event, $payload + ['message' => $subject]);
            } catch (\Throwable $e) {
                error_log('RecoveryAlerts: event failed: ' . $e->getMessage());
            }
        }
        if (function_exists('logApp')) {
            logApp('Recovery', 'error', $subject);
        }

        return true;
    }

    private static function email(\mysqli $db, string $subject, string $body, string $footer): void
    {
        if (!function_exists('addToMailQueue')) {
            return;
        }
        $to = self::recipients($db);
        if ($to === []) {
            return;
        }
        $res = @mysqli_query($db, 'SELECT config_mail_from_email, config_mail_from_name FROM settings WHERE company_id = 1');
        $row = $res ? (mysqli_fetch_assoc($res) ?: []) : [];
        $from = (string) ($row['config_mail_from_email'] ?? '');
        if ($from === '') {
            return;   // no sender configured: the in-app notification still went out
        }
        $fromName = (string) ($row['config_mail_from_name'] ?? '') ?: (defined('APP_NAME') ? APP_NAME : 'RivetIT');
        $html = '<p>' . nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')) . '</p><p style="color:#888">' . htmlspecialchars($footer, ENT_QUOTES, 'UTF-8') . '</p>';
        $queue = [];
        foreach ($to as $addr) {
            $queue[] = ['from' => $from, 'from_name' => $fromName, 'recipient' => $addr, 'recipient_name' => $addr,
                'subject' => ('[' . (defined('APP_NAME') ? APP_NAME : 'RivetIT') . '] ') . $subject, 'body' => $html];
        }
        try {
            addToMailQueue($queue);
        } catch (\Throwable $e) {
            error_log('RecoveryAlerts: mail queue failed: ' . $e->getMessage());
        }
    }
}
