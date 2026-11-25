<?php

/*
 * RivetIT - GET/POST request handler for tasks
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");
require_once __DIR__ . '/../../includes/project_tasks.php';   // IT-RT4: delete_project removes tasks through projectTaskDelete()

if (isset($_POST['add_project'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $project_name = sanitizeInput($_POST['name']);
    $project_description = sanitizeInput($_POST['description']);
    $due_date = sanitizeInput($_POST['due_date']);
    $project_manager = intval($_POST['project_manager']);
    $client_id = intval($_POST['client_id']);
    $project_template_id = intval($_POST['project_template_id']);

    // Don't Enforce Client Access if Project doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    // A project needs a due date, and it cannot fall before the start date. Checked before a project number is used up.
    $project_start_check = trim((string) ($_POST['start_date'] ?? ''));
    if ($due_date === '') {
        flash_alert("A due date is required to create a project. Nothing was saved.", 'error');
        redirect();
    }
    if ($project_start_check !== '' && $due_date < $project_start_check) {
        flash_alert("The due date cannot be before the start date. Nothing was saved.", 'error');
        redirect();
    }

    // Sanitize Project Prefix
    $config_project_prefix = sanitizeInput($config_project_prefix);

    // Atomically increment and get the new project number
    mysqli_query($mysqli, "
        UPDATE settings
        SET
            config_project_next_number = LAST_INSERT_ID(config_project_next_number),
            config_project_next_number = config_project_next_number + 1
        WHERE company_id = 1
    ");

    $project_number = mysqli_insert_id($mysqli);

    // Optional planning/budget fields
    $project_start = sanitizeInput($_POST['start_date'] ?? '');
    $project_estimated_hours = floatval($_POST['estimated_hours'] ?? 0);
    $project_budget_amount = floatval($_POST['budget_amount'] ?? 0);
    $project_hourly_rate = floatval($_POST['hourly_rate'] ?? 0);
    $project_start_sql = $project_start ? "'$project_start'" : "NULL";
    $project_estimated_hours_sql = $project_estimated_hours > 0 ? $project_estimated_hours : "NULL";
    $project_budget_amount_sql = $project_budget_amount > 0 ? $project_budget_amount : "NULL";
    $project_hourly_rate_sql = $project_hourly_rate > 0 ? $project_hourly_rate : "NULL";

    mysqli_query($mysqli, "INSERT INTO projects SET project_prefix = '$config_project_prefix', project_number = $project_number, project_name = '$project_name', project_description = '$project_description', project_due = '$due_date', project_manager = $project_manager, project_client_id = $client_id, project_start = $project_start_sql, project_estimated_hours = $project_estimated_hours_sql, project_budget_amount = $project_budget_amount_sql, project_hourly_rate = $project_hourly_rate_sql");

    $project_id = mysqli_insert_id($mysqli);

    // Optionally apply a contract template to this client - creates a real contract
    // and surfaces its terms on the onboarding ticket(s) created below
    $contract_template_id = intval($_POST['contract_template_id'] ?? 0);
    $contract_info_html = '';

    if ($contract_template_id && $client_id) {
        $contract_template = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM contract_templates WHERE contract_template_id = $contract_template_id LIMIT 1"));

        if ($contract_template) {
            $ct_name = mysqli_real_escape_string($mysqli, $contract_template['contract_template_name']);
            $ct_type = mysqli_real_escape_string($mysqli, $contract_template['contract_template_type']);
            $ct_freq = $contract_template['contract_template_renewal_frequency'] !== null && $contract_template['contract_template_renewal_frequency'] !== ''
                ? "'" . mysqli_real_escape_string($mysqli, $contract_template['contract_template_renewal_frequency']) . "'" : 'NULL';
            $ct_rate_standard = $contract_template['contract_template_rate_standard'] !== null ? floatval($contract_template['contract_template_rate_standard']) : 'NULL';
            $ct_rate_after_hours = $contract_template['contract_template_rate_after_hours'] !== null ? floatval($contract_template['contract_template_rate_after_hours']) : 'NULL';
            $ct_net_terms = mysqli_real_escape_string($mysqli, $contract_template['contract_template_net_terms']);
            $ct_support_hours = mysqli_real_escape_string($mysqli, $contract_template['contract_template_support_hours']);
            $ct_details = mysqli_real_escape_string($mysqli, $contract_template['contract_template_details']);
            $ct_sla_lr = intval($contract_template['contract_template_sla_low_response_time']);
            $ct_sla_lres = intval($contract_template['contract_template_sla_low_resolution_time']);
            $ct_sla_mr = intval($contract_template['contract_template_sla_medium_response_time']);
            $ct_sla_mres = intval($contract_template['contract_template_sla_medium_resolution_time']);
            $ct_sla_hr = intval($contract_template['contract_template_sla_high_response_time']);
            $ct_sla_hres = intval($contract_template['contract_template_sla_high_resolution_time']);

            mysqli_query($mysqli, "INSERT INTO contracts SET
                contract_client_id = $client_id,
                contract_name = '$ct_name',
                contract_type = '$ct_type',
                contract_status = 'Active',
                contract_renewal_frequency = $ct_freq,
                contract_start_date = CURDATE(),
                contract_rate_standard = $ct_rate_standard,
                contract_rate_after_hours = $ct_rate_after_hours,
                contract_net_terms = '$ct_net_terms',
                contract_support_hours = '$ct_support_hours',
                contract_details = '$ct_details',
                contract_sla_low_response_time = $ct_sla_lr,
                contract_sla_low_resolution_time = $ct_sla_lres,
                contract_sla_medium_response_time = $ct_sla_mr,
                contract_sla_medium_resolution_time = $ct_sla_mres,
                contract_sla_high_response_time = $ct_sla_hr,
                contract_sla_high_resolution_time = $ct_sla_hres,
                contract_created_by = $session_user_id
            ");

            logAction("Contract", "Add", "$session_name applied contract template " . $contract_template['contract_template_name'] . " during onboarding", $client_id);

            // Build a summary to surface the client's contract terms on the onboarding ticket(s)
            $contract_info_html = '<hr><p><strong>Contract: ' . nullable_htmlentities($contract_template['contract_template_name']) . '</strong>';
            if ($contract_template['contract_template_type']) {
                $contract_info_html .= ' (' . nullable_htmlentities($contract_template['contract_template_type']) . ')';
            }
            $contract_info_html .= '</p><ul>';
            if ($contract_template['contract_template_support_hours']) {
                $contract_info_html .= '<li>Support Hours: ' . nullable_htmlentities($contract_template['contract_template_support_hours']) . '</li>';
            }
            if ($contract_template['contract_template_rate_standard'] !== null) {
                $contract_info_html .= '<li>Standard Rate: $' . number_format($contract_template['contract_template_rate_standard'], 2) . '/hr</li>';
            }
            if ($contract_template['contract_template_rate_after_hours'] !== null) {
                $contract_info_html .= '<li>After Hours Rate: $' . number_format($contract_template['contract_template_rate_after_hours'], 2) . '/hr</li>';
            }
            if ($contract_template['contract_template_net_terms']) {
                $contract_info_html .= '<li>Net Terms: ' . nullable_htmlentities($contract_template['contract_template_net_terms']) . '</li>';
            }
            if ($ct_sla_lr || $ct_sla_mr || $ct_sla_hr) {
                $contract_info_html .= "<li>SLA Response/Resolution (hrs) &mdash; Low: $ct_sla_lr/$ct_sla_lres, Medium: $ct_sla_mr/$ct_sla_mres, High: $ct_sla_hr/$ct_sla_hres</li>";
            }
            $contract_info_html .= '</ul>';
            if ($contract_template['contract_template_details']) {
                $contract_info_html .= '<div>' . $contract_template['contract_template_details'] . '</div>';
            }
        }
    }

    // If project template is selected add Ticket Templates and convert them to real tickets
    if($project_template_id) {
         // Get Associated Ticket Templates
        $sql_ticket_templates = mysqli_query($mysqli, "SELECT * FROM ticket_templates, project_template_ticket_templates
            WHERE ticket_templates.ticket_template_id = project_template_ticket_templates.ticket_template_id
            AND project_template_ticket_templates.project_template_id = $project_template_id");
        $ticket_template_count = mysqli_num_rows($sql_ticket_templates);

        while ($row = mysqli_fetch_assoc($sql_ticket_templates)) {
            $ticket_template_id = intval($row['ticket_template_id']);
            $ticket_template_order = intval($row['ticket_template_order']);
            $ticket_template_subject = sanitizeInput($row['ticket_template_subject']);
            $ticket_template_details = mysqli_escape_string($mysqli, $row['ticket_template_details']);

            if ($contract_info_html) {
                $ticket_template_details .= mysqli_escape_string($mysqli, $contract_info_html);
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
            $ticket_status = $resolved_assigned_to > 0 ? 2 : 1;

            mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$config_ticket_prefix', ticket_number = $ticket_number, ticket_subject = '$ticket_template_subject', ticket_details = '$ticket_template_details', ticket_priority = 'Low', ticket_status = $ticket_status, ticket_created_by = $session_user_id, ticket_client_id = $client_id, ticket_project_id = $project_id, ticket_assigned_to = $resolved_assigned_to");

            $ticket_id = mysqli_insert_id($mysqli);

            // Task Templates for Ticket template and add the to the ticket
            $sql_task_templates = mysqli_query($mysqli,
                "SELECT * FROM task_templates WHERE task_template_ticket_template_id = $ticket_template_id");
            $task_template_count = mysqli_num_rows($sql_task_templates);

            while ($row = mysqli_fetch_assoc($sql_task_templates)) {
                $task_template_id = intval($row['task_template_id']);
                $task_template_order = intval($row['task_template_order']);
                $task_template_name = sanitizeInput($row['task_template_name']);
                $task_template_completion_estimate = intval($row['task_template_completion_estimate']);

                mysqli_query($mysqli,"INSERT INTO tasks SET task_name = '$task_template_name', task_order = $task_template_order, task_completion_estimate = $task_template_completion_estimate, task_ticket_id = $ticket_id");
            } // End task Loop
        } // End Ticket Loop
    } // End If Project Template

    logAction("Project", "Create", "$session_name created project " . logPlain($project_name), $client_id, $project_id);

    flash_alert("You created Project <strong>" . htmlspecialchars(stripslashes($project_name), ENT_QUOTES) . "</strong>");

    redirect();

}

if (isset($_POST['edit_project'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $project_id = intval($_POST['project_id']);
    $project_name = sanitizeInput($_POST['name']);
    $project_description = sanitizeInput($_POST['description']);
    $due_date = sanitizeInput($_POST['due_date']);
    $project_manager = intval($_POST['project_manager']);
    $client_id = intval($_POST['client_id']);

    // Check the department the project CURRENTLY belongs to, read from the DB and
    // not from the POST - enforceClientAccess() with no argument falls back to the
    // global $client_id, which here is the value the submitter just posted, so on
    // its own it never checks who actually owns the project being edited.
    $project_current_client_id = intval(getFieldById('projects', $project_id, 'project_client_id'));

    // Don't Enforce Client Access if Project doesn't have an assigned client
    // (project_client_id = 0 is the shared/unassigned bucket every department sees)
    if ($project_current_client_id) {
        enforceClientAccess($project_current_client_id);
    }

    // Also check the department the project is being moved TO. Guarding only the
    // source would still let someone push one of their own projects into another
    // department, so both ends need the check.
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    if (trim((string) ($_POST['start_date'] ?? '')) !== '' && $due_date !== '' && $due_date < trim((string) $_POST['start_date'])) {
        flash_alert("The due date cannot be before the start date. Nothing was saved.", 'error');
        redirect();
    }

    // Optional planning/budget fields
    $project_start = sanitizeInput($_POST['start_date'] ?? '');
    $project_estimated_hours = floatval($_POST['estimated_hours'] ?? 0);
    $project_budget_amount = floatval($_POST['budget_amount'] ?? 0);
    $project_hourly_rate = floatval($_POST['hourly_rate'] ?? 0);
    $project_start_sql = $project_start ? "'$project_start'" : "NULL";
    $project_estimated_hours_sql = $project_estimated_hours > 0 ? $project_estimated_hours : "NULL";
    $project_budget_amount_sql = $project_budget_amount > 0 ? $project_budget_amount : "NULL";
    $project_hourly_rate_sql = $project_hourly_rate > 0 ? $project_hourly_rate : "NULL";

    mysqli_query($mysqli, "UPDATE projects SET project_name = '$project_name', project_description = '$project_description', project_due = '$due_date', project_manager = $project_manager, project_client_id = $client_id, project_start = $project_start_sql, project_estimated_hours = $project_estimated_hours_sql, project_budget_amount = $project_budget_amount_sql, project_hourly_rate = $project_hourly_rate_sql WHERE project_id = $project_id");

    // IT-RT12: a project moved to another department takes its project-only tasks along: the client approval links already e-mailed for them (unauthenticated, key only) must
    // stop working, or the OLD department's contact could still approve the new department's task. Every approval of those tasks gets a new random key (answered ones too);
    // nothing is re-sent, a pending one stays pending for a level-3 user to clear or ask again, and the agent is told.
    $move_note = '';
    if ($client_id !== $project_current_client_id) {
        $rekey_res = mysqli_query($mysqli, "SELECT approval_id, approval_status FROM task_approvals JOIN tasks ON task_id = approval_task_id WHERE task_project_id = $project_id AND (task_ticket_id IS NULL OR task_ticket_id = 0) AND approval_scope = 'client'");
        $rekeyed = 0;
        $rekeyed_pending = 0;
        $withdrawn_ids = [];
        $can_withdraw = lookupUserPermission('module_support') >= 3;   // IT-RT13: deleting an approval is a level-3 action (as on a ticket move)
        while ($rekey_res && ($rk = mysqli_fetch_row($rekey_res))) {
            mysqli_query($mysqli, "UPDATE task_approvals SET approval_url_key = '" . mysqli_real_escape_string($mysqli, randomString(32)) . "' WHERE approval_id = " . intval($rk[0]));
            $rekeyed++;
            $rekeyed_pending += $rk[1] === 'pending' ? 1 : 0;
            // IT-RT13: nothing is re-sent and a project-only task has no page where the new department could answer, so a pending approval would block its task for good (and the
            // project page has no list to clear it). A level-3 mover withdraws it (audited per approval; asking again then works); a level-2 mover keeps it, as on a ticket move.
            if ($rk[1] === 'pending' && $can_withdraw && $client_id > 0) {
                mysqli_query($mysqli, "DELETE FROM task_approvals WHERE approval_id = " . intval($rk[0]) . " AND approval_status = 'pending'");
                $withdrawn_ids[] = intval($rk[0]);
            }
        }
        if ($rekeyed > 0) {
            $kept_pending = $rekeyed_pending - count($withdrawn_ids);
            logAction("Project", "Edit", "$session_name moved project " . logPlain($project_name) . " to another department: $rekeyed client approval link(s) of its project-only tasks were re-keyed ($rekeyed_pending pending, " . count($withdrawn_ids) . " withdrawn, $kept_pending kept for a level-3 user)", $client_id, $project_id);
            foreach ($withdrawn_ids as $wid) {
                logAction("Task", "Delete", "$session_name withdrew client approval #$wid while moving project " . logPlain($project_name) . " to another department (nothing re-sends it and the new department cannot answer it)", $client_id, $project_id);
            }
            $move_note = $rekeyed_pending > 0 ? ". $rekeyed_pending pending client approval(s) of its project-only tasks were re-keyed (the old e-mailed links stopped working; nothing was re-sent)"
                . (count($withdrawn_ids) > 0 ? ", " . count($withdrawn_ids) . " of them withdrawn: ask again if needed" : '')
                . ($kept_pending > 0 ? ", $kept_pending kept: only a level-3 user withdraws approvals" : '') . '.' : '';
        }
    }

    logAction("Project", "Edit", "$session_name edited project " . logPlain($project_name), $client_id, $project_id);

    flash_alert("Project <strong>" . htmlspecialchars(stripslashes($project_name), ENT_QUOTES) . "</strong> edited" . $move_note);

    redirect();

}

if (isset($_GET['close_project'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $project_id = intval($_GET['close_project']);

    // Get Project Name and Client ID for logging
    $sql = mysqli_query($mysqli, "SELECT project_name, project_client_id FROM projects WHERE project_id = $project_id");
    $row = mysqli_fetch_assoc($sql);
    $project_name = sanitizeInput($row['project_name']);
    $client_id = intval($row['project_client_id']);

    // Don't Enforce Client Access if Project doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "UPDATE projects SET project_completed_at = NOW() WHERE project_id = $project_id");

    logAction("Project", "Close", "$session_name closed project " . logPlain($project_name), $client_id, $project_id);

    flash_alert("Project <strong>" . htmlspecialchars(stripslashes($project_name), ENT_QUOTES) . "</strong> closed");

    redirect();

}

if (isset($_GET['reopen_project'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $project_id = intval($_GET['reopen_project']);

    $sql = mysqli_query($mysqli, "SELECT project_name, project_client_id FROM projects WHERE project_id = $project_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flash_alert("That project no longer exists", 'error');
        redirect("projects.php");
    }
    $project_name = sanitizeInput($row['project_name']);
    $client_id = intval($row['project_client_id']);

    // Same department check as closing a project
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    mysqli_query($mysqli, "UPDATE projects SET project_completed_at = NULL WHERE project_id = $project_id AND project_archived_at IS NULL");

    logAction("Project", "Edit", "$session_name reopened project " . logPlain($project_name), $client_id, $project_id);

    flash_alert("Project <strong>" . htmlspecialchars(stripslashes($project_name), ENT_QUOTES) . "</strong> reopened");

    redirect();

}

if (isset($_GET['archive_project'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $project_id = intval($_GET['archive_project']);

    // Get Project Name and Client ID for logging
    $sql = mysqli_query($mysqli, "SELECT project_name, project_client_id FROM projects WHERE project_id = $project_id");
    $row = mysqli_fetch_assoc($sql);
    $project_name = sanitizeInput($row['project_name']);
    $client_id = intval($row['project_client_id']);

    // Don't Enforce Client Access if Project doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "UPDATE projects SET project_archived_at = NOW() WHERE project_id = $project_id");

    logAction("Project", "Archive", "$session_name archived project " . logPlain($project_name), $client_id, $project_id);

    flash_alert("Project <strong>" . htmlspecialchars(stripslashes($project_name), ENT_QUOTES) . "</strong> archived", 'error');

    redirect();

}

if (isset($_GET['restore_project'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $project_id = intval($_GET['restore_project']);

    // Get Project Name and Client ID for logging
    $sql = mysqli_query($mysqli, "SELECT project_name, project_client_id FROM projects WHERE project_id = $project_id");
    $row = mysqli_fetch_assoc($sql);
    $project_name = sanitizeInput($row['project_name']);
    $client_id = sanitizeInput($row['project_client_id']);

    // Don't Enforce Client Access if Project doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "UPDATE projects SET project_archived_at = NULL WHERE project_id = $project_id");

    logAction("Project", "Restore", "$session_name restored project " . logPlain($project_name), $client_id, $project_id);

    flash_alert("Project <strong>" . htmlspecialchars(stripslashes($project_name), ENT_QUOTES) . "</strong> restored");

    redirect();

}

if (isset($_GET['delete_project'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 3);

    $project_id = intval($_GET['delete_project']);

    // Get Project Name and Client ID for logging
    $sql = mysqli_query($mysqli, "SELECT project_name, project_client_id FROM projects WHERE project_id = $project_id");
    $row = mysqli_fetch_assoc($sql);
    $project_name = sanitizeInput($row['project_name']);
    $client_id = intval($row['project_client_id']);

    // Don't Enforce Client Access if Project doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess();
    }

    mysqli_query($mysqli, "DELETE FROM projects WHERE project_id = $project_id");

    // Release linked tickets and remove the project's own tasks and milestones
    mysqli_query($mysqli, "UPDATE tickets SET ticket_project_id = 0, ticket_updated_at = ticket_updated_at WHERE ticket_project_id = $project_id");
    // IT-RT4: through projectTaskDelete() so approvals, attachments, labels and comments go with each task
    $project_tasks = mysqli_query($mysqli, "SELECT task_id FROM tasks WHERE task_project_id = $project_id ORDER BY task_id");
    while ($project_tasks && ($pt = mysqli_fetch_assoc($project_tasks))) {
        projectTaskDelete($mysqli, intval($pt['task_id']));
    }
    mysqli_query($mysqli, "DELETE FROM tasks WHERE task_project_id = $project_id");
    mysqli_query($mysqli, "DELETE FROM project_milestones WHERE milestone_project_id = $project_id");

    logAction("Project", "Delete", "$session_name deleted project " . logPlain($project_name), $client_id, $project_id);

    flash_alert("Project <strong>" . htmlspecialchars(stripslashes($project_name), ENT_QUOTES) . "</strong> Deleted", 'error');

    redirect();

}

if (isset($_POST['link_ticket_to_project'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $project_id = intval($_POST['project_id']);

    // Get Project Name and Client ID for logging
    $sql = mysqli_query($mysqli, "SELECT project_client_id, project_name FROM projects WHERE project_id = $project_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        // IT-RT3: an unknown project is an error, not a global one
        flash_alert("Cannot find that project", 'error');
        redirect();
    }
    $client_id = intval($row['project_client_id']);
    $project_name = sanitizeInput($row['project_name']);

    // Don't Enforce Client Access if Project doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    // Add Tickets
    if (isset($_POST['tickets'])) {

        // Get Selected Count
        $count = count($_POST['tickets']);

        // The ticket end needs the same department check as the project end: otherwise a department-restricted
        // agent could pull another department's ticket into a project they can read. Check every ticket
        // before linking any, so a refusal doesn't leave a half-linked batch.
        // IT-RT6: and the ticket must be one this project may take: not already in another project (it used to be moved out of another department's project, taking its
        // tasks along) and not across departments (the same rule edit_ticket / bulk_add_ticket_project apply: ticketProjectOutsideClient).
        foreach ($_POST['tickets'] as $ticket) {
            $check_ticket_id = intval($ticket);
            $trow = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_client_id, ticket_project_id FROM tickets WHERE ticket_id = $check_ticket_id LIMIT 1"));
            if (!$trow) {
                flash_alert("Cannot find one of the selected tickets. Nothing was linked.", 'error');
                redirect();
            }
            $ticket_client_id = intval($trow['ticket_client_id']);
            if ($ticket_client_id) {
                enforceClientAccess($ticket_client_id);
            }
            if (intval($trow['ticket_project_id']) !== 0 && intval($trow['ticket_project_id']) !== $project_id) {
                flash_alert("One of the selected tickets is already in another project. Nothing was linked.", 'error');
                redirect();
            }
            if (ticketProjectOutsideClient($mysqli, $ticket_client_id, $project_id)) {
                flash_alert("One of the selected tickets belongs to a different department than this project. Nothing was linked.", 'error');
                redirect();
            }
        }

        foreach ($_POST['tickets'] as $ticket) {
            $ticket_id = intval($ticket);

            // Get Ticket Info
            $sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_subject FROM tickets WHERE ticket_id = $ticket_id");
            $row = mysqli_fetch_assoc($sql);
            $ticket_prefix = sanitizeInput($row['ticket_prefix']);
            $ticket_number = intval($row['ticket_number']);
            $ticket_subject = sanitizeInput($row['ticket_subject']);

            mysqli_query($mysqli, "UPDATE tickets SET ticket_project_id = $project_id WHERE ticket_id = $ticket_id");

            logAction("Project", "Edit", "$session_name added ticket $ticket_prefix$ticket_number - " . logPlain($ticket_subject) . " to project " . logPlain($project_name), $client_id, $project_id);

        }

        logAction("Project", "Bulk Edit", "$session_name added $count ticket(s) to project " . logPlain($project_name), $client_id, $project_id);

        flash_alert("<strong>$count</strong> Ticket(s) added to <strong>" . htmlspecialchars(stripslashes($project_name), ENT_QUOTES) . "</strong>");
    }

    redirect();

}

if (isset($_POST['link_closed_ticket_to_project'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $project_id = intval($_POST['project_id']);
    $ticket_number = intval($_POST['ticket_number']);

    // Get Project Name and Client ID for logging
    $sql = mysqli_query($mysqli, "SELECT project_client_id, project_name FROM projects WHERE project_id = $project_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        // IT-RT5: an unknown project is an error, not a global one (a ticket planted in a project id another department creates later)
        flash_alert("Cannot find that project", 'error');
        redirect();
    }
    $client_id = intval($row['project_client_id']);
    $project_name = sanitizeInput($row['project_name']);

    // Don't Enforce Client Access if Project doesn't have an assigned client
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    // Get ticket details
    $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_client_id, ticket_project_id, ticket_prefix, ticket_number, ticket_subject, ticket_updated_at FROM tickets WHERE ticket_number = $ticket_number");
    if (mysqli_num_rows($sql) == 0) {
        flash_alert("Cannot merge into that ticket.", 'error');
        redirect();
    }
    $row = mysqli_fetch_assoc($sql);
    $ticket_id = intval($row['ticket_id']);
    $ticket_client_id = intval($row['ticket_client_id']);
    $ticket_prefix = sanitizeInput($row['ticket_prefix']);
    $ticket_number = intval($row['ticket_number']);
    $ticket_subject = sanitizeInput($row['ticket_subject']);
    $ticket_updated = sanitizeInput($row['ticket_updated_at']); // So we don't mess with the last response

    // ticket_number is a global, non-client-scoped counter - reject if the matched
    // ticket doesn't actually belong to this project's client before re-parenting it.
    // A project with no department accepts any ticket the user can access.
    if (!$client_id && $ticket_client_id) {
        enforceClientAccess($ticket_client_id);
    }
    if ($client_id && $ticket_client_id != $client_id) {
        flash_alert("Cannot merge into that ticket.", 'error');
        redirect();
    }

    // IT-RT9: the same rules as link_ticket_to_project, with their own words: not out of another project's hands (a ticket in a project of a department this user
    // cannot reach: IT-RT8), and a ticket that is already in a different project is not pulled out of it here
    if (ticketMoveOutOfProjectBlocked($mysqli, $ticket_id, $project_id)) {
        flash_alert("That ticket is in a project of a department you cannot access", 'error');
        redirect();
    }
    if (intval($row['ticket_project_id']) !== 0 && intval($row['ticket_project_id']) !== $project_id) {
        flash_alert("That ticket is already in another project", 'error');
        redirect();
    }

    $ticket_updated_sql = $ticket_updated !== '' ? "'$ticket_updated'" : "NULL";
    mysqli_query($mysqli, "UPDATE tickets SET ticket_project_id = $project_id, ticket_updated_at = $ticket_updated_sql WHERE ticket_id = $ticket_id");

    logAction("Project", "Edit", "$session_name added ticket $ticket_prefix$ticket_number - " . logPlain($ticket_subject) . " to project " . logPlain($project_name), $client_id, $project_id);

    flash_alert("Ticket added to <strong>" . htmlspecialchars(stripslashes($project_name), ENT_QUOTES) . "</strong>");

    redirect();

}

if (isset($_POST['add_milestone'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $project_id = intval($_POST['project_id']);
    $milestone_name = sanitizeInput($_POST['name']);
    $milestone_description = sanitizeInput($_POST['description']);
    $milestone_due = sanitizeInput($_POST['due']);
    $milestone_order = intval($_POST['order']);

    // Resolve client from the project for access checks/logging (IT-RT3: an unknown project is an error, not a global one)
    if (!getFieldById('projects', $project_id, 'project_id')) {
        flash_alert("Cannot find that project", 'error');
        redirect();
    }
    $client_id = intval(getFieldById('projects', $project_id, 'project_client_id'));
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    $milestone_due_sql = $milestone_due ? "'$milestone_due'" : "NULL";

    mysqli_query($mysqli, "INSERT INTO project_milestones SET milestone_project_id = $project_id, milestone_name = '$milestone_name', milestone_description = '$milestone_description', milestone_due = $milestone_due_sql, milestone_order = $milestone_order");

    $milestone_id = mysqli_insert_id($mysqli);

    logAction("Project", "Edit", "$session_name added milestone " . logPlain($milestone_name), $client_id, $project_id);

    flash_alert("Milestone <strong>" . htmlspecialchars(stripslashes($milestone_name), ENT_QUOTES) . "</strong> created");

    redirect();

}

if (isset($_POST['edit_milestone'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $milestone_id = intval($_POST['milestone_id']);
    $project_id = intval($_POST['project_id']);
    $milestone_name = sanitizeInput($_POST['name']);
    $milestone_description = sanitizeInput($_POST['description']);
    $milestone_due = sanitizeInput($_POST['due']);
    $milestone_order = intval($_POST['order']);

    // Resolve client from the milestone's project for access checks/logging
    $project_id = intval(getFieldById('project_milestones', $milestone_id, 'milestone_project_id'));
    $client_id = intval(getFieldById('projects', $project_id, 'project_client_id'));
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    $milestone_due_sql = $milestone_due ? "'$milestone_due'" : "NULL";

    mysqli_query($mysqli, "UPDATE project_milestones SET milestone_name = '$milestone_name', milestone_description = '$milestone_description', milestone_due = $milestone_due_sql, milestone_order = $milestone_order WHERE milestone_id = $milestone_id");

    logAction("Project", "Edit", "$session_name edited milestone " . logPlain($milestone_name), $client_id, $project_id);

    flash_alert("Milestone <strong>" . htmlspecialchars(stripslashes($milestone_name), ENT_QUOTES) . "</strong> edited");

    redirect();

}

if (isset($_GET['toggle_milestone'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $milestone_id = intval($_GET['toggle_milestone']);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT milestone_project_id, milestone_name, milestone_status FROM project_milestones WHERE milestone_id = $milestone_id LIMIT 1"));
    $project_id = intval($row['milestone_project_id']);
    $milestone_name = sanitizeInput($row['milestone_name']);
    $milestone_status = sanitizeInput($row['milestone_status']);

    $client_id = intval(getFieldById('projects', $project_id, 'project_client_id'));
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    if ($milestone_status == 'completed') {
        mysqli_query($mysqli, "UPDATE project_milestones SET milestone_status = 'open', milestone_completed_at = NULL WHERE milestone_id = $milestone_id");
        logAction("Project", "Edit", "$session_name reopened milestone " . logPlain($milestone_name), $client_id, $project_id);
        flash_alert("Milestone <strong>" . htmlspecialchars(stripslashes($milestone_name), ENT_QUOTES) . "</strong> reopened");
    } else {
        mysqli_query($mysqli, "UPDATE project_milestones SET milestone_status = 'completed', milestone_completed_at = NOW() WHERE milestone_id = $milestone_id");
        logAction("Project", "Edit", "$session_name completed milestone " . logPlain($milestone_name), $client_id, $project_id);
        flash_alert("Milestone <strong>" . htmlspecialchars(stripslashes($milestone_name), ENT_QUOTES) . "</strong> completed");
    }

    redirect();

}

if (isset($_GET['delete_milestone'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 3);

    $milestone_id = intval($_GET['delete_milestone']);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT milestone_project_id, milestone_name FROM project_milestones WHERE milestone_id = $milestone_id LIMIT 1"));
    $project_id = intval($row['milestone_project_id']);
    $milestone_name = sanitizeInput($row['milestone_name']);

    $client_id = intval(getFieldById('projects', $project_id, 'project_client_id'));
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    // Detach any tasks from this milestone before removing it (tasks remain on the project)
    mysqli_query($mysqli, "UPDATE tasks SET task_milestone_id = NULL WHERE task_milestone_id = $milestone_id");

    mysqli_query($mysqli, "DELETE FROM project_milestones WHERE milestone_id = $milestone_id");

    logAction("Project", "Delete", "$session_name deleted milestone " . logPlain($milestone_name), $client_id, $project_id);

    flash_alert("Milestone <strong>" . htmlspecialchars(stripslashes($milestone_name), ENT_QUOTES) . "</strong> deleted", 'error');

    redirect();

}
