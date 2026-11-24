<?php
// POST   /api/v1/auth  -> login (returns token, or requires_2fa: true)
// DELETE /api/v1/auth  -> logout (revoke token)
defined('FROM_API') || die();

require_once $DOCUMENT_ROOT . '/plugins/totp/totp.php';

// IT-RT3: this connection stamps times in the company zone, like the web does, BEFORE any branch below writes a sign-in row. The passkey failure and success
// rows were written before the password path set it, so they carried the database server's clock and counted toward the lockouts for hours (UTC database,
// US company zone) or never (east of UTC). rivetDbUseCompanyTimezone() is one settings read.
require_once $DOCUMENT_ROOT . '/includes/redis_guards.php';
rivetDbUseCompanyTimezone($mysqli);

// ── Passkey begin (GET) ──────────────────────────────────────────────────────
// Returns a WebAuthn assertion challenge stored in api_passkey_challenges.
// No authentication required — anyone can request a challenge; identity is
// proven during the completion step.
if ($method === 'GET') {
    require_once $DOCUMENT_ROOT . '/includes/webauthn.php';
    require_once $DOCUMENT_ROOT . '/includes/load_global_settings.php';
    require_once $DOCUMENT_ROOT . '/includes/security_policy.php';
    // IT-DS-147: the login key also guards passkey sign-in (header X-Login-Key or ?key=); same answer as a refused sign-in
    if (!secLoginKeyAllows(secLoginKeyFromRequest())) {
        api_error(401, 'Invalid credentials');
    }

    // IT-RT-IT-AUTH-11: no DDL and no purge on every request. The table ships in db.sql; the CREATE below only runs on an install that
    // predates it (the INSERT failed), and the 5-minute purge runs on about 1 request in 20.
    $challenge       = random_bytes(32);
    $challenge_b64u  = wa_b64u_encode($challenge);
    $challenge_token = bin2hex(random_bytes(32));
    $esc_token       = mysqli_real_escape_string($mysqli, $challenge_token);
    $esc_challenge   = mysqli_real_escape_string($mysqli, $challenge_b64u);

    $ins_sql = "INSERT INTO api_passkey_challenges (challenge_token, challenge_b64u) VALUES ('$esc_token', '$esc_challenge')";
    try {
        $ins_ok = mysqli_query($mysqli, $ins_sql);
    } catch (\Throwable $e) {
        $ins_ok = false;
    }
    if (!$ins_ok) {
        mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS api_passkey_challenges (
            challenge_token VARCHAR(64)  NOT NULL PRIMARY KEY,
            challenge_b64u  VARCHAR(100) NOT NULL,
            created_at      TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mysqli_query($mysqli, $ins_sql);
    }
    if (random_int(1, 20) === 1) {
        mysqli_query($mysqli, "DELETE FROM api_passkey_challenges WHERE created_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
    }

    api_response(200, [
        'challenge'        => $challenge_b64u,
        'timeout'          => 60000,
        'rpId'             => wa_rp_id(),
        'allowCredentials' => [],
        'userVerification' => 'required',   // IT-DS-106: same as the web passkey login (passkey_auth_begin.php)
        'challengeToken'   => $challenge_token,
    ]);
}

// ── Logout ───────────────────────────────────────────────────────────────────
if ($method === 'DELETE') {
    $authH = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (function_exists('getallheaders')) {
        $h = getallheaders();
        $authH = $authH ?: ($h['Authorization'] ?? $h['authorization'] ?? '');
    }
    if (preg_match('/^Bearer\s+(\S+)$/i', $authH, $bm)) {
        $hash = mysqli_real_escape_string($mysqli, hash('sha256', $bm[1]));
        mysqli_query($mysqli, "DELETE FROM api_tokens WHERE token_hash = '$hash'");
    }
    api_response(200, ['ok' => true]);
}

if ($method !== 'POST') api_error(405, 'Method not allowed');

$body = json_decode(file_get_contents('php://input'), true) ?? [];

// ── Passkey complete (POST with passkey_response) ─────────────────────────────
if (isset($body['passkey_response'], $body['challenge_token'])) {
    require_once $DOCUMENT_ROOT . '/includes/webauthn.php';
    require_once $DOCUMENT_ROOT . '/includes/load_global_settings.php';
    require_once $DOCUMENT_ROOT . '/includes/security_policy.php';
    if (!secLoginKeyAllows(secLoginKeyFromRequest($body))) {
        api_error(401, 'Passkey authentication failed');   // IT-DS-147
    }

    $challenge_token = $body['challenge_token'];
    $esc_token = mysqli_real_escape_string($mysqli, $challenge_token);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT challenge_b64u FROM api_passkey_challenges
         WHERE challenge_token = '$esc_token'
           AND created_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE) LIMIT 1"
    ));
    if (!$row) api_error(400, 'Challenge not found or expired — please try again');
    mysqli_query($mysqli, "DELETE FROM api_passkey_challenges WHERE challenge_token = '$esc_token'");

    $pr = $body['passkey_response'];
    $credId = $pr['id'] ?? '';
    if (empty($credId)) api_error(400, 'Missing credential ID');

    $userHandleB64 = $pr['response']['userHandle'] ?? '';
    if (empty($userHandleB64)) api_error(400, 'No user handle — passkey may need re-registration');
    $userHandleBytes = wa_b64u_decode($userHandleB64);
    if (strlen($userHandleBytes) < 4) api_error(400, 'Invalid user handle');
    $userId = intval(unpack('N', substr($userHandleBytes, 0, 4))[1]);
    if ($userId <= 0) api_error(400, 'Could not identify user from passkey');

    $credSafe = mysqli_real_escape_string($mysqli, $credId);
    $pkRow = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT * FROM user_passkeys
         WHERE passkey_credential_id = '$credSafe' AND passkey_user_id = $userId LIMIT 1"
    ));
    if (!$pkRow) api_error(401, 'Passkey not found');

    $userRow = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT * FROM users
         WHERE user_id = $userId AND user_type = 1 AND user_status = 1
           AND user_archived_at IS NULL LIMIT 1"
    ));
    if (!$userRow) api_error(401, 'Account not found or inactive');

    // Android clients send origin as android:apk-key-hash:<base64url>
    // Build the allowed list from global config (set in config.php or admin settings)
    global $config_passkey_android_origins;
    $androidOrigins = is_array($config_passkey_android_origins ?? null)
        ? $config_passkey_android_origins : [];

    try {
        $newSignCount = wa_verify_assertion(
            $credId,
            $pr['response']['clientDataJSON']    ?? '',
            $pr['response']['authenticatorData'] ?? '',
            $pr['response']['signature']         ?? '',
            $pkRow['passkey_public_key'],
            intval($pkRow['passkey_sign_count']),
            $row['challenge_b64u'],
            $androidOrigins,
            true    // requireUV (IT-DS-106): user verification is required, as for the web passkey login
        );

        $passkey_id = intval($pkRow['passkey_id']);
        mysqli_query($mysqli,
            "UPDATE user_passkeys SET passkey_sign_count = $newSignCount,
             passkey_last_used_at = NOW() WHERE passkey_id = $passkey_id"
        );

        // Issue API token
        $uid        = $userId;
        $raw_token  = bin2hex(random_bytes(32));
        $token_hash = hash('sha256', $raw_token);
        $esc_hash   = mysqli_real_escape_string($mysqli, $token_hash);
        $esc_device = mysqli_real_escape_string($mysqli, APP_NAME . ' Android (passkey)');

        // Recover master key via passkey bootstrap key if available
        $master_key = null;
        $bootstrap_key = $userRow['user_passkey_bootstrap_key'] ?? null;
        if ($bootstrap_key && !empty($userRow['user_passkey_enc_ciphertext'])) {
            $pk_iv      = base64_decode($userRow['user_passkey_enc_iv']);
            $master_key = openssl_decrypt($userRow['user_passkey_enc_ciphertext'], 'aes-128-cbc', $bootstrap_key, 0, $pk_iv);
        }
        if (empty($master_key)) {
            $master_key = getCanonicalVaultKey($mysqli) ?? '';
        }

        $enc_key     = substr(hash('sha256', $raw_token . 'itflow_enc', true), 0, 16);
        $enc_iv      = random_bytes(16);
        $enc_key_str = openssl_encrypt($master_key, 'aes-128-cbc', $enc_key, 0, $enc_iv);
        $esc_enc_key = mysqli_real_escape_string($mysqli, $enc_key_str);
        $esc_enc_iv  = mysqli_real_escape_string($mysqli, bin2hex($enc_iv));

        mysqli_query($mysqli,
            "INSERT INTO api_tokens
             (token_user_id, token_hash, token_name, token_enc_master_key, token_enc_master_iv, token_created_at)
             VALUES ($uid, '$esc_hash', '$esc_device', '$esc_enc_key', '$esc_enc_iv', NOW())"
        );

    // Credential vault v3 (flag off: no-op): the token also carries the data key, wrapped with a key derived from the raw token.
    if (\ITFlow\Crypto\VaultV3::enabled($mysqli) && ($vault_dek = \ITFlow\Crypto\VaultV3::instanceDek($mysqli)) !== null) {
        $esc_tok_dek = mysqli_real_escape_string($mysqli, \ITFlow\Crypto\VaultV3::wrapForToken($vault_dek, $raw_token));
        mysqli_query($mysqli, "UPDATE api_tokens SET token_enc_dek = '$esc_tok_dek' WHERE token_hash = '$esc_hash'");
    }
    
        // IT-RT2: the row carries the user and the address (it used to carry neither), so this sign-in shows in the user's activity and makes the address recognised.
        $session_user_id = $uid; $session_ip = (string) getIP();
        logAction('Login', 'Success (API)', "{$userRow['user_name']} logged in via passkey (mobile API)", 0, $uid);

        api_response(200, [
            'token' => $raw_token,
            'user'  => [
                'id'    => $uid,
                'name'  => $userRow['user_name'],
                'email' => $userRow['user_email'],
                'type'  => intval($userRow['user_type']),
            ],
        ]);
    } catch (Throwable $e) {
        $err = preg_replace("/['\\']/", '', $e->getMessage());
        $session_user_id = $userId; $session_ip = (string) getIP();
        logAction('API Login', 'Failed', "Mobile passkey auth failed for user $userId: $err", 0, $userId);
        api_error(401, 'Passkey authentication failed');
    }
}

