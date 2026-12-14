<?php
declare(strict_types=1);

/**
 * Decisions for the customer portal (client/post.php) that must not depend on the UI hiding a button.
 */

/**
 * True when a users row is anything other than a plain department (portal) login: an agent or admin account (user_type 1), or a
 * portal login that an administrator gave an agent module role (user_role_id > 0, see includes/load_user_session.php). A department
 * contact, even the primary one, must never rewrite such a login: changing its email or auth method and pulling a password reset
 * is an account takeover that reaches /agent/ modules (IT-DS-26).
 *
 * @param array<string,mixed>|null $userRow user_type and user_role_id of the login row; null (no login row) is not staff.
 */
function portalLoginIsStaff(?array $userRow): bool
{
    if ($userRow === null) {
        return false;
    }
    if (isset($userRow['user_type']) && (int) $userRow['user_type'] !== 2) {
        return true;
    }

    return (int) ($userRow['user_role_id'] ?? 0) > 0;
}

/**
 * Purify customer-supplied rich text for staff notification e-mail: the app's strict policy, http/https links only. The input is the raw
 * (not SQL-escaped) text; the result is HTML-safe to place in a mail body (IT-DS-123).
 */
function portalPurifyForMail(string $html): string
{
    require_once __DIR__ . '/../plugins/htmlpurifier/HTMLPurifier.standalone.php';
    require_once __DIR__ . '/../plugins/htmlpurifier/rivet_html_policy.php';
    $config = \HTMLPurifier_Config::createDefault();
    rivet_html_policy_apply($config, 'strict');
    $config->set('Cache.DefinitionImpl', null);
    $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true]);

    return (new \HTMLPurifier($config))->purify($html);
}

/**
 * Purify a document a portal contact wrote. Rich-text policy, but external resources (remote <img>, stylesheets) are removed: the PDF export
 * (TCPDF) fetches whatever URL it finds in the HTML, so a stored remote image is a server-side request an agent triggers by clicking Export
 * (IT-DS-6). Inline data: images are kept; saveBase64Images() turns them into local files afterwards.
 */
function portalPurifyDocument(string $html): string
{
    require_once __DIR__ . '/../plugins/htmlpurifier/HTMLPurifier.standalone.php';
    require_once __DIR__ . '/../plugins/htmlpurifier/rivet_html_policy.php';
    $config = \HTMLPurifier_Config::createDefault();
    rivet_html_policy_apply($config, 'rich');
    $config->set('Cache.DefinitionImpl', null);
    $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'data' => true, 'mailto' => true]);
    $config->set('URI.DisableExternalResources', true);

    return (new \HTMLPurifier($config))->purify($html);
}

/**
 * True while a service-catalog request for this ticket is still waiting for approval. The ticket is held (Pending Approval / On Hold)
 * and a customer must not be able to release, resolve or close it from the portal: add_ticket_comment already refuses to release it,
 * and a later approval would otherwise bring a withdrawn ticket back (IT-DS-124).
 */
function portalTicketHeldForApproval($mysqli, int $ticketId): bool
{
    $res = mysqli_query($mysqli, "SELECT 1 FROM service_catalog_requests WHERE ticket_id = $ticketId AND status = 'pending_approval' LIMIT 1");

    return $res instanceof \mysqli_result && mysqli_num_rows($res) > 0;
}

/**
 * Can a portal contact register this email address? False when any login already uses it, or any live contact of ANY department holds it.
 * A portal contact must not be able to claim an outside address (the mail parser files that person's future helpdesk mail under the
 * claiming department), and the answer is the same whichever of those it was, so the form is no oracle for which addresses have accounts
 * (IT-DS-125). $emailSql is already SQL-escaped (sanitizeInput()).
 */
function portalEmailClaimable($mysqli, string $emailSql, int $exceptContactId = 0, int $exceptUserId = 0): bool
{
    $u = mysqli_query($mysqli, "SELECT user_id FROM users WHERE user_email = '$emailSql' AND user_id != $exceptUserId LIMIT 1");
    $c = mysqli_query($mysqli, "SELECT contact_id FROM contacts WHERE contact_email = '$emailSql' AND contact_id != $exceptContactId AND contact_archived_at IS NULL LIMIT 1");

    return !($u instanceof \mysqli_result && mysqli_num_rows($u) > 0) && !($c instanceof \mysqli_result && mysqli_num_rows($c) > 0);
}

/**
 * Throttle for the current-password checks behind portal account-security actions (password change, turning 2FA on / off): a stolen session
 * must not become an online password-guessing oracle (IT-DS-104). IT-RT3: counted in the database (failed checks recorded as 'auth.reauth_failed' audit
 * events, 5 in 10 minutes, the same lock the agent side uses), not in Redis: with Redis unreachable the Redis-only counter allowed unlimited guesses.
 * Only a FAILED check counts (portalReauthFailed()); a correct password does not spend budget. @return bool true when the attempt may proceed
 */
function portalReauthAllowed(int $userId): bool
{
    require_once __DIR__ . '/reauth_throttle.php';
    $db = $GLOBALS['mysqli'] ?? null;
    if (!($db instanceof \mysqli)) {
        return false;   // no database handle: fail closed
    }

    return !reauthIsLocked($db, $userId);
}

/** IT-RT3: a wrong current password (or wrong code) on a portal account-security action: counts toward the lock above. */
function portalReauthFailed(int $userId, string $action): void
{
    require_once __DIR__ . '/reauth_throttle.php';
    reauthRecordFailure($userId, $action);
}

/** The authenticator-app QR code as a data: URI, drawn in-process, so the TOTP seed is never in a request URL or an access log (IT-DS-103). */
function portalQrDataUri(string $data): string
{
    if (!function_exists('imagepng')) {
        return '';
    }
    require_once __DIR__ . '/../plugins/barcode/barcode.php';
    $generator = new \barcode_generator();
    $image = $generator->render_image('qr', $data, []);
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();
    imagedestroy($image);

    return 'data:image/png;base64,' . base64_encode($png);
}

/**
 * IR36: does the address typed on the portal reset form belong to the stored login? Both sides are RAW values. The form value is first
 * run through sanitizeInput() for the SQL lookup (which adds a backslash before an apostrophe); comparing THAT with the stored address
 * made "o'neil@corp.com" never match, so no token was written and no mail sent. Compare the raw text, case-insensitively, escape once
 * (at the SQL sink).
 */
function portalResetEmailMatches(string $storedEmail, string $postedRaw): bool
{
    return $storedEmail !== '' && strcasecmp($storedEmail, trim($postedRaw)) === 0;
}
