<?php
declare(strict_types=1);

/*
 * IT-DS-9: the credential vault must never encrypt with a missing key.
 *
 * encryptCredentialEntry() / encryptOtpSecret() unwrap the vault master key from the session (ciphertext + IV) and the browser
 * cookie. When the vault is locked (SSO sign-in, remember-me restore, expired key cookie) one of the three is missing,
 * openssl_decrypt() returns false and openssl_encrypt() then pads the empty key with NUL bytes: the value was stored under an
 * all-zero AES key and the real master key could never read it back.
 *
 * vaultSessionMasterKey() returns the master key or null when it is not available; the encrypt helpers throw
 * VaultLockedException instead of using a zero key, and write handlers call vaultRequireUnlockedOrRefuse() first so the user
 * sees a clear message instead of an error page. The ciphertext format is unchanged.
 */

if (!class_exists('VaultLockedException', false)) {
    final class VaultLockedException extends \RuntimeException
    {
    }
}

if (!function_exists('vaultSessionMasterKey')) {
    /** The vault master key for this request, or null when the vault is locked / the key cannot be unwrapped. */
    function vaultSessionMasterKey(?array $session = null, ?array $cookie = null): ?string
    {
        $session ??= $_SESSION ?? [];
        $cookie  ??= $_COOKIE;

        $ct  = $session['user_encryption_session_ciphertext'] ?? '';
        $iv  = $session['user_encryption_session_iv'] ?? '';
        $key = $cookie['user_encryption_session_key'] ?? '';
        if (!is_string($ct) || !is_string($iv) || !is_string($key) || $ct === '' || $iv === '' || $key === '') {
            return null;
        }
        // openssl_decrypt warns on a wrong-length IV; a bad value simply means "locked".
        $master = @openssl_decrypt($ct, 'aes-128-cbc', $key, 0, $iv);
        if (!is_string($master) || $master === '') {
            return null;
        }

        return $master;
    }

    function vaultIsUnlocked(): bool
    {
        return vaultSessionMasterKey() !== null;
    }

    /** Same as vaultSessionMasterKey() but throws instead of returning null. */
    function vaultMasterKeyOrFail(): string
    {
        $k = vaultSessionMasterKey();
        if ($k === null) {
            throw new VaultLockedException('The credential vault is locked. Sign in with your password to unlock it.');
        }

        return $k;
    }

    /** For write handlers: flash a clear error and go back when the vault is locked. Returns normally only when unlocked. */
    function vaultRequireUnlockedOrRefuse(): void
    {
        if (vaultIsUnlocked()) {
            return;
        }
        flash_alert('The credential vault is locked, so nothing was saved. Sign out and sign in again with your password to unlock it.', 'error');
        redirect();
    }
}