// ── Password login ────────────────────────────────────────────────────────────
// IT-DS-147: the login key is checked BEFORE any password is looked at (header X-Login-Key or `login_key` in the body), answer identical to a bad login.
require_once __DIR__ . '/../../includes/load_global_settings.php';
require_once __DIR__ . '/../../includes/security_policy.php';
if (!secLoginKeyAllows(secLoginKeyFromRequest($body))) {
    api_error(401, 'Invalid credentials');
}
$username = trim($body['username'] ?? '');
$password = trim($body['password'] ?? '');
$totp     = trim($body['totp_code'] ?? '');
$device   = trim($body['device_name'] ?? 'Mobile App');

if (!$username || !$password) api_error(400, 'username and password required');

// IT-RT2: the sign-in failure rows below are written as 'API Login' (not 'Login'), so the web sign-in page's address lockout (login.php counts
// 'Login' rows) no longer sees mobile failures; and this connection stamps times in the company zone like the web does, so rows from both
// sides compare on one clock.
$esc_user = mysqli_real_escape_string($mysqli, $username);
$sql      = mysqli_query($mysqli,
    "SELECT user_id, user_name, user_email, user_type, user_password,
            user_specific_encryption_ciphertext, user_token,
            user_failed_login_count, user_failed_login_at,
            TIMESTAMPDIFF(SECOND, user_failed_login_at, UTC_TIMESTAMP()) AS fail_age_seconds
     FROM users
     WHERE (user_name = '$esc_user' OR user_email = '$esc_user')
     AND user_type = 1
     AND user_status = 1
     AND user_archived_at IS NULL
     ORDER BY (user_email = '$esc_user') DESC, user_id ASC
     LIMIT 1"
);
$user = mysqli_fetch_assoc($sql);

