<?php

/*
 * RivetIT - GET/POST request handler for user (agent) management
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

require_once __DIR__ . '/../../includes/security_policy.php';
require_once __DIR__ . '/../../includes/security_sessions.php';
require_once __DIR__ . '/../../includes/user_credentials_revoke.php';

if (isset($_POST['add_user'])) {

    validateCSRFToken($_POST['csrf_token']);

    require_once 'user_model.php';
    require_once 'user_validate.php';

    // Name and e-mail must be usable, and the e-mail must not already belong to another staff account (logins are looked up by e-mail).
    $user_form_error = userFormError($mysqli, $name, $email, 0);
    if ($user_form_error !== null) {
        flash_alert($user_form_error, 'error');
        redirect();
    }

    // Same email-format check admin/post/portal_users.php applies when creating a department login - an
    // unvalidated value here becomes this agent's login identity, and login.php itself requires
    // FILTER_VALIDATE_EMAIL to even attempt a sign-in, so a malformed address created here can never log in.
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash_alert("Enter a valid email address.", 'error');
        redirect();
    }

    // Staff password policy: length, not the name / email, optional breach check
    $policy_error = secPasswordPolicyError(trim((string) ($_POST['password'] ?? '')), ['name' => trim((string) ($_POST['name'] ?? '')), 'email' => trim((string) ($_POST['email'] ?? '')), 'username' => trim((string) ($_POST['email'] ?? ''))], $mysqli);
    if ($policy_error !== null) {
        flash_alert($policy_error, 'error');
        redirect();
    }

    // Two logins on one address make password reset and sign-in ambiguous (archived users still own their address).
    if (mysqli_num_rows(mysqli_query($mysqli, "SELECT user_id FROM users WHERE user_email = '$email' LIMIT 1")) > 0) {
        flash_alert("A user with the email <strong>$email</strong> already exists. Nothing was created.", 'error');
        redirect();
    }

    $password = secPasswordHash(trim($_POST['password']));
    $user_specific_encryption_ciphertext = encryptUserSpecificKey(trim($_POST['password']));

    mysqli_query($mysqli, "INSERT INTO users SET user_name = '$name', user_email = '$email', user_password = '$password', user_specific_encryption_ciphertext = '$user_specific_encryption_ciphertext', user_role_id = $role");

    $user_id = mysqli_insert_id($mysqli);

    // Add Client Access Permissions if set
    if (isset($_POST['clients'])) {
        foreach($_POST['clients'] as $client_id) {
            $client_id = intval($client_id);
            if ($client_id <= 0) { continue; } // client 0 is not a department: it would make the user look restricted with nothing visible
            mysqli_query($mysqli,"INSERT INTO user_client_permissions SET user_id = $user_id, client_id = $client_id");
        }
    }

    if (!file_exists("../uploads/users/$user_id/")) {
        mkdirMissing("../uploads/users/$user_id");
    }

    // Check for and process image/photo
    $extended_alert_description = '';
    if (isset($_FILES['file']['tmp_name'])) {
        if ($new_file_name = checkFileUpload($_FILES['file'], array('jpg', 'jpeg', 'gif', 'png', 'webp'))) {

            $file_tmp_path = $_FILES['file']['tmp_name'];

            // directory in which the uploaded file will be moved
            $upload_file_dir = "../uploads/users/$user_id/";
            $dest_path = $upload_file_dir . $new_file_name;
            move_uploaded_file($file_tmp_path, $dest_path);

            // Set Avatar
            mysqli_query($mysqli, "UPDATE users SET user_avatar = '$new_file_name' WHERE user_id = $user_id");
            $extended_alert_description = '. File successfully uploaded.';
        }
    }

    // Create Settings
    mysqli_query($mysqli, "INSERT INTO user_settings SET user_id = $user_id, user_config_force_mfa = $force_mfa");

    $sql = mysqli_query($mysqli,"SELECT * FROM companies WHERE company_id = 1");
    $row = mysqli_fetch_assoc($sql);
    $company_name = sanitizeInput($row['company_name']);

    // Sanitize Config vars from load_global_settings.php
    $config_mail_from_name = sanitizeInput($config_mail_from_name);
    $config_mail_from_email = sanitizeInput($config_mail_from_email);
    $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
    $config_login_key_secret = mysqli_real_escape_string($mysqli, $config_login_key_secret);
    $config_base_url = sanitizeInput($config_base_url);

    // Send user e-mail, if specified
    if (isset($_POST['send_email']) && !empty($config_smtp_host) && filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $subject = "Your new $company_name " . APP_NAME . " account";
        $body = "Hello $name,<br><br>A " . htmlspecialchars(APP_NAME) . " account has been setup for you. Please contact your administrator for your initial login credentials, then change your password upon first login.<br><br>Username: $email <br>Login URL: https://$config_base_url/login.php?key=$config_login_key_secret<br><br>--<br>$company_name - Support<br>$config_ticket_from_email";

        $data = [
            [
                'from' => $config_mail_from_email,
                'from_name' => $config_mail_from_name,
                'recipient' => $email,
                'recipient_name' => $name,
                'subject' => $subject,
                'body' => $body
            ]
        ];
        $mail = addToMailQueue($data);

        if ($mail !== true) {
            mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Mail', notification = 'Failed to send email to $email'");
            mysqli_query($mysqli, "INSERT INTO logs SET log_type = 'Mail', log_action = 'Error', log_description = 'Failed to send email to $email regarding $subject. $mail', log_ip = '$session_ip', log_user_agent = '$session_user_agent',  log_user_id = $session_user_id, log_entity_id = $user_id" . rivetLogClockSql($mysqli));
        }

    }

    logAction("User", "Create", "$session_name created user $name", 0, $user_id);

    flash_alert("User <strong>$name</strong> created" . $extended_alert_description);

    redirect();

}

if (isset($_POST['edit_user'])) {

    validateCSRFToken($_POST['csrf_token']);

    require_once 'user_model.php';
    require_once 'user_validate.php';

    // Same email-format check as add_user above (and admin/post/portal_users.php's edit handler) - this is
    // still the field used to sign in.
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash_alert("Enter a valid email address.", 'error');
        redirect();
    }

    $user_id = intval($_POST['user_id']);

    // Name and e-mail must be usable, and the e-mail must not already belong to another staff account (logins are looked up by e-mail).
    $user_form_error = userFormError($mysqli, $name, $email, $user_id);
    if ($user_form_error !== null) {
        flash_alert($user_form_error, 'error');
        redirect();
    }
    $new_password = trim($_POST['new_password']);
    if ($new_password !== '') {
        $policy_error = secPasswordPolicyError($new_password, ['name' => trim((string) ($_POST['name'] ?? '')), 'email' => trim((string) ($_POST['email'] ?? '')), 'username' => trim((string) ($_POST['email'] ?? ''))], $mysqli);
        if ($policy_error !== null) {
            flash_alert($policy_error, 'error');
            redirect();
        }
    }
    $mcp_issuer = trim((string) ($_POST['mcp_issuer'] ?? ''));
    $mcp_subject = trim((string) ($_POST['mcp_subject'] ?? ''));
    $issuer_parts = $mcp_issuer !== '' ? parse_url($mcp_issuer) : [];
    if (($mcp_issuer === '') !== ($mcp_subject === '')
        || strlen($mcp_issuer) > 255 || strlen($mcp_subject) > 255
        || ($mcp_issuer !== '' && (!is_array($issuer_parts)
            || ($issuer_parts['scheme'] ?? '') !== 'https' || empty($issuer_parts['host'])
            || isset($issuer_parts['user']) || isset($issuer_parts['pass'])
            || isset($issuer_parts['query']) || isset($issuer_parts['fragment'])))) {
        flash_alert('Enter both an HTTPS OAuth issuer and immutable subject, or clear both.', 'error');
        redirect();
    }
    if ($mcp_issuer !== '') {
        $check = $mysqli->prepare('SELECT user_id FROM users WHERE user_oidc_issuer = ? AND user_oidc_subject = ? AND user_id <> ? LIMIT 1');
        $check->bind_param('ssi', $mcp_issuer, $mcp_subject, $user_id);
        $check->execute();
        if ($check->get_result()->fetch_assoc()) {
            flash_alert('This OAuth identity is already linked to another account.', 'error');
            redirect();
        }
    }

    // Company SSO link (agents). Only handled when the field was shown; blank clears the link.
    $sso_save = false;
    $sso_issuer_value = null;
    $sso_subject_value = null;
    if (!empty($_POST['sso_field_present'])) {
        $sso_save = true;
        $sso_posted = trim((string) ($_POST['sso_subject'] ?? ''));
        if ($sso_posted !== '') {
            $role_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT role_is_admin FROM user_roles WHERE role_id = $role LIMIT 1"));
            if (strlen($sso_posted) > 255 || empty($config_oidc_enabled) || empty($config_oidc_agent_enabled) || $config_oidc_issuer === '') {
                flash_alert('Company SSO sign-in for agents is not enabled, or the subject is too long.', 'error');
                redirect();
            }
            if (!empty($role_row['role_is_admin'])) {
                flash_alert('Administrators keep local sign-in and cannot be linked to company SSO.', 'error');
                redirect();
            }
            $check = $mysqli->prepare('SELECT user_id FROM users WHERE user_sso_issuer = ? AND user_sso_subject = ? AND user_id <> ? LIMIT 1');
            $check->bind_param('ssi', $config_oidc_issuer, $sso_posted, $user_id);
            $check->execute();
            if ($check->get_result()->fetch_assoc()) {
                flash_alert('That provider subject is already linked to another account.', 'error');
                redirect();
            }
            $sso_issuer_value = $config_oidc_issuer;
            $sso_subject_value = $sso_posted;
        }
    }

    // Never move the last active administrator to a role without admin access
    $cur = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT r.role_is_admin FROM users u JOIN user_roles r ON r.role_id = u.user_role_id WHERE u.user_id = $user_id AND u.user_type = 1 AND u.user_status = 1 AND u.user_archived_at IS NULL"));
    $new_role = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT role_is_admin FROM user_roles WHERE role_id = $role"));
    if (!empty($cur['role_is_admin']) && empty($new_role['role_is_admin'])) {
        $other_admins = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM users u JOIN user_roles r ON r.role_id = u.user_role_id WHERE r.role_is_admin = 1 AND u.user_id <> $user_id AND u.user_type = 1 AND u.user_status = 1 AND u.user_archived_at IS NULL"));
        if (intval($other_admins[0] ?? 0) === 0) {
            flash_alert("Role was not changed: this is the only active administrator. Make another user an administrator first.", 'error');
            redirect();
        }
    }

    // Before the edit: the role and the department access this user has now, for the audit trail's role / access change events below.
    $audit_old_role = intval(getFieldById('users', $user_id, 'user_role_id'));
    $audit_old_clients = [];
    $audit_res = mysqli_query($mysqli, "SELECT client_id FROM user_client_permissions WHERE user_id = $user_id ORDER BY client_id");
    while ($audit_res && ($audit_row = mysqli_fetch_row($audit_res))) { $audit_old_clients[] = intval($audit_row[0]); }

    // Every check that can abort runs before the first write, so "Nothing was changed" is true (IT-DS-79).
    if (mysqli_num_rows(mysqli_query($mysqli, "SELECT user_id FROM users WHERE user_email = '$email' AND user_id <> $user_id LIMIT 1")) > 0) {
        flash_alert("Another user already uses the email <strong>$email</strong>. Nothing was changed.", 'error');
        redirect();
    }

    // Self-service-only changes: an administrator's own password, 2FA and sign-in e-mail change on their profile page, where the
    // current password / a code is asked for. A stolen admin session must not be able to take the account over from here (IT-DS-80).
    if ($user_id === intval($session_user_id)) {
        $own_email_now = (string) getFieldById('users', $user_id, 'user_email', 'raw');
        // IT-DS-twin-R23: switching OFF the "require MFA" policy on one's own account is the same kind of weakening
        $own_force_mfa_row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_config_force_mfa FROM user_settings WHERE user_id = $user_id LIMIT 1"));
        $own_force_mfa_now = intval($own_force_mfa_row[0] ?? 0);
        $own_force_mfa_off = $own_force_mfa_now === 1 && intval($_POST['force_mfa'] ?? 0) !== 1;
        if ($new_password !== '' || (isset($_POST['2fa']) && $_POST['2fa'] === 'disable') || $own_force_mfa_off || strcasecmp($own_email_now, trim((string) ($_POST['email'] ?? ''))) !== 0) {
            flash_alert("Change your own password, two-factor authentication and sign-in e-mail from your profile page, where your current password is asked for. Nothing was changed.", 'error');
            redirect();
        }
    }

    // Update Client Access. Only the departments the form can show (not archived) are rewritten: a grant for an archived or removed
    // department is kept, otherwise editing a restricted agent would silently make them unrestricted (IT-DS-16).
    mysqli_query($mysqli,"DELETE FROM user_client_permissions WHERE user_id = $user_id AND (client_id <= 0 OR client_id IN (SELECT client_id FROM clients WHERE client_archived_at IS NULL))");
    if (isset($_POST['clients'])) {
        foreach($_POST['clients'] as $client_id) {
            $client_id = intval($client_id);
            if ($client_id <= 0) { continue; } // client 0 is not a department: it would make the user look restricted with nothing visible
            mysqli_query($mysqli,"INSERT INTO user_client_permissions SET user_id = $user_id, client_id = $client_id");
        }
    }

    // Get current Avatar
    $sql = mysqli_query($mysqli, "SELECT user_avatar FROM users WHERE user_id = $user_id");
    $row = mysqli_fetch_assoc($sql);
    $existing_file_name = sanitizeInput($row['user_avatar']);

    $extended_log_description = '';
    if (!empty($_POST['2fa'])) {
        $two_fa = $_POST['2fa'];
    }

    if (!file_exists("../uploads/users/$user_id/")) {
        mkdirMissing("../uploads/users/$user_id");
    }

    // Check for and process image/photo
    $extended_alert_description = '';
    if (isset($_FILES['file']['tmp_name'])) {
        if ($new_file_name = checkFileUpload($_FILES['file'], array('jpg', 'jpeg', 'gif', 'png', 'webp'))) {

            $file_tmp_path = $_FILES['file']['tmp_name'];

            // directory in which the uploaded file will be moved
            $upload_file_dir = "../uploads/users/$user_id/";
            $dest_path = $upload_file_dir . $new_file_name;
            move_uploaded_file($file_tmp_path, $dest_path);

            // Delete old file
            if (isUploadReferenceName($existing_file_name)) { unlink("../uploads/users/$user_id/$existing_file_name"); }

            // Set Avatar
            mysqli_query($mysqli, "UPDATE users SET user_avatar = '$new_file_name' WHERE user_id = $user_id");
            $extended_alert_description = '. File successfully uploaded.';

        }
    }

    mysqli_query($mysqli, "UPDATE users SET user_name = '$name', user_email = '$email', user_role_id = $role WHERE user_id = $user_id");
    $identity_issuer = $mcp_issuer !== '' ? $mcp_issuer : null;
    $identity_subject = $mcp_subject !== '' ? $mcp_subject : null;
    $identity = $mysqli->prepare('UPDATE users SET user_oidc_issuer = ?, user_oidc_subject = ? WHERE user_id = ? AND user_type = 1');
    $identity->bind_param('ssi', $identity_issuer, $identity_subject, $user_id);
    $identity->execute();
    if ($sso_save) {
        $sso_link = $mysqli->prepare('UPDATE users SET user_sso_issuer = ?, user_sso_subject = ? WHERE user_id = ? AND user_type = 1');
        $sso_link->bind_param('ssi', $sso_issuer_value, $sso_subject_value, $user_id);
        $sso_link->execute();
        $extended_log_description .= $sso_subject_value !== null ? ', company SSO linked' : ', company SSO link cleared';
    }

    if (!empty($new_password)) {
        $new_password = secPasswordHash($new_password);
        $user_specific_encryption_ciphertext = encryptUserSpecificKey(trim($_POST['new_password']), $user_id);
        mysqli_query($mysqli, "UPDATE users SET user_password = '$new_password', user_specific_encryption_ciphertext = '$user_specific_encryption_ciphertext' WHERE user_id = $user_id");
        // An administrator-set password signs that user out everywhere and ends their remember-me cookies
        // (the administrator's own session is kept when they changed their own password here).
        secSessionsOnPasswordChange($mysqli, $user_id, $user_id === intval($session_user_id) ? intval($_SESSION['sec_row'] ?? 0) : null);
        userRevokeBearerCredentials($mysqli, $user_id);   // mobile / MCP / portal tokens do not survive a password reset (IT-DS-17)
        //Extended Logging
        $extended_log_description .= ", password changed";
    }

    if (!empty($two_fa) && $two_fa == 'disable') {
        mysqli_query($mysqli, "UPDATE users SET user_token = '' WHERE user_id = '$user_id'");
        secRecoveryCodesDelete($mysqli, intval($user_id));
        userRevokeOtherLogins($mysqli, intval($user_id), intval($user_id) === intval($session_user_id) ? (intval($_SESSION['sec_row'] ?? 0) ?: null) : null, 'mfa_disabled');   // IT-DS-17
        mysqli_query($mysqli, "INSERT INTO logs SET log_type = 'User', log_action = 'Modify', log_description = '$session_name disabled 2FA for $name', log_ip = '$session_ip', log_user_agent = '$session_user_agent', log_user_id = $session_user_id" . rivetLogClockSql($mysqli));
    }

    //Update User Settings
    mysqli_query($mysqli, "UPDATE user_settings SET user_config_force_mfa = $force_mfa WHERE user_id = $user_id");

    logAction("User", "Edit", "$session_name edited user $name$extended_log_description", 0, $user_id);

    // Role and department-access changes get their own audit events (who, from what, to what).
    try {
        if (isset($audit_old_role) && $audit_old_role !== intval($role)) {
            \ITFlow\Audit\AuditService::record('user.role_changed', intval($session_user_id) ?: null, 'user', $user_id, 'update', "Role of $name changed",
                ['user_id' => $user_id, 'role_before' => $audit_old_role, 'role_after' => intval($role), 'role_before_name' => getFieldById('user_roles', $audit_old_role, 'role_name', 'raw'), 'role_after_name' => getFieldById('user_roles', intval($role), 'role_name', 'raw')]);
        }
        $audit_new_clients = array_values(array_unique(array_map('intval', $_POST['clients'] ?? [])));
        sort($audit_new_clients);
        if (isset($audit_old_clients) && $audit_old_clients !== $audit_new_clients) {
            \ITFlow\Audit\AuditService::record('user.department_access_changed', intval($session_user_id) ?: null, 'user', $user_id, 'update', "Department access of $name changed",
                ['user_id' => $user_id, 'before' => $audit_old_clients, 'after' => $audit_new_clients, 'note' => 'empty = every department']);
        }
    } catch (\RivetCore\Database\TransactionLostException $lost) { throw $lost; } catch (\Throwable $e) {
        // auditing never breaks the action
    }

    flash_alert("User <strong>$name</strong> updated" . $extended_alert_description);

    redirect();

}

if (isset($_GET['activate_user'])) {

    validateCSRFToken($_GET['csrf_token']);

    $user_id = intval($_GET['activate_user']);

    $user_name = sanitizeInput(getFieldById('users', $user_id, 'user_name'));

    mysqli_query($mysqli, "UPDATE users SET user_status = 1 WHERE user_id = $user_id");

    logAction("User", "Activate", "$session_name activated user $user_name", 0, $user_id);

    flash_alert("User <strong>$user_name</strong> activated");

    redirect();

}

if (isset($_GET['disable_user'])) {

    validateCSRFToken($_GET['csrf_token']);

    $user_id = intval($_GET['disable_user']);

    $user_name = sanitizeInput(getFieldById('users', $user_id, 'user_name'));

    mysqli_query($mysqli, "UPDATE users SET user_status = 0 WHERE user_id = $user_id");

    // Revoke API access. The bearer-token lookup in api/v1/index.php now filters
    // on user_status, but the row still has to go: api/v1/auth.php caches the
    // user's decrypted vault master key in api_tokens.token_enc_master_key at
    // login, so leaving the row behind leaves a usable copy of that key sitting
    // in the database. Same idea as the remember_tokens cleanup below.
    mysqli_query($mysqli, "DELETE FROM api_tokens WHERE token_user_id = $user_id");
    // Also the remember-me cookies, portal tokens and MCP grants (IT-DS-82); passkeys and identity links stay for a plain disable.
    userRevokeBearerCredentials($mysqli, $user_id);
    mysqli_query($mysqli, "DELETE FROM remember_tokens WHERE remember_token_user_id = $user_id");
    secSessionRevokeAll($mysqli, $user_id, null, 'user_disabled');

    // Un-assign tickets
    mysqli_query($mysqli, "UPDATE tickets SET ticket_assigned_to = 0 WHERE ticket_assigned_to = $user_id AND ticket_closed_at IS NULL");
    mysqli_query($mysqli, "UPDATE recurring_tickets SET recurring_ticket_assigned_to = 0 WHERE recurring_ticket_assigned_to = $user_id");

    logAction("User", "Disable", "$session_name disabled user $user_name", 0, $user_id);

    flash_alert("User <strong>$user_name</strong> disabled", 'error');

    redirect();

}

if (isset($_GET['disable_2fa'])) {
    validateCSRFToken($_GET['csrf_token']);
    $user_id   = intval($_GET['disable_2fa']);
    if ($user_id === intval($session_user_id)) {
        flash_alert("Manage your own two-factor authentication from your profile page.", 'error');
        redirect();
    }
    $user_name = sanitizeInput(getFieldById('users', $user_id, 'user_name'));
    mysqli_query($mysqli, "UPDATE users SET user_token = NULL WHERE user_id = $user_id");
    secRecoveryCodesDelete($mysqli, $user_id);
    userRevokeOtherLogins($mysqli, $user_id, null, 'mfa_disabled');   // IT-DS-17
    logAction("User", "Edit", "$session_name disabled 2FA for $user_name", 0, $user_id);
    flash_alert("2FA disabled for <strong>$user_name</strong>.", 'warning');
    redirect();
}

if (isset($_GET['delete_passkey'])) {
    validateCSRFToken($_GET['csrf_token']);
    $passkey_id = intval($_GET['delete_passkey']);
    $user_id    = intval($_GET['user_id']);
    if ($user_id === intval($session_user_id)) {
        flash_alert("Manage your own passkeys from your profile page.", 'error');
        redirect();
    }
    $user_name  = sanitizeInput(getFieldById('users', $user_id, 'user_name'));
    mysqli_query($mysqli, "DELETE FROM user_passkeys WHERE passkey_id = $passkey_id AND passkey_user_id = $user_id");
    userRevokeOtherLogins($mysqli, $user_id, null, 'passkey_removed');   // IT-DS-17
    logAction("User", "Edit", "$session_name deleted a passkey for $user_name", 0, $user_id);
    flash_alert("Passkey deleted for <strong>$user_name</strong>.", 'warning');
    redirect();
}

if (isset($_GET['revoke_remember_me'])) {

    validateCSRFToken($_GET['csrf_token']);

    $user_id = intval($_GET['revoke_remember_me']);

    $user_name = sanitizeInput(getFieldById('users', $user_id, 'user_name'));

    mysqli_query($mysqli, "DELETE FROM remember_tokens WHERE remember_token_user_id = $user_id");

    logAction("User", "Edit", "$session_name revoked all remember me tokens for user $user_name", 0, $user_id);

    flash_alert("User <strong>$user_name</strong> remember me tokens revoked", 'error');

    redirect();

}

if (isset($_POST['archive_user'])) {

    validateCSRFToken($_POST['csrf_token']);

    $user_id = intval($_POST['user_id']);
    $ticket_assign = intval($_POST['ticket_assign']);
    $password = secPasswordHash(randomString());

    $user_name = sanitizeInput((string) getFieldById('users', $user_id, 'user_name', 'raw'));   // raw, then escaped once (IT-DS-81)

    // Un-assign / Re-assign tickets
    mysqli_query($mysqli, "UPDATE tickets SET ticket_assigned_to = $ticket_assign WHERE ticket_assigned_to = $user_id AND ticket_closed_at IS NULL AND ticket_resolved_at IS NULL");
    mysqli_query($mysqli, "UPDATE recurring_tickets SET recurring_ticket_assigned_to = $ticket_assign WHERE recurring_ticket_assigned_to = $user_id");

    // Archive user query
    mysqli_query($mysqli, "UPDATE users SET user_name = '$user_name (archived)', user_password = '$password', user_status = 0, user_specific_encryption_ciphertext = '', user_archived_at = NOW() WHERE user_id = $user_id");

    // Revoke API access. Blanking user_specific_encryption_ciphertext above does
    // NOT stop API credential decryption on its own - api/v1/auth.php stores the
    // already-decrypted master key on the token row (token_enc_master_key), so an
    // outstanding token would keep decrypting the vault long after the archive.
    // Deleting the row is what destroys that cached key.
    mysqli_query($mysqli, "DELETE FROM api_tokens WHERE token_user_id = $user_id");
    // An archived account keeps no way back in: passkeys, remember-me cookies, MCP grants, SSO / MCP identity links and 2FA are
    // all ended, so restoring the account later does not revive them (IT-DS-82).
    userRevokeAllLoginCredentials($mysqli, $user_id);

    logAction("User", "Archive", "$session_name archived user $user_name", 0, $user_id);

    flash_alert("User <strong>$user_name</strong> archived", 'error');

    redirect();

}

if (isset($_POST['restore_user'])) {

    validateCSRFToken($_POST['csrf_token']);

    $user_id = intval($_POST['user_id']);
    $new_password = trim($_POST['new_password']);
    $role = intval($_POST['role']);
    $extended_log_description = '';

    $user_name = (string) getFieldById('users', $user_id, 'user_name', 'raw');   // raw, then escaped once (IT-DS-81)
    $user_name = sanitizeInput(str_replace(" (archived)", "", $user_name)); //Removed (archived) from user_name

    // Restore user query
    mysqli_query($mysqli, "UPDATE users SET user_name = '$user_name', user_status = 1, user_role_id = $role, user_archived_at = NULL WHERE user_id = $user_id");

    if (!empty($new_password)) {
        $new_password = secPasswordHash($new_password);
        $user_specific_encryption_ciphertext = encryptUserSpecificKey(trim($_POST['new_password']), $user_id);
        mysqli_query($mysqli, "UPDATE users SET user_password = '$new_password', user_specific_encryption_ciphertext = '$user_specific_encryption_ciphertext' WHERE user_id = $user_id");
        secSessionsOnPasswordChange($mysqli, $user_id, null);
        userRevokeBearerCredentials($mysqli, $user_id);
        //Extended Logging
        $extended_log_description .= ", password changed";
    }

    logAction("User", "Restored", "$session_name restored user $user_name$extended_log_description", 0, $user_id);

    flash_alert("User <strong>$user_name</strong> restored");

    redirect();

}

if (isset($_POST['export_users_csv'])) {

    validateCSRFToken($_POST['csrf_token']);

    // Agents only (what the Users list shows), without archived users unless the dialog's box was ticked
    $include_archived = !empty($_POST['include_archived']);
    $archived_filter = $include_archived ? '' : 'AND user_archived_at IS NULL';
    $sql = mysqli_query($mysqli, "SELECT * FROM users LEFT JOIN user_roles ON user_role_id = role_id WHERE user_type = 1 $archived_filter ORDER BY user_name ASC");

    $count = mysqli_num_rows($sql);

    if ($count > 0) {
        $delimiter = ",";
        $enclosure = '"';
        $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
        $filename = "Users-" . date('Y-m-d') . ".csv";

        //create a file pointer
        $f = fopen('php://memory', 'w');

        //set column headers
        $fields = array('Name', 'Email', 'Role', 'Status', 'Creation Date');
        fputcsv($f, $fields, $delimiter, $enclosure, $escape);

        //output each row of the data, format line as csv and write to file pointer
        while($row = $sql->fetch_assoc()) {

            $user_status = intval($row['user_status']);
            if (!empty($row['user_archived_at'])) {
                $user_status_display = "Archived";
            } elseif ($user_status == 2) {
                $user_status_display = "Invited";
            } elseif ($user_status == 1) {
                $user_status_display = "Active";
            } else{
                $user_status_display = "Disabled";
            }

            // formula guard (IT-DS-83) with an empty escape character (IT-DS-twin-R21): one call does both
            \ITFlow\Reports\ReportExport::putRow($f, array($row['user_name'], $row['user_email'], $row['role_name'], $user_status_display, $row['user_created_at']));
        }

        //move back to beginning of file
        fseek($f, 0);

        //set headers to download file rather than displayed
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '";');

        //output all remaining data on a file pointer
        fpassthru($f);

        // Logging
        logAction("User", "Export", "$session_name exported $count user(s) to a CSV file");
    }
    exit;

}

if (isset($_POST['ir_reset_user_password'])) {

    // Incident response: allow mass reset of agent passwords

    validateCSRFToken($_POST['csrf_token']);

    // Confirm logged-in user password, for security
    $admin_password = $_POST['admin_password'];
    $sql = mysqli_query($mysqli, "SELECT * FROM users WHERE user_id = $session_user_id");
    $userRow = mysqli_fetch_assoc($sql);

    if (!password_verify($admin_password, $userRow['user_password'])) {
        flash_alert("Incorrect password.", 'error');
        redirect();
    }

    // Get agents/users, other than the current user
    // Agents only (user_type = 1): this resets and prints passwords, which Department Portal logins (including
    // SSO ones that have no password) must never be swept into.
    $sql_users = mysqli_query($mysqli, "SELECT * FROM users WHERE (user_archived_at IS NULL AND user_type = 1 AND user_id != $session_user_id)");

    // Reset passwords
    while ($row = mysqli_fetch_assoc($sql_users)) {
        $user_id = intval($row['user_id']);
        $user_email = sanitizeInput($row['user_email']);
        $new_password = randomString();
        $user_specific_encryption_ciphertext = encryptUserSpecificKey(trim($new_password), $user_id);

        echo $user_email . " -- " . $new_password; // Show
        $new_password = secPasswordHash($new_password);

        mysqli_query($mysqli, "UPDATE users SET user_password = '$new_password', user_specific_encryption_ciphertext = '$user_specific_encryption_ciphertext' WHERE user_id = $user_id");
        secSessionsOnPasswordChange($mysqli, $user_id, null);
        userRevokeBearerCredentials($mysqli, $user_id);

        echo "<br><br>";
    }

    logAction("User", "Edit", "$session_name reset ALL user passwords");

    exit; // Stay on the plain text password page

}
