<?php
declare(strict_types=1);

/*
 * IT-DS-20: one guard every plaintext credential disclosure must call.
 *
 * includes/vault_reveal.php (vaultReveal) applies the password step-up (security_settings.vault_stepup_minutes) and the per-user cap
 * (vault_reveal_limit per 10 minutes) but only agent/credential_reveal.php and api/v1/credentials.php went through it; the modals,
 * detail pages, search, exports and share links decrypted on their own. A page cannot prompt for a password in the middle of
 * rendering, so this guard answers yes or no:
 *
 *   vaultRevealAllowed($mysqli, $credentialId, $clientId, $via)          counts one reveal (audited, same event the cap counts)
 *   vaultRevealAllowed(..., count: false)                                 check only: for list/popover pages that show a few values
 *
 * It says NO when the step-up window has lapsed (the user confirms their password once from the Credentials list, which sets the
 * window) or when the 10-minute cap is reached (the administrators are told once, as for the list). Call it once per credential per
 * request: repeat calls for the same credential and `via` in one request are memoised, so decrypting username + password + OTP
 * counts as a single reveal.
 *
 * ENTRY POINTS that must call it (status in the IT-DS-20 report to the owner): see the end of this file.
 */

require_once __DIR__ . '/vault_reveal.php';
require_once __DIR__ . '/security_policy.php';
require_once __DIR__ . '/vault_page_gate.php';   // the one step-up / cap decision (vaultGateDecision) and the rate-limit announcement

