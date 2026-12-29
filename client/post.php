<?php
/*
 * Client Portal
 * Process GET/POST requests
 */

require_once '../config.php';
require_once '../functions.php';
require_once '../includes/load_global_settings.php';
require_once 'includes/check_login.php';
require_once 'functions.php';
require_once '../includes/redis_functions.php';
require_once '../includes/sla_functions.php';

/* ═════════════════════════════════════════════════════════════════════════════
   PORTAL PREVIEW - GLOBAL WRITE GATE
   ─────────────────────────────────────────────────────────────────────────────
   An admin agent can open a READ-ONLY preview of a department's client portal
   (client/includes/portal_preview.php). The preview holds no portal credential
   and is re-authorised against the database on every request; the single thing
   that keeps it from being an impersonation primitive is that it can write
   nothing. This line is where that is enforced.

   client/post.php is the portal's ONLY authenticated write path. Verified by
   grep: the only other SQL writes anywhere under client/ are in
   login_reset.php, which is a pre-auth page that never runs inside a portal
   session. So one gate here covers the whole surface.

   WHY IT IS HERE AND NOT PER-BRANCH
   This file has 21 top-level branches and will grow more. A check inside each
   one is correct exactly until the next branch someone adds and forgets, which
   is the failure mode this feature cannot afford. The gate goes at the door.
   It sits above every branch and above any read of a request VALUE - the only
   request data touched before it is the KEY NAMES, and only to name the attempt
   in the audit log.

   ?logout AND ?exit_portal_preview ARE HANDLED UPSTREAM
   The portal's Sign out link calls session_unset() + session_destroy() on the
   SAME PHP session the admin's agent login lives in, so during a preview it
   would sign the admin out of RivetIT itself. check_login.php (required above)
   calls portalPreviewHandleExitRequest() before any gate runs, which turns both
   ?logout and the banner's ?exit_portal_preview into "end the preview and go
   back to the agent side", and leaves a real contact's Sign out completely
   untouched. Both have therefore already redirected before control reaches
   here, which is why this file needs no exit branch and no ?logout special
   case.

   If that upstream handler ever stops running, this gate is still the backstop:
   ?logout arrives as an ordinary request, matches nothing above, and is refused
   here like any other write rather than destroying the admin's session.
   ═════════════════════════════════════════════════════════════════════════════ */

/*
 * Name the attempted action for the audit trail. KEYS ONLY - no request value
 * is read, so nothing user-supplied is acted on. Keys are request-controlled
 * strings, so they are stripped to [A-Za-z0-9_-] and the list is capped before
 * it goes anywhere near a log.
 */
$portal_preview_attempt = [];
foreach (['POST' => $_POST, 'GET' => $_GET] as $portal_preview_src => $portal_preview_bag) {
    foreach (array_keys($portal_preview_bag) as $portal_preview_key) {
        if ($portal_preview_key === 'csrf_token') {
            continue;
        }
        $portal_preview_attempt[] = $portal_preview_src . ':' .
            substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $portal_preview_key), 0, 40);
    }
}
$portal_preview_attempt = $portal_preview_attempt
    ? implode(' ', array_slice($portal_preview_attempt, 0, 12))
    : 'client/post.php with no parameters';

if (function_exists('portalPreviewBlockWrites')) {

    /*
     * A NO-OP for everyone who is not previewing: portalPreviewBlockWrites()
     * returns immediately when portalPreviewResolve() says this is not a
     * preview, and resolve() itself returns before touching the database when
     * no preview blob is in the session. A genuine portal contact pays one
     * array lookup for this line and nothing else.
     *
     * For a preview it is a HARD STOP that does not return: it audit-logs the
     * attempt, sends 403, and renders JSON or an explanatory page. Enforcement
     * and logging both live in that one function, so this file deliberately
     * does not log the attempt itself - that would double-count every block.
     */
    portalPreviewBlockWrites($portal_preview_attempt);

} elseif (!empty($_SESSION['portal_preview'])) {

    /*
     * FAIL CLOSED. The preview namespace is populated but the helper that
     * enforces read-only is not loaded - helpers not deployed, renamed, or
     * fataled. We cannot prove this request is safe, so we refuse it.
     *
     * This branch can only ever ADD blocking. It grants nothing and it can
     * never be reached by a real portal contact, whose session has no
     * 'portal_preview' key. The key is spelled literally because the constant
     * that names it (PORTAL_PREVIEW_SESSION_KEY) lives in the very file whose
     * absence this branch exists to survive.
     */
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('Read-only department portal preview: writes are disabled. Nothing was changed.');

}
/* ══ END PORTAL PREVIEW WRITE GATE ═══════════════════════════════════════════ */