// ── Rate limiting ────────────────────────────────────────────────────────────
// IT-RT-IT-AUTH-3: the lockout used to be one counter per account, so anyone could lock a named user out by sending 5 wrong passwords. Now
//  - 5 failures from the SAME address for the SAME account (counted from the 'Login / Failed' log rows) lock that address out for 5 minutes;
//  - the account-wide ceiling is counted from the 'API Login' failure rows of the last 5 minutes (RIVET_API_LOGIN_ACCOUNT_BUDGET_PASSWORD = 25,
//    i.e. guessing spread over many addresses); web sign-in failures are counted separately by the web (60) and do not feed this one, and an
//    address that has signed in to this account before is exempt from it. users.user_failed_login_count is informational only (nothing reads it
//    to decide a refusal).
$auth_ip = (string) getIP();
if (!$user) {
    // IT-RT2: the same per-address limit for a name that does not exist (counted on user id 0), so a 429 after five failures no longer tells a real account name from an invented one.
    $unk_fails = 0;
    $unk_floor = rivetLogsFloorId($mysqli);
    $unk_stmt = $mysqli->prepare("SELECT COUNT(*) FROM logs WHERE log_id > ? AND log_type = 'API Login' AND log_action = 'Failed' AND log_user_id = 0 AND log_ip = ? AND log_created_at > (NOW() - INTERVAL 5 MINUTE)");
    if ($unk_stmt) {
        $unk_stmt->bind_param('is', $unk_floor, $auth_ip);
        $unk_stmt->execute();
        $unk_stmt->bind_result($unk_fails);
        $unk_stmt->fetch();
        $unk_stmt->close();
    }
    if ((int) $unk_fails >= 5) {
        api_error(429, 'Too many failed attempts. Try again in 5 minutes.');
    }
}
if ($user) {
    $uid_pair = intval($user['user_id']);
    // IT-RT2: count, verify and record happen one request at a time per account; parallel guesses all read the same count and were all verified.
    require_once __DIR__ . '/../../includes/api_account_proof.php';
    if (!apiAccountProofLockAcquire($mysqli, $uid_pair, 'apisignin', 5)) {
        api_error(429, 'Too many failed attempts. Try again in 5 minutes.');
    }
    $pair_fails = 0;
    $pair_floor = rivetLogsFloorId($mysqli);   // IT-RT2: a bounded primary-key range, not a scan of every log row
    $pair_stmt = $mysqli->prepare("SELECT COUNT(*) FROM logs WHERE log_id > ? AND log_type = 'API Login' AND log_action IN ('Failed','MFA Failed') AND log_user_id = ? AND log_ip = ? AND log_created_at > (NOW() - INTERVAL 5 MINUTE)");
    if ($pair_stmt) {
        $pair_stmt->bind_param('iis', $pair_floor, $uid_pair, $auth_ip);
        $pair_stmt->execute();
        $pair_stmt->bind_result($pair_fails);
        $pair_stmt->fetch();
        $pair_stmt->close();
    }
    if ((int) $pair_fails >= 5) {
        api_error(429, 'Too many failed attempts. Try again in 5 minutes.');
    }
    // IT-RT2: the account-wide ceiling is counted from the failure rows of the last 5 minutes (a real window: failures spaced under the
    // per-address limit age out; it used to be a counter that restarted on every failure and so never decayed) and is shared with the web.
    if (rivetAccountFailures((string) $user['user_email'], 'password', 300, null, true) >= RIVET_API_LOGIN_ACCOUNT_BUDGET_PASSWORD && !rivetLoginRecognisedIp((string) $user['user_email'], $auth_ip)) {
        api_error(429, 'Too many failed attempts. Try again in 5 minutes.');
    }
}

