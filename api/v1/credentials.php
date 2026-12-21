<?php
// GET /api/v1/credentials           list (usernames only, no secrets)
// GET /api/v1/credentials/{id}      detail with decrypted secrets — requires a
//                                   signed biometric step-up challenge (see
//                                   _api_verify_biometric_assertion() below)
defined('FROM_API') || require __DIR__ . '/includes/direct_call.php';
require_once __DIR__ . '/includes/api_permissions.php';
require_once $DOCUMENT_ROOT . '/includes/webauthn.php'; // for wa_b64u_decode()
if ($method !== 'GET') api_error(405, 'Method not allowed');

api_require_module_permission($mysqli, $api_user_id, 'module_credential');

// Helper: decrypt a credential field using the token's stored master key
function _api_decrypt(string $ciphertext, string $raw_token, array $token_row, $credential_id = null, string $field = 'password'): string {
    if (!$ciphertext) return '';
    // v3 field (credential vault v3): opened with the data key wrapped into this token at sign-in (api_tokens.token_enc_dek).
    if (\ITFlow\Crypto\VaultV3::isV3Field($ciphertext)) {
        $dek = \ITFlow\Crypto\VaultV3::unwrapFromToken($token_row['token_enc_dek'] ?? null, $raw_token);
        if ($dek === null || $credential_id === null) return '';
        $plain = \ITFlow\Crypto\VaultV3::openField($ciphertext, $dek, $credential_id, $field);
        return $plain === false ? '' : $plain;
    }
    if (!$token_row['token_enc_master_key']) return '';
    $enc_key    = substr(hash('sha256', $raw_token . 'itflow_enc', true), 0, 16);
    $enc_iv     = hex2bin($token_row['token_enc_master_iv']);
    $master_key = openssl_decrypt($token_row['token_enc_master_key'], 'aes-128-cbc', $enc_key, 0, $enc_iv);
    if (!$master_key) return '';
    $cred_iv    = substr($ciphertext, 0, 16);
    $cred_ct    = substr($ciphertext, 16);
    return openssl_decrypt($cred_ct, 'aes-128-cbc', $master_key, 0, $cred_iv) ?: '';
}

// Extract raw token from Authorization header for decryption
// IT-DS-twin-R24: the token index.php authenticated with (it also reads REDIRECT_HTTP_AUTHORIZATION and getallheaders(), which is the only
// place the header arrives on Apache without CGIPassAuth). Re-reading $_SERVER['HTTP_AUTHORIZATION'] alone left it empty there, so every
// decrypt returned ''.
$raw_token = (string) ($raw_token ?? '');

if ($id === null) {
    $page      = max(1, intval($_GET['page'] ?? 1));
    $limit     = min(50, max(1, intval($_GET['limit'] ?? 20)));
    $offset    = ($page - 1) * $limit;
    $search    = mysqli_real_escape_string($mysqli, $_GET['search'] ?? '');
    $client_id = isset($_GET['client_id']) ? intval($_GET['client_id']) : null;

    $where = [
        'credential_archived_at IS NULL',
        api_client_scope_sql('credential_client_id'),
    ];
    if ($client_id) $where[] = "credential_client_id = $client_id";
    if ($search)    $where[] = "(credential_name LIKE '%$search%' OR credential_uri LIKE '%$search%')";
    $w = implode(' AND ', $where);

    $total = intval(mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT(*) AS c FROM credentials WHERE $w"))['c']);
    $creds = [];
    $sql   = mysqli_query($mysqli,
        "SELECT cr.credential_id, cr.credential_name, cr.credential_uri,
                c.client_name
         FROM credentials cr LEFT JOIN clients c ON cr.credential_client_id = c.client_id
         WHERE $w ORDER BY cr.credential_name ASC LIMIT $limit OFFSET $offset"
    );
    while ($row = mysqli_fetch_assoc($sql)) {
        $creds[] = [
            'id'     => intval($row['credential_id']),
            'name'   => $row['credential_name'],
            'uri'    => $row['credential_uri'],
            'client' => $row['client_name'],
        ];
    }
    api_response(200, ['data' => $creds, 'total' => $total]);
}

// Detail — requires a signed biometric step-up challenge from the device.
//
// Previously this checked a static "X-Biometric: 1" header the client could
// set to any value it liked - the server had no way to verify a real
// biometric event occurred. The client now must:
//   1. GET /api/v1/auth (already used for passkey login) to obtain a fresh,
//      single-use challenge + challengeToken.
//   2. Prompt biometric auth locally, then sign the raw challenge bytes with
//      a device Keystore key that itself requires biometric auth to use
//      (setUserAuthenticationRequired(true)), and whose public key was
//      previously registered via PUT /api/v1/me {device_public_key_pem}.
//   3. Send the result as X-Biometric-Challenge-Token / X-Biometric-Signature.
//
// This is real cryptographic proof, bound to a fresh nonce (so a captured
// header pair can't be replayed) and to a key that only exists/works after a
// real biometric unlock on that specific device.
function _api_verify_biometric_assertion($mysqli, int $api_user_id): void {
    $challenge_token = $_SERVER['HTTP_X_BIOMETRIC_CHALLENGE_TOKEN'] ?? '';
    $signature_b64   = $_SERVER['HTTP_X_BIOMETRIC_SIGNATURE'] ?? '';
    if (!$challenge_token || !$signature_b64) {
        api_error(403, 'Biometric verification required');
    }

    $esc_token = mysqli_real_escape_string($mysqli, $challenge_token);
    $chal_row = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT challenge_b64u FROM api_passkey_challenges
         WHERE challenge_token = '$esc_token'
           AND created_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE) LIMIT 1"
    ));
    if (!$chal_row) {
        api_error(403, 'Biometric challenge not found or expired');
    }
    // Single-use: consume it immediately, before verification, same as the
    // passkey login flow - a challenge can only ever be spent once.
    mysqli_query($mysqli, "DELETE FROM api_passkey_challenges WHERE challenge_token = '$esc_token'");

    $key_row = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT device_public_key_pem FROM api_biometric_keys WHERE user_id = $api_user_id LIMIT 1"
    ));
    if (!$key_row) {
        api_error(403, 'No biometric key registered for this device');
    }

    $challenge_bytes = wa_b64u_decode($chal_row['challenge_b64u']);
    $signature = base64_decode($signature_b64, true);
    if ($signature === false) {
        api_error(403, 'Invalid biometric signature encoding');
    }

    $pub_key = openssl_pkey_get_public($key_row['device_public_key_pem']);
    if (!$pub_key) {
        api_error(403, 'Invalid registered biometric key');
    }

    $verify_result = openssl_verify($challenge_bytes, $signature, $pub_key, OPENSSL_ALGO_SHA256);
    if ($verify_result !== 1) {
        api_error(403, 'Biometric verification failed');
    }
}

