<?php

declare(strict_types=1);

/*
 * Credentials a staff account holds besides its password and browser sessions (IT-DS-17, IT-DS-82):
 * mobile bearer tokens (with the cached vault key), portal API tokens, MCP OAuth grants, passkeys, remember-me cookies and the SSO / MCP
 * identity links. A password reset, disable or archive must end the ones that would otherwise keep working or come back on restore.
 * Every step tolerates a table that this install does not have yet.
 */

if (!function_exists('userRevokeBearerCredentials')) {
    /**
     * IT-RT13: $ownChangeFromIp = the address of the request when the OWNER changes their own password. If that address is already recognised for the account (inside the 30-day window) ONLY that address is kept
     * (IT-RT14; the owner would otherwise be locked out of their own network, but an address an attacker used with the old password must not stay recognised). They are cleared
     * for an administrator's reset (null), a disable, a removed login, or when the owner changes the password from an address that is not recognised.
     */
    function userRevokeBearerCredentials(mysqli $mysqli, int $userId, ?string $keepApiTokenHash = null, ?string $ownChangeFromIp = null): void
    {
        foreach (['api_tokens', 'portal_api_tokens'] as $table) {
            try {
                $keep = ($table === 'api_tokens' && $keepApiTokenHash !== null && $keepApiTokenHash !== '')
                    ? " AND token_hash <> '" . mysqli_real_escape_string($mysqli, $keepApiTokenHash) . "'" : '';
                mysqli_query($mysqli, "DELETE FROM `$table` WHERE token_user_id = $userId$keep");
            } catch (\Throwable $e) {
                // table not present on this install
            }
        }
        try {
            // IT-RT12: the "this account signed in from this address" record (DB 2.6.238) ends with the credentials (a password reset, a removed login): the addresses of a
            // deleted user, or of an account whose password was just reset, must not stay recognised. IT-RT13: not for the owner's own change from a recognised address.
            // IT-RT14: the helper is defined in includes/redis_guards.php, which the agent web (agent/user/post/profile.php) and the department portal (client/post.php) do not load:
            // load it here (the R13 keep branch was dead code on those paths). A helper that cannot be loaded means "not recognised": everything is cleared.
            if (!function_exists('rivetAddressBucket') && is_file(__DIR__ . '/redis_guards.php')) {
                try {
                    require_once __DIR__ . '/redis_guards.php';
                } catch (\Throwable $e) {
                    // fall through: nothing is kept
                }
            }
            $keepBucket = '';
            if ($ownChangeFromIp !== null && $ownChangeFromIp !== '' && function_exists('rivetAddressBucket')) {
                $bk = mysqli_real_escape_string($mysqli, rivetAddressBucket($ownChangeFromIp));
                // only a row inside the 30-day recognition window counts as "recognised". IT-RT15: on the clock last_seen is WRITTEN on and rivetRecognisedTable() reads on (rivetGuardNow,
                // the install's local time), not UTC_TIMESTAMP(): the two drifted by the zone offset (up to 14 h at the edge of the window)
                $nowSql = function_exists('rivetGuardNow') ? rivetGuardNow($mysqli) : 'NOW()';
                $res = mysqli_query($mysqli, "SELECT 1 FROM login_recognition WHERE user_id = $userId AND bucket = '$bk' AND last_seen > ($nowSql - INTERVAL 30 DAY) LIMIT 1");
                if ($res && mysqli_num_rows($res) > 0) {
                    $keepBucket = $bk;
                }
            }
            // IT-RT14: keep ONLY the address the owner is changing the password from (they would otherwise be locked out of their own network); every other recognised address,
            // including one an attacker signed in from with the old password, is forgotten and re-learned on the next sign-in.
            mysqli_query($mysqli, "DELETE FROM login_recognition WHERE user_id = $userId" . ($keepBucket !== '' ? " AND bucket <> '$keepBucket'" : ''));
        } catch (\Throwable $e) {
            // the database is not on 2.6.238 yet
        }
        try {
            if (class_exists('ITFlow\\Mcp\\OAuth\\OAuthStore')) {
                (new \ITFlow\Mcp\OAuth\OAuthStore($mysqli))->revokeGrantsOfUser($userId, 'credentials_revoked');
            }
        } catch (\Throwable $e) {
            // MCP not installed
        }
    }
}

if (!function_exists('userRevokeAllLoginCredentials')) {
    function userRevokeAllLoginCredentials(mysqli $mysqli, int $userId): void
    {
        userRevokeBearerCredentials($mysqli, $userId);
        $steps = [
            "DELETE FROM user_passkeys WHERE passkey_user_id = $userId",
            "DELETE FROM remember_tokens WHERE remember_token_user_id = $userId",
            "UPDATE users SET user_passkey_enc_ciphertext = NULL, user_passkey_enc_iv = NULL, user_passkey_bootstrap_key = NULL,
                user_sso_issuer = NULL, user_sso_subject = NULL, user_oidc_issuer = NULL, user_oidc_subject = NULL, user_token = NULL
                WHERE user_id = $userId AND user_type = 1",
        ];
        foreach ($steps as $sql) {
            try {
                mysqli_query($mysqli, $sql);
            } catch (\Throwable $e) {
                // column or table not present on this install
            }
        }
        if (function_exists('secRecoveryCodesDelete')) {
            try {
                secRecoveryCodesDelete($mysqli, $userId);
            } catch (\Throwable $e) {
            }
        }
        if (function_exists('secSessionRevokeAll')) {
            secSessionRevokeAll($mysqli, $userId, null, 'account_closed');
        }
    }
}

if (!function_exists('userRevokeOtherLogins')) {
    /**
     * A change to HOW an account signs in (passkey added or removed, MFA turned on or off, "sign out everywhere", an administrator resetting MFA or a
     * passkey) ends every other way into it: other browser sessions (all of them when $keepSessionRow is null), remember-me cookies, mobile / portal API tokens
     * with their cached vault key, and MCP grants (IT-DS-17). $keepSessionRow = the browser that made the change.
     */
    function userRevokeOtherLogins(mysqli $mysqli, int $userId, ?int $keepSessionRow, string $reason): int
    {
        try {
            mysqli_query($mysqli, "DELETE FROM remember_tokens WHERE remember_token_user_id = $userId");
        } catch (\Throwable $e) {
        }
        $ended = function_exists('secSessionRevokeAll') ? secSessionRevokeAll($mysqli, $userId, $keepSessionRow, $reason) : 0;
        userRevokeBearerCredentials($mysqli, $userId);

        return $ended;
    }
}