// ── Password verification (constant-time to prevent user enumeration) ─────────
// Always call password_verify — even for non-existent users — so timing is
// indistinguishable between "wrong username" and "wrong password". This must run
// unconditionally, BEFORE the `!$user ||` check below — PHP's `||` short-circuits,
// so folding the call into that condition would skip password_verify() entirely
// for a nonexistent user and reintroduce the exact timing oracle this comment
// describes preventing.
// Cost must match real user hashes (this install's PASSWORD_DEFAULT resolves to bcrypt
// cost 12, not the commonly-assumed 10) or the dummy comparison itself becomes a smaller
// but still measurable timing oracle between valid and invalid usernames.
// New and rehashed staff passwords are Argon2id (64 MiB, t=3), so the dummy for an unknown user is an Argon2id hash of the same cost.
// An account still on its old bcrypt hash moves to Argon2id at its next successful sign-in.
$dummy_hash = '$argon2id$v=19$m=65536,t=3,p=1$N1VaRC5XUEdVbnU5Z2UubA$C4R2R3xEKv6O2YVS6Sq6jZL+L90lDoCQBl+nigKL/t8';
$hash_to_check = $user ? $user['user_password'] : $dummy_hash;
$password_ok = password_verify($password, $hash_to_check);

if (!$user || !$password_ok) {
    if ($user) {
        $uid_fail = intval($user['user_id']);
        mysqli_query($mysqli,
            "UPDATE users SET
                user_failed_login_count = user_failed_login_count + 1,
                user_failed_login_at = UTC_TIMESTAMP()
             WHERE user_id = $uid_fail"
        );
        $session_user_id = $uid_fail; $session_ip = $auth_ip;
        logAction('API Login', 'Failed', "{$user['user_name']} failed password on mobile API login", 0, $uid_fail);
    } else {
        $session_user_id = 0; $session_ip = $auth_ip;
        logAction('API Login', 'Failed', 'Mobile API sign-in failed for an unknown account');
    }
    api_error(401, 'Invalid credentials');
}