if (!function_exists('vaultRevealGuardCore')) {
    /**
     * @param array $session  $_SESSION (vault_stepup_at is read)
     * @param array $actor    ['id'=>int, 'name'=>string, 'is_admin'=>bool, 'has_password'=>bool]
     * @param callable|null $record fn(string $summary, array $meta): void  - audit hook (default: AuditService + logAction)
     * @return array{allowed: bool, reason: string}  reason: '' | 'stepup' | 'rate_limited'
     */
    function vaultRevealGuardCore(\mysqli $mysqli, array $session, array $actor, int $credentialId, int $clientId, string $via, bool $count, int $stepMinutes, int $limit, ?int $now = null, ?callable $record = null): array
    {
        $userId = (int) $actor['id'];
        $denied = vaultGateDecision($mysqli, $session, $userId, !empty($actor['has_password']), $stepMinutes, $limit, $now);
        if ($denied === 'rate_limited') {
            vaultAnnounceRateLimited($mysqli, $userId, (string) $actor['name'], $limit, $via);
        }
        if ($denied !== null) {
            return ['allowed' => false, 'reason' => $denied];
        }
        if ($count) {
            $summary = $actor['name'] . " revealed credential #$credentialId via $via";
            $meta = ['field' => 'all', 'mode' => 'reveal', 'client_id' => $clientId, 'via' => $via];
            if ($record !== null) {
                $record($summary, $meta);
            } elseif (class_exists(\ITFlow\Audit\AuditService::class)) {
                \ITFlow\Audit\AuditService::record('vault.credential_revealed', $userId, 'credential', $credentialId, 'reveal', $summary, $meta);
            }
        }

        return ['allowed' => true, 'reason' => ''];
    }

    /**
     * The guard for pages and handlers: reads the logged-in user from the usual globals.
     * Returns true when plaintext may be shown. A denial sets $GLOBALS['vault_reveal_denied_reason'] ('stepup' | 'rate_limited').
     */
    function vaultRevealAllowed(\mysqli $mysqli, int $credentialId, int $clientId, string $via, bool $count = true): bool
    {
        static $memo = [];
        $key = "$credentialId|$via|" . ($count ? 1 : 0);
        if (isset($memo[$key])) {
            return $memo[$key];
        }
        global $session_user_id, $session_name, $session_is_admin;
        $userId = (int) $session_user_id;

        if (!function_exists('secSettingInt')) {
            require_once __DIR__ . '/security_policy.php';
        }
        // Same access rule as the list reveal: a department the user cannot reach is never disclosed.
        if (!vaultUserCanAccessClient($mysqli, $userId, !empty($session_is_admin), $clientId)) {
            return $memo[$key] = false;
        }
        $own = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_auth_method FROM users WHERE user_id = $userId"));
        $actor = [
            'id'           => $userId,
            'name'         => (string) $session_name,
            'is_admin'     => !empty($session_is_admin),
            'has_password' => strtolower((string) ($own['user_auth_method'] ?? 'local')) === 'local',
        ];
        $res = vaultRevealGuardCore($mysqli, $_SESSION ?? [], $actor, $credentialId, $clientId, $via, $count, secSettingInt('vault_stepup_minutes', $mysqli), secSettingInt('vault_reveal_limit', $mysqli));
        $GLOBALS['vault_reveal_denied_reason'] = $res['reason'];

        return $memo[$key] = $res['allowed'];
    }

    /**
     * IR2 / IR7: decide ONCE, before anything is written, whether a bulk export (credential CSV, department PDF) may include the plaintext
     * secrets of $credentials. The per-row guard (vaultRevealAllowed) counts one reveal per credential against the 10-minute cap, so a
     * 31st credential was written as a '[withheld]' placeholder - silent data loss in a file that is also the import format. The bulk
     * path instead needs (a) a fresh step-up, (b) the user not already at the cap, (c) access to every department involved; if any
     * of these fails the WHOLE export is refused with a message. An allowed export is recorded as ONE reveal that names all N
     * credentials (vault.credential_revealed, so the cap still sees it) - it does not drain the cap by N.
     *
     * @param array<int, array{id: int, client_id: int}> $credentials
     * @param callable|null $canAccess fn(int $clientId): bool (default: vaultUserCanAccessClient for the actor)
     * @param callable|null $record    fn(string $summary, array $meta): void
     * @return array{allowed: bool, reason: string, error: string}
     */
    function vaultBulkExportGateCore(\mysqli $mysqli, array $session, array $actor, array $credentials, string $via, int $stepMinutes, int $limit, ?int $now = null, ?callable $record = null, ?callable $canAccess = null): array
    {
        $userId = (int) $actor['id'];
        $deny = static fn (string $reason, string $error): array => ['allowed' => false, 'reason' => $reason, 'error' => $error];
        $canAccess ??= static fn (int $cid): bool => vaultUserCanAccessClient($mysqli, $userId, !empty($actor['is_admin']), $cid);
        foreach ($credentials as $c) {
            if (!$canAccess((int) $c['client_id'])) {
                return $deny('access', 'The export includes credentials of a department you do not have access to. Nothing was exported.');
            }
        }
        $decision = vaultGateDecision($mysqli, $session, $userId, !empty($actor['has_password']), $stepMinutes, $limit, $now);
        if ($decision === 'stepup') {
            return $deny('stepup', 'Confirm your password before exporting credentials: reveal any value in the Credentials list first, then repeat the export. Nothing was exported.');
        }
        if ($decision === 'rate_limited') {
            return $deny('rate_limited', 'You have reached the credential reveal limit (10 minutes). Try the export again shortly. Nothing was exported.');
        }
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $credentials);
        $summary = $actor['name'] . ' exported ' . count($ids) . " credential(s) via $via";
        $meta = ['field' => 'all', 'mode' => 'export', 'via' => $via, 'count' => count($ids), 'credential_ids' => $ids];
        if ($record !== null) {
            $record($summary, $meta);
        } elseif (class_exists(\ITFlow\Audit\AuditService::class)) {
            \ITFlow\Audit\AuditService::record('vault.credential_revealed', $userId, 'credential', 0, 'export', $summary, $meta);
        }

        return ['allowed' => true, 'reason' => '', 'error' => ''];
    }

    /**
     * Request-level wrapper for the exports. Returns null when the export may proceed (and has been recorded), or the message to
     * flash when it is refused. Call it before opening any output.
     *
     * @param array<int, array{id: int, client_id: int}> $credentials
     */
    function vaultBulkExportGate(\mysqli $mysqli, array $credentials, string $via): ?string
    {
        if ($credentials === []) {
            return null;
        }
        global $session_user_id, $session_name, $session_is_admin;
        $userId = (int) $session_user_id;
        $own = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_auth_method FROM users WHERE user_id = $userId"));
        $actor = [
            'id'           => $userId,
            'name'         => (string) $session_name,
            'is_admin'     => !empty($session_is_admin),
            'has_password' => strtolower((string) ($own['user_auth_method'] ?? 'local')) === 'local',
        ];
        $res = vaultBulkExportGateCore($mysqli, $_SESSION ?? [], $actor, $credentials, $via, secSettingInt('vault_stepup_minutes', $mysqli), secSettingInt('vault_reveal_limit', $mysqli));

        return $res['allowed'] ? null : $res['error'];
    }

    /** Text to show where a value was withheld. HTML-safe (no user data). */
    function vaultRevealDeniedText(): string
    {
        return ($GLOBALS['vault_reveal_denied_reason'] ?? '') === 'rate_limited'
            ? 'Reveal limit reached (10 minutes). Try again shortly.'
            : 'Confirm your password: reveal any value in the Credentials list first.';
    }

    /**
     * decryptCredentialEntry() behind the guard. Returns what decryptCredentialEntry() returns when allowed, and null (the same
     * "not available" value a locked vault gives) when the guard says no.
     */
    function vaultGuardedDecrypt(\mysqli $mysqli, $stored, int $credentialId, int $clientId, string $field, string $via, bool $count = true): string|false|null
    {
        if (!vaultRevealAllowed($mysqli, $credentialId, $clientId, $via, $count)) {
            return null;
        }

        return decryptCredentialEntry($stored, $credentialId, $field);
    }

    /** For modals that cannot render without the secret (view / edit): answer like includes/modal_header.php does (403 JSON) and stop. */
    function vaultRevealRequireOrDenyModal(\mysqli $mysqli, int $credentialId, int $clientId, string $via): void
    {
        if (vaultRevealAllowed($mysqli, $credentialId, $clientId, $via, true)) {
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(403);
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
        }
        echo json_encode(['ok' => false, 'error' => vaultRevealDeniedText()]);
        exit;
    }

    /** decryptOtpSecret() behind the guard; '' when the guard says no. */
    function vaultGuardedDecryptOtp(\mysqli $mysqli, string $stored, int $credentialId, int $clientId, string $via, bool $count = true): string
    {
        if (!vaultRevealAllowed($mysqli, $credentialId, $clientId, $via, $count)) {
            return '';
        }

        return decryptOtpSecret($stored, $credentialId);
    }
}

/*
 * Entry points that decrypt a credential for display / export / sharing, and how they are wired:
 *
 *   agent/modals/credential/credential_view.php      count   (wired in this batch)
 *   agent/modals/credential/credential_edit.php      count   (wired in this batch)
 *   agent/modals/asset/asset_details.php             check   (wired in this batch)
 *   agent/modals/contact/contact_details.php         check   (wired in this batch)
 *   agent/post/client.php  export_client_pdf         count per credential (wired in this batch)
 *   agent/post/credential.php export CSV             count per credential (wired in this batch)
 *   agent/asset_details.php, agent/contact_details.php, agent/client_overview.php, agent/global_search.php   check   (wired, IT-DS-20 remainder)
 *   agent/ajax.php  share_generate_link (count), get_totp_token_via_id (vaultPageGateForSession step-up gate)
 */
