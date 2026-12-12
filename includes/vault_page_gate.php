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
 * The ONE decision both gates use (this file's page gate and includes/vault_reveal_guard.php, IT-DS-20): is the password step-up due,
 * or has the user hit the per-user reveal cap? Check only; nothing is counted or recorded here.
 *
 * @param array $session the session array ($_SESSION): vault_stepup_at is read
 * @return string|null 'stepup' (password due again), 'rate_limited' (reveal cap reached) or null (may decrypt)
 */
function vaultGateDecision(mysqli $mysqli, array $session, int $userId, bool $hasLocalPassword, int $stepMinutes, int $limit, ?int $now = null): ?string
{
    if (vaultStepUpDue($session, $stepMinutes, $hasLocalPassword, $now)) {
        return 'stepup';
    }
    if (vaultRevealCount($mysqli, $userId) >= $limit) {
        return 'rate_limited';
    }
    return null;
}

/** Record and announce (once per window) that a user hit the reveal cap. Shared by both gates. */
function vaultAnnounceRateLimited(mysqli $mysqli, int $userId, string $userName, int $limit, string $via): void
{
    $already = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM audit_events WHERE event_type = 'vault.reveal_rate_limited' AND actor_user_id = $userId AND created_at > (NOW() - INTERVAL " . VAULT_REVEAL_WINDOW_SECONDS . ' SECOND)'));
    if ((int) ($already[0] ?? 0) === 0) {
        if (class_exists(\ITFlow\Audit\AuditService::class)) {
            \ITFlow\Audit\AuditService::record('vault.reveal_rate_limited', $userId, 'user', $userId, 'blocked', $userName . " exceeded $limit credential reveals in 10 minutes", ['limit' => $limit, 'via' => $via]);
        }
        vaultNotifyRateLimited($mysqli, $userId, $userName, $limit);
    }
}

/**
 * @param array $session the session array ($_SESSION): vault_stepup_at is read
 * @return string|null 'stepup' (password due again), 'rate_limited' (reveal cap reached) or null (may decrypt)
 */
function vaultPageGateReason(mysqli $mysqli, array $session, int $userId, bool $hasLocalPassword, ?int $now = null): ?string
{
    return vaultGateDecision($mysqli, $session, $userId, $hasLocalPassword, secSettingInt('vault_stepup_minutes', $mysqli), secSettingInt('vault_reveal_limit', $mysqli), $now);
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
    $reason = vaultPageGateReason($mysqli, $_SESSION, $uid, vaultUserHasLocalPassword($mysqli, $uid));
    if ($reason === 'rate_limited') {
        global $session_name;
        vaultAnnounceRateLimited($mysqli, $uid, (string) ($session_name ?? 'User'), secSettingInt('vault_reveal_limit', $mysqli), 'page_gate');   // same audit event + admin notice as the guard
    }
    $GLOBALS['vault_reveal_denied_reason'] = $reason ?? '';
    return $reason;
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
