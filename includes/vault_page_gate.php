<?php

declare(strict_types=1);

/*
 * IT-DS-20: includes/vault_reveal.php (vaultReveal) adds a password step-up and a per-user reveal cap, but only agent/credential_reveal.php
 * used it. Pages that decrypt a credential straight into the response (credential view / edit pop-ups, share-link creation, the OTP
 * code endpoint) skipped both. vaultPageGateReason() lets them ask the same two questions before decrypting anything.
 */

require_once __DIR__ . '/security_policy.php';
require_once __DIR__ . '/vault_reveal.php';

/**
 * @param array $session the session array ($_SESSION): vault_stepup_at is read
 * @return string|null 'stepup' (password due again), 'rate_limited' (reveal cap reached) or null (may decrypt)
 */
function vaultPageGateReason(mysqli $mysqli, array $session, int $userId, bool $hasLocalPassword, ?int $now = null): ?string
{
    if (vaultStepUpDue($session, secSettingInt('vault_stepup_minutes', $mysqli), $hasLocalPassword, $now)) {
        return 'stepup';
    }
    if (vaultRevealCount($mysqli, $userId) >= secSettingInt('vault_reveal_limit', $mysqli)) {
        return 'rate_limited';
    }
    return null;
}

/** Does the signed-in user have a local password (so a step-up applies)? */
function vaultUserHasLocalPassword(mysqli $mysqli, int $userId): bool
{
    $r = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_auth_method FROM users WHERE user_id = $userId"));
    return strtolower((string) ($r['user_auth_method'] ?? 'local')) === 'local';
}

/** The reason for the signed-in session right now, or null. */
function vaultPageGateForSession(mysqli $mysqli): ?string
{
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    return vaultPageGateReason($mysqli, $_SESSION, $uid, vaultUserHasLocalPassword($mysqli, $uid));
}

/** Pop-up body (modal JSON content) telling the user what to do instead of showing secrets. */
function vaultPageGateModalHtml(string $reason): string
{
    $msg = $reason === 'rate_limited'
        ? 'You have revealed the maximum number of credentials for now. Try again in a few minutes.'
        : 'For your security, enter your password again before viewing credentials: open the Credentials list and use the eye icon on any entry, then reopen this window.';
    return '<div class="modal-header bg-dark text-white"><h5 class="modal-title"><i class="fas fa-fw fa-lock me-2"></i>Confirm it is you</h5>'
        . '<button type="button" class="close text-white" data-bs-dismiss="modal"><span>&times;</span></button></div>'
        . '<div class="modal-body"><div class="alert alert-warning mb-0">' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</div></div>';
}
