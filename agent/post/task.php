<?php

/*
 * RivetIT - GET/POST request handler for tasks
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

require_once __DIR__ . '/../../includes/project_tasks.php';
require_once __DIR__ . '/../../includes/task_approval_guard.php';

if (isset($_POST['add_task'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_POST['ticket_id']);
    $task_name = sanitizeInput($_POST['name']);

    // Get Client ID from tickets using the ticket_id (IT-RT2: an unknown ticket is an error, not a global one)
    if (!getFieldById('tickets', $ticket_id, 'ticket_id')) {
        flash_alert("Cannot find that ticket", 'error');
        redirect();
    }
    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));
    enforceClientAccess($client_id);

    mysqli_query($mysqli, "INSERT INTO tasks SET task_name = '$task_name', task_ticket_id = $ticket_id");

    $task_id = mysqli_insert_id($mysqli);

    logAction("Task", "Create", "$session_name created task " . logPlain($task_name), $client_id, $task_id);

    flash_alert("You created Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong>");

    redirect();

}

if (isset($_POST['add_project_task'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $project_id = intval($_POST['project_id']);
    $task_name = sanitizeInput($_POST['name']);
    $milestone_id = intval($_POST['milestone_id'] ?? 0);
    $assigned_to = intval($_POST['assigned_to'] ?? 0);
    $task_start = sanitizeInput($_POST['start'] ?? '');
    $task_due = sanitizeInput($_POST['due'] ?? '');
    $task_completion_estimate = intval($_POST['completion_estimate'] ?? 0);
    $task_progress = intval($_POST['progress'] ?? 0);
    if ($task_progress < 0) { $task_progress = 0; }
    if ($task_progress > 100) { $task_progress = 100; }

    // Resolve client from the project for access checks/logging (IT-RT3: an unknown project is an error, not a global one -
    // otherwise a task could be planted under the id of a project another department creates next)
    if (!getFieldById('projects', $project_id, 'project_id')) {
        flash_alert("Cannot find that project", 'error');
        redirect();
    }
    $client_id = intval(getFieldById('projects', $project_id, 'project_client_id'));
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    if ($task_start !== '' && $task_due !== '' && $task_due < $task_start) {
        flash_alert("The due date cannot be before the start date. Nothing was saved.", 'error');
        redirect();
    }

    // IT-RT4: a milestone must belong to this project
    if ($milestone_id && !projectTaskMilestoneInProject($mysqli, $milestone_id, $project_id)) {
        $milestone_id = 0;
    }
    $milestone_id_sql = $milestone_id ? $milestone_id : "NULL";
    $assigned_to_sql = $assigned_to ? $assigned_to : "NULL";
    $task_start_sql = $task_start ? "'$task_start'" : "NULL";
    $task_due_sql = $task_due ? "'$task_due'" : "NULL";

    mysqli_query($mysqli, "INSERT INTO tasks SET task_name = '$task_name', task_project_id = $project_id, task_milestone_id = $milestone_id_sql, task_assigned_to = $assigned_to_sql, task_start = $task_start_sql, task_due = $task_due_sql, task_completion_estimate = $task_completion_estimate, task_progress = $task_progress");

    $task_id = mysqli_insert_id($mysqli);

    // Priority, description, colour, lane and labels (DB 2.6.207; a no-op until Update Database has run)
    projectTaskApplyPostedExtras($mysqli, $task_id, $project_id, intval($session_user_id), lookupUserPermission('module_support') >= 3);

    logAction("Task", "Create", "$session_name created task " . logPlain($task_name), $client_id, $task_id);

    flash_alert("You created Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong>");

    redirect();

}

if (isset($_POST['edit_project_task'])) {

    validateCSRFToken($_POST['csrf_token']);

    $task_id = intval($_POST['task_id']);

    // A personal to-do (DB 2.6.257) is edited and deleted by its owner whatever their Tickets level; everything else needs the level
    if (!projectTaskIsOwnPersonal($mysqli, $task_id, intval($session_user_id))) {
        enforceUserPermission('module_support', 2);
    }

    $task_name = sanitizeInput($_POST['name']);
    $milestone_id = intval($_POST['milestone_id'] ?? 0);
    $assigned_to = intval($_POST['assigned_to'] ?? 0);
    $task_start = sanitizeInput($_POST['start'] ?? '');
    $task_due = sanitizeInput($_POST['due'] ?? '');
    $task_completion_estimate = intval($_POST['completion_estimate'] ?? 0);
    $task_progress = intval($_POST['progress'] ?? 0);
    if ($task_progress < 0) { $task_progress = 0; }
    if ($task_progress > 100) { $task_progress = 100; }

    // Resolve client from the task's project (or its ticket) for access checks/logging
    $ctx = taskEnforceAccess($mysqli, $task_id);   // IT-RT3-TASK-ACCESS: every governing department; an orphan is not reachable
    if (!$ctx) {
        flash_alert("That task no longer exists", 'error');
        redirect();
    }
    $client_id = $ctx['client_id'];
    if (!empty($ctx['personal_owner'])) {   // a personal to-do is not assigned to anyone: nobody else is told about it
        $assigned_to = 0;
        foreach (['assigned_to', 'assignees_present', 'assignee_ids'] as $k_) {
            unset($_POST[$k_]);
        }
    }

    // IT-RT16: the same rename rule as edit_ticket_task (a project task, or a ticket task opened through this form, can have a client approval too)
    // IT-RT17: and a save that is NOT a rename leaves the stored name byte for byte as it is (it used to write back the strip_tags / trim form of the posted name, which removed '<...>' text
    // from the wording the customer approved)
    $keep_task_name = false;
    if (lookupUserPermission('module_support') < 3) {
        $old_task = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT task_name FROM tasks WHERE task_id = $task_id"));
        if ($old_task && taskNameLockedByClientApproval($mysqli, $task_id)) {
            if (taskRenameRequested((string) $old_task['task_name'], (string) ($_POST['name'] ?? ''))) {
                taskRenameDeny((string) $old_task['task_name'], intval($client_id), $task_id);
            }
            $keep_task_name = true;
        }
    }

    if ($task_start !== '' && $task_due !== '' && $task_due < $task_start) {
        flash_alert("The due date cannot be before the start date. Nothing was saved.", 'error');
        redirect();
    }

    // IT-RT4-TASK-PROJECT-WRITE: when the task's project is another department's (a global ticket linked into it), the posted
    // milestone and labels are ignored and the task keeps what it has; otherwise the milestone must belong to the project.
    $project_hidden = projectTaskProjectHidden($mysqli, intval($session_user_id), !empty($session_is_admin), $ctx);
    $dropped_project_fields = false;
    if ($project_hidden) {
        // IT-RT6: say so when something the user posted is not saved (the edit form no longer offers the two fields for such a task, so this needs a hand-built post)
        $current_milestone = intval($ctx['row']['task_milestone_id'] ?? 0);
        $dropped_project_fields = ($milestone_id !== $current_milestone && isset($_POST['milestone_id']))
            || !empty($_POST['label_ids']) || trim((string) ($_POST['new_labels'] ?? '')) !== '';
        $milestone_id = $current_milestone;
        foreach (['label_ids', 'new_labels', 'labels_present', 'label_global'] as $k) {
            unset($_POST[$k]);
        }
    } elseif ($milestone_id && !projectTaskMilestoneInProject($mysqli, $milestone_id, intval($ctx['project_id']))) {
        $milestone_id = intval($ctx['row']['task_milestone_id'] ?? 0);
    }
    $milestone_id_sql = $milestone_id ? $milestone_id : "NULL";
    $assigned_to_sql = $assigned_to ? $assigned_to : "NULL";
    $task_start_sql = $task_start ? "'$task_start'" : "NULL";
    $task_due_sql = $task_due ? "'$task_due'" : "NULL";

    mysqli_query($mysqli, "UPDATE tasks SET " . ($keep_task_name ? '' : "task_name = '$task_name', ") . "task_milestone_id = $milestone_id_sql, task_assigned_to = $assigned_to_sql, task_start = $task_start_sql, task_due = $task_due_sql, task_completion_estimate = $task_completion_estimate, task_progress = $task_progress WHERE task_id = $task_id");

    // Priority, description, colour, lane, labels, assignees, reminder and repeat (DB 2.6.207 / 2.6.209; a no-op until Update Database has run)
    projectTaskApplyPostedExtras($mysqli, $task_id, $ctx['project_id'], intval($session_user_id), lookupUserPermission('module_support') >= 3, intval($ctx['row']['task_assigned_to'] ?? 0));

    logAction("Task", "Edit", "$session_name edited task " . logPlain($task_name), $client_id, $task_id);

    flash_alert("Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong> edited"
        . ($dropped_project_fields ? ". The milestone and labels were not changed: this task's project belongs to another department." : ''), $dropped_project_fields ? 'warning' : 'success');

    redirect();

}

if (isset($_POST['delete_project_task'])) {

    validateCSRFToken($_POST['csrf_token']);

    // Same level as the existing delete_task handler
    $task_id = intval($_POST['task_id']);

    // A personal to-do (DB 2.6.257) is edited and deleted by its owner whatever their Tickets level; everything else needs the level
    if (!projectTaskIsOwnPersonal($mysqli, $task_id, intval($session_user_id))) {
        enforceUserPermission('module_support', 3);
    }


    $ctx = taskEnforceAccess($mysqli, $task_id);
    if (!$ctx) {
        flash_alert("That task no longer exists", 'error');
        redirect();
    }
    $task_name = sanitizeInput($ctx['row']['task_name']);

    projectTaskDelete($mysqli, $task_id);

    logAction("Task", "Delete", "$session_name deleted task " . logPlain($task_name), $ctx['client_id'], $task_id);

    flash_alert("Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong> deleted", 'error');

    redirect();

}

if (isset($_POST['duplicate_project_task'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $task_id = intval($_POST['task_id']);

    $ctx = taskEnforceAccess($mysqli, $task_id);
    if (!$ctx || !$ctx['project_id'] || projectTaskProjectHidden($mysqli, intval($session_user_id), !empty($session_is_admin), $ctx)) {   // IT-RT4: never copy into another department's project
        flash_alert("That task cannot be duplicated", 'error');
        redirect();
    }
    $task_name = sanitizeInput($ctx['row']['task_name']);

    $new_id = projectTaskDuplicate($mysqli, $ctx);

    logAction("Task", "Create", "$session_name duplicated task " . logPlain($task_name), $ctx['client_id'], $new_id);

    flash_alert("Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong> duplicated");

    redirect();

}

if (isset($_POST['move_project_task'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $task_id = intval($_POST['task_id']);
    $target_project_id = intval($_POST['target_project_id'] ?? 0);
    $target_milestone_id = intval($_POST['target_milestone_id'] ?? 0);

    $ctx = taskEnforceAccess($mysqli, $task_id);
    if (!$ctx || !$ctx['project_id'] || projectTaskProjectHidden($mysqli, intval($session_user_id), !empty($session_is_admin), $ctx)) {   // IT-RT4: its project is another department's
        flash_alert("That task cannot be moved", 'error');
        redirect();
    }
    // The destination needs the same client access as the source
    $target_client_id = intval(getFieldById('projects', $target_project_id, 'project_client_id'));
    if ($target_client_id) {
        enforceClientAccess($target_client_id);
    }
    $task_name = sanitizeInput($ctx['row']['task_name']);

    $rekey = null;
    $error = projectTaskMove($mysqli, $ctx, $target_project_id, $target_milestone_id, $rekey);
    if ($error !== '') {
        flash_alert($error, 'error');
        redirect();
    }

    logAction("Task", "Edit", "$session_name moved task " . logPlain($task_name) . " to project #$target_project_id", $ctx['client_id'], $task_id);
    $move_note = '';
    if (!empty($rekey['rekeyed'])) {
        // IT-RT14: the approval links e-mailed for the moved task stopped working (they were key-only: the old department's contact could still answer); said in the audit log and to the agent
        logAction("Task", "Modify", "$session_name moved task " . logPlain($task_name) . " to project #$target_project_id: {$rekey['rekeyed']} client approval link(s) re-keyed ({$rekey['pending']} pending, " . count($rekey['withdrawn_ids']) . " withdrawn, {$rekey['kept']} kept for a level-3 user)", $ctx['client_id'], $task_id);
        foreach ($rekey['withdrawn_ids'] as $wid) {
            logAction("Task", "Delete", "$session_name withdrew client approval #$wid while moving task " . logPlain($task_name) . " to another project (nothing re-sends it)", $ctx['client_id'], $task_id);
        }
        $move_note = ". {$rekey['rekeyed']} client approval link(s) of the task were re-keyed (the old e-mailed links stopped working; nothing was re-sent)"
            . (count($rekey['withdrawn_ids']) > 0 ? ", " . count($rekey['withdrawn_ids']) . " pending one(s) withdrawn: a level-3 user asks again if needed" : '')
            . ($rekey['kept'] > 0 ? ", {$rekey['kept']} pending one(s) kept: only a level-3 user withdraws approvals" : '') . '.';
    }

    flash_alert("Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong> moved" . $move_note);

    redirect();

}

if (isset($_POST['edit_ticket_task'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $task_id = intval($_POST['task_id']);
    $task_name = sanitizeInput($_POST['name']);
    // IT-RT3: the pop-up has no order field; a save used to reset the task to position 0. Only a posted order changes it.
    $task_order_sql = isset($_POST['order']) ? ', task_order = ' . intval($_POST['order']) : '';
    $task_completion_estimate = intval($_POST['completion_estimate']);

    // IT-RT2: department from the task's ticket AND its project (a project-only task has no ticket)
    $ctx = taskEnforceAccess($mysqli, $task_id);
    if (!$ctx) {
        flash_alert("That task no longer exists", 'error');
        redirect();
    }
    $client_id = $ctx['client_id'];

    // IT-RT15: a client approval is an answer to THIS task text: below level 3 the name of a task that has a pending or an answered (approved / declined) client approval is not
    // changed (a level-2 technician could rename the approved task to something else and complete it under the customer's sign-off)
    $old_task = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT task_name FROM tasks WHERE task_id = $task_id"));
    $keep_task_name = false;   // IT-RT17: a save that is not a rename leaves the approved wording byte for byte as it is (no strip_tags / trim rewrite)
    if (lookupUserPermission('module_support') < 3 && $old_task && taskNameLockedByClientApproval($mysqli, $task_id)) {
        if (taskRenameRequested((string) $old_task['task_name'], (string) ($_POST['name'] ?? ''))) {
            taskRenameDeny((string) $old_task['task_name'], intval($client_id), $task_id);
        }
        $keep_task_name = true;
    }

    mysqli_query($mysqli, "UPDATE tasks SET " . ($keep_task_name ? '' : "task_name = '$task_name', ") . ltrim($task_order_sql, ', ') . ($task_order_sql !== '' ? ', ' : '') . "task_completion_estimate = $task_completion_estimate WHERE task_id = $task_id");

    logAction("Task", "Edit", "$session_name edited task " . logPlain($task_name), $client_id, $task_id);

    flash_alert("Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong> edited");

    redirect();

}

if (isset($_POST['edit_ticket_template_task'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    // IT-RT2: template tasks are global and shared by every department; only an administrator edits them (the admin pages already require it)
    enforceAdminPermission();

    $task_template_id = intval($_POST['task_template_id']);
    $task_name = sanitizeInput($_POST['name']);
    $task_order_sql = isset($_POST['order']) ? ', task_template_order = ' . intval($_POST['order']) : '';   // IT-RT3: the pop-up has no order field
    $task_completion_estimate = intval($_POST['completion_estimate']);

    mysqli_query($mysqli, "UPDATE task_templates SET task_template_name = '$task_name'$task_order_sql, task_template_completion_estimate = $task_completion_estimate WHERE task_template_id = $task_template_id");

    logAction("Task", "Edit", "$session_name edited task " . logPlain($task_name), 0, $task_template_id);

    flash_alert("Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong> edited");

    redirect();

}

if (isset($_GET['delete_task'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 3);

    $task_id = intval($_GET['delete_task']);

    // Get Client ID, task name from the task (a project-only task has no ticket: its client comes from the project)
    $ctx = taskEnforceAccess($mysqli, $task_id);
    if (!$ctx) {
        flash_alert("That task no longer exists", 'error');
        redirect();
    }
    $client_id = $ctx['client_id'];
    $task_name = sanitizeInput($ctx['row']['task_name']);

    projectTaskDelete($mysqli, $task_id);

    logAction("Task", "Delete", "$session_name deleted task " . logPlain($task_name), $client_id, $task_id);

    flash_alert("Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong> deleted", 'error');

    redirect();

}

if (isset($_GET['complete_task'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $task_id = intval($_GET['complete_task']);

    // Task may be ticket-linked or project-only (no ticket); IT-RT2: department checked against the ticket and the project
    $ctx = taskEnforceAccess($mysqli, $task_id);
    if (!$ctx) {
        flash_alert("That task no longer exists", 'error');
        redirect();
    }
    $row = $ctx['row'];
    $task_name = sanitizeInput($row['task_name']);
    $task_completion_estimate = intval($row['task_completion_estimate']);
    $ticket_id = intval($row['task_ticket_id']);
    $task_project_id = intval($row['task_project_id']);

    // Resolve client: from the ticket when present, otherwise from the project
    if ($ticket_id) {
        $client_id = intval($row['ticket_client_id']);
    } else {
        $client_id = intval(getFieldById('projects', $task_project_id, 'project_client_id'));
    }
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    // IT-DS-99: a task waiting for (or refused) approval cannot be completed from here
    if (taskApprovalBlocks($mysqli, $task_id)) {
        flash_alert("This task is waiting for approval (or was declined) and cannot be marked complete.", 'error');
        redirect();
    }

    mysqli_query($mysqli, "UPDATE tasks SET task_completed_at = NOW(), task_completed_by = $session_user_id, task_progress = 100 WHERE task_id = $task_id");

    // A repeating project task creates its next occurrence now (once; DB 2.6.209)
    if (empty($row['task_completed_at'])) {
        projectTaskCompleted($mysqli, $task_id, intval($session_user_id));
    }

    // Only log a time entry against a ticket for ticket-linked tasks.
    // Project-only tasks have no ticket, so we must NOT insert an orphan ticket_replies row.
    if ($ticket_id) {
        // Convert task completion estimate from minutes to TIME format
        $time_worked = gmdate("H:i:s", $task_completion_estimate * 60); // Convert minutes to HH:MM:SS

        // Add reply
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Completed Task - $task_name', ticket_reply_time_worked = '$time_worked', ticket_reply_type = 'System', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

        $ticket_reply_id = mysqli_insert_id($mysqli);
    }

    logAction("Task", "Edit", "$session_name completed task " . logPlain($task_name), $client_id, $task_id);

    flash_alert("Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong> Completed");

    redirect();

}

if (isset($_GET['undo_complete_task'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $task_id = intval($_GET['undo_complete_task']);

    // Task may be ticket-linked or project-only (no ticket); IT-RT2: department checked against the ticket and the project
    $ctx = taskEnforceAccess($mysqli, $task_id);
    if (!$ctx) {
        flash_alert("That task no longer exists", 'error');
        redirect();
    }
    $row = $ctx['row'];
    $task_name = sanitizeInput($row['task_name']);
    $ticket_id = intval($row['task_ticket_id']);
    $task_project_id = intval($row['task_project_id']);

    // Resolve client: from the ticket when present, otherwise from the project
    if ($ticket_id) {
        $client_id = intval($row['ticket_client_id']);
    } else {
        $client_id = intval(getFieldById('projects', $task_project_id, 'project_client_id'));
    }
    if ($client_id) {
        enforceClientAccess($client_id);
    }

    mysqli_query($mysqli, "UPDATE tasks SET task_completed_at = NULL, task_completed_by = NULL, task_progress = 0, task_status = IF(task_status = 'Done', 'To Do', task_status) WHERE task_id = $task_id");

    // Only log a time entry against a ticket for ticket-linked tasks (project-only tasks have no ticket)
    if ($ticket_id) {
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Undo Completed Task - $task_name', ticket_reply_time_worked = '00:00:00', ticket_reply_type = 'System', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

        $ticket_reply_id = mysqli_insert_id($mysqli);
    }

    logAction("Task", "Edit", "$session_name marked task " . logPlain($task_name) . " as incomplete", $client_id, $task_id);

    flash_alert("Task <strong>" . htmlspecialchars(stripslashes($task_name), ENT_QUOTES) . "</strong> marked as incomplete", 'error');

    redirect();

}

if (isset($_POST['add_ticket_task_approver'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $task_id = intval($_POST['task_id']);
    $scope = sanitizeInput($_POST['approval_scope']);
    $type = sanitizeInput($_POST['approval_type']);
    $approval_url_key = randomString(32);

    // IT-RT-IT-TENANT-10: allowlist scope and type. Internal approvals (the four-eyes control among agents) accept only 'any' and 'specific'.
    $allowed_types = ($scope === 'internal') ? ['any', 'specific'] : ['any', 'technical', 'billing'];
    if (!in_array($scope, ['client', 'internal'], true) || !in_array($type, $allowed_types, true)) {
        flash_alert("That approval type is not valid for this scope", 'error');
        redirect();
    }

    // Task/Ticket Info (IT-RT2: a missing task is refused before any field is read)
    $tt_row = mysqli_fetch_assoc(mysqli_query($mysqli, "
        SELECT * FROM tasks
        LEFT JOIN tickets ON ticket_id = task_ticket_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE task_id = $task_id LIMIT 1
        ")
    );
    if (!$tt_row) {
        flash_alert("Cannot find that task", 'error');
        redirect();
    }
    $task_name = sanitizeInput($tt_row['task_name']);
    $ticket_id = intval($tt_row['task_ticket_id']);
    $ticket_prefix = sanitizeInput($tt_row['ticket_prefix']);
    $ticket_number = intval($tt_row['ticket_number']);
    $ticket_subject = sanitizeInput($tt_row['ticket_subject']);
    $ticket_status = sanitizeInput($tt_row['ticket_status_name']);
    $ticket_url_key = sanitizeInput($tt_row['ticket_url_key']);
    $ticket_contact_id = intval($tt_row['ticket_contact_id']);
    // IT-RT11: the e-mail is built from the RAW values and escaped per sink (HTML text in the body, nothing in the subject); the sanitizeInput()'d copies above are SQL-escaped
    // (O'Neil -> O\'Neil) and stay for the notification row below. addToMailQueue() binds its values, so nothing is escaped for SQL here.
    $mail_task_name = (string) $tt_row['task_name'];
    $mail_ticket_prefix = (string) ($tt_row['ticket_prefix'] ?? '');
    $mail_ticket_subject = (string) ($tt_row['ticket_subject'] ?? '');
    $mail_ticket_status = (string) ($tt_row['ticket_status_name'] ?? '');
    $mail_ticket_url_key = rawurlencode((string) ($tt_row['ticket_url_key'] ?? ''));
    // IT-RT3-TASK-ACCESS: every department that governs the task (ticket, project); an orphan is refused
    $ctx = taskEnforceAccess($mysqli, $task_id);
    if (!$ctx) {
        flash_alert("Cannot find that task", 'error');
        redirect();
    }
    $client_id = $ctx['client_id'];   // logging only
    // IT-RT4: the contacts to mail belong to the ticket's own department (0 for a global ticket: nobody - IT-RT5: the technical/billing mail is skipped then, since contact_client_id = 0 would match every department-less contact), never to the department of a
    // project the ticket merely sits in. A project-only task has no ticket and keeps its project's department.
    $contacts_client_id = $ticket_id > 0 ? intval($tt_row['ticket_client_id'] ?? 0) : intval($ctx['client_id']);

    // IT-RT6: a department (client-scope) approval is asked of a portal contact: refuse it when nobody could ever be asked, instead of saving an approval that blocks the
    // task until a level-3 agent deletes it. A global ticket has no department (technical / billing contacts of "department 0" are not mailed), and "any" goes to
    // the ticket's own contact, which a project-only task does not have.
    if ($scope === 'client') {
        // IT-RT16: asking a CUSTOMER'S sign-off is a level-3 action (module_support 3 or an administrator role). Rounds 11-15 closed the ways a level-2 technician could address the
        // sign-off to a mailbox, contact or portal login he controls one door at a time (contact e-mail / flags / login / department / ticket contact edits, here and in the API,
        // imports and syncs) and each round found the next. Nothing in the database tells a customer's mailbox from a technician's own, so the one robust rule is that the
        // person who ASKS is trusted with the customer's address book. The approval is also bound to its recipients (task_approval_recipients, DB 2.6.239).
        if (lookupUserPermission('module_support') < 3) {
            logAction("Task", "Modify", "$session_name tried to ask a client " . $type . " approval of task " . logPlain($task_name) . " without the level-3 permission (refused)", $client_id, $ticket_id > 0 ? $ticket_id : 0);
            flash_alert("Asking a customer's sign-off needs a level-3 user (it decides who is addressed). Ask a level-3 user to add this approval.", 'error');
            redirect();
        }
        // IT-RT8: the recipients are resolved BEFORE the INSERT (flagged or primary contacts with a valid e-mail; the ticket's own contact for 'any')
        $reachable = taskClientApprovalReachable($mysqli, $type, $contacts_client_id, $ticket_id > 0 ? $ticket_contact_id : 0, $ticket_id > 0);
        if (!$reachable) {
            flash_alert("Nobody can receive that approval (this ticket has no department or contact for it). Choose an internal approver instead.", 'error');
            redirect();
        }
        // IT-RT17: a ticket with no department (a global ticket) has nobody a client approval can reach: the answer rule needs the task's department, so an approval asked here
        // would be accepted, mailed and then never answerable
        if ($ticket_id > 0 && $contacts_client_id < 1) {
            flash_alert("This ticket has no department, so a client sign-off could never be answered. Give the ticket a department first, or choose an internal approver.", 'error');
            redirect();
        }
        // IT-RT17: a closed ticket's sign-off is withdrawn at once (and cannot be answered), so asking one there only creates a row that is deleted
        if ($ticket_id > 0 && !empty($tt_row['ticket_closed_at'])) {
            flash_alert("This ticket is closed: a closed ticket's client approvals are withdrawn. Reopen the ticket before asking for a sign-off.", 'error');
            redirect();
        }
        // IT-RT17: the asker is not blind. The recipients (who gets mailed and who can answer in the portal) are SHOWN in the ask modal with who last changed each contact, and the asker
        // confirms them. A contact a level-2 user staged (e-mail / role / login moved to a mailbox of his) is visible there; the confirmed list is in the audit row, and a list that
        // changed between the modal and this save (recipients_digest) is refused.
        $review_set = taskClientApprovalRecipientSet($mysqli, $type, $contacts_client_id, $ticket_id > 0 ? $ticket_contact_id : 0, $ticket_id > 0);
        $review_digest = taskApprovalRecipientDigest($review_set);
        if (empty($_POST['recipients_confirm']) || (!isset($_POST['recipients_digest']) || !hash_equals($review_digest, (string) $_POST['recipients_digest']))   /* IT-RT18: the digest is REQUIRED */) {
            logAction("Task", "Modify", "$session_name did not confirm the recipients of the client " . $type . " approval of task " . logPlain($task_name) . " (" . (empty($_POST['recipients_confirm']) ? 'no confirmation' : 'the recipient list changed since it was shown') . "): refused", $client_id, $ticket_id > 0 ? $ticket_id : 0);
            flash_alert(empty($_POST['recipients_confirm']) ? "Review the recipients of this sign-off and tick the confirmation." : "The recipients of this sign-off changed while the form was open. Open it again and review the list.", 'error');
            redirect();
        }
        $review_text = [];
        $review_agent = [];
        $review_unvetted = [];
        foreach (taskApprovalRecipientReview($mysqli, $review_set, $ticket_id > 0 ? $ticket_contact_id : 0) as $rr) {
            if (!empty($rr['agent_below3'])) { $review_agent[] = '#' . (int) $rr['contact_id']; }
            if (!empty($rr['unvetted'])) { $review_unvetted[] = '#' . (int) $rr['contact_id'] . ' (' . $rr['unvetted_reason'] . ')'; }   // IT-RT19
            $review_text[] = '#' . $rr['contact_id'] . ' ' . logPlain($rr['contact_name']) . ' <' . $rr['contact_email'] . '> [' . implode('/', array_filter([$rr['primary'] ? 'primary' : '', $rr['technical'] ? 'technical' : '', $rr['billing'] ? 'billing' : ''])) . ($rr['mail'] ? ' mailed' : ' portal') . '; last changed ' . ($rr['last_by'] !== '' ? 'by ' . logPlain($rr['last_by']) . ' ' : '') . $rr['last_at'] . (!empty($rr['last_below3']) ? ', below level 3' : '') . (!empty($rr['is_ticket_contact']) ? ', ticket contact' : '') . ']';
        }
        if ($review_agent) {
            // IT-RT18: an address that is an agent account below level 3 (a technician's own mailbox on a contact): that recipient could never answer, and a sign-off aimed at it is refused
            logAction("Task", "Modify", "$session_name tried to ask the client " . $type . " approval of task " . logPlain($task_name) . " but recipient contact(s) " . implode(', ', $review_agent) . " use an address of an agent account below level 3 (refused)", $client_id, $ticket_id > 0 ? $ticket_id : 0);
            flash_alert("A recipient of this sign-off (contact " . implode(', ', $review_agent) . ") has the e-mail address of an agent account below full Support access. Correct the contact first.", 'error');
            redirect();
        }
        if ($review_unvetted) {
            // IT-RT19: a recipient nobody at level 3 has vetted (created / re-addressed by a user below level 3, an import, or no audit record) is REFUSED, not just flagged: open the contact as a level-3 user and save it
            logAction("Task", "Modify", "$session_name tried to ask the client " . $type . " approval of task " . logPlain($task_name) . " but recipient contact(s) " . implode(', ', $review_unvetted) . " are not vetted by a level-3 user (refused)", $client_id, $ticket_id > 0 ? $ticket_id : 0);
            flash_alert("A recipient of this sign-off (contact " . implode(', ', $review_unvetted) . ") was never checked by a level-3 user. Open the contact, check its e-mail address and save it, then ask again.", 'error');
            redirect();
        }
        $review_audit = ("$session_name confirmed the recipients of the client " . $type . " approval of task " . logPlain($task_name) . ": " . ($review_text ? implode('; ', $review_text) : 'none'));
    }

    // IT-RT10: an internal approval of a project-only task would be announced (notification, mail) with a link to a page that has no approve action: refuse it
    if ($scope === 'internal' && $ticket_id < 1) {
        flash_alert("Internal approvals need a ticket: a project-only task has no page where an agent can approve it. Link the task to a ticket first.", 'error');
        redirect();
    }

    $required_user_id = "NULL";
    if ($type == 'specific') {
        $required_user_id = intval($_POST['approval_required_user_id']);
        // A specific approver must be an active agent who can open this task's department, and cannot be the person asking
        $eligible = $required_user_id !== (int) $session_user_id && taskApproverEligible($mysqli, $required_user_id, 0);
        foreach ($ctx['access_client_ids'] as $cid) {
            $eligible = $eligible && taskApproverEligible($mysqli, $required_user_id, $cid);
        }
        if (!$eligible) {
            flash_alert("Choose a different agent to approve this task", 'error');
            redirect();
        }
    }

    // IT-RT14: asking again supersedes the older PENDING client approval of the same type on this task (a department move or a contact change re-keyed it: nobody holds its key,
    // and it kept blocking the task even after the new request was answered). The gate is not weakened: the new request is pending too and blocks until it is answered.
    // But replacing a CUSTOMER's pending approval is a delete of a level-3 action (delete_ticket_task_approver): a level-2 technician could otherwise drop the client's request
    // and send the replacement to a recipient he chose, so level 2 may only add an approval when none of that type is pending. The old row is deleted only after the new one is
    // inserted, in ONE transaction that first locks the task row (SELECT ... FOR UPDATE), so two concurrent re-asks serialise and exactly one pending approval is left.
    $old_pending = [];
    $recipient_keys = [];
    $recipient_set = [];
    mysqli_begin_transaction($mysqli);
    try {
        mysqli_query($mysqli, "SELECT task_id FROM tasks WHERE task_id = $task_id FOR UPDATE");
        if ($scope === 'client') {
            $op = mysqli_query($mysqli, "SELECT approval_id FROM task_approvals WHERE approval_task_id = $task_id AND approval_scope = 'client' AND approval_type = '$type' AND approval_status = 'pending'");   // IT-RT15: no FOR UPDATE here: task_approvals has no index on approval_task_id (it locked the whole table for every ask); the task row lock above already serialises the asks for this task
            while ($op && ($opr = mysqli_fetch_row($op))) { $old_pending[] = intval($opr[0]); }
            // IT-RT15: THE sign-off rule (approvalGateLockedFor): below level 3 a NEW client approval is not asked while the ticket (or, for a project-only task, the project) already has a
            // pending client approval on ANY task (this subsumes the R14 "cannot replace the pending one of the same type" check: a replacement is a pending one too). Checked inside the
            // transaction, after the task row is locked.
            if (approvalGateLockedFor($mysqli, $ticket_id > 0 ? ['ticket' => $ticket_id] : ['project' => intval($ctx['project_id'] ?? 0), 'tasks' => [$task_id]])) {
                mysqli_rollback($mysqli);
                logAction("Task", "Modify", "$session_name tried to ask a new client " . $type . " approval for task " . logPlain($task_name) . ($old_pending ? " (replacing pending approval(s) #" . implode(', #', $old_pending) . ")" : "") . " while a client sign-off approval is pending, without the level-3 permission (refused)", $client_id, $ticket_id > 0 ? $ticket_id : 0);
                flash_alert("A client sign-off approval is already pending" . ($old_pending ? " for this task (a " . htmlspecialchars($type) . " approval is waiting for the customer)" : " on this " . ($ticket_id > 0 ? "ticket" : "project")) . ". Only a level-3 user can replace it, delete it or ask another one.", 'error');
                redirect();
            }
        }
        mysqli_query($mysqli, "INSERT INTO task_approvals SET approval_scope = '$scope', approval_type = '$type', approval_required_user_id = $required_user_id, approval_status = 'pending', approval_created_by = $session_user_id, approval_url_key = '$approval_url_key', approval_task_id = $task_id");
        $approval_id = mysqli_insert_id($mysqli);
        // IT-RT16: who this approval was asked of (contact, e-mail and role flags as they are NOW, and one link key per mailed recipient)
        if ($scope === 'client' && $approval_id > 0 && taskApprovalRecipientsAvailable($mysqli)) {
            $recipient_set = taskClientApprovalRecipientSet($mysqli, $type, $contacts_client_id, $ticket_id > 0 ? $ticket_contact_id : 0, $ticket_id > 0);
            $recipient_keys = taskApprovalRecordRecipients($mysqli, $approval_id, $recipient_set);
        }
        if ($scope === 'client') {
            // IT-RT18: a level-3 re-ask clears the approval that closing the ticket withdrew (kept as 'declined' so the task stayed blocked)
            mysqli_query($mysqli, "DELETE FROM task_approvals WHERE approval_task_id = $task_id AND approval_scope = 'client' AND approval_status = 'declined' AND approval_approved_by = '" . APPROVAL_WITHDRAWN_MARKER . "' AND approval_id <> $approval_id");
        }
        if ($old_pending) {
            mysqli_query($mysqli, "DELETE FROM task_approvals WHERE approval_id IN (" . implode(',', $old_pending) . ") AND approval_task_id = $task_id AND approval_status = 'pending'");
            if (taskApprovalRecipientsAvailable($mysqli)) {
                mysqli_query($mysqli, "DELETE FROM task_approval_recipients WHERE recipient_approval_id IN (" . implode(',', $old_pending) . ")");
            }
        }
        approvalRecipientsPurge($mysqli);
        if (mysqli_errno($mysqli) || $approval_id < 1) {
            throw new mysqli_sql_exception(mysqli_error($mysqli) ?: 'approval insert failed', mysqli_errno($mysqli));
        }
        mysqli_commit($mysqli);
    } catch (Throwable $e) {
        mysqli_rollback($mysqli);
        error_log('add_ticket_task_approver: rolled back: ' . $e->getMessage());
        flash_alert("The approval could not be saved and nothing was changed. Try again.", 'error');
        redirect();
    }
    if ($scope === 'client') {
        // IT-RT17: the confirmed recipient list; IT-RT18: the WHOLE list, in rows of at most 900 bytes (log_description is varchar(1000); it used to be cut, hiding the later recipients)
        $review_rest = $review_audit . " (approval #$approval_id)";
        for ($review_part = 1; $review_rest !== '' && $review_part <= 12; $review_part++) {
            $review_chunk = mb_strcut($review_rest, 0, 900, 'UTF-8');
            $review_rest = (string) substr($review_rest, strlen($review_chunk));
            logAction("Task", "Modify", ($review_part > 1 ? "(part $review_part) " : '') . $review_chunk, $client_id, $ticket_id > 0 ? $ticket_id : 0);
        }
    }
    if ($old_pending) {
        logAction("Task", "Modify", "$session_name superseded pending client approval(s) #" . implode(', #', $old_pending) . " of task " . logPlain($task_name) . " with new approval #$approval_id", $client_id, $ticket_id > 0 ? $ticket_id : 0);
    }

    // --Notifications--

    // IT-RT11: the config values stay RAW (they used to be sanitizeInput()'d here, which put O\'Neil into the sender name and every address / link of the mail)
    $mail_base_url = (string) $config_base_url;
    $mail_h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

    $ticket_from = resolveTicketFromIdentity($ticket_id);

    // Get Company Info
    $crow = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies WHERE company_id = 1"));
    $company_name = (string) $crow['company_name'];
    $company_phone = (string) formatPhoneNumber($crow['company_phone'], $crow['company_phone_country_code']);

    // Email contents
    // Internal-scope approvals must be actioned via the authenticated agent
    // portal (login + module_support permission + specific-approver/no-self-approval
    // checks in the approve_ticket_task handler above) - unlike client-scope
    // approvals, they must never link to the unauthenticated guest approve flow,
    // which has no way to enforce those identity checks.
    // IT-RT6: a project-only task has no ticket: the mail is built from the project and the task (it said "[0] - " with a link to ticket 0)
    $project_only_task = $ticket_id < 1;
    $mail_on = mailConfigured($mysqli);   // IT-RT10/11: host OR provider, the same predicate the reachability check and cron/mail_queue.php use
    $approval_project_id = intval($ctx['project_id'] ?? 0);
    $subject = $project_only_task ? "Task approval required - $mail_task_name" : "Ticket task approval required - [$mail_ticket_prefix$ticket_number] - $mail_ticket_subject";   // plain text: no escaping
    if ($scope == 'internal') {
        $action_html = $project_only_task
            ? "To approve this task, please <a href=\"https://$mail_base_url/agent/project_details.php?project_id=$approval_project_id\">log in and view the project</a>."
            : "To approve this task, please <a href=\"https://$mail_base_url/agent/ticket.php?ticket_id=$ticket_id\">log in and view the ticket</a>.";
    } else {
        // IT-RT16: __RECIPIENT_KEY__ is replaced per recipient (each mailed contact has its own link, bound to that contact); an approval asked before DB 2.6.239 has the one shared key
        $action_html = "To approve this task, please click <a href=\"https://$mail_base_url/guest/guest_approve_ticket_task.php?task_approval_id=$approval_id&url_key=__RECIPIENT_KEY__\">here</a>.";
    }
    $ticket_block = $project_only_task ? "" : "Ticket: {$mail_h($mail_ticket_prefix)}$ticket_number<br>Subject: {$mail_h($mail_ticket_subject)}<br>Status: {$mail_h($mail_ticket_status)}<br>Portal: <a href=\"https://$mail_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=$mail_ticket_url_key\">View ticket</a><br><br>";
    $intro = $project_only_task ? "A project task requires your approval:- " : "A ticket regarding {$mail_h($mail_ticket_subject)} has a task requiring your approval:- ";
    $body = "<i style=\"color: #808080\">##- Please type your reply above this line -##</i><br><br>Hello,<br><br>$intro<br>Task name: {$mail_h($mail_task_name)}<br>Scope/Type: $scope - $type <br><br>$action_html<br>If you require further information, please reply to this e-mail.<br><br>$ticket_block--<br>{$mail_h($company_name)} - Support<br>{$mail_h($config_ticket_from_email)}<br>{$mail_h($company_phone)}";

    if ($scope == 'internal' && $type == 'specific' && $session_user_id !== $required_user_id) {
        // IT-RT8: a project-only task has no ticket: the notice names the task and links to the project (it said "ticket 0")
        $notice_text = $project_only_task ? "$session_name needs your approval for task $task_name" : "$session_name needs your approval for ticket $ticket_prefix$ticket_number task $task_name";
        $notice_action = $project_only_task ? 'project_details.php?project_id=' . $approval_project_id : 'ticket.php?ticket_id=' . $ticket_id;
        mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Ticket', notification = '$notice_text', notification_action = '$notice_action', notification_client_id = 0, notification_user_id = $required_user_id");

        if ($mail_on) {
            $agent_contact = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_name, user_email FROM users WHERE user_id = $required_user_id AND user_archived_at IS NULL"));
            $name = (string) $agent_contact['user_name'];
            $email = (string) $agent_contact['user_email'];

            // Only add contact to email queue if email is valid
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $data[] = [
                    'from' => $ticket_from['email'],
                    'from_name' => $ticket_from['name'],
                    'recipient' => $email,
                    'recipient_name' => $name,
                    'recipient_name_raw' => true,
                    'subject' => $subject,
                    'body' => $body
                ];

                addToMailQueue($data);
            }

        }
    }

    // IT-RT16: the client approval is mailed to the recorded recipients, each with ITS OWN link key (approvals asked before DB 2.6.239 are unbound: the shared key, the old recipients)
    if ($mail_on && $scope == 'client') {
        $data = [];
        if ($recipient_set) {
            foreach ($recipient_set as $rc) {
                if (empty($rc['mail'])) { continue; }
                $data[] = [
                    'from' => $ticket_from['email'],
                    'from_name' => $ticket_from['name'],
                    'recipient' => (string) $rc['contact_email'],
                    'recipient_name' => (string) $rc['contact_name'],
                    'recipient_name_raw' => true,
                    'subject' => $subject,
                    'body' => str_replace('__RECIPIENT_KEY__', rawurlencode((string) ($recipient_keys[$rc['contact_id']] ?? '')), $body)
                ];
            }
        } else {
            $legacy_body = str_replace('__RECIPIENT_KEY__', rawurlencode($approval_url_key), $body);
            if ($type == 'any') {
                $contact_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_name, contact_email FROM contacts WHERE contact_id = $ticket_contact_id LIMIT 1"));
                if (filter_var((string) ($contact_row['contact_email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
                    $data[] = ['from' => $ticket_from['email'], 'from_name' => $ticket_from['name'], 'recipient' => (string) $contact_row['contact_email'], 'recipient_name' => (string) ($contact_row['contact_name'] ?? ''), 'recipient_name_raw' => true, 'subject' => $subject, 'body' => $legacy_body];
                }
            } elseif (($type == 'technical' || $type == 'billing') && $contacts_client_id > 0) {
                foreach (taskClientApprovalRecipients($mysqli, $type, $contacts_client_id) as $rc) {
                    $data[] = ['from' => $ticket_from['email'], 'from_name' => $ticket_from['name'], 'recipient' => (string) $rc['contact_email'], 'recipient_name' => (string) $rc['contact_name'], 'recipient_name_raw' => true, 'subject' => $subject, 'body' => $legacy_body];
                }
            }
        }
        if ($data) {
            addToMailQueue($data);
        }
    }

    // Logging
    logAction("Task", "Edit", "$session_name added task approver for " . logPlain($task_name), $client_id, $task_id);

    flash_alert("Added approver");
    redirect();
}

if (isset($_GET['approve_ticket_task'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $task_id = intval($_GET['approve_ticket_task']);
    $approval_id = intval($_GET['approval_id']);

    $approval_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM task_approvals LEFT JOIN tasks on task_id = approval_task_id WHERE approval_id = $approval_id AND approval_task_id = $task_id AND approval_scope = 'internal'"));

    if (!$approval_row) {
        flash_alert("Cannot find/approve that task", 'error');
        redirect();
        exit;
    }

    $task_name = nullable_htmlentities($approval_row['task_name']);
    $scope = nullable_htmlentities($approval_row['approval_scope']);
    $type = nullable_htmlentities($approval_row['approval_type']);
    $required_user = intval($approval_row['approval_required_user_id']);
    $created_by = intval($approval_row['approval_created_by']);
    $ticket_id = intval($approval_row['task_ticket_id']);

    // IT-RT-IT-TENANT-4 / IT-RT3-TASK-ACCESS: every department that governs the task must be one this user may access (an orphan is refused)
    $ctx = taskEnforceAccess($mysqli, $task_id);
    if (!$ctx) {
        flash_alert("Cannot find/approve that task", 'error');
        redirect();
        exit;
    }
    $client_id = $ctx['client_id'];

    // Validate approver (deny)
    if ($required_user > 0 && $required_user !== (int) $session_user_id) {
        flash_alert("You cannot approve that task", 'error');
        redirect();
        exit;
    }
    // IT-RT-IT-TENANT-10: nobody approves their own request, whatever the type
    if ($created_by === (int) $session_user_id) {
        flash_alert("You cannot approve your own task", 'error');
        redirect();
        exit;
    }

    // Approve
    mysqli_query($mysqli, "UPDATE task_approvals SET approval_status = 'approved', approval_approved_by = $session_user_id WHERE approval_id = $approval_id AND approval_task_id = $task_id AND approval_scope = 'internal'");

    // Notify
    // IT-RT9: the name goes into SQL ESCAPED, from the raw value (nullable_htmlentities() leaves a backslash alone: a name ending in one made the INSERT fail with HTTP 500 after
    // the approval was recorded, and \n or \0 in a name were interpreted), and a project-only task has no ticket: the notice names the task and links to the project
    $task_name_raw = (string) $approval_row['task_name'];
    $task_name_sql = mysqli_real_escape_string($mysqli, $task_name_raw);
    $approve_project_id = intval($ctx['project_id'] ?? 0);
    $approve_text = $ticket_id > 0 ? "$session_name approved ticket task $task_name_sql" : "$session_name approved task $task_name_sql";
    $approve_action = $ticket_id > 0 ? "ticket.php?ticket_id=$ticket_id" : "project_details.php?project_id=$approve_project_id";
    mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Ticket', notification = '$approve_text', notification_action = '$approve_action', notification_client_id = $client_id, notification_user_id = $created_by");
    // TODO: Email agent

    // Logging (logAction escapes once: the raw name)
    logAction("Task", "Edit", "$session_name approved task " . $task_name_raw . " (approval $approval_id)", $client_id, $task_id);

    flash_alert("Approved");
    redirect();

}

if (isset($_GET['delete_ticket_task_approver'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 3);

    $approval_id = intval($_GET['delete_ticket_task_approver']);

    // IT-RT-IT-TENANT-4: resolve the approval's task and department first; a missing approval is an error, not a global one
    $approval_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT approval_task_id, task_ticket_id, task_project_id FROM task_approvals LEFT JOIN tasks ON task_id = approval_task_id WHERE approval_id = $approval_id"));
    if (!$approval_row) {
        flash_alert("Cannot find that approval request", 'error');
        redirect();
        exit;
    }
    $ctx = taskEnforceAccess($mysqli, intval($approval_row['approval_task_id']));   // IT-RT3-TASK-ACCESS
    if (!$ctx) {
        flash_alert("Cannot find that approval request", 'error');
        redirect();
        exit;
    }
    $client_id = $ctx['client_id'];

    mysqli_query($mysqli, "DELETE FROM task_approvals WHERE approval_id = $approval_id");
    approvalRecipientsPurge($mysqli);   // IT-RT17: no recipient row (contact e-mail, live link key) outlives its approval

    logAction("Task", "Delete", "$session_name deleted task approval request ($approval_id)", $client_id, intval($approval_row['approval_task_id']));

    flash_alert("Approval request deleted", 'error');

    redirect();

}

if (isset($_GET['complete_all_tasks'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_GET['complete_all_tasks']);

    // Get Client ID (IT-RT2: an unknown ticket is an error, not a global one)
    if (!getFieldById('tickets', $ticket_id, 'ticket_id')) {
        flash_alert("Cannot find that ticket", 'error');
        redirect();
    }
    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));
    enforceClientAccess($client_id);

    // IT-DS-99: tasks with a pending or declined approval are skipped
    mysqli_query($mysqli, "UPDATE tasks SET task_completed_at = NOW(), task_completed_by = $session_user_id WHERE task_ticket_id = $ticket_id AND task_completed_at IS NULL AND NOT " . TASK_APPROVAL_BLOCK_SQL);

    // Add reply
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Marked all tasks complete', ticket_reply_type = 'System', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

    $ticket_reply_id = mysqli_insert_id($mysqli);

    logAction("Ticket", "Edit", "$session_name marked all tasks complete for ticket", $client_id, $ticket_id);

    flash_alert("Marked all tasks Complete");

    redirect();

}

if (isset($_GET['undo_complete_all_tasks'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $ticket_id = intval($_GET['undo_complete_all_tasks']);

    // Get Client ID (IT-RT2: an unknown ticket is an error, not a global one)
    if (!getFieldById('tickets', $ticket_id, 'ticket_id')) {
        flash_alert("Cannot find that ticket", 'error');
        redirect();
    }
    $client_id = intval(getFieldById('tickets', $ticket_id, 'ticket_client_id'));
    enforceClientAccess($client_id);

    mysqli_query($mysqli, "UPDATE tasks SET task_completed_at = NULL, task_completed_by = NULL WHERE task_ticket_id = $ticket_id AND task_completed_at IS NOT NULL");

    // Add reply
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Marked all tasks incomplete', ticket_reply_type = 'System', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");

    $ticket_reply_id = mysqli_insert_id($mysqli);

    logAction("Ticket", "Edit", "$session_name marked all tasks as incomplete for ticket", $client_id, $ticket_id);

    flash_alert("Marked all tasks Incomplete", 'error');

    redirect();

}