if (isset($_POST['add_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);

    $subject = sanitizeInput($_POST['subject']);
    $details = mysqli_real_escape_string($mysqli, ($_POST['details']));
    $category = intval($_POST['category']);
    $asset = intval($_POST['asset'] ?? 0);
    // The related asset must be one assigned to this contact in this department (the form only offers those): a posted id for
    // anyone else's device is dropped rather than attached to the ticket.
    if ($asset > 0) {
        $asset_ok = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM assets WHERE asset_id = $asset AND asset_contact_id = $session_contact_id AND asset_client_id = $session_client_id AND asset_archived_at IS NULL"));
        if (!$asset_ok || intval($asset_ok[0]) === 0) {
            $asset = 0;
        }
    }

    // Get settings from load_global_settings.php
    $config_ticket_prefix = sanitizeInput($config_ticket_prefix);
    $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
    $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
    $config_base_url = sanitizeInput($config_base_url);
    $config_ticket_new_ticket_notification_email = filter_var($config_ticket_new_ticket_notification_email, FILTER_VALIDATE_EMAIL);

    //Generate a unique URL key for clients to access
    $url_key = randomString(32);

    // Ensure priority is low/med/high (as can be user defined)
    if ($_POST['priority'] !== "Low" && $_POST['priority'] !== "Medium" && $_POST['priority'] !== "High") {
        $priority = "Low";
    } else {
        $priority = sanitizeInput($_POST['priority']);
    }

    // Raised from Request Something? Re-read the active item from the database (never trust the posted id beyond that) and
    // validate its request form before a ticket number is used. Items with no form and no approval behave as before.
    require_once $_SERVER['DOCUMENT_ROOT'] . '/src/ITSM/ServiceCatalogService.php';
    $catalog_service = new \ITFlow\ITSM\ServiceCatalogService($mysqli);
    $catalog_item = null;
    $catalog_values = [];
    $catalog_item_id = intval($_POST['catalog_item_id'] ?? 0);
    if ($catalog_item_id > 0) {
        $catalog_item = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM service_catalog_items WHERE catalog_item_id = $catalog_item_id AND is_active = 1 LIMIT 1"));
        if ($catalog_item) {
            $catalog_check = \ITFlow\ITSM\ServiceCatalogService::validateInput($catalog_service->getFields($catalog_item_id), (array) ($_POST['catalog_field'] ?? []));
            if ($catalog_check['errors']) {
                flash_alert(implode(' ', $catalog_check['errors']), 'danger');
                redirect("ticket_add.php?catalog_item_id=$catalog_item_id");
            }
            $catalog_values = $catalog_check['values'];
        }
    }
    $catalog_item_sql = $catalog_item ? $catalog_item_id : 'NULL';

    // A ticket needs a subject, and a plain ticket needs details (the form marks both required, but a rich-text box cannot
    // enforce that in the browser). Keep what was typed so nothing is lost, and do not burn a ticket number.
    $details_text = trim(html_entity_decode(strip_tags((string) $_POST['details']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $details_text = trim(str_replace("\xC2\xA0", ' ', $details_text));
    $ticket_form_errors = [];
    if (trim(strip_tags((string) $_POST['subject'])) === '') {
        $ticket_form_errors[] = 'Please enter a subject.';
    }
    if (!$catalog_item && $details_text === '' && stripos((string) $_POST['details'], '<img') === false) {
        $ticket_form_errors[] = 'Please describe what is going on in the details box.';
    }
    if ($ticket_form_errors) {
        $_SESSION['ticket_add_old'] = ['subject' => mb_substr(strip_tags((string) $_POST['subject']), 0, 200), 'details' => (string) $_POST['details']];
        flash_alert(implode(' ', $ticket_form_errors), 'danger');
        redirect('ticket_add.php' . ($catalog_item ? "?catalog_item_id=$catalog_item_id" : ''));
    }

    // Atomically increment and get the new ticket number
    mysqli_query($mysqli, "
        UPDATE settings
        SET
            config_ticket_next_number = LAST_INSERT_ID(config_ticket_next_number),
            config_ticket_next_number = config_ticket_next_number + 1
        WHERE company_id = 1
    ");

    $ticket_number = mysqli_insert_id($mysqli);

    $resolved_assigned_to = resolveTicketAssignee(0);
    $ticket_status = resolveTicketCreationStatus($resolved_assigned_to);
    // Customers don't always pick a category (or the dropdown's blank/"None"
    // option is chosen) - fall back to "Remote" instead of leaving the ticket
    // uncategorized.
    $category = resolveTicketCategory($category);

    mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$config_ticket_prefix', ticket_number = $ticket_number, ticket_source = 'Portal', ticket_category = $category, ticket_subject = '$subject', ticket_details = '$details', ticket_priority = '$priority', ticket_status = $ticket_status, ticket_created_by = $session_user_id, ticket_contact_id = $session_contact_id, ticket_asset_id = $asset, ticket_url_key = '$url_key', ticket_client_id = $session_client_id, ticket_assigned_to = $resolved_assigned_to, ticket_catalog_item_id = $catalog_item_sql");
    $ticket_id = mysqli_insert_id($mysqli);
    // Per-category SLA-exempt / Non-billable (DB 2.6.205).
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/ticket_category_rules.php';
    ticketCategoryApplyOnCreate($mysqli, $ticket_id, intval($category));

    // Store the request form and, when the item needs approval, hold the ticket and ask the first approvers.
    $catalog_request_status = null;
    if ($catalog_item && $catalog_service->hasRequestFlow($catalog_item)) {
        $catalog_request_status = $catalog_service->submit($catalog_item, $ticket_id, $session_client_id, $session_contact_id, 0, $catalog_values)['status'];
    }

    // Broadcast to active agents so the mobile app gets a push for it too,
    // even when the default-technician setting (Admin > Settings > Tickets)
    // assigned it - that setting only sets the fallback assignee, it doesn't
    // change who gets notified about new tickets.
    // IT-RT16: the notice and the mails are built from the RAW text (sanitizeInput() output carries SQL escapes: appNotify() / notifyUser() escape again, which stored O\\'Brien with its backslashes)
    $notify_name = mailTemplateUndoSqlEscape((string) $session_contact_name);
    $notify_subject = preg_replace('/[\r\n]+/', ' ', strip_tags(trim((string) $_POST['subject'])));
    appNotify("Ticket", "$notify_name raised a new ticket " . mailTemplateUndoSqlEscape((string) $config_ticket_prefix) . "$ticket_number - $notify_subject" . ($catalog_request_status === 'pending_approval' ? ' (waiting for approval)' : ''), "/agent/ticket.php?ticket_id=$ticket_id&client_id=$session_client_id", $session_client_id, $ticket_id);

    // Notify agent DL of the new ticket, if populated with a valid email
    if ($config_ticket_new_ticket_notification_email) {

        // Build the mail from the raw posted text, not the SQL-escaped copies (those put backslashes in front of every quote), and purify the
        // customer's HTML before it reaches staff mailboxes (IT-DS-123, IT-WEB-15).
        require_once __DIR__ . '/../includes/portal_guard.php';
        $mail_subject_text = preg_replace('/[\r\n]+/', ' ', strip_tags(trim((string) $_POST['subject'])));
        $mail_subject_html = htmlspecialchars($mail_subject_text, ENT_QUOTES, 'UTF-8');
        $mail_client_html = htmlspecialchars((string) $session_client_name, ENT_QUOTES, 'UTF-8');
        $mail_details_html = removeEmoji(portalPurifyForMail((string) $_POST['details']));

        $email_subject = APP_NAME . " - New Ticket - $session_client_name: $mail_subject_text";
        $email_body = "Hello, <br><br>This is a notification that a new ticket has been raised in " . htmlspecialchars(APP_NAME) . ". <br>Department: $mail_client_html<br>Priority: $priority<br>Link: https://$config_base_url/agent/ticket.php?ticket_id=$ticket_id&client_id=$session_client_id <br><br><b>$mail_subject_html</b><br>$mail_details_html";

        // Queue Mail
        $data = [
            [
                'from' => $config_ticket_from_email,
                'from_name' => $config_ticket_from_name,
                'recipient' => $config_ticket_new_ticket_notification_email,
                'recipient_name' => $config_ticket_from_name,
                'subject' => $email_subject,
                'body' => $email_body,
            ]
        ];
        addToMailQueue($data);
        }

    // Custom action/notif handler
    customAction('ticket_create', $ticket_id);

    logAction("Ticket", "Create", "$session_contact_name created ticket $config_ticket_prefix$ticket_number - $subject from the department portal", $session_client_id, $ticket_id);

    flash_alert('Your ticket ' . $config_ticket_prefix . $ticket_number . ' has been raised. The service desk will be in touch.');
    redirect("ticket.php?id=" . $ticket_id);

}

if (isset($_POST['add_ticket_comment'])) {

    validateCSRFToken($_POST['csrf_token']);

    $ticket_id = intval($_POST['ticket_id']);
    $comment = mysqli_real_escape_string($mysqli, $_POST['comment']);

    // After stripping bad HTML, check the comment isn't just empty
    if (empty($comment)) {
        flash_alert("You must enter a comment", 'danger');
        redirect();
    }

    // Verify the contact has access to the provided ticket ID
    if (verifyContactTicketAccess($ticket_id, "Open")) {

        // Add the comment
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$comment', ticket_reply_type = 'Client', ticket_reply_by = $session_contact_id, ticket_reply_ticket_id = $ticket_id");

        $ticket_reply_id = mysqli_insert_id($mysqli);

        publishTicketEvent($ticket_id, 'reply', ['reply_id' => $ticket_reply_id, 'reply_type' => 'Client', 'by' => $session_contact_name, 'by_type' => 'contact']);

        // Update Ticket Last Response Field & set ticket to open as client has replied
        // A catalog request still waiting for approval stays held: a reply must not release it.
        mysqli_query($mysqli, "UPDATE tickets SET ticket_status = 2 WHERE ticket_id = $ticket_id AND ticket_client_id = $session_client_id AND ticket_id NOT IN (SELECT ticket_id FROM service_catalog_requests WHERE status = 'pending_approval') LIMIT 1");
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/sla_functions.php'; slaSyncPause($mysqli, $ticket_id); // a customer reply ends any waiting-on-customer pause

        $reply_status_info = getTicketStatusInfo($mysqli, 2);
        publishTicketEvent($ticket_id, 'status', ['status_id' => $reply_status_info['id'], 'status_name' => $reply_status_info['name'], 'status_color' => $reply_status_info['color'], 'by' => $session_contact_name]);


        // Get ticket details &  Notify the assigned tech (if any)
        $ticket_details = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM tickets LEFT JOIN clients ON ticket_client_id = client_id WHERE ticket_id = $ticket_id LIMIT 1"));

        $ticket_number = intval($ticket_details['ticket_number']);
        $ticket_assigned_to = intval($ticket_details['ticket_assigned_to']);
        // IT-RT16: RAW values (plain for the subject and the in-app notice, htmlspecialchars() in the HTML body): the sanitizeInput() copies carried SQL escapes into the mail and were
        // escaped a second time by notifyUser(), and a lone '<' or '&' reached the HTML body unescaped
        $ticket_subject = preg_replace('/[\r\n]+/', ' ', (string) $ticket_details['ticket_subject']);
        $client_name = (string) $ticket_details['client_name'];
        $reply_prefix = mailTemplateUndoSqlEscape((string) $config_ticket_prefix);
        $reply_by = mailTemplateUndoSqlEscape((string) $session_contact_name);

        if ($ticket_details && $ticket_assigned_to !== 0) {

            // In-app + push notification for the assigned tech
            notifyUser($ticket_assigned_to, 'Ticket', "$reply_by replied to Ticket $reply_prefix$ticket_number - $ticket_subject", "/agent/ticket.php?ticket_id=$ticket_id&client_id=$session_client_id", $session_client_id, $ticket_id);

            // Get tech details
            $tech_details = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_email, user_name FROM users WHERE user_id = $ticket_assigned_to LIMIT 1"));
            $tech_email = (string) $tech_details['user_email'];
            $tech_name = (string) $tech_details['user_name'];

            $subject = mailTemplateUndoSqlEscape((string) $config_app_name) . " Ticket updated - [$reply_prefix$ticket_number] $ticket_subject";
            $body    = "Hello " . htmlspecialchars($tech_name, ENT_QUOTES, 'UTF-8') . ",<br><br>A new reply has been added to the below ticket, check " . htmlspecialchars(APP_NAME) . " for full details.<br><br>Department: " . htmlspecialchars($client_name, ENT_QUOTES, 'UTF-8') . "<br>Ticket: " . htmlspecialchars($reply_prefix, ENT_QUOTES, 'UTF-8') . "$ticket_number<br>Subject: " . htmlspecialchars($ticket_subject, ENT_QUOTES, 'UTF-8') . "<br><br>https://" . htmlspecialchars((string) mailTemplateUndoSqlEscape((string) $config_base_url), ENT_QUOTES, 'UTF-8') . "/agent/ticket.php?ticket_id=$ticket_id&client_id=$session_client_id";

            $data = [
                [
                    'from' => $config_ticket_from_email,
                    'from_name' => $config_ticket_from_name,
                    'recipient' => $tech_email,
                    'recipient_name' => $tech_name,
                    'recipient_name_raw' => true,
                    'subject' => $subject,
                    'body' => $body
                ]
            ];

            addToMailQueue($data);

        }

        // Store any attached any files
        if (!empty($_FILES)) {

            // Define & create directories, as required
            mkdirMissing('../uploads/tickets/');
            $upload_file_dir = "../uploads/tickets/" . $ticket_id . "/";
            mkdirMissing($upload_file_dir);

            for ($i = 0; $i < count($_FILES['file']['name']); $i++) {
                // Extract file details for this iteration
                $single_file = [
                    'name' => $_FILES['file']['name'][$i],
                    'type' => $_FILES['file']['type'][$i],
                    'tmp_name' => $_FILES['file']['tmp_name'][$i],
                    'error' => $_FILES['file']['error'][$i],
                    'size' => $_FILES['file']['size'][$i]
                ];

                if ($ticket_attachment_ref_name = checkFileUpload($single_file, array('jpg', 'jpeg', 'gif', 'png', 'webp', 'pdf', 'txt', 'md', 'doc', 'docx', 'odt', 'csv', 'xls', 'xlsx', 'ods', 'pptx', 'odp', 'zip', 'tar', 'gz', 'xml', 'msg', 'json', 'wav', 'mp3', 'ogg', 'mov', 'mp4', 'av1', 'ovpn'))) {

                    $file_tmp_path = $_FILES['file']['tmp_name'][$i];

                    $file_name = sanitizeInput($_FILES['file']['name'][$i]);
                    $extarr = explode('.', $_FILES['file']['name'][$i]);
                    $file_extension = sanitizeInput(strtolower(end($extarr)));

                    // Define destination file path
                    $dest_path = $upload_file_dir . $ticket_attachment_ref_name;

                    move_uploaded_file($file_tmp_path, $dest_path);

                    mysqli_query($mysqli, "INSERT INTO ticket_attachments SET ticket_attachment_name = '$file_name', ticket_attachment_reference_name = '$ticket_attachment_ref_name', ticket_attachment_reply_id = $ticket_reply_id, ticket_attachment_ticket_id = $ticket_id");
                }

            }
        }

        // Custom action/notif handler
        customAction('ticket_reply_client', $ticket_id);

        flash_alert('Your reply has been sent.');
        // Redirect back to original page
        redirect();

    } else {
        // The client does not have access to this ticket
        logoutAuthorise();
        redirect("post.php?logout");
    }
}

if (isset($_POST['add_ticket_chat_message'])) {

    validateCSRFToken($_POST['csrf_token']);

    $ticket_id = intval($_POST['ticket_id']);
    $message = trim($_POST['message'] ?? '');

    if (!$config_module_enable_live_chat || $message === '' || !verifyContactTicketAccess($ticket_id, "Open")) {
        echo json_encode(['ok' => false]);
        exit;
    }

    $message_escaped = mysqli_real_escape_string($mysqli, $message);

    mysqli_query($mysqli, "INSERT INTO ticket_chat_messages SET ticket_id = $ticket_id, sender_type = 'contact', sender_id = $session_contact_id, message = '$message_escaped'");

    $chat_id = mysqli_insert_id($mysqli);

    publishTicketEvent($ticket_id, 'chat', [
        'chat_id' => $chat_id,
        'message' => $message,
        'sender_type' => 'contact',
        'sender_id' => $session_contact_id,
        'sender_name' => $session_contact_name,
        'created_at' => date('Y-m-d H:i:s'),
    ]);

    // Push/notify the assigned agent - chat messages otherwise never reach
    // the mobile app, unlike ticket replies.
    $ticket_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_subject, ticket_assigned_to FROM tickets WHERE ticket_id = $ticket_id LIMIT 1"));
    if ($ticket_row && intval($ticket_row['ticket_assigned_to'])) {
        notifyUser(
            intval($ticket_row['ticket_assigned_to']),
            'Ticket',
            "$session_contact_name sent a chat message on Ticket {$ticket_row['ticket_prefix']}{$ticket_row['ticket_number']} - {$ticket_row['ticket_subject']}",
            "/agent/ticket.php?ticket_id=$ticket_id",
            $session_client_id,
            $ticket_id
        );
    }

    echo json_encode(['ok' => true, 'id' => $chat_id]);
    exit;
}

if (isset($_GET['approve_ticket_task'])) {

    validateCSRFToken($_GET['csrf_token']);

    $task_id = intval($_GET['approve_ticket_task']);
    $approval_id = intval($_GET['approval_id']);
    $url_key = sanitizeInput($_GET['approval_url_key']);

    $approval_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM task_approvals LEFT JOIN tasks on task_id = approval_task_id WHERE approval_id = $approval_id AND approval_task_id = $task_id AND approval_url_key = '$url_key' AND approval_status = 'pending' AND approval_scope = 'client'"));

    // IT-RT14: the missing-row check ran AFTER the row was read (warnings, then a notice built from nothing)
    if (!$approval_row) {
        flash_alert("Cannot find/approve that task", 'warning');
        redirect();
        exit;
    }

    // IT-RT15: the person answering must not be the agent who asked for the sign-off, nor an agent account when the requester is a technician below full Support access
    // (a level-2 technician can name his own address or make himself a department contact). The refusal is audited and the approval stays pending.
    require_once __DIR__ . '/../includes/portal_approval_guard.php';
    $raw_contact_email = (string) ($contact['contact_email'] ?? $session_contact_email);   // the raw address (session_contact_email is SQL-escaped)
    // IT-RT16: ONE rule for the portal and the guest link (clientApprovalAnswerReason): a bound approval is answered by one of its recorded recipients (this contact), whose e-mail and
    // roles are still the ones at the ask, and who is not the agent who asked; an unbound (pre-2.6.239) approval keeps the identity rule above. Fails closed.
    $self_signoff = clientApprovalAnswerReason($mysqli, $approval_row, 'portal', ['contact_id' => (int) ($session_contact_id ?? 0), 'contact_email' => $raw_contact_email, 'login_user_id' => (int) $session_user_id, 'client_id' => (int) $session_client_id]);
    if ($self_signoff !== '') {
        logAction('Task', 'Blocked', 'Portal approval of task ' . (string) $approval_row['task_name'] . ' (approval ' . $approval_id . ') by ' . logPlain($session_contact_email) . ' refused: ' . $self_signoff, $session_client_id, $task_id);
        flash_alert('This approval cannot be answered from your account. Ask another contact of your department to answer it.', 'warning');
        redirect();
        exit;
    }

    $task_name = nullable_htmlentities($approval_row['task_name']);
    $scope = nullable_htmlentities($approval_row['approval_scope']);
    $type = nullable_htmlentities($approval_row['approval_type']);
    $required_user = intval($approval_row['approval_required_user_id']);
    $created_by = intval($approval_row['approval_created_by']);
    $ticket_id = intval($approval_row['task_ticket_id']);
    $project_id = intval($approval_row['task_project_id']);

    // Approve
    mysqli_query($mysqli, "UPDATE task_approvals SET approval_status = 'approved', approval_approved_by = $session_user_id WHERE approval_id = $approval_id AND approval_task_id = $task_id AND approval_url_key = '$url_key' AND approval_status = 'pending' AND approval_scope = 'client'");
    // IT-RT15: a click that matched no pending row (another contact, or the link used twice, answered first) must not report success, notify or log 'approved' again
    if (mysqli_affected_rows($mysqli) < 1) {
        flash_alert('That task has already been answered', 'warning');
        redirect();
        exit;
    }

    // Notify tech
    // IT-RT15: the notice is stored from the RAW task name (it is escaped where shown; the entity-encoded copy overflowed notifications.notification (1000) after the approval had committed,
    // 500ing the approver) and cut to fit; type 'Ticket' for project tasks too, like the guest path (no push category maps a 'Task' type).
    $task_raw = mb_strcut((string) $approval_row['task_name'], 0, 400, 'UTF-8');
    if ($ticket_id > 0) {
        $note_text = mysqli_real_escape_string($mysqli, mb_strcut($raw_contact_email . ' approved ticket task ' . $task_raw, 0, 900, 'UTF-8'));
        mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Ticket', notification = '$note_text', notification_action = 'ticket.php?ticket_id=$ticket_id&client_id=$session_client_id', notification_client_id = $session_client_id, notification_user_id = $created_by");
    } else {
        $project_action = $project_id > 0 ? "project_details.php?project_id=$project_id&client_id=$session_client_id" : '';
        $note_text = mysqli_real_escape_string($mysqli, mb_strcut($raw_contact_email . ' approved project task ' . $task_raw, 0, 900, 'UTF-8'));
        mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Ticket', notification = '$note_text', notification_action = " . ($project_action !== '' ? "'" . mysqli_real_escape_string($mysqli, $project_action) . "'" : 'NULL') . ", notification_client_id = $session_client_id, notification_user_id = $created_by");
    }
    // TODO: Email agent

    // Logging
    logAction("Task", "Edit", "Contact " . logPlain($session_contact_email) . " approved task " . (string) $approval_row['task_name'] . " (approval $approval_id)", $session_client_id, $task_id);

    flash_alert("Task Approved");
    redirect();

}

if (isset($_POST['add_ticket_feedback'])) {

    validateCSRFToken($_POST['csrf_token']);

    if (empty($config_ticket_csat_enable)) {
        redirect();
    }

    $ticket_id = intval($_POST['ticket_id']);
    $rating = intval($_POST['csat_rating'] ?? 0);
    $comment_raw = substr(trim($_POST['csat_comment'] ?? ''), 0, 1000);
    $comment = sanitizeInput($comment_raw);

    if ($rating < 1 || $rating > 5) {
        flash_alert("Please select a rating.", "danger");
        redirect();
    }

    // Verify the contact has access to the provided ticket ID
    if (verifyContactTicketAccess($ticket_id, "Closed")) {

        applyCsatRating($mysqli, $ticket_id, $rating, $comment_raw, $session_contact_name, $config_ticket_csat_low_rating_threshold);

        // Custom action/notif handler
        customAction('ticket_feedback', $ticket_id);

        // Redirect
        redirect();
    } else {
        // The client does not have access to this ticket
        logoutAuthorise();
        redirect("post.php?logout");
    }

}

if (isset($_GET['resolve_ticket'])) {

    validateCSRFToken($_GET['csrf_token']);

    $ticket_id = intval($_GET['resolve_ticket']);

    // Get ticket details for logging
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id LIMIT 1"));

    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);

    // Verify the contact has access to the provided ticket ID
    if (verifyContactTicketAccess($ticket_id, "Open")) {

        // A request still waiting for approval is held by the service desk: the portal cannot release, resolve or close it (IT-DS-124).
        // Checked only after the contact's access to this ticket is proven, so it reveals nothing about other tickets.
        require_once __DIR__ . '/../includes/portal_guard.php';
        if (portalTicketHeldForApproval($mysqli, $ticket_id)) {
            flash_alert('This request is waiting for approval, so it cannot be changed from the portal yet.', 'warning');
            redirect("ticket.php?id=" . $ticket_id);
        }

        // Resolved is an immediate alias for Closed everywhere else in this app -
        // match that here too instead of leaving the ticket stuck at status 4
        // relying on the slow cron-based auto-close.
        require_once __DIR__ . '/../includes/ticket_outtake_gate.php';
        if (ticketOuttakeBlockReason($mysqli, $ticket_id) !== null) {   // RR4-2b
            flash_alert('This ticket is waiting on equipment return paperwork; your technician will close it.', 'warning');
            redirect("ticket.php?id=" . $ticket_id);
        }
        $resolved_status_id = ticketClosedStatusId($mysqli);   // RR4-2: the install's Closed status by name, not the literal id 4
        mysqli_query($mysqli, "UPDATE tickets SET " . ticketCloseSetSql($mysqli, null, $resolved_status_id) . " WHERE ticket_id = $ticket_id AND ticket_client_id = $session_client_id");
        slaStampResponseIfMissing($mysqli, $ticket_id);

        $resolve_status_info = getTicketStatusInfo($mysqli, $resolved_status_id);
        publishTicketEvent($ticket_id, 'status', ['status_id' => $resolve_status_info['id'], 'status_name' => $resolve_status_info['name'], 'status_color' => $resolve_status_info['color'], 'by' => $session_contact_name]);

        // Add reply
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket resolved by $session_contact_name.', ticket_reply_type = 'Client', ticket_reply_by = $session_contact_id, ticket_reply_ticket_id = $ticket_id");

        publishTicketEvent($ticket_id, 'reply', ['reply_id' => mysqli_insert_id($mysqli), 'reply_type' => 'Client', 'by' => $session_contact_name, 'by_type' => 'contact']);

        logAction("Ticket", "Edit", "$session_contact_name marked ticket $ticket_prefix$ticket_number as resolved in the department portal", $session_client_id, $ticket_id);

        // Custom action/notif handler
        customAction('ticket_resolve', $ticket_id);

        flash_alert('Ticket marked as resolved.');
        redirect("ticket.php?id=" . $ticket_id);

    } else {
        // The client does not have access to this ticket - send them home
        redirect("index.php");
    }

}

if (isset($_GET['reopen_ticket'])) {

    validateCSRFToken($_GET['csrf_token']);

    $ticket_id = intval($_GET['reopen_ticket']);

    // Get ticket details for logging
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id LIMIT 1"));

    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);

    // Verify the contact has access to the provided ticket ID
    if (verifyContactTicketAccess($ticket_id, "Open")) {

        // A request still waiting for approval is held by the service desk: the portal cannot release, resolve or close it (IT-DS-124).
        // Checked only after the contact's access to this ticket is proven, so it reveals nothing about other tickets.
        require_once __DIR__ . '/../includes/portal_guard.php';
        if (portalTicketHeldForApproval($mysqli, $ticket_id)) {
            flash_alert('This request is waiting for approval, so it cannot be changed from the portal yet.', 'warning');
            redirect("ticket.php?id=" . $ticket_id);
        }

        // Re-open ticket
        mysqli_query($mysqli, "UPDATE tickets SET " . ticketReopenSql() . "ticket_status = 2, ticket_resolved_at = NULL WHERE ticket_id = $ticket_id AND ticket_client_id = $session_client_id");

        $reopen_status_info = getTicketStatusInfo($mysqli, 2);
        publishTicketEvent($ticket_id, 'status', ['status_id' => $reopen_status_info['id'], 'status_name' => $reopen_status_info['name'], 'status_color' => $reopen_status_info['color'], 'by' => $session_contact_name]);

        // Add reply
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket reopened by $session_contact_name.', ticket_reply_type = 'Client', ticket_reply_by = $session_contact_id, ticket_reply_ticket_id = $ticket_id");

        publishTicketEvent($ticket_id, 'reply', ['reply_id' => mysqli_insert_id($mysqli), 'reply_type' => 'Client', 'by' => $session_contact_name, 'by_type' => 'contact']);

        logAction("Ticket", "Edit", "$session_contact_name reopend ticket $ticket_prefix$ticket_number in the department portal", $session_client_id, $ticket_id);

        // Custom action/notif handler
        customAction('ticket_update', $ticket_id);

        flash_alert('Ticket reopened. The service desk has been told.');
        redirect("ticket.php?id=" . $ticket_id);

    } else {
        // The client does not have access to this ticket - send them home
        redirect("index.php");
    }

}

if (isset($_GET['close_ticket'])) {

    validateCSRFToken($_GET['csrf_token']);

    $ticket_id = intval($_GET['close_ticket']);

    // Get ticket details for logging
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id LIMIT 1"));

    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);

    // Verify the contact has access to the provided ticket ID
    if (verifyContactTicketAccess($ticket_id, "Open")) {

        // A request still waiting for approval is held by the service desk: the portal cannot release, resolve or close it (IT-DS-124).
        // Checked only after the contact's access to this ticket is proven, so it reveals nothing about other tickets.
        require_once __DIR__ . '/../includes/portal_guard.php';
        if (portalTicketHeldForApproval($mysqli, $ticket_id)) {
            flash_alert('This request is waiting for approval, so it cannot be changed from the portal yet.', 'warning');
            redirect("ticket.php?id=" . $ticket_id);
        }

        // Fully close ticket
        require_once __DIR__ . '/../includes/ticket_outtake_gate.php';
        if (ticketOuttakeBlockReason($mysqli, $ticket_id) !== null) {   // RR4-2b
            flash_alert('This ticket is waiting on equipment return paperwork; your technician will close it.', 'warning');
            redirect("ticket.php?id=" . $ticket_id);
        }
        $close_status_id = ticketClosedStatusId($mysqli);
        mysqli_query($mysqli, "UPDATE tickets SET " . ticketCloseSetSql($mysqli, null, $close_status_id) . " WHERE ticket_id = $ticket_id AND ticket_client_id = $session_client_id");

        $close_status_info = getTicketStatusInfo($mysqli, $close_status_id);
        publishTicketEvent($ticket_id, 'status', ['status_id' => $close_status_info['id'], 'status_name' => $close_status_info['name'], 'status_color' => $close_status_info['color'], 'by' => $session_contact_name]);

        // Add reply
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket closed by $session_contact_name.', ticket_reply_type = 'Client', ticket_reply_by = $session_contact_id, ticket_reply_ticket_id = $ticket_id");

        publishTicketEvent($ticket_id, 'reply', ['reply_id' => mysqli_insert_id($mysqli), 'reply_type' => 'Client', 'by' => $session_contact_name, 'by_type' => 'contact']);

        logAction("Ticket", "Edit", "$session_contact_name closed ticket $ticket_prefix$ticket_number in the department portal", $session_client_id, $ticket_id);

        // Custom action/notif handler
        customAction('ticket_close', $ticket_id);

        flash_alert('Ticket closed.');
        redirect("ticket.php?id=" . $ticket_id);

    } else {
        // The client does not have access to this ticket - send them home
        redirect("index.php");
    }
}

if (isset($_GET['logout']) || isset($_POST['logout'])) {

    // IT-RT2-AUTH-8: a bare GET from another page must not sign the contact out (token, POST or an own-redirect flag required; else a confirm page).
    if (!logoutRequestAuthorised()) {
        logoutConfirmPage();
    }

    setcookie("PHPSESSID", '', time() - 3600, "/");
    unset($_COOKIE['PHPSESSID']);

    session_unset();
    session_destroy();

    redirect('/login.php');

}

if (isset($_POST['edit_profile'])) {

    validateCSRFToken($_POST['csrf_token']);

    $new_password = trim((string) ($_POST['new_password'] ?? ''));
    $current_password = (string) ($_POST['current_password'] ?? '');

    if ($new_password === '' || $current_password === '') {
        flash_alert('Enter your current password and a new password.', 'danger');
        redirect('profile.php');
    }

    // The current password must be right before it can be replaced (a borrowed, unlocked session should not be enough), and the
    // attempts are throttled so a stolen session cannot guess it (IT-DS-104).
    require_once __DIR__ . '/../includes/portal_guard.php';
    if (!portalReauthAllowed((int) $session_user_id)) {
        flash_alert('Too many attempts. Please wait a few minutes and try again.', 'danger');
        redirect('profile.php');
    }
    $pw_check = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_password FROM users WHERE user_id = $session_user_id"));
    if (!$pw_check || !password_verify($current_password, (string) $pw_check['user_password'])) {
        portalReauthFailed((int) $session_user_id, 'portal password change');
        flash_alert('Your current password is not correct.', 'danger');
        redirect('profile.php');
    }

    require_once '../includes/security_policy.php';
    $policy_error = secPasswordPolicyError($new_password, ['name' => $session_contact_name ?? '', 'email' => $session_contact_email ?? '', 'username' => $session_contact_email ?? ''], $mysqli);
    if ($policy_error !== null) {
        flash_alert($policy_error, 'danger');
        redirect('profile.php');
    }

    $password_hash = mysqli_real_escape_string($mysqli, secPasswordHash($new_password));
    mysqli_query($mysqli, "UPDATE users SET user_password = '$password_hash', user_password_reset_token = NULL, user_password_reset_token_expire = NULL WHERE user_id = $session_user_id");
    // Every other portal session of this login (and its remember-me tokens) ends; this browser stays signed in (IT-DS-118).
    require_once __DIR__ . '/../includes/security_sessions.php';
    secSessionsOnPasswordChange($mysqli, $session_user_id, (int) ($_SESSION['sec_row'] ?? 0) ?: null);
    userRevokeBearerCredentials($mysqli, (int) $session_user_id, null, (string) ($session_ip ?? getIP()));   // IT-RT13: the owner's own change from a recognised address keeps them; employee API tokens end with the old password (IT-DS-109, IT-DS-17)

    // Logging
    logAction("Contact", "Edit", "Department contact $session_contact_name edited their profile/password in the department portal", $session_client_id, $session_contact_id);

    flash_alert('Your password was changed.');
    redirect('profile.php');

}

// Employee profile: the ONLY fields an employee can change about themselves are their phone and mobile numbers. Name, email,
// title, manager, department, flags (primary / technical / billing) and the login are never read from this form. Keyed on the
// session contact, so there is no contact id to tamper with.
if (isset($_POST['edit_my_contact_details'])) {

    validateCSRFToken($_POST['csrf_token']);

    if ($session_contact_id <= 0) {
        redirect('profile.php');
    }

    $clean_phone = static fn($v) => preg_match('/^[0-9+().\-\sx#]{0,50}$/', trim((string) $v)) ? sanitizeInput(trim((string) $v)) : null;
    $new_phone = $clean_phone($_POST['contact_phone'] ?? '');
    $new_mobile = $clean_phone($_POST['contact_mobile'] ?? '');

    if ($new_phone === null || $new_mobile === null) {
        flash_alert('Phone numbers can only contain digits, spaces and + ( ) - . x #', 'danger');
        redirect('profile.php');
    }

    mysqli_query($mysqli, "UPDATE contacts SET contact_phone = '$new_phone', contact_mobile = '$new_mobile' WHERE contact_id = $session_contact_id AND contact_client_id = $session_client_id AND contact_archived_at IS NULL");

    logAction("Contact", "Edit", "Department contact $session_contact_name updated their phone numbers in the department portal", $session_client_id, $session_contact_id);

    flash_alert('Your contact details were saved');
    redirect('profile.php');

}

// Mark my notification feed as read. Keyed on the session contact only; sticky items (an approval waiting on you) stay unread.
if (isset($_POST['mark_feed_read'])) {

    validateCSRFToken($_POST['csrf_token']);

    if ($session_contact_id > 0) {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/src/Portal/PortalFeed.php';
        (new \ITFlow\Portal\PortalFeed($mysqli))->markRead(intval($session_contact_id));
    }

    flash_alert('All notifications marked as read.');
    redirect('notifications.php');

}

// HR-initiated onboarding: a manager (or department administrator) asks for a new hire to be set up. Off unless
// config_portal_onboarding_requests = 1. Everything is decided here, not on the form: who may ask (EmployeeHome::canRequestOnboarding),
// which department (always the requester's own), which managers are acceptable, and whether it has already been done.
if (isset($_POST['request_onboarding'])) {

    validateCSRFToken($_POST['csrf_token']);

    require_once $_SERVER['DOCUMENT_ROOT'] . '/src/Portal/EmployeeHome.php';
    $eh = new \ITFlow\Portal\EmployeeHome($mysqli);
    $ob_is_admin = ($session_contact_primary == 1 || $session_contact_is_technical_contact);

    if (!$eh->canRequestOnboarding(intval($config_portal_onboarding_requests ?? 0) === 1, intval($session_contact_id), intval($session_client_id), $ob_is_admin)) {
        flash_alert('Onboarding requests are not available for your account.', 'warning');
        redirect('index.php');
    }

    $ob_manager_ids = array_map(static fn($m) => intval($m['contact_id']), $eh->departmentManagers(intval($session_client_id)));
    if (!$ob_is_admin) {
        $ob_manager_ids = [intval($session_contact_id)]; // a manager names themselves
    }
    $ob = \ITFlow\Portal\EmployeeHome::validateOnboarding($_POST, $ob_manager_ids, intval($session_contact_id));

    if ($ob['errors']) {
        $_SESSION['onboarding_old'] = $ob['clean'];
        flash_alert(implode(' ', $ob['errors']), 'danger');
        redirect('onboarding_request.php');
    }

    $ob_result = $eh->createOnboarding($ob['clean'], intval($session_client_id), intval($config_portal_onboarding_template_id ?? 0));

    if ($ob_result['status'] === 'exists_active' || $ob_result['status'] === 'error') {
        $_SESSION['onboarding_old'] = $ob['clean'];
        flash_alert($ob_result['message'], 'danger');
        redirect('onboarding_request.php');
    }

    $ob_contact_id = $ob_result['contact_id'];
    $ob_name = sanitizeInput($ob['clean']['name']);

    if ($ob_result['status'] === 'created') {
        \ITFlow\Workflow\LifecycleEvents::afterChange($mysqli, $ob_contact_id, null);
        logAction("Contact", "Create", "Department contact $session_contact_name requested onboarding for $ob_name in the department portal", $session_client_id, $ob_contact_id);
        customAction('contact_create', $ob_contact_id);
    }

    // No onboarding template chosen (or it is gone): open a ticket with the details instead, once.
    if ($ob_result['needs_ticket']) {
        $ob_subject = sanitizeInput('Onboarding: ' . $ob['clean']['name'] . ' starts ' . $ob['clean']['start_date']);
        $ob_manager_name = (string) getFieldById('contacts', intval($ob['clean']['manager_id']), 'contact_name', 'raw');   // IT-RT17: raw (it was SQL-escaped twice: 'Mary O\\\'Brien'); htmlspecialchars below is the only encoding
        $ob_details = '<p>Onboarding requested from the department portal by ' . htmlspecialchars(mailTemplateUndoSqlEscape((string) $session_contact_name)) . '.</p><ul>'
            . '<li>New hire: ' . htmlspecialchars($ob['clean']['name']) . '</li>'
            . '<li>Email: ' . htmlspecialchars($ob['clean']['email']) . '</li>'
            . '<li>Start date: ' . htmlspecialchars($ob['clean']['start_date']) . '</li>'
            . '<li>Manager: ' . htmlspecialchars((string) $ob_manager_name) . '</li>'
            . '<li>Role / title: ' . htmlspecialchars($ob['clean']['title']) . '</li></ul>'
            . '<p>' . nl2br(htmlspecialchars($ob['clean']['notes'])) . '</p>';
        $ob_details = mysqli_real_escape_string($mysqli, $ob_details);
        $config_ticket_prefix = sanitizeInput($config_ticket_prefix);
        $ob_url_key = randomString(32);

        mysqli_query($mysqli, "UPDATE settings SET config_ticket_next_number = LAST_INSERT_ID(config_ticket_next_number), config_ticket_next_number = config_ticket_next_number + 1 WHERE company_id = 1");
        $ob_ticket_number = mysqli_insert_id($mysqli);
        $ob_assigned = resolveTicketAssignee(0);
        $ob_status = resolveTicketCreationStatus($ob_assigned);
        $ob_category = resolveTicketCategory(0);
        mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$config_ticket_prefix', ticket_number = $ob_ticket_number, ticket_source = 'Portal', ticket_category = $ob_category, ticket_subject = '$ob_subject', ticket_details = '$ob_details', ticket_priority = 'Medium', ticket_status = $ob_status, ticket_created_by = $session_user_id, ticket_contact_id = $session_contact_id, ticket_url_key = '$ob_url_key', ticket_client_id = $session_client_id, ticket_assigned_to = $ob_assigned");
        $ob_ticket_id = mysqli_insert_id($mysqli);
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/ticket_category_rules.php';
        ticketCategoryApplyOnCreate($mysqli, $ob_ticket_id, intval($ob_category));
        appNotify("Ticket", mailTemplateUndoSqlEscape((string) $session_contact_name) . " requested onboarding for " . mailTemplateUndoSqlEscape($ob_name) . " - ticket " . mailTemplateUndoSqlEscape((string) $config_ticket_prefix) . $ob_ticket_number, "/agent/ticket.php?ticket_id=$ob_ticket_id&client_id=$session_client_id", $session_client_id, $ob_ticket_id);
        customAction('ticket_create', $ob_ticket_id);
        logAction("Ticket", "Create", "$session_contact_name raised onboarding ticket $config_ticket_prefix$ob_ticket_number for $ob_name from the department portal", $session_client_id, $ob_ticket_id);
        flash_alert('Onboarding requested. The IT team has a ticket for it.');
        redirect("ticket.php?id=$ob_ticket_id");
    }

    flash_alert($ob_result['status'] === 'existing' ? 'Onboarding was already requested for this person' : 'Onboarding requested. Their checklist has started.');
    redirect('index.php');

}

if (isset($_POST['submit_hr_request']) || isset($_POST['cancel_hr_request'])) {

    validateCSRFToken($_POST['csrf_token']);

    require_once $_SERVER['DOCUMENT_ROOT'] . '/src/Portal/EmployeeHome.php';
    require_once $_SERVER['DOCUMENT_ROOT'] . '/src/Portal/HrRequests.php';
    $hr = new \ITFlow\Portal\HrRequests($mysqli);
    $hr_is_admin = ($session_contact_primary == 1 || $session_contact_is_technical_contact);

    // The setting, the table and "manager or department administrator" are re-checked here; nothing is taken from the form but the choices below.
    if (!\ITFlow\Portal\HrRequests::available($mysqli) || !$hr->canRequest(intval($config_portal_hr_requests ?? 0) === 1, intval($session_contact_id), intval($session_client_id), $hr_is_admin)) {
        flash_alert('You cannot make HR requests', 'danger');
        redirect('index.php');
    }

    if (isset($_POST['cancel_hr_request'])) {
        if ($hr->cancel(intval($_POST['hr_request_id'] ?? 0), intval($session_contact_id), intval($session_client_id))) {
            logAction("HR Request", "Cancel", "Department contact $session_contact_name withdrew HR request " . intval($_POST['hr_request_id']), $session_client_id, intval($_POST['hr_request_id']));
            flash_alert('Request withdrawn');
        } else {
            flash_alert('That request cannot be withdrawn', 'danger');
        }
        redirect('hr_request.php');
    }

    $hr_type = (string) ($_POST['type'] ?? '');
    if (!isset(\ITFlow\Portal\HrRequests::types($mysqli)[$hr_type])) {
        flash_alert('That kind of request is not available. Use Request something for new hires and leavers.', 'danger');
        redirect('hr_request.php');
    }
    $hr_manager_ids = array_map(static fn($m) => intval($m['contact_id']), (new \ITFlow\Portal\EmployeeHome($mysqli))->departmentManagers(intval($session_client_id)));
    if (!$hr_is_admin) {
        $hr_manager_ids = [intval($session_contact_id)];
    }
    $hr_subjects = $hr->subjects(intval($session_contact_id), intval($session_client_id), $hr_is_admin);
    $hr_titles = [];
    foreach ($hr_subjects as $s) {
        $hr_titles[$s['contact_id']] = $s['contact_title'];
    }
    $hr_v = \ITFlow\Portal\HrRequests::validate($hr_type, $_POST, $hr_manager_ids, array_column($hr_subjects, 'contact_id'), intval($session_contact_id), $hr_titles);
    if ($hr_v['errors']) {
        $_SESSION['hr_request_old'] = ['type' => $hr_type] + $hr_v['clean'] + array_intersect_key($_POST, array_flip(['name', 'email', 'start_date', 'title', 'manager_id', 'notes', 'subject_contact_id', 'effective_date', 'new_title']));
        flash_alert(implode(' ', $hr_v['errors']), 'danger');
        redirect('hr_request.php');
    }

    $hr_res = $hr->submit($hr_v['clean'], intval($session_client_id), intval($session_contact_id));
    if ($hr_res['status'] === 'created') {
        logAction("HR Request", "Create", "Department contact $session_contact_name sent an HR $hr_type request (#" . $hr_res['request_id'] . ")", $session_client_id, $hr_res['request_id']);
        flash_alert($hr_res['message']);
    } else {
        flash_alert($hr_res['message'], $hr_res['status'] === 'duplicate' ? 'info' : 'danger');
    }
    redirect('hr_request.php');

}

if (isset($_POST['enable_portal_mfa'])) {

    validateCSRFToken($_POST['csrf_token']);

    require_once "../plugins/totp/totp.php";

    // IT-RT2-AUTH: enrolling an authenticator needs the current password (like turning it off, IT-DS-104): a borrowed or hijacked session must not be able
    // to enrol the attacker's own authenticator and lock the contact into it. The attempts are throttled with the same bucket.
    require_once __DIR__ . '/../includes/portal_guard.php';
    if (!portalReauthAllowed((int) $session_user_id)) {
        flash_alert('Too many attempts. Please wait a few minutes and try again.', 'danger');
        redirect('profile.php');
    }
    $enrol_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_password FROM users WHERE user_id = $session_user_id AND user_type = 2"));
    if (!$enrol_row || !password_verify((string) ($_POST['current_password'] ?? ''), (string) $enrol_row['user_password'])) {
        portalReauthFailed((int) $session_user_id, 'portal 2FA enrolment');
        logAction("Department Login", "Edit", "Department contact $session_contact_name failed the password check to enrol 2FA", $session_client_id, $session_user_id);
        flash_alert('Your current password is not correct. Two-factor authentication was not changed.', 'danger');
        redirect('profile.php');
    }

    $verify_code = trim((string) ($_POST['verify_code'] ?? ''));
    $secret = $_SESSION['portal_mfa_secret'] ?? '';

    if ($secret !== '' && strlen($verify_code) === 6 && ctype_digit($verify_code) && TokenAuth6238::verify($secret, $verify_code)) {

        // Stored wrapped (encryptSetting), like every other TOTP seed (includes/security_crypto.php)
        require_once __DIR__ . '/../includes/security_crypto.php';
        $secret_sql = mysqli_real_escape_string($mysqli, secUserTotpStore($secret, (int) $session_user_id));
        mysqli_query($mysqli, "UPDATE users SET user_token = '$secret_sql' WHERE user_id = $session_user_id AND user_type = 2");
        require_once __DIR__ . '/../includes/security_sessions.php';
        userRevokeOtherLogins($mysqli, (int) $session_user_id, (int) ($_SESSION['sec_row'] ?? 0) ?: null, 'mfa_enabled');   // IT-DS-17, IT-DS-109
        unset($_SESSION['portal_mfa_secret']);

        logAction("Department Login", "Edit", "Department contact $session_contact_name enabled 2FA on their login", $session_client_id, $session_user_id);
        flash_alert("Two-factor authentication enabled");

        redirect(!empty($session_user_force_mfa) ? 'index.php' : 'profile.php');

    }

    flash_alert("Verification code invalid, please try again.", 'danger');
    redirect('profile.php');

}

if (isset($_POST['disable_portal_mfa'])) {

    validateCSRFToken($_POST['csrf_token']);

    if (!empty($session_user_force_mfa)) {
        flash_alert("Two-factor authentication is required for your login and cannot be turned off.", 'danger');
        redirect('profile.php');
    }

    // Turning it off needs the password again AND a current authenticator code, so neither a walk-up on an open session nor a stolen
    // session plus a guessed password can strip it. Attempts are throttled (IT-DS-104).
    require_once __DIR__ . '/../includes/portal_guard.php';
    require_once __DIR__ . '/../includes/security_crypto.php';
    require_once __DIR__ . '/../plugins/totp/totp.php';
    if (!portalReauthAllowed((int) $session_user_id)) {
        flash_alert("Too many attempts. Please wait a few minutes and try again.", 'danger');
        redirect('profile.php');
    }
    $pw_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_password, user_token FROM users WHERE user_id = $session_user_id AND user_type = 2"));
    $mfa_seed = $pw_row ? secUserTotpSecret($pw_row['user_token'] ?? '', (int) $session_user_id) : '';
    $mfa_code = trim((string) ($_POST['mfa_code'] ?? ''));
    $code_ok = $mfa_seed !== '' && strlen($mfa_code) === 6 && ctype_digit($mfa_code) && TokenAuth6238::verify($mfa_seed, $mfa_code);
    if (!$pw_row || !password_verify((string) ($_POST['current_password'] ?? ''), $pw_row['user_password']) || !$code_ok) {
        portalReauthFailed((int) $session_user_id, 'turning portal 2FA off');
        logAction("Department Login", "Edit", "Department contact $session_contact_name failed the password/code check to turn 2FA off", $session_client_id, $session_user_id);
        flash_alert("Password or code incorrect. Two-factor authentication was not changed.", 'danger');
        redirect('profile.php');
    }

    mysqli_query($mysqli, "UPDATE users SET user_token = NULL WHERE user_id = $session_user_id AND user_type = 2");
    require_once __DIR__ . '/../includes/security_sessions.php';
    userRevokeOtherLogins($mysqli, (int) $session_user_id, (int) ($_SESSION['sec_row'] ?? 0) ?: null, 'mfa_disabled');   // IT-DS-17

    logAction("Department Login", "Edit", "Department contact $session_contact_name disabled 2FA on their login", $session_client_id, $session_user_id);
    flash_alert("Two-factor authentication disabled", 'warning');

    redirect('profile.php');

}

if (isset($_POST['add_contact'])) {

    validateCSRFToken($_POST['csrf_token']);

    if ($session_contact_primary == 0 && !$session_contact_is_technical_contact) {
        logoutAuthorise();
        redirect("post.php?logout");
    }

    $contact_name = sanitizeInput($_POST['contact_name']);
    $contact_email = sanitizeInput($_POST['contact_email']);
    // Roles decide what the new person can see (billing pages, tickets, documents, other contacts): only the primary contact sets them.
    $contact_technical = $session_contact_primary == 1 ? intval($_POST['contact_technical'] ?? 0) : 0;
    $contact_billing = $session_contact_primary == 1 ? intval($_POST['contact_billing'] ?? 0) : 0;

    // flash_alert() text is printed as plain text, so show the name as typed (sanitizeInput() output carries SQL escapes)
    $contact_name_shown = strip_tags(trim((string) ($_POST['contact_name'] ?? '')));

    // A name and a real-looking email are both required. The browser checks this too, but a hand-made POST skips it.
    if ($contact_name === '' || !filter_var(trim((string) ($_POST['contact_email'] ?? '')), FILTER_VALIDATE_EMAIL)) {
        flash_alert("Please enter a name and a valid email address", 'danger');
        redirect('contact_add.php');
    }

    // The auth method is written straight into users.user_auth_method, which decides how the
    // account is allowed to log in, so it can't be free text off the wire - only the three values
    // the form actually offers ('' = no portal access). Reject anything else outright rather than
    // quietly falling back, so a legitimate submission is never silently changed.
    $contact_auth_method = sanitizeInput($_POST['contact_auth_method'] ?? '');
    if (!in_array($contact_auth_method, ['', 'local', 'azure'], true)) {
        flash_alert("Invalid portal authentication method", 'danger');
        redirect('contact_add.php');
    }

    // A login is portal access: only the primary contact may create one, whatever was posted.
    if ($session_contact_primary != 1) {
        $contact_auth_method = '';
    }

    // Check the email isn't already in use (by a login, or by another contact in this department)
    // One generic refusal for every collision (a login, a contact here, a contact in another department), so this is no
    // existence oracle and a portal user cannot claim an outside person's address (IT-DS-125).
    require_once __DIR__ . '/../includes/portal_guard.php';
    if (!portalEmailClaimable($mysqli, $contact_email)) {
        flash_alert("That email address cannot be used for a new contact. Please use a different one.", 'danger');
        redirect('contact_add.php');
    }

    // Create user account with rand password for the contact
    $contact_user_id = 0;
    if ($contact_name && $contact_email && $contact_auth_method) {

        $password_hash = secPasswordHash(randomString());

        mysqli_query($mysqli, "INSERT INTO users SET user_name = '$contact_name', user_email = '$contact_email', user_password = '$password_hash', user_auth_method = '$contact_auth_method', user_type = 2");

        $contact_user_id = mysqli_insert_id($mysqli);

    }

    // Create contact record
    mysqli_query($mysqli, "INSERT INTO contacts SET contact_name = '$contact_name', contact_email = '$contact_email', contact_billing = $contact_billing, contact_technical = $contact_technical, contact_client_id = $session_client_id, contact_user_id = $contact_user_id");

    $contact_id = mysqli_insert_id($mysqli);

    // Logging
    logAction("Contact", "Create", "Department contact $session_contact_name created contact $contact_name in the department portal", $session_client_id, $contact_id);

    customAction('contact_create', $contact_id);

    flash_alert("Contact $contact_name_shown created");

    redirect('contacts.php');

}

if (isset($_POST['edit_contact'])) {

    validateCSRFToken($_POST['csrf_token']);

    if ($session_contact_primary == 0 && !$session_contact_is_technical_contact) {
        logoutAuthorise();
        redirect("post.php?logout");
    }

    $contact_id = intval($_POST['contact_id']);
    $contact_name = sanitizeInput($_POST['contact_name']);
    $contact_email = sanitizeInput($_POST['contact_email']);
    $contact_technical = intval($_POST['contact_technical'] ?? 0);
    $contact_billing = intval($_POST['contact_billing'] ?? 0);
    $contact_name_shown = strip_tags(trim((string) ($_POST['contact_name'] ?? '')));

    if ($contact_name === '' || !filter_var(trim((string) ($_POST['contact_email'] ?? '')), FILTER_VALIDATE_EMAIL)) {
        flash_alert("Please enter a name and a valid email address", 'danger');
        redirect('contact_edit.php?id=' . $contact_id);
    }

    // The auth method is written straight into users.user_auth_method, which decides how the
    // account is allowed to log in, so it can't be free text off the wire - only the three values
    // the form actually offers ('' = no portal access). Reject anything else outright rather than
    // quietly falling back, which would strip portal access off a working account.
    $contact_auth_method = sanitizeInput($_POST['contact_auth_method'] ?? '');
    if (!in_array($contact_auth_method, ['', 'local', 'azure'], true)) {
        flash_alert("Invalid portal authentication method", 'danger');
        redirect('contact_edit.php?id=' . $contact_id);
    }

    // Get the existing contact_user_id - we look it up ourselves so the user can't just overwrite
    // random users. The contact_primary = 0 / contact_archived_at guards match the UPDATE below:
    // without them $contact_user_id could resolve to the PRIMARY contact's user and the UPDATE
    // users further down (which has no primary guard of its own) would hand this contact the
    // primary's login identity - rewrite user_email, force user_auth_method = 'local', then pull a
    // password reset (client/login_reset.php matches on exactly those two fields) and own the
    // primary account. contact_edit.php only hides the Save button for these cases; the rule has
    // to be enforced here, since the button is not what stops a hand-crafted POST.
    $sql = mysqli_query($mysqli,"SELECT contact_user_id, contact_email, contact_technical, contact_billing, user_auth_method, user_type, user_role_id FROM contacts LEFT JOIN users ON user_id = contact_user_id WHERE contact_id = $contact_id AND contact_client_id = $session_client_id AND contact_archived_at IS NULL AND contact_primary = 0 LIMIT 1");
    $row = mysqli_fetch_assoc($sql);

    // A login that holds an agent role (user_role_id > 0) or is not a plain portal login is staff, not a customer: the portal never edits
    // it at all, so the primary contact cannot rewrite its email/auth method, pull a reset and take over an account that reaches /agent/
    // modules (IT-DS-26, the gap left by IT-INJ-1). Role changes are admin-only and are not part of this form.
    require_once __DIR__ . '/../includes/portal_guard.php';
    if ($row && portalLoginIsStaff($row)) {
        logAction("Department Login", "Edit", "Department contact $session_contact_name tried to edit a contact whose login holds a staff role (refused)", $session_client_id, $contact_id);
        flash_alert("You cannot edit that contact", 'danger');
        redirect('contacts.php');
    }

    // Reject anything the form would not have offered a Save button for: a contact that isn't ours,
    // is archived, or is the primary - and the editor's own contact, because self-editing here is
    // how a plain contact would tick Billing/Technical on their own row and grant themselves the
    // billing pages. Editing OTHER contacts is untouched, including for the primary contact.
    if (!$row || $contact_id === $session_contact_id) {
        flash_alert("You cannot edit that contact", 'danger');
        redirect('contacts.php');
    }

    $contact_user_id = intval($row['contact_user_id']);

    // Login identity (email, auth method, the login row itself) is account-takeover material: changing a
    // peer's login email lets the new address pull a password reset (client/login_reset.php) and own that
    // account. Only the department's primary contact may change it. Any other (technical) contact can still
    // edit the person's name, but the email, auth method and Billing/Technical flags stay exactly as
    // stored whatever was posted, and the users row is never written.
    // ASSUMPTION: a login row (users.user_id) is not shared across departments - one login belongs to exactly one
    // contact. The same-department rule is enforced through the contact (contact_client_id = session department), so
    // if two contacts of different departments ever pointed at the same user_id, editing one would also rewrite the
    // login the other department uses. Nothing in the app creates that state; there is no guard for it here.
    $can_edit_login = ($session_contact_primary == 1);
    if (!$can_edit_login) {
        $contact_email = sanitizeInput($row['contact_email']);
        $contact_auth_method = sanitizeInput($row['user_auth_method'] ?? '');
        $contact_technical = intval($row['contact_technical']);
        $contact_billing = intval($row['contact_billing']);
    }

    // Check the email isn't already in use (same generic refusal and cross-department rule as add_contact: IT-DS-125)
    if ($can_edit_login && $contact_email !== sanitizeInput($row['contact_email']) && !portalEmailClaimable($mysqli, $contact_email, $contact_id, $contact_user_id)) {
        flash_alert("That email address cannot be used for this contact. Please use a different one.", 'danger');
        redirect('contact_edit.php?id=' . $contact_id);
    }

    // Update Existing User
    // Belt and braces on top of the scoped lookup above: this statement rewrites the login identity
    // (user_email / user_auth_method), so it also refuses to touch an agent account (user_type 2 is
    // a portal contact) or the editor's own user row, whatever contact_user_id happens to hold.
    if (!$can_edit_login) {
        // Non-primary editor: no write to the users table at all (see above).
    } elseif ($contact_user_id > 0) {
        // user_role_id = 0: belt and braces for the staff-role refusal above (never touch a login that holds an agent role).
        // The reset token is cleared first (SET is evaluated left to right) when the login identity changes, so a link issued for the old identity dies.
        mysqli_query($mysqli, "UPDATE users SET user_password_reset_token = IF(user_email != '$contact_email' OR user_auth_method != '$contact_auth_method', NULL, user_password_reset_token), user_name = '$contact_name', user_email = '$contact_email', user_auth_method = '$contact_auth_method' WHERE user_id = $contact_user_id AND user_type = 2 AND user_role_id = 0 AND user_id != $session_user_id");

    // Else, create New User
    } elseif ($contact_user_id == 0 && $contact_name && $contact_email && $contact_auth_method) {   // primary only (see above)
        $password_hash = secPasswordHash(randomString());
        mysqli_query($mysqli, "INSERT INTO users SET user_name = '$contact_name', user_email = '$contact_email', user_password = '$password_hash', user_auth_method = '$contact_auth_method', user_type = 2");

        $contact_user_id = mysqli_insert_id($mysqli);
    }

    // Update contact
    mysqli_query($mysqli, "UPDATE contacts SET contact_name = '$contact_name', contact_email = '$contact_email', contact_billing = $contact_billing, contact_technical = $contact_technical, contact_user_id = $contact_user_id WHERE contact_id = $contact_id AND contact_client_id = $session_client_id AND contact_archived_at IS NULL AND contact_primary = 0");

    logAction("Contact", "Edit", "Department contact $session_contact_name edited contact $contact_name in the department portal", $session_client_id, $contact_id);

    flash_alert("Contact $contact_name_shown updated");

    redirect('contacts.php');

    customAction('contact_update', $contact_id);

}
if (isset($_POST['client_add_document'])) {

    validateCSRFToken($_POST['csrf_token']);

    // Permission check - only primary or technical contacts can create documents
    if ($session_contact_primary == 0 && !$session_contact_is_technical_contact) {
        logoutAuthorise();
        redirect("post.php?logout");
    }

    $document_name = sanitizeInput($_POST['document_name']);
    $document_description = sanitizeInput($_POST['document_description']);
    $document_content_raw = sanitizeInput($document_name . " " . strip_tags($_POST['document_content']));
    $document_name_shown = strip_tags(trim((string) ($_POST['document_name'] ?? '')));

    // The box is plain text. Without markup, keep its line breaks (otherwise the whole text runs together on one line).
    if ($_POST['document_content'] === strip_tags($_POST['document_content'])) {
        $_POST['document_content'] = '<p>' . nl2br(htmlspecialchars($_POST['document_content'], ENT_QUOTES, 'UTF-8')) . '</p>';
    }

    // Never store a contact's raw HTML: purify it and drop external resources, so an agent exporting this document to PDF cannot be made
    // to fetch attacker-chosen URLs from the server (IT-DS-6).
    require_once __DIR__ . '/../includes/portal_guard.php';
    $_POST['document_content'] = portalPurifyDocument((string) $_POST['document_content']);

    // Create document
    mysqli_query($mysqli, "INSERT INTO documents SET
        document_name = '$document_name',
        document_description = '$document_description',
        document_content = '',
        document_content_raw = '$document_content_raw',
        document_client_visible = 1,
        document_client_id = $session_client_id,
        document_created_by = $session_user_id");

    $document_id = mysqli_insert_id($mysqli);

    $processed_content = mysqli_escape_string(
        $mysqli,
        saveBase64Images(
            $_POST['document_content'],
            $_SERVER['DOCUMENT_ROOT'] . "/uploads/documents/",
            "uploads/documents/",
            $document_id
        )
    );

    // Document update content
    mysqli_query($mysqli,"UPDATE documents SET document_content = '$processed_content' WHERE document_id = $document_id");

    logAction("Document", "Create", "Department contact $session_contact_name created document $document_name", $session_client_id, $document_id);

    flash_alert("Document $document_name_shown created successfully");

    redirect('documents.php');

}

if (isset($_POST['client_upload_document'])) {

    validateCSRFToken($_POST['csrf_token']);

    // Permission check - only primary or technical contacts can upload documents
    if ($session_contact_primary == 0 && !$session_contact_is_technical_contact) {
        logoutAuthorise();
        redirect("post.php?logout");
    }

    $document_name = sanitizeInput($_POST['document_name']);
    $document_description = sanitizeInput($_POST['document_description']);
    $client_dir = "../uploads/clients/$session_client_id";

    // Create client directory if it doesn't exist
    if (!is_dir($client_dir)) {
        mkdir($client_dir, 0755, true);
    }
    uploadFolderGuard($client_dir);

    // Allowed file extensions for documents
    $allowedExtensions = ['pdf', 'doc', 'docx', 'txt', 'md', 'odt', 'rtf'];

    // Check if file was uploaded
    if (isset($_FILES['document_file']) && $_FILES['document_file']['error'] == 0) {

        // Validate and get a safe file reference name
        if ($file_reference_name = checkFileUpload($_FILES['document_file'], $allowedExtensions)) {

            $file_tmp_path = $_FILES['document_file']['tmp_name'];
            $file_name = sanitizeInput($_FILES['document_file']['name']);
            $extParts = explode('.', $file_name);
            $file_extension = strtolower(end($extParts));
            $file_mime_type = sanitizeInput($_FILES['document_file']['type']);
            $file_size = intval($_FILES['document_file']['size']);

            // Define destination path and move the uploaded file
            $dest_path = $client_dir . "/" . $file_reference_name;

            if (move_uploaded_file($file_tmp_path, $dest_path)) {

                // Create document entry
                $document_content = "<p>Uploaded file: <strong>$file_name</strong></p><p>$document_description</p>";
                $document_content_raw = "$document_name $file_name $document_description";

                mysqli_query($mysqli, "INSERT INTO documents SET
                    document_name = '$document_name',
                    document_description = '$document_description',
                    document_content = '$document_content',
                    document_content_raw = '$document_content_raw',
                    document_client_visible = 1,
                    document_client_id = $session_client_id,
                    document_created_by = $session_user_id");

                $document_id = mysqli_insert_id($mysqli);

                // Create file entry
                mysqli_query($mysqli, "INSERT INTO files SET
                    file_reference_name = '$file_reference_name',
                    file_name = '$file_name',
                    file_description = 'Attached to document: $document_name',
                    file_ext = '$file_extension',
                    file_mime_type = '$file_mime_type',
                    file_size = $file_size,
                    file_created_by = $session_contact_id,
                    file_client_id = $session_client_id");

                $file_id = mysqli_insert_id($mysqli);

                // Link file to document
                mysqli_query($mysqli, "INSERT INTO document_files SET document_id = $document_id, file_id = $file_id");

                logAction("Document", "Upload", "Department contact $session_contact_name uploaded document $document_name with file $file_name", $session_client_id, $document_id);

                flash_alert("Document " . strip_tags(trim((string) ($_POST['document_name'] ?? ''))) . " uploaded successfully");

            } else {
                flash_alert('Error uploading file. Please try again.', 'danger');
            }

        } else {
            flash_alert('That file type is not allowed. Please upload a PDF, Word document, text, Markdown, OpenDocument or RTF file.', 'danger');
        }

    } else {
        flash_alert('Please choose a file to upload.', 'danger');
    }

    redirect('documents.php');
}

if (isset($_GET['client_serve_contract_doc'])) {
    validateCSRFToken($_GET['csrf_token']);
    // Same role gate as the Contracts page that lists these documents (client/contracts.php), and the same archived filter (IT-DS-126).
    if ($session_contact_primary == 0 && !$session_contact_is_technical_contact) {
        http_response_code(403); exit('Access denied');
    }
    $doc_id = intval($_GET['client_serve_contract_doc']);
    $doc = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT d.*, c.contract_client_id FROM contract_documents d
         JOIN contracts c ON d.doc_contract_id = c.contract_id
         WHERE d.doc_id = $doc_id AND c.contract_archived_at IS NULL LIMIT 1"
    ));
    if (!$doc || intval($doc['contract_client_id']) !== intval($session_client_id)) {
        http_response_code(403); exit('Access denied');
    }
    // basename(): same guard agent/post/contract.php's serve_contract_document applies to this identical
    // doc_filename column - it's always server-generated today, but a row is not a trust boundary.
    $path = $_SERVER['DOCUMENT_ROOT'] . "/uploads/contracts/" . intval($doc['doc_contract_id']) . "/" . basename((string) $doc['doc_filename']);
    if (!is_file($path)) { http_response_code(404); exit('File not found'); }
    $safe = preg_replace('/[^\w.\-]/', '_', $doc['doc_original_name']);
    header('Content-Type: ' . $doc['doc_mime_type']);
    header('Content-Disposition: inline; filename="' . $safe . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}


// Service catalog: a manager (requester_manager approver) approves or rejects a request from "My approvals".
// Scoped to the logged-in contact AND their department: decide() only acts on a pending row of the request's current
// step that belongs to this contact, so a guessed request id does nothing.
if (isset($_POST['catalog_decide'])) {

    validateCSRFToken($_POST['csrf_token']);

    require_once $_SERVER['DOCUMENT_ROOT'] . '/src/ITSM/ServiceCatalogService.php';
    $catalog_service = new \ITFlow\ITSM\ServiceCatalogService($mysqli);

    $request_id = intval($_POST['request_id'] ?? 0);
    $approve = ($_POST['decision'] ?? '') === 'approve';
    $comment = trim((string) ($_POST['comment'] ?? ''));

    if (!$approve && $comment === '') {
        flash_alert('Please give a reason when rejecting a request', 'danger');
        redirect('my_approvals.php');
    }

    $result = $catalog_service->decide($request_id, null, $session_contact_id, $approve, $comment, false, $session_client_id);

    if ($result['ok']) {
        logAction("Service Catalog", $approve ? "Approve" : "Reject", "$session_contact_name " . ($approve ? 'approved' : 'rejected') . " catalog request $request_id from the department portal", $session_client_id, $request_id);
        flash_alert($approve ? 'Request approved' : 'Request rejected');
    } else {
        flash_alert($result['error'], 'danger');
    }

    redirect('my_approvals.php');

}
