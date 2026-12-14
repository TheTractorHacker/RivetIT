<?php

declare(strict_types=1);

/*
 * IT-DS-4: enable_mfa used to verify the posted code against $_SESSION['mfa_token'] ?? '' - an empty seed, whose "valid" code anyone can
 * compute - and then wrote users.user_token = '' (MFA off), or replaced an enrolled user's seed, with no current factor asked for.
 *
 * mfaEnrolRefusal() is the single decision: enrolment proceeds only with a server-generated pending seed for this session, a current
 * factor when MFA is already on, and the account password when the account has one.
 */

/** True for a seed made by key32gen(): exactly 32 base32 characters. */
function mfaPendingSeedIsValid(string $seed): bool
{
    return preg_match('/^[A-Z2-7]{32}$/', $seed) === 1;
}

/**
 * @param string $pendingSeed     $_SESSION['mfa_token'] (the seed the server generated for this session)
 * @param bool   $alreadyEnrolled users.user_token is non-empty
 * @param bool   $currentFactorOk a valid current TOTP / recovery code was supplied (only asked for when $alreadyEnrolled)
 * @param bool   $passwordRequired the account has a local password to confirm
 * @param bool   $passwordOk      the posted current password matched
 * @return string|null a refusal reason code, or null when enrolment may proceed
 */
function mfaEnrolRefusal(string $pendingSeed, bool $alreadyEnrolled, bool $currentFactorOk, bool $passwordRequired, bool $passwordOk): ?string
{
    if (!mfaPendingSeedIsValid($pendingSeed)) {
        return 'no_pending_seed';
    }
    if ($alreadyEnrolled && !$currentFactorOk) {
        return 'current_factor_required';
    }
    if ($passwordRequired && !$passwordOk) {
        return 'password_required';
    }
    return null;
}
