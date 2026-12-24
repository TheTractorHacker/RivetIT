<?php

declare(strict_types=1);

/*
 * IT-DS-104: "type your current password" checks on account-security actions (password change, recovery codes, MFA / passkey
 * enrolment) were unthrottled: a hijacked session could guess the password online. Failures are recorded as audit events
 * (no schema change) and the account is refused for a while after too many. Independent of Redis.
 */

const REAUTH_MAX_FAILURES = 5;
const REAUTH_WINDOW_SECONDS = 600;

/** Failed current-password checks recorded for this user inside the window. */
function reauthFailureCount(mysqli $mysqli, int $userId, int $windowSeconds = REAUTH_WINDOW_SECONDS): int
{
    $r = mysqli_fetch_row(mysqli_query(
        $mysqli,
        "SELECT COUNT(*) FROM audit_events WHERE event_type = 'auth.reauth_failed' AND actor_user_id = $userId AND created_at > (NOW() - INTERVAL " . (int) $windowSeconds . ' SECOND)'
    ));
    return (int) ($r[0] ?? 0);
}

function reauthIsLocked(mysqli $mysqli, int $userId, int $max = REAUTH_MAX_FAILURES): bool
{
    return reauthFailureCount($mysqli, $userId) >= $max;
}

function reauthRecordFailure(int $userId, string $action): void
{
    try {
        \ITFlow\Audit\AuditService::record('auth.reauth_failed', $userId, 'user', $userId, 'failed', "Wrong current password for $action");
    } catch (\RivetCore\Database\TransactionLostException $lost) { throw $lost; } catch (\Throwable $e) {
        error_log('reauth failure audit failed: ' . $e->getMessage());
    }
}

/**
 * Check a posted current password for a security action, with the throttle.
 * @return string 'ok' | 'locked' | 'wrong'
 */
function reauthCheckPassword(mysqli $mysqli, int $userId, string $storedHash, string $posted, string $action): string
{
    if (reauthIsLocked($mysqli, $userId)) {
        return 'locked';
    }
    if ($storedHash !== '' && password_verify($posted, $storedHash)) {
        return 'ok';
    }
    reauthRecordFailure($userId, $action);
    return 'wrong';
}


if (!function_exists('passkeyEnrolFreshSignIn')) {
    /**
     * IR27: an account that signs in through an identity provider (azure / oidc / odoo) or has no local password cannot confirm a password
     * when it adds a passkey. A passkey is a permanent sign-in credential that keeps working after the IdP account is disabled, so a live
     * session alone (a stolen cookie, same-origin script) must not be enough: the session must come from a FRESH sign-in. The sign-in
     * paths stamp $_SESSION['agent_auth_time'] (login.php, includes/oidc_portal.php, passkey_auth_complete.php); an old or missing stamp
     * means the user has to sign in again first.
     *
     * @param array $session $_SESSION
     */
    function passkeyEnrolFreshSignIn(array $session, ?int $now = null, int $windowSeconds = 600): bool
    {
        $at = (int) ($session['agent_auth_time'] ?? 0);
        $now ??= time();

        return $at > 0 && $at <= $now + 5 && ($now - $at) <= $windowSeconds;
    }
}