// ── 2FA (TOTP) ───────────────────────────────────────────────────────────────
// The failure counter is NOT reset by a correct password alone: with 2FA enabled the second factor must pass first,
// otherwise the TOTP code could be brute-forced with no counting, logging or lockout (pentest IT-2).
$uid = intval($user['user_id']);
require_once __DIR__ . '/../../includes/security_crypto.php';
require_once __DIR__ . '/../../includes/security_policy.php';
$totp_secret = secUserTotpSecret($user['user_token'] ?? '', $uid);   // wrapped or legacy plaintext
// IT-DS-113: 2FA is on when a seed is STORED. A seed that cannot be read (key file unreadable, a rotation that dropped the old key)
// decrypts to '' and must not turn into "no 2FA": refuse the sign-in instead of accepting the password alone.
if (empty($totp_secret) && (string) ($user['user_token'] ?? '') !== '') {
    $session_user_id = $uid; $session_ip = $auth_ip;
    logAction('API Login', 'Failed', "{$user['user_name']} could not sign in on the mobile API: the stored 2FA seed cannot be read", 0, $uid);
    api_response(403, ['error' => 'Two-factor authentication is unavailable for this account. Contact an administrator.', 'code' => 'mfa_unavailable']);
}
if (!empty($totp_secret)) {
    if (empty($totp)) {
        api_response(200, ['requires_2fa' => true]);
    }
    // IT-RT2: a tight account-wide budget for second-factor guesses (10 failed codes per 5 minutes, web and mobile together), exempt for an address
    // that has signed in to this account before. The per-address 5 above still applies to every address.
    if (rivetAccountFailures((string) $user['user_email'], 'mfa') >= RIVET_LOGIN_ACCOUNT_BUDGET_MFA && !rivetLoginRecognisedIp((string) $user['user_email'], $auth_ip)) {
        api_error(429, 'Too many failed attempts. Try again in 5 minutes.');
    }
    // A single-use recovery code (xxxxx-xxxxx) is accepted in place of the six digit code.
    $totp_via_recovery = secLooksLikeRecoveryCode($totp) && !ctype_digit($totp) && secRecoveryCodeConsume($mysqli, $uid, $totp, (string) getIP());
    if ($totp_via_recovery) {
        logAction('Login', 'MFA Recovery Code', "{$user['user_name']} used a MFA recovery code on mobile API login", 0, $uid);
        \ITFlow\Audit\AuditService::record('auth.recovery_code_used', $uid, 'user', $uid, 'success', "{$user['user_name']} used a MFA recovery code (mobile API)");
    }
    // Single use and +/-1 step (30 s either side), like the web login: an observed code cannot be replayed, and the
    // default +/-3 step window is not used on this unauthenticated endpoint.
    if (!$totp_via_recovery && !TokenAuth6238::verifyOnce($totp_secret, $totp, 1)) {
        mysqli_query($mysqli,
            "UPDATE users SET
                user_failed_login_count = user_failed_login_count + 1,
                user_failed_login_at = UTC_TIMESTAMP()
             WHERE user_id = $uid"
        );
        $session_user_id = $uid; $session_ip = $auth_ip;
        logAction('API Login', 'MFA Failed', "{$user['user_name']} failed 2FA on mobile API login (MFA Failed)", 0, $uid);
        api_error(401, 'Invalid 2FA code');
    }
} else {
    // IT-DS-24: no second factor is enrolled. When the global MFA policy or the user's own "require MFA" flag applies and the
    // grace period is over, the web login confines this user to the enrolment page; a bearer token (which carries the vault key) must
    // not be issued either. The app can show the message and send the user to the web app; a machine-readable code is added.
    $mfa_state = secMfaEnforcementState($mysqli, $uid);
    if ($mfa_state['blocked']) {
        api_response(403, ['error' => 'Two-factor authentication must be set up in the web app before you can sign in here.', 'code' => 'mfa_required']);
    }
}

