<?php
declare(strict_types=1);

/**
 * Calendar feed tokens (agent/calendar_feed.php, agent/calendar.php). IT-DS-88.
 *
 * The feed URL has to work without a session, so its token is the credential. It used to be HMAC(user_id, installation_id); the
 * installation id is not secret, so anyone could compute any user's token. A token is now 256 random bits per user (table
 * user_calendar_tokens), created the first time the user opens the calendar page and replaced by "Regenerate calendar link".
 * The feed looks the presented token up; an old-formula token matches nothing.
 */

/** The user's current feed token, creating it on first use. Returns '' when the table is missing (database update pending). */
function calendarFeedToken(\mysqli $db, int $userId): string
{
    if ($userId <= 0) {
        return '';
    }
    try {
        $r = mysqli_query($db, "SELECT token FROM user_calendar_tokens WHERE user_id = $userId LIMIT 1");
        $row = $r ? mysqli_fetch_row($r) : null;
        if ($row && $row[0] !== '') {
            return (string) $row[0];
        }
        $token = bin2hex(random_bytes(32));
        // INSERT IGNORE: if two requests race, the first row wins and both then read it back.
        mysqli_query($db, "INSERT IGNORE INTO user_calendar_tokens (user_id, token) VALUES ($userId, '$token')");
        $r = mysqli_query($db, "SELECT token FROM user_calendar_tokens WHERE user_id = $userId LIMIT 1");
        $row = $r ? mysqli_fetch_row($r) : null;

        return $row ? (string) $row[0] : '';
    } catch (\Throwable $e) {
        return '';
    }
}

/** Replace the user's token with a fresh random one; the previous URL stops working at once. Returns the new token ('' on failure). */
function calendarFeedRotate(\mysqli $db, int $userId): string
{
    if ($userId <= 0) {
        return '';
    }
    try {
        $token = bin2hex(random_bytes(32));
        $ok = mysqli_query($db, "INSERT INTO user_calendar_tokens (user_id, token) VALUES ($userId, '$token') ON DUPLICATE KEY UPDATE token = VALUES(token), created_at = current_timestamp()");

        return $ok ? $token : '';
    } catch (\Throwable $e) {
        return '';
    }
}

/** The active agent a presented token belongs to, or null. Constant-time comparison on top of the exact-match lookup. */
function calendarFeedUserForToken(\mysqli $db, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    try {
        $r = mysqli_query($db, "SELECT u.user_id, u.user_name, t.token FROM user_calendar_tokens t
            JOIN users u ON u.user_id = t.user_id
            WHERE t.token = '$token' AND u.user_status = 1 AND u.user_archived_at IS NULL AND u.user_type = 1 LIMIT 1");
        $row = $r ? mysqli_fetch_assoc($r) : null;
    } catch (\Throwable $e) {
        return null;
    }

    return ($row && hash_equals((string) $row['token'], $token)) ? $row : null;
}
