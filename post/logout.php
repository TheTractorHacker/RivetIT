<?php

/*
 * RivetIT - Logout
 */

if (isset($_GET['logout']) || isset($_POST['logout'])) {

    // IT-RT2-AUTH-8: a bare GET (an <img>, a link on another site) must not end the session. A POST with the session's CSRF token, or a GET carrying
    // it (the Sign out links), signs out; anything else gets a one-button confirmation page, so an old bookmark or link still works.
    if (!logoutRequestAuthorised()) {
        logoutConfirmPage();
    }
    $presented_login_key = !empty($_SESSION['login_key_presented']);

    // Logging
    logAction("Logout", "Success", "$session_name logged out");
    
    mysqli_query($mysqli, "UPDATE users SET user_php_session = '' WHERE user_id = $session_user_id");

    // "Stay signed in" leaves a rememberme cookie + remember_tokens row that
    // includes/auth_check.php uses to silently re-establish a full session -
    // without this, logging out wouldn't actually end the session.
    if (!empty($_COOKIE['rememberme'])) {
        $remember_hash = mysqli_real_escape_string($mysqli, hash('sha256', $_COOKIE['rememberme']));
        mysqli_query($mysqli, "DELETE FROM remember_tokens WHERE remember_token_token = '$remember_hash'");
        setcookie('rememberme', '', time() - 3600, '/', null, true, true);
        unset($_COOKIE['rememberme']);
    }

    // Mark this browser's Active sessions row as ended (the row is kept for the history until the nightly purge).
    if (!empty($_SESSION['sec_row'])) {
        $sec_row_id = intval($_SESSION['sec_row']);
        @mysqli_query($mysqli, "UPDATE user_sessions SET session_revoked_at = NOW(), session_revoked_reason = 'signed_out' WHERE session_row_id = $sec_row_id AND session_revoked_at IS NULL");
    }

    setcookie("PHPSESSID", '', time() - 3600, "/");
    unset($_COOKIE['PHPSESSID']);

    setcookie("user_encryption_session_key", '', time() - 3600, "/");
    unset($_COOKIE['user_encryption_session_key']);

    setcookie("user_extension_key", '', time() - 3600, "/");
    unset($_COOKIE['user_extension_key']);

    session_unset();
    session_destroy();

    if ($config_login_key_required == 1) {
        // IT-RT-IT-AUTH-8: the key stays out of the URL; a short-lived HttpOnly cookie tells login.php the key was presented.
        // IT-RT2-AUTH-8: only a session that itself presented the key at sign-in (a flag set by login.php) gets the pass, never a
        // remember-me restore or a department login that never needed the key.
        require_once __DIR__ . '/../includes/security_policy.php';
        if ($presented_login_key) {
            secLoginKeyPassSet((string) $config_login_key_secret);
        }
        header('Location: ../../login.php');
    } else {
        header('Location: ../../login.php');
    }
}

?>
