<?php
// GET    /api/v1/me                  - current user profile
// PUT    /api/v1/me                  - update profile
defined('FROM_API') || require __DIR__ . '/includes/direct_call.php';

if ($method === 'GET') {
    $me_profile = itflow_user_access_profile(intval($api_user_id));
    $row = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT user_id, user_name, user_email, user_type, user_color, user_avatar
         FROM users WHERE user_id = $api_user_id LIMIT 1"));
    api_response(200, [
        'id'     => intval($row['user_id']),
        'name'   => $row['user_name'],
        'email'  => $row['user_email'],
        'type'   => intval($row['user_type']),
        'color'  => $row['user_color'],
        'avatar' => $row['user_avatar'],
        'modules' => [
            'accounting_enabled'     => (bool) $config_module_enable_accounting,
            'ticket_charges_enabled' => (bool) $config_module_enable_ticket_charges,
        ],
        // Roles audit P4: what this login may use, so the app can hide screens it cannot open.
        // permissions: every module => 0 (none), 1 (view), 2 (edit), 3 (full); admins are 3 everywhere.
        // limited: a module-only login (no Departments, Tickets/assets/docs or Assets) - the API allows it
        // only me, notifications and its own modules' kb/reports/alerts.
        'is_admin'    => !empty($me_profile['admin']),
        'limited'     => itflow_profile_is_limited($me_profile),
        'permissions' => itflow_profile_permission_map($me_profile),
    ]);
}