_api_verify_biometric_assertion($mysqli, $api_user_id);

$row = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT cr.*, c.client_name FROM credentials cr
     LEFT JOIN clients c ON cr.credential_client_id = c.client_id
     WHERE cr.credential_id = $id AND cr.credential_archived_at IS NULL LIMIT 1"
));
if (!$row) api_error(404, 'Credential not found');

// Verify the API user has permission to access this credential's client
$cred_client_id = intval($row['credential_client_id']);
if ($cred_client_id > 0 && !api_client_scope_ok($cred_client_id)) {
    api_error(403, 'Access denied');
}

// IT-INJ-6: the same per-user reveal limit and audit trail as the web vault (includes/vault_reveal.php). The count is
// shared with web reveals (both are 'vault.credential_revealed' events), so the API is not a way around the web limit.
require_once $DOCUMENT_ROOT . '/includes/security_policy.php';
require_once $DOCUMENT_ROOT . '/includes/vault_reveal.php';   // also defines vaultRevealLockAcquire / vaultRevealLockRelease
$_rv_limit = secSettingInt('vault_reveal_limit', $mysqli);
// RR4-7: count and the reveal event are one critical section per user (the lock the web reveals and the bulk export take); fail closed.
if (!vaultRevealLockAcquire($mysqli, (int) $api_user_id)) {
    header('Retry-After: 5');
    api_error(429, 'Credential reveal limit reached. Try again later.');
}
if (vaultRevealCount($mysqli, (int) $api_user_id) >= $_rv_limit) {
    $_rv_already = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM audit_events WHERE event_type = 'vault.reveal_rate_limited' AND actor_user_id = " . (int) $api_user_id . ' AND created_at > (NOW() - INTERVAL ' . VAULT_REVEAL_WINDOW_SECONDS . ' SECOND)'));
    if ((int) ($_rv_already[0] ?? 0) === 0) {
        \ITFlow\Audit\AuditService::record('vault.reveal_rate_limited', (int) $api_user_id, 'user', (int) $api_user_id, 'blocked', "$session_name exceeded $_rv_limit credential reveals in 10 minutes (API)", ['limit' => $_rv_limit, 'via' => 'api']);
        logAction('Credential', 'Reveal Limit', "$session_name exceeded $_rv_limit credential reveals in 10 minutes and was blocked (API)", $cred_client_id, $id);
        vaultNotifyRateLimited($mysqli, (int) $api_user_id, (string) $session_name, $_rv_limit);
    }
    vaultRevealLockRelease($mysqli, (int) $api_user_id);
    header('Retry-After: ' . VAULT_REVEAL_WINDOW_SECONDS);
    api_error(429, 'Credential reveal limit reached. Try again later.');
}
\ITFlow\Audit\AuditService::record(
    'vault.credential_revealed',
    (int) $api_user_id,
    'credential',
    (int) $id,
    'reveal',
    "$session_name revealed credential " . $row['credential_name'] . ' through the API',
    ['mode' => 'reveal', 'client_id' => $cred_client_id, 'via' => 'api']
);
logAction('Credential', 'Reveal', "$session_name revealed credential " . $row['credential_name'] . ' through the API', $cred_client_id, $id);
vaultRevealLockRelease($mysqli, (int) $api_user_id);

api_response(200, [
    'id'         => intval($row['credential_id']),
    'name'       => $row['credential_name'],
    'username'   => _api_decrypt($row['credential_username'], $raw_token, $api_token_row, $id, 'username'),
    'password'   => _api_decrypt($row['credential_password'], $raw_token, $api_token_row, $id, 'password'),
    'uri'        => $row['credential_uri'],
    'uri_2'      => $row['credential_uri_2'] ?? '',
    'otp_secret' => $row['credential_otp_secret'] ?? '',
    'note'       => $row['credential_note'] ?? '',
    'client'     => $row['client_name'],
]);
