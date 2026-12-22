<?php

require_once __DIR__ . "/../../includes/security_policy.php";

/*
 * RivetIT - GET/POST request handler for client contacts
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['add_contact'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    require_once 'contact_model.php';

    // IT-RT13: a typed portal password lets whoever knows it sign in to the portal AS the contact and answer the client's approvals (the sign-off gate). Setting one is a level-3
    // action; at level 2 the contact gets the invite / reset-mail flow and sets their own password.
    // IT-RT14: the whole portal login is a level-3 matter, not only the password: a level-2 technician could create a login with an e-mail he controls, reset it and answer the
    // approval himself. Below level 3 the contact is created WITHOUT a login (a level-3 user adds it); what was ignored is reported in the one final flash (it used to be overwritten).
    $portal_level3 = lookupUserPermission('module_client') >= 3;
    $portal_held = [];
    if (!empty($_POST['contact_password']) && !$portal_level3) {
        unset($_POST['contact_password']);
        $portal_held[] = 'the typed portal password';
    }

    $client_id = intval($_POST['client_id']);

    enforceClientAccess($client_id);

    // IT-RT16: while the department has a pending client approval a portal login (its password, e-mail, sign-in method) is a level-3 matter in BOTH modules: a user with Client 3 but
    // Support 2 created a login with his own address and answered the approval himself
    if ($portal_level3 && lookupUserPermission('module_support') < 3) {   // IT-RT17: ALWAYS (it was only while an approval was pending): a login set up by Client 3 / Support 2 ahead of a level-3 ask is a staged approver
        $portal_level3 = false;
        if (!empty($_POST['contact_password'])) {
            unset($_POST['contact_password']);
            $portal_held[] = 'the typed portal password';
        }
    }

    // IT-RT15: THE sign-off rule (approvalGateLockedFor): while the department has a pending client approval, a level-2 user may add a contact, but not with an e-mail address or an
    // approver role (primary / technical / billing): those decide who is mailed and who can answer the sign-off. A level-3 user sets them afterwards.
    $gate_held = [];
    if (approvalGateLockedFor($mysqli, ['client' => $client_id], 'module_client')) {
        if ($email !== '') { $gate_held[] = 'the e-mail address'; $email = ''; $email_raw = ''; }
        if ($contact_primary || $contact_technical || $contact_billing) { $gate_held[] = 'the primary / technical / billing role'; $contact_primary = $contact_technical = $contact_billing = 0; }
    }

    // IT-RT17: who is flagged primary / technical / billing decides who is mailed (and who can answer in the portal) a client's sign-off: adding a contact WITH such a role is a level-3
    // action ALWAYS, not only while an approval is pending (a role or e-mail staged by level 2 before a routine level-3 ask was approved by the technician himself). Level 2 still
    // adds UNFLAGGED contacts.
    $role_held = [];
    if (approvalContactEditsLocked() && ($contact_primary || $contact_technical || $contact_billing)) {
        $role_held[] = 'the primary / technical / billing role';
        $contact_primary = $contact_technical = $contact_billing = 0;
    }

    // Create User Account
    $user_id = 0;
    if ($name && $email && $auth_method && !$portal_level3) {
        $portal_held[] = 'the portal login';
    }
    if ($name && $email && $auth_method && $portal_level3) {

        // Set password
        if (!empty($_POST['contact_password'])) {
            $password_hash = secPasswordHash(trim($_POST['contact_password']));
        } else {
            // Set a random password
            $password_hash = secPasswordHash(randomString());
        }

        mysqli_query($mysqli, "INSERT INTO users SET user_name = '$name', user_email = '$email', user_password = '$password_hash', user_auth_method = '$auth_method', user_type = 2");

        $user_id = mysqli_insert_id($mysqli);
        logAction("Contact", "Modify", "$session_name created the portal login (#" . intval($user_id) . ") of contact $name", $client_id, 0);   // IT-RT14
    }

    mysqli_query($mysqli,"INSERT INTO contacts SET contact_name = '$name', contact_title = '$title', contact_phone_country_code = '$phone_country_code', contact_phone = '$phone', contact_extension = '$extension', contact_mobile_country_code = '$mobile_country_code', contact_mobile = '$mobile', contact_email = '$email', contact_pin = '$pin', contact_notes = '$notes', contact_important = $contact_important, contact_billing = $contact_billing, contact_technical = $contact_technical, contact_department = '$department', contact_location_id = $location_id, contact_user_id = $user_id, contact_client_id = $client_id");

    $contact_id = mysqli_insert_id($mysqli);
    approvalContactVetStamp($mysqli, intval($contact_id), intval($session_user_id), $email);   // IT-RT20: an explicit vet, only when a level-3 user saves the contact with its address
    queueWebhookEvent('contact.created', ['contact_id' => intval($contact_id), 'contact_name' => $_POST['name'] ?? '', 'contact_email' => $email !== '' ? $email_raw : '', 'client_id' => $client_id, 'source' => 'agent', 'created_by_user_id' => intval($session_user_id)]);

    // Hire / start date (same supplementary pattern as the edit branch; $start_date is YYYY-MM-DD or '').
    $start_date_ok = $start_date !== '' && ($start_date_dt = DateTime::createFromFormat('!Y-m-d', $start_date)) && $start_date_dt->format('Y-m-d') === $start_date;
    if ($start_date_ok) {
        mysqli_query($mysqli, "UPDATE contacts SET contact_start_date = '$start_date' WHERE contact_id = $contact_id");
    }
    \ITFlow\Workflow\LifecycleEvents::afterChange($mysqli, intval($contact_id), null);

    // Training (Phase 2, S20): a new person can match assignment rules at once (with their hire date, a new-hire
    // rule gives them hire + N days) instead of waiting for the nightly reconcile.
    if (($config_module_enable_training ?? 0) == 1 && class_exists(\ITFlow\Training\Assign\AssignmentService::class)) {
        try { (new \ITFlow\Training\Assign\AssignmentService(\ITFlow\Training\Core\Access::ctx($mysqli)))->reconcile([intval($contact_id)], 'contact_edit'); }
        catch (\Throwable $e) { error_log('Training: reconcile after contact add failed: ' . $e->getMessage()); }
    }

    // Add Tags
    if (isset($_POST['tags'])) {
        foreach($_POST['tags'] as $tag) {
            $tag = intval($tag);
            mysqli_query($mysqli, "INSERT INTO contact_tags SET contact_id = $contact_id, tag_id = $tag");
        }
    }

    //Update Primary contact in clients if primary contact is checked
    if ($contact_primary == 1) {
        mysqli_query($mysqli,"UPDATE contacts SET contact_primary = 0 WHERE contact_client_id = $client_id");
        mysqli_query($mysqli,"UPDATE contacts SET contact_primary = 1, contact_important = 1 WHERE contact_id = $contact_id");
    }

    // Check for and process image/photo
    if (isset($_FILES['file']['tmp_name'])) {
        if ($new_file_name = checkFileUpload($_FILES['file'], array('jpg', 'jpeg', 'gif', 'png', 'webp'))) {

            $file_tmp_path = $_FILES['file']['tmp_name'];

            // directory in which the uploaded file will be moved
            if (!file_exists("../uploads/clients/$client_id")) {
                mkdirMissing("../uploads/clients/$client_id");
            }
            $upload_file_dir = "../uploads/clients/$client_id/";
            $dest_path = $upload_file_dir . $new_file_name;
            move_uploaded_file($file_tmp_path, $dest_path);

            mysqli_query($mysqli,"UPDATE contacts SET contact_photo = '$new_file_name' WHERE contact_id = $contact_id");

        }
    }

    logAction("Contact", "Create", "$session_name created contact $name", $client_id, $contact_id);
    if ($portal_held) {
        logAction("Contact", "Modify", "$session_name (below level 3) tried to set " . implode(' and ', $portal_held) . " of new contact $name: ignored", $client_id, $contact_id);
    }
    if ($gate_held) {
        logAction("Contact", "Modify", "$session_name (below level 3) tried to set " . implode(' and ', $gate_held) . " of new contact $name: ignored (level 3 sets who signs off for the customer)", $client_id, $contact_id);   // IT-RT15
    }
    if ($role_held) {
        logAction("Contact", "Modify", "$session_name (below level 3) tried to set " . implode(' and ', $role_held) . " of new contact $name: ignored (a level-3 user sets the roles that decide who signs off for the customer)", $client_id, $contact_id);   // IT-RT17
    }

    customAction('contact_create', $contact_id);

    if ($role_held) {
        $gate_held = array_merge($gate_held, $role_held);   // IT-RT17: named in the one final flash
    }
    if ($portal_held || $gate_held) {
        flash_alert("Contact <strong>$name</strong> created, but " . implode(' and ', array_merge($portal_held, $gate_held)) . " was ignored (" . implode('; ', array_filter([$portal_held ? "only a level-3 user can create or change a contact's portal login" : '', $gate_held ? "only a level-3 user sets the e-mail address of a contact that is a sign-off recipient, or its primary / technical / billing role (they decide who signs off for the customer)" : ''])) . ").", 'warning');   // IT-RT16: only the reasons that applied
    } else {
        flash_alert("Contact <strong>$name</strong> created");
    }

    redirect();

}

if (isset($_POST['edit_contact'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    require_once 'contact_model.php';

    // IT-RT13: a typed portal password lets whoever knows it sign in to the portal AS the contact and answer the client's approvals (the sign-off gate). Setting one is a level-3
    // action; at level 2 the contact gets the invite / reset-mail flow and sets their own password.
    // IT-RT14: every field that decides who can sign in to the department portal (a new login, its password, its e-mail, its sign-in method) is level 3: a level-2 technician could
    // otherwise point the login at an address he reads, reset it and answer the client's approval himself. Below level 3 those fields are ignored (the other contact fields are saved)
    // and the ignored ones are named in the final flash and the audit log.
    $portal_level3 = lookupUserPermission('module_client') >= 3;
    $portal_held = [];
    if (!empty($_POST['contact_password']) && !$portal_level3) {
        unset($_POST['contact_password']);
        $portal_held[] = 'the typed portal password';
    }

    $auth_method_posted = array_key_exists('auth_method', $_POST);
    $email_posted_raw = trim((string) ($_POST['email'] ?? ''));   // IT-RT17: before the sign-off rule below puts the stored address back into $_POST['email']   // IT-RT17: the portal-off form has no such field; the select's "No Access" posts ''
    $contact_id = intval($_POST['contact_id']);
    $send_email = intval($_POST['send_email'] ?? 0);
    $vacation_start = trim((string) ($_POST['vacation_start'] ?? ''));
    $vacation_end = trim((string) ($_POST['vacation_end'] ?? ''));
    $valid_vacation_date = static function (string $value): bool {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    };
    if (($vacation_start === '') !== ($vacation_end === '')
        || ($vacation_start !== '' && (!$valid_vacation_date($vacation_start)
            || !$valid_vacation_date($vacation_end) || $vacation_end < $vacation_start))) {
        flash_alert('Enter a valid vacation start and end date, or leave both blank.', 'danger');
        redirect();
    }

    // Get Contact Info
    $sql = mysqli_query($mysqli,"SELECT contact_photo, contact_user_id, contact_client_id, contact_email, contact_primary, contact_technical, contact_billing FROM contacts WHERE contact_id = $contact_id");
    $row = mysqli_fetch_assoc($sql);
    $existing_contact_email = (string) ($row['contact_email'] ?? '');
    $existing_file_name = sanitizeInput($row['contact_photo']);
    $contact_user_id = intval($row['contact_user_id']);
    $client_id = intval($row['contact_client_id']);

    enforceClientAccess();

    // IT-RT16: while the department has a pending client approval a portal login (its password, e-mail, sign-in method) is a level-3 matter in BOTH modules: a user with Client 3 but
    // Support 2 created a login with his own address and answered the approval himself
    if ($portal_level3 && lookupUserPermission('module_support') < 3) {   // IT-RT17: ALWAYS (it was only while an approval was pending): a login set up by Client 3 / Support 2 ahead of a level-3 ask is a staged approver
        $portal_level3 = false;
        if (!empty($_POST['contact_password'])) {
            unset($_POST['contact_password']);
            $portal_held[] = 'the typed portal password';
        }
    }

    // IT-RT15: THE sign-off rule (approvalGateLockedFor): while the department has a pending client approval, a level-2 user does not change a contact's e-mail address or its
    // primary / technical / billing role, whether or not the contact has a portal login (they decide who is mailed the approval link and who can answer it); the rest of the
    // form still saves. The held fields are named in the one final flash and an audit row.
    // IT-RT17: ... and that holds ALWAYS, not only while an approval is pending: the e-mail address and the primary / technical / billing role of ANY contact are level 3 (the lower of
    // module_client and module_support), so a recipient is never staged by a level-2 user ahead of a routine level-3 ask. Level 2 keeps name / phone / title / notes / location.
    $gate_held = [];
    if (approvalContactEditsLocked()) {
        if (strcasecmp(trim((string) ($_POST['email'] ?? '')), trim($existing_contact_email)) !== 0) {
            $gate_held[] = 'the e-mail change';
            $_POST['email'] = $existing_contact_email;
            $email = sanitizeInput($existing_contact_email);
        }
        $held_roles = [];
        foreach (['contact_primary' => 'primary', 'contact_technical' => 'technical', 'contact_billing' => 'billing'] as $col => $label) {
            if (intval($$col) !== intval($row[$col] ?? 0)) { $held_roles[] = $label; $$col = intval($row[$col] ?? 0); }
        }
        if ($held_roles) { $gate_held[] = 'the ' . implode(' / ', $held_roles) . ' role change'; }
    }

    // IT-RT15: whoever holds a department portal login can answer that department's client approvals when the role makes it an approver: so, with or without a pending approval,
    // the primary / technical / billing role of a contact THAT HAS a portal login is a level-3 matter, like its e-mail, password and sign-in method
    if (!$portal_level3 && $contact_user_id > 0) {
        $held_login_roles = [];
        foreach (['contact_primary' => 'primary', 'contact_technical' => 'technical', 'contact_billing' => 'billing'] as $col => $label) {
            if (intval($$col) !== intval($row[$col] ?? 0)) { $held_login_roles[] = $label; $$col = intval($row[$col] ?? 0); }
        }
        if ($held_login_roles) { $portal_held[] = 'the ' . implode(' / ', $held_login_roles) . ' role change (this contact has a portal login)'; }
    }

    if (!file_exists("../uploads/clients/$client_id")) {
        mkdirMissing("../uploads/clients/$client_id");
    }

    // Update Existing User
    if ($contact_user_id > 0) {
        // IT-DS-93: this form may only edit a department login (user_type 2). A login that also carries an agent role is changed by
        // an administrator only, otherwise a department editor could reset the password of an agent-role account and sign in as it.
        $linked_login = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_type, user_role_id, user_auth_method FROM users WHERE user_id = $contact_user_id"));
        $login_editable = contactLoginEditable($linked_login, !empty($session_is_admin));
        if ($login_editable && !$portal_level3) {
            // IT-RT14: below level 3 only the display name of the login follows the contact; its sign-in method stays, and so does the e-mail of a contact that HAS a login (the contact
            // e-mail is where the approval mail goes and the login's own e-mail is what the reset link is sent to: the two stay in step)
            mysqli_query($mysqli, "UPDATE users SET user_name = '$name' WHERE user_id = $contact_user_id AND user_type = 2");
            $kept_email_raw = $existing_contact_email;
            if (strcasecmp(trim((string) ($_POST['email'] ?? '')), $kept_email_raw) !== 0) {
                $portal_held[] = 'the e-mail change (this contact has a portal login)';
                $email = sanitizeInput($kept_email_raw);
            }
            if ($auth_method_posted && strcasecmp((string) $auth_method, (string) ($linked_login['user_auth_method'] ?? '')) !== 0) {   // IT-RT15: a form without the sign-in field (portal switched off) posts nothing = no change, not a "held" change (IT-RT17: tested by PRESENCE, not by an empty value)
                $portal_held[] = 'the sign-in method change';
                $auth_method = sanitizeInput((string) ($linked_login['user_auth_method'] ?? ''));
            }
        } elseif ($login_editable) {
            $login_before = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_email FROM users WHERE user_id = $contact_user_id"));
            // IT-RT16: a form saved with the portal switched off posts no sign-in method: that is "no change", not "blank the login's method" (it ended its API tokens)
            // IT-RT17: only when the field was NOT posted. The "No Access" option of the Department Portal select posts auth_method='' and means exactly that: the sign-in is revoked (and
            // the employee API tokens end below, as a changed method does); the round-16 rule treated every empty value as "no change" and made No Access silently do nothing.
            // IT-RT18: ... but the select only offers local / azure, so a login on another method (oidc, odoo) is posted as '' by a form that merely shows "No Access" for it: '' revokes only
            // a local / azure login; for any other stored method it is "no change" (the form now also renders that method as the selected option)
            if (!$auth_method_posted || ((string) $auth_method === '' && !in_array(strtolower((string) ($linked_login['user_auth_method'] ?? '')), ['', 'local', 'azure'], true))) {
                $auth_method = sanitizeInput((string) ($linked_login['user_auth_method'] ?? ''));
            }
            mysqli_query($mysqli, "UPDATE users SET user_name = '$name', user_email = '$email', user_auth_method = '$auth_method' WHERE user_id = $contact_user_id AND user_type = 2");
            $login_email_changed = strcasecmp((string) ($login_before['user_email'] ?? ''), trim((string) ($_POST['email'] ?? ''))) !== 0;
            $login_method_changed = strtolower((string) ($linked_login['user_auth_method'] ?? '')) !== strtolower((string) $auth_method);
            if ($login_email_changed || $login_method_changed) {
                logAction("Contact", "Modify", "$session_name changed the portal login (#" . intval($contact_user_id) . ") of contact $name: " . implode(' and ', array_filter([$login_email_changed ? 'e-mail' : '', $login_method_changed ? 'sign-in method' : ''])), $client_id, $contact_id);   // IT-RT14
            }
            if ($login_method_changed) {
                portalApiRevokeTokens($mysqli, (int) $contact_user_id);   // IT-DS-109: a changed sign-in method ends employee API tokens
                if ((string) $auth_method === '') {
                    // IT-RT18: "No Access" also ends the login's live portal sessions (a signed-in session kept answering approvals; compare a password change)
                    require_once __DIR__ . '/../../includes/security_sessions.php';
                    secSessionsOnPasswordChange($mysqli, (int) $contact_user_id, null);
                    userRevokeBearerCredentials($mysqli, (int) $contact_user_id);   // IT-RT18: and every other credential of the revoked login (remember-me, passkeys, MCP grants)
                }
            }

            // Set password
            if (!empty($_POST['contact_password'])) {
                $password_hash = secPasswordHash(trim($_POST['contact_password']));
                mysqli_query($mysqli, "UPDATE users SET user_password = '$password_hash', user_password_reset_token = NULL, user_password_reset_token_expire = NULL WHERE user_id = $contact_user_id AND user_type = 2");
                require_once __DIR__ . '/../../includes/security_sessions.php';
                secSessionsOnPasswordChange($mysqli, (int) $contact_user_id, null);   // an agent-set portal password ends that login's sessions (IT-DS-17)
                userRevokeBearerCredentials($mysqli, (int) $contact_user_id);   // IT-DS-109
                logAction("Contact", "Modify", "$session_name set the portal password of contact $name (login #" . intval($contact_user_id) . ")", $client_id, $contact_id);   // IT-RT13: explicit, so it never reads like the customer's own change
            }
        } else {
            // IT-RT15: reported in the ONE final flash (the immediate flash used to be overwritten by "Contact updated"), and below level 3 the contact e-mail of such a contact
            // is held too (it used to change freely: the login is not editable here, but the e-mail is where its approval mail and reset link go)
            // IT-RT16: said only when a login field was actually posted with a change (a phone-only save of such a contact used to end in this warning every time)
            $login_field_posted = !empty($_POST['contact_password']) || strcasecmp($email_posted_raw, trim($existing_contact_email)) !== 0
                || ($auth_method_posted && strcasecmp((string) $auth_method, (string) ($linked_login['user_auth_method'] ?? '')) !== 0);
            $portal_login_note = $login_field_posted ? "The portal login linked to this contact was not changed: it has an agent role, so only an administrator can edit it." : '';
            if (!$portal_level3 && strcasecmp(trim((string) ($_POST['email'] ?? '')), trim($existing_contact_email)) !== 0) {
                $portal_held[] = 'the e-mail change (this contact has a portal login)';
                $email = sanitizeInput($existing_contact_email);
            }
            $send_email = 0;
        }
    // Create New User
    } elseif ($contact_user_id == 0 && $name && $email && $auth_method && !$portal_level3) {
        $portal_held[] = 'the new portal login';   // IT-RT14
    } elseif ($contact_user_id == 0 && $name && $email && $auth_method) {

        // Set password
        if (!empty($_POST['contact_password'])) {
            $password_hash = secPasswordHash(trim($_POST['contact_password']));
        } else {
            // Set a random password
            $password_hash = secPasswordHash(randomString());
        }

        mysqli_query($mysqli, "INSERT INTO users SET user_name = '$name', user_email = '$email', user_password = '$password_hash', user_auth_method = '$auth_method', user_type = 2");

        $contact_user_id = mysqli_insert_id($mysqli);
        logAction("Contact", "Modify", "$session_name created the portal login (#" . intval($contact_user_id) . ") of contact $name", $client_id, $contact_id);   // IT-RT14

    }

    // Employee lifecycle events (employee.hired / employee.terminated): compare before and after. Off unless Employee workflows auto-start is on.
    $lifecycle_before = \ITFlow\Workflow\LifecycleEvents::snapshot($mysqli, intval($contact_id));

    mysqli_query($mysqli,"UPDATE contacts SET contact_name = '$name', contact_title = '$title', contact_phone_country_code = '$phone_country_code', contact_phone = '$phone', contact_extension = '$extension', contact_mobile_country_code = '$mobile_country_code', contact_mobile = '$mobile', contact_email = '$email', contact_pin = '$pin', contact_notes = '$notes', contact_important = $contact_important, contact_billing = $contact_billing, contact_technical = $contact_technical, contact_department = '$department', contact_location_id = $location_id, contact_user_id = $contact_user_id WHERE contact_id = $contact_id");
    approvalContactVetStamp($mysqli, intval($contact_id), intval($session_user_id), $email);   // IT-RT20: level 3 / admin: vet the saved address; below level 3: a changed address un-vets by itself (hash mismatch)

    // Master-plan Phase 2 employee fields (supplementary update, same
    // reasoning as the department fields in agent/post/client.php - keeps
    // the core query above untouched). Manager can't be set to self.
    $manager_id_sql = ($manager_id > 0 && $manager_id != $contact_id) ? $manager_id : 'NULL';
    $start_date_sql = $start_date !== '' ? "'$start_date'" : 'NULL';
    $vacation_start_sql = $vacation_start !== '' ? "'$vacation_start'" : 'NULL';
    $vacation_end_sql = $vacation_end !== '' ? "'$vacation_end'" : 'NULL';
    $work_arrangement_sql = $work_arrangement !== '' ? "'$work_arrangement'" : 'NULL';
    mysqli_query($mysqli, "UPDATE contacts SET
        contact_employee_id = '$employee_id',
        contact_manager_id = $manager_id_sql,
        contact_employee_type = '$employee_type',
        contact_employment_status = '$employment_status',
        contact_work_arrangement = $work_arrangement_sql,
        contact_start_date = $start_date_sql,
        contact_vacation_start = $vacation_start_sql,
        contact_vacation_end = $vacation_end_sql
        WHERE contact_id = $contact_id");

    \ITFlow\Workflow\LifecycleEvents::afterChange($mysqli, intval($contact_id), $lifecycle_before);

    // Training (Phase 2, S20): a hire-date (or other employment) change can open or close assignments.
    if (($config_module_enable_training ?? 0) == 1 && class_exists(\ITFlow\Training\Assign\AssignmentService::class)) {
        try { (new \ITFlow\Training\Assign\AssignmentService(\ITFlow\Training\Core\Access::ctx($mysqli)))->reconcile([intval($contact_id)], 'contact_edit'); }
        catch (\Throwable $e) { error_log('Training: reconcile after contact edit failed: ' . $e->getMessage()); }
    }

    // Upload Photo
    if (isset($_FILES['file']['tmp_name'])) {
        if ($new_file_name = checkFileUpload($_FILES['file'], array('jpg', 'jpeg', 'gif', 'png', 'webp'))) {

            // Set directory in which the uploaded file will be moved
            $file_tmp_path = $_FILES['file']['tmp_name'];
            $upload_file_dir = "../uploads/clients/$client_id/";
            $dest_path = $upload_file_dir . $new_file_name;

            move_uploaded_file($file_tmp_path, $dest_path);

            //Delete old file
            if (isUploadReferenceName($existing_file_name)) { unlink("../uploads/clients/$client_id/$existing_file_name"); }

            mysqli_query($mysqli,"UPDATE contacts SET contact_photo = '$new_file_name' WHERE contact_id = $contact_id");

        }
    }

    // Tags
    // Delete existing tags
    mysqli_query($mysqli, "DELETE FROM contact_tags WHERE contact_id = $contact_id");

    // Add new tags
    if (isset($_POST['tags'])) {
        foreach($_POST['tags'] as $tag) {
            $tag = intval($tag);
            mysqli_query($mysqli, "INSERT INTO contact_tags SET contact_id = $contact_id, tag_id = $tag");
        }
    }

    // Update Primary contact in clients if primary contact is checked
    if ($contact_primary == 1) {
        mysqli_query($mysqli,"UPDATE contacts SET contact_primary = 0 WHERE contact_client_id = $client_id");
        mysqli_query($mysqli,"UPDATE contacts SET contact_primary = 1, contact_important = 1 WHERE contact_id = $contact_id");
    }

    // Send contact a welcome e-mail, if specified
    if ($send_email && $auth_method && ($config_smtp_host || $config_smtp_provider) && $contact_user_id) {

        // Sanitize Config vars from get_settings.php
        $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
        $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
        $config_mail_from_email = sanitizeInput($config_mail_from_email);
        $config_mail_from_name = sanitizeInput($config_mail_from_name);
        $config_base_url = sanitizeInput($config_base_url);

        // Get Company Phone Number
        $sql = mysqli_query($mysqli,"SELECT company_name, company_phone FROM companies WHERE company_id = 1");
        $row = mysqli_fetch_assoc($sql);
        $company_name = sanitizeInput($row['company_name']);
        $company_phone = sanitizeInput(formatPhoneNumber($row['company_phone']));

        // Authentication info (azure, reset password, or tech-provided temporary password)

        if ($auth_method == 'azure') {
            $password_info = "Login with your Microsoft (Azure AD) account.";
        } elseif (empty($_POST['contact_password'])) {
            $password_info = "Request a password reset at https://$config_base_url/client/login_reset.php";
        } else {
            $password_info = mysqli_real_escape_string($mysqli, $_POST['contact_password'] . " -- Please change on first login");
        }

        $subject = "Your new $company_name portal account";
        $body = "Hello $name,<br><br>$company_name has created a support portal account for you. <br><br>Username: $email<br>Password: $password_info<br><br>Login URL: https://$config_base_url/client/<br><br>--<br>$company_name - Support<br>$config_ticket_from_email<br>$company_phone";

        // Queue Mail
        $data = [
            [
                'from' => $config_mail_from_email,
                'from_name' => $config_mail_from_name,
                'recipient' => $email,
                'recipient_name' => $name,
                'subject' => $subject,
                'body' => $body,
            ]
        ];
        addToMailQueue($data);
        // Get Email ID for reference
        $email_id = mysqli_insert_id($mysqli);

    }

    logAction("Contact", "Edit", "$session_name edited contact $name", $client_id, $contact_id);
    if ($portal_held) {
        logAction("Contact", "Modify", "$session_name (below level 3) tried to change " . implode(' and ', $portal_held) . " of contact $name: ignored", $client_id, $contact_id);
    }
    if ($gate_held) {
        logAction("Contact", "Modify", "$session_name (below level 3) tried to change " . implode(' and ', $gate_held) . " of contact $name: ignored (level 3 changes who signs off for the customer)", $client_id, $contact_id);   // IT-RT15
    }

    customAction('contact_update', $contact_id);

    if ($portal_held || $gate_held) {
        flash_alert("Contact <strong>$name</strong> updated, but " . implode(' and ', array_merge($portal_held, $gate_held)) . " was ignored (" . ($portal_held ? "only a level-3 user can create or change a contact's portal login" : '') . ($portal_held && $gate_held ? '; ' : '') . ($gate_held ? "only a level-3 user changes a contact's e-mail address or its primary / technical / billing role (they decide who signs off for the customer)" : '') . ")." . (!empty($portal_login_note) ? " $portal_login_note" : ''), 'warning');
    } else {
        flash_alert("Contact <strong>$name</strong> updated" . (!empty($portal_login_note) ? ". $portal_login_note" : ''), !empty($portal_login_note) ? 'warning' : 'success');
    }

    redirect();

}

if (isset($_POST['add_contact_note'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_id = intval($_POST['contact_id']);
    $type = sanitizeInput($_POST['type']);
    $note = sanitizeInput($_POST['note']);

    // Get Contact details for logging and alerting
    $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id FROM contacts WHERE contact_id = $contact_id");
    $row = mysqli_fetch_assoc($sql);
    $contact_name = sanitizeInput($row['contact_name']);
    $client_id = intval($row['contact_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli, "INSERT INTO contact_notes SET contact_note_type = '$type', contact_note = '$note', contact_note_created_by = $session_user_id, contact_note_contact_id = $contact_id");

    $contact_note_id = mysqli_insert_id($mysqli);

    //Logging
    logAction("Contact", "Edit", "$session_name created a $type note for contact $contact_name", $client_id, $contact_id);

    $_SESSION['alert_message'] = "Note <strong>$type</strong> created for <strong>$contact_name</strong>";

    redirect();

}

if (isset($_GET['archive_contact_note'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_note_id = intval($_GET['archive_contact_note']);

    // Get Contact Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT contact_note_type, contact_id, contact_name, contact_client_id FROM contact_notes LEFT JOIN contacts ON contact_id = contact_note_contact_id WHERE contact_note_id = $contact_note_id");
    $row = mysqli_fetch_assoc($sql);
    $contact_note_type = sanitizeInput($row['contact_note_type']);
    $contact_name = sanitizeInput($row['contact_name']);
    $client_id = intval($row['contact_client_id']);
    $contact_id = intval($row['contact_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE contact_notes SET contact_note_archived_at = NOW() WHERE contact_note_id = $contact_note_id");

    logAction("Contact", "Edit", "$session_name archived note $contact_note_type for $contact_name", $client_id, $contact_id);

    flash_alert("Note <strong>$contact_note_type</strong> archived", 'error');

    redirect();

}

if (isset($_GET['restore_contact_note'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_note_id = intval($_GET['restore_contact_note']);

    // Get Contact Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT contact_note_type, contact_id, contact_name, contact_client_id FROM contact_notes LEFT JOIN contacts ON contact_id = contact_note_contact_id WHERE contact_note_id = $contact_note_id");
    $row = mysqli_fetch_assoc($sql);
    $contact_note_type = sanitizeInput($row['contact_note_type']);
    $contact_name = sanitizeInput($row['contact_name']);
    $client_id = intval($row['contact_client_id']);
    $contact_id = intval($row['contact_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE contact_notes SET contact_note_archived_at = NULL WHERE contact_note_id = $contact_note_id");

    logAction("Contact", "Edit", "$session_name restored note $contact_note_type for $contact_name", $client_id, $contact_id);

    flash_alert("Note <strong>$contact_note_type</strong> restored");

    redirect();

}

if (isset($_GET['delete_contact_note'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 3);

    $contact_note_id = intval($_GET['delete_contact_note']);

    // Get Contact Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT contact_note_type, contact_id, contact_name, contact_client_id FROM contact_notes LEFT JOIN contacts ON contact_id = contact_note_contact_id WHERE contact_note_id = $contact_note_id");
    $row = mysqli_fetch_assoc($sql);
    $contact_note_type = sanitizeInput($row['contact_note_type']);
    $contact_name = sanitizeInput($row['contact_name']);
    $client_id = intval($row['contact_client_id']);
    $contact_id = intval($row['contact_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"DELETE FROM contact_notes WHERE contact_note_id = $contact_note_id");

    logAction("Contact", "Edit", "$session_name deleted $contact_note_type note for $contact_name", $client_id, $contact_id);

    flash_alert("Note <strong>$contact_note_type</strong> deleted.", 'error');

    redirect();

}

if (isset($_POST['bulk_assign_contact_location'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $location_id = intval($_POST['bulk_location_id']);

    // Get Location name for logging and Notification
    $sql = mysqli_query($mysqli,"SELECT location_name FROM locations WHERE location_id = $location_id");
    $row = mysqli_fetch_assoc($sql);
    $location_name = sanitizeInput($row['location_name']);
    $client_id = 0;

    // Assign Location to Selected Contacts
    if (isset($_POST['contact_ids'])) {

        // Get Selected Contacts Count
        $contact_count = count($_POST['contact_ids']);

        foreach($_POST['contact_ids'] as $contact_id) {
            $contact_id = intval($contact_id);

            // Get Contact Details for Logging
            $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id FROM contacts WHERE contact_id = $contact_id");
            $row = mysqli_fetch_assoc($sql);
            $contact_name = sanitizeInput($row['contact_name']);
            $client_id = intval($row['contact_client_id']);

            enforceClientAccess();

            // The location must belong to the contact's department (own or shared site)
            $sql = mysqli_query($mysqli,"SELECT location_id FROM locations WHERE location_id = $location_id AND (location_client_id = $client_id OR EXISTS (SELECT 1 FROM department_sites ds WHERE ds.location_id = locations.location_id AND ds.client_id = $client_id))");
            if (mysqli_num_rows($sql) == 0) {
                $contact_count--;
                continue;
            }

            mysqli_query($mysqli,"UPDATE contacts SET contact_location_id = $location_id WHERE contact_id = $contact_id AND contact_client_id = $client_id");

            logAction("Contact", "Edit", "$session_name assigned $contact_name to location $location_name", $client_id, $contact_id);

        } // End Assign Location Loop

        logAction("Contact", "Bulk Edit", "$session_name assigned $contact_count contacts to location $location_name", $client_id);

        flash_alert("<b>$contact_count</b> contacts assigned to location <b>$location_name</b>");
    }

    redirect();

}

if (isset($_POST['bulk_edit_contact_phone'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $phone = preg_replace("/[^0-9]/", '', $_POST['bulk_phone']);

    // Assign Location to Selected Contacts
    if (isset($_POST['contact_ids'])) {

        // Get Selected Contacts Count
        $contact_count = count($_POST['contact_ids']);

        foreach($_POST['contact_ids'] as $contact_id) {
            $contact_id = intval($contact_id);

            // Get Contact Details for Logging
            $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id FROM contacts WHERE contact_id = $contact_id");
            $row = mysqli_fetch_assoc($sql);
            $contact_name = sanitizeInput($row['contact_name']);
            $client_id = intval($row['contact_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE contacts SET contact_phone = '$phone' WHERE contact_id = $contact_id");

            logAction("Contact", "Edit", "$session_name set Phone Number to $phone for $contact_name", $client_id, $contact_id);

        } // End Assign Location Loop

        logAction("Contact", "Bulk Edit", "$session_name set the Phone Number $phone for $contact_count contacts", $client_id);

        flash_alert("Phone Number set to <b>" . formatPhoneNumber($phone) . "</b> on $contact_count</b> contacts");
    }

    redirect();

}

if (isset($_POST['bulk_edit_contact_department'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $department = sanitizeInput($_POST['bulk_department']);

    // Assign Location to Selected Contacts
    if (isset($_POST['contact_ids'])) {

        // Get Selected Contacts Count
        $contact_count = count($_POST['contact_ids']);

        foreach($_POST['contact_ids'] as $contact_id) {
            $contact_id = intval($contact_id);

            // Get Contact Details for Logging
            $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id FROM contacts WHERE contact_id = $contact_id");
            $row = mysqli_fetch_assoc($sql);
            $contact_name = sanitizeInput($row['contact_name']);
            $client_id = intval($row['contact_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE contacts SET contact_department = '$department' WHERE contact_id = $contact_id");

            logAction("Contact", "Edit", "$session_name set Department to $department for $contact_name", $client_id, $contact_id);

        } // End Assign Location Loop

        logAction("Contact", "Bulk Edit", "$session_name set the department $department for $contact_count contacts", $client_id);

        flash_alert("You set the Department to <strong>$department</strong> for <strong>$contact_count</strong> contacts");
    }

    redirect();

}

if (isset($_POST['bulk_edit_contact_role'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_important = intval($_POST['bulk_contact_important']);
    $contact_billing = intval($_POST['bulk_contact_billing']);
    $contact_technical = intval($_POST['bulk_contact_technical']);

    // Assign Location to Selected Contacts
    if (isset($_POST['contact_ids'])) {

        // Get Selected Contacts Count
        $contact_count = count($_POST['contact_ids']);

        foreach($_POST['contact_ids'] as $contact_id) {
            $contact_id = intval($contact_id);

            // Get Contact Details for Logging
            $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id, contact_user_id FROM contacts WHERE contact_id = $contact_id");
            $row = mysqli_fetch_assoc($sql);
            $contact_name = sanitizeInput($row['contact_name']);
            $client_id = intval($row['contact_client_id']);

            enforceClientAccess();

            // IT-RT15: the roles of a contact that has a portal login are level 3 (see edit_contact)
            if (intval($row['contact_user_id'] ?? 0) > 0 && lookupUserPermission('module_client') < 3) {
                $login_skipped = ($login_skipped ?? 0) + 1;   // IT-RT16: two reasons, two counters
                logAction("Contact", "Modify", "$session_name (below level 3) tried to change the contact role of $contact_name, who has a portal login: ignored", $client_id, $contact_id);
                continue;
            }
            // IT-RT15: THE sign-off rule (approvalGateLockedFor): the billing / technical roles decide who is mailed and can answer a pending client sign-off: below level 3 they are
            // not changed while the contact's department has one (the other contacts of the selection are still updated); every skipped contact is audited
            if (approvalContactEditsLocked()) {   // IT-RT17: ALWAYS below level 3, not only while an approval is pending
                $gate_skipped = ($gate_skipped ?? 0) + 1;
                logAction("Contact", "Modify", "$session_name (below level 3) tried to change the contact role of $contact_name: ignored (level 3 sets who signs off for the customer)", $client_id, $contact_id);
                continue;
            }

            mysqli_query($mysqli,"UPDATE contacts SET contact_important = $contact_important, contact_billing = $contact_billing, contact_technical = $contact_technical WHERE contact_id = $contact_id");

            logAction("Contact", "Edit", "$session_name updated the contact role for $contact_name", $client_id, $contact_id);

            customAction('contact_update', $contact_id);

        } // End Assign Location Loop

        $role_updated = $contact_count - ($gate_skipped ?? 0) - ($login_skipped ?? 0);   // IT-RT16: the audit row counts the contacts actually changed
        logAction("Contact", "Bulk Edit", "$session_name edited the contact role for $role_updated of $contact_count contacts", $client_id);

        flash_alert("You updated contact roles for <b>" . ($contact_count - ($gate_skipped ?? 0) - ($login_skipped ?? 0)) . "</b> contacts"
            . (!empty($login_skipped) ? ". " . intval($login_skipped) . " contact(s) have a portal login: only a level-3 user changes their roles" : '')
            . (!empty($gate_skipped) ? ". " . intval($gate_skipped) . " contact(s) were not changed: the billing / technical roles decide who signs off for the customer, only a level-3 user changes them" : '')
            , (!empty($gate_skipped) || !empty($login_skipped)) ? 'warning' : 'success');
    }

    redirect();

}

if (isset($_POST['bulk_assign_contact_tags'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    // Assign Location to Selected Contacts
    if (isset($_POST['contact_ids'])) {

        // Get Selected Contacts Count
        $count = count($_POST['contact_ids']);

        foreach($_POST['contact_ids'] as $contact_id) {
            $contact_id = intval($contact_id);

            // Get Contact Details for Logging
            $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id FROM contacts WHERE contact_id = $contact_id");
            $row = mysqli_fetch_assoc($sql);
            $contact_name = sanitizeInput($row['contact_name']);
            $client_id = intval($row['contact_client_id']);

            enforceClientAccess();

            if($_POST['bulk_remove_tags']) {
                // Delete tags if chosed to do so
                mysqli_query($mysqli, "DELETE FROM contact_tags WHERE contact_id = $contact_id");
            }

            // Add new tags
            if (isset($_POST['bulk_tags'])) {
                foreach($_POST['bulk_tags'] as $tag) {
                    $tag = intval($tag);

                    $sql = mysqli_query($mysqli,"SELECT * FROM contact_tags WHERE contact_id = $contact_id AND tag_id = $tag");
                    if (mysqli_num_rows($sql) == 0) {
                        mysqli_query($mysqli, "INSERT INTO contact_tags SET contact_id = $contact_id, tag_id = $tag");
                    }
                }
            }

            logAction("Contact", "Edit", "$session_name added tags to $contact_name", $client_id, $contact_id);

        } // End Assign Location Loop

        logAction("Contact", "Bulk Edit", "$session_name added tags for $contact_count contacts", $client_id);

        flash_alert("You assigned tags for <strong>$count</strong> contacts");
    }

    redirect();

}

if (isset($_POST['send_bulk_mail_now'])) {

    validateCSRFToken($_POST['csrf_token']);

    // Sending mail is a write action: a view-only role must not be able to send from the company's mail server.
    enforceUserPermission('module_client', 2);

    if (isset($_POST['contact_ids'])) {

        $count = count($_POST['contact_ids']);

        // From is the configured company identity; the posted mail_from / mail_from_name are not trusted.
        $bulk_sender = resolveBulkMailSender($_POST['mail_from'] ?? '');
        $mail_from = sanitizeInput($bulk_sender['email']);
        $mail_from_name = sanitizeInput($bulk_sender['name']);
        $subject = sanitizeInput($_POST['subject']);
        $body = mysqli_escape_string($mysqli, $_POST['body']);
        $queued_at = sanitizeInput($_POST['queued_at']);

        // Add Emails
        foreach($_POST['contact_ids'] as $contact_id) {
            $contact_id = intval($contact_id);

            $sql = mysqli_query($mysqli,"SELECT * FROM contacts WHERE contact_id = $contact_id");
            $row = mysqli_fetch_assoc($sql);
            $contact_name = sanitizeInput($row['contact_name']);
            $contact_email = sanitizeInput($row['contact_email']);
            $client_id = intval($row['contact_client_id']);

            enforceClientAccess();

            // Queue Mail
            $data[] = [
                'from' => $mail_from,
                'from_name' => $mail_from_name,
                'recipient' => $contact_email,
                'recipient_name' => $contact_name,
                'subject' => $subject,
                'body' => $body,
                'queued_at' => $queued_at
            ];
        }
        addToMailQueue($data);

        logAction("Bulk Mail", "Send", "$session_name sent $count messages via bulk mail");

        flash_alert("<strong>$count</strong> messages queued");

    }

    redirect();

}

if (isset($_POST['bulk_archive_contacts'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    if (isset($_POST['contact_ids'])) {

        $count = 0; // Default 0

        // Cycle through array and archive each contact
        foreach ($_POST['contact_ids'] as $contact_id) {

            $contact_id = intval($contact_id);

            // Get Contact Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id, contact_primary, contact_user_id FROM contacts WHERE contact_id = $contact_id");
            $row = mysqli_fetch_assoc($sql);
            $contact_name = sanitizeInput($row['contact_name']);
            $contact_primary = intval($row['contact_primary']);
            $client_id = intval($row['contact_client_id']);
            $contact_user_id = intval($row['contact_user_id']);

            enforceClientAccess();

            // IT-RT15: THE sign-off rule (approvalGateLockedFor): archiving clears the approver roles and ends the portal login: not below level 3 while the department has a pending client sign-off
            if (approvalGateLockedFor($mysqli, ['client' => $client_id], 'module_client') && approvalContactInvolved($mysqli, $contact_id)) {   // IT-RT17: only a contact that has to do with a sign-off is held
                $gate_skipped = ($gate_skipped ?? 0) + 1;
                logAction("Contact", "Modify", "$session_name (below level 3) tried to archive $contact_name while a client sign-off approval is pending in this department: refused", $client_id, $contact_id);
                continue;
            }

            if($contact_primary == 0) {
                // Archive Contact User (IT-RT17: only for a contact that is really archived: the primary contact is skipped below, and used to lose its login anyway)
                $contact_user_id = contactPlainPortalLogin($mysqli, $contact_user_id);   // IT-DS-93: plain portal logins only
                if ($contact_user_id > 0) {
                    userRevokeBearerCredentials($mysqli, $contact_user_id);   // IT-DS-17/109: portal API tokens and grants end with the login
                    mysqli_query($mysqli,"UPDATE users SET user_archived_at = NOW() WHERE user_id = $contact_user_id");
                }
                mysqli_query($mysqli,"UPDATE contacts SET contact_important = 0, contact_billing = 0, contact_technical = 0, contact_archived_at = NOW() WHERE contact_id = $contact_id");

                // Individual Contact logging
                logAction("Contact", "Archive", "$session_name archived $contact_name", $client_id, $contact_id);

                $count++;
            }

        }

        logAction("Contact", "Bulk Archive", "$session_name archived $count contacts", $client_id);

        flash_alert("Archived $count contact(s)" . (!empty($gate_skipped) ? ". " . intval($gate_skipped) . " contact(s) were not archived: a client sign-off approval is pending in their department, only a level-3 user archives contacts then." : ''), 'error');

    }

    redirect();
}

if (isset($_POST['bulk_restore_contacts'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    if (isset($_POST['contact_ids'])) {

        // Get Selected Contacts Count
        $count = count($_POST['contact_ids']);

        // Cycle through array and unarchive each contact
        foreach ($_POST['contact_ids'] as $contact_id) {

            $contact_id = intval($contact_id);

            // Get Contact Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id, contact_user_id FROM contacts WHERE contact_id = $contact_id");
            $row = mysqli_fetch_assoc($sql);
            $contact_name = sanitizeInput($row['contact_name']);
            $client_id = intval($row['contact_client_id']);
            $contact_user_id = intval($row['contact_user_id']);

            enforceClientAccess();

            // IT-RT16: see restore_contact: held while the department has a pending client approval (level-3 action then)
            if (approvalGateLockedFor($mysqli, ['client' => $client_id], 'module_client') || (approvalContactEditsLocked() && approvalContactFlagged($mysqli, $contact_id))) {   // IT-RT17: also a flagged / login contact when nothing is pending
                logAction("Contact", "Modify", "$session_name tried to restore contact $contact_name while a client sign-off approval is pending, without the level-3 permission (refused)", $client_id, $contact_id);
                $count--;
                $restore_held = ($restore_held ?? 0) + 1;
                continue;
            }

            // unArchive Contact User
            $contact_user_id = contactPlainPortalLogin($mysqli, $contact_user_id);   // IT-DS-93: plain portal logins only
            if ($contact_user_id > 0) {
                mysqli_query($mysqli,"UPDATE users SET user_archived_at = NULL WHERE user_id = $contact_user_id");
            }

            mysqli_query($mysqli,"UPDATE contacts SET contact_archived_at = NULL WHERE contact_id = $contact_id");

            logAction("Contact", "Restore", "$session_name restored $contact_name", $client_id, $contact_id);

        }

        logAction("Contact", "Bulk Restore", "$session_name restored $count contacts", $client_id);

        flash_alert("Restored <strong>$count</strong> contact(s)" . (!empty($restore_held) ? ". " . intval($restore_held) . " were not restored: a client sign-off approval is pending, so a level-3 user has to restore them." : ''), !empty($restore_held) ? 'warning' : 'success');

    }

    redirect();
}

if (isset($_POST['bulk_delete_contacts'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 3);

    if (isset($_POST['contact_ids'])) {

        // Get Selected Contacts Count
        $count = count($_POST['contact_ids']);
        $training_skipped = 0;   // Training (Phase 2, S14): people with training records are never hard-deleted

        // Cycle through array and delete each record
        foreach ($_POST['contact_ids'] as $contact_id) {

            $contact_id = intval($contact_id);

            // Get Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id, contact_user_id FROM contacts WHERE contact_id = $contact_id");
            $row = mysqli_fetch_assoc($sql);
            $contact_name = sanitizeInput($row['contact_name']);
            $client_id = intval($row['contact_client_id']);
            $contact_user_id = intval($row['contact_user_id']);

            enforceClientAccess();

            if (class_exists(\ITFlow\Training\Records\RecordGuard::class) && \ITFlow\Training\Records\RecordGuard::contactHasRecords($mysqli, $contact_id)) {
                $training_skipped++;
                continue;
            }

            // Delete Contact User
            $contact_user_id = contactPlainPortalLogin($mysqli, $contact_user_id);   // IT-DS-93: plain portal logins only
            if ($contact_user_id > 0) {
                userRevokeBearerCredentials($mysqli, $contact_user_id);   // IT-DS-17/109: portal API tokens and grants end with the login
                mysqli_query($mysqli,"DELETE FROM users WHERE user_id = $contact_user_id");
            }

            mysqli_query($mysqli, "DELETE FROM contacts WHERE contact_id = $contact_id AND contact_client_id = $client_id");
            try { mysqli_query($mysqli, "DELETE FROM task_approval_recipients WHERE recipient_contact_id = $contact_id"); } catch (\Throwable $e) { /* DB 2.6.239 not applied yet */ }   // IT-RT17: no recipient row (e-mail, link key) outlives its contact

            logAction("Contact", "Delete", "$session_name deleted $contact_name", $client_id);

        }

        $count -= $training_skipped;

        logAction("Contact", "Bulk Delete", "$session_name deleted $count contacts", $client_id);

        if ($training_skipped > 0) {
            flash_alert("You deleted <strong>$count</strong> contact(s). <strong>$training_skipped</strong> were skipped because they have training records; archive them instead.", 'warning');
        } else {
            flash_alert("You deleted <strong>$count</strong> contact(s)");
        }

    }

    redirect();

}