if ($method === 'PUT' && isset(json_decode(file_get_contents('php://input'), true)['device_public_key_pem'])) {
    // Registers/replaces this device's biometric-gate public key, used by
    // api/v1/credentials.php to verify a signed step-up challenge instead of
    // trusting a client-supplied "biometric happened" claim. One key per
    // user (single-device model) - re-registering (reinstall, new device, a
    // biometric-enrollment-invalidated key regenerating) overwrites the previous key.
    //
    // IT-INJ-6: the bearer token alone must NOT be able to do this, or whoever holds a stolen token enrols their own
    // key and passes the very step-up that is meant to protect the credentials. So enrolment needs the account password
    // (and the TOTP / recovery code when MFA is on) in the body - the same proof PUT /me asks for to change the password.
    // Every attempt and outcome is written to the audit trail.
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $pem  = trim($body['device_public_key_pem'] ?? '');

    require_once __DIR__ . '/../../includes/security_policy.php';
    require_once __DIR__ . '/../../includes/security_crypto.php';
    require_once $DOCUMENT_ROOT . '/plugins/totp/totp.php';

    $bio_audit = static function (string $result, string $why) use ($api_user_id, $session_name): void {
        \ITFlow\Audit\AuditService::record('vault.api_stepup_key_enrol', (int) $api_user_id, 'user', (int) $api_user_id, $result, ($session_name ?? 'User') . ' - API biometric step-up key enrolment: ' . $why, ['via' => 'api']);
    };

    // Brute-force guard on the password check: the app's API limiter (needs Redis; fails open without it) plus a count of
    // recent denied attempts from the audit trail, which works without Redis.
    // IT-RT-IT-AUTH-4: the count, the password check and the denied-row write run under one per-user lock (parallel guesses used to all pass the count).
    require_once __DIR__ . '/../../includes/api_account_proof.php';
    if (!apiAccountProofLockAcquire($mysqli, (int) $api_user_id, 'stepupenrol')) {
        $bio_audit('blocked', 'rate limited');
        header('Retry-After: 5');
        api_error(429, 'Too many attempts. Try again later.');
    }
    $bio_denied = mysqli_fetch_row(mysqli_query($mysqli,
        "SELECT COUNT(*) FROM audit_events WHERE event_type = 'vault.api_stepup_key_enrol' AND action = 'denied' AND actor_user_id = " . intval($api_user_id) . " AND created_at > (NOW() - INTERVAL 10 MINUTE)"));
    if (!api_rate_limit('stepup_enrol:' . intval($api_user_id), 10, 600) || (int) ($bio_denied[0] ?? 0) >= 5) {
        $bio_audit('blocked', 'rate limited');
        header('Retry-After: ' . api_rate_limit_retry_after());
        api_error(429, 'Too many attempts. Try again later.');
    }

    $bio_user = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT user_password, user_token FROM users WHERE user_id = " . intval($api_user_id) . " LIMIT 1"));
    $bio_pass = (string) ($body['current_password'] ?? '');
    if (!$bio_user || $bio_pass === '' || !password_verify($bio_pass, (string) $bio_user['user_password'])) {
        $bio_audit('denied', 'current password missing or wrong');
        api_error(401, 'Current password is required to register a biometric key');
    }
    $bio_totp_secret = secUserTotpSecret($bio_user['user_token'] ?? '', (int) $api_user_id);
    // IT-DS-twin-R26 (IT-DS-113 pattern): MFA is on when a seed is STORED. A seed that cannot be read decrypts to '' and must not mean
    // "no MFA" - that would enrol an attacker's key with the password alone. Refuse instead.
    if (empty($bio_totp_secret) && (string) ($bio_user['user_token'] ?? '') !== '') {
        $bio_audit('denied', 'the stored MFA seed cannot be read');
        api_error(403, 'Two-factor authentication is unavailable for this account. Contact an administrator.');
    }
    if (!empty($bio_totp_secret)) {
        $bio_code = trim((string) ($body['totp_code'] ?? ''));
        $bio_code_ok = $bio_code !== '' && (
            TokenAuth6238::verifyOnce($bio_totp_secret, $bio_code)
            || (secLooksLikeRecoveryCode($bio_code) && secRecoveryCodeConsume($mysqli, (int) $api_user_id, $bio_code, (string) ($_SERVER['REMOTE_ADDR'] ?? '')))
        );
        if (!$bio_code_ok) {
            $bio_audit('denied', 'MFA code missing or wrong');
            api_error(401, 'MFA code required to register a biometric key');
        }
    }

    if (!preg_match('/^-----BEGIN PUBLIC KEY-----.+-----END PUBLIC KEY-----\s*$/s', $pem)) {
        api_error(400, 'Invalid public key format');
    }
    if (!openssl_pkey_get_public($pem)) {
        api_error(400, 'Invalid public key');
    }

    $bio_had_key = (bool) mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM api_biometric_keys WHERE user_id = " . intval($api_user_id) . " LIMIT 1"));
    $bio_audit('success', $bio_had_key ? 'replaced the registered key' : 'registered a new key');

    $esc_pem = mysqli_real_escape_string($mysqli, $pem);
    mysqli_query($mysqli,
        "INSERT INTO api_biometric_keys (user_id, device_public_key_pem)
         VALUES ($api_user_id, '$esc_pem')
         ON DUPLICATE KEY UPDATE device_public_key_pem = '$esc_pem'"
    );
    api_response(200, ['ok' => true]);
}

if ($method === 'PUT' && isset(json_decode(file_get_contents('php://input'), true)['fcm_token'])) {
    $body      = json_decode(file_get_contents('php://input'), true) ?? [];
    $fcm_token = mysqli_real_escape_string($mysqli, trim($body['fcm_token'] ?? ''));

    // Get the api_token row for this user's current Bearer token
    $auth_header = $_SERVER['HTTP_AUTHORIZATION']
                ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
                ?? '';
    if (empty($auth_header) && function_exists('getallheaders')) {
        $hdrs = getallheaders();
        $auth_header = $hdrs['Authorization'] ?? $hdrs['authorization'] ?? '';
    }
    preg_match('/^Bearer\s+(\S+)$/i', $auth_header, $bearer_match);
    $token_hash_esc = mysqli_real_escape_string($mysqli, hash('sha256', $bearer_match[1] ?? ''));

    if ($fcm_token) {
        mysqli_query($mysqli, "UPDATE api_tokens SET token_fcm_token = '$fcm_token' WHERE token_hash = '$token_hash_esc' AND token_user_id = $api_user_id");
    } else {
        mysqli_query($mysqli, "UPDATE api_tokens SET token_fcm_token = NULL WHERE token_hash = '$token_hash_esc' AND token_user_id = $api_user_id");
    }
    api_response(200, ['ok' => true]);
}