// A stored hash that is out of date (bcrypt, or weaker Argon2 parameters) is replaced now that the password is known to be right.
secPasswordRehashIfNeeded($mysqli, $uid, $password, (string) $user['user_password']);
secUserTotpRewrap($mysqli, $uid, $user['user_token'] ?? null);

// ── Reset failure counter on success (password and, when enabled, 2FA both passed) ─────
mysqli_query($mysqli, "UPDATE users SET user_failed_login_count = 0 WHERE user_id = $uid");

// A successful sign-in marks this address as one the account has used (exempt from the account-wide ceiling above).
$session_user_id = $uid; $session_ip = $auth_ip;
logAction('Login', 'Success (API)', "{$user['user_name']} logged in via password (mobile API)");

// ── Issue token ───────────────────────────────────────────────────────────────
$raw_token  = bin2hex(random_bytes(32));
$token_hash = hash('sha256', $raw_token);
$esc_hash   = mysqli_real_escape_string($mysqli, $token_hash);
$esc_device = mysqli_real_escape_string($mysqli, substr($device, 0, 100));

// Derive and store master encryption key. The 'itflow_enc' salt predates the RivetIT name and must never
// change: every issued token's wrapped vault key (credentials.php) is derived with it.
$master_key  = vaultLoginMasterKey($mysqli, $uid, $user['user_specific_encryption_ciphertext'] ?? '', $password);
$enc_key     = substr(hash('sha256', $raw_token . 'itflow_enc', true), 0, 16);
$enc_iv      = random_bytes(16);
$enc_key_str = openssl_encrypt($master_key ?: '', 'aes-128-cbc', $enc_key, 0, $enc_iv);
$esc_enc_key = mysqli_real_escape_string($mysqli, $enc_key_str);
$esc_enc_iv  = mysqli_real_escape_string($mysqli, bin2hex($enc_iv));

mysqli_query($mysqli,
    "INSERT INTO api_tokens
     (token_user_id, token_hash, token_name, token_enc_master_key, token_enc_master_iv, token_created_at)
     VALUES ($uid, '$esc_hash', '$esc_device', '$esc_enc_key', '$esc_enc_iv', NOW())"
);

// Credential vault v3 (flag off: no-op): the token also carries the data key, wrapped with a key derived from the raw token.
if (\ITFlow\Crypto\VaultV3::enabled($mysqli) && ($vault_dek = \ITFlow\Crypto\VaultV3::instanceDek($mysqli)) !== null) {
    $esc_tok_dek = mysqli_real_escape_string($mysqli, \ITFlow\Crypto\VaultV3::wrapForToken($vault_dek, $raw_token));
    mysqli_query($mysqli, "UPDATE api_tokens SET token_enc_dek = '$esc_tok_dek' WHERE token_hash = '$esc_hash'");
}

api_response(200, [
    'token' => $raw_token,
    'user'  => [
        'id'    => $uid,
        'name'  => $user['user_name'],
        'email' => $user['user_email'],
        'type'  => intval($user['user_type']),
    ],
]);
