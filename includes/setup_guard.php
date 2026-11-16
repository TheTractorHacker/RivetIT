<?php

declare(strict_types=1);

/*
 * Guards for the browser setup wizard (setup/index.php), IT-DS-151.
 *
 * - setupInstallHasUsers(): the install already has staff users, so the wizard must not restore over it or re-run company setup.
 * - setupCsrfToken() / setupCsrfValid(): per-session token for the wizard's forms (there is no login yet to hang one on).
 */

if (!function_exists('setupInstallHasUsers')) {
    function setupInstallHasUsers(?mysqli $mysqli): bool
    {
        if ($mysqli === null) {
            return false;
        }
        try {
            $res = @mysqli_query($mysqli, 'SELECT COUNT(*) FROM users');
        } catch (\Throwable $e) {
            return false;   // no users table yet: a fresh or half-created database
        }
        if (!$res) {
            return false;
        }
        $row = mysqli_fetch_row($res);
        return $row !== null && (int) $row[0] > 0;
    }
}

if (!function_exists('setupCsrfToken')) {
    function setupCsrfToken(): string
    {
        if (empty($_SESSION['setup_csrf']) || !is_string($_SESSION['setup_csrf'])) {
            $_SESSION['setup_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['setup_csrf'];
    }
}

if (!function_exists('setupCsrfValid')) {
    function setupCsrfValid(mixed $submitted): bool
    {
        return is_string($submitted) && is_string($_SESSION['setup_csrf'] ?? null)
            && hash_equals($_SESSION['setup_csrf'], $submitted);
    }
}
