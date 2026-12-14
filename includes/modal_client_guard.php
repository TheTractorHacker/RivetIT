<?php

declare(strict_types=1);

/*
 * IT-DS-21: many "add" / bulk pop-ups take ?client_id= from the request and list that department's rows without checking that the
 * signed-in agent may open the department. modal_header.php now applies the same rule as enforceClientAccess() once, for every
 * agent pop-up, and answers HTTP 403 JSON instead of the redirect enforceClientAccess() uses on full pages.
 */

/**
 * Same decision as enforceClientAccess(): admins and department 0 always; a user with no user_client_permissions rows may open
 * every department; otherwise only the listed ones.
 */
function modalClientAccessAllowed(mysqli $mysqli, int $userId, bool $isAdmin, int $clientId): bool
{
    if ($isAdmin || $clientId === 0) {
        return true;
    }
    if ($clientId < 0 || $userId <= 0) {
        return false;
    }
    $rows = [];
    $res = mysqli_query($mysqli, "SELECT client_id FROM user_client_permissions WHERE user_id = $userId");
    while ($res && ($r = mysqli_fetch_row($res))) {
        $rows[] = (int) $r[0];
    }
    return $rows === [] || in_array($clientId, $rows, true);
}

/** Does this request address an agent pop-up (not an admin one)? */
function modalIsAgentPopup(string $scriptName): bool
{
    return str_contains($scriptName, '/agent/modals/') || str_starts_with($scriptName, '/modals/');
}
