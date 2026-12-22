<?php

/*
 * RivetIT - GET/POST request handler for client tickets
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/sla_functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/ticket_category_rules.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/redis_functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/ai_functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/ticket_automation_dispatch.php';
require_once __DIR__ . '/../../includes/project_tasks.php';   // IT-RT3-TICKET-TASKS: ticketTasksPurge()

if (isset($_POST['add_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $client_id = intval($_POST['client_id']);
    $assigned_to = resolveTicketAssignee(intval($_POST['assigned_to']));
    $ticket_status = resolveTicketCreationStatus($assigned_to);
    $contact_id = intval($_POST['contact_id']);
    $category_id = resolveTicketCategory(intval($_POST['category_id']));
    $subject = sanitizeInput($_POST['subject']);
    $priority = sanitizeInput($_POST['priority']);
    $delivery_method = in_array($_POST['delivery_method'] ?? '', ['Remote', 'Onsite'], true) ? $_POST['delivery_method'] : null;
    $details = mysqli_real_escape_string($mysqli, $_POST['details']);
    $vendor_ticket_number = sanitizeInput($_POST['vendor_ticket_number']);
    $vendor_id = intval($_POST['vendor_id']);
    $asset_id = intval($_POST['asset_id']);
    $location_id = intval($_POST['location_id']);
    $project_id = intval($_POST['project_id'] ?? 0);
    $use_primary_contact = intval($_POST['use_primary_contact'] ?? 0);
    $ticket_template_id = intval($_POST['ticket_template_id']);
    // Validate/clean due field
    $dueInput = $_POST['due'] ?? null;
    if ($dueInput === null || trim($dueInput) === '') {
        $due = 'NULL'; // prepare as SQL-safe string
    } else {
        $d = DateTime::createFromFormat('Y-m-d\TH:i', $dueInput); // for <input type="datetime-local">
        if ($d !== false) {
            $due = "'" . $d->format('Y-m-d H:i:s') . "'"; // wrap in quotes for SQL
        } else {
            $due = 'NULL'; // fallback if invalid
        }
    }

    enforceClientAccess();

    // The contact / asset / location / vendor must belong to this ticket's department
    // IR18: the additional assets and the project are department-scoped too
    if ($bad_ref = ticketReferenceOutsideClient($client_id, $contact_id, $asset_id, $location_id, $vendor_id, array_map('intval', (array) ($_POST['additional_assets'] ?? [])))) {
        flash_alert("That $bad_ref does not belong to this department", 'error');
        redirect();
    }
    if (ticketProjectOutsideClient($mysqli, $client_id, $project_id)) {
        flash_alert("That project does not belong to this department", 'error');
        redirect();
    }
    // Tenant isolation: the department's own vendors and shared central vendors only (includes/vendor_sharing.php)
    enforceVendorAssignable($vendor_id, $client_id);

    // Raised from Request Something? Re-read the active item and validate its request form BEFORE a ticket number is used.
    // Items with no form and no approval add nothing here (the ticket is just remembered as coming from the item).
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
                flash_alert(implode('<br>', array_map('nullable_htmlentities', $catalog_check['errors'])), 'danger');
                redirect();
            }
            $catalog_values = $catalog_check['values'];
        }
    }
    $catalog_item_sql = $catalog_item ? $catalog_item_id : 'NULL';

    // Add the primary contact as the ticket contact if "Use primary contact" is checked
    if ($use_primary_contact == 1) {
        $sql = mysqli_query($mysqli, "SELECT contact_id FROM contacts WHERE contact_client_id = $client_id AND contact_primary = 1");
        $row = mysqli_fetch_assoc($sql);
        $contact_id = intval($row['contact_id']);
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

    // Sanitize Config Vars from get_settings.php and Session Vars from check_login.php
    $config_ticket_prefix = sanitizeInput($config_ticket_prefix);
    $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
    $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
    $config_base_url = sanitizeInput($config_base_url);

    //Generate a unique URL key for clients to access
    $url_key = randomString(32);

    // SLA: calculate response/resolution deadlines from linked contract
    $contract_id = intval($_POST['contract_id'] ?? 0);
    $sla_response_due = 'NULL';
    $sla_resolution_due = 'NULL';
    if ($contract_id > 0) {
        $sql_ct = mysqli_query($mysqli, "SELECT * FROM contracts WHERE contract_id = $contract_id AND contract_client_id = $client_id LIMIT 1");
        if ($ct = mysqli_fetch_assoc($sql_ct)) {
            $p = strtolower($priority);
            $r_hours  = $p === 'low' ? intval($ct['contract_sla_low_response_time'])    : ($p === 'medium' ? intval($ct['contract_sla_medium_response_time'])    : intval($ct['contract_sla_high_response_time']));
            $res_hours= $p === 'low' ? intval($ct['contract_sla_low_resolution_time'])  : ($p === 'medium' ? intval($ct['contract_sla_medium_resolution_time'])  : intval($ct['contract_sla_high_resolution_time']));
            if ($r_hours > 0)   $sla_response_due   = "'" . date('Y-m-d H:i:s', strtotime("+{$r_hours} hours"))   . "'";
            if ($res_hours > 0) $sla_resolution_due = "'" . date('Y-m-d H:i:s', strtotime("+{$res_hours} hours")) . "'";
        }
    }
    $contract_id_sql = $contract_id > 0 ? $contract_id : 'NULL';
    $delivery_method_sql = $delivery_method !== null ? "'" . mysqli_real_escape_string($mysqli, $delivery_method) . "'" : 'NULL';

    mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$config_ticket_prefix', ticket_number = $ticket_number, ticket_source = 'Agent', ticket_category = $category_id, ticket_subject = '$subject', ticket_details = '$details', ticket_priority = '$priority', ticket_status = '$ticket_status', ticket_vendor_ticket_number = '$vendor_ticket_number', ticket_vendor_id = $vendor_id, ticket_location_id = $location_id, ticket_asset_id = $asset_id, ticket_created_by = $session_user_id, ticket_assigned_to = $assigned_to, ticket_contact_id = $contact_id, ticket_url_key = '$url_key', ticket_due_at = $due, ticket_client_id = $client_id, ticket_project_id = $project_id, ticket_contract_id = $contract_id_sql, ticket_sla_response_due = $sla_response_due, ticket_sla_resolution_due = $sla_resolution_due, ticket_delivery_method = $delivery_method_sql, ticket_catalog_item_id = $catalog_item_sql");

    $ticket_id = mysqli_insert_id($mysqli);

    // Per-category SLA-exempt / Non-billable (DB 2.6.205): no SLA and billable = 0 for a ticket in such a category. Before the SLA engine runs below.
    ticketCategoryApplyOnCreate($mysqli, $ticket_id, $category_id);

    // Store the request form and, when the item needs approval, hold the ticket and ask the first approvers.
    if ($catalog_item && $catalog_service->hasRequestFlow($catalog_item)) {
        $catalog_service->submit($catalog_item, $ticket_id, $client_id, $contact_id, $session_user_id, $catalog_values);
    }

    /* "Create Ticket" from a project task (project_details.php's task rows) rides
       in as source_task_id on the exact same add_ticket submit every other new
       ticket uses - there is no separate handler for it. Re-validated here rather
       than trusted from the form: the task must actually belong to THIS ticket's
       project (task_project_id = $project_id, the value that just went into the
       INSERT above, not whatever a crafted request might also send) and must not
       already have a different ticket recorded against it - a task can spawn at
       most one ticket. Either condition failing is a silent no-op: the ticket
       still gets created either way, this only skips writing the back-reference,
       exactly like every other optional field in this handler. */
    $source_task_id = intval($_POST['source_task_id'] ?? 0);
    if ($source_task_id > 0) {
        mysqli_query(
            $mysqli,
            "UPDATE tasks SET task_created_ticket_id = $ticket_id
             WHERE task_id = $source_task_id
               AND task_project_id = $project_id
               AND (task_created_ticket_id IS NULL OR task_created_ticket_id = 0)"
        );
    }

    // Apply the SLA engine (policy-aware; falls back to the legacy contract-hour
    // values just inserted when no policy target applies).
    recalculateTicketSla($mysqli, $ticket_id);

    // Run ticket_created automation rules (fire-and-forget; never blocks/fails insert)
    runTicketCreatedAutomation($mysqli, $ticket_id);

    // Notify the assigned agent of the new ticket
    if ($assigned_to != 0 && $assigned_to != $session_user_id) {
        $client_uri = $client_id ? "&client_id=$client_id" : '';
        notifyUser($assigned_to, 'Ticket', "New ticket $config_ticket_prefix$ticket_number - $subject has been assigned to you by $session_name", "/agent/ticket.php?ticket_id=$ticket_id$client_uri", $client_id, $ticket_id);
    }

    // Add Tasks from Template if Template was selected
    if($ticket_template_id) {
        // Get Associated Tasks from the ticket template
        $sql_task_templates = mysqli_query($mysqli, "SELECT * FROM task_templates WHERE task_template_ticket_template_id = $ticket_template_id");

        if (mysqli_num_rows($sql_task_templates) > 0) {
            while ($row = mysqli_fetch_assoc($sql_task_templates)) {
                $task_order = intval($row['task_template_order']);
                $task_name = sanitizeInput($row['task_template_name']);
                $task_completion_estimate = intval($row['task_template_completion_estimate']);

                mysqli_query($mysqli,"INSERT INTO tasks SET task_name = '$task_name', task_order = $task_order, task_completion_estimate = $task_completion_estimate, task_ticket_id = $ticket_id");
            }
        }
    }

    // A ticket template can carry a worksheet: attach it to the new ticket (Administration > Ticket Templates).
    if ($ticket_template_id && mysqli_num_rows(mysqli_query($mysqli, "SHOW COLUMNS FROM `ticket_templates` LIKE 'ticket_template_worksheet_id'")) > 0) {
        $ws_row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT ticket_template_worksheet_id FROM ticket_templates WHERE ticket_template_id = $ticket_template_id"));
        $ws_template_id = intval($ws_row[0] ?? 0);
        if ($ws_template_id > 0 && mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM worksheet_templates WHERE worksheet_template_id = $ws_template_id AND worksheet_template_archived_at IS NULL"))) {
            mysqli_query($mysqli, "INSERT INTO ticket_worksheets SET worksheet_ticket_id = $ticket_id, worksheet_template_id = $ws_template_id, worksheet_is_outtake = 0, worksheet_created_by = " . intval($session_user_id));
        }
    }

    // Add Watchers
    if (isset($_POST['watchers'])) {
        foreach ($_POST['watchers'] as $watcher) {
            $watcher_email = sanitizeInput($watcher);
            mysqli_query($mysqli, "INSERT INTO ticket_watchers SET watcher_email = '$watcher_email', watcher_ticket_id = $ticket_id");
        }
    }

    // Add Additional Assets
    if (isset($_POST['additional_assets'])) {
        foreach ($_POST['additional_assets'] as $additional_asset) {
            $additional_asset_id = intval($additional_asset);
            mysqli_query($mysqli, "INSERT INTO ticket_assets SET ticket_id = $ticket_id, asset_id = $additional_asset_id");
        }
    }

    // E-mail client
    if ((!empty($config_smtp_host) || !empty($config_smtp_provider)) && $config_ticket_client_general_notifications == 1) {

        // Get contact/ticket details
        $sql = mysqli_query($mysqli, "SELECT contact_name, contact_email, ticket_prefix, ticket_number, ticket_category, ticket_subject, ticket_details, ticket_priority, ticket_status, ticket_created_by, ticket_assigned_to, ticket_client_id FROM tickets
              LEFT JOIN clients ON ticket_client_id = client_id
              LEFT JOIN contacts ON ticket_contact_id = contact_id
              WHERE ticket_id = $ticket_id");
        $row = mysqli_fetch_assoc($sql);

        $contact_name = sanitizeInput($row['contact_name']);
        $contact_email = sanitizeInput($row['contact_email']);
        $ticket_prefix = sanitizeInput($row['ticket_prefix']);
        $ticket_number = intval($row['ticket_number']);
        $ticket_category = sanitizeInput($row['ticket_category']);
        $ticket_subject = sanitizeInput($row['ticket_subject']);
        $ticket_details = mysqli_escape_string($mysqli, $row['ticket_details']);
        $ticket_priority = sanitizeInput($row['ticket_priority']);
        $ticket_status = sanitizeInput($row['ticket_status']);
        $ticket_status_name = sanitizeInput(getTicketStatusName($row['ticket_status']));
        $client_id = intval($row['ticket_client_id']);
        $ticket_created_by = intval($row['ticket_created_by']);
        $ticket_assigned_to = intval($row['ticket_assigned_to']);

        // Get Company Phone Number
        $sql = mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies WHERE company_id = 1");
        $row = mysqli_fetch_assoc($sql);
        $company_name = sanitizeInput($row['company_name']);
        $company_phone = sanitizeInput(formatPhoneNumber($row['company_phone'], $row['company_phone_country_code']));

        // EMAILING

        $ticket_from = resolveTicketFromIdentity($ticket_id);
        $mt = renderMailTemplate($mysqli, 'ticket_created', [
            'contact_name' => $contact_name, 'ticket_number' => "$ticket_prefix$ticket_number", 'subject' => $ticket_subject,
            'status' => 'Open', 'portal_link' => "https://$config_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=$url_key",
            'company_name' => $company_name, 'company_phone' => $company_phone, 'from_email' => $config_ticket_from_email,
            'ticket_details' => $ticket_details,
        ]);

        if ($mt !== null) {
            $subject = $mt['subject'];
            $body = $mt['body'];

            // Verify contact email is valid
            if (filter_var($contact_email, FILTER_VALIDATE_EMAIL)) {

                // Email Ticket Contact
                // Queue Mail
                $data = [];

                $data[] = [
                    'from' => $ticket_from['email'],
                    'from_name' => $ticket_from['name'],
                    'recipient' => $contact_email,
                    'recipient_name' => $contact_name,
                    'subject' => $subject,
                    'body' => $body
                ];
            }

            // Also Email all the watchers
            $sql_watchers = mysqli_query($mysqli, "SELECT watcher_email FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");
            $body .= "<br><br>----------------------------------------<br>YOU HAVE BEEN ADDED AS A COLLABORATOR FOR THIS TICKET";
            while ($row = mysqli_fetch_assoc($sql_watchers)) {
                $watcher_email = sanitizeInput($row['watcher_email']);

                // Queue Mail
                $data[] = [
                    'from' => $ticket_from['email'],
                    'from_name' => $ticket_from['name'],
                    'recipient' => $watcher_email,
                    'recipient_name' => $watcher_email,
                    'subject' => $subject,
                    'body' => $body
                ];
            }
            addToMailQueue($data);
        }

        // END EMAILING

    }

    // Custom action/notif handler
    customAction('ticket_create', $ticket_id);

    logAction("Ticket", "Create", "$session_name created ticket $config_ticket_prefix$ticket_number - $subject", $client_id, $ticket_id);
    queueWebhookEvent('ticket.created', getWebhookTicketPayload($ticket_id));

    flash_alert("Ticket <strong>$config_ticket_prefix$ticket_number</strong> created");

    redirect("ticket.php?client_id=$client_id&ticket_id=$ticket_id");

}

