<?php

declare(strict_types=1);

/*
 * Employee (portal) API tokens: revocation helper (IT-DS-109). A portal API token (portal_api_tokens, api/v1/portal_auth.php) must end when its
 * login's password, 2FA or sign-in method changes, as remember-me cookies do. Call this next to every remember_tokens purge for a portal login:
 * client/post.php (password change, 2FA enable/disable, profile e-mail), client/login_reset.php, agent/post/contact.php (password or auth-method
 * change, archive, anonymise).
 */

/** Delete every employee API token of one portal login. Returns the number of tokens ended. */
function portalApiRevokeTokens(mysqli $mysqli, int $userId): int
{
    mysqli_query($mysqli, 'DELETE FROM portal_api_tokens WHERE token_user_id = ' . $userId);

    return max(0, (int) mysqli_affected_rows($mysqli));
}
