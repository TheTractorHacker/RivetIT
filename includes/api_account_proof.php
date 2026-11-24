<?php

declare(strict_types=1);

/*
 * Shared helpers for the mobile API's account endpoints (api/v1/me.php), added for the 2026-11-15 deep scan (IT-DS-110, IT-DS-111, IT-DS-167).
 * New file on purpose: functions.php is edited by other work.
 */

/**
 * Re-wrap the user's credential-vault key for a new password, without a browser session (the web handler uses the session's copy of
 * the key; the API has none). The old password is known and proven by the caller, so the key is opened with it and sealed again.
 * Returns the value for users.user_specific_encryption_ciphertext, or null when the user has no wrap or it cannot be opened
 * (then the column is left alone, which is what the API did before).
 */
function apiRewrapUserVaultKey(mysqli $mysqli, int $userId, string $oldPassword, string $newPassword): ?string
{
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, 'SELECT user_specific_encryption_ciphertext AS w FROM users WHERE user_id = ' . $userId . ' LIMIT 1'));
    $stored = (string) ($row['w'] ?? '');
    if ($stored === '') {
        return null;
    }
    // vw3 wrap (credential vault v3): rewrapped from the old password.
    $v3 = \ITFlow\Crypto\VaultV3::wrapForPasswordChange($mysqli, $userId, $newPassword, $oldPassword);
    if ($v3 !== null) {
        return $v3;
    }
    if (str_starts_with($stored, 'vw3:')) {
        return null;
    }
    // Legacy wrap: open it with the old password, seal the same key under the new one (same V2 layout as encryptUserSpecificKey()).
    $master = decryptUserSpecificKey($stored, $oldPassword);
    if ($master === false || $master === '' || $master === null) {
        return null;
    }
    $iv = randomString();
    $salt = randomString();
    $kdf = hash_pbkdf2('sha256', $newPassword, $salt, 100000, 16, true);
    $ct = openssl_encrypt((string) $master, 'aes-128-cbc', $kdf, 0, $iv);

    return $ct === false ? null : 'V2:' . $salt . $iv . $ct;
}

/**
 * IT-RT-IT-AUTH-4: serialise the "count denied attempts, verify the password, record the failure" sequence per user. Without it, parallel
 * guesses all read the same count and all get verified (40 parallel guesses checked 11 passwords instead of 5). The lock is a MariaDB
 * named lock on this connection, so it is also dropped if the request dies; $name separates unrelated proof surfaces' lock names.
 * @return bool false when the lock could not be taken within $waitSeconds (the caller answers 429)
 */
function apiAccountProofLockAcquire(mysqli $mysqli, int $userId, string $name = 'acctproof', int $waitSeconds = 5): bool
{
    // IT-RT2: GET_LOCK names are server-wide, not per database; two installs on one MariaDB server would block each other's users. The name carries a
    // digest of the database name (same pattern as vaultRevealLockName(); lock names are limited to 64 characters).
    $dbr = @mysqli_query($mysqli, 'SELECT DATABASE()');
    $dbrow = $dbr instanceof mysqli_result ? mysqli_fetch_row($dbr) : null;
    $key = substr(sha1((string) ($dbrow[0] ?? '')), 0, 12) . ':' . $name . ':' . $userId;
    $r = mysqli_query($mysqli, "SELECT GET_LOCK('" . mysqli_real_escape_string($mysqli, $key) . "', " . max(0, $waitSeconds) . ')');
    $row = $r instanceof mysqli_result ? mysqli_fetch_row($r) : null;
    if ((int) ($row[0] ?? 0) !== 1) {
        return false;
    }
    register_shutdown_function(static function () use ($mysqli, $key): void {
        try {
            @mysqli_query($mysqli, "SELECT RELEASE_LOCK('" . mysqli_real_escape_string($mysqli, $key) . "')");
        } catch (\Throwable $e) { /* the connection closing releases it */ }
    });

    return true;
}

/** True when the user has had 5 or more denied account-proof attempts through the API in the last 10 minutes (works without Redis). */
function apiAccountProofLocked(mysqli $mysqli, int $userId): bool
{
    $r = mysqli_fetch_row(mysqli_query(
        $mysqli,
        "SELECT COUNT(*) FROM audit_events WHERE event_type = 'auth.api_account_proof' AND action = 'denied' AND actor_user_id = $userId AND created_at > (NOW() - INTERVAL 10 MINUTE)"
    ));

    return (int) ($r[0] ?? 0) >= 5;
}

/** Record one denied account-proof attempt (a wrong current password or second factor on PUT /api/v1/me). */
function apiAccountProofDenied(int $userId, string $why): void
{
    \ITFlow\Audit\AuditService::record('auth.api_account_proof', $userId, 'user', $userId, 'denied', 'API account change refused: ' . $why, ['via' => 'api']);
}

/**
 * IT-DS-twin-R25 / R18: the mobile sign-in matches a user by display name OR e-mail and, on a tie, picks the lowest user_id. A staff
 * member who sets THEIR display name to a colleague's display name (or e-mail), or their e-mail to a colleague's display name, takes over
 * that colleague's login: the colleague's correct password is then checked against the wrong row and the failures are counted there.
 * So a name or e-mail that equals another ACTIVE staff user's name or e-mail is refused - but only when the value is being CHANGED, so
 * two people who already share a display name can still edit their phone number or signature (R18).
 * $nameSql / $emailSql are already SQL-escaped. Returns true when the change must be refused.
 */
function accountIdentifierClash(mysqli $mysqli, int $userId, string $nameSql, string $emailSql, bool $nameChanged, bool $emailChanged): bool
{
    $conds = ["user_email = '$emailSql'", "user_email = '$nameSql'"];   // another account's e-mail is never acceptable
    if ($emailChanged) {
        $conds[] = "user_name = '$emailSql'";
    }
    if ($nameChanged) {
        $conds[] = "user_name = '$nameSql'";
    }
    $res = mysqli_query($mysqli, "SELECT 1 FROM users WHERE user_id <> $userId AND user_type = 1 AND user_archived_at IS NULL AND (" . implode(' OR ', $conds) . ') LIMIT 1');

    return $res instanceof mysqli_result && mysqli_num_rows($res) > 0;
}