if (isset($_POST['edit_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    // IT-RT8: a field the form did not send keeps its value (the form of a global ticket has no contact, vendor, asset, location or assignment fields: saving it
    // wiped them all, and the additional assets with them). The full form always sends contact_id.
    $full_ticket_form = array_key_exists('contact_id', $_POST);
    $cur_t = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_contact_id, ticket_assigned_to, ticket_category, ticket_vendor_id, ticket_vendor_ticket_number, ticket_asset_id, ticket_location_id FROM tickets WHERE ticket_id = $ticket_id LIMIT 1")) ?: [];
    // IT-RT9: remember which references the form really SENT; only those are judged against the department below (a kept value the form never showed can be stale:
    // a deleted vendor, an asset an RMM sync moved into a department, a location that moved, and the user could not see or fix it)
    $sent_ref = ['contact' => array_key_exists('contact_id', $_POST), 'asset' => array_key_exists('asset_id', $_POST), 'location' => array_key_exists('location_id', $_POST), 'vendor' => array_key_exists('vendor_id', $_POST)];
    $_POST['contact_id'] ??= intval($cur_t['ticket_contact_id'] ?? 0);
    $_POST['assigned_to'] ??= intval($cur_t['ticket_assigned_to'] ?? 0);
    $_POST['category_id'] ??= intval($cur_t['ticket_category'] ?? 0);
    // IT-RT12: the Edit form offers a linked location / vendor of another department only as the sentinel "keep" (its name is not shown); an id equal to the current link is the
    // same thing and is not judged again (the ticket already had it). Only a CHANGED value is checked against the department.
    foreach (['vendor_id' => 'ticket_vendor_id', 'location_id' => 'ticket_location_id'] as $post_key => $cur_col) {
        if (array_key_exists($post_key, $_POST) && ($_POST[$post_key] === 'keep' || (intval($_POST[$post_key]) > 0 && intval($_POST[$post_key]) === intval($cur_t[$cur_col] ?? 0)))) {
            $_POST[$post_key] = intval($cur_t[$cur_col] ?? 0);
            $sent_ref[$post_key === 'vendor_id' ? 'vendor' : 'location'] = false;
        }
    }
    $_POST['vendor_id'] ??= intval($cur_t['ticket_vendor_id'] ?? 0);
    $_POST['vendor_ticket_number'] ??= (string) ($cur_t['ticket_vendor_ticket_number'] ?? '');
    $_POST['asset_id'] ??= intval($cur_t['ticket_asset_id'] ?? 0);
    $_POST['location_id'] ??= intval($cur_t['ticket_location_id'] ?? 0);
    $contact_id = intval($_POST['contact_id']);
    $assigned_to = intval($_POST['assigned_to']);
    $notify = intval($_POST['contact_notify'] ?? 0);
    $category_id = intval($_POST['category_id']);
    $ticket_subject = sanitizeInput($_POST['subject']);
    $ticket_priority = sanitizeInput($_POST['priority']);
    $details = mysqli_real_escape_string($mysqli, $_POST['details']);
    $vendor_ticket_number = sanitizeInput($_POST['vendor_ticket_number']);
    $vendor_id = intval($_POST['vendor_id']);
    $asset_id = intval($_POST['asset_id']);
    $location_id = intval($_POST['location_id']);
    // IT-RT6: the project link is kept unless the form says otherwise (a global ticket's form has no project field, and a ticket linked into another department's
    // project used to lose the link on every save: the posted 0 was read as "none")
    $current_project_id = intval(getFieldById('tickets', $ticket_id, 'ticket_project_id'));
    // IT-RT10: the edit form posts the sentinel "keep" for a linked project the user may not name (its id is not put in the page): the current link stays
    $project_id = array_key_exists('project_id', $_POST) && $_POST['project_id'] !== 'keep' ? intval($_POST['project_id']) : $current_project_id;
    // Validate/clean due field
    $dueInput = $_POST['due'] ?? null;
    if ($dueInput === null || trim($dueInput) === '') {
        $due = 'NULL'; // prepare as SQL-safe string
    } else {
        $d = DateTime::createFromFormat('Y-m-d\TH:i', $dueInput); // for <input type="datetime-local">
        if ($d !== false) {
            $due = "'" . $d->format('Y-m-d H:i:s') . "'"; // wrap in quotes for SQL
        } else {
            $due = 'NULL'; // fallback if invalid
        }
    }

    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    // The contact / asset / location / vendor must belong to this ticket's department
    // IR18: the additional assets and the project are department-scoped too
    if ($bad_ref = ticketReferenceOutsideClient($client_id, $sent_ref['contact'] ? $contact_id : 0, $sent_ref['asset'] ? $asset_id : 0, $sent_ref['location'] ? $location_id : 0, $sent_ref['vendor'] ? $vendor_id : 0, array_map('intval', (array) ($_POST['additional_assets'] ?? [])))) {
        flash_alert("That $bad_ref does not belong to this ticket's department", 'error');
        redirect();
    }
    if ($project_id !== $current_project_id && ticketProjectOutsideClient($mysqli, $client_id, $project_id)) {   // IT-RT6: an unchanged link is not re-judged
        flash_alert("That project does not belong to this ticket's department", 'error');
        redirect();
    }
    if ($project_id !== $current_project_id && ticketMoveOutOfProjectBlocked($mysqli, $ticket_id, $project_id)) {   // IT-RT8: not out of a project of a department this user cannot reach
        flash_alert("That ticket is in a project of a department you cannot access", 'error');
        redirect();
    }
    // A vendor already on the ticket keeps saving (history, a vendor since un-shared); a changed one must be assignable to the ticket's department.
    enforceVendorAssignable($vendor_id, $client_id, intval(getFieldById('tickets', $ticket_id, 'ticket_vendor_id')));

    // Per-category SLA-exempt / Non-billable (DB 2.6.205): snapshot the OLD category/billable state before the UPDATE.
    $old_ticket_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_category, ticket_billable" . (ticketBillableOverrideColumnExists($mysqli) ? ", ticket_billable_overridden" : "") . " FROM tickets WHERE ticket_id = $ticket_id LIMIT 1"));
    $old_category_id = intval($old_ticket_row['ticket_category'] ?? 0);
    $old_billable = intval($old_ticket_row['ticket_billable'] ?? 0);
    $old_billable_overridden = intval($old_ticket_row['ticket_billable_overridden'] ?? 0);

    // IT-DS-twin-R14: a different contact must not keep the previous contact's emailed guest link
    $previous_contact_id = intval(getFieldById('tickets', $ticket_id, 'ticket_contact_id'));
    // IT-RT16: the edit form lists only ACTIVE contacts, so a ticket whose contact was archived re-posts contact 0: that is "no change", not a contact change (every level-2 save of
    // the ticket was refused as a re-addressing while an approval was pending). The archived contact stays linked.
    if ($contact_id === 0 && $previous_contact_id > 0 && mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM contacts WHERE contact_id = $previous_contact_id AND contact_archived_at IS NOT NULL LIMIT 1"))) {
        $contact_id = $previous_contact_id;
    }
    // IT-RT15: THE sign-off rule (approvalGateLockedFor): below level 3 the ticket's contact does not change while the ticket has a pending client approval
    if ($previous_contact_id !== $contact_id && approvalGateLockedFor($mysqli, ['ticket' => $ticket_id])) {
        approvalGateDeny("change the contact of ticket #$ticket_id", intval(getFieldById('tickets', $ticket_id, 'ticket_client_id')), $ticket_id);
    }
    // IT-RT19: below level 3, pointing a ticket that has a client approval at a contact no level-3 user vetted (the 'any' recipient) is a level-3 action
    if (approvalTicketContactSetDenied($mysqli, $ticket_id, $previous_contact_id, $contact_id, lookupUserPermission('module_support'))) {
        approvalGateDeny("set the contact of ticket #$ticket_id to a contact no level-3 user has vetted", intval(getFieldById('tickets', $ticket_id, 'ticket_client_id')), $ticket_id, 'Ticket', false, 'that contact\'s e-mail address was never checked by a level-3 user');
    }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_category = $category_id, ticket_subject = '$ticket_subject', ticket_priority = '$ticket_priority', ticket_details = '$details', ticket_due_at = $due, ticket_vendor_ticket_number = '$vendor_ticket_number', ticket_contact_id = $contact_id, ticket_assigned_to = $assigned_to, ticket_vendor_id = $vendor_id, ticket_location_id = $location_id, ticket_asset_id = $asset_id, ticket_project_id = $project_id WHERE ticket_id = $ticket_id");

    if ($project_id !== $current_project_id) {
        ticketDetachTasksFromProject($mysqli, $ticket_id, $project_id);   // IT-RT13: the old project's milestone and project labels do not follow the ticket's tasks
    }

    if ($previous_contact_id !== $contact_id) {
        ticketRotateGuestKey($mysqli, $ticket_id);   // the notification below reads the key back, so the new contact gets the new link
        $contact_rekeyed = ticketRotateClientApprovalKeys($mysqli, $ticket_id, true);   // IT-RT11: and the previous contact's e-mailed approval links stop working too (IT-RT12: only the 'any' ones: technical/billing links went to other people)
    }

    // Category actually changed: apply the new category's SLA-exempt / Non-billable rules (this form does not edit billable itself).
    ticketCategoryApplyOnCategoryChange($mysqli, $ticket_id, $old_category_id, $category_id, $old_billable, $old_billable, $old_billable_overridden);

    recalculateTicketSla($mysqli, $ticket_id);
    queueWebhookEvent('ticket.updated', getWebhookTicketPayload($ticket_id) + ['changed' => 'details', 'changed_by_user_id' => intval($session_user_id)]);

    // Add Additional Assets (IT-RT8: only when the form carried them: a form without the asset fields leaves them alone)
    if (!$full_ticket_form) {
        // nothing to do
    } elseif (isset($_POST['additional_assets'])) {
        mysqli_query($mysqli, "DELETE FROM ticket_assets WHERE ticket_id = $ticket_id");
        foreach ($_POST['additional_assets'] as $additional_asset) {
            $additional_asset_id = intval($additional_asset);
            mysqli_query($mysqli, "INSERT INTO ticket_assets SET ticket_id = $ticket_id, asset_id = $additional_asset_id");
        }
    } else {
        // If no additional assets are provided, delete them all
        // This handles cases where the assets input might be cleared or not set at all.
        mysqli_query($mysqli, "DELETE FROM ticket_assets WHERE ticket_id = $ticket_id");
    }

    // Get contact/ticket details after update for logging / email purposes
    $sql = mysqli_query($mysqli, "SELECT contact_name, contact_email, ticket_prefix, ticket_number, ticket_category, ticket_details, ticket_status_name, ticket_created_by, ticket_assigned_to, ticket_url_key, ticket_client_id FROM tickets
        LEFT JOIN clients ON ticket_client_id = client_id
        LEFT JOIN contacts ON ticket_contact_id = contact_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE ticket_id = $ticket_id
        AND ticket_closed_at IS NULL");
    $row = mysqli_fetch_assoc($sql);

    $contact_name = sanitizeInput($row['contact_name']);
    $contact_email = sanitizeInput($row['contact_email']);
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_category = sanitizeInput($row['ticket_category']);
    $ticket_details = mysqli_escape_string($mysqli, $row['ticket_details']);
    $ticket_status = sanitizeInput($row['ticket_status_name']);
    $ticket_created_by = intval($row['ticket_created_by']);
    $ticket_assigned_to = intval($row['ticket_assigned_to']);
    $url_key = sanitizeInput($row['ticket_url_key']);
    $client_id = intval($row['ticket_client_id']);

    // Notify new contact if selected
    if ($notify && (!empty($config_smtp_host) || !empty($config_smtp_provider))) {

        // Get Company Name Phone Number and Sanitize for Email Sending
        $sql = mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies WHERE company_id = 1");
        $row = mysqli_fetch_assoc($sql);
        $company_name = sanitizeInput($row['company_name']);
        $company_phone = sanitizeInput(formatPhoneNumber($row['company_phone'], $row['company_phone_country_code']));

        // Email content
        $data = []; // Queue array

        $ticket_from = resolveTicketFromIdentity($ticket_id);

        $mt = renderMailTemplate($mysqli, 'ticket_created', [
            'contact_name' => $contact_name, 'ticket_number' => "$ticket_prefix$ticket_number", 'subject' => $ticket_subject,
            'status' => $ticket_status, 'portal_link' => "https://$config_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=$url_key",
            'company_name' => $company_name, 'company_phone' => $company_phone, 'from_email' => $config_ticket_from_email,
            'ticket_details' => $ticket_details,
        ]);

        // Only add contact to email queue if the template is enabled and the email is valid
        if ($mt !== null && filter_var($contact_email, FILTER_VALIDATE_EMAIL)) {
            $data[] = [
                'from' => $ticket_from['email'],
                'from_name' => $ticket_from['name'],
                'recipient' => $contact_email,
                'recipient_name' => $contact_name,
                'subject' => $mt['subject'],
                'body' => $mt['body']
            ];
        }

        addToMailQueue($data);
    }

    // Custom action/notif handler
    customAction('ticket_update', $ticket_id);

    if ($previous_contact_id !== $contact_id) {
        // IT-RT14: a contact change through the edit form leaves a history row too (only edit_ticket_contact did)
        ticketHistoryNote($mysqli, $ticket_id, "Contact changed" . (!empty($contact_rekeyed) ? " ($contact_rekeyed approval(s) re-keyed)" : '') . ": ", logPlain("contact #$previous_contact_id to #$contact_id by $session_name"));
    }

    logAction("Ticket", "Edit", "$session_name edited ticket $ticket_prefix$ticket_number" . (!empty($contact_rekeyed) ? " ($contact_rekeyed pending client approval(s) re-keyed after the contact change)" : ''), $client_id, $ticket_id);

    flash_alert("Ticket <strong>$ticket_prefix$ticket_number</strong> updated" . (!empty($contact_rekeyed) ? ". $contact_rekeyed pending client approval(s) addressed to the previous contact were re-keyed (the old e-mailed link stopped working): ask again if the new contact needs one (asking a client approval is a level-3 action; the new request replaces the old pending one)." : ''));

    redirect();

}

if (isset($_POST['edit_ticket_priority'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $priority = sanitizeInput($_POST['priority']);
    $client_id = intval($_POST['client_id']);

    // Get ticket details before updating
    $sql = mysqli_query($mysqli, "SELECT
        ticket_prefix, ticket_number, ticket_priority, ticket_status_name, ticket_client_id
        FROM tickets
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE ticket_id = $ticket_id"
    );
    $row = mysqli_fetch_assoc($sql);
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $original_priority = sanitizeInput($row['ticket_priority']);
    $ticket_status = sanitizeInput($row['ticket_status_name']);
    $client_id = intval($row['ticket_client_id']);

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_priority = '$priority' WHERE ticket_id = $ticket_id");

    recalculateTicketSla($mysqli, $ticket_id);
    queueWebhookEvent('ticket.updated', getWebhookTicketPayload($ticket_id) + ['changed' => 'priority', 'changed_by_user_id' => intval($session_user_id)]);

    // Update Ticket History
    mysqli_query($mysqli, "INSERT INTO ticket_history SET ticket_history_status = '$ticket_status', ticket_history_description = '$session_name changed priority from $original_priority to $priority', ticket_history_ticket_id = $ticket_id");

    logAction("Ticket", "Edit", "$session_name changed priority from $original_priority to $priority for ticket $ticket_prefix$ticket_number", $client_id, $ticket_id);

    customAction('ticket_update', $ticket_id);

}

if (isset($_POST['edit_ticket_delivery_method'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $delivery_method = sanitizeInput($_POST['delivery_method']);
    if (!in_array($delivery_method, ['Remote', 'Onsite'], true)) {
        $delivery_method = null;
    }

    // Look up the ticket's real client - never trust the POSTed client_id for
    // the access check, or a restricted agent could edit another client's
    // ticket by simply lying about which client it belongs to.
    $ticket_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_client_id FROM tickets WHERE ticket_id = $ticket_id LIMIT 1"));
    if (!$ticket_row) {
        redirect();
    }
    $client_id = intval($ticket_row['ticket_client_id']);

    if ($client_id) {
        enforceClientAccess($client_id);
    }

    $delivery_method_sql = $delivery_method !== null ? "'" . mysqli_real_escape_string($mysqli, $delivery_method) . "'" : 'NULL';
    mysqli_query($mysqli, "UPDATE tickets SET ticket_delivery_method = $delivery_method_sql WHERE ticket_id = $ticket_id");

    logAction("Ticket", "Edit", "$session_name set delivery method to " . ($delivery_method ?? 'Not set') . " for ticket $ticket_id", $client_id, $ticket_id);

    redirect();

    flash_alert("Priority updated from <strong>$original_priority</strong> to <strong>$priority</strong>");

    redirect();

}

if (isset($_POST['edit_ticket_status'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $new_status_id = intval($_POST['ticket_status_id']);
    $client_id = intval($_POST['client_id']);
    $is_resolving = ticketStatusIsResolvedAlias($mysqli, $new_status_id);   // by name (RR3-5), not the literal id 4
    if ($is_resolving) { $new_status_id = ticketClosedStatusId($mysqli); }

    $sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_status, ticket_status_name, ticket_client_id FROM tickets LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id WHERE ticket_id = $ticket_id");
    $row = mysqli_fetch_assoc($sql);
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $original_status = sanitizeInput($row['ticket_status_name']);
    $old_status_id = intval($row['ticket_status']);
    $client_id = intval($row['ticket_client_id']);

    if ($client_id) {
        enforceClientAccess();
    }

    // IT-DS-85: same outtake rule as resolve_ticket / close_ticket
    if (ticketSelectionClosesTicket($mysqli, (int) $new_status_id) && ($outtake_block = ticketOuttakeBlockReason($mysqli, $ticket_id)) !== null) {
        flash_alert("Cannot resolve ticket - $outtake_block. Complete the outtake first.", "error");
        redirect();
    }

    $sql_new_status = mysqli_query($mysqli, "SELECT ticket_status_name, ticket_status_color FROM ticket_statuses WHERE ticket_status_id = $new_status_id LIMIT 1");
    $new_status_row = mysqli_fetch_assoc($sql_new_status);
    $new_status_name = sanitizeInput($new_status_row['ticket_status_name']);
    $new_status_color = sanitizeInput($new_status_row['ticket_status_color']);

    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = $new_status_id WHERE ticket_id = $ticket_id");
    if (ticketStatusIsClosedName($mysqli, (int) $new_status_id)) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_resolved_at = NOW(), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id WHERE ticket_id = $ticket_id AND ticket_resolved_at IS NULL");
        approvalsWithdrawForClosedTickets($mysqli, ['ticket' => intval($ticket_id)], 'closed by ' . ($session_name ?? 'an agent'));   // IT-RT17: withdraw-on-close
        slaStampResponseIfMissing($mysqli, $ticket_id);
    } elseif (ticketSyncClosingStatus($mysqli, $ticket_id, $old_status_id, $new_status_id, (int) $session_user_id)) {
        // A "Counts as closed" status: stamped closed above, silently.
    } else {
        // Moving a ticket to any non-Closed status must clear these, or the ticket
        // page (which gates the reply form / edit controls on ticket_closed_at, not
        // ticket_status) keeps rendering it as closed even though the status changed.
        mysqli_query($mysqli, "UPDATE tickets SET " . ticketReopenSql() . "ticket_resolved_at = NULL, ticket_closed_at = NULL, ticket_closed_by = 0 WHERE ticket_id = $ticket_id");
    }

    // SLA pause-on-hold: accrue/clear paused time across this status change.
    slaAccruePause($mysqli, $ticket_id, $old_status_id, $new_status_id);

    if ($is_resolving) {
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket closed.', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");
        logAction("Ticket", "Closed", "$session_name closed ticket $ticket_prefix$ticket_number via Resolve", $client_id, $ticket_id);
        customAction('ticket_close', $ticket_id);
    }

    mysqli_query($mysqli, "INSERT INTO ticket_history SET ticket_history_status = '$new_status_name', ticket_history_description = '$session_name changed status from $original_status to $new_status_name', ticket_history_ticket_id = $ticket_id");

    publishTicketEvent($ticket_id, 'status', ['status_id' => $new_status_id, 'status_name' => $new_status_name, 'status_color' => $new_status_color, 'by' => $session_name]);

    logAction("Ticket", "Edit", "$session_name changed status from $original_status to $new_status_name for ticket $ticket_prefix$ticket_number", $client_id, $ticket_id);
    queueWebhookEvent('ticket.status_changed', getWebhookTicketPayload($ticket_id));

    customAction('ticket_update', $ticket_id);

    flash_alert("Status updated from <strong>$original_status</strong> to <strong>$new_status_name</strong>");

    redirect();

}

if (isset($_POST['edit_ticket_contact'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $contact_id = intval($_POST['contact']);
    $notify = intval($_POST['contact_notify']) ?? 0;

    // Get Original contact, and ticket details
    $sql = mysqli_query($mysqli, "SELECT
        contact_name, ticket_prefix, ticket_number, ticket_status_name, ticket_subject, ticket_details, ticket_url_key, ticket_client_id
        FROM tickets
        LEFT JOIN contacts ON ticket_contact_id = contact_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE ticket_id = $ticket_id"
    );
    $row = mysqli_fetch_assoc($sql);

    // Original contact
    $original_contact_name = !empty($row['contact_name']) ? sanitizeInput($row['contact_name']) : 'No one';

    // Ticket details
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_status = sanitizeInput($row['ticket_status_name']);
    $ticket_subject = sanitizeInput($row['ticket_subject']);
    $ticket_details = mysqli_escape_string($mysqli, $row['ticket_details']);
    $url_key = sanitizeInput($row['ticket_url_key']);
    $client_id = intval($row['ticket_client_id']);

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    if (ticketReferenceOutsideClient($client_id, $contact_id)) {
        flash_alert("That contact does not belong to this ticket's department", 'error');
        redirect();
    }

    // IT-DS-100: the previous contact's emailed guest link must stop working when the contact changes
    $previous_contact_id = intval(getFieldById('tickets', $ticket_id, 'ticket_contact_id'));
    // IT-RT15: THE sign-off rule (approvalGateLockedFor), as in edit_ticket
    if ($previous_contact_id !== $contact_id && approvalGateLockedFor($mysqli, ['ticket' => $ticket_id])) {
        approvalGateDeny("change the contact of ticket #$ticket_id", $client_id, $ticket_id);
    }
    if (approvalTicketContactSetDenied($mysqli, $ticket_id, $previous_contact_id, $contact_id, lookupUserPermission('module_support'))) {   // IT-RT19
        approvalGateDeny("set the contact of ticket #$ticket_id to a contact no level-3 user has vetted", $client_id, $ticket_id, 'Ticket', false, 'that contact\'s e-mail address was never checked by a level-3 user');
    }
    if ($previous_contact_id !== $contact_id) {
        $url_key = ticketRotateGuestKey($mysqli, $ticket_id);
        $contact_rekeyed = ticketRotateClientApprovalKeys($mysqli, $ticket_id, true);   // IT-RT11: the previous contact's e-mailed approval links stop working too (IT-RT12: only the 'any' ones)
    }

    // Update the contact
    mysqli_query($mysqli, "UPDATE tickets SET ticket_contact_id = $contact_id WHERE ticket_id = $ticket_id");

    // Get New contact details
    $sql = mysqli_query($mysqli, "SELECT contact_name, contact_email FROM contacts WHERE contact_id = $contact_id");
    $row = mysqli_fetch_assoc($sql);

    $contact_name = !empty($row['contact_name']) ? sanitizeInput($row['contact_name']) : 'No one';
    $contact_email = sanitizeInput($row['contact_email']);

    // Notify new contact (if selected, valid & configured)
    if ($notify && filter_var($contact_email, FILTER_VALIDATE_EMAIL) && (!empty($config_smtp_host) || !empty($config_smtp_provider))) {

        // Get Company Phone Number
        $sql = mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies WHERE company_id = 1");
        $row = mysqli_fetch_assoc($sql);
        $company_name = sanitizeInput($row['company_name']);
        $company_phone = sanitizeInput(formatPhoneNumber($row['company_phone'], $row['company_phone_country_code']));

        $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
        $config_ticket_from_name = sanitizeInput($config_ticket_from_name);

        $ticket_from = resolveTicketFromIdentity($ticket_id);

        // Email content
        $data = []; // Queue array

        $mt = renderMailTemplate($mysqli, 'ticket_created', [
            'contact_name' => $contact_name, 'ticket_number' => "$ticket_prefix$ticket_number", 'subject' => $ticket_subject,
            'status' => $ticket_status, 'portal_link' => "https://$config_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=$url_key",
            'company_name' => $company_name, 'company_phone' => $company_phone, 'from_email' => $config_ticket_from_email,
            'ticket_details' => $ticket_details,
        ]);

        if ($mt !== null) {
            $data[] = [
                'from' => $ticket_from['email'],
                'from_name' => $ticket_from['name'],
                'recipient' => $contact_email,
                'recipient_name' => $contact_name,
                'subject' => $mt['subject'],
                'body' => $mt['body']
            ];

            addToMailQueue($data);
        }
    }

    // Custom action/notif handler
    customAction('ticket_update', $ticket_id);

    // Update Ticket History (IT-RT14: the count comes first and the names are cut to fit, so a long name cannot push it out of the 255 bytes)
    ticketHistoryNote($mysqli, $ticket_id, "Contact changed" . (!empty($contact_rekeyed) ? " ($contact_rekeyed approval(s) re-keyed)" : '') . ": ", logPlain("$original_contact_name to $contact_name by $session_name"));

    logAction("Ticket", "Edit", "$session_name changed the contact from " . logPlain($original_contact_name) . " to " . logPlain($contact_name) . " for ticket " . logPlain($ticket_prefix) . $ticket_number . (!empty($contact_rekeyed) ? " ($contact_rekeyed pending client approval(s) re-keyed)" : ''), $client_id, $ticket_id);

    flash_alert("Contact changed from <strong>$original_contact_name</strong> to <strong>$contact_name</strong>" . (!empty($contact_rekeyed) ? ". $contact_rekeyed pending client approval(s) addressed to the previous contact were re-keyed (the old e-mailed link stopped working): ask again if the new contact needs one (asking a client approval is a level-3 action; the new request replaces the old pending one)." : ''));

    redirect();

}

if (isset($_POST['edit_ticket_project'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $project_id = intval($_POST['project']);

    $project_name = sanitizeInput(getFieldById('projects', $project_id, 'project_name'));
    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));
    $ticket_prefix = sanitizeInput(getFieldById('tickets', $ticket_id, 'ticket_prefix'));
    $ticket_number = sanitizeInput(getFieldById('tickets', $ticket_id, 'ticket_number'));

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    // IT-DS-101: the project must be global or in the ticket's department (checked before its name is echoed)
    if (ticketProjectOutsideClient($mysqli, $client_id, $project_id)) {
        flash_alert("That project does not belong to this ticket's department", 'error');
        redirect();
    }
    if (ticketMoveOutOfProjectBlocked($mysqli, $ticket_id, $project_id)) {   // IT-RT8
        flash_alert("That ticket is in a project of a department you cannot access", 'error');
        redirect();
    }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_project_id = $project_id WHERE ticket_id = $ticket_id");
    ticketDetachTasksFromProject($mysqli, $ticket_id, $project_id);   // IT-RT13: the old project's milestone and labels do not follow

    logAction("Ticket", "Edit", "$session_name set ticket $ticket_prefix$ticket_number project to " . logPlain((string) getFieldById('projects', $project_id, 'project_name')), $client_id, $ticket_id);   // IT-RT9: getFieldById() is already escaped once; $project_name was escaped twice

    flash_alert("Project changed to <strong>" . getFieldById('projects', $project_id, 'project_name', 'html') . "</strong> for Ticket <strong>$ticket_prefix$ticket_number</strong>");

    redirect();

}

if (isset($_POST['update_ticket_tags'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    // Delete existing tags
    mysqli_query($mysqli, "DELETE FROM ticket_tags WHERE ticket_tag_ticket_id = $ticket_id");

    // Add new tags
    if (isset($_POST['tags'])) {
        foreach ($_POST['tags'] as $tag) {
            $tag = intval($tag);
            mysqli_query($mysqli, "INSERT INTO ticket_tags SET ticket_tag_ticket_id = $ticket_id, ticket_tag_tag_id = $tag");
        }
    }

    flash_alert("Tags updated");

    redirect();

}

if (isset($_POST['add_ticket_watcher'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $watcher_emails = preg_split("/,| |;/", $_POST['watcher_email']); // Split on comma, semicolon or space, we sanitize later
    $notify = intval($_POST['watcher_notify'] ?? 0);

    // Get contact/ticket details
    $sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_category, ticket_subject, ticket_details, ticket_priority, ticket_status_name, ticket_url_key, ticket_created_by, ticket_assigned_to, ticket_client_id FROM tickets
    LEFT JOIN clients ON ticket_client_id = client_id
    LEFT JOIN contacts ON ticket_contact_id = contact_id
    LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
    WHERE ticket_id = $ticket_id
    AND ticket_closed_at IS NULL");
    $row = mysqli_fetch_assoc($sql);

    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_category = sanitizeInput($row['ticket_category']);
    $ticket_subject = sanitizeInput($row['ticket_subject']);
    $ticket_details = mysqli_escape_string($mysqli, $row['ticket_details']);
    $ticket_priority = sanitizeInput($row['ticket_priority']);
    $ticket_status = sanitizeInput($row['ticket_status_name']);
    $url_key = sanitizeInput($row['ticket_url_key']);
    $client_id = intval($row['ticket_client_id']);
    $ticket_created_by = intval($row['ticket_created_by']);
    $ticket_assigned_to = intval($row['ticket_assigned_to']);

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    // Get Company Phone Number
    $sql = mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies WHERE company_id = 1");
    $row = mysqli_fetch_assoc($sql);
    $company_name = sanitizeInput($row['company_name']);
    $company_phone = sanitizeInput(formatPhoneNumber($row['company_phone'], $row['company_phone_country_code']));

    $ticket_from = resolveTicketFromIdentity($ticket_id);

    // Process each watcher in list
    foreach ($watcher_emails as $watcher_email) {

        if (filter_var($watcher_email, FILTER_VALIDATE_EMAIL)) {

            $watcher_email = sanitizeInput($watcher_email);

            mysqli_query($mysqli, "INSERT INTO ticket_watchers SET watcher_email = '$watcher_email', watcher_ticket_id = $ticket_id");

            // Notify watcher
            if ($notify && (!empty($config_smtp_host) || !empty($config_smtp_provider))) {



                // Email content
                $data = []; // Queue array

                $subject = "Ticket Notification - [$ticket_prefix$ticket_number] - $ticket_subject";
                $body = "<i style=\'color: #808080\'>##- Please type your reply above this line -##</i><br><br>Hello,<br><br>You have been added as a collaborator on this ticket regarding \"$ticket_subject\".<br><br>--------------------------------<br>$ticket_details--------------------------------<br><br>Ticket: $ticket_prefix$ticket_number<br>Subject: $ticket_subject<br>Status: $ticket_status<br>Guest link: https://$config_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=$url_key<br><br>--<br>$company_name - Support<br>$config_ticket_from_email<br>$company_phone";

                $data[] = [
                    'from' => $ticket_from['email'],
                    'from_name' => $ticket_from['name'],
                    'recipient' => $watcher_email,
                    'recipient_name' => $watcher_email,
                    'subject' => $subject,
                    'body' => $body
                ];

                addToMailQueue($data);
            }

            logAction("Ticket", "Edit", "$session_name added $watcher_email as a watcher for ticket $ticket_prefix$ticket_number", $client_id, $ticket_id);
        }

    }

    flash_alert("Added watcher(s)");

    redirect();

}

if (isset($_GET['delete_ticket_watcher'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $watcher_id = intval($_GET['delete_ticket_watcher']);

    // Get ticket / watcher details for logging
    $sql = mysqli_query($mysqli, "SELECT watcher_email, ticket_prefix, ticket_number, ticket_status_name, ticket_client_id, ticket_id FROM ticket_watchers
        LEFT JOIN tickets ON watcher_ticket_id = ticket_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE watcher_id = $watcher_id"
    );
    $row = mysqli_fetch_assoc($sql);

    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_status_name = sanitizeInput($row['ticket_status_name']);
    $watcher_email = sanitizeInput($row['watcher_email']);
    $client_id = intval($row['ticket_client_id']);
    $ticket_id = intval($row['ticket_id']);

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "DELETE FROM ticket_watchers WHERE watcher_id = $watcher_id");

    // IT-DS-100: the removed watcher received the ticket's guest link by email: rotate the key so it stops working
    ticketRotateGuestKey($mysqli, $ticket_id);

    // History
    mysqli_query($mysqli, "INSERT INTO ticket_history SET ticket_history_status = '$ticket_status_name', ticket_history_description = '$session_name removed ticket $watcher_email as a watcher', ticket_history_ticket_id = $ticket_id");

    logAction("Ticket", "Edit", "$session_name removed $watcher_email as a watcher for ticket $ticket_prefix$ticket_number", $client_id, $ticket_id);

    flash_alert("Removed ticket watcher <strong>$watcher_email</strong>", 'error');

    redirect();

}

if (isset($_GET['delete_ticket_additional_asset'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_GET['delete_ticket_additional_asset']);
    $ticket_id = intval($_GET['ticket_id']);

    // IT-RT-IT-TENANT-9: the ticket (and so its department) is looked up directly, not through the asset id - a nonexistent asset
    // used to give client 0 and skip the department check while still writing history on the POSTed ticket
    $sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_status_name, ticket_client_id FROM tickets
        JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE ticket_id = $ticket_id"
    );
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flash_alert('Ticket not found.', 'error');
        redirect();
    }

    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_status_name = sanitizeInput($row['ticket_status_name']);
    $client_id = intval($row['ticket_client_id']);

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    // IT-RT3: logAction() escapes its description itself; hand it the raw name, and keep the sanitized copy for the history INSERT only
    $asset_name_raw = trim(strip_tags((string) getFieldById('assets', $asset_id, 'asset_name', 'raw')));
    $asset_name = sanitizeInput($asset_name_raw);

    mysqli_query($mysqli, "DELETE FROM ticket_assets WHERE ticket_id = $ticket_id AND asset_id = $asset_id");

    // History and log only when a link was actually removed (no forged history lines for a ticket/asset pair that was never linked)
    if (mysqli_affected_rows($mysqli) > 0) {
        mysqli_query($mysqli, "INSERT INTO ticket_history SET ticket_history_status = '$ticket_status_name', ticket_history_description = '$session_name removed additional asset $asset_name', ticket_history_ticket_id = $ticket_id");

        logAction("Ticket", "Edit", "$session_name removed asset $asset_name_raw from ticket " . $row['ticket_prefix'] . intval($row['ticket_number']), $client_id, $ticket_id);

        flash_alert("Removed asset <strong>$asset_name</strong> from ticket.", 'error');
    }

    redirect();

}

if (isset($_POST['edit_ticket_asset'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $asset_id = intval($_POST['asset']);

    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    if (ticketReferenceOutsideClient($client_id, 0, $asset_id, 0, 0, array_map('intval', (array) ($_POST['additional_assets'] ?? [])))) {
        flash_alert("That asset does not belong to this ticket's department", 'error');
        redirect();
    }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_asset_id = $asset_id WHERE ticket_id = $ticket_id");

    // Add Additional Assets
    if (isset($_POST['additional_assets'])) {
        mysqli_query($mysqli, "DELETE FROM ticket_assets WHERE ticket_id = $ticket_id");
        foreach ($_POST['additional_assets'] as $additional_asset) {
            $additional_asset_id = intval($additional_asset);
            mysqli_query($mysqli, "INSERT INTO ticket_assets SET ticket_id = $ticket_id, asset_id = $additional_asset_id");
        }
    } else {
        // If no additional assets are provided, delete them all
        // This handles cases where the assets input might be cleared or not set at all.
        mysqli_query($mysqli, "DELETE FROM ticket_assets WHERE ticket_id = $ticket_id");
    }

    // Get ticket / asset details for logging
    $sql = mysqli_query($mysqli, "SELECT asset_name, ticket_prefix, ticket_number, ticket_status_name, ticket_client_id FROM assets
        LEFT JOIN tickets ON ticket_asset_id = asset_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE ticket_id = $ticket_id"
    );
    $row = mysqli_fetch_assoc($sql);

    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_status_name = sanitizeInput($row['ticket_status_name']);
    $asset_name = sanitizeInput($row['asset_name']);
    $client_id = intval($row['ticket_client_id']);

    logAction("Ticket", "Edit", "$session_name changed asset to $asset_name for ticket $ticket_prefix$ticket_number", $client_id, $ticket_id);

    flash_alert("Ticket <strong>$ticket_prefix$ticket_number</strong> asset updated to <strong>$asset_name</strong>");

    redirect();

}

if (isset($_POST['edit_ticket_vendor'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $vendor_id = intval($_POST['vendor']);

    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    $current_vendor_id = intval(getFieldById('tickets', $ticket_id, 'ticket_vendor_id'));
    enforceVendorAssignable($vendor_id, $client_id, $current_vendor_id);
    // IT-DS-101: the vendor must be global or in the ticket's department. Saving the one the ticket already has stays possible after it was unshared.
    if ($vendor_id !== $current_vendor_id && ticketReferenceOutsideClient($client_id, 0, 0, 0, $vendor_id)) {
        flash_alert("That vendor does not belong to this ticket's department", 'error');
        redirect();
    }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_vendor_id = $vendor_id WHERE ticket_id = $ticket_id");

    // Get ticket / vendor details for logging
    $sql = mysqli_query($mysqli, "SELECT vendor_name, ticket_prefix, ticket_number, ticket_status_name, ticket_client_id FROM vendors
        LEFT JOIN tickets ON ticket_vendor_id = $vendor_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE ticket_id = $ticket_id"
    );
    $row = mysqli_fetch_assoc($sql);

    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_status_name = sanitizeInput($row['ticket_status_name']);
    $vendor_name = sanitizeInput($row['vendor_name']);
    $client_id = intval($row['ticket_client_id']);

    logAction("Ticket", "Edit", "$session_name set vendor to $vendor_name for ticket $ticket_prefix$ticket_number", $client_id, $ticket_id);

    flash_alert("Set vendor to <strong>$vendor_name</strong> for ticket <strong>$ticket_prefix$ticket_number</strong>");

    redirect();

}

if (isset($_POST['quick_categorize_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_support', 2);

    $ticket_id   = intval($_POST['ticket_id']);
    $category_id = intval($_POST['category_id']);

    $td = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_client_id, ticket_category, ticket_billable" . (ticketBillableOverrideColumnExists($mysqli) ? ", ticket_billable_overridden" : "") . " FROM tickets WHERE ticket_id = $ticket_id LIMIT 1"));
    if (!$td) { echo json_encode(['ok' => false]); exit; }

    $client_id = intval($td['ticket_client_id']);
    if ($client_id) { enforceClientAccess($client_id); }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_category = $category_id WHERE ticket_id = $ticket_id");
    // Per-category SLA-exempt / Non-billable (DB 2.6.205): this quick action never touches billable itself.
    ticketCategoryApplyOnCategoryChange($mysqli, $ticket_id, intval($td['ticket_category']), $category_id, intval($td['ticket_billable']), intval($td['ticket_billable']), intval($td['ticket_billable_overridden'] ?? 0));
    queueWebhookEvent('ticket.updated', getWebhookTicketPayload($ticket_id) + ['changed' => 'category', 'changed_by_user_id' => intval($session_user_id)]);

    $cat_name = $category_id ? nullable_htmlentities(mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT category_name FROM categories WHERE category_id = $category_id LIMIT 1"))['category_name'] ?? '') : '';
    logAction("Ticket", "Edit", "Category changed on ticket {$td['ticket_prefix']}{$td['ticket_number']}", intval($td['ticket_client_id']), $ticket_id);

    echo json_encode(['ok' => true, 'name' => $cat_name]);
    exit;
}

if (isset($_POST['quick_assign_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_support', 2);

    $ticket_id   = intval($_POST['ticket_id']);
    $assigned_to = intval($_POST['assigned_to']);

    $ticket_details_sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_subject, ticket_status, ticket_client_id, client_name FROM tickets LEFT JOIN clients ON ticket_client_id = client_id WHERE ticket_id = $ticket_id AND ticket_closed_at IS NULL LIMIT 1");
    $td = mysqli_fetch_assoc($ticket_details_sql);

    if (!$td) { echo json_encode(['ok' => false, 'error' => 'Ticket not found']); exit; }

    $ticket_status = intval($td['ticket_status']);
    $client_id     = intval($td['ticket_client_id']);
    $ticket_prefix = sanitizeInput($td['ticket_prefix']);
    $ticket_number = intval($td['ticket_number']);
    $ticket_subject = sanitizeInput($td['ticket_subject']);
    $client_name   = sanitizeInput($td['client_name']);

    if ($client_id) { enforceClientAccess($client_id); }

    if ($assigned_to == 0) {
        $agent_name  = 'No One';
        $ticket_reply = 'Ticket unassigned.';
    } else {
        $agent_sql  = mysqli_query($mysqli, "SELECT user_name, user_email FROM users WHERE user_id = $assigned_to AND user_archived_at IS NULL LIMIT 1");
        $agent      = mysqli_fetch_assoc($agent_sql);
        if (!$agent) { echo json_encode(['ok' => false, 'error' => 'Invalid agent']); exit; }
        $agent_name  = sanitizeInput($agent['user_name']);
        $agent_email = sanitizeInput($agent['user_email']);
        $ticket_reply = "Ticket re-assigned to $agent_name.";
    }

    // New → Open when assigned
    if ($ticket_status == 1 && $assigned_to !== 0) $ticket_status = 2;

    mysqli_query($mysqli, "UPDATE tickets SET ticket_assigned_to = $assigned_to, ticket_status = $ticket_status WHERE ticket_id = $ticket_id");
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$ticket_reply', ticket_reply_type = 'Internal', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

    logAction("Ticket", "Edit", "$session_name reassigned $ticket_prefix$ticket_number to $agent_name", $client_id, $ticket_id);

    if ($session_user_id != $assigned_to && $assigned_to != 0) {
        $client_uri = $client_id ? "&client_id=$client_id" : '';
        notifyUser($assigned_to, 'Ticket', "Ticket $ticket_prefix$ticket_number - $ticket_subject has been assigned to you by $session_name", "/agent/ticket.php?ticket_id=$ticket_id$client_uri", $client_id, $ticket_id);
    }

    queueWebhookEvent('ticket.assigned', getWebhookTicketPayload($ticket_id));
    echo json_encode(['ok' => true, 'name' => $agent_name, 'agent_id' => $assigned_to]);
    exit;
}

if (isset($_POST['quick_priority_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $priority  = sanitizeInput($_POST['priority']);

    if (!in_array($priority, ['Low', 'Medium', 'High'])) { echo json_encode(['ok' => false]); exit; }

    $sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_priority, ticket_status_name, ticket_client_id FROM tickets LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id WHERE ticket_id = $ticket_id AND ticket_closed_at IS NULL LIMIT 1");
    $td = mysqli_fetch_assoc($sql);
    if (!$td) { echo json_encode(['ok' => false]); exit; }

    $client_id = intval($td['ticket_client_id']);
    $original_priority = sanitizeInput($td['ticket_priority']);
    $ticket_status_name = sanitizeInput($td['ticket_status_name']);
    $ticket_prefix = sanitizeInput($td['ticket_prefix']);
    $ticket_number = intval($td['ticket_number']);

    if ($client_id) { enforceClientAccess($client_id); }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_priority = '$priority' WHERE ticket_id = $ticket_id");
    queueWebhookEvent('ticket.updated', getWebhookTicketPayload($ticket_id) + ['changed' => 'priority', 'changed_by_user_id' => intval($session_user_id)]);
    mysqli_query($mysqli, "INSERT INTO ticket_history SET ticket_history_status = '$ticket_status_name', ticket_history_description = '$session_name changed priority from $original_priority to $priority', ticket_history_ticket_id = $ticket_id");
    logAction("Ticket", "Edit", "$session_name changed priority from $original_priority to $priority for ticket $ticket_prefix$ticket_number", $client_id, $ticket_id);
    customAction('ticket_update', $ticket_id);

    echo json_encode(['ok' => true]);
    exit;
}

if (isset($_POST['quick_status_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_support', 2);

    $ticket_id     = intval($_POST['ticket_id']);
    $new_status_id = intval($_POST['ticket_status_id']);

    $sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_status, ticket_status_name, ticket_client_id FROM tickets LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id WHERE ticket_id = $ticket_id AND ticket_closed_at IS NULL LIMIT 1");
    $td = mysqli_fetch_assoc($sql);
    if (!$td) { echo json_encode(['ok' => false]); exit; }

    $client_id = intval($td['ticket_client_id']);
    $old_status_id = intval($td['ticket_status']);
    $original_status = sanitizeInput($td['ticket_status_name']);
    $ticket_prefix = sanitizeInput($td['ticket_prefix']);
    $ticket_number = intval($td['ticket_number']);

    if ($client_id) { enforceClientAccess($client_id); }

    $sql_ns = mysqli_query($mysqli, "SELECT ticket_status_name, ticket_status_color FROM ticket_statuses WHERE ticket_status_id = $new_status_id LIMIT 1");
    $ns = mysqli_fetch_assoc($sql_ns);
    if (!$ns) { echo json_encode(['ok' => false]); exit; }

    $new_status_id = ticketCloseTargetStatusId($mysqli, (int) $new_status_id);   // Resolved -> Closed by name (RR3-5)

    // IT-DS-85: same outtake rule as resolve_ticket / close_ticket
    if (ticketStatusClosesTicket($mysqli, (int) $new_status_id) && ($outtake_block = ticketOuttakeBlockReason($mysqli, $ticket_id)) !== null) {
        echo json_encode(['ok' => false, 'error' => "Cannot resolve ticket - $outtake_block."]);
        exit;
    }

    // Re-fetch for the FINAL status id (a "Resolved" selection immediately
    // becomes "Closed" above) - using the pre-remap name/color here previously
    // told the acting user's own UI, the history log, and every other live
    // viewer that the ticket was "Resolved" when it was actually "Closed".
    $sql_ns_final = mysqli_query($mysqli, "SELECT ticket_status_name, ticket_status_color FROM ticket_statuses WHERE ticket_status_id = $new_status_id LIMIT 1");
    $ns_final = mysqli_fetch_assoc($sql_ns_final);
    $new_status_name  = sanitizeInput($ns_final['ticket_status_name']);
    $new_status_color = sanitizeInput($ns_final['ticket_status_color']);

    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = $new_status_id WHERE ticket_id = $ticket_id");
    if (ticketStatusIsClosedName($mysqli, (int) $new_status_id)) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_resolved_at = NOW(), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id WHERE ticket_id = $ticket_id");
        approvalsWithdrawForClosedTickets($mysqli, ['ticket' => intval($ticket_id)], 'closed by ' . ($session_name ?? 'an agent'));   // IT-RT17: withdraw-on-close
        slaStampResponseIfMissing($mysqli, $ticket_id);
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket closed.', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");
        logAction("Ticket", "Closed", "$session_name closed ticket $ticket_prefix$ticket_number via quick status", $client_id, $ticket_id);
        customAction('ticket_close', $ticket_id);
    } elseif (ticketSyncClosingStatus($mysqli, $ticket_id, $old_status_id, $new_status_id, (int) $session_user_id)) {
        // A "Counts as closed" status (Administration > Ticket Statuses): stamped closed above, silently.
    } else {
        // Moving a ticket to any non-Closed status must clear these, or the ticket
        // page (which gates the reply form / edit controls on ticket_closed_at, not
        // ticket_status) keeps rendering it as closed even though the status changed.
        mysqli_query($mysqli, "UPDATE tickets SET " . ticketReopenSql() . "ticket_resolved_at = NULL, ticket_closed_at = NULL, ticket_closed_by = 0 WHERE ticket_id = $ticket_id");
    }

    // SLA pause-on-hold: accrue/clear paused time across this status change.
    slaAccruePause($mysqli, $ticket_id, $old_status_id, $new_status_id);

    mysqli_query($mysqli, "INSERT INTO ticket_history SET ticket_history_status = '$new_status_name', ticket_history_description = '$session_name changed status from $original_status to $new_status_name', ticket_history_ticket_id = $ticket_id");
    logAction("Ticket", "Edit", "$session_name changed status from $original_status to $new_status_name for ticket $ticket_prefix$ticket_number", $client_id, $ticket_id);
    customAction('ticket_update', $ticket_id);

    publishTicketEvent($ticket_id, 'status', ['status_id' => $new_status_id, 'status_name' => $new_status_name, 'status_color' => $new_status_color, 'by' => $session_name]);
    queueWebhookEvent('ticket.status_changed', getWebhookTicketPayload($ticket_id));

    echo json_encode(['ok' => true, 'name' => $new_status_name, 'color' => $new_status_color]);
    exit;
}

if (isset($_POST['assign_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    // POST variables
    $ticket_id = intval($_POST['ticket_id']);
    $assigned_to = intval($_POST['assigned_to']);
    $ticket_status = intval($_POST['ticket_status']);

    // New > Open as assigned
    if ($ticket_status == 1 && $assigned_to !== 0) {
        $ticket_status = 2;
    }

    // RR4-3: the posted status must be a real, active status, and one that closes the ticket (Resolved, Closed or "Counts as closed",
    // as chosen or after the Resolved->Closed alias) obeys the same outtake gate as resolve_ticket / close_ticket.
    require_once __DIR__ . '/../../includes/ticket_outtake_gate.php';
    if (!ticketStatusIdIsActive($mysqli, $ticket_status)) {
        flash_alert("Invalid ticket status!", 'error');
        redirect();
    }
    $assign_closes_ticket = ticketSelectionClosesTicket($mysqli, $ticket_status);
    if ($assign_closes_ticket) {
        $assign_block = ticketOuttakeBlockReason($mysqli, $ticket_id);
        if ($assign_block !== null) {
            flash_alert("Cannot resolve or close this ticket while " . htmlspecialchars($assign_block, ENT_QUOTES, 'UTF-8') . ".", 'error');
            redirect();
        }
        $ticket_status = ticketCloseTargetStatusId($mysqli, $ticket_status);
    }

    // Allow for un-assigning tickets
    if ($assigned_to == 0) {
        $ticket_reply = "Ticket unassigned.";
        $agent_name = "No One";
    } else {
        // Get & verify assigned agent details
        $agent_details_sql = mysqli_query($mysqli, "SELECT user_name, user_email FROM users WHERE users.user_id = $assigned_to");
        $agent_details = mysqli_fetch_assoc($agent_details_sql);

        $agent_name = sanitizeInput($agent_details['user_name']);
        $agent_email = sanitizeInput($agent_details['user_email']);
        $ticket_reply = "Ticket re-assigned to $agent_name.";

        if (!$agent_name) {
            flash_alert("Invalid agent!", 'error');
            redirect();
        }
    }

    // Get & verify ticket details
    $ticket_details_sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_subject, ticket_client_id, client_name FROM tickets LEFT JOIN clients ON ticket_client_id = client_id WHERE ticket_id = '$ticket_id' AND ticket_status != " . ticketClosedStatusId($mysqli));
    $ticket_details = mysqli_fetch_assoc($ticket_details_sql);

    $ticket_prefix = sanitizeInput($ticket_details['ticket_prefix']);
    $ticket_number = intval($ticket_details['ticket_number']);
    $ticket_subject = sanitizeInput($ticket_details['ticket_subject']);
    $client_id = intval($ticket_details['ticket_client_id']);
    $client_name = sanitizeInput($ticket_details['client_name']);

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    if (!$ticket_subject) {
        flash_alert("Invalid ticket!", 'error');
        redirect();
    }

    if ($client_id) {
        $client_uri = "&client_id=$client_id";
    } else {
        $client_uri = '';
    }

    // Update ticket & insert reply
    mysqli_query($mysqli, "UPDATE tickets SET ticket_assigned_to = $assigned_to, ticket_status = $ticket_status WHERE ticket_id = $ticket_id");
    if ($assign_closes_ticket) {
        // stamp resolved/closed like the close handlers do (a "Counts as closed" status included)
        mysqli_query($mysqli, "UPDATE tickets SET ticket_resolved_at = COALESCE(ticket_resolved_at, NOW()), ticket_closed_at = COALESCE(ticket_closed_at, NOW()), ticket_closed_by = IF(ticket_closed_by = 0, " . intval($session_user_id) . ", ticket_closed_by) WHERE ticket_id = $ticket_id");
        approvalsWithdrawForClosedTickets($mysqli, ['ticket' => intval($ticket_id)], 'closed by ' . ($session_name ?? 'an agent'));   // IT-RT17: withdraw-on-close
    }

    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$ticket_reply', ticket_reply_type = 'Internal', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

    logAction("Ticket", "Edit", "$session_name reassigned $ticket_prefix$ticket_number to $agent_name", $client_id, $ticket_id);

    // Notification
    if ($session_user_id != $assigned_to && $assigned_to != 0) {

        // App Notification
        notifyUser($assigned_to, 'Ticket', "Ticket $ticket_prefix$ticket_number - Subject: $ticket_subject has been assigned to you by $session_name", "/agent/ticket.php?ticket_id=$ticket_id$client_uri", $client_id, $ticket_id);

        // Email Notification
        if (!empty($config_smtp_host) || !empty($config_smtp_provider)) {

            // Sanitize Config vars from get_settings.php
            $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
            $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
            $company_name = sanitizeInput($session_company_name);

            $ticket_from = resolveTicketFromIdentity($ticket_id);

            $mt = renderMailTemplate($mysqli, 'ticket_assigned', [
                'technician_name' => $agent_name, 'ticket_number' => "$ticket_prefix$ticket_number", 'subject' => $ticket_subject,
                'client_name' => $client_name, 'agent_link' => "https://$config_base_url/agent/ticket.php?ticket_id=$ticket_id$client_uri",
                'assigned_by_name' => $session_name, 'company_name' => $company_name,
            ]);

            if ($mt !== null) {
                // Email Ticket Agent
                // Queue Mail
                $data = [
                    [
                        'from' => $ticket_from['email'],
                        'from_name' => $ticket_from['name'],
                        'recipient' => $agent_email,
                        'recipient_name' => $agent_name,
                        'subject' => $mt['subject'],
                        'body' => $mt['body'],
                    ]
                ];
                addToMailQueue($data);
            }
        }
    }

    customAction('ticket_assign', $ticket_id);

    flash_alert("Ticket <strong>$ticket_prefix$ticket_number</strong> assigned to <strong>$agent_name</strong>");

    redirect();

}

if (isset($_GET['delete_ticket'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 3);

    $ticket_id = intval($_GET['delete_ticket']);

    // Get Ticket and Client ID for logging and alert message
    $sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_subject, ticket_status, ticket_closed_at, ticket_client_id FROM tickets WHERE ticket_id = $ticket_id");
    $row = mysqli_fetch_assoc($sql);
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = sanitizeInput($row['ticket_number']);
    $ticket_subject = sanitizeInput($row['ticket_subject']);
    $ticket_status = sanitizeInput($row['ticket_status']);
    $ticket_closed_at = sanitizeInput($row['ticket_closed_at']);
    $client_id = intval($row['ticket_client_id']);

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    if (empty($ticket_closed_at)) {
        mysqli_query($mysqli, "DELETE FROM tickets WHERE ticket_id = $ticket_id");

        // Delete the ticket's tasks, their approvals and attachments (IT-RT3-TICKET-TASKS)
        ticketTasksPurge($mysqli, $ticket_id);

        // Delete all ticket replies
        mysqli_query($mysqli, "DELETE FROM ticket_replies WHERE ticket_reply_ticket_id = $ticket_id");

        // Delete all ticket views
        mysqli_query($mysqli, "DELETE FROM ticket_views WHERE view_ticket_id = $ticket_id");

        // Delete ticket watchers
        mysqli_query($mysqli, "DELETE FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");

        // Delete ticket chat messages
        mysqli_query($mysqli, "DELETE FROM ticket_chat_messages WHERE ticket_id = $ticket_id");

        // Delete Ticket Attachements
        mysqli_query($mysqli, "DELETE FROM ticket_attachments WHERE ticket_attachment_ticket_id = $ticket_id");
        removeDirectory("../uploads/tickets/$ticket_id");

        // No Need to delete ticket assets as this is cascadely deleted via the database.

        logAction("Ticket", "Delete", "$session_name deleted $ticket_prefix$ticket_number along with all replies", $client_id);

        flash_alert("Ticket <strong>$ticket_prefix$ticket_number</strong> along with all replies deleted", 'error');

        customAction('ticket_delete', $ticket_id);

        redirect("tickets.php");
    }

}

if (isset($_POST['bulk_delete_tickets'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 3);

    if (isset($_POST['ticket_ids'])) {

        $count = count($_POST['ticket_ids']);

        // Cycle through array and delete each recurring scheduled ticket
        foreach ($_POST['ticket_ids'] as $ticket_id) {

            $ticket_id = intval($ticket_id);

            $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));

            // Don't Enforce Client Access if Ticket doesn't have an assigned client
            if ($client_id) {
                enforceClientAccess();
            }

            mysqli_query($mysqli, "DELETE FROM tickets WHERE ticket_id = $ticket_id");

            // Delete the ticket's tasks, their approvals and attachments (IT-RT3-TICKET-TASKS)
            ticketTasksPurge($mysqli, $ticket_id);

            // Delete all ticket replies
            mysqli_query($mysqli, "DELETE FROM ticket_replies WHERE ticket_reply_ticket_id = $ticket_id");

            // Delete all ticket views
            mysqli_query($mysqli, "DELETE FROM ticket_views WHERE view_ticket_id = $ticket_id");

            // Delete ticket watchers
            mysqli_query($mysqli, "DELETE FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");

            // Delete ticket chat messages
            mysqli_query($mysqli, "DELETE FROM ticket_chat_messages WHERE ticket_id = $ticket_id");

            // Delete Ticket Attachements
            mysqli_query($mysqli, "DELETE FROM ticket_attachments WHERE ticket_attachment_ticket_id = $ticket_id");
            removeDirectory("../uploads/tickets/$ticket_id");

            // No Need to delete ticket assets as this is cascadely deleted via the database.

            logAction("Ticket", "Delete", "$session_name deleted ticket", 0, $ticket_id);

        }

        logAction("Ticket", "Bulk Delete", "$session_name deleted $count ticket(s)");

        flash_alert("Deleted <strong>$count</strong> ticket(s)", 'error');
    }

    redirect();

}

if (isset($_POST['bulk_assign_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    // POST variables
    $assign_to = intval($_POST['assign_to']);

    // Get a Ticket Count
    $ticket_count = count($_POST['ticket_ids']);

    // Assign Tech to Selected Tickets
    if (!empty($_POST['ticket_ids'])) {
        foreach ($_POST['ticket_ids'] as $ticket_id) {
            $ticket_id = intval($ticket_id);

            $sql = mysqli_query($mysqli, "SELECT * FROM tickets LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id WHERE ticket_id = $ticket_id");
            $row = mysqli_fetch_assoc($sql);

            $ticket_prefix = sanitizeInput($row['ticket_prefix']);
            $ticket_number = intval($row['ticket_number']);
            $ticket_status = intval($row['ticket_status']);
            $ticket_name = sanitizeInput($row['ticket_name']);
            $ticket_subject = sanitizeInput($row['ticket_subject']);
            $client_id = intval($row['ticket_client_id']);

            // Don't Enforce Client Access if Ticket doesn't have an assigned client
            if ($client_id) {
                enforceClientAccess();
            }

            if ($ticket_status == 1 && $assigned_to !== 0) {
                $ticket_status = 2;
            }

            // Allow for un-assigning tickets
            if ($assign_to == 0) {
                $ticket_reply = "Ticket unassigned, pending re-assignment.";
                $agent_name = "No One";
            } else {
                // Get & verify assigned agent details
                $agent_details_sql = mysqli_query($mysqli, "SELECT user_name, user_email FROM users LEFT JOIN user_settings ON users.user_id = user_settings.user_id WHERE users.user_id = $assign_to");
                $agent_details = mysqli_fetch_assoc($agent_details_sql);

                $agent_name = sanitizeInput($agent_details['user_name']);
                $agent_email = sanitizeInput($agent_details['user_email']);
                $ticket_reply = "Ticket re-assigned to $agent_name.";

                if (!$agent_name) {
                    flash_alert("Invalid agent!", 'error');
                    redirect();
                }
            }

            // Update ticket & insert reply
            mysqli_query($mysqli, "UPDATE tickets SET ticket_assigned_to = $assign_to, ticket_status = $ticket_status WHERE ticket_id = $ticket_id");

            mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$ticket_reply', ticket_reply_type = 'Internal', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

            logAction("Ticket", "Edit", "$session_name reassigned ticket $ticket_prefix$ticket_number to $agent_name", $client_id, $ticket_id);

            customAction('ticket_assign', $ticket_id);

            $tickets_assigned_body .= "$ticket_prefix$ticket_number - $ticket_subject<br>";
        } // End For Each Ticket ID Loop

        // Notification
        if ($session_user_id != $assign_to && $assign_to != 0) {

            // App Notification
            notifyUser($assign_to, 'Ticket', "$ticket_count Tickets have been assigned to you by $session_name", "tickets.php?status=Open&assigned=$assign_to", $client_id);

            // Agent Email Notification
            if (!empty($config_smtp_host) || !empty($config_smtp_provider)) {

                // Sanitize Config vars from get_settings.php
                $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
                $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
                $company_name = sanitizeInput($session_company_name);

                $subject = "$config_app_name - $ticket_count tickets have been assigned to you";
                $body = "Hi $agent_name, <br><br>$session_name assigned $ticket_count tickets to you!<br><br>$tickets_assigned_body<br>Thanks, <br>$session_name<br>$company_name";

                // Email Ticket Agent
                // Queue Mail
                $data = [
                    [
                        'from' => $config_ticket_from_email,
                        'from_name' => $config_ticket_from_name,
                        'recipient' => $agent_email,
                        'recipient_name' => $agent_name,
                        'subject' => $subject,
                        'body' => $body,
                    ]
                ];
                addToMailQueue($data);
            }
        }
    }

    flash_alert("You assigned <b>$ticket_count</b> Tickets to <b>$agent_name</b>");

    redirect();

}

if (isset($_POST['bulk_edit_ticket_priority'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    // POST variables
    $priority = sanitizeInput($_POST['bulk_priority']);

    // Assign Tech to Selected Tickets
    if (isset($_POST['ticket_ids'])) {

        // Get a Ticket Count
        $ticket_count = count($_POST['ticket_ids']);

        foreach ($_POST['ticket_ids'] as $ticket_id) {
            $ticket_id = intval($ticket_id);

            $sql = mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id");
            $row = mysqli_fetch_assoc($sql);

            $ticket_prefix = sanitizeInput($row['ticket_prefix']);
            $ticket_number = intval($row['ticket_number']);
            $ticket_subject = sanitizeInput($row['ticket_subject']);
            $original_ticket_priority = sanitizeInput($row['ticket_priority']);
            $client_id = intval($row['ticket_client_id']);

            // Don't Enforce Client Access if Ticket doesn't have an assigned client
            if ($client_id) {
                enforceClientAccess();
            }

            // Update ticket & insert reply
            mysqli_query($mysqli, "UPDATE tickets SET ticket_priority = '$priority' WHERE ticket_id = $ticket_id");

            recalculateTicketSla($mysqli, $ticket_id);

            mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$session_name updated the priority from $original_ticket_priority to $priority', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

            logAction("Ticket", "Edit", "$session_name updated the priority on ticket $ticket_prefix$ticket_number - $ticket_subject from $original_ticket_priority to $priority", $client_id, $ticket_id);

            customAction('ticket_update', $ticket_id);
        } // End For Each Ticket ID Loop

        logAction("Ticket", " Bulk Edit", "$session_name updated the priority on $ticket_count");

        flash_alert("You updated the priority for <strong>$ticket_count</strong> Tickets to <strong>$priority</strong>");
    }

    redirect();

}

if (isset($_POST['bulk_edit_ticket_category'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    // POST variables
    $category_id = intval($_POST['bulk_category']);

    // Assign Tech to Selected Tickets
    if (isset($_POST['ticket_ids'])) {

        // Get a Ticket Count
        $ticket_count = count($_POST['ticket_ids']);

        foreach ($_POST['ticket_ids'] as $ticket_id) {
            $ticket_id = intval($ticket_id);

            $sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_subject, category_name, ticket_client_id, ticket_category, ticket_billable" . (ticketBillableOverrideColumnExists($mysqli) ? ", ticket_billable_overridden" : "") . " FROM tickets LEFT JOIN categories ON ticket_category = category_id WHERE ticket_id = $ticket_id");
            $row = mysqli_fetch_assoc($sql);

            $ticket_prefix = sanitizeInput($row['ticket_prefix']);
            $ticket_number = intval($row['ticket_number']);
            $ticket_subject = sanitizeInput($row['ticket_subject']);
            $previous_ticket_category_name = sanitizeInput($row['category_name']);
            $client_id = intval($row['ticket_client_id']);

            // Don't Enforce Client Access if Ticket doesn't have an assigned client
            if ($client_id) {
                enforceClientAccess();
            }

            // Get Category Name
            $category_name = sanitizeInput(getFieldById('categories', $category_id, 'category_name'));

            // Update ticket
            mysqli_query($mysqli, "UPDATE tickets SET ticket_category = '$category_id' WHERE ticket_id = $ticket_id");
            // Per-category SLA-exempt / Non-billable (DB 2.6.205): this bulk action never touches billable itself.
            ticketCategoryApplyOnCategoryChange($mysqli, $ticket_id, intval($row['ticket_category']), $category_id, intval($row['ticket_billable']), intval($row['ticket_billable']), intval($row['ticket_billable_overridden'] ?? 0));

            logAction("Ticket", "Edit", "$session_name updated the category on ticket $ticket_prefix$ticket_number - $ticket_subject from $previous_category_name to $category_name", $client_id, $ticket_id);

            customAction('ticket_update', $ticket_id);
        } // End For Each Ticket ID Loop

        logAction("Ticket", " Bulk Edit", "$session_name updated the category to $category_name on $ticket_count");

        flash_alert("Category set to $category_name for <strong>$ticket_count</strong> Tickets");
    }

    redirect();

}

if (isset($_POST['bulk_merge_tickets'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $merge_into_ticket_id = intval($_POST['merge_into_ticket_id']); // Parent ticket id
    $merge_comment = sanitizeInput($_POST['merge_comment']); // Merge comment
    $ticket_reply_type = 'System'; // Default all auto-generated merge notes to System

    // NEW PARENT ticket details
    // Get merge into ticket id (as it may differ from the number)
    $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_number, ticket_client_id FROM tickets WHERE ticket_id = $merge_into_ticket_id");
    if (mysqli_num_rows($sql) == 0) {
        flash_alert("Cannot merge into that ticket.", 'error');
        redirect();
    }
    $merge_row = mysqli_fetch_assoc($sql);
    $merge_into_ticket_number = intval($merge_row['ticket_number']); // Parent ticket Number

    // Confirm access to the destination ticket's client - the loop below
    // only checks each source ticket's client.
    $merge_into_client_id = intval($merge_row['ticket_client_id']);
    if ($merge_into_client_id) {
        enforceClientAccess($merge_into_client_id);
    }

    // Update & Close the selected tickets
    if (isset($_POST['ticket_ids'])) {

        $ticket_count = count($_POST['ticket_ids']); // Get a ticket count

        foreach ($_POST['ticket_ids'] as $ticket_id) {
            $ticket_id = intval($ticket_id);

            if ($ticket_id !== $merge_into_ticket_id) {

                $sql = mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id");
                $row = mysqli_fetch_assoc($sql);

                $ticket_prefix = sanitizeInput($row['ticket_prefix']);
                $ticket_number = intval($row['ticket_number']);
                $ticket_subject = sanitizeInput($row['ticket_subject']);
                $ticket_details = mysqli_escape_string($mysqli, $row['ticket_details']);
                $current_ticket_priority = sanitizeInput($row['ticket_priority']);
                $ticket_first_response_at = sanitizeInput($row['ticket_first_response_at']);
                $client_id = intval($row['ticket_client_id']);

                // Don't Enforce Client Access if Ticket doesn't have an assigned client
                if ($client_id) {
                    enforceClientAccess();
                }

                // Update current ticket
                if (empty($ticket_first_response_at)) {
                    mysqli_query($mysqli, "UPDATE tickets SET ticket_first_response_at = NOW() WHERE ticket_id = $ticket_id");
                }
                mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket $ticket_prefix$ticket_number bulk merged into <a href=\"ticket.php?ticket_id=$merge_into_ticket_id\">$ticket_prefix$merge_into_ticket_number</a>. Comment: $merge_comment', ticket_reply_time_worked = '00:00:00', ticket_reply_type = '$ticket_reply_type', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");
                mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . ticketClosedStatusId($mysqli) . ", ticket_resolved_at = NOW(), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id, ticket_merged_into_id = $merge_into_ticket_id WHERE ticket_id = $ticket_id") or die(mysqli_error($mysqli));
                approvalsWithdrawForClosedTickets($mysqli, ['ticket' => intval($ticket_id)], 'closed by ' . ($session_name ?? 'an agent'));   // IT-RT17: withdraw-on-close

                // Update new parent ticket
                mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket $ticket_prefix$ticket_number was bulk merged into this ticket with comment: $merge_comment.<br><br><b>$ticket_subject</b><br>$ticket_details', ticket_reply_time_worked = '00:00:00', ticket_reply_type = 'System', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $merge_into_ticket_id");

                logAction("Ticket", "Merged", "$session_name Merged ticket $ticket_prefix$ticket_number into $ticket_prefix$merge_into_ticket_number", $client_id, $ticket_id);

                // Custom action/notif handler
                customAction('ticket_merge', $ticket_id);

            }
        } // End For Each Ticket ID Loop

        mysqli_query($mysqli, "UPDATE tickets SET ticket_updated_at = NOW() WHERE ticket_id = $merge_into_ticket_id");

        flash_alert("<strong>$ticket_count</strong> tickets merged into <strong>$ticket_prefix$merge_into_ticket_number</strong>");

    }

    redirect();

}

if (isset($_POST['bulk_resolve_tickets'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    // POST variables
    $details = mysqli_escape_string($mysqli, $_POST['bulk_details']);
    $ticket_reply_time_worked = timeWorkedNormalize($_POST['time'] ?? '');   // IT-DS-41
    if ($ticket_reply_time_worked === null) {
        flash_alert("Time worked must be between 00:00:00 and 23:59:59 for one entry.", 'error');
        redirect();
    }
    $private_note = intval($_POST['bulk_private_note']);
    if ($private_note == 1) {
        $ticket_reply_type = 'Internal';
    } else {
        $ticket_reply_type = 'Public';
    }

    // Resolve Selected Tickets
    if (isset($_POST['ticket_ids'])) {

        // Intitialze the counts before the loop
        $ticket_count = 0;
        $skipped_count = 0;

        foreach ($_POST['ticket_ids'] as $ticket_id) {
            $ticket_id = intval($ticket_id);

            // Check to make sure Tasks are complete before resolving
            $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT('task_id') AS num FROM tasks WHERE task_completed_at IS NULL AND task_ticket_id = $ticket_id"));
            $num_of_open_tasks = $row['num'];

            // IT-DS-85: an unsigned outtake form or unfinalized outtake worksheet blocks the bulk resolve as it blocks the single one
            if ($num_of_open_tasks == 0 && ticketOuttakeBlockReason($mysqli, $ticket_id) !== null) {
                $num_of_open_tasks = 1;
            }

            if ($num_of_open_tasks == 0) {
                // Count the Ticket Loop
                $ticket_count++;

                $sql = mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id");
                $row = mysqli_fetch_assoc($sql);

                $ticket_prefix = sanitizeInput($row['ticket_prefix']);
                $ticket_number = intval($row['ticket_number']);
                $ticket_subject = sanitizeInput($row['ticket_subject']);
                $current_ticket_priority = sanitizeInput($row['ticket_priority']);
                $url_key = sanitizeInput($row['ticket_url_key']);
                $ticket_first_response_at = sanitizeInput($row['ticket_first_response_at']);
                $client_id = intval($row['ticket_client_id']);

                // Don't Enforce Client Access if Ticket doesn't have an assigned client
                if ($client_id) {
                    enforceClientAccess();
                }

                // Mark FR time if required
                if (empty($ticket_first_response_at)) {
                    mysqli_query($mysqli, "UPDATE tickets SET ticket_first_response_at = NOW() WHERE ticket_id = $ticket_id");
                }

                // Update ticket & insert reply
                mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . ticketClosedStatusId($mysqli) . ", ticket_resolved_at = NOW(), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id WHERE ticket_id = $ticket_id");
                approvalsWithdrawForClosedTickets($mysqli, ['ticket' => intval($ticket_id)], 'closed by ' . ($session_name ?? 'an agent'));   // IT-RT17: withdraw-on-close

                mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$details', ticket_reply_type = '$ticket_reply_type', ticket_reply_time_worked = '$ticket_reply_time_worked', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id, ticket_reply_emailed = " . ($private_note == 0 && (!empty($config_smtp_host) || !empty($config_smtp_provider)) ? 1 : 0));
                mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket closed.', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

                logAction("Ticket", "Resolve", "$session_name resolved $ticket_prefix$ticket_number - $ticket_subject", $client_id, $ticket_id);
                logAction("Ticket", "Closed", "$session_name closed $ticket_prefix$ticket_number via bulk resolve", $client_id, $ticket_id);

                customAction('ticket_resolve', $ticket_id);
                customAction('ticket_close', $ticket_id);

                // Client notification email
                if ((!empty($config_smtp_host) || !empty($config_smtp_provider)) && $config_ticket_client_general_notifications == 1 && $private_note == 0) {

                    // Get Contact details
                    $ticket_sql = mysqli_query($mysqli, "SELECT contact_name, contact_email FROM tickets
                        LEFT JOIN contacts ON ticket_contact_id = contact_id
                        WHERE ticket_id = $ticket_id
                    ");
                    $row = mysqli_fetch_assoc($ticket_sql);

                    $contact_name = sanitizeInput($row['contact_name']);
                    $contact_email = sanitizeInput($row['contact_email']);

                    // Sanitize Config vars from get_settings.php
                    $ticket_from = resolveTicketFromIdentity($ticket_id);
                    $from_name = sanitizeInput($ticket_from['name']);
                    $from_email = sanitizeInput($ticket_from['email']);
                    $base_url = sanitizeInput($config_base_url);

                    // Get Company Info
                    $sql = mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies WHERE company_id = 1");
                    $row = mysqli_fetch_assoc($sql);
                    $company_name = sanitizeInput($row['company_name']);
                    $company_phone = sanitizeInput(formatPhoneNumber($row['company_phone'], $row['company_phone_country_code']));

                    // EMAIL
                    $csat_rating_html = ($config_ticket_csat_enable == 1) ? csatEmailRatingLinksHtml($config_base_url, $ticket_id, $url_key) : '';
                    $mt = renderMailTemplate($mysqli, 'ticket_resolved', [
                        'contact_name' => $contact_name, 'ticket_number' => "$ticket_prefix$ticket_number", 'subject' => $ticket_subject,
                        'status' => 'Resolved', 'portal_link' => "https://$config_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=$url_key",
                        'company_name' => $company_name, 'company_phone' => $company_phone, 'from_email' => $config_ticket_from_email,
                        'ticket_reply' => $details, 'csat_rating_html' => $csat_rating_html,
                    ]);

                    if ($mt !== null) {
                        $subject = $mt['subject'];
                        $body = $mt['body'];

                        // Check email valid
                        if (filter_var($contact_email, FILTER_VALIDATE_EMAIL)) {

                            $data = [];

                            // Email Ticket Contact
                            // Queue Mail

                            $data[] = [
                                'from' => $from_email,
                                'from_name' => $from_name,
                                'recipient' => $contact_email,
                                'recipient_name' => $contact_name,
                                'subject' => $subject,
                                'body' => $body
                            ];
                        }

                        // Also Email all the watchers
                        $sql_watchers = mysqli_query($mysqli, "SELECT watcher_email FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");
                        $body .= "<br><br>----------------------------------------<br>YOU ARE A COLLABORATOR ON THIS TICKET";
                        while ($row = mysqli_fetch_assoc($sql_watchers)) {
                            $watcher_email = sanitizeInput($row['watcher_email']);

                            // Queue Mail
                            $data[] = [
                                'from' => $from_email,
                                'from_name' => $from_name,
                                'recipient' => $watcher_email,
                                'recipient_name' => $watcher_email,
                                'subject' => $subject,
                                'body' => $body
                            ];
                        }
                        addToMailQueue($data);
                    }
                } // End Mail IF
            } else {
                 $skipped_count++;
            } // End Task Check
        } // End Loop
    } // End Array Empty Check

    flash_alert("Resolved <strong>$ticket_count</strong> Tickets");

    if ($skipped_count > 0) {
        flash_alert("Resolved <strong>$ticket_count</strong> Tickets <strong>$skipped_count</strong> ticket(s) could not be resolved because they have open tasks or an unsigned outtake form or unfinalized outtake worksheet.", 'info');
    }

    redirect();

}

if (isset($_POST['bulk_ticket_reply'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    // POST variables
    $ticket_reply = mysqli_escape_string($mysqli, $_POST['bulk_reply_details']);
    $ticket_status = intval($_POST['bulk_status']);
    $ticket_reply_time_worked = timeWorkedNormalize($_POST['time'] ?? '');   // IT-DS-41
    if ($ticket_reply_time_worked === null) {
        flash_alert("Time worked must be between 00:00:00 and 23:59:59 for one entry.", 'error');
        redirect();
    }
    $private_note = intval($_POST['bulk_private_reply']);
    if ($private_note == 1) {
        $ticket_reply_type = 'Internal';
    } else {
        $ticket_reply_type = 'Public';
    }

    // Loop Through Tickets and Add Reply along with Email notifications
    if (isset($_POST['ticket_ids'])) {

        // Get a Ticket Count
        $ticket_count = count($_POST['ticket_ids']);

        $skip_other_dept = 0;
        $skip_foreign_project = [];
        foreach ($_POST['ticket_ids'] as $ticket_id) {
            $ticket_id = intval($ticket_id);

            $sql = mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id");
            $row = mysqli_fetch_assoc($sql);

            $ticket_prefix = sanitizeInput($row['ticket_prefix']);
            $ticket_number = intval($row['ticket_number']);
            $ticket_subject = sanitizeInput($row['ticket_subject']);
            $current_ticket_priority = sanitizeInput($row['ticket_priority']);
            $url_key = sanitizeInput($row['ticket_url_key']);
            $ticket_first_response_at = sanitizeInput($row['ticket_first_response_at']);
            $client_id = intval($row['ticket_client_id']);

            // Don't Enforce Client Access if Ticket doesn't have an assigned client
            if ($client_id) {
                enforceClientAccess();
            }

            if ($client_id) {
                $client_uri = "&client_id=$client_id";
            } else {
                $client_uri = '';
            }

            // IT-DS-85: a reply that resolves the ticket follows the outtake rule; this ticket is skipped, the rest go on
            if (ticketSelectionClosesTicket($mysqli, (int) $ticket_status) && ticketOuttakeBlockReason($mysqli, $ticket_id) !== null) {
                continue;
            }

            // Mark FR time if required
            if (empty($ticket_first_response_at)) {
                mysqli_query($mysqli, "UPDATE tickets SET ticket_first_response_at = NOW() WHERE ticket_id = $ticket_id");
            }

            // Add reply
            mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$ticket_reply', ticket_reply_time_worked = '$ticket_reply_time_worked', ticket_reply_type = '$ticket_reply_type', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id, ticket_reply_emailed = " . ($private_note == 0 && (!empty($config_smtp_host) || !empty($config_smtp_provider)) ? 1 : 0));

            $ticket_reply_id = mysqli_insert_id($mysqli);

            // Update Ticket Status
            mysqli_query($mysqli, "UPDATE tickets SET ticket_status = '$ticket_status' WHERE ticket_id = $ticket_id");

            logAction("Ticket", "Reply", "$session_name replied to ticket $ticket_prefix$ticket_number - $ticket_subject and was a $ticket_reply_type reply", $client_id, $ticket_id);

            // Custom action/notif handler
            if ($ticket_reply_type == 'Internal') {
                customAction('ticket_reply_agent_internal', $ticket_id);
            } else {
                customAction('reply_reply_agent_public', $ticket_id);
            }

            // Resolve the ticket, if set
            if (ticketStatusIsResolvedAlias($mysqli, (int) $ticket_status)) {
                mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . ticketClosedStatusId($mysqli) . ", ticket_resolved_at = NOW(), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id WHERE ticket_id = $ticket_id");
                approvalsWithdrawForClosedTickets($mysqli, ['ticket' => intval($ticket_id)], 'closed by ' . ($session_name ?? 'an agent'));   // IT-RT17: withdraw-on-close
                mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket closed.', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

                logAction("Ticket", "Resolved", "$session_name resolved Ticket $ticket_prefix$ticket_number", $client_id, $ticket_id);
                logAction("Ticket", "Closed", "$session_name closed Ticket $ticket_prefix$ticket_number via resolve", $client_id, $ticket_id);

                customAction('ticket_resolve', $ticket_id);
                customAction('ticket_close', $ticket_id);
            }

            // Get Contact Details
            $sql = mysqli_query(
                $mysqli,
                "SELECT contact_name, contact_email, ticket_created_by, ticket_assigned_to
                FROM tickets
                LEFT JOIN contacts ON ticket_contact_id = contact_id
                WHERE ticket_id = $ticket_id"
            );

            $row = mysqli_fetch_assoc($sql);

            $contact_name = sanitizeInput($row['contact_name']);
            $contact_email = sanitizeInput($row['contact_email']);
            $ticket_created_by = intval($row['ticket_created_by']);
            $ticket_assigned_to = intval($row['ticket_assigned_to']);

            // Sanitize Config vars from get_settings.php
            $ticket_from = resolveTicketFromIdentity($ticket_id);
            $from_name = sanitizeInput($ticket_from['name']);
            $from_email = sanitizeInput($ticket_from['email']);
            $base_url = sanitizeInput($config_base_url);

            $sql = mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies WHERE company_id = 1");
            $row = mysqli_fetch_assoc($sql);
            $company_name = sanitizeInput($row['company_name']);
            $company_phone = sanitizeInput(formatPhoneNumber($row['company_phone'], $row['company_phone_country_code']));

            // Send e-mail to client if public update & email is set up
            if ($private_note == 0 && (!empty($config_smtp_host) || !empty($config_smtp_provider))) {

                $mt = renderMailTemplate($mysqli, 'ticket_reply', [
                    'contact_name' => $contact_name, 'ticket_number' => "$ticket_prefix$ticket_number", 'subject' => $ticket_subject,
                    'status' => $ticket_status_name, 'portal_link' => "https://$config_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=$url_key",
                    'company_name' => $company_name, 'company_phone' => $company_phone, 'from_email' => $from_email,
                    'ticket_reply' => $ticket_reply,
                ]);

                if ($mt !== null) {
                    $subject = $mt['subject'];
                    $body = $mt['body'];

                    if (filter_var($contact_email, FILTER_VALIDATE_EMAIL)) {

                        $data = [];

                        // Email Ticket Contact
                        // Queue Mail
                        $data[] = [
                            'from' => $from_email,
                            'from_name' => $from_name,
                            'recipient' => $contact_email,
                            'recipient_name' => $contact_name,
                            'subject' => $subject,
                            'body' => $body
                        ];

                    }

                    // Also Email all the watchers
                    $sql_watchers = mysqli_query($mysqli, "SELECT watcher_email FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");
                    $body .= "<br><br>----------------------------------------<br>YOU ARE A COLLABORATOR ON THIS TICKET";
                    while ($row = mysqli_fetch_assoc($sql_watchers)) {
                        $watcher_email = sanitizeInput($row['watcher_email']);

                        // Queue Mail
                        $data[] = [
                            'from' => $from_email,
                            'from_name' => $from_name,
                            'recipient' => $watcher_email,
                            'recipient_name' => $watcher_email,
                            'subject' => $subject,
                            'body' => $body
                        ];
                    }
                    addToMailQueue($data);
                }
            } //End Mail IF

            // Notification for assigned ticket user
            if ($session_user_id != $ticket_assigned_to && $ticket_assigned_to != 0) {

                notifyUser($ticket_assigned_to, 'Ticket', "$session_name updated Ticket $ticket_prefix$ticket_number - Subject: $ticket_subject that is assigned to you", "/agent/ticket.php?ticket_id=$ticket_id$client_uri", $client_id, $ticket_id, false);
            }

            // Notification for user that opened the ticket
            if ($session_user_id != $ticket_created_by && $ticket_created_by != 0) {

                notifyUser($ticket_created_by, 'Ticket', "$session_name updated Ticket $ticket_prefix$ticket_number - Subject: $ticket_subject that you opened", "/agent/ticket.php?ticket_id=$ticket_id$client_uri", $client_id, $ticket_id, false);
            }
        } // End Ticket Lopp

    }

    flash_alert("Updated <strong>$ticket_count</strong> tickets");

    redirect();

}


// Currently not UI Frontend for this
if (isset($_POST['bulk_add_ticket_project'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    // POST variables
    $project_id = intval($_POST['project_id']);

    // Project name: read only once a ticket passed the department check below (IR18: a skipped foreign project must not be a name oracle)
    $project_name = '';

    // Assign Project to Selected Tickets
    if (isset($_POST['ticket_ids'])) {

        // Get a Ticket Count
        $ticket_count = count($_POST['ticket_ids']);
        $skip_other_dept = 0;           // IT-RT10: initialised here (they were set up in the bulk_ticket_reply handler: undefined-variable warnings on every bulk project assignment)
        $skip_foreign_project = [];
        $skip_other_list = [];

        foreach ($_POST['ticket_ids'] as $ticket_id) {
            $ticket_id = intval($ticket_id);

            $sql = mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id");
            $row = mysqli_fetch_assoc($sql);

            $ticket_prefix = sanitizeInput($row['ticket_prefix']);
            $ticket_number = intval($row['ticket_number']);
            $ticket_subject = sanitizeInput($row['ticket_subject']);
            $current_ticket_priority = sanitizeInput($row['ticket_priority']);
            $client_id = intval($row['ticket_client_id']);

            // Don't Enforce Client Access if Ticket doesn't have an assigned client
            if ($client_id) {
                enforceClientAccess();
            }

            // IT-DS-101: skip tickets whose department does not match the project's
            if (ticketProjectOutsideClient($mysqli, $client_id, $project_id)) {
                $ticket_count--;
                $skip_other_dept++;
                $skip_other_list[] = $ticket_prefix . $ticket_number;   // IT-RT12: named in the message, like the foreign-project ones
                continue;
            }
            if (ticketMoveOutOfProjectBlocked($mysqli, $ticket_id, $project_id)) {   // IT-RT8: and not out of a project this user cannot reach
                $ticket_count--;
                $skip_foreign_project[] = $ticket_prefix . $ticket_number;
                continue;
            }

            if ($project_name === '') {
                $project_name = (string) getFieldById('projects', $project_id, 'project_name');   // already SQL-escaped by getFieldById()
            }

            // Update ticket & insert reply
            mysqli_query($mysqli, "UPDATE tickets SET ticket_project_id = $project_id WHERE ticket_id = $ticket_id");
            ticketDetachTasksFromProject($mysqli, $ticket_id, $project_id);   // IT-RT13

            logAction("Ticket", "Reply", "$session_name added ticket $ticket_prefix$ticket_number - " . logPlain($ticket_subject) . " to project " . logPlain($project_name), $client_id, $ticket_id);


        } // End For Each Ticket ID Loop

        // IT-RT10: ONE message (flash_alert keeps one): the result, and which tickets were left out and why
        $skip_note = $skip_foreign_project ? ' ' . count($skip_foreign_project) . ' ticket(s) skipped because they are in a project of a department you cannot access: ' . htmlspecialchars(implode(', ', array_slice($skip_foreign_project, 0, 10)), ENT_QUOTES) . '.' : '';
        $skip_note .= $skip_other_list ? ' ' . count($skip_other_list) . ' ticket(s) skipped because the project does not belong to their department: ' . htmlspecialchars(implode(', ', array_slice($skip_other_list, 0, 10)), ENT_QUOTES) . '.' : '';   // IT-RT12
        if ($ticket_count > 0) {
            flash_alert("<strong>$ticket_count</strong> Tickets added to Project <strong>" . htmlspecialchars(stripslashes((string) $project_name), ENT_QUOTES) . "</strong>." . $skip_note, $skip_note !== '' || $skip_other_dept > 0 ? 'warning' : 'success');
        } else {
            flash_alert("No tickets were added: " . ($skip_foreign_project ? 'the tickets are in a project of a department you cannot access' : 'the project does not belong to their department'), 'error');
        }

    }

    redirect();

}

if (isset($_POST['bulk_add_asset_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $assigned_to = resolveTicketAssignee(intval($_POST['bulk_assigned_to']));
    $ticket_status = resolveTicketCreationStatus($assigned_to);
    $subject = sanitizeInput($_POST['bulk_subject']);
    $priority = sanitizeInput($_POST['bulk_priority']);
    $category_id = resolveTicketCategory(intval($_POST['bulk_category']));
    $details = mysqli_real_escape_string($mysqli, $_POST['bulk_details']);
    $project_id = intval($_POST['bulk_project']);
    $use_primary_contact = intval($_POST['use_primary_contact']);
    $ticket_template_id = intval($_POST['bulk_ticket_template_id']);

    // Check to see if adding a ticket by template
    if($ticket_template_id) {
        $sql = mysqli_query($mysqli, "SELECT * FROM ticket_templates WHERE ticket_template_id = $ticket_template_id");
        $row = mysqli_fetch_assoc($sql);

        // Override Template Subject
        if(empty($subject)) {
            $subject = sanitizeInput($row['ticket_template_subject']);
        }
        $details = mysqli_escape_string($mysqli, $row['ticket_template_details']);

        // Get Associated Tasks from the ticket template
        $sql_task_templates = mysqli_query($mysqli, "SELECT * FROM task_templates WHERE task_template_ticket_template_id = $ticket_template_id");

    }

    // Create ticket for each selected asset
    if (isset($_POST['asset_ids'])) {

        // Get a Asset Count
        $asset_count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            $sql = mysqli_query($mysqli, "SELECT * FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);

            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            // Don't Enforce Client Access if Ticket doesn't have an assigned client
            if ($client_id) {
                enforceClientAccess();
            }

            // IR18: the project must be company-wide or in this asset's department; otherwise no ticket is made for this asset
            if (ticketProjectOutsideClient($mysqli, $client_id, $project_id)) {
                $asset_count--;
                continue;
            }

            $subject_asset_prepended = "$asset_name - $subject";

            // Atomically increment and get the new ticket number
            mysqli_query($mysqli, "
                UPDATE settings
                SET
                    config_ticket_next_number = LAST_INSERT_ID(config_ticket_next_number),
                    config_ticket_next_number = config_ticket_next_number + 1
                WHERE company_id = 1
            ");

            $ticket_number = mysqli_insert_id($mysqli);

            // Sanitize Config Vars from get_settings.php and Session Vars from check_login.php
            $config_ticket_prefix = sanitizeInput($config_ticket_prefix);
            $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
            $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
            $config_base_url = sanitizeInput($config_base_url);

            //Generate a unique URL key for clients to access
            $url_key = randomString(32);

            mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$config_ticket_prefix', ticket_number = $ticket_number, ticket_category = $category_id, ticket_subject = '$subject_asset_prepended', ticket_details = '$details', ticket_priority = '$priority', ticket_status = $ticket_status, ticket_asset_id = $asset_id, ticket_created_by = $session_user_id, ticket_assigned_to = $assigned_to, ticket_url_key = '$url_key', ticket_client_id = $client_id, ticket_project_id = $project_id");

            $ticket_id = mysqli_insert_id($mysqli);
            // Per-category SLA-exempt / Non-billable (DB 2.6.205).
            ticketCategoryApplyOnCreate($mysqli, $ticket_id, $category_id);

            // Add Tasks
            if (!empty($_POST['tasks'])) {
                foreach ($_POST['tasks'] as $task) {
                    $task_name = sanitizeInput($task);
                    // Check that task_name is not-empty (For some reason the !empty on the array doesnt work here like in watchers)
                    if (!empty($task_name)) {
                        mysqli_query($mysqli,"INSERT INTO tasks SET task_name = '$task_name', task_ticket_id = $ticket_id");
                    }
                }
            }

            // Add Tasks from Template if Template was selected
            if($ticket_template_id) {
                if (mysqli_num_rows($sql_task_templates) > 0) {
                    while ($row = mysqli_fetch_assoc($sql_task_templates)) {
                        $task_order = intval($row['task_template_order']);
                        $task_name = sanitizeInput($row['task_template_name']);

                        mysqli_query($mysqli,"INSERT INTO tasks SET task_name = '$task_name', task_order = $task_order, task_ticket_id = $ticket_id");
                    }
                }
            }

            // Custom action/notif handler
            customAction('ticket_create', $ticket_id);
        }

        logAction("Ticket", "Bulk Create", "$session_name created $asset_count tickets for $asset_count");

        flash_alert("You created <b>$asset_count</b> tickets for the selected assets");

    }

    redirect();

}

if (isset($_POST['add_ticket_reply'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $ticket_reply = $_POST['ticket_reply']; // Reply is SQL escaped below
    $ticket_status = intval($_POST['status']);

    // Look up client_id from the ticket record (not from POST) to prevent IDOR bypass
    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));

    if ($client_id) {
        enforceClientAccess();
    }

    // Time tracking, inputs & combine into string
    $hours = intval($_POST['hours']);
    $minutes = intval($_POST['minutes']);
    $seconds = intval($_POST['seconds']);
    // IT-DS-41: negative or oversized parts are refused (they used to be stored as e.g. '-100:00:00')
    $ticket_reply_time_worked = timeWorkedFromParts($_POST['hours'] ?? 0, $_POST['minutes'] ?? 0, $_POST['seconds'] ?? 0);
    if ($ticket_reply_time_worked === null) {
        flash_alert("Time worked must be between 00:00:00 and 23:59:59 for one entry.", 'error');
        redirect();
    }

    $reply_labor_type_id = intval($_POST['reply_labor_type_id'] ?? 0);

    // Derive onsite from the labor type name (matches "onsite" or "on-site")
    $reply_onsite = 0;
    if ($reply_labor_type_id > 0) {
        $lt_name_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT labor_type_name FROM labor_types WHERE labor_type_id = $reply_labor_type_id LIMIT 1"));
        if ($lt_name_row && preg_match('/on.?site/i', $lt_name_row['labor_type_name'])) {
            $reply_onsite = 1;
        }
    }

    // Defaults
    $send_email = 0;
    $ticket_reply_id = 0;
    if ($_POST['public_reply_type'] == 1 ){
        $ticket_reply_type = 'Public';
    } elseif ($_POST['public_reply_type'] == 2 ) {
        $ticket_reply_type = 'Public';
        $send_email = 1;
    } else {
        $ticket_reply_type = 'Internal';
    }
    // Add Signature to the end of the ticket reply if not Internal and if there is reply.
    // Wrapped in an email-safe (inline-styled) block with a divider so it reads as a
    // distinct signature instead of being dumped raw onto the end of the reply text -
    // whether it's hand-typed or built via the "Use Template" button in My Settings.
    if ($ticket_reply !== '' && $ticket_reply_type !== 'Internal' && $send_email == 1) {
        $signature = (string) getFieldById('user_settings', $session_user_id, 'user_config_signature', 'raw');
        $signature_has_text = trim(strip_tags($signature)) !== '';
        $signature_has_image = stripos($signature, '<img') !== false;
        if ($signature_has_text || $signature_has_image) {
            $ticket_reply .= '<div style="margin-top:20px;padding-top:12px;border-top:1px solid #e0e0e0;font-family:Arial,Helvetica,sans-serif;font-size:13px;color:#555555;line-height:1.5;">' . $signature . '</div>';
        }
    }

    $ticket_reply = mysqli_escape_string($mysqli, $ticket_reply); // SQL Escape Ticket Reply

    // IT-DS-85: "Submit & Resolved" follows the same outtake rule as resolve_ticket; nothing is saved when it is blocked.
    if (ticketSelectionClosesTicket($mysqli, (int) $ticket_status) && ($outtake_block = ticketOuttakeBlockReason($mysqli, $ticket_id)) !== null) {
        flash_alert("Cannot resolve ticket - $outtake_block. Complete the outtake first (nothing was saved).", "error");
        redirect();
    }

    // Capture prior status for SLA pause accounting before it is overwritten.
    $sla_old_status_id = intval(getFieldById('tickets', $ticket_id, 'ticket_status'));

    // Nothing to save (no reply text, no time, same status): say so instead of reporting a phantom "Ticket updated".
    if (trim(strip_tags(stripslashes($ticket_reply))) === '' && stripos($ticket_reply, '<img') === false && !($hours > 0 || $minutes > 0 || $seconds > 0) && $ticket_status === $sla_old_status_id) {
        flash_alert("Nothing to submit: write a reply, log some time or choose a different status.", 'warning');
        redirect();
    }

    // Update Ticket Status & updated at (in case status didn't change)
    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = $ticket_status, ticket_updated_at = NOW() WHERE ticket_id = $ticket_id");
    ticketSyncClosingStatus($mysqli, $ticket_id, $sla_old_status_id, (int) $ticket_status, (int) $session_user_id);   // "Counts as closed" statuses

    // Resolve the ticket, if set
    if (ticketStatusIsResolvedAlias($mysqli, (int) $ticket_status)) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . ticketClosedStatusId($mysqli) . ", ticket_resolved_at = NOW(), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id WHERE ticket_id = $ticket_id");
        approvalsWithdrawForClosedTickets($mysqli, ['ticket' => intval($ticket_id)], 'closed by ' . ($session_name ?? 'an agent'));   // IT-RT17: withdraw-on-close
        // Belt-and-suspenders alongside the Public-reply-gated stamp further down
        // this handler (idempotent - a no-op if that one already fired): an
        // Internal-only reply (or no reply text at all) submitted together with
        // Resolve would otherwise resolve the ticket with no first-response
        // timestamp at all, since that gate only fires for Public replies.
        slaStampResponseIfMissing($mysqli, $ticket_id);
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket closed.', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

        logAction("Ticket", "Resolved", "$session_name resolved Ticket ticket ID $ticket_id", $client_id, $ticket_id);
        logAction("Ticket", "Closed", "$session_name closed Ticket ID $ticket_id via resolve", $client_id, $ticket_id);

        customAction('ticket_resolve', $ticket_id);
        customAction('ticket_close', $ticket_id);
    }

    // Broadcast the FINAL status (a "Resolved" selection immediately becomes
    // "Closed" above - broadcasting before that remap told other live viewers
    // the wrong status name/color).
    $final_ticket_status_id = ticketCloseTargetStatusId($mysqli, (int) $ticket_status);
    $reply_status_info = getTicketStatusInfo($mysqli, $final_ticket_status_id);
    publishTicketEvent($ticket_id, 'status', ['status_id' => $reply_status_info['id'], 'status_name' => $reply_status_info['name'], 'status_color' => $reply_status_info['color'], 'by' => $session_name]);

    // SLA pause-on-hold: accrue/clear paused time across this status change.
    slaAccruePause($mysqli, $ticket_id, $sla_old_status_id, $final_ticket_status_id);

    // Time was logged via the timer/manual entry fields
    $ticket_reply_time_logged = ($hours > 0 || $minutes > 0 || $seconds > 0);

    // Process reply actions, if we have a reply to work with (e.g. we're not just editing the status), or if time was logged with no reply text
    if (!empty($ticket_reply) || $ticket_reply_time_logged) {

        // No reply text, but time was logged - record it as a Labor note so the time isn't lost
        if (empty($ticket_reply)) {
            $ticket_reply_type = 'Labor';
            $ticket_reply = 'Time logged';
        }

        // Add reply
        $lt_id_sql = $reply_labor_type_id > 0 ? $reply_labor_type_id : 'NULL';
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$ticket_reply', ticket_reply_time_worked = '$ticket_reply_time_worked', ticket_reply_type = '$ticket_reply_type', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id, ticket_reply_onsite = $reply_onsite, ticket_reply_labor_type_id = $lt_id_sql, ticket_reply_emailed = " . ($send_email == 1 && (!empty($config_smtp_host) || !empty($config_smtp_provider)) ? 1 : 0));

        $ticket_reply_id = mysqli_insert_id($mysqli);

        // Tell the ticket page this submission is stored, so the browser may forget its copy (js/ticket_draft.js). The last 20 are kept.
        if ($ticket_reply_id && preg_match('/^[a-z0-9]{6,40}$/', (string) ($_POST['reply_token'] ?? ''))) {
            $_SESSION['ticket_reply_saved'] = array_slice(array_merge($_SESSION['ticket_reply_saved'] ?? [], [$_POST['reply_token']]), -20);
        }

        // New reply invalidates any cached AI summary for this ticket
        markTicketSummaryStale($mysqli, $ticket_id);

        publishTicketEvent($ticket_id, 'reply', ['reply_id' => $ticket_reply_id, 'reply_type' => $ticket_reply_type, 'by' => $session_name, 'by_type' => 'agent']);

        // Get Ticket Details
        $ticket_sql = mysqli_query($mysqli, "SELECT contact_name, contact_email, ticket_prefix, ticket_number, ticket_subject, ticket_status, ticket_status_name, ticket_url_key, ticket_first_response_at, ticket_created_by, ticket_assigned_to, ticket_client_id
        FROM tickets
        LEFT JOIN clients ON ticket_client_id = client_id
        LEFT JOIN contacts ON ticket_contact_id = contact_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE ticket_id = $ticket_id
        ");

        $row = mysqli_fetch_assoc($ticket_sql);

        $contact_name = sanitizeInput($row['contact_name']);
        $contact_email = sanitizeInput($row['contact_email']);
        $ticket_prefix = sanitizeInput($row['ticket_prefix']);
        $ticket_number = intval($row['ticket_number']);
        $ticket_subject = sanitizeInput($row['ticket_subject']);
        $ticket_status = intval($row['ticket_status']);
        $ticket_status_name = sanitizeInput($row['ticket_status_name']);
        $url_key = sanitizeInput($row['ticket_url_key']);
        $ticket_first_response_at = sanitizeInput($row['ticket_first_response_at']);
        $ticket_created_by = intval($row['ticket_created_by']);
        $ticket_assigned_to = intval($row['ticket_assigned_to']);
        $client_id = intval($row['ticket_client_id']);

        if ($client_id) {
            $client_uri = "&client_id=$client_id";
        } else {
            $client_uri = '';
        }

        // Sanitize Config vars from get_settings.php
        $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
        $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
        $config_base_url = sanitizeInput($config_base_url);

        $ticket_from = resolveTicketFromIdentity($ticket_id);

        $sql = mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies WHERE company_id = 1");
        $row = mysqli_fetch_assoc($sql);
        $company_name = sanitizeInput($row['company_name']);
        $company_phone = sanitizeInput(formatPhoneNumber($row['company_phone'], $row['company_phone_country_code']));

        // Send e-mail to client if public update & email is set up
        if ($ticket_reply_type == 'Public' && $send_email == 1 && (!empty($config_smtp_host) || !empty($config_smtp_provider))) {

            // Slightly different template depending on if this update set auto-close

            $mt_vars = [
                'contact_name' => $contact_name, 'ticket_number' => "$ticket_prefix$ticket_number", 'subject' => $ticket_subject,
                'status' => $ticket_status_name, 'portal_link' => "https://$config_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=$url_key",
                'company_name' => $company_name, 'company_phone' => $company_phone, 'from_email' => $config_ticket_from_email,
                'ticket_reply' => $ticket_reply,
            ];
            if (ticketStatusIsResolvedAlias($mysqli, (int) $ticket_status)) {
                // Resolved and closed
                $mt_vars['csat_rating_html'] = ($config_ticket_csat_enable == 1) ? csatEmailRatingLinksHtml($config_base_url, $ticket_id, $url_key) : '';
                $mt = renderMailTemplate($mysqli, 'ticket_resolved', $mt_vars);
            } else {
                // Anything else
                $mt = renderMailTemplate($mysqli, 'ticket_reply', $mt_vars);
            }

            if ($mt !== null) {
                $subject = $mt['subject'];
                $body = $mt['body'];

                if (filter_var($contact_email, FILTER_VALIDATE_EMAIL)) {

                    $data = [];

                    // Email Ticket Contact
                    // Queue Mail
                    $data[] = [
                        'from' => $ticket_from['email'],
                        'from_name' => $ticket_from['name'],
                        'recipient' => $contact_email,
                        'recipient_name' => $contact_name,
                        'subject' => $subject,
                        'body' => $body
                    ];
                }

                // Also Email all the watchers
                $sql_watchers = mysqli_query($mysqli, "SELECT watcher_email FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");
                $body .= "<br><br>----------------------------------------<br>YOU ARE A COLLABORATOR ON THIS TICKET";
                while ($row = mysqli_fetch_assoc($sql_watchers)) {
                    $watcher_email = sanitizeInput($row['watcher_email']);

                    // Queue Mail
                    $data[] = [
                        'from' => $ticket_from['email'],
                        'from_name' => $ticket_from['name'],
                        'recipient' => $watcher_email,
                        'recipient_name' => $watcher_email,
                        'subject' => $subject,
                        'body' => $body
                    ];
                }
                addToMailQueue($data);
            }

        }
        //End Mail IF

        // Notification for assigned ticket user
        if ($session_user_id != $ticket_assigned_to && $ticket_assigned_to != 0) {
            notifyUser($ticket_assigned_to, 'Ticket', "$session_name updated Ticket $ticket_prefix$ticket_number - Subject: $ticket_subject that is assigned to you", "/agent/ticket.php?ticket_id=$ticket_id$client_uri", $client_id, $ticket_id, false);
        }

        // Notification for user that opened the ticket
        if ($session_user_id != $ticket_created_by && $ticket_created_by != 0) {
            notifyUser($ticket_created_by, 'Ticket', "$session_name updated Ticket $ticket_prefix$ticket_number - Subject: $ticket_subject that you opened", "/agent/ticket.php?ticket_id=$ticket_id$client_uri", $client_id, $ticket_id, false);
        }

        // Handle first response
        if (empty($ticket_first_response_at) && $ticket_reply_type == 'Public') {
            mysqli_query($mysqli, "UPDATE tickets SET ticket_first_response_at = NOW() WHERE ticket_id = $ticket_id");
        }

        // Custom action/notif handler
        if ($ticket_reply_type == 'Internal' || $ticket_reply_type == 'Labor') {
            customAction('ticket_reply_agent_internal', $ticket_id);
        } else {
            customAction('reply_reply_agent_public', $ticket_id);
        }

        if ($ticket_reply_type == 'Labor') {
            flash_alert("Logged <strong>" . formatDuration($ticket_reply_time_worked) . "</strong> of time on Ticket <strong>$ticket_prefix$ticket_number</strong>");
        } else {
            flash_alert("Ticket <strong>$ticket_prefix$ticket_number</strong> has been updated with your reply and was <strong>$ticket_reply_type</strong>");
        }

    } else {
        flash_alert("Ticket updated");
        // Status-only update: load the ticket identity the audit line below needs.
        $_tk = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_subject FROM tickets WHERE ticket_id = $ticket_id LIMIT 1"));
        $ticket_prefix = sanitizeInput($_tk['ticket_prefix'] ?? '');
        $ticket_number = intval($_tk['ticket_number'] ?? 0);
        $ticket_subject = sanitizeInput($_tk['ticket_subject'] ?? '');
    }

    if ($ticket_reply_type == 'Labor') {
        logAction("Ticket", "Time Log", "$session_name logged " . formatDuration($ticket_reply_time_worked) . " on ticket $ticket_prefix$ticket_number - $ticket_subject", $client_id, $ticket_id);
    } else {
        logAction("Ticket", "Reply", "$session_name replied to ticket $ticket_prefix$ticket_number - $ticket_subject and was a $ticket_reply_type reply", $client_id, $ticket_id);
    }
    queueWebhookEvent('ticket.replied', getWebhookTicketPayload($ticket_id));

    redirect();

}

if (isset($_POST['edit_ticket_reply'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_reply_id = intval($_POST['ticket_reply_id']);
    $ticket_reply = mysqli_real_escape_string($mysqli, $_POST['ticket_reply']);
    $ticket_reply_type = sanitizeInput($_POST['ticket_reply_type']);
    $ticket_reply_time_worked = timeWorkedNormalize($_POST['time'] ?? '');   // IT-DS-41
    if ($ticket_reply_time_worked === null) {
        flash_alert("Time worked must be between 00:00:00 and 23:59:59 for one entry.", 'error');
        redirect();
    }

    // Derive client_id from the reply's ticket (not from POST) to prevent IDOR bypass
    $reply_ticket_id = intval(getFieldById('ticket_replies', $ticket_reply_id, 'ticket_reply_ticket_id'));
    $client_id = intval(getFieldById('tickets', $reply_ticket_id, 'ticket_client_id'));

    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply = '$ticket_reply', ticket_reply_type = '$ticket_reply_type', ticket_reply_time_worked = '$ticket_reply_time_worked' WHERE ticket_reply_id = $ticket_reply_id AND ticket_reply_type != 'Client'") or die(mysqli_error($mysqli));

    logAction("Ticket", "Reply", "$session_name edited ticket_reply", $client_id, $ticket_reply_id);

    flash_alert("Ticket reply updated");

    redirect();

}

if (isset($_POST['redact_ticket_reply'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_reply_id = intval($_POST['ticket_reply_id']);
    $ticket_reply = mysqli_real_escape_string($mysqli, $_POST['ticket_reply']);

    // Derive client_id from the reply's ticket (not from POST) to prevent IDOR bypass
    $reply_ticket_id = intval(getFieldById('ticket_replies', $ticket_reply_id, 'ticket_reply_ticket_id'));
    $client_id = intval(getFieldById('tickets', $reply_ticket_id, 'ticket_client_id'));

    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply = '$ticket_reply' WHERE ticket_reply_id = $ticket_reply_id");

    logAction("Ticket", "Reply", "$session_name redacted ticket_reply", $client_id, $ticket_reply_id);

    flash_alert("Ticket reply redacted");

    redirect();

}

if (isset($_GET['delete_ticket_reply'])) {
    validateCSRFToken($_GET['csrf_token']);
    enforceUserPermission('module_support', 2);

    $ticket_reply_id = intval($_GET['delete_ticket_reply']);
    $ticket_id = intval(getFieldById('ticket_replies', $ticket_reply_id, 'ticket_reply_ticket_id'));
    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));

    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "DELETE FROM ticket_attachments WHERE ticket_attachment_reply_id = $ticket_reply_id");
    mysqli_query($mysqli, "DELETE FROM ticket_replies WHERE ticket_reply_id = $ticket_reply_id");

    logAction("Ticket Reply", "Delete", "$session_name deleted a ticket reply", $client_id, $ticket_id);
    flash_alert("Reply deleted.", 'error');
    redirect();
}

if (isset($_GET['archive_ticket_reply'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_reply_id = intval($_GET['archive_ticket_reply']);

    $ticket_id = intval(getFieldById('ticket_replies', $ticket_reply_id, 'ticket_reply_ticket_id'));
    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_archived_at = NOW() WHERE ticket_reply_id = $ticket_reply_id");

    logAction("Ticket Reply", "Archive", "$session_name archived ticket_reply", $client_id, $ticket_reply_id);

    flash_alert("Ticket reply archived", 'error');

    redirect();

}

if (isset($_POST['merge_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']); // Child ticket ID to be closed
    $merge_into_ticket_id = intval($_POST['merge_into_ticket_id']); // Parent ticket id
    $merge_comment = sanitizeInput($_POST['merge_comment']); // Merge comment
    $move_replies = intval($_POST['merge_move_replies']); // Whether to move replies to the new parent ticket
    $ticket_reply_type = 'System'; // Default all auto-generated merge notes to System

    // Get current ticket details
    $sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_subject, ticket_details, ticket_first_response_at, ticket_client_id FROM tickets WHERE ticket_id = $ticket_id");
    if (mysqli_num_rows($sql) == 0) {
        flash_alert("No ticket with that ID found.", 'error');
        redirect();
    }
    // CURRENT ticket details
    $row = mysqli_fetch_assoc($sql);
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_subject = sanitizeInput($row['ticket_subject']);
    $ticket_details = mysqli_escape_string($mysqli, $row['ticket_details']);
    $ticket_first_response_at = sanitizeInput($row['ticket_first_response_at']);

    // Confirm access to the SOURCE ticket's client - checking only the
    // destination below let an attacker merge (and force-close) any other
    // client's ticket into one they legitimately have access to.
    $source_client_id = intval($row['ticket_client_id']);
    if ($source_client_id) {
        enforceClientAccess($source_client_id);
    }

    // NEW PARENT ticket details
    // Get merge into ticket id (as it may differ from the number)
    $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_number, ticket_client_id FROM tickets WHERE ticket_id = $merge_into_ticket_id");
    if (mysqli_num_rows($sql) == 0) {
        flash_alert("Cannot merge into that ticket.", 'error');
        redirect();
    }
    $merge_row = mysqli_fetch_assoc($sql);
    $client_id = intval($merge_row['ticket_client_id']);
    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }
    $merge_into_ticket_number = intval($merge_row['ticket_number']);
    if ($client_id) {
        $has_client = "&client_id=$client_id";
    } else {
        $has_client = "";
    }
    // Sanity check
    if ($ticket_id == $merge_into_ticket_id) {
        flash_alert("Cannot merge into the same ticket.", 'error');
        redirect();
    }

    // Move ticket replies from child > parent
    if ($move_replies) {
        mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_ticket_id = $merge_into_ticket_id WHERE ticket_reply_ticket_id = $ticket_id");
    }

    // Update current ticket
    if (empty($ticket_first_response_at)) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_first_response_at = NOW() WHERE ticket_id = $ticket_id");
    }

    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket $ticket_prefix$ticket_number merged into <a href=\"ticket.php?ticket_id=$merge_into_ticket_id\">$ticket_prefix$merge_into_ticket_number</a>. Comment: $merge_comment', ticket_reply_time_worked = '00:00:00', ticket_reply_type = '$ticket_reply_type', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . ticketClosedStatusId($mysqli) . ", ticket_resolved_at = NOW(), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id, ticket_merged_into_id = $merge_into_ticket_id WHERE ticket_id = $ticket_id") or die(mysqli_error($mysqli));
    approvalsWithdrawForClosedTickets($mysqli, ['ticket' => intval($ticket_id)], 'closed by ' . ($session_name ?? 'an agent'));   // IT-RT17: withdraw-on-close

    //Update new parent ticket
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket $ticket_prefix$ticket_number was merged into this ticket with comment: $merge_comment.<br><br><b>$ticket_subject</b><br>$ticket_details', ticket_reply_time_worked = '00:00:00', ticket_reply_type = '$ticket_reply_type', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $merge_into_ticket_id");

    mysqli_query($mysqli, "UPDATE tickets SET ticket_updated_at = NOW() WHERE ticket_id = $merge_into_ticket_id");

    logAction("Ticket", "Merged", "$session_name Merged ticket $ticket_prefix$ticket_number into $ticket_prefix$merge_into_ticket_number");

    customAction('ticket_merge', $ticket_id);

    flash_alert("Ticket merged into $ticket_prefix$merge_into_ticket_number");

    redirect("ticket.php?ticket_id=$merge_into_ticket_id$has_client");

}

if (isset($_POST['change_client_ticket'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $client_id = intval($_POST['new_client_id']);
    $contact_id = intval($_POST['new_contact_id']);

    // Confirm access to the ticket's CURRENT client before reassigning it - only
    // checking the destination (new_client_id) below let an attacker move any
    // other client's ticket into one they legitimately have access to.
    $current_client_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_client_id FROM tickets WHERE ticket_id = $ticket_id"));
    if (!$current_client_row) {
        flash_alert("No ticket with that ID found.", 'error');
        redirect();
    }
    $current_client_id = intval($current_client_row['ticket_client_id']);
    if ($current_client_id) {
        enforceClientAccess($current_client_id);
    }

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    // IR18: the new contact must belong to the new department (otherwise another department's contact PII and notifications attach to the ticket)
    if ($bad_ref = ticketReferenceOutsideClient($client_id, $contact_id)) {
        flash_alert("That $bad_ref does not belong to the selected department", 'error');
        redirect();
    }

    // IT-RT9: moving the ticket to another department must not carry its other references along. A project that does not belong to the new department is let go
    // (and only by somebody who may reach that project's department: the ticket is then leaving it, ticketMoveOutOfProjectBlocked); an asset, location or vendor that
    // does not belong there is cleared, and so are the additional assets. They stayed, and made the ticket's Edit form unsavable.
    $cur_ref = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_project_id, ticket_asset_id, ticket_location_id, ticket_vendor_id FROM tickets WHERE ticket_id = $ticket_id")) ?: [];
    $drop_project = intval($cur_ref['ticket_project_id'] ?? 0) > 0 && ticketProjectOutsideClient($mysqli, $client_id, intval($cur_ref['ticket_project_id']));
    if ($drop_project && ticketMoveOutOfProjectBlocked($mysqli, $ticket_id, 0)) {
        flash_alert("That ticket is in a project of a department you cannot access", 'error');
        redirect();
    }
    $keep_asset = intval($cur_ref['ticket_asset_id'] ?? 0) > 0 && !ticketReferenceOutsideClient($client_id, 0, intval($cur_ref['ticket_asset_id']));
    $keep_location = intval($cur_ref['ticket_location_id'] ?? 0) > 0 && !ticketReferenceOutsideClient($client_id, 0, 0, intval($cur_ref['ticket_location_id']));
    $keep_vendor = intval($cur_ref['ticket_vendor_id'] ?? 0) > 0 && !ticketReferenceOutsideClient($client_id, 0, 0, 0, intval($cur_ref['ticket_vendor_id']));
    $ref_sql = ($drop_project ? ', ticket_project_id = 0' : '') . ($keep_asset ? '' : ', ticket_asset_id = 0') . ($keep_location ? '' : ', ticket_location_id = 0') . ($keep_vendor ? '' : ', ticket_vendor_id = 0') . (intval($cur_ref['ticket_vendor_id'] ?? 0) > 0 && !$keep_vendor ? ', ticket_vendor_ticket_number = NULL' : '');   // IT-RT10: the vendor ticket number goes only with a vendor that is let go
    $extra_ids = [];
    $extra_res = mysqli_query($mysqli, "SELECT asset_id FROM ticket_assets WHERE ticket_id = $ticket_id");
    while ($extra_res && ($er = mysqli_fetch_row($extra_res))) {
        $extra_ids[] = intval($er[0]);
    }
    // IT-RT12: the whole move (replies, ticket row, key rotation, withdrawals, watchers, history) is ONE transaction: a failure part-way (an overlong history row used to throw after the
    // approvals were already deleted and the keys rotated) rolls everything back and the agent really is told nothing was saved
    $can_withdraw = lookupUserPermission('module_support') >= 3;   // deleting an approval is a level-3 action (delete_ticket_task_approver): a level-2 move never does it
    $previous_contact_id_for_guard = intval(getFieldById('tickets', $ticket_id, 'ticket_contact_id'));
    // IT-RT15: THE sign-off rule (approvalGateLockedFor) replaces the R13/R14 "self contact" guard (which a named second contact, another e-mail or a same-department contact
    // change walked around): below level 3 neither the department nor the contact of a ticket with a pending client approval changes, whoever the contact is.
    if (($current_client_id !== $client_id || $previous_contact_id_for_guard !== $contact_id) && approvalGateLockedFor($mysqli, ['ticket' => $ticket_id])) {
        approvalGateDeny("move ticket #$ticket_id to another department or change its contact", $current_client_id, $ticket_id);
    }
    if (approvalTicketContactSetDenied($mysqli, $ticket_id, $previous_contact_id_for_guard, $contact_id, lookupUserPermission('module_support'))) {   // IT-RT19
        approvalGateDeny("move ticket #$ticket_id to a contact no level-3 user has vetted", $current_client_id, $ticket_id, 'Ticket', false, 'that contact\'s e-mail address was never checked by a level-3 user');
    }
    if ($current_client_id === $client_id && $previous_contact_id_for_guard === $contact_id) {
        // IT-RT15: nothing to change (it used to turn every reply internal, rotate the guest key and write a "changed ticket client contact" audit row)
        flash_alert("The ticket already has that department and contact. Nothing was changed.");
        redirect();
    }
    $withdrawn_ids = [];
    $kept_unanswerable = 0;
    mysqli_begin_transaction($mysqli);
    try {

    // IT-RT13: the additional assets of another department are let go INSIDE the transaction (a rolled-back move used to keep losing them)
    foreach ($extra_ids as $extra_id) {
        if (ticketReferenceOutsideClient($client_id, 0, $extra_id)) {
            mysqli_query($mysqli, "DELETE FROM ticket_assets WHERE ticket_id = $ticket_id AND asset_id = $extra_id");
        }
    }

    // Set any/all existing replies to internal
    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_type = 'Internal' WHERE ticket_reply_ticket_id = $ticket_id");

    // Update ticket client & contact (IT-DS-twin-R14: the previous contact's emailed guest link stops working)
    $previous_contact_id = intval(getFieldById('tickets', $ticket_id, 'ticket_contact_id'));
    // IR35 / IT-DS-117: the ticket keeps its contract only when that contract belongs to the new department (or to none); otherwise it is detached
    mysqli_query($mysqli, "UPDATE tickets SET ticket_client_id = $client_id, ticket_contact_id = $contact_id, ticket_contract_id = IF(ticket_contract_id IN (SELECT contract_id FROM contracts WHERE contract_client_id IS NULL OR contract_client_id = 0 OR contract_client_id = $client_id), ticket_contract_id, NULL)$ref_sql WHERE ticket_id = $ticket_id LIMIT 1");
    $moved_department = $current_client_id !== $client_id;
    $move_note = '';
    $pending_rekeyed = 0;
    $dropped_watchers = 0;
    if ($previous_contact_id !== $contact_id || $moved_department) {
        // IT-RT11: a moved ticket (watchers are dropped below) or a changed contact: the guest-view link and EVERY client approval link (also the answered ones, which still
        // show the ticket's subject and details) get new keys, whatever the old contact was and whether the contact id changed or stayed 0
        ticketRotateGuestKey($mysqli, $ticket_id);
        $pending_rekeyed = ticketRotateClientApprovalKeys($mysqli, $ticket_id, !$moved_department);   // IT-RT12: a contact-only change re-keys the 'any' approvals only
        if (!$moved_department && $pending_rekeyed > 0) {
            $move_note .= " $pending_rekeyed pending client approval(s) addressed to the previous contact were re-keyed (the old e-mailed link stopped working): ask again if the new contact needs one (asking a client approval is a level-3 action; the new request replaces the old pending one).";
        }
        if ($moved_department && $pending_rekeyed > 0) {
            // A pending approval nobody in the new department can answer would block its task. Nothing is re-sent on a move, so "can answer" means a portal login (IT-RT12: the
            // e-mail rule counted an address nobody will mail). Only a level-3 user withdraws them (IT-RT12: a level-2 technician bounced the ticket through "no department"
            // and back to delete a client sign-off gate); a level-2 move leaves them pending (re-keyed) for a level-3 user to clear, and never withdraws on a move to no department.
            $pend = mysqli_query($mysqli, "SELECT approval_id, approval_type FROM task_approvals JOIN tasks ON task_id = approval_task_id WHERE task_ticket_id = $ticket_id AND approval_scope = 'client' AND approval_status = 'pending'");
            while ($pend && ($pa = mysqli_fetch_assoc($pend))) {
                if ($client_id < 1 || !taskClientApprovalReachable($mysqli, (string) $pa['approval_type'], $client_id, $contact_id, true, true)) {
                    if ($can_withdraw && $client_id > 0) {
                        mysqli_query($mysqli, "DELETE FROM task_approvals WHERE approval_id = " . intval($pa['approval_id']));
                        approvalRecipientsPurge($mysqli);   // IT-RT17
                        $withdrawn_ids[] = intval($pa['approval_id']);
                    } else {
                        $kept_unanswerable++;
                    }
                }
            }
            $withdrawn = count($withdrawn_ids);
            $move_note .= " $pending_rekeyed pending client approval(s) were re-keyed (the old e-mailed links stopped working; nothing was re-sent)"
                . ($withdrawn > 0 ? ", $withdrawn of them withdrawn because nobody in the new department can answer them in its portal: a level-3 user asks again if needed" : '')
                . ($kept_unanswerable > 0 ? ($client_id < 1
                    ? ", $kept_unanswerable of them were kept because the ticket has no department to answer them: ask again once it has one (asking a client approval is a level-3 action; the new request replaces the old pending one)"
                    : ", $kept_unanswerable of them cannot be answered by the new department and were kept (only a level-3 user withdraws approvals): ask again (asking a client approval is a level-3 action; the new request replaces the old pending one)") : '') . '.';
        }
    }
    $internal_stuck = 0;
    if ($moved_department) {
        // IT-RT13: a pending internal approval of a NAMED approver who cannot open the new department can never be answered (approve_ticket_task refuses them there). It stays
        // (an approval gate is never dropped by a move, whoever moves), is counted in the flash, the history row and the audit log, and a level-3 user clears or re-assigns it.
        require_once __DIR__ . '/../../includes/task_approval_guard.php';
        $ires = mysqli_query($mysqli, "SELECT approval_id, approval_required_user_id FROM task_approvals JOIN tasks ON task_id = approval_task_id WHERE task_ticket_id = $ticket_id AND approval_scope = 'internal' AND approval_type = 'specific' AND approval_status = 'pending'");
        while ($ires && ($ia = mysqli_fetch_assoc($ires))) {
            if (!taskApproverEligible($mysqli, intval($ia['approval_required_user_id']), $client_id)) {
                $internal_stuck++;
            }
        }
        if ($internal_stuck > 0) {
            $move_note .= " $internal_stuck pending internal approval(s) name an agent who cannot open the new department and were kept: a level-3 user has to delete them and choose another approver.";
        }
    }
    if ($moved_department) {
        // IT-RT10: the ticket has left its department: its external watchers no longer follow the ticket, and a dropped project takes its milestone and project labels off the
        // ticket's tasks (they were still shown to the new department)
        $dropped_watchers = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id"))[0] ?? 0);
        mysqli_query($mysqli, "DELETE FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");
        if ($dropped_watchers > 0) {
            $move_note .= " $dropped_watchers watcher(s) were removed.";
        }
        if ($drop_project) {
            mysqli_query($mysqli, "UPDATE tasks SET task_milestone_id = NULL WHERE task_ticket_id = $ticket_id");
            mysqli_query($mysqli, "DELETE task_label_links FROM task_label_links JOIN tasks ON tasks.task_id = task_label_links.task_id JOIN task_labels ON task_labels.label_id = task_label_links.label_id WHERE tasks.task_ticket_id = $ticket_id AND task_labels.label_project_id IS NOT NULL");
        }
        {   // IT-RT13: every department move leaves a history row (a plain move used to leave none)
            // a SHORT summary (the long text is the flash): ticket_history_description is varchar(255); the agent name goes in raw and is escaped once
            $hist_status = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT ticket_status_name FROM tickets LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id WHERE ticket_id = $ticket_id"))[0] ?? '');
            // IT-RT13: the counts come FIRST and the agent name is cut, so a long name can never push them out of the 255 bytes
            $hist_text = "Department changed: $pending_rekeyed approval(s) re-keyed, " . count($withdrawn_ids) . " withdrawn, $kept_unanswerable kept, $dropped_watchers watcher(s) removed" . ($internal_stuck > 0 ? ", $internal_stuck internal approval(s) stuck" : '') . ", by " . mb_strcut(logPlain($session_name), 0, 60);
            mysqli_query($mysqli, "INSERT INTO ticket_history SET ticket_history_status = '" . mysqli_real_escape_string($mysqli, mb_strcut($hist_status, 0, 200)) . "', ticket_history_description = '" . mysqli_real_escape_string($mysqli, mb_strcut($hist_text, 0, 255)) . "', ticket_history_ticket_id = $ticket_id");
        }
    }
    if (mysqli_errno($mysqli)) {
        throw new mysqli_sql_exception(mysqli_error($mysqli), mysqli_errno($mysqli));   // exception mode is off in some runners: a failed statement still rolls the move back
    }
    mysqli_commit($mysqli);

    } catch (Throwable $e) {
        mysqli_rollback($mysqli);
        // IT-RT13: the known "value too long / out of range" codes still go to the shared post guard; any other database failure (deadlock, lock wait, a trigger) used to be a blank HTTP 500
        if ($e instanceof mysqli_sql_exception && !in_array((int) $e->getCode(), [1406, 1264, 1265, 1366, 1292], true)) {
            error_log('change_client_ticket: move rolled back: ' . $e->getMessage());
            flash_alert('The department move failed and nothing was changed. Try again.', 'error');
            redirect();
        }
        throw $e;
    }

    if (!$moved_department && $previous_contact_id !== $contact_id) {
        // IT-RT14: a contact-only change leaves a history row (the move branch above writes its own)
        ticketHistoryNote($mysqli, $ticket_id, "Contact changed" . ($pending_rekeyed > 0 ? " ($pending_rekeyed approval(s) re-keyed)" : '') . ": ", logPlain("contact #$previous_contact_id to #$contact_id by $session_name"));
    }
    // IT-RT14: the audit row names the old and the new department and the counts (it said only "changed ticket client", logged under the NEW department)
    logAction("Ticket", "Change", "$session_name changed ticket client" . ($moved_department ? " from department #$current_client_id to #$client_id" : " contact (department #$client_id)") . ": $pending_rekeyed approval(s) re-keyed, " . count($withdrawn_ids) . " withdrawn, $kept_unanswerable kept, $dropped_watchers watcher(s) removed", $client_id, $ticket_id);
    // IT-RT12: every withdrawal is audited by itself (as delete_ticket_task_approver does), and so is a pending approval a level-2 move could not withdraw
    foreach ($withdrawn_ids as $wid) {
        logAction("Task", "Delete", "$session_name withdrew client approval #$wid while moving ticket #$ticket_id to another department (nobody there can answer it)", $client_id, $ticket_id);
    }
    if ($internal_stuck > 0) {
        logAction("Task", "Modify", "$session_name moved ticket #$ticket_id to another department: $internal_stuck pending internal approval(s) name an agent who cannot open the new department and were kept", $client_id, $ticket_id);
    }
    if ($kept_unanswerable > 0) {
        logAction("Task", "Modify", "$session_name moved ticket #$ticket_id to another department: $kept_unanswerable pending client approval(s) nobody there can answer were kept (" . ($client_id < 1 ? "the ticket has no department to answer them" : "only a level-3 user withdraws approvals") . ")", $client_id, $ticket_id);
    }

    customAction('ticket_update', $ticket_id);

    flash_alert("Ticket department updated." . $move_note);

    redirect();

}

if (isset($_GET['resolve_ticket'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_GET['resolve_ticket']);

    $sql = mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id");
    $row = mysqli_fetch_assoc($sql);
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_first_response_at = sanitizeInput($row['ticket_first_response_at']);
    $client_id = intval($row['ticket_client_id']);

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    // Block resolve if unsigned dedicated outtake form exists
    $sql_outtake_check = mysqli_query($mysqli, "SELECT COUNT(*) FROM ticket_outtake_forms WHERE outtake_ticket_id = $ticket_id AND outtake_signed_at IS NULL");
    if (intval(mysqli_fetch_row($sql_outtake_check)[0]) > 0) {
        flash_alert("Cannot resolve ticket — there is an unsigned outtake form. Have the customer sign it first.", "error");
        redirect();
    }

    // Block resolve if outtake worksheet not finalized
    $sql_ws_outtake = mysqli_query($mysqli, "SELECT COUNT(*) FROM ticket_worksheets WHERE worksheet_ticket_id = $ticket_id AND worksheet_is_outtake = 1 AND worksheet_completed_at IS NULL");
    if (intval(mysqli_fetch_row($sql_ws_outtake)[0]) > 0) {
        flash_alert("Cannot resolve ticket — there is an unfinalized outtake worksheet. Finalize it first.", "error");
        redirect();
    }

    // Mark FR
    if (empty($ticket_first_response_at)) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_first_response_at = NOW() WHERE ticket_id = $ticket_id");
    }

    // Resolve and immediately close
    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . ticketClosedStatusId($mysqli) . ", ticket_resolved_at = NOW(), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id WHERE ticket_id = $ticket_id");
    approvalsWithdrawForClosedTickets($mysqli, ['ticket' => intval($ticket_id)], 'closed by ' . ($session_name ?? 'an agent'));   // IT-RT17: withdraw-on-close
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket closed.', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

    logAction("Ticket", "Resolved", "$session_name resolved ticket $ticket_prefix$ticket_number (ID: $ticket_id)", $client_id, $ticket_id);
    logAction("Ticket", "Closed", "$session_name closed ticket $ticket_prefix$ticket_number via resolve", $client_id, $ticket_id);
    queueWebhookEvent('ticket.resolved', getWebhookTicketPayload($ticket_id));

    customAction('ticket_resolve', $ticket_id);
    customAction('ticket_close', $ticket_id);

    // Client notification email
    if ((!empty($config_smtp_host) || !empty($config_smtp_provider)) && $config_ticket_client_general_notifications == 1) {

        // Get details
        $ticket_sql = mysqli_query($mysqli, "SELECT contact_name, contact_email, ticket_prefix, ticket_number, ticket_subject, ticket_status_name, ticket_assigned_to, ticket_url_key FROM tickets
            LEFT JOIN clients ON ticket_client_id = client_id
            LEFT JOIN contacts ON ticket_contact_id = contact_id
            LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
            WHERE ticket_id = $ticket_id
        ");
        $row = mysqli_fetch_assoc($ticket_sql);

        $contact_name = sanitizeInput($row['contact_name']);
        $contact_email = sanitizeInput($row['contact_email']);
        $ticket_prefix = sanitizeInput($row['ticket_prefix']);
        $ticket_number = intval($row['ticket_number']);
        $ticket_subject = sanitizeInput($row['ticket_subject']);
        $ticket_assigned_to = intval($row['ticket_assigned_to']);
        $ticket_status = sanitizeInput($row['ticket_status_name']);
        $url_key = sanitizeInput($row['ticket_url_key']);

        // Sanitize Config vars from get_settings.php
        $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
        $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
        $config_base_url = sanitizeInput($config_base_url);

        $ticket_from = resolveTicketFromIdentity($ticket_id);

        // Get Company Info
        $sql = mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies WHERE company_id = 1");
        $row = mysqli_fetch_assoc($sql);
        $company_name = sanitizeInput($row['company_name']);
        $company_phone = sanitizeInput(formatPhoneNumber($row['company_phone'], $row['company_phone_country_code']));

        // EMAIL
        $csat_rating_html = ($config_ticket_csat_enable == 1) ? csatEmailRatingLinksHtml($config_base_url, $ticket_id, $url_key) : '';
        $mt = renderMailTemplate($mysqli, 'ticket_resolved', [
            'contact_name' => $contact_name, 'ticket_number' => "$ticket_prefix$ticket_number", 'subject' => $ticket_subject,
            'status' => $ticket_status, 'portal_link' => "https://$config_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=$url_key",
            'company_name' => $company_name, 'company_phone' => $company_phone, 'from_email' => $config_ticket_from_email,
            'ticket_reply' => '', 'csat_rating_html' => $csat_rating_html,
        ]);

        if ($mt !== null) {
            $subject = $mt['subject'];
            $body = $mt['body'];

            // Check email valid
            if (filter_var($contact_email, FILTER_VALIDATE_EMAIL)) {

                $data = [];

                // Email Ticket Contact
                // Queue Mail

                $data[] = [
                    'from' => $ticket_from['email'],
                    'from_name' => $ticket_from['name'],
                    'recipient' => $contact_email,
                    'recipient_name' => $contact_name,
                    'subject' => $subject,
                    'body' => $body
                ];
            }

            // Also Email all the watchers
            $sql_watchers = mysqli_query($mysqli, "SELECT watcher_email FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");
            $body .= "<br><br>----------------------------------------<br>YOU ARE A COLLABORATOR ON THIS TICKET";
            while ($row = mysqli_fetch_assoc($sql_watchers)) {
                $watcher_email = sanitizeInput($row['watcher_email']);

                // Queue Mail
                $data[] = [
                    'from' => $ticket_from['email'],
                    'from_name' => $ticket_from['name'],
                    'recipient' => $watcher_email,
                    'recipient_name' => $watcher_email,
                    'subject' => $subject,
                    'body' => $body
                ];
            }
            addToMailQueue($data);
        }
    }
    //End Mail IF

    flash_alert("Ticket closed");

    redirect('/agent/tickets.php?status=Closed');

}

if (isset($_GET['close_ticket'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_GET['close_ticket']);
    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    // Block close if unsigned dedicated outtake form exists
    $sql_ot_close = mysqli_query($mysqli, "SELECT COUNT(*) FROM ticket_outtake_forms WHERE outtake_ticket_id = $ticket_id AND outtake_signed_at IS NULL");
    if (intval(mysqli_fetch_row($sql_ot_close)[0]) > 0) {
        flash_alert("Cannot close ticket — there is an unsigned outtake form. Have the customer sign it first.", "error");
        redirect();
    }

    // Block close if outtake worksheet not finalized
    $sql_ws_ot_close = mysqli_query($mysqli, "SELECT COUNT(*) FROM ticket_worksheets WHERE worksheet_ticket_id = $ticket_id AND worksheet_is_outtake = 1 AND worksheet_completed_at IS NULL");
    if (intval(mysqli_fetch_row($sql_ws_ot_close)[0]) > 0) {
        flash_alert("Cannot close ticket — there is an unfinalized outtake worksheet. Finalize it first.", "error");
        redirect();
    }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . ticketClosedStatusId($mysqli) . ", ticket_resolved_at = NOW(), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id WHERE ticket_id = $ticket_id") or die(mysqli_error($mysqli));
    approvalsWithdrawForClosedTickets($mysqli, ['ticket' => intval($ticket_id)], 'closed by ' . ($session_name ?? 'an agent'));   // IT-RT17: withdraw-on-close
    slaStampResponseIfMissing($mysqli, $ticket_id);

    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket closed.', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

    logAction("Ticket", "Closed", "$session_name closed ticket ID $ticket_id", $client_id, $ticket_id);

    customAction('ticket_close', $ticket_id);

    // Client notification email
    if ((!empty($config_smtp_host) || !empty($config_smtp_provider)) && $config_ticket_client_general_notifications == 1) {

        // Get details
        $ticket_sql = mysqli_query($mysqli, "SELECT contact_name, contact_email, ticket_prefix, ticket_number, ticket_subject, ticket_url_key FROM tickets
            LEFT JOIN clients ON ticket_client_id = client_id
            LEFT JOIN contacts ON ticket_contact_id = contact_id
            WHERE ticket_id = $ticket_id
        ");
        $row = mysqli_fetch_assoc($ticket_sql);

        $contact_name = sanitizeInput($row['contact_name']);
        $contact_email = sanitizeInput($row['contact_email']);
        $ticket_prefix = sanitizeInput($row['ticket_prefix']);
        $ticket_number = intval($row['ticket_number']);
        $ticket_subject = sanitizeInput($row['ticket_subject']);
        $url_key = sanitizeInput($row['ticket_url_key']);

        // Sanitize Config vars from get_settings.php
        $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
        $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
        $config_base_url = sanitizeInput($config_base_url);

        $ticket_from = resolveTicketFromIdentity($ticket_id);

        // Get Company Info
        $sql = mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies WHERE company_id = 1");
        $row = mysqli_fetch_assoc($sql);
        $company_name = sanitizeInput($row['company_name']);
        $company_phone = sanitizeInput(formatPhoneNumber($row['company_phone'], $row['company_phone_country_code']));

        // EMAIL
        $csat_rating_html = ($config_ticket_csat_enable == 1) ? csatEmailRatingLinksHtml($config_base_url, $ticket_id, $url_key) : '';
        $mt = renderMailTemplate($mysqli, 'ticket_closed', [
            'contact_name' => $contact_name, 'ticket_number' => "$ticket_prefix$ticket_number", 'subject' => $ticket_subject,
            'portal_link' => "https://$config_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=$url_key",
            'company_name' => $company_name, 'company_phone' => $company_phone, 'from_email' => $config_ticket_from_email,
            'csat_rating_html' => $csat_rating_html,
        ]);

        if ($mt !== null) {
            $subject = $mt['subject'];
            $body = $mt['body'];

            // Check email valid
            if (filter_var($contact_email, FILTER_VALIDATE_EMAIL)) {

                $data = [];

                // Email Ticket Contact
                // Queue Mail

                $data[] = [
                    'from' => $ticket_from['email'],
                    'from_name' => $ticket_from['name'],
                    'recipient' => $contact_email,
                    'recipient_name' => $contact_name,
                    'subject' => $subject,
                    'body' => $body
                ];
            }

            // Also Email all the watchers
            $sql_watchers = mysqli_query($mysqli, "SELECT watcher_email FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");
            $body .= "<br><br>----------------------------------------<br>YOU ARE A COLLABORATOR ON THIS TICKET";
            while ($row = mysqli_fetch_assoc($sql_watchers)) {
                $watcher_email = sanitizeInput($row['watcher_email']);

                // Queue Mail
                $data[] = [
                    'from' => $ticket_from['email'],
                    'from_name' => $ticket_from['name'],
                    'recipient' => $watcher_email,
                    'recipient_name' => $watcher_email,
                    'subject' => $subject,
                    'body' => $body
                ];
            }
            addToMailQueue($data);
        }
    }
    //End Mail IF

    flash_alert("Ticket closed");

    redirect();

}

if (isset($_GET['reopen_ticket'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_GET['reopen_ticket']);

    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    // Clear any pending scheduled reopen too - it no longer applies once the
    // ticket is manually reopened ahead of it.
    mysqli_query($mysqli, "UPDATE tickets SET " . ticketReopenSql() . "ticket_status = 2, ticket_resolved_at = NULL, ticket_closed_at = NULL, ticket_closed_by = 0, ticket_reopen_at = NULL WHERE ticket_id = $ticket_id");

    logAction("Ticket", "Reopened", "$session_name reopened ticket ID $ticket_id", $client_id, $ticket_id);

    customAction('ticket_update', $ticket_id);

    flash_alert("Ticket re-opened");

    redirect();

}

if (isset($_POST['schedule_ticket_reopen']) || isset($_POST['clear_ticket_reopen'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_client_id, ticket_closed_at, ticket_prefix, ticket_number FROM tickets WHERE ticket_id = $ticket_id"));
    $client_id = intval($row['ticket_client_id'] ?? 0);
    $ticket_ref = ($row['ticket_prefix'] ?? '') . ($row['ticket_number'] ?? '');

    if ($client_id) {
        enforceClientAccess();
    }

    if (isset($_POST['clear_ticket_reopen'])) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_reopen_at = NULL WHERE ticket_id = $ticket_id");
        logAction("Ticket", "Edit", "$session_name cleared the scheduled reopen for ticket $ticket_ref", $client_id, $ticket_id);
        flash_alert("Scheduled reopen cleared");
        redirect();
    }

    // Only meaningful on a ticket that's actually closed - the modal itself
    // disables the date field and submit button in that case, but a request
    // crafted directly against this endpoint still needs the same guard.
    if (empty($row['ticket_closed_at'])) {
        flash_alert("Resolve/close the ticket first, then schedule the reopen.", "error");
        redirect();
    }

    $reopen_ts = strtotime($_POST['reopen_at'] ?? '');
    if (!$reopen_ts || $reopen_ts <= time()) {
        flash_alert("Pick a reopen date/time in the future.", "error");
        redirect();
    }
    $reopen_at_sql = date('Y-m-d H:i:s', $reopen_ts);
    $reopen_at_display = date('M j, Y g:i A', $reopen_ts);

    mysqli_query($mysqli, "UPDATE tickets SET ticket_reopen_at = '$reopen_at_sql' WHERE ticket_id = $ticket_id");
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Scheduled to automatically reopen on $reopen_at_display.', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

    logAction("Ticket", "Edit", "$session_name scheduled ticket $ticket_ref to reopen on $reopen_at_display", $client_id, $ticket_id);

    flash_alert("Ticket will automatically reopen on $reopen_at_display");

    redirect();

}


if (isset($_POST['export_tickets_csv'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    // Per-agent client access restriction (mirrors the ticket list view)
    $export_access_clause = '';
    if (!empty($client_access_string)) {
        $export_access_clause = "AND ticket_client_id IN (0,$client_access_string)";
    }

    if ($_POST['client_id']) {
        $client_id = intval($_POST['client_id']);
        enforceClientAccess();
        $client_query = "WHERE ticket_client_id = $client_id $export_access_clause";
        $client_name = getFieldById('clients', $client_id, 'client_name');
        $file_name_prepend = "$client_name-";
    } else {
        $client_id = 0;
        $client_name = '';
        $file_name_prepend = "$session_company_name-";
        $client_query = $export_access_clause ? "WHERE 1=1 $export_access_clause" : '';
    }

    $sql = mysqli_query(
        $mysqli,
        "SELECT * FROM tickets
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        $client_query ORDER BY ticket_number ASC"
    );

    if ($sql->num_rows > 0) {
        $delimiter = ",";
        $enclosure = '"';
        $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
        $filename = sanitize_filename($file_name_prepend . "Tickets-" . date('Y-m-d_H-i-s') . ".csv");

        //create a file pointer
        $f = fopen('php://memory', 'w');

        //set column headers
        $fields = array('Ticket Number', 'Priority', 'Status', 'Subject', 'Date Opened', 'Date Resolved', 'Date Closed');
        fputcsv($f, $fields, $delimiter, $enclosure, $escape);

        //output each row of the data, format line as csv and write to file pointer
        while ($row = $sql->fetch_assoc()) {
            $lineData = array($config_ticket_prefix . $row['ticket_number'], $row['ticket_priority'], $row['ticket_status_name'], $row['ticket_subject'], $row['ticket_created_at'], $row['ticket_resolved_at'], $row['ticket_closed_at']);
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
    exit;

}


if (isset($_POST['edit_ticket_schedule'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id       = intval($_POST['ticket_id']);
    $onsite          = intval($_POST['onsite']);
    $schedule        = sanitizeInput($_POST['scheduled_date_time']);
    $schedule_end_raw= sanitizeInput($_POST['scheduled_end_time'] ?? '');
    $appt_notes      = sanitizeInput($_POST['appointment_notes'] ?? '');
    $schedule_end    = $schedule_end_raw ?: null;
    $ticket_link     = "client/ticket.php?id=$ticket_id";
    $full_ticket_url = "https://$config_base_url/client/ticket.php?id=$ticket_id";
    $ticket_link_html = "<a href=\"$full_ticket_url\">$ticket_link</a>";

    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));
    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    $schedule_end_sql = $schedule_end ? "'$schedule_end'" : 'NULL';
    mysqli_query($mysqli,"UPDATE tickets
        SET ticket_schedule = '$schedule',
            ticket_schedule_end = $schedule_end_sql,
            ticket_appointment_notes = '$appt_notes',
            ticket_onsite = $onsite
        WHERE ticket_id = $ticket_id"
    );

    // Sync to Outlook Calendar for the assigned technician
    syncTicketToOutlook($ticket_id);

    // Check for other conflicting scheduled items based on 2 hr window
    //TODO make this configurable
    $start = date('Y-m-d H:i:s', strtotime($schedule) - 7200);
    $end = date('Y-m-d H:i:s', strtotime($schedule) + 7200);
    // Only list conflicts in departments this user may see (pentest F-03)
    $conflict_scope = ($client_access_string && !$session_is_admin) ? "AND (ticket_client_id = 0 OR ticket_client_id IN ($client_access_string))" : '';
    $sql = mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_schedule BETWEEN '$start' AND '$end' AND ticket_id != $ticket_id $conflict_scope");
    if (mysqli_num_rows($sql) > 0) {
        $conflicting_tickets = [];
        while ($row = mysqli_fetch_assoc($sql)) {
            $conflicting_tickets[] = $row['ticket_id'] . " - " . $row['ticket_subject'] . " @ " . $row['ticket_schedule'];
        }
    }
    $sql = mysqli_query($mysqli, "SELECT * FROM tickets
        LEFT JOIN clients ON ticket_client_id = client_id
        LEFT JOIN contacts ON ticket_contact_id = contact_id
        LEFT JOIN locations on contact_location_id = location_id
        LEFT JOIN users ON ticket_assigned_to = user_id
        WHERE ticket_id = $ticket_id
    ");

    $row = mysqli_fetch_assoc($sql);

    $client_name = sanitizeInput($row['client_name']);
    $contact_name = sanitizeInput($row['contact_name']);
    $contact_email = sanitizeInput($row['contact_email']);
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_subject = sanitizeInput($row['ticket_subject']);
    $user_name = sanitizeInput($row['user_name']);
    $user_email = sanitizeInput($row['user_email']);
    $cal_subject = $ticket_number . ": " . $client_name . " - " . $ticket_subject;
    require_once dirname(__DIR__, 2) . '/includes/ticket_text.php';
    // the invite is plain text: decode the stored HTML, one line, and cut by characters so nothing is left half
    $ticket_details_truncated = mb_substr(trim((string) preg_replace('/\s+/u', ' ', rivetTicketPlain($row['ticket_details']))), 0, 100);
    $cal_description = $ticket_details_truncated . " - " . $full_ticket_url;
    $cal_location = sanitizeInput($row["location_address"]);
    $email_datetime = date('l, F j, Y \a\t g:ia', strtotime($schedule));

    if ($client_id) {
        $client_uri = "&client_id=$client_id";
    } else {
        $client_uri = '';
    }

    // Sanitize Config Vars
    $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
    $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
    $session_company_name = sanitizeInput($session_company_name);

    $ticket_from = resolveTicketFromIdentity($ticket_id);

    /// Create iCal event
    $cal_str = createiCalStr($schedule, $cal_subject, $cal_description, $cal_location, $schedule_end);

    // Notify the agent of the scheduled work
    $data[] = [
            'from' => $ticket_from['email'],
            'from_name' => $ticket_from['name'],
            'recipient' => $user_email,
            'recipient_name' => $user_name,
            'subject' => "Ticket Scheduled - [$ticket_prefix$ticket_number] - $ticket_subject",
            'body' => "Hello, " . $user_name . "<br><br>The ticket regarding $ticket_subject has been scheduled for $email_datetime.<br><br>--------------------------------<br><a href=\"https://$config_base_url/agent/ticket.php?ticket_id=$ticket_id$client_uri\">$ticket_link</a><br>--------------------------------<br><br>Please do not reply to this email. <br><br>Ticket: $ticket_prefix$ticket_number<br>Subject: $ticket_subject<br>Portal: https://$config_base_url/agent/ticket.php?ticket_id=$ticket_id$client_uri<br><br>~<br>$session_company_name<br>Support Department<br>$config_ticket_from_email",
            'cal_str' => $cal_str
        ];

    if ($config_ticket_client_general_notifications) {
        // Notify the ticket contact of the scheduled work
        $data[] = [
            'from' => $ticket_from['email'],
            'from_name' => $ticket_from['name'],
            'recipient' => $contact_email,
            'recipient_name' => $contact_name,
            'subject' => "Ticket Scheduled - [$ticket_prefix$ticket_number] - $ticket_subject",
            'body' => "<div class='header'>
                                Hello, $contact_name
                            </div>
                            Your ticket regarding $ticket_subject has been scheduled for $email_datetime.
                            <br><br>
                            <a href='https://$config_base_url/client/ticket.php?id=$ticket_id' class='link-button'>Access your ticket here</a>
                            <br><br>
                            Please do not reply to this email.
                            <br><br>
                            <strong>Ticket:</strong> $ticket_prefix$ticket_number<br>
                            <strong>Subject:</strong> $ticket_subject<br>
                            <br><br>
                            <div class='footer'>
                                ~<br>
                                $session_company_name<br>
                                Support Department<br>
                                $config_ticket_from_email<br>
                            </div>
                            <div class='no-reply'>
                                This is an automated message. Please do not reply directly to this email.
                            </div>",
            'cal_str' => $cal_str
        ];

        // Notify the watchers of the scheduled work
        $sql_watchers = mysqli_query($mysqli, "SELECT watcher_email FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");

        while ($row = mysqli_fetch_assoc($sql_watchers)) {
            $watcher_email = sanitizeInput($row['watcher_email']);
            $data[] = [
                'from' => $ticket_from['email'],
                'from_name' => $ticket_from['name'],
                'recipient' => $watcher_email,
                'recipient_name' => $watcher_email,
                'subject' => "Ticket Scheduled - [$ticket_prefix$ticket_number] - $ticket_subject",
                'body' => nullable_htmlentities("<div class='header'>
            Hello,
        </div>
        The ticket regarding $ticket_subject has been scheduled for $email_datetime.
        <br><br>
        <a href='https://$config_base_url/client/ticket.php?id=$ticket_id' class='link-button'>$ticket_link</a>
        <br><br>
        Please do not reply to this email.
        <br><br>
        <strong>Ticket:</strong> $ticket_prefix$ticket_number<br>
        <strong>Subject:</strong> $ticket_subject<br>
        <strong>Portal:</strong> <a href='https://$config_base_url/client/ticket.php?id=$ticket_id'>Access the ticket here</a>
        <br><br>
        <div class='footer'>
            ~<br>
            $session_company_name<br>
            Support Department<br>
            $config_ticket_from_email<br>
        </div>
        <div class='no-reply'>
            This is an automated message. Please do not reply directly to this email.
        </div>"),
                'cal_str' => $cal_str
            ];
        }
    }

    // Send
    $response = addToMailQueue($data);

    // Update ticket reply
    $ticket_reply_note = "Ticket scheduled for $email_datetime " . (boolval($onsite) ? '(onsite).' : '(remote).');
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$ticket_reply_note', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

    logAction("Ticket", "Edit", "$session_name edited ticket schedule", $client_id, $ticket_id);

    customAction('ticket_schedule', $ticket_id);

    if (empty($conflicting_tickets)) {
        flash_alert("Ticket scheduled for $email_datetime");
        redirect();
    } else {
        $_SESSION['alert_type'] = "error";
        flash_alert("Ticket scheduled for $email_datetime. Yet there are conflicting tickets scheduled for the same time: <br>" . implode(", <br>", $conflicting_tickets), 'error');
        redirect("calendar.php");
    }

}

if (isset($_GET['cancel_ticket_schedule'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_GET['cancel_ticket_schedule']);

    $sql = mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id");
    $row = mysqli_fetch_assoc($sql);

    $client_id = intval($row['ticket_client_id']);
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_subject = sanitizeInput($row['ticket_subject']);
    $ticket_schedule = sanitizeInput($row['ticket_schedule']);
    $ticket_cal_str = sanitizeInput($row['ticket_cal_str']);

    // Don't Enforce Client Access if Ticket doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    if ($client_id) {
        $client_uri = "&client_id=$client_id";
    } else {
        $client_uri = '';
    }

    // Remove Outlook Calendar event before clearing schedule
    deleteOutlookCalendarEvent($ticket_id);

    mysqli_query($mysqli, "UPDATE tickets SET ticket_schedule = NULL, ticket_schedule_end = NULL, ticket_appointment_notes = NULL WHERE ticket_id = $ticket_id");

    // Sanitize Config Vars
    $config_ticket_from_email = sanitizeInput($config_ticket_from_email);
    $config_ticket_from_name = sanitizeInput($config_ticket_from_name);
    $session_company_name = sanitizeInput($session_company_name);

    $ticket_from = resolveTicketFromIdentity($ticket_id);

    //Create iCal event
    $cal_str = createiCalStrCancel($ticket_cal_str);

    //Send emails

    $sql = mysqli_query($mysqli, "SELECT * FROM tickets
        LEFT JOIN clients ON ticket_client_id = client_id
        LEFT JOIN contacts ON ticket_contact_id = contact_id
        LEFT JOIN locations on contact_location_id = location_id
        LEFT JOIN users ON ticket_assigned_to = user_id
        WHERE ticket_id = $ticket_id
    ");
    $row = mysqli_fetch_assoc($sql);

    $client_id = intval($row['ticket_client_id']);
    $client_name = sanitizeInput($row['client_name']);
    $ticket_details = sanitizeInput($row['ticket_details']);
    $contact_name = sanitizeInput($row['contact_name']);
    $contact_email = sanitizeInput($row['contact_email']);
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_subject = sanitizeInput($row['ticket_subject']);
    $user_name = sanitizeInput($row['user_name']);
    $user_email = sanitizeInput($row['user_email']);

    // Notify the agent of the cancellation
    $data[] = [
            // User Email
            'from' => $ticket_from['email'],
            'from_name' => $ticket_from['name'],
            'recipient' => $user_email,
            'recipient_name' => $user_name,
            'subject' => "Ticket Schedule Cancelled - [$ticket_prefix$ticket_number] - $ticket_subject",
            'body' => "Hello, " . $user_name . "<br><br>Scheduled work for the ticket regarding $ticket_subject has been cancelled.<br><br>--------------------------------<br><a href=\"https://$config_base_url/agent/ticket.php?ticket_id=$ticket_id$client_uri\">$ticket_link</a><br>--------------------------------<br><br>Please do not reply to this email. <br><br>Ticket: $ticket_prefix$ticket_number<br>Subject: $ticket_subject<br>Portal: https://$config_base_url/agent/ticket.php?id=$ticket_id&client_id=$client_id<br><br>~<br>$session_company_name<br>Support Department<br>$config_ticket_from_email",
            'cal_str' => $cal_str
        ];

    if ($config_ticket_client_general_notifications) {
        // Notify the ticket contact of the cancellation
        $data[] = [
            'from' => $ticket_from['email'],
            'from_name' => $ticket_from['name'],
            'recipient' => $contact_email,
            'recipient_name' => $contact_name,
            'subject' => "Ticket Schedule Cancelled - [$ticket_prefix$ticket_number] - $ticket_subject",
            'body' => "<div class='header'>
                                Hello, $contact_name
                            </div>
                            Scheduled work for your ticket regarding $ticket_subject has been cancelled.
                            <br><br>
                            <a href='https://$config_base_url/client/ticket.php?id=$ticket_id' class='link-button'>Access your ticket here</a>
                            <br><br>
                            Please do not reply to this email.
                            <br><br>
                            <strong>Ticket:</strong> $ticket_prefix$ticket_number<br>
                            <strong>Subject:</strong> $ticket_subject<br>
                            <br><br>
                            <div class='footer'>
                                ~<br>
                                $session_company_name<br>
                                Support Department<br>
                                $config_ticket_from_email<br>
                            </div>
                            <div class='no-reply'>
                                This is an automated message. Please do not reply directly to this email.
                            </div>",
            'cal_str' => $cal_str
        ];

        // Notify the watchers of the cancellation
        $sql_watchers = mysqli_query($mysqli, "SELECT watcher_email FROM ticket_watchers WHERE watcher_ticket_id = $ticket_id");
        while ($row = mysqli_fetch_assoc($sql_watchers)) {
            $watcher_email = sanitizeInput($row['watcher_email']);
            $data[] = [
                'from' => $ticket_from['email'],
                'from_name' => $ticket_from['name'],
                'recipient' => $watcher_email,
                'recipient_name' => $watcher_email,
                'subject' => "Ticket Schedule Cancelled - [$ticket_prefix$ticket_number] - $ticket_subject",
                'body' => nullable_htmlentities("<div class='header'>
            Hello,
        </div>
        Scheduled work for the ticket regarding $ticket_subject has been cancelled.
        <br><br>
        <a href='https://$config_base_url/client/ticket.php?id=$ticket_id' class='link-button'>$ticket_link</a>
        <br><br>
        Please do not reply to this email.
        <br><br>
        <strong>Ticket:</strong> $ticket_prefix$ticket_number<br>
        <strong>Subject:</strong> $ticket_subject<br>
        <strong>Portal:</strong> <a href='https://$config_base_url/client/ticket.php?id=$ticket_id'>Access the ticket here</a>
        <br><br>
        <div class='footer'>
            ~<br>
            $session_company_name<br>
            Support Department<br>
            $config_ticket_from_email<br>
        </div>
        <div class='no-reply'>
            This is an automated message. Please do not reply directly to this email.
        </div>"),
                'cal_str' => $cal_str
            ];
        }
    }

    // Send email(s)
    addToMailQueue($data);

    // Update ticket reply
    $ticket_reply_note = "Ticket schedule cancelled.";
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$ticket_reply_note', ticket_reply_type = 'System', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

    logAction("Ticket", "Edit", "$session_name cancelled ticket schedule", $client_id, $ticket_id);

    customAction('ticket_unschedule', $ticket_id);

    flash_alert("Ticket schedule cancelled", 'error');

    redirect();

}


if (isset($_POST['upload_ticket_attachment'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);

    $r = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_client_id FROM tickets WHERE ticket_id = $ticket_id LIMIT 1"));
    $client_id = intval($r['ticket_client_id'] ?? 0);
    if ($client_id) { enforceClientAccess(); }

    $allowed = ['jpg','jpeg','gif','png','webp','pdf','txt','md','doc','docx','odt','csv','xls','xlsx','ods','pptx','odp','zip','tar','gz','xml','msg','json','wav','mp3','ogg','mov','mp4','av1','ovpn'];

    if (!empty($_FILES['attachment_file']['name']) && is_array($_FILES['attachment_file']['name'])) {

        $upload_dir = $_SERVER['DOCUMENT_ROOT'] . "/uploads/tickets/$ticket_id/";
        mkdirMissing($_SERVER['DOCUMENT_ROOT'] . "/uploads/tickets/");
        mkdirMissing($upload_dir);

        $uploaded_count = 0;
        $rejected_count = 0;

        foreach ($_FILES['attachment_file']['name'] as $index => $original_name) {

            $single_file = [
                'name'     => $_FILES['attachment_file']['name'][$index],
                'type'     => $_FILES['attachment_file']['type'][$index],
                'tmp_name' => $_FILES['attachment_file']['tmp_name'][$index],
                'error'    => $_FILES['attachment_file']['error'][$index],
                'size'     => $_FILES['attachment_file']['size'][$index],
            ];

            if ($single_file['error'] !== UPLOAD_ERR_OK) {
                $rejected_count++;
                continue;
            }

            $ref_name = checkFileUpload($single_file, $allowed);

            if (!isUploadReferenceName($ref_name)) {
                $rejected_count++;
                continue;
            }

            move_uploaded_file($single_file['tmp_name'], $upload_dir . $ref_name);

            $name = sanitizeInput($original_name);
            $ref  = mysqli_real_escape_string($mysqli, $ref_name);

            mysqli_query($mysqli,
                "INSERT INTO ticket_attachments SET ticket_attachment_name='$name', ticket_attachment_reference_name='$ref', ticket_attachment_reply_id=NULL, ticket_attachment_ticket_id=$ticket_id"
            );

            logAction("Ticket", "Edit", "Uploaded attachment $name to ticket", $client_id, $ticket_id);
            $uploaded_count++;
        }

        if ($uploaded_count && $rejected_count) {
            flash_alert("$uploaded_count file(s) uploaded, $rejected_count skipped (invalid or unsupported type)", 'warning');
        } elseif ($uploaded_count) {
            flash_alert($uploaded_count === 1 ? "Attachment uploaded" : "$uploaded_count attachments uploaded", 'success');
        } else {
            flash_alert("No files uploaded - invalid or unsupported file type", 'error');
        }

    } else {
        flash_alert("No file uploaded", 'error');
    }

    redirect();
}

if (isset($_GET['delete_ticket_attachment'])) {

    validateCSRFToken($_GET['csrf_token']);
    enforceUserPermission('module_support', 2);

    $attachment_id = intval($_GET['delete_ticket_attachment']);
    $ticket_id     = intval($_GET['ticket_id']);

    $r = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_client_id FROM tickets WHERE ticket_id = $ticket_id LIMIT 1"));
    $client_id = intval($r['ticket_client_id'] ?? 0);
    if ($client_id) { enforceClientAccess(); }

    $att = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM ticket_attachments WHERE ticket_attachment_id = $attachment_id AND ticket_attachment_ticket_id = $ticket_id LIMIT 1"));

    if ($att) {
        // A row is not a trust boundary - the same guard api/v1/ticket_attachments.php's read path and
        // agent/post/kb_article.php's delete path already apply to this exact kind of column, and it matters
        // more here because the string is interpolated into a path that is then unlink()ed. The column is only
        // ever written by the upload handler with a server-generated name, so there is no known way to get a
        // traversal sequence into it today; this is the guard that means a future writer, or a restored/edited
        // row, cannot turn "delete this attachment" into "delete any file www-data can reach".
        //
        // A name that fails still has its ROW removed - the attachment disappears from the ticket either way.
        // Only the unlink is skipped, because a name we cannot parse is a path we have no business constructing.
        $ref_name = (string) $att['ticket_attachment_reference_name'];
        if (isUploadReferenceName($ref_name)) {
            $file_path = $_SERVER['DOCUMENT_ROOT'] . "/uploads/tickets/$ticket_id/$ref_name";
            if (is_file($file_path)) {
                unlink($file_path);
            }
        }

        mysqli_query($mysqli, "DELETE FROM ticket_attachments WHERE ticket_attachment_id = $attachment_id");

        $name = sanitizeInput($att['ticket_attachment_name']);
        logAction("Ticket", "Edit", "Deleted attachment $name from ticket", $client_id, $ticket_id);
        flash_alert("Attachment deleted", 'error');
    }

    redirect();
}

// ── Multiple Schedule Entries ────────────────────────────────────────────────

if (isset($_POST['add_ticket_schedule'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_support', 2);

    $ticket_id    = intval($_POST['ticket_id']);
    $onsite       = intval($_POST['schedule_onsite']);
    $start        = sanitizeInput($_POST['schedule_start']);
    $end_raw      = sanitizeInput($_POST['schedule_end'] ?? '');
    $end_sql      = $end_raw ? "'$end_raw'" : 'NULL';
    $notes        = sanitizeInput($_POST['schedule_notes'] ?? '');

    // Multi-tech: collect selected tech IDs; fall back to unassigned (0) if none checked
    $raw_tech_ids = isset($_POST['schedule_tech_ids']) ? array_map('intval', (array)$_POST['schedule_tech_ids']) : [];
    if (empty($raw_tech_ids)) $raw_tech_ids = [0];

    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));
    if ($client_id) enforceClientAccess();

    foreach ($raw_tech_ids as $tech_id) {
        mysqli_query($mysqli, "INSERT INTO ticket_schedules
            (schedule_ticket_id, schedule_start, schedule_end, schedule_onsite, schedule_tech_id, schedule_notes, schedule_created_by)
            VALUES ($ticket_id, '$start', $end_sql, $onsite, $tech_id, '$notes', $session_user_id)");
        syncScheduleEntryToOutlook(mysqli_insert_id($mysqli));
    }

    $tech_count = count($raw_tech_ids);
    logAction("Ticket", "Edit", "Added appointment ($tech_count tech(s)) to ticket #$ticket_id", $client_id, $ticket_id);
    flash_alert("Appointment added", 'success');
    redirect("ticket.php?ticket_id=$ticket_id");
}

if (isset($_POST['edit_ticket_schedule_entry'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_support', 2);

    $schedule_id  = intval($_POST['schedule_id']);
    $ticket_id    = intval($_POST['ticket_id']);
    $onsite       = intval($_POST['schedule_onsite']);
    $tech_id      = intval($_POST['schedule_tech_id'] ?? 0);
    $start        = sanitizeInput($_POST['schedule_start']);
    $end_raw      = sanitizeInput($_POST['schedule_end'] ?? '');
    $end_sql      = $end_raw ? "'$end_raw'" : 'NULL';
    $notes        = sanitizeInput($_POST['schedule_notes'] ?? '');

    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));
    if ($client_id) enforceClientAccess();

    mysqli_query($mysqli, "UPDATE ticket_schedules SET
        schedule_start   = '$start',
        schedule_end     = $end_sql,
        schedule_onsite  = $onsite,
        schedule_tech_id = $tech_id,
        schedule_notes   = '$notes'
        WHERE schedule_id = $schedule_id AND schedule_ticket_id = $ticket_id");

    syncScheduleEntryToOutlook($schedule_id);

    logAction("Ticket", "Edit", "Updated appointment #$schedule_id on ticket #$ticket_id", $client_id, $ticket_id);
    flash_alert("Appointment updated", 'success');
    redirect("ticket.php?ticket_id=$ticket_id");
}

if (isset($_GET['delete_ticket_schedule'])) {

    validateCSRFToken($_GET['csrf_token']);
    enforceUserPermission('module_support', 2);

    $schedule_id = intval($_GET['delete_ticket_schedule']);
    $ticket_id   = intval($_GET['ticket_id']);

    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));
    if ($client_id) enforceClientAccess();

    // Verify this schedule entry actually belongs to $ticket_id BEFORE touching
    // the external Outlook event - otherwise a user with access to their own
    // ticket could pass an arbitrary schedule_id belonging to a different
    // client's ticket and delete that client's calendar event as a side
    // effect, even though the DB row itself is safely scoped below.
    $owns_schedule = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT 1 FROM ticket_schedules WHERE schedule_id = $schedule_id AND schedule_ticket_id = $ticket_id AND schedule_archived_at IS NULL LIMIT 1"));
    if (!$owns_schedule) {
        flash_alert("Schedule entry not found", 'error');
        redirect("ticket.php?ticket_id=$ticket_id");
    }

    deleteOutlookScheduleEvent($schedule_id);

    mysqli_query($mysqli, "UPDATE ticket_schedules SET schedule_archived_at = NOW() WHERE schedule_id = $schedule_id AND schedule_ticket_id = $ticket_id");

    logAction("Ticket", "Edit", "Removed schedule entry #$schedule_id from ticket #$ticket_id", $client_id, $ticket_id);
    flash_alert("Schedule entry removed", 'error');
    redirect("ticket.php?ticket_id=$ticket_id");
}

// ── Multiple Technicians ─────────────────────────────────────────────────────

if (isset($_POST['add_ticket_tech'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $user_id   = intval($_POST['tech_user_id']);

    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));
    if ($client_id) enforceClientAccess();

    if ($user_id > 0) {
        mysqli_query($mysqli, "INSERT IGNORE INTO ticket_techs
            (tech_ticket_id, tech_user_id, tech_created_by)
            VALUES ($ticket_id, $user_id, $session_user_id)");
        logAction("Ticket", "Edit", "Added technician to ticket #$ticket_id", $client_id, $ticket_id);
        flash_alert("Technician added", 'success');
    }

    redirect("ticket.php?ticket_id=$ticket_id");
}

if (isset($_GET['delete_ticket_tech'])) {

    validateCSRFToken($_GET['csrf_token']);
    enforceUserPermission('module_support', 2);

    $tech_id   = intval($_GET['delete_ticket_tech']);
    $ticket_id = intval($_GET['ticket_id']);

    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));
    if ($client_id) enforceClientAccess();

    mysqli_query($mysqli, "DELETE FROM ticket_techs WHERE tech_id = $tech_id AND tech_ticket_id = $ticket_id");

    logAction("Ticket", "Edit", "Removed technician from ticket #$ticket_id", $client_id, $ticket_id);
    flash_alert("Technician removed", 'error');
    redirect("ticket.php?ticket_id=$ticket_id");
}

if (isset($_POST['toggle_reply_onsite'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_support', 2);

    $reply_id  = intval($_POST['ticket_reply_id']);
    $onsite    = intval($_POST['onsite']);

    // Derive client_id from the reply's ticket (not from POST) to prevent IDOR bypass
    $reply_ticket_id = intval(getFieldById('ticket_replies', $reply_id, 'ticket_reply_ticket_id'));
    $client_id = intval(getFieldById('tickets', $reply_ticket_id, 'ticket_client_id'));

    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_onsite = $onsite WHERE ticket_reply_id = $reply_id");
    redirect("ticket.php?ticket_id=$reply_ticket_id");
}

if (isset($_POST['update_reply_labor_type'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_support', 2);

    $reply_id      = intval($_POST['ticket_reply_id']);
    $labor_type_id = intval($_POST['labor_type_id']);

    // Derive client_id from the reply's ticket (not from POST) to prevent IDOR bypass
    $reply_ticket_id = intval(getFieldById('ticket_replies', $reply_id, 'ticket_reply_ticket_id'));
    $client_id = intval(getFieldById('tickets', $reply_ticket_id, 'ticket_client_id'));

    if ($client_id) {
        enforceClientAccess();
    }

    $lt_id_sql = $labor_type_id > 0 ? $labor_type_id : 'NULL';

    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_labor_type_id = $lt_id_sql WHERE ticket_reply_id = $reply_id");

    logAction("Ticket", "Edit", "$session_name changed labor type on a time entry", $client_id, $reply_ticket_id);

    redirect("ticket.php?ticket_id=$reply_ticket_id");
}