if ($method === 'PUT' || $method === 'POST') {
    $body     = json_decode(file_get_contents('php://input'), true) ?? [];
    $name_raw  = trim((string) ($body['name'] ?? ''));
    $email_raw = trim((string) ($body['email'] ?? ''));
    $cur_pass = trim($body['current_password'] ?? '');
    $new_pass = trim($body['new_password'] ?? '');

    if ($name_raw === '' || $email_raw === '') api_error(400, 'name and email required');
    // Same limits and format as the account itself (IT-DS-167): a free-form name or e-mail is what let one agent shadow a colleague's login.
    if (mb_strlen($name_raw) > 200 || mb_strlen($email_raw) > 200) api_error(400, 'name or email too long');
    if (!filter_var($email_raw, FILTER_VALIDATE_EMAIL)) api_error(400, 'email is not a valid address');
    $name  = mysqli_real_escape_string($mysqli, $name_raw);
    $email = mysqli_real_escape_string($mysqli, $email_raw);

    require_once __DIR__ . '/../../includes/api_account_proof.php';
    $me_row = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT user_name, user_email, user_password, user_token FROM users WHERE user_id = $api_user_id LIMIT 1"));
    $email_changed = strcasecmp($email_raw, (string) ($me_row['user_email'] ?? '')) !== 0;
    $name_changed = $name_raw !== (string) ($me_row['user_name'] ?? '');

    // Neither the new e-mail nor the new name may be another active staff account's name or e-mail (IT-DS-twin-R25): the mobile sign-in
    // matches name OR e-mail, so a taken name would hijack that colleague's login. Only a CHANGED value is checked (R18).
    if (accountIdentifierClash($mysqli, (int) $api_user_id, $name, $email, $name_changed, $email_changed)) {
        api_error(409, 'name or email is already used by another account');
    }

    $updates = ["user_name = '$name'", "user_email = '$email'"];

    if ($new_pass || $email_changed) {
        require_once __DIR__ . '/../../includes/security_policy.php';
        require_once __DIR__ . '/../../includes/security_sessions.php';
        require_once __DIR__ . '/../../includes/security_crypto.php';
        require_once $DOCUMENT_ROOT . '/plugins/totp/totp.php';
        // The current password is the proof for both a password change and a change of the sign-in e-mail (IT-DS-110). Attempts are
        // counted in the audit trail (works without Redis) and one generic answer is given for any failed proof, so this is not an oracle.
        if (!apiAccountProofLockAcquire($mysqli, (int) $api_user_id) || apiAccountProofLocked($mysqli, (int) $api_user_id) || !api_rate_limit('me_proof:' . intval($api_user_id), 10, 600)) {
            header('Retry-After: ' . api_rate_limit_retry_after());
            api_error(429, 'Too many attempts. Try again later.');
        }
        $user = $me_row;
        if ($cur_pass === '' || !password_verify($cur_pass, (string) $user['user_password'])) {
            apiAccountProofDenied((int) $api_user_id, 'current password missing or wrong');
            api_error(401, 'Current password is incorrect');
        }
        // A valid API bearer token alone used to be enough to change the account password - the token was only
        // ever checked against MFA once, at the login step that issued it. If MFA is on, this step-up re-checks
        // it too, the same as disabling MFA now does (agent/user/post/profile.php) - otherwise a stolen/leaked
        // bearer token could set a new password with no second factor at all.
        $own_totp_secret = secUserTotpSecret($user['user_token'] ?? '', (int) $api_user_id);
        // IT-DS-twin-R26: an unreadable stored seed is "MFA unavailable", not "MFA off"
        if (empty($own_totp_secret) && (string) ($user['user_token'] ?? '') !== '') {
            apiAccountProofDenied((int) $api_user_id, 'the stored MFA seed cannot be read');
            api_error(403, 'Two-factor authentication is unavailable for this account. Contact an administrator.');
        }
        if (!empty($own_totp_secret)) {
            $totp_code = trim((string) ($body['totp_code'] ?? ''));
            $totp_ok = !empty($totp_code) && (
                TokenAuth6238::verifyOnce($own_totp_secret, $totp_code)
                || (secLooksLikeRecoveryCode($totp_code) && secRecoveryCodeConsume($mysqli, (int) $api_user_id, $totp_code, (string) ($_SERVER['REMOTE_ADDR'] ?? '')))
            );
            if (!$totp_ok) {
                apiAccountProofDenied((int) $api_user_id, 'MFA code missing or wrong');
                api_error(401, 'MFA code required to change your password');
            }
        }
    }
    // IT-RT19: the same self-service e-mail rule as the web profile (userSelfEmailChange), after the password / MFA proof so the answer is not an oracle for contact addresses: below Support level 3 the address stays; an address of a customer contact / portal login is refused
    if ($email_changed) {
        require_once __DIR__ . '/../../includes/task_approval_guard.php';
        $self_email = userSelfEmailChange($mysqli, (string) ($me_row['user_email'] ?? ''), $email_raw, itflow_profile_level(itflow_user_access_profile(intval($api_user_id)), 'module_support'));
        if (!$self_email['ok']) {
            \ITFlow\Audit\AuditService::record('auth.email_change_refused', (int) $api_user_id, 'user', (int) $api_user_id, 'denied', ($session_name ?? 'User') . ' tried to change their own e-mail address (' . ($self_email['message'] ?? '') . '): refused (mobile API)', ['via' => 'api', 'code' => $self_email['code'] ?? '']);
            api_error(403, $self_email['code'] === 'held' ? 'Your e-mail address is changed by an administrator or a level-3 user' : 'That e-mail address belongs to a customer contact or portal login');
        }
    }

    if ($new_pass) {
        // Staff password policy (length from Admin > Settings > Security, not the name or email, optional breach check)
        $policy_error = secPasswordPolicyError($new_pass, ['name' => $name_raw, 'email' => $email_raw, 'username' => $email_raw], $mysqli);
        if ($policy_error !== null) api_error(400, $policy_error);
        $hash = secPasswordHash($new_pass);
        $esc_hash = mysqli_real_escape_string($mysqli, $hash);
        $updates[] = "user_password = '$esc_hash'";
        // The credential vault key is sealed under the password: seal it under the new one too (IT-DS-111), as the web change does.
        $new_wrap = apiRewrapUserVaultKey($mysqli, (int) $api_user_id, $cur_pass, $new_pass);
        if ($new_wrap !== null) {
            $updates[] = "user_specific_encryption_ciphertext = '" . mysqli_real_escape_string($mysqli, $new_wrap) . "'";
        }
    }

    $set = implode(', ', $updates);
    mysqli_query($mysqli, "UPDATE users SET $set WHERE user_id = $api_user_id");
    if ($new_pass) {
        // A changed password signs every browser session out and ends remember-me cookies.
        $sessions_ended = secSessionsOnPasswordChange($mysqli, intval($api_user_id), null);
        // Every other bearer credential of this account ends (IT-DS-17); the token making this call stays so the app is not logged out mid-request.
        // IR10: index.php authenticated with $raw_token ($bearer_match only exists in the fcm_token branch above). Keep that token; with no token known, keep none.
        $keep_token_hash = (string) ($raw_token ?? '') !== '' ? hash('sha256', (string) $raw_token) : null;
        userRevokeBearerCredentials($mysqli, intval($api_user_id), $keep_token_hash, (string) ($session_ip ?? getIP()));   // IT-RT13: the owner's own change from a recognised address keeps their recognised addresses
        \ITFlow\Audit\AuditService::record('auth.password_changed', (int) $api_user_id, 'user', (int) $api_user_id, 'success', ($session_name ?? 'User') . ' changed their password (mobile API)', ['sessions_revoked' => $sessions_ended, 'via' => 'api']);
    }
    api_response(200, ['ok' => true]);
}

api_error(405, 'Method not allowed');