if (isset($_GET['anonymize_contact'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 3);

    $contact_id = intval($_GET['anonymize_contact']);

    // Get contact & client info
    $sql = mysqli_query($mysqli,"SELECT contact_name, contact_email, contact_phone, contact_client_id, contact_user_id FROM contacts WHERE contact_id = $contact_id");
    $row = mysqli_fetch_assoc($sql);

    $contact_name = sanitizeInput($row['contact_name']);
    $contact_first_name = explode(" ", $contact_name)[0];
    $contact_email = sanitizeInput($row['contact_email']);
    $contact_phone = sanitizeInput($row['contact_phone']);
    // IT-RT12: log rows (logAction stores an apostrophe name as typed), tickets and replies hold the RAW text, and older log rows the escaped one: redact BOTH forms (the
    // escaped needle alone left "O'Brien" and o'brien@x.test in every row written since logAction stopped double-escaping). Empty needles would blank every character.
    $raw_name = (string) $row['contact_name'];
    $info_to_redact = array_values(array_filter(array_unique([$raw_name, explode(" ", $raw_name)[0], (string) $row['contact_email'], (string) $row['contact_phone'], $contact_name, $contact_first_name, $contact_email, $contact_phone]), fn($n) => trim((string) $n) !== ''));
    usort($info_to_redact, fn($a, $b) => strlen($b) <=> strlen($a));   // the longest needle first: the first name must not eat the front of the full name or of the e-mail address
    // IT-RT13: a short needle (a first name, a desk extension or a phone number such as "4412" or "0") inside a department-wide log row or another person's ticket rewrote unrelated
    // text ("IT-14412" -> "IT-1*****"). Full name and e-mail stay plain substring matches; the first name matches whole words only; a phone matches only as a whole number of
    // at least 7 digits (not inside a longer digit run).
    $first_raw = explode(" ", $raw_name)[0];
    $phone_needles = array_values(array_filter([(string) $row['contact_phone'], $contact_phone], fn($n) => strlen(preg_replace('/\D+/', '', (string) $n)) >= 7));
    $plain_needles = array_values(array_filter(array_unique([$raw_name, $contact_name, (string) $row['contact_email'], $contact_email]), fn($n) => trim((string) $n) !== ''));
    usort($plain_needles, fn($a, $b) => strlen($b) <=> strlen($a));
    // IT-RT14: (1) a ONE-word full name matches whole words only, like the first name (the plain substring turned the name "Ed" into "*****it***** creat*****"); a multi-word name and the
    // e-mail address stay plain substring matches. (2) the first name / one-word name is applied only to text ABOUT this contact ($about_contact: his tickets and replies, and the
    // log rows of his own Contact entity), never to the department-wide log rows of other people ("Al Agent edited ..." was rewritten when "Al Smith" was anonymised).
    // (3) a phone number matches however it was formatted (555-123-4567 as well as 5551234567). (4) preg_replace() returns null on invalid UTF-8 and the text used to stay
    // UNREDACTED: the text is scrubbed to valid UTF-8 first.
    $plain_multi = array_values(array_filter($plain_needles, fn($n) => str_contains(trim((string) $n), ' ') || str_contains((string) $n, '@')));
    $plain_oneword = array_values(array_filter($plain_needles, fn($n) => !in_array($n, $plain_multi, true)));
    $word_re = fn(string $w): string => '/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/iu';
    $phone_res = [];
    foreach (array_unique($phone_needles) as $ph) {
        $digits = preg_replace('/\D+/', '', (string) $ph);
        if (strlen($digits) >= 7) {
            $phone_res[] = '/(?<!\d)' . implode('[\s().\-]{0,3}', str_split($digits)) . '(?!\d)/';
        }
    }
    $redactText = function (string $text, bool $about_contact = true) use ($plain_multi, $plain_oneword, $first_raw, $contact_first_name, $phone_res, $word_re): string {
        $text = mb_scrub($text, 'UTF-8');
        $text = str_ireplace($plain_multi, "*****", $text);
        $words = $about_contact ? array_merge($plain_oneword, [$first_raw, $contact_first_name]) : [];
        foreach (array_unique(array_filter($words, fn($n) => trim((string) $n) !== '')) as $w) {
            $text = preg_replace($word_re((string) $w), '*****', $text) ?? $text;
        }
        foreach ($phone_res as $re) {
            $text = preg_replace($re, '*****', $text) ?? $text;
        }
        return $text;
    };

    $client_id = intval($row['contact_client_id']);
    $contact_user_id = intval($row['contact_user_id']);

    enforceClientAccess();

    // Redact name with asterisks
    mysqli_query($mysqli,"UPDATE contacts SET contact_name = '*****' WHERE contact_id = $contact_id");

    // Remove all other contact information
    // Doing redactions field by field to ensure that an error updating one field doesn't break the entire query
    mysqli_query($mysqli,"UPDATE contacts SET contact_title = '' WHERE contact_id = $contact_id");
    mysqli_query($mysqli,"UPDATE contacts SET contact_department = '' WHERE contact_id = $contact_id");
    mysqli_query($mysqli,"UPDATE contacts SET contact_email = '' WHERE contact_id = $contact_id");
    try {   // IT-RT17: the approval's recipient rows kept this person's e-mail address (and a live link key) after anonymisation
        mysqli_query($mysqli, "UPDATE task_approval_recipients SET recipient_email = '', recipient_key = NULL WHERE recipient_contact_id = $contact_id");
    } catch (\Throwable $e) { /* DB 2.6.239 not applied yet */ }
    mysqli_query($mysqli,"UPDATE contacts SET contact_phone = '' WHERE contact_id = $contact_id");
    mysqli_query($mysqli,"UPDATE contacts SET contact_extension = '' WHERE contact_id = $contact_id");
    mysqli_query($mysqli,"UPDATE contacts SET contact_mobile = '' WHERE contact_id = $contact_id");
    mysqli_query($mysqli,"UPDATE contacts SET contact_photo = '' WHERE contact_id = $contact_id");
    mysqli_query($mysqli,"UPDATE contacts SET contact_pin = '' WHERE contact_id = $contact_id");
    mysqli_query($mysqli,"UPDATE contacts SET contact_notes = '' WHERE contact_id = $contact_id");
    mysqli_query($mysqli,"UPDATE contacts SET contact_location_id = '0' WHERE contact_id = $contact_id");

    // Remove Billing, Technical, Important Roles
    mysqli_query($mysqli,"UPDATE contacts SET contact_important = 0, contact_billing = 0, contact_technical = 0 WHERE contact_id = $contact_id");

    // Archive Contact User
    $contact_user_id = contactPlainPortalLogin($mysqli, $contact_user_id);   // IT-DS-93: plain portal logins only
    if ($contact_user_id > 0) {
        userRevokeBearerCredentials($mysqli, $contact_user_id);   // IT-DS-17/109: portal API tokens and grants end with the login
        $unix_timestamp = time();

        mysqli_query($mysqli,"UPDATE users SET user_name = 'Archived - $unix_timestamp', user_email = 'Archived - $unix_timestamp', user_archived_at = NOW() WHERE user_id = $contact_user_id");
    }


    // Redact audit logs
    // IT-RT16: a log row is ABOUT this contact when it is a Contact row of his entity OR a Ticket row of a ticket he raised (the one-word name / first name rule used to skip those)
    $own_ticket_ids = [];
    $ot_res = mysqli_query($mysqli, "SELECT ticket_id FROM tickets WHERE ticket_contact_id = $contact_id");
    while ($ot_res && ($ot_row = mysqli_fetch_row($ot_res))) { $own_ticket_ids[(int) $ot_row[0]] = true; }
    $log_sql = mysqli_query($mysqli, "SELECT * FROM logs WHERE log_client_id =  $client_id");
    while ($log = mysqli_fetch_assoc($log_sql)) {
        $log_id = intval($log['log_id']);
        $description = $log['log_description'];
        $about_log = ($log['log_type'] === 'Contact' && intval($log['log_entity_id'] ?? 0) === $contact_id)
            || ($log['log_type'] === 'Ticket' && isset($own_ticket_ids[intval($log['log_entity_id'] ?? 0)]));
        $description = $redactText($description, $about_log);   // IT-RT14: other people's rows get the full name / e-mail / phone only
        $description = sanitizeInput($description);

        mysqli_query($mysqli,"UPDATE logs SET log_description = '$description' WHERE log_id = $log_id AND log_client_id = $client_id");
    }


    // IT-RT15: the Ticket History card (ticket_history rows: "Contact changed ... Pat to Sam", watcher e-mails) was never redacted. Rows of this contact's own tickets get the
    // first-name / one-word-name rule too; rows of other tickets of the department only the full name / e-mail / phone, like the log rows.
    $th_sql = mysqli_query($mysqli, "SELECT ticket_history_id, ticket_history_description, ticket_contact_id FROM ticket_history JOIN tickets ON ticket_id = ticket_history_ticket_id WHERE ticket_client_id = $client_id OR ticket_contact_id = $contact_id");   // IT-RT16: also the history of his tickets that sit in another department now
    while ($th_sql && ($th = mysqli_fetch_assoc($th_sql))) {
        $th_new = mb_strcut($redactText((string) $th['ticket_history_description'], intval($th['ticket_contact_id']) === $contact_id), 0, 255, 'UTF-8');
        if ($th_new !== (string) $th['ticket_history_description']) {
            mysqli_query($mysqli, "UPDATE ticket_history SET ticket_history_description = '" . mysqli_real_escape_string($mysqli, $th_new) . "' WHERE ticket_history_id = " . intval($th['ticket_history_id']));
        }
    }

    // Get all tickets this contact raised
    $contact_tickets_sql = mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_client_id = $client_id AND ticket_contact_id =  $contact_id");
    while ($ticket = mysqli_fetch_assoc($contact_tickets_sql)) {

        $ticket_id = intval($ticket['ticket_id']);

        // Redact contact name or email in the subject of all tickets they raised
        $subject = $ticket['ticket_subject'];
        $subject = $redactText($subject);
        $subject = sanitizeInput($subject);
        mysqli_query($mysqli,"UPDATE tickets SET ticket_subject = '$subject' WHERE ticket_id = $ticket_id");

        // Redact contact name or email in the description of all tickets they raised
        $details = $ticket['ticket_details'];

        $details = $redactText($details);
        $details = sanitizeInput($details);
        mysqli_query($mysqli,"UPDATE tickets SET ticket_details = '$details' WHERE ticket_id = $ticket_id");

        // Redact contact name or email in the replies of all tickets they raised
        $ticket_replies_sql = mysqli_query($mysqli, "SELECT * FROM ticket_replies WHERE ticket_reply_ticket_id = $ticket_id");

        while($ticket_reply = mysqli_fetch_assoc($ticket_replies_sql)) {
            $ticket_reply_id = intval($ticket_reply['ticket_reply_id']);
            $ticket_reply_details = $ticket_reply['ticket_reply'];
            $ticket_reply_details = $redactText($ticket_reply_details);
            $ticket_reply_details = sanitizeInput($ticket_reply_details);

            mysqli_query($mysqli,"UPDATE ticket_replies SET ticket_reply = '$ticket_reply_details'
                WHERE ticket_reply_id = $ticket_reply_id"
            );
        }

    }

    // Archive contact
    mysqli_query($mysqli,"UPDATE contacts SET contact_archived_at = NOW() WHERE contact_id = $contact_id");

    logAction("Contact", "Archive", "$session_name archived and anonymized contact", $client_id, $contact_id);

    flash_alert("Contact $contact_name anonymized & archived", 'error');

    redirect();

}

// Move a person to another department. Uses the same lifecycle detection as a contact edit and the people import, so an
// employee.transferred event is recorded (when Employee workflows auto-start is on).
if (isset($_POST['move_contact_department'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_id = intval($_POST['contact_id'] ?? 0);
    $new_client_id = intval($_POST['new_client_id'] ?? 0);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_name, contact_email, contact_client_id, contact_primary, contact_technical, contact_billing, contact_location_id, contact_user_id FROM contacts WHERE contact_id = $contact_id"));
    if (!$row) {
        flash_alert("That person no longer exists.", 'error');
        redirect();
    }
    $contact_name = sanitizeInput($row['contact_name']);
    $moved_email = strtolower(trim((string) $row['contact_email']));
    $was_technical = intval($row['contact_technical']) === 1;
    $was_billing = intval($row['contact_billing']) === 1;
    $was_primary = intval($row['contact_primary']) === 1;
    $old_client_id = intval($row['contact_client_id']);
    $location_id = intval($row['contact_location_id']);

    // Both the department they leave and the one they join must be within this user's department access
    enforceClientAccess($old_client_id);
    enforceClientAccess($new_client_id);

    $new = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_name FROM clients WHERE client_id = $new_client_id AND client_archived_at IS NULL"));
    if (!$new_client_id || $new_client_id === $old_client_id || !$new) {
        flash_alert("Choose a different, active department to move <strong>$contact_name</strong> to.", 'error');
        redirect();
    }
    // IT-RT15: THE sign-off rule (approvalGateLockedFor): below level 3 a contact does not move out of, or into, a department that has a pending client sign-off (a portal login moved
    // into another department used to be flagged there and answer that department's approval)
    if (approvalGateLockedFor($mysqli, ['client' => $old_client_id], 'module_client') || approvalGateLockedFor($mysqli, ['client' => $new_client_id], 'module_client')) {
        approvalGateDeny("move contact $contact_name to another department", $old_client_id, $contact_id, 'Contact');
    }
    // IT-RT17: moving a FLAGGED (primary / technical / billing) or portal-login contact between departments re-addresses who signs off for BOTH departments, so it is a level-3 action
    // ALWAYS (the lower of module_client and module_support), not only while an approval is pending. Level 2 still moves an ordinary contact.
    if (approvalContactEditsLocked() && ($was_technical || $was_billing || $was_primary || intval($row['contact_user_id']) > 0)) {
        logAction("Contact", "Modify", "$session_name (below level 3) tried to move the primary / technical / billing or portal-login contact $contact_name to another department (refused)", $old_client_id, $contact_id);
        flash_alert("Moving a primary / technical / billing contact or a contact with a portal login to another department needs a level-3 user (it changes who signs off for the customer).", 'error');
        redirect();
    }
    $new_client_name = sanitizeInput($new['client_name']);
    $old_client_name = sanitizeInput(getFieldById('clients', $old_client_id, 'client_name'));

    // Keep the location only if the new department can use it (its own site or a shared one)
    if ($location_id) {
        $loc_ok = mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM locations WHERE location_id = $location_id AND location_archived_at IS NULL AND (location_client_id = $new_client_id OR EXISTS (SELECT 1 FROM department_sites ds WHERE ds.location_id = locations.location_id AND ds.client_id = $new_client_id))"));
        if (!$loc_ok) {
            $location_id = 0;
        }
    }

    $lifecycle_before = \ITFlow\Workflow\LifecycleEvents::snapshot($mysqli, $contact_id);

    // IT-RT14: the technical / billing flags do not follow the person: they decided who gets the OLD department's technical / billing approval mails, and carried over they would
    // have made the person an approver of the NEW department's technical / billing approvals without anybody choosing it (as contact_primary has always been cleared)
    mysqli_query($mysqli, "UPDATE contacts SET contact_client_id = $new_client_id, contact_primary = 0, contact_technical = 0, contact_billing = 0, contact_location_id = $location_id WHERE contact_id = $contact_id");
    if (approvalContactVetColumns($mysqli)) {
        mysqli_query($mysqli, "UPDATE contacts SET contact_vetted_by = NULL, contact_vetted_hash = NULL, contact_vetted_at = NULL WHERE contact_id = $contact_id");   // IT-RT20: a vet belongs to the department it was given in; a level-3 save in the new one vets again
    }

    // IT-RT13: the person has left the department, so the tickets they raised there no longer belong to a contact of that department (IR18): their guest link and 'any' approval
    // link (both e-mailed to them) stop working, and an open ticket loses the reference to the moved contact. Closed tickets keep the contact for the record.
    $rekeyed_total = 0;
    $old_tickets = mysqli_query($mysqli, "SELECT ticket_id, ticket_closed_at FROM tickets WHERE ticket_client_id = $old_client_id AND ticket_contact_id = $contact_id");
    $old_ticket_ids = [];
    while ($old_tickets && ($ot = mysqli_fetch_assoc($old_tickets))) {
        $ot_id = intval($ot['ticket_id']);
        $old_ticket_ids[] = $ot_id;
        ticketRotateGuestKey($mysqli, $ot_id);
        $rekeyed_total += intval(ticketRotateClientApprovalKeys($mysqli, $ot_id, true));
        if (empty($ot['ticket_closed_at'])) {
            mysqli_query($mysqli, "UPDATE tickets SET ticket_contact_id = 0 WHERE ticket_id = $ot_id AND ticket_contact_id = $contact_id");
        }
    }

    // IT-RT14: unlinked open tickets are counted (and named in the audit row): an 'any' approval on a ticket with no contact cannot be asked again until a contact is set
    $unlinked_tickets = [];
    $unl = mysqli_query($mysqli, "SELECT ticket_id FROM tickets WHERE ticket_client_id = $old_client_id AND ticket_contact_id = 0 AND ticket_closed_at IS NULL AND ticket_id IN (" . ($old_ticket_ids ? implode(',', $old_ticket_ids) : '0') . ")");
    while ($unl && ($u = mysqli_fetch_row($unl))) { $unlinked_tickets[] = intval($u[0]); }

    // IT-RT14: a person who was a technical / billing / primary contact of the old department holds the e-mailed technical / billing approval links of EVERY ticket and project task
    // of that department: they get new keys (nothing is re-sent; the remaining flagged contacts are asked again by an agent), and the person stops following the department's
    // tickets as a watcher
    $role_types = array_merge($was_technical || $was_primary ? ['technical', 'any'] : [], $was_billing || $was_primary ? ['billing'] : []);   // IT-RT16: a primary / technical contact also saw (and held the key of) the department's 'any' approvals in the portal
    $role_rekeyed = 0;
    if ($role_types) {
        $types_sql = "'" . implode("','", $role_types) . "'";
        $rr = mysqli_query($mysqli, "SELECT approval_id FROM task_approvals JOIN tasks ON task_id = approval_task_id
            LEFT JOIN tickets ON ticket_id = task_ticket_id LEFT JOIN projects ON project_id = task_project_id AND (task_ticket_id IS NULL OR task_ticket_id = 0)
            WHERE approval_scope = 'client' AND approval_type IN ($types_sql) AND (ticket_client_id = $old_client_id OR project_client_id = $old_client_id)");
        $rr_ids = [];
        while ($rr && ($x = mysqli_fetch_row($rr))) { $rr_ids[] = intval($x[0]); }
        foreach ($rr_ids as $rid) {
            approvalRotateKey($mysqli, $rid, $contact_id);   // IT-RT16/17: retires the shared key and the MOVED person's own e-mailed link only (the other recipients keep theirs; an unbound approval has just the shared key)
        }
        $role_rekeyed = count($rr_ids);
    }
    $watch_dropped = 0;
    if ($moved_email !== '') {
        $wq = mysqli_query($mysqli, "SELECT watcher_id, watcher_ticket_id FROM ticket_watchers JOIN tickets ON ticket_id = watcher_ticket_id WHERE ticket_client_id = $old_client_id AND LOWER(watcher_email) = '" . mysqli_real_escape_string($mysqli, $moved_email) . "'");
        $w_rows = [];
        while ($wq && ($w = mysqli_fetch_row($wq))) { $w_rows[] = [intval($w[0]), intval($w[1])]; }
        foreach ($w_rows as [$wid, $wtid]) {
            mysqli_query($mysqli, "DELETE FROM ticket_watchers WHERE watcher_id = $wid");
            ticketRotateGuestKey($mysqli, $wtid);   // the watcher's e-mailed guest link stops working
            $watch_dropped++;
        }
    }

    $unassigned = '';
    if (!empty($_POST['unassign_items'])) {
        mysqli_query($mysqli, "UPDATE assets SET asset_contact_id = 0 WHERE asset_contact_id = $contact_id AND asset_client_id = $old_client_id");
        $assets_n = mysqli_affected_rows($mysqli);
        mysqli_query($mysqli, "DELETE software_contacts FROM software_contacts JOIN software ON software.software_id = software_contacts.software_id WHERE software_contacts.contact_id = $contact_id AND software.software_client_id = $old_client_id");
        $licenses_n = mysqli_affected_rows($mysqli);
        $unassigned = "; unassigned $assets_n device(s) and $licenses_n licence seat(s)";
    }

    \ITFlow\Workflow\LifecycleEvents::afterChange($mysqli, $contact_id, $lifecycle_before);

    $move_extra = ($rekeyed_total > 0 ? "$rekeyed_total pending client approval(s) of their tickets were re-keyed" : '')
        . ($role_rekeyed > 0 ? ($rekeyed_total > 0 ? '; ' : '') . "$role_rekeyed technical/billing approval link(s) of the old department were re-keyed" : '')
        . ($unlinked_tickets ? ((($rekeyed_total + $role_rekeyed) > 0) ? '; ' : '') . count($unlinked_tickets) . " open ticket(s) lost this contact (#" . implode(', #', array_slice($unlinked_tickets, 0, 20)) . (count($unlinked_tickets) > 20 ? ', ...' : '') . ")" : '')
        . ($watch_dropped > 0 ? ((($rekeyed_total + $role_rekeyed) > 0 || $unlinked_tickets) ? '; ' : '') . "removed as watcher of $watch_dropped ticket(s)" : '');
    logAction("Contact", "Move", "$session_name moved contact $contact_name from department $old_client_name to $new_client_name$unassigned" . ($move_extra !== '' ? "; $move_extra" : ''), $new_client_id, $contact_id);

    flash_alert("<strong>$contact_name</strong> moved to <strong>$new_client_name</strong>" . ($move_extra !== '' ? ". " . htmlspecialchars($move_extra, ENT_QUOTES, 'UTF-8') . " (nothing was re-sent; the e-mailed links stopped working). Set a new contact on those open tickets before a level-3 user asks for an approval again." : ''));

    redirect();

}

if (isset($_GET['archive_contact'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_id = intval($_GET['archive_contact']);

    // Get Contact Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id, contact_user_id FROM contacts WHERE contact_id = $contact_id");
    $row = mysqli_fetch_assoc($sql);
    $contact_name = sanitizeInput($row['contact_name']);
    $client_id = intval($row['contact_client_id']);
    $contact_user_id = intval($row['contact_user_id']);

    enforceClientAccess();

    // IT-RT15: THE sign-off rule (approvalGateLockedFor): archiving clears the approver roles and ends the portal login
    // IT-RT17: only a contact that has something to do with a sign-off (flagged, a portal login, a recorded recipient, the contact of a ticket that has one) is held: archiving a plain
    // leaver cannot change who may sign off
    if (approvalGateLockedFor($mysqli, ['client' => $client_id], 'module_client') && approvalContactInvolved($mysqli, $contact_id)) {
        approvalGateDeny("archive contact $contact_name", $client_id, $contact_id, 'Contact');
    }

    // Archive Contact User
    $contact_user_id = contactPlainPortalLogin($mysqli, $contact_user_id);   // IT-DS-93: plain portal logins only
    if ($contact_user_id > 0) {
        userRevokeBearerCredentials($mysqli, $contact_user_id);   // IT-DS-17/109: portal API tokens and grants end with the login
        mysqli_query($mysqli,"UPDATE users SET user_archived_at = NOW() WHERE user_id = $contact_user_id");
    }

    mysqli_query($mysqli,"UPDATE contacts SET contact_important = 0, contact_billing = 0, contact_technical = 0, contact_archived_at = NOW() WHERE contact_id = $contact_id");

    logAction("Contact", "Archive", "$session_name archived contact $contact_name", $client_id, $contact_id);

    flash_alert("Contact <strong>$contact_name</strong> has been archived", 'error');

    redirect();

}

if (isset($_GET['restore_contact'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_id = intval($_GET['restore_contact']);

    // Get Contact Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id, contact_user_id FROM contacts WHERE contact_id = $contact_id");
    $row = mysqli_fetch_assoc($sql);
    $contact_name = sanitizeInput($row['contact_name']);
    $client_id = intval($row['contact_client_id']);
    $contact_user_id = intval($row['contact_user_id']);

    enforceClientAccess();

    // IT-RT16: restoring brings back an archived contact's primary role and its portal login (archive keeps contact_primary): while the department has a pending client approval
    // that is the same re-addressing as editing the e-mail or role, so it is a level-3 action then (approvalGateLockedFor)
    // IT-RT17: and ALWAYS (nothing pending needed) for a contact that is flagged or has a portal login: archive keeps the primary flag, and restoring brings the role and the login back
    $restore_pending = approvalGateLockedFor($mysqli, ['client' => $client_id], 'module_client');
    if ($restore_pending || (approvalContactEditsLocked() && approvalContactFlagged($mysqli, $contact_id))) {
        approvalGateDeny("restore contact $contact_name", $client_id, $contact_id, 'Contact', !$restore_pending);   // IT-RT18: the message says "pending" only when something is
    }

    // unArchive Contact User
    $contact_user_id = contactPlainPortalLogin($mysqli, $contact_user_id);   // IT-DS-93: plain portal logins only
    if ($contact_user_id > 0) {
        mysqli_query($mysqli,"UPDATE users SET user_archived_at = NULL WHERE user_id = $contact_user_id");
    }

    mysqli_query($mysqli,"UPDATE contacts SET contact_archived_at = NULL WHERE contact_id = $contact_id");

    logAction("Contact", "Restore", "$session_name restored contact $contact_name", $client_id, $contact_id);

    flash_alert("Contact <strong>$contact_name</strong> Restored");

    redirect();

}

if (isset($_GET['delete_contact'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 3);

    $contact_id = intval($_GET['delete_contact']);

    // Get Contact Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id, contact_user_id FROM contacts WHERE contact_id = $contact_id");
    $row = mysqli_fetch_assoc($sql);
    $contact_name = sanitizeInput($row['contact_name']);
    $client_id = intval($row['contact_client_id']);
    $contact_user_id = intval($row['contact_user_id']);

    enforceClientAccess();
    if (class_exists(\ITFlow\Training\Records\RecordGuard::class) && \ITFlow\Training\Records\RecordGuard::contactHasRecords($mysqli, $contact_id)) { flash_alert('This person has training records. Archive the contact instead of deleting it.', 'error'); redirect(); }

    // Delete User
    $contact_user_id = contactPlainPortalLogin($mysqli, $contact_user_id);   // IT-DS-93: plain portal logins only
    if ($contact_user_id > 0) {
        userRevokeBearerCredentials($mysqli, $contact_user_id);   // IT-DS-17/109: portal API tokens and grants end with the login
        mysqli_query($mysqli,"DELETE FROM users WHERE user_id = $contact_user_id");
    }

    mysqli_query($mysqli,"DELETE FROM contacts WHERE contact_id = $contact_id");
    try { mysqli_query($mysqli, "DELETE FROM task_approval_recipients WHERE recipient_contact_id = $contact_id"); } catch (\Throwable $e) { /* DB 2.6.239 not applied yet */ }   // IT-RT17: no recipient row (e-mail, link key) outlives its contact

    logAction("Contact", "Delete", "$session_name deleted contact $contact_name", $client_id);

    flash_alert("Contact <strong>$contact_name</strong> has been deleted.", 'error');

    redirect();

}

if (isset($_POST['link_contact_to_asset'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $asset_id = intval($_POST['asset_id']);
    $contact_id = intval($_POST['contact_id']);

    // Get Asset Name and Client ID for logging
    $sql_asset = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql_asset);
    $asset_name = sanitizeInput($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    // IR19: the contact must be in the same department as the record it is linked to (checked before its name is looked up or echoed)
    if (referencesOutsideClient($mysqli, $client_id, ['contact' => ['contacts', 'contact_id', 'contact_client_id', [$contact_id], false]]) !== null) {
        flash_alert("That contact does not belong to this department", 'error');
        redirect();
    }

    // Get Contact Name for logging
    $contact_name = sanitizeInput(getFieldById('contacts', $contact_id, 'contact_name'));

    mysqli_query($mysqli,"UPDATE assets SET asset_contact_id = $contact_id WHERE asset_id = $asset_id");

    logAction("Asset", "Link", "$session_name linked asset $asset_name to contact $contact_name", $client_id, $asset_id);

    flash_alert("Contact <strong>$contact_name</strong> linked with asset <strong>$asset_name</strong>");

    redirect();

}

if (isset($_GET['unlink_asset_from_contact'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_id = intval($_GET['contact_id']);
    $asset_id = intval($_GET['asset_id']);

    // Get asset Name and Client ID for logging
    $sql_asset = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql_asset);
    $asset_name = sanitizeInput($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    // Get Contact Name for logging
    $contact_name = sanitizeInput(getFieldById('contacts', $contact_id, 'contact_name'));

    mysqli_query($mysqli,"UPDATE assets SET asset_contact_id = 0 WHERE asset_id = $asset_id");

    logAction("Asset", "Unlink", "$session_name unlinked contact $contact_name from asset $asset_name", $client_id, $asset_id);

    flash_alert("Asset <strong>$asset_name</strong> unlinked from Contact <strong>$contact_name</strong>", 'error');

    redirect();

}

if (isset($_POST['link_software_to_contact'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $software_id = intval($_POST['software_id']);
    $contact_id = intval($_POST['contact_id']);

    // Get software Name and Client ID for logging
    $sql_software = mysqli_query($mysqli,"SELECT software_name, software_client_id FROM software WHERE software_id = $software_id");
    $row = mysqli_fetch_assoc($sql_software);
    $software_name = sanitizeInput($row['software_name']);
    $client_id = intval($row['software_client_id']);

    enforceClientAccess();

    // IR19: the contact must be in the same department as the record it is linked to (checked before its name is looked up or echoed)
    if (referencesOutsideClient($mysqli, $client_id, ['contact' => ['contacts', 'contact_id', 'contact_client_id', [$contact_id], false]]) !== null) {
        flash_alert("That contact does not belong to this department", 'error');
        redirect();
    }

    // Get Contact Name for logging
    $contact_name = sanitizeInput(getFieldById('contacts', $contact_id, 'contact_name'));

    mysqli_query($mysqli,"INSERT INTO software_contacts SET contact_id = $contact_id, software_id = $software_id");

    logAction("Software", "Link", "$session_name added software license $software_name to contact $contact_name", $client_id, $software_id);

    flash_alert("Software <strong>$software_name</strong> licensed for contact <strong>$contact_name</strong>");

    redirect();

}

if (isset($_GET['unlink_software_from_contact'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_id = intval($_GET['contact_id']);
    $software_id = intval($_GET['software_id']);

    // Get software Name and Client ID for logging
    $sql_software = mysqli_query($mysqli,"SELECT software_name, software_client_id FROM software WHERE software_id = $software_id");
    $row = mysqli_fetch_assoc($sql_software);
    $software_name = sanitizeInput($row['software_name']);
    $client_id = intval($row['software_client_id']);

    enforceClientAccess();

    // Get Contact Name for logging
    $contact_name = sanitizeInput(getFieldById('contacts', $contact_id, 'contact_name'));

    mysqli_query($mysqli,"DELETE FROM software_contacts WHERE contact_id = $contact_id AND software_id = $software_id");

    logAction("software", "Unlink", "$session_name removed software license $software_name from contact $contact_name", $client_id, $software_id);

    flash_alert("Removed Software License <strong>$software_name</strong> for Contact <strong>$contact_name</strong>", 'error');

    redirect();

}

if (isset($_POST['link_contact_to_credential'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $credential_id = intval($_POST['credential_id']);
    $contact_id = intval($_POST['contact_id']);

    // Get credential Name and Client ID for logging
    $sql_credential = mysqli_query($mysqli,"SELECT credential_name, credential_client_id FROM credentials WHERE credential_id = $credential_id");
    $row = mysqli_fetch_assoc($sql_credential);
    $credential_name = sanitizeInput($row['credential_name']);
    $client_id = intval($row['credential_client_id']);

    enforceClientAccess();

    // IR19: the contact must be in the same department as the record it is linked to (checked before its name is looked up or echoed)
    if (referencesOutsideClient($mysqli, $client_id, ['contact' => ['contacts', 'contact_id', 'contact_client_id', [$contact_id], false]]) !== null) {
        flash_alert("That contact does not belong to this department", 'error');
        redirect();
    }

    // Get Contact Name for logging
    $contact_name = sanitizeInput(getFieldById('contacts', $contact_id, 'contact_name'));

    mysqli_query($mysqli,"UPDATE credentials SET credential_contact_id = $contact_id WHERE credential_id = $credential_id");

    logAction("Asset", "Link", "$session_name linked credential $credential_name to contact $contact_name", $client_id, $credential_id);

    flash_alert("Contact <strong>$contact_name</strong> linked with credential <strong>$credential_name</strong>");

    redirect();

}

if (isset($_GET['unlink_credential_from_contact'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_id = intval($_GET['contact_id']);
    $credential_id = intval($_GET['credential_id']);

    // Get credential Name and Client ID for logging
    $sql_credential = mysqli_query($mysqli,"SELECT credential_name, credential_client_id FROM credentials WHERE credential_id = $credential_id");
    $row = mysqli_fetch_assoc($sql_credential);
    $credential_name = sanitizeInput($row['credential_name']);
    $client_id = intval($row['credential_client_id']);

    enforceClientAccess();

    // Get Contact Name for logging
    $contact_name = sanitizeInput(getFieldById('contacts', $contact_id, 'contact_name'));

    mysqli_query($mysqli,"UPDATE credentials SET credential_contact_id = 0 WHERE credential_id = $credential_id");

    logAction("Credential", "Unlink", "$session_name unlinked contact $contact_name from credential $credential_name", $client_id, $credential_id);

    flash_alert("Credential <strong>$credential_name</strong> unlinked from Contact <strong>$contact_name</strong>", 'error');

    redirect();

}

if (isset($_POST['link_service_to_contact'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $service_id = intval($_POST['service_id']);
    $contact_id = intval($_POST['contact_id']);

    // Get service Name and Client ID for logging
    $sql_service = mysqli_query($mysqli,"SELECT service_name, service_client_id FROM services WHERE service_id = $service_id");
    $row = mysqli_fetch_assoc($sql_service);
    $service_name = sanitizeInput($row['service_name']);
    $client_id = intval($row['service_client_id']);

    enforceClientAccess();

    // IR19: the contact must be in the same department as the record it is linked to (checked before its name is looked up or echoed)
    if (referencesOutsideClient($mysqli, $client_id, ['contact' => ['contacts', 'contact_id', 'contact_client_id', [$contact_id], false]]) !== null) {
        flash_alert("That contact does not belong to this department", 'error');
        redirect();
    }

    // Get Contact Name for logging
    $contact_name = sanitizeInput(getFieldById('contacts', $contact_id, 'contact_name'));

    mysqli_query($mysqli,"INSERT INTO service_contacts SET contact_id = $contact_id, service_id = $service_id");

    logAction("Service", "Link", "$session_name linked contact $contact_name to service $service_name", $client_id, $service_id);

    flash_alert("service <strong>$service_name</strong> linked with contact <strong>$contact_name</strong>");

    redirect();

}

if (isset($_GET['unlink_service_from_contact'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_id = intval($_GET['contact_id']);
    $service_id = intval($_GET['service_id']);

    // Get service Name and Client ID for logging
    $sql_service = mysqli_query($mysqli,"SELECT service_name, service_client_id FROM services WHERE service_id = $service_id");
    $row = mysqli_fetch_assoc($sql_service);
    $service_name = sanitizeInput($row['service_name']);
    $client_id = intval($row['service_client_id']);

    enforceClientAccess();

    // Get Contact Name for logging
    $contact_name = sanitizeInput(getFieldById('contacts', $contact_id, 'contact_name'));

    mysqli_query($mysqli,"DELETE FROM service_contacts WHERE contact_id = $contact_id AND service_id = $service_id");

    logAction("service", "Unlink", "$session_name unlinked contact $contact_name from service $service_name", $client_id, $service_id);

    flash_alert("Contact <strong>$contact_name</strong> unlinked from service <strong>$service_name</strong>", 'error');

    redirect();

}

if (isset($_POST['link_contact_to_file'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $file_id = intval($_POST['file_id']);
    $contact_id = intval($_POST['contact_id']);

    // Get file Name and Client ID for logging
    $sql_file = mysqli_query($mysqli,"SELECT file_name, file_client_id FROM files WHERE file_id = $file_id");
    $row = mysqli_fetch_assoc($sql_file);
    $file_name = sanitizeInput($row['file_name']);
    $client_id = intval($row['file_client_id']);

    enforceClientAccess();

    // IR19: the contact must be in the same department as the record it is linked to (checked before its name is looked up or echoed)
    if (referencesOutsideClient($mysqli, $client_id, ['contact' => ['contacts', 'contact_id', 'contact_client_id', [$contact_id], false]]) !== null) {
        flash_alert("That contact does not belong to this department", 'error');
        redirect();
    }

    // Get Contact Name for logging
    $contact_name = sanitizeInput(getFieldById('contacts', $contact_id, 'contact_name'));

    // Contact add query
    mysqli_query($mysqli,"INSERT INTO contact_files SET contact_id = $contact_id, file_id = $file_id");

    logAction("File", "Link", "$session_name linked contact $contact_name to file $file_name", $client_id, $file_id);

    flash_alert("Contact <strong>$contact_name</strong> linked with File <strong>$file_name</strong>");

    redirect();

}

if (isset($_GET['unlink_contact_from_file'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 2);

    $contact_id = intval($_GET['contact_id']);
    $file_id = intval($_GET['file_id']);

    // Get file Name and Client ID for logging
    $sql_file = mysqli_query($mysqli,"SELECT file_name, file_client_id FROM files WHERE file_id = $file_id");
    $row = mysqli_fetch_assoc($sql_file);
    $file_name = sanitizeInput($row['file_name']);
    $client_id = intval($row['file_client_id']);

    enforceClientAccess();

    // Get Contact Name for logging
    $contact_name = sanitizeInput(getFieldById('contacts', $contact_id, 'contact_name'));

    mysqli_query($mysqli,"DELETE FROM contact_files WHERE contact_id = $contact_id AND file_id = $file_id");

    logAction("File", "Unlink", "$session_name unlinked contact $contact_name from file $file_name", $client_id, $file_id);

    flash_alert("Contact <strong>$contact_name</strong> unlinked from file <strong>$file_name</strong>", 'error');

    redirect();

}

if (isset($_POST['export_contacts_csv'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client');

    if ($_POST['client_id']) {
        $client_id = intval($_POST['client_id']);
        enforceClientAccess($client_id);   // before the name goes into the file name
        $client_query = "AND contact_client_id = $client_id";
        $client_name = getFieldById('clients', $client_id, 'client_name');
        $file_name_prepend = "$client_name-";
    } else {
        $client_query = '';
        $client_id = 0; //Logging;
        $file_name_prepend = "$session_company_name-";
    }

    //Contacts
    $sql = mysqli_query($mysqli,"SELECT * FROM contacts LEFT JOIN locations ON location_id = contact_location_id LEFT JOIN clients ON client_id = contact_client_id WHERE contact_archived_at IS NULL AND client_archived_at IS NULL $client_query $access_permission_query ORDER BY contact_name ASC");
    $num_rows = mysqli_num_rows($sql);

    if ($num_rows > 0) {
        $delimiter = ",";
        $enclosure = '"';
        $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
        $filename = sanitize_filename($file_name_prepend . "Contacts-" . date('Y-m-d_H-i-s') . ".csv");

        //create a file pointer
        $f = fopen('php://memory', 'w');

        //set column headers
        $fields = array('Name', 'Title', 'Department', 'Email', 'Phone', 'Ext', 'Mobile', 'Location');
        fputcsv($f, $fields, $delimiter, $enclosure, $escape);

        //output each row of the data, format line as csv and write to file pointer
        while($row = $sql->fetch_assoc()) {
            $lineData = array($row['contact_name'], $row['contact_title'], $row['contact_department'], $row['contact_email'], formatPhoneNumber($row['contact_phone']), $row['contact_extension'], formatPhoneNumber($row['contact_mobile']), $row['location_name']);
            \ITFlow\Reports\ReportExport::putRow($f, $lineData);   // formula guard + empty escape (IT-DS-twin-R21)
        }

        //move back to beginning of file
        fseek($f, 0);

        //set headers to download file rather than displayed
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '";');

        //output all remaining data on a file pointer
        fpassthru($f);

    }

    logAction("Contact", "Export", "$session_name exported $num_rows contact(s) to a CSV file", $client_id);

    exit;

}

if (isset($_POST["import_contacts_csv"])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $client_id = intval($_POST['client_id']);

    enforceClientAccess();

    $error = false;

    if (!empty($_FILES["file"]["tmp_name"])) {
        $file_name = $_FILES["file"]["tmp_name"];
    } else {
        flash_alert("Please select a file to upload.", 'error');
        redirect();
    }

    //Check file is CSV
    $file_extension = strtolower(end(explode('.',$_FILES['file']['name'])));
    $allowed_file_extensions = array('csv');
    if (in_array($file_extension,$allowed_file_extensions) === false) {
        $error = true;
        flash_alert("Bad file extension", 'error');
    }

    //Check file isn't empty
    elseif ($_FILES["file"]["size"] < 1) {
        $error = true;
        flash_alert("Bad file size (empty?)", 'error');
    }

    //(Else)Check column count
    $f = fopen($file_name, "r");
    $f_columns = fgetcsv($f, 1000, ",", '"', '');
    if (!$error & count($f_columns) != 8) {
        $error = true;
        flash_alert("Bad column count.", 'error');
    }

    //Else, parse the file
    if (!$error) {
        $file = fopen($file_name, "r");
        fgetcsv($file, 1000, ",", '"', ''); // Skip first line
        $row_count = 0;
        $duplicate_count = 0;
        $email_held = 0;
        $import_locked = approvalContactEditsLocked();   // IT-RT19: below level 3 an imported contact carries NO e-mail address (who is mailed a sign-off is a level-3 decision, as in add_contact)
        while(($column = fgetcsv($file, 1000, ",", '"', '')) !== false) {
            $duplicate_detect = 0;
            $name = $title = $department = $email = $phone = $ext = $mobile = '';
            $location_id = 0;
            if (isset($column[0])) {
                $name = sanitizeInput($column[0]);
                if (mysqli_num_rows(mysqli_query($mysqli,"SELECT * FROM contacts WHERE contact_name = '$name' AND contact_client_id = $client_id")) > 0) {
                    $duplicate_detect = 1;
                }
            }
            if (isset($column[1])) {
                $title = sanitizeInput($column[1]);
            }
            if (isset($column[2])) {
                $department = sanitizeInput($column[2]);
            }
            if (isset($column[3])) {
                $email = sanitizeInput($column[3]);
            }
            if (isset($column[4])) {
                $phone = preg_replace("/[^0-9]/", '',$column[4]);
            }
            if (isset($column[5])) {
                $ext = preg_replace("/[^0-9]/", '',$column[5]);
            }
            if (isset($column[6])) {
                $mobile = preg_replace("/[^0-9]/", '',$column[6]);
            }
            if (isset($column[7])) {
                $location = sanitizeInput($column[7]);
                $sql_location = mysqli_query($mysqli,"SELECT * FROM locations WHERE location_name = '$location' AND location_client_id = $client_id");
                $row = mysqli_fetch_assoc($sql_location);
                $location_id = intval($row['location_id'] ?? 0);
            }
            // Potentially import the rest in the future?


            // Check if duplicate was detected
            if ($duplicate_detect == 0) {
                //Add
                if ($import_locked && $email !== '') { $email = ''; $email_held++; }
                mysqli_query($mysqli,"INSERT INTO contacts SET contact_name = '$name', contact_title = '$title', contact_department = '$department', contact_email = '$email', contact_phone = '$phone', contact_extension = '$ext', contact_mobile = '$mobile', contact_location_id = $location_id, contact_client_id = $client_id");
                $imported_contact_id = mysqli_insert_id($mysqli);
                if (!$import_locked && $email !== '') { approvalContactVetStamp($mysqli, intval($imported_contact_id), intval($session_user_id), $email); }   // IT-RT20: a level-3 import with an address vets it
                logAction("Contact", "Create", "$session_name imported contact $name via CSV file", $client_id, $imported_contact_id);   // IT-RT19: one audit row per imported contact (the recipient review and the ask's vetting read it)
                $row_count = $row_count + 1;
            }else{
                $duplicate_count = $duplicate_count + 1;
            }
        }
        fclose($file);

        logAction("Contact", "Import", "$session_name imported $row_count contact(s) via CSV file", $client_id);
        if ($email_held > 0) {
            logAction("Contact", "Modify", "$session_name (below level 3) imported $email_held contact(s) with an e-mail address: the addresses were ignored (a level-3 user sets who is mailed a sign-off)", $client_id);
        }

        flash_alert("$row_count Contact(s) added, $duplicate_count duplicate(s) detected", 'warning');

        redirect();

    }
    //Check for any errors, if there are notify user and redirect
    if ($error) {
        redirect();
    }

}

if (isset($_GET['download_contacts_csv_template'])) {

    $delimiter = ",";
    $enclosure = '"';
    $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
    $filename = "Contacts-Template.csv";

    //create a file pointer
    $f = fopen('php://memory', 'w');

    //set column headers
    $fields = array(
        'Full Name           ',
        'Job Title           ',
        'Department Name     ',
        'Email Address       ',
        'Office Phone        ',
        'Office Extension    ',
        'Mobile Phone        ',
        'Office Location     '
    );
    fputcsv($f, $fields, $delimiter, $enclosure, $escape);

    //move back to beginning of file
    fseek($f, 0);

    //set headers to download file rather than displayed
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '";');

    //output all remaining data on a file pointer
    fpassthru($f);
    exit;

}

if (isset($_POST['start_employee_workflow'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 2);

    $contact_id = intval($_POST['contact_id']);
    $workflow_template_id = intval($_POST['workflow_template_id']);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_client_id, contact_name FROM contacts WHERE contact_id = $contact_id"));
    if (!$row) {
        flash_alert('Contact not found', 'error');
        redirect();
    }
    $client_id = intval($row['contact_client_id']);
    $contact_name = sanitizeInput($row['contact_name']);

    enforceClientAccess($client_id);

    $template = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM workflow_templates WHERE workflow_template_id = $workflow_template_id AND archived_at IS NULL"));
    if (!$template) {
        flash_alert('Workflow template not found', 'error');
        redirect();
    }

    require_once __DIR__ . '/../includes/workflow_variable_fields.php';
    $service = new \ITFlow\Workflow\WorkflowService($mysqli);
    try {
        $run_id = $service->startRun($workflow_template_id, $contact_id, $session_user_id, false, workflowVariablesFromRequest($_POST));
    } catch (\InvalidArgumentException $e) {
        flash_alert(nullable_htmlentities($e->getMessage()), 'error'); // an unanswered or invalid onboarding-form question
        redirect();
    }

    \ITFlow\Audit\AuditService::record(
        'workflow.' . $template['type'] . '_started',
        $session_user_id,
        'contact',
        $contact_id,
        'started',
        "$session_name started {$template['name']} for $contact_name"
    );

    logAction("Contact", "Edit", "$session_name started workflow \"{$template['name']}\" for $contact_name", $client_id, $contact_id);

    flash_alert("Started \"{$template['name']}\" for $contact_name");
    redirect("workflow_run.php?run_id=$run_id");
}
