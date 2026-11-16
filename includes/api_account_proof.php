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
