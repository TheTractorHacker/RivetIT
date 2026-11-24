<?php

// Default Column Sortby Filter
$sort = "ticket_number";
$order = "DESC";

// If client_id is in URI then show client Side Bar and client header
if (isset($_GET['client_id'])) {
    require_once "includes/inc_all_client.php";
    $client_query = "AND ticket_client_id = $client_id";
    $client_ticket_select_query = "AND ticket_client_id = $client_id"; // Used when linking a ticket to the project
    $client_url = "client_id=$client_id&";
} else {
    require_once "includes/inc_all.php";
    $client_query = '';
    $client_ticket_select_query = '';
    $client_url = '';
}

// Perms & Project client access snippet
enforceUserPermission('module_support');
require_once __DIR__ . '/../includes/project_tasks.php';
$project_permission_snippet = '';

if (!empty($client_access_string)) {
    $project_permission_snippet = "AND (project_client_id IN ($client_access_string) OR project_client_id = 0)";
}

if (isset($_GET['project_id'])) {
    $project_id = intval($_GET['project_id']);

    $sql_project = mysqli_query(
        $mysqli,
        "SELECT * FROM projects
        LEFT JOIN clients ON project_client_id = client_id
        LEFT JOIN users ON project_manager = user_id
        WHERE project_id = $project_id
        $project_permission_snippet
        LIMIT 1"
    );

    if (mysqli_num_rows($sql_project) == 0) {
        echo "<center><h1 class='text-secondary mt-5'>Nothing to see here</h1><a class='btn btn-lg btn-secondary mt-3' href='projects.php'><i class='fa fa-fw fa-arrow-left'></i> Go Back</a></center>";

        include_once "../includes/footer.php";
        exit;
    }

    $row = mysqli_fetch_assoc($sql_project);

    $project_id = intval($row['project_id']);
    $project_prefix = nullable_htmlentities($row['project_prefix']);
    $project_number = intval($row['project_number']);
    $project_name = nullable_htmlentities($row['project_name']);
    $project_description = nullable_htmlentities($row['project_description']);
    $project_due = nullable_htmlentities($row['project_due']);
    $project_created_at = date("Y-m-d", strtotime($row['project_created_at']));
    $project_updated_at = nullable_htmlentities($row['project_updated_at']);
    $project_completed_at = nullable_htmlentities($row['project_completed_at']);
    $project_archived_at = nullable_htmlentities($row['project_archived_at']);
    $client_id = intval($row['client_id']);
    $client_name = nullable_htmlentities($row['client_name']);
    if ($client_name) {
        $client_name_display = "<div class='text-secondary'><i class='fas fa-fw fa-users me-2'></i>$client_name</div>";
    } else {
        $client_name_display = "";
    }

    $project_manager = intval($row['user_id']);
    $project_manager_name = nullable_htmlentities($row['user_name']);

    // Planning / budget fields (captured now before $row is reused by later queries)
    $project_start = nullable_htmlentities($row['project_start']);
    $project_estimated_hours = $row['project_estimated_hours'] !== null ? floatval($row['project_estimated_hours']) : 0;
    $project_budget_amount = $row['project_budget_amount'] !== null ? floatval($row['project_budget_amount']) : 0;
    $project_hourly_rate = $row['project_hourly_rate'] !== null ? floatval($row['project_hourly_rate']) : 0;

    if ($project_manager) {
        $project_manager_display = "<div class='text-secondary'><i class='fas fa-fw fa-user-tie me-2'></i>$project_manager_name</div>";
    } else {
        $project_manager_display = "<div class='text-secondary'><i class='fas fa-fw fa-user-tie me-2'></i>No manager assigned</div>";
    }

    if ($project_completed_at) {
        $project_status_display = "<span class='badge rounded-pill text-bg-dark ms-2'>Closed</span>";
        $project_completed_date_display = "<div class='text-primary text-bold'><small><i class='fa fa-fw fa-door-closed me-2'></i>" . date('Y-m-d', strtotime($project_completed_at)) . "</small></div>";
    } else {
        $project_status_display = "<span class='badge rounded-pill text-bg-primary ms-2'>Open</span>";
        $project_completed_date_display = "";
    }

    // Override Tab Title // No Sanitizing needed as this var will only be used in the tab title
    $tab_title = "{$row['project_prefix']}{$row['project_number']}";
    $page_title = $row['project_name'];

    // IT-RT4: another department's ticket (and its tasks) linked into this project is not listed to an agent who cannot open that department
    $ticket_scope_snippet = !empty($client_access_string) ? "AND (ticket_client_id IN ($client_access_string) OR ticket_client_id = 0)" : '';
    $task_scope_snippet = !empty($client_access_string) ? "AND (tickets.ticket_client_id IS NULL OR tickets.ticket_client_id IN ($client_access_string) OR tickets.ticket_client_id = 0)" : '';

    // Get Tickets
    $sql_tickets = mysqli_query($mysqli, "SELECT * FROM tickets
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        LEFT JOIN clients ON ticket_client_id = client_id
        LEFT JOIN users ON ticket_assigned_to = user_id
        WHERE ticket_project_id = $project_id
        $ticket_scope_snippet
        ORDER BY $sort $order"
    );
    $ticket_count_visible = mysqli_num_rows($sql_tickets);   // rows this agent may open (lists)

    // IT-RT5: progress and the Close button are computed over ALL of the project's tickets and tasks (counts only, nothing else is read), never over
    // the visible subset: a restricted agent would see 100% and a Close button while another department's ticket is still open.
    $tc = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT(*) AS n, SUM(ticket_closed_at IS NOT NULL) AS closed, SUM(ticket_resolved_at IS NOT NULL) AS resolved FROM tickets WHERE ticket_project_id = $project_id"));
    $ticket_count = intval($tc['n']);
    $closed_ticket_count = intval($tc['closed']);
    $resolved_ticket_count = intval($tc['resolved']);
    $tickets_hidden_count = $ticket_count - $ticket_count_visible;

    $tickets_closed_percent = 100; //Default
    if ($ticket_count) {
        $tickets_closed_percent = round(($closed_ticket_count / $ticket_count) * 100);
    }

    $tickets_resolved_percent = 100; //Default
    if ($ticket_count) {
        $tickets_resolved_percent = round(($resolved_ticket_count / $ticket_count) * 100);
    }

    // Get All Tasks
    // LEFT JOIN (plus OR task_project_id) so that project-only tasks (task_project_id set,
    // no task_ticket_id) are included alongside tasks belonging to the project's tickets.
    $sql_tasks = mysqli_query($mysqli,
        "SELECT tasks.*, tickets.ticket_prefix, tickets.ticket_number, tickets.ticket_project_id,
                created_ticket.ticket_prefix AS created_ticket_prefix,
                created_ticket.ticket_number AS created_ticket_number,
                created_ticket.ticket_status AS created_ticket_status
        FROM tasks
        LEFT JOIN tickets ON tickets.ticket_id = tasks.task_ticket_id
        LEFT JOIN tickets AS created_ticket ON created_ticket.ticket_id = tasks.task_created_ticket_id
        WHERE (tickets.ticket_project_id = $project_id
        OR tasks.task_project_id = $project_id)
        $task_scope_snippet
        ORDER BY task_order ASC, task_created_at ASC"
    );
    $project_tasks = [];
    while ($task_row = mysqli_fetch_assoc($sql_tasks)) {
        $project_tasks[] = $task_row;
    }
    $task_count_visible = count($project_tasks);

    // Task totals over every task of the project (IT-RT5: counts only; the listed rows above stay department-scoped)
    $tk = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT(*) AS n, SUM(tasks.task_completed_at IS NOT NULL) AS done FROM tasks
        LEFT JOIN tickets ON tickets.ticket_id = tasks.task_ticket_id
        WHERE (tickets.ticket_project_id = $project_id OR tasks.task_project_id = $project_id)"));
    $task_count = intval($tk['n']);
    $completed_task_count = intval($tk['done']);
    $tasks_hidden_count = $task_count - $task_count_visible;

    // IT-RT6: per-milestone totals and the estimated-minutes fallback over EVERY task of the project too (counts and a sum only), like $tk above: a milestone showed
    // 100% (green, with a Mark Complete action) to a restricted agent while another department's task in it was still open.
    $ms_totals = [];
    $ms_q = mysqli_query($mysqli, "SELECT tasks.task_milestone_id AS m, COUNT(*) AS n, SUM(tasks.task_completed_at IS NOT NULL) AS done FROM tasks
        LEFT JOIN tickets ON tickets.ticket_id = tasks.task_ticket_id
        WHERE (tickets.ticket_project_id = $project_id OR tasks.task_project_id = $project_id) AND tasks.task_milestone_id IS NOT NULL
        GROUP BY tasks.task_milestone_id");
    while ($ms_q && ($ms_r = mysqli_fetch_assoc($ms_q))) {
        $ms_totals[intval($ms_r['m'])] = ['n' => intval($ms_r['n']), 'done' => intval($ms_r['done'])];
    }
    $est_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COALESCE(SUM(tasks.task_completion_estimate), 0) AS s FROM tasks
        LEFT JOIN tickets ON tickets.ticket_id = tasks.task_ticket_id
        WHERE (tickets.ticket_project_id = $project_id OR tasks.task_project_id = $project_id)"));
    $all_tasks_estimate_minutes = intval($est_row['s'] ?? 0);

    // Tasks Completed Percent
    $tasks_completed_percent = 0;
    if ($task_count) {
        $tasks_completed_percent = round(($completed_task_count / $task_count) * 100);
    }

    // Get Milestones for this project
    $sql_milestones = mysqli_query($mysqli, "SELECT * FROM project_milestones WHERE milestone_project_id = $project_id ORDER BY milestone_order ASC, milestone_id ASC");
    $project_milestones = [];
    while ($milestone_row = mysqli_fetch_assoc($sql_milestones)) {
        $project_milestones[] = $milestone_row;
    }
    $milestone_count = count($project_milestones);

    //Get Total Ticket Time
    $sql_ticket_total_reply_time = mysqli_query($mysqli, "SELECT SEC_TO_TIME(SUM(TIME_TO_SEC(ticket_reply_time_worked))) AS ticket_total_reply_time FROM ticket_replies
        LEFT JOIN tickets ON ticket_id = ticket_reply_ticket_id
        WHERE ticket_reply_archived_at IS NULL AND ticket_project_id = $project_id");
    $row = mysqli_fetch_assoc($sql_ticket_total_reply_time);
    $ticket_total_reply_time = nullable_htmlentities($row['ticket_total_reply_time']);

    // Get all Assigned ticket Users as a comma-separated string
    $sql_project_collaborators = mysqli_query($mysqli, "
        SELECT GROUP_CONCAT(DISTINCT user_name SEPARATOR ', ') AS user_names
        FROM users
        LEFT JOIN ticket_replies ON user_id = ticket_reply_by
        LEFT JOIN tickets ON ticket_id = ticket_reply_ticket_id
        WHERE ticket_reply_archived_at IS NULL AND ticket_project_id = $project_id
    ");

    // Fetch the result
    $row = mysqli_fetch_assoc($sql_project_collaborators);

    // The user names in a comma-separated string
    $ticket_collaborators = nullable_htmlentities($row['user_names']);

    // --- Budget / Effort rollup ---
    // Actual worked seconds from ticket replies on this project's tickets (same rollup as the time card)
    $bud_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COALESCE(SUM(TIME_TO_SEC(ticket_reply_time_worked)), 0) AS s
        FROM ticket_replies
        LEFT JOIN tickets ON ticket_id = ticket_reply_ticket_id
        WHERE ticket_reply_archived_at IS NULL AND ticket_project_id = $project_id"));
    $actual_seconds = intval($bud_row['s']);

    // Add completed project-only task estimates - these never create ticket_replies (guarded),
    // so they are not represented in the reply-time rollup above.
    $ptask_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COALESCE(SUM(task_completion_estimate), 0) * 60 AS s
        FROM tasks
        WHERE task_project_id = $project_id
        AND (task_ticket_id IS NULL OR task_ticket_id = 0)
        AND task_completed_at IS NOT NULL"));
    $actual_seconds += intval($ptask_row['s']);

    $actual_hours = $actual_seconds / 3600;

    // Estimated hours: use the project field, else fall back to the sum of task estimates
    $estimated_hours = $project_estimated_hours;
    if ($estimated_hours <= 0) {
        $estimated_hours = $all_tasks_estimate_minutes / 60;   // IT-RT6: every task of the project, not only the visible ones
    }
    $hours_percent = $estimated_hours > 0 ? round(($actual_hours / $estimated_hours) * 100) : 0;

    // Budget $ vs burned $ (actual hours x hourly rate)
    $burned_amount = $actual_hours * $project_hourly_rate;
    $budget_percent = $project_budget_amount > 0 ? round(($burned_amount / $project_budget_amount) * 100) : 0;

    // Only show the budget card when there is something meaningful to display
    /* config_module_enable_accounting gated - project_hourly_rate and
       project_budget_amount are dollar figures (this card shows a currency-
       formatted "Budget" line, numfmt_format_currency() and all), and this
       edition force-disables accounting/billing throughout the app. Without
       this check, a project that had a rate or budget set BEFORE accounting
       was turned off would keep showing it here regardless - the same class of
       leak already found and fixed on Quick Links, the agent nav's Finance
       dropdown, and the dashboard's Financial section. Time/effort tracking
       (estimated vs actual hours) has no dollar figure and is not gated - it is
       genuinely useful project-management data on its own, and this card
       degrades to showing only the Hours row when accounting is off and only
       time data exists. */
    $show_budget_card = $config_module_enable_accounting == 1
        && ($estimated_hours > 0 || $project_budget_amount > 0 || $project_hourly_rate > 0 || $actual_hours > 0);
    $show_hours_only_card = $config_module_enable_accounting != 1 && ($estimated_hours > 0 || $actual_hours > 0);

    // Priority / labels / description (DB 2.6.207); empty before Update Database
    $pt_ready = projectTaskPhase1Ready($mysqli);
    $pt_labels = $pt_ready ? projectTaskLabelsByTask($mysqli, array_map('intval', array_column($project_tasks, 'task_id'))) : [];

    // Renderer for a single task row (shared by the milestones section and the tasks card)
    $render_task_row = function ($t) use ($mysqli, $project_id, $client_id, $project_completed_at, $pt_ready, $pt_labels) {
        $t_id = intval($t['task_id']);
        $t_priority = $pt_ready ? projectTaskNormalizePriority($t['task_priority'] ?? 0) : 0;
        $t_prio_meta = projectTaskPriorityMeta($t_priority);
        $t_color = $pt_ready ? projectTaskNormalizeColor($t['task_color'] ?? '') : null;
        $t_has_desc = $pt_ready && trim((string) ($t['task_description'] ?? '')) !== '';
        $t_name = nullable_htmlentities($t['task_name']);
        $t_completed = !empty($t['task_completed_at']);
        $t_progress = intval($t['task_progress']);
        $t_due = nullable_htmlentities($t['task_due']);
        $t_ticket_id = intval($t['task_ticket_id']);
        $t_prefix = nullable_htmlentities($t['ticket_prefix'] ?? '');
        $t_number = nullable_htmlentities($t['ticket_number'] ?? '');
        // The ticket THIS task spawned via "Create Ticket" - a different
        // relationship from task_ticket_id above (a ticket's own checklist item),
        // see the task_created_ticket_id migration comment for why they are two
        // separate columns rather than one.
        $t_created_ticket_id = intval($t['task_created_ticket_id'] ?? 0);
        $t_created_ticket_prefix = nullable_htmlentities($t['created_ticket_prefix'] ?? '');
        $t_created_ticket_number = nullable_htmlentities($t['created_ticket_number'] ?? '');
        $t_created_ticket_open = !ticketStatusIsClosedName($mysqli, intval($t['created_ticket_status'] ?? 0)); // Closed by name (the id is per install)
        $csrf = $_SESSION['csrf_token'];
        $create_ticket_url = "modals/ticket/ticket_add_v2.php?client_id=$client_id&project_id=$project_id&source_task_id=$t_id&subject=" . urlencode($t['task_name'] ?? '');
        ?>
        <tr<?= $t_color ? ' style="box-shadow: inset 4px 0 0 ' . $t_color . ';"' : '' ?>>
            <td style="width: 28px;">
                <?php if ($t_completed) { ?>
                    <a href="post.php?undo_complete_task=<?= $t_id ?>&csrf_token=<?= $csrf ?>" title="Mark incomplete">
                        <i class="far fa-check-square text-success"></i>
                    </a>
                <?php } else { ?>
                    <a href="post.php?complete_task=<?= $t_id ?>&csrf_token=<?= $csrf ?>" title="Mark complete">
                        <i class="far fa-square text-secondary"></i>
                    </a>
                <?php } ?>
            </td>
            <td>
                <?php if ($t_priority > 0) { ?>
                    <span class="badge text-white me-1" style="background: <?= $t_prio_meta['color'] ?>;" title="<?= nullable_htmlentities($t_prio_meta['name']) ?> priority"><i class="fas fa-fw <?= $t_prio_meta['icon'] ?> me-1"></i><?= nullable_htmlentities($t_prio_meta['name']) ?></span>
                <?php } ?>
                <a href="#" class="ajax-modal <?= $t_completed ? 'text-secondary' : 'text-reset' ?>" data-modal-url="modals/project/task_detail.php?id=<?= $t_id ?>" data-modal-size="lg" style="<?= $t_completed ? 'text-decoration: line-through;' : '' ?>"><?= $t_name ?></a>
                <?php if ($t_has_desc) { ?>
                    <i class="fas fa-fw fa-align-left text-secondary ms-1" title="Has a description"></i>
                <?php } ?>
                <?php foreach ($pt_labels[$t_id] ?? [] as $t_label) { ?>
                    <?= projectTaskLabelChip($t_label) ?>
                <?php } ?>
                <?php if ($t_ticket_id) { ?>
                    <a href="ticket.php?ticket_id=<?= $t_ticket_id ?>" class="badge text-bg-light border ms-1"><?= "$t_prefix$t_number" ?></a>
                <?php } ?>
                <?php if ($t_created_ticket_id) { ?>
                    <a href="ticket.php?ticket_id=<?= $t_created_ticket_id ?>"
                       class="badge <?= $t_created_ticket_open ? 'text-bg-primary' : 'text-bg-secondary' ?> ms-1"
                       title="<?= $t_created_ticket_open ? 'Open' : 'Closed' ?> ticket created from this task">
                        <i class="fas fa-fw fa-life-ring me-1"></i><?= "$t_created_ticket_prefix$t_created_ticket_number" ?>
                    </a>
                <?php } ?>
                <?php if ($t_due) { ?>
                    <?php $t_late = !$t_completed && strtotime($t_due . ' 23:59:59') < time(); ?>
                    <span class="badge <?= $t_late ? 'text-bg-light border border-danger text-danger' : 'text-bg-light border' ?> ms-1" <?= $t_late ? 'title="Overdue"' : '' ?>><i class="far fa-calendar me-1"></i><?= $t_due ?></span>
                <?php } ?>
                <?php if (!$t_completed && $t_progress > 0) { ?>
                    <span class="badge text-bg-info ms-1"><?= $t_progress ?>%</span>
                <?php } ?>
            </td>
            <td class="text-end" style="width: 34px;">
                <div class="dropdown">
                    <a href="#" data-bs-toggle="dropdown" aria-label="Task actions" title="Task actions"><i class="fas fa-ellipsis-v text-secondary"></i></a>
                    <div class="dropdown-menu dropdown-menu-right">
                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/project/task_detail.php?id=<?= $t_id ?>" data-modal-size="lg"><i class="fas fa-fw fa-expand-alt me-2"></i>Details</a>
                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/project/task_edit.php?id=<?= $t_id ?>"><i class="fas fa-fw fa-edit me-2"></i>Edit</a>
                        <?php if (!$t_created_ticket_id && empty($project_completed_at)) { ?>
                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="<?= $create_ticket_url ?>" data-modal-size="lg" title="Turn this task into a real ticket - assignment, status workflow, department communication"><i class="fas fa-fw fa-life-ring me-2"></i>Create Ticket</a>
                        <?php } ?>
                        <div class="dropdown-divider"></div>
                        <a class="dropdown-item text-danger confirm-link" data-confirm-message="Delete this task? This cannot be undone." href="post.php?delete_task=<?= $t_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-trash me-2"></i>Delete</a>
                    </div>
                </div>
            </td>
        </tr>
        <?php
    };

    ?>

<!-- Breadcrumbs-->
<ol class="breadcrumb d-print-none">
    <li class="breadcrumb-item">
        <a href="projects.php">Projects</a>
    </li>
    <li class="breadcrumb-item active">Project Details</li>
</ol>

<!-- Project view tabs -->
<link rel="stylesheet" href="css/area_projects.css">
<ul class="nav nav-pills mb-3 d-print-none">
    <li class="nav-item">
        <a class="nav-link active" href="project_details.php?<?= $client_url ?>project_id=<?= $project_id ?>"><i class="fas fa-fw fa-info-circle me-2"></i>Details</a>
    </li>
    <li class="nav-item">
        <a class="nav-link" href="project_gantt.php?<?= $client_url ?>project_id=<?= $project_id ?>"><i class="fas fa-fw fa-stream me-2"></i>Gantt</a>
    </li>
    <li class="nav-item">
        <a class="nav-link" href="project_kanban.php?<?= $client_url ?>project_id=<?= $project_id ?>"><i class="fas fa-fw fa-columns me-2"></i>Kanban</a>
    </li>
</ul>

<!-- Project Header -->
<div class="card project-header-card">
    <div class="card-header">
        <h5 class="card-title">
            <i class="fas fa-project-diagram text-secondary me-2"></i>
            <span class="h4"><?= "$project_prefix$project_number$project_status_display" ?></span>
            <?php require_once __DIR__ . '/includes/project_health.php'; echo ' ' . projectHealthBadge($project_due, $completed_task_count, $task_count, $project_completed_at); ?>
        </h5>
        <div class="card-tools d-print-none">
            <?php /* Not a real .btn-group: these are separate, unrelated actions
                     (New / Link / Close / overflow menu) spaced apart with their
                     own me-2/me-3 margins, not a joined segmented control. But
                     .btn-group's CSS still saw the "Close" <a class="btn"> as a
                     direct-child button sitting between two .dropdown wrappers
                     and treated it as a middle segment: zeroed all 4 of its
                     corners square and pulled it left 1px with a border, which
                     showed up as a stray vertical line between Link and Close
                     and a Close button that wasn't rounded like its neighbors. */ ?>
            <div class="d-flex align-items-center">
                <?php if (empty($project_completed_at)) { ?>
                    <div class="dropdown me-2">
                        <button class="btn btn-primary btn-sm" type="button" id="projectNewMenuButton" data-bs-toggle="dropdown">
                            <i class="fas fa-fw fa-plus me-2"></i>New
                        </button>
                        <div class="dropdown-menu">
                            <a class="dropdown-item text-dark ajax-modal" href="#" data-modal-url="modals/ticket/ticket_add_v2.php?<?= $client_url ?>&project_id=<?= $project_id ?>" data-modal-size="lg">
                                <i class="fa fa-fw fa-life-ring me-2"></i>Ticket
                            </a>
                            <a class="dropdown-item text-dark ajax-modal" href="#" data-modal-url="modals/project/milestone_add.php?project_id=<?= $project_id ?>">
                                <i class="fa fa-fw fa-flag-checkered me-2"></i>Milestone
                            </a>
                            <a class="dropdown-item text-dark ajax-modal" href="#" data-modal-url="modals/project/task_add.php?project_id=<?= $project_id ?>">
                                <i class="fa fa-fw fa-tasks me-2"></i>Task
                            </a>
                        </div>
                    </div>
                    <div class="dropdown">
                        <button class="btn btn-outline-primary btn-sm me-3" type="button" id="projectLinkMenuButton" data-bs-toggle="dropdown">
                            <i class="fas fa-fw fa-link me-2"></i>Link
                        </button>
                        <div class="dropdown-menu">
                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/project/project_link_ticket.php?<?= $client_url ?>project_id=<?= $project_id ?>">
                                <i class="fas fa-fw fa-life-ring me-2"></i>Open Ticket
                            </a>
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/project/project_link_closed_ticket.php?<?= $client_url ?>project_id=<?= $project_id ?>">
                                <i class="fas fa-fw fa-life-ring me-2"></i>Closed Ticket
                            </a>
                        </div>
                    </div>
                <?php } ?>
                <?php if (($tickets_closed_percent == 100 || $tickets_resolved_percent == 100) && empty($project_completed_at)) { ?>
                    <a class="btn btn-dark btn-sm confirm-link" data-confirm-message="Close this project? You can reopen it later from its Actions menu." href="post.php?close_project=<?= $project_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                        <i class="fas fa-fw fa-check me-2"></i>Close
                    </a>
                <?php } ?>
                <div class="dropdown dropleft text-center ms-3">
                    <button class="btn btn-secondary btn-sm" type="button" id="projectActionsMenuButton" aria-label="Project actions" title="Project actions" data-bs-toggle="dropdown" data-boundary="window">
                        <i class="fas fa-fw fa-ellipsis-v"></i>
                    </button>
                    <div class="dropdown-menu">
                        <?php if (empty($project_completed_at)) { ?>
                            <a class="dropdown-item ajax-modal" href="#"
                                data-modal-url = "modals/project/project_edit.php?id=<?= $project_id ?>">
                                <i class="fas fa-fw fa-edit me-2"></i>Edit
                            </a>
                        <?php } ?>
                        <?php if (!empty($project_completed_at) && empty($project_archived_at) && lookupUserPermission("module_support") >= 2) { ?>
                            <a class="dropdown-item confirm-link" data-confirm-message="Reopen this project? It moves back to the Open list." href="post.php?reopen_project=<?= $project_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                <i class="fas fa-fw fa-redo me-2"></i>Reopen
                            </a>
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item text-danger text-bold confirm-link" data-confirm-message="Archive this project? You can restore it from the Archived list." href="post.php?archive_project=<?= $project_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                <i class="fas fa-fw fa-archive me-2"></i>Archive
                            </a>
                        <?php } ?>
                        <?php if (!empty($project_archived_at) && lookupUserPermission("module_support") >= 3) { ?>
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item text-danger confirm-link" data-confirm-message="Permanently delete this project? This cannot be undone." href="post.php?delete_project=<?php echo $project_id; ?>&csrf_token=<?php echo $_SESSION['csrf_token'] ?>">
                                <i class="fas fa-fw fa-trash me-2"></i>Delete
                            </a>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card-group mb-3 project-summary-group">
    <div class="card card-body">
        <h5 class="mb-0"><?= $project_name ?></h5>
        <div><small class="text-secondary"><?php echo $project_description; ?></small></div>
    </div>
    <div class="card card-body">
        <div><?php echo $client_name_display; ?></div>
        <div><?php echo $project_manager_display; ?></div>
        <div class='text-secondary'><i class='fa fa-fw fa-calendar-check me-2'></i>Due <?php echo $project_due ?: 'not set'; ?></div>
        <div><?php echo $project_completed_date_display; ?></div>
        <!-- Time tracking -->
        <?php if ($ticket_total_reply_time) { ?>
            <div>
                <i class="far fa-fw fa-clock text-secondary me-2"></i>Total time worked: <?php echo $ticket_total_reply_time; ?>
            </div>
        <?php } ?>
    </div>

    <div class="card card-body">
        <?php /* Label ABOVE each bar, not inside its fill div - matching the
                 Budget & Effort card's own pattern below. A Bootstrap
                 .progress-bar's label lives inside the fill, so at 0% (a brand
                 new project, nothing closed or completed yet - exactly this
                 project's state: 0 of 7 tasks done) the fill is 0px wide and
                 the label has no room to render at all. The bar was there, the
                 text was not - it just looked like an empty grey strip with a
                 stray icon in the corner. Reproduced and confirmed fixed at
                 both 0% and a real in-progress percentage. */ ?>
        <?php if ($ticket_count) { ?>
            <div class="d-flex justify-content-between">
                <span class="text-secondary"><i class="fa fa-fw fa-life-ring me-2"></i>Tickets</span>
                <span><strong><?php echo $closed_ticket_count; ?></strong> / <?php echo $ticket_count; ?> closed (<?php echo $tickets_closed_percent; ?>%)</span>
            </div>
            <div class="progress mt-1" style="height: 20px;">
                <div class="progress-bar bg-primary" style="width: <?php echo $tickets_closed_percent; ?>%;"></div>
            </div>
        <?php } ?>
        <?php if ($task_count) { ?>
            <div class="d-flex justify-content-between<?php echo $ticket_count ? ' mt-3' : ''; ?>">
                <span class="text-secondary"><i class="fa fa-fw fa-tasks me-2"></i>Tasks</span>
                <span><strong><?php echo $completed_task_count; ?></strong> / <?php echo $task_count; ?> done (<?php echo $tasks_completed_percent; ?>%)</span>
            </div>
            <div class="progress mt-1" style="height: 20px;">
                <div class="progress-bar bg-secondary" style="width: <?php echo $tasks_completed_percent; ?>%;"></div>
            </div>
        <?php } ?>
        <?php if ($tickets_hidden_count > 0 || $tasks_hidden_count > 0) { ?>
            <div class="text-secondary small mt-2"><i class="fa fa-fw fa-lock me-2"></i><?php echo intval($tickets_hidden_count); ?> ticket(s) and <?php echo intval($tasks_hidden_count); ?> task(s) are in departments you cannot open (counted in the progress).</div>
        <?php } ?>
        <?php if ($ticket_collaborators) { ?>
            <div class=mt-1>
                <i class="fas fa-fw fa-users me-2 text-secondary"></i><?php echo $ticket_collaborators; ?>
            </div>
        <?php } ?>
    </div>
</div>

<!-- Budget & Effort card -->
<?php if ($show_budget_card) { ?>
    <div class="card mb-3">
        <div class="card-header py-2">
            <h5 class="card-title mt-2 mb-2"><i class="fas fa-fw fa-coins me-2"></i>Budget &amp; Effort</h5>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-6 mb-2 mb-md-0">
                    <div class="d-flex justify-content-between">
                        <span class="text-secondary"><i class="far fa-fw fa-clock me-2"></i>Hours</span>
                        <span><strong><?php echo number_format($actual_hours, 1); ?></strong> / <?php echo number_format($estimated_hours, 1); ?> hrs (<?php echo $hours_percent; ?>%)</span>
                    </div>
                    <div class="progress mt-1" style="height: 20px;">
                        <div class="progress-bar <?php echo $hours_percent > 100 ? 'bg-danger' : 'bg-info'; ?>" style="width: <?php echo min($hours_percent, 100); ?>%;"></div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="d-flex justify-content-between">
                        <span class="text-secondary"><i class="fas fa-fw fa-dollar-sign me-2"></i>Budget</span>
                        <span><strong><?php echo numfmt_format_currency($currency_format, $burned_amount, $session_company_currency); ?></strong> / <?php echo numfmt_format_currency($currency_format, $project_budget_amount, $session_company_currency); ?> (<?php echo $budget_percent; ?>%)</span>
                    </div>
                    <div class="progress mt-1" style="height: 20px;">
                        <div class="progress-bar <?php echo $budget_percent > 100 ? 'bg-danger' : 'bg-success'; ?>" style="width: <?php echo min($budget_percent, 100); ?>%;"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php } elseif ($show_hours_only_card) { ?>
    <!-- Same time-tracking row as the card above, no dollar figures - shown when
         accounting is off but hours were tracked anyway, so that data is not
         simply hidden along with the budget line it does not need. -->
    <div class="card mb-3">
        <div class="card-header py-2">
            <h5 class="card-title mt-2 mb-2"><i class="far fa-fw fa-clock me-2"></i>Effort</h5>
        </div>
        <div class="card-body">
            <div class="d-flex justify-content-between">
                <span class="text-secondary"><i class="far fa-fw fa-clock me-2"></i>Hours</span>
                <span><strong><?php echo number_format($actual_hours, 1); ?></strong> / <?php echo number_format($estimated_hours, 1); ?> hrs (<?php echo $hours_percent; ?>%)</span>
            </div>
            <div class="progress mt-1" style="height: 20px;">
                <div class="progress-bar <?php echo $hours_percent > 100 ? 'bg-danger' : 'bg-info'; ?>" style="width: <?php echo min($hours_percent, 100); ?>%;"></div>
            </div>
        </div>
    </div>
<?php } ?>

<div class="row">
    <div class="col-md-9">

        <?php if ($milestone_count == 0 && $ticket_count_visible == 0) { ?>
        <!-- Nothing to show here at all: no milestones, no linked tickets. Without
             this, col-md-9 rendered completely blank (both cards below are their
             own "if count > 0" blocks) while col-md-3 held only the Tasks card -
             a project with tasks but no milestones/tickets yet looked like a mostly
             broken, empty page. Quick actions match what the card-tools buttons on
             the (now-hidden) Milestones/Tickets cards already offer, so a new
             project's very first action is one click away instead of requiring the
             agent to already know those buttons exist elsewhere on a fuller project. -->
        <div class="card mb-3">
            <div class="card-body it-empty-state">
                <div class="it-empty-icon"><i class="fas fa-project-diagram"></i></div>
                <p class="it-empty-title">Nothing planned yet beyond tasks</p>
                <p class="it-empty-subtitle">Break this project into milestones, or link the ticket(s) it already involves.</p>
                <div class="it-empty-actions">
                    <?php if (empty($project_completed_at)) { ?>
                        <a class="btn btn-primary btn-sm ajax-modal" href="#" data-modal-url="modals/project/milestone_add.php?project_id=<?= $project_id ?>">
                            <i class="fas fa-fw fa-flag-checkered me-1"></i>Add Milestone
                        </a>
                    <?php } ?>
                    <a class="btn btn-secondary btn-sm ajax-modal" href="#" data-modal-url="modals/project/project_link_ticket.php?<?= $client_url ?>project_id=<?= $project_id ?>">
                        <i class="fas fa-fw fa-link me-1"></i>Link Existing Ticket
                    </a>
                    <a class="btn btn-secondary btn-sm ajax-modal" href="#" data-modal-url="modals/ticket/ticket_add_v2.php?client_id=<?= $client_id ?>&project_id=<?= $project_id ?>" data-modal-size="lg">
                        <i class="fas fa-fw fa-plus me-1"></i>New Ticket
                    </a>
                </div>
            </div>
        </div>
        <?php } ?>

        <!-- Milestones card -->
        <?php if ($milestone_count > 0) { ?>
            <div class="card mb-3">
                <div class="card-header py-2">
                    <h5 class="card-title mt-2 mb-2"><i class="fas fa-fw fa-flag-checkered me-2"></i>Milestones</h5>
                    <div class="card-tools">
                        <?php if (empty($project_completed_at)) { ?>
                            <a class="btn btn-sm btn-secondary ajax-modal" href="#" data-modal-url="modals/project/milestone_add.php?project_id=<?= $project_id ?>" title="New Milestone"><i class="fas fa-fw fa-plus"></i></a>
                        <?php } ?>
                    </div>
                </div>
                <div class="card-body p-0">
                    <?php foreach ($project_milestones as $ms) {
                        $ms_id = intval($ms['milestone_id']);
                        $ms_name = nullable_htmlentities($ms['milestone_name']);
                        $ms_description = nullable_htmlentities($ms['milestone_description']);
                        $ms_due = nullable_htmlentities($ms['milestone_due']);
                        $ms_status = nullable_htmlentities($ms['milestone_status']);
                        $ms_is_complete = ($ms_status == 'completed');

                        // Tasks belonging to this milestone
                        $ms_tasks = array_filter($project_tasks, function ($t) use ($ms_id) {
                            return intval($t['task_milestone_id']) === $ms_id;
                        });
                        // IT-RT6: totals over every task in the milestone (the rows listed below stay department-scoped)
                        $ms_total = $ms_totals[$ms_id]['n'] ?? count($ms_tasks);
                        $ms_done = $ms_totals[$ms_id]['done'] ?? 0;
                        if ($ms_total) {
                            $ms_percent = round(($ms_done / $ms_total) * 100);
                        } else {
                            $ms_percent = $ms_is_complete ? 100 : 0;
                        }
                        ?>
                        <div class="border-bottom p-3">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <?php if ($ms_is_complete) { ?>
                                        <span class="badge text-bg-success"><i class="fas fa-check"></i></span>
                                    <?php } ?>
                                    <strong><?php echo $ms_name; ?></strong>
                                    <?php if ($ms_due) { ?>
                                        <?php $ms_late = !$ms_is_complete && strtotime($ms_due . ' 23:59:59') < time(); ?>
                                        <span class="badge <?= $ms_late ? 'text-bg-light border border-danger text-danger' : 'text-bg-light border' ?> ms-1"><i class="far fa-calendar me-1"></i><?php echo $ms_due; ?></span>
                                    <?php } ?>
                                    <?php if ($ms_description) { ?>
                                        <div><small class="text-secondary"><?php echo $ms_description; ?></small></div>
                                    <?php } ?>
                                </div>
                                <div class="dropdown">
                                    <a href="#" data-bs-toggle="dropdown" aria-label="Milestone actions" title="Milestone actions"><i class="fas fa-ellipsis-v text-secondary"></i></a>
                                    <div class="dropdown-menu dropdown-menu-right">
                                        <?php if (empty($project_completed_at)) { ?>
                                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/project/task_add.php?project_id=<?= $project_id ?>&milestone_id=<?= $ms_id ?>"><i class="fas fa-fw fa-plus me-2"></i>Add Task</a>
                                            <a class="dropdown-item confirm-link" data-confirm-message="<?= $ms_is_complete ? 'Reopen this milestone?' : 'Mark this milestone as complete?' ?>" href="post.php?toggle_milestone=<?= $ms_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>"><i class="fas fa-fw fa-check me-2"></i><?= $ms_is_complete ? 'Reopen' : 'Mark Complete' ?></a>
                                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/project/milestone_edit.php?id=<?= $ms_id ?>"><i class="fas fa-fw fa-edit me-2"></i>Edit</a>
                                            <div class="dropdown-divider"></div>
                                        <?php } ?>
                                        <a class="dropdown-item text-danger confirm-link" data-confirm-message="Delete this milestone? Its tasks are kept." href="post.php?delete_milestone=<?= $ms_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>"><i class="fas fa-fw fa-trash me-2"></i>Delete</a>
                                    </div>
                                </div>
                            </div>
                            <?php /* Same 0%-label bug as the cards above, here too: a brand
                                     new milestone with nothing done yet is $ms_done=0, so the bar's
                                     fill is 0px wide and "0 / N" had no room to render inside it -
                                     it just looked like a bare grey strip. Label moved above,
                                     small to match this card's already-compact row height. */ ?>
                            <div class="d-flex justify-content-between mt-2">
                                <small class="text-secondary"><?php echo "$ms_done / $ms_total tasks"; ?></small>
                                <small class="text-secondary"><?php echo $ms_percent; ?>%</small>
                            </div>
                            <div class="progress mt-1" style="height: 16px;">
                                <div class="progress-bar <?php echo $ms_percent >= 100 ? 'bg-success' : 'bg-secondary'; ?>" style="width: <?php echo $ms_percent; ?>%;"></div>
                            </div>
                            <?php if ($ms_total > 0) { ?>
                                <table class="table table-sm mt-2 mb-0">
                                    <?php foreach ($ms_tasks as $t) { $render_task_row($t); } ?>
                                </table>
                            <?php } ?>
                        </div>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>
        <!-- End Milestones card -->

        <!-- Tickets card -->
        <?php if (mysqli_num_rows($sql_tickets) > 0) { ?>
            <div class="card mb-3">
                <div class="card-header py-2">

                    <h5 class="card-title mt-2 mb-2"><i class="fa fa-fw fa-life-ring me-2"></i>Project Tickets</h5>

                    <div class="card-tools">
                        <?php if (lookupUserPermission("module_support") >= 2) { ?>
                            <div class="dropdown ms-2" id="bulkActionButton" hidden>
                                <button class="btn btn-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                    <i class="fas fa-fw fa-layer-group me-2"></i>Bulk Action (<span id="selectedCount">0</span>)
                                </button>
                                <div class="dropdown-menu">
                                    <a class="dropdown-item ajax-modal" href="#"
                                            data-modal-url="modals/ticket/ticket_bulk_assign.php"
                                            data-bulk="true">
                                            <i class="fas fa-fw fa-user-check me-2"></i>Assign Agent
                                        </a>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item ajax-modal" href="#"
                                            data-modal-url="modals/ticket/ticket_bulk_edit_category.php"
                                            data-bulk="true">
                                            <i class="fas fa-fw fa-layer-group me-2"></i>Set Category
                                        </a>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item ajax-modal" href="#"
                                            data-modal-url="modals/ticket/ticket_bulk_edit_priority.php"
                                            data-bulk="true">
                                            <i class="fas fa-fw fa-thermometer-half me-2"></i>Set Priority
                                        </a>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item ajax-modal" href="#"
                                            data-modal-url="modals/ticket/ticket_bulk_reply.php"
                                            data-modal-size="lg"
                                            data-bulk="true">
                                            <i class="fas fa-fw fa-paper-plane me-2"></i>Update/Reply
                                        </a>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item ajax-modal" href="#"
                                            data-modal-url="modals/ticket/ticket_bulk_merge.php"
                                            data-bulk="true">
                                            <i class="fas fa-fw fa-clone me-2"></i>Merge
                                        </a>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item ajax-modal" href="#"
                                            data-modal-url="modals/ticket/ticket_bulk_resolve.php"
                                            data-modal-size="lg"
                                            data-bulk="true">
                                            <i class="fas fa-fw fa-check me-2"></i>Resolve
                                        </a>
                                </div>
                            </div>
                        <?php } ?>
                    </div>

                </div>

                <div class="card-body p-0">
                    <form id="bulkActions" action="post.php" method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?>">
                        <div class="table-responsive">
                            <table class="table table-border table-hover">
                                <thead class="thead-light">
                                <tr>
                                    <td class="bg-light checkbox-column">
                                        <div class="form-check">
                                            <input class="form-check-input" id="selectAllCheckbox" type="checkbox">
                                        </div>
                                    </td>
                                    <th>
                                        <a class="text-secondary" href="?<?php echo $url_query_strings_sort; ?>&sort=ticket_number&order=<?php echo sortLinkOrder('ticket_number'); ?>">
                                            Ticket <?php if ($sort == 'ticket_number') { echo $order_icon; } ?>
                                        </a>
                                    </th>
                                    <th>
                                        <a class="text-secondary" href="?<?php echo $url_query_strings_sort; ?>&sort=ticket_priority&order=<?php echo sortLinkOrder('ticket_priority'); ?>">
                                            Priority <?php if ($sort == 'ticket_priority') { echo $order_icon; } ?>
                                        </a>
                                    </th>
                                    <th>
                                        <a class="text-secondary" href="?<?php echo $url_query_strings_sort; ?>&sort=ticket_status&order=<?php echo sortLinkOrder('ticket_status'); ?>">
                                            Status <?php if ($sort == 'ticket_status') { echo $order_icon; } ?>
                                        </a>
                                    </th>
                                    <th>
                                        <a class="text-secondary" href="?<?php echo $url_query_strings_sort; ?>&sort=user_name&order=<?php echo sortLinkOrder('user_name'); ?>">
                                            Assigned <?php if ($sort == 'user_name') { echo $order_icon; } ?>
                                        </a>
                                    </th>
                                    <th>
                                        <a class="text-secondary" href="?<?php echo $url_query_strings_sort; ?>&sort=ticket_updated_at&order=<?php echo sortLinkOrder('ticket_updated_at'); ?>">
                                            Last Response <?php if ($sort == 'ticket_updated_at') { echo $order_icon; } ?>
                                        </a>
                                    </th>
                                    <th>
                                        <a class="text-secondary" href="?<?php echo $url_query_strings_sort; ?>&sort=client_name&order=<?php echo sortLinkOrder('client_name'); ?>">
                                            Department <?php if ($sort == 'client_name') { echo $order_icon; } ?>
                                        </a>
                                    </th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php

                                while ($row = mysqli_fetch_assoc($sql_tickets)) {
                                    $ticket_id = intval($row['ticket_id']);
                                    $ticket_prefix = nullable_htmlentities($row['ticket_prefix']);
                                    $ticket_number = nullable_htmlentities($row['ticket_number']);
                                    $ticket_subject = nullable_htmlentities($row['ticket_subject']);
                                    $ticket_priority = nullable_htmlentities($row['ticket_priority']);
                                    $ticket_status = intval($row['ticket_status']);
                                    $ticket_status_name = nullable_htmlentities($row['ticket_status_name']);
                                    $ticket_status_color = nullable_htmlentities($row['ticket_status_color']);
                                    $ticket_billable = intval($row['ticket_billable']);
                                    $ticket_created_at = nullable_htmlentities($row['ticket_created_at']);
                                    $ticket_created_at_time_ago = timeAgo($row['ticket_created_at']);
                                    $ticket_updated_at = nullable_htmlentities($row['ticket_updated_at']);
                                    $ticket_updated_at_time_ago = timeAgo($row['ticket_updated_at']);
                                    if (empty($ticket_updated_at)) {
                                        if (ticketStatusIsClosedName($mysqli, (int) $ticket_status)) {
                                            $ticket_updated_at_display = "<p>Never</p>";
                                        } else {
                                            $ticket_updated_at_display = "<p class='text-danger'>Never</p>";
                                        }
                                    } else {
                                        $ticket_updated_at_display = "$ticket_updated_at_time_ago<br><small class='text-secondary'>$ticket_updated_at</small>";
                                    }
                                    $ticket_closed_at = nullable_htmlentities($row['ticket_closed_at']);

                                    if ($ticket_priority == "High") {
                                        $ticket_priority_display = "<span class='p-2 badge text-bg-danger'>$ticket_priority</span>";
                                    } elseif ($ticket_priority == "Medium") {
                                        $ticket_priority_display = "<span class='p-2 badge text-bg-warning'>$ticket_priority</span>";
                                    } elseif ($ticket_priority == "Low") {
                                        $ticket_priority_display = "<span class='p-2 badge text-bg-info'>$ticket_priority</span>";
                                    } else{
                                        $ticket_priority_display = "-";
                                    }

                                    $ticket_assigned_to = intval($row['ticket_assigned_to']);
                                    if (empty($ticket_assigned_to)) {
                                        if (ticketStatusIsClosedName($mysqli, (int) $ticket_status)) {
                                            $ticket_assigned_to_display = "<p>Not Assigned</p>";
                                        } else {
                                            $ticket_assigned_to_display = "<p class='text-danger'>Not Assigned</p>";
                                        }
                                    } else {
                                        $ticket_assigned_to_display = nullable_htmlentities($row['user_name']);
                                    }

                                    $project_id = intval($row['ticket_project_id']);

                                    $client_id = intval($row['client_id']);
                                    $client_name = nullable_htmlentities($row['client_name']);

                                    // Get who last updated the ticket - to be shown in the last Response column
                                    $ticket_reply_type = "Client"; // Default to client for unreplied tickets
                                    $ticket_reply_by_display = ""; // Default none
                                    $sql_ticket_reply = mysqli_query($mysqli, "SELECT ticket_reply_type, contact_name, user_name FROM ticket_replies
                                    LEFT JOIN users ON ticket_reply_by = user_id
                                    LEFT JOIN contacts ON ticket_reply_by = contact_id
                                    WHERE ticket_reply_ticket_id = $ticket_id
                                    AND ticket_reply_archived_at IS NULL
                                    ORDER BY ticket_reply_id DESC LIMIT 1"
                                    );
                                    $row = mysqli_fetch_assoc($sql_ticket_reply);

                                    if ($row) {
                                        $ticket_reply_type = nullable_htmlentities($row['ticket_reply_type']);
                                        if ($ticket_reply_type == "Client") {
                                            $ticket_reply_by_display = nullable_htmlentities($row['contact_name']);
                                        } else {
                                            $ticket_reply_by_display = nullable_htmlentities($row['user_name']);
                                        }
                                    }

                                    ?>

                                    <tr>
                                        <td class="bg-light checkbox-column">
                                            <!-- Ticket Bulk Select (for open tickets) -->
                                            <?php if (empty($ticket_closed_at)) { ?>
                                            <div class="form-check">
                                                <input class="form-check-input bulk-select" type="checkbox" name="ticket_ids[]" value="<?php echo $ticket_id ?>">
                                            </div>
                                            <?php } ?>
                                        </td>
                                        <!-- Ticket Number / Subject -->
                                        <td>
                                            <a href="ticket.php?ticket_id=<?php echo $ticket_id; ?>" class="d-flex align-items-center">
                                                <span class="badge rounded-pill text-bg-secondary p-3 me-2 flex-shrink-0"><?php echo "$ticket_prefix$ticket_number"; ?></span>
                                                <span><?php echo $ticket_subject; ?></span>
                                            </a>
                                        </td>
                                        <!-- Ticket Priority -->
                                        <td><?php echo $ticket_priority_display; ?></a></td>

                                        <!-- Ticket Status -->
                                        <td>
                                            <span class='badge rounded-pill tk-pill p-2' style="--pill:<?php echo ticketPillColor($ticket_status_color); ?>"><?php echo $ticket_status_name; ?></span>
                                        </td>

                                        <!-- Ticket Assigned agent -->
                                        <td><?php echo $ticket_assigned_to_display; ?></td>

                                        <!-- Ticket Last Response -->
                                        <td>
                                            <div><?php echo $ticket_updated_at_display; ?></div>
                                            <div><?php echo $ticket_reply_by_display; ?></div>
                                        </td>
                                        <td><?php echo $client_name; ?></td>
                                    </tr>

                                <?php } ?>

                                </tbody>
                            </table>
                        </div>
                    </form>
                </div>
            </div>
        <?php } ?>
    </div>

    <div class="col-md-3">

        <!-- Tasks Card (tasks not attached to a milestone) -->
        <?php $unassigned_tasks = array_filter($project_tasks, function ($t) { return empty($t['task_milestone_id']); }); ?>
        <div class="card">
            <div class="card-header py-2">
                <h5 class="card-title mt-2 mb-2"><i class="fas fa-fw fa-tasks me-2"></i><?= $milestone_count > 0 ? 'Other Tasks' : 'Tasks' ?></h5>
                <div class="card-tools">
                    <?php if (empty($project_completed_at)) { ?>
                        <a class="btn btn-sm btn-secondary ajax-modal" href="#" data-modal-url="modals/project/task_add.php?project_id=<?= $project_id ?>" title="New Task"><i class="fas fa-fw fa-plus"></i></a>
                    <?php } ?>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (count($unassigned_tasks) > 0) { ?>
                    <table class="table table-sm mb-0">
                        <?php foreach ($unassigned_tasks as $t) { $render_task_row($t); } ?>
                    </table>
                <?php } else { ?>
                    <div class="text-center text-secondary py-3"><small>No tasks</small></div>
                <?php } ?>
            </div>
        </div>
        <!-- End Tasks Card -->

    </div> <!-- End col-3 -->

</div> <!-- End row -->

<?php

}

require_once "../includes/footer.php";

?>

<script src="../js/bulk_actions.js"></script>
<script src="../js/pretty_content.js"></script>
