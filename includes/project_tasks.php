<?php
/*
 * Project task helpers: priority, description, colour, labels and the basic task actions (DB 2.6.207).
 *
 *   tasks.task_priority      0 none, 1 low, 2 medium, 3 high, 4 urgent
 *   tasks.task_description   plain text; always escaped on output, line breaks kept with nl2br()
 *   tasks.task_color         optional card accent, #rrggbb
 *   task_labels              label_project_id NULL = every project, otherwise that project only
 *   task_label_links         (task_id, label_id); both sides cascade
 *
 * Every function here is safe on a database that has not run 2.6.207 yet (Update App before Update Database):
 * projectTaskPhase1Ready() is the single switch the pages and handlers test, the same way
 * includes/ticket_category_rules.php tests its columns.
 *
 *   projectTaskColumnsExist() / projectTaskLabelTablesExist() / projectTaskPhase1Ready()
 *   projectTaskPriorities() / projectTaskPriorityMeta()         - the five priority levels (name, icon, colour)
 *   projectTaskNormalizeColor()                                 - '#rrggbb' or null
 *   projectTaskLabelsForProject() / projectTaskLabelsByTask()   - read labels
 *   projectTaskCreateLabel() / projectTaskSetLabels()           - write labels (scope-checked)
 *   projectTaskContext()                                        - task row + owning project + client, for access checks
 *   projectTaskStatusSql()                                      - the SET fragment for a lane change (same rules as the Kanban drag)
 *   projectTaskDelete() / projectTaskDuplicate() / projectTaskMove()
 *
 * Phases 2 and 3 (DB 2.6.208 / 2.6.209: checklists, subtasks, comments, several assignees, attachments, reminders, repeating tasks)
 * live in includes/project_task_extras.php, loaded below; projectTaskPhase2Ready() / projectTaskPhase3Ready() are their switches.
 */
require_once __DIR__ . '/task_approval_guard.php';   // IT-RT17: approvalRotateKey(), approvalRecipientsPurge() (a handler that loads this file alone, like delete_project, needs them)

require_once __DIR__ . '/project_task_extras.php';

/** Lanes of the project Kanban, in order. task_status holds one of these names (or NULL/other = derived). */
function projectTaskLanes(bool $personal = false): array
{
    // a personal to-do (DB 2.6.257) has a Back Burner lane instead of Blocked
    return $personal ? ['To Do', 'In Progress', 'Back Burner', 'Done'] : ['To Do', 'In Progress', 'Blocked', 'Done'];
}

/** True when the task is a personal to-do owned by $user_id. */
function projectTaskIsOwnPersonal($mysqli, int $task_id, int $user_id): bool
{
    $r = @mysqli_query($mysqli, "SELECT 1 FROM tasks WHERE task_id = $task_id AND task_owner_user_id = $user_id AND $user_id > 0 LIMIT 1");

    return (bool) ($r && mysqli_fetch_row($r));
}

/** True when the task is someone's personal to-do (tasks.task_owner_user_id, DB 2.6.257). */
function projectTaskIsPersonal($mysqli, int $task_id): bool
{
    $r = @mysqli_query($mysqli, "SELECT task_owner_user_id FROM tasks WHERE task_id = $task_id LIMIT 1");

    return $r && intval((mysqli_fetch_row($r)[0] ?? 0)) > 0;
}

/** Have the DB 2.6.207 `tasks` columns been added yet? Cached once true. */
function projectTaskColumnsExist($mysqli): bool
{
    static $exists = null;
    if ($exists === null) {
        $res = @mysqli_query($mysqli, "SHOW COLUMNS FROM tasks LIKE 'task_priority'");
        $exists = (bool) ($res && mysqli_num_rows($res) > 0);
    }

    return $exists;
}

/** Have the DB 2.6.207 label tables been added yet? Cached once true. */
function projectTaskLabelTablesExist($mysqli): bool
{
    static $exists = null;
    if ($exists === null) {
        $res = @mysqli_query($mysqli, "SHOW TABLES LIKE 'task_label_links'");
        $res2 = @mysqli_query($mysqli, "SHOW TABLES LIKE 'task_labels'");
        $exists = (bool) ($res && mysqli_num_rows($res) > 0 && $res2 && mysqli_num_rows($res2) > 0);
    }

    return $exists;
}

/** True once DB 2.6.207 has run (columns and tables). When false every caller behaves exactly as before the upgrade. */
function projectTaskPhase1Ready($mysqli): bool
{
    return projectTaskColumnsExist($mysqli) && projectTaskLabelTablesExist($mysqli);
}

/** @return array<int, array{name:string, icon:string, color:string}> */
function projectTaskPriorities(): array
{
    return [
        0 => ['name' => 'None',   'icon' => 'fa-minus',               'color' => '#9aa5b1'],
        1 => ['name' => 'Low',    'icon' => 'fa-arrow-down',          'color' => '#2fb344'],
        2 => ['name' => 'Medium', 'icon' => 'fa-equals',              'color' => '#f59f00'],
        3 => ['name' => 'High',   'icon' => 'fa-arrow-up',            'color' => '#f76707'],
        4 => ['name' => 'Urgent', 'icon' => 'fa-exclamation-triangle', 'color' => '#d63939'],
    ];
}

function projectTaskPriorityMeta($priority): array
{
    $all = projectTaskPriorities();
    $p = intval($priority);

    return $all[$p] ?? $all[0];
}

/** Clamp a posted priority to 0-4. */
function projectTaskNormalizePriority($value): int
{
    return max(0, min(4, intval($value)));
}

/** '#rrggbb' (lower-cased) or null for anything else, including an empty value. */
function projectTaskNormalizeColor($value): ?string
{
    $v = trim((string) $value);
    if (preg_match('/^#[0-9a-fA-F]{6}$/', $v)) {
        return strtolower($v);
    }

    return null;
}

/**
 * Labels a task in this project may carry: global ones plus the project's own.
 * @return array<int, array{label_id:int, label_name:string, label_color:string, label_project_id:?int}>
 */
function projectTaskLabelsForProject($mysqli, int $project_id): array
{
    if (!projectTaskLabelTablesExist($mysqli)) {
        return [];
    }
    $out = [];
    $res = mysqli_query($mysqli, "SELECT label_id, label_name, label_color, label_project_id FROM task_labels WHERE label_project_id IS NULL OR label_project_id = $project_id ORDER BY label_name ASC, label_id ASC");
    while ($r = mysqli_fetch_assoc($res)) {
        $out[intval($r['label_id'])] = [
            'label_id' => intval($r['label_id']),
            'label_name' => (string) $r['label_name'],
            'label_color' => (string) $r['label_color'],
            'label_project_id' => $r['label_project_id'] === null ? null : intval($r['label_project_id']),
        ];
    }

    return $out;
}

/**
 * Labels of many tasks in one query.
 * @param int[] $task_ids
 * @return array<int, array<int, array{label_id:int, label_name:string, label_color:string}>>  task_id => labels
 */
function projectTaskLabelsByTask($mysqli, array $task_ids): array
{
    $task_ids = array_values(array_unique(array_filter(array_map('intval', $task_ids))));
    if (!$task_ids || !projectTaskLabelTablesExist($mysqli)) {
        return [];
    }
    $list = implode(',', $task_ids);
    $out = [];
    $res = mysqli_query($mysqli, "SELECT l.task_id, t.label_id, t.label_name, t.label_color, t.label_project_id FROM task_label_links l JOIN task_labels t ON t.label_id = l.label_id WHERE l.task_id IN ($list) ORDER BY t.label_name ASC");
    while ($r = mysqli_fetch_assoc($res)) {
        $out[intval($r['task_id'])][] = [
            'label_id' => intval($r['label_id']),
            'label_name' => (string) $r['label_name'],
            'label_color' => (string) $r['label_color'],
            'label_project_id' => $r['label_project_id'] === null ? null : intval($r['label_project_id']),   // IT-RT9: null = a global label
        ];
    }

    return $out;
}

/** Chip HTML for a label (escaped; text colour chosen for contrast). */
function projectTaskLabelChip(array $label): string
{
    $color = projectTaskNormalizeColor($label['label_color'] ?? '') ?? '#206bc4';
    $text = tagTextClass($color) === 'text-dark' ? '#1f2937' : '#ffffff';

    return '<span class="badge task-label-chip" style="background:' . $color . ';color:' . $text . ';" data-label-id="' . intval($label['label_id']) . '">'
        . nullable_htmlentities($label['label_name']) . '</span>';
}

/**
 * Find or create a label by name in a scope ($project_id = null for a global label). Same name (any case) in the same scope is reused.
 * Returns the label id, or 0 when the name is empty or the tables do not exist yet.
 * $name must already be sanitizeInput()'d (SQL-safe) and cut to 100 characters BEFORE sanitising; $color is normalised here.
 */
function projectTaskCreateLabel($mysqli, string $name, ?string $color, ?int $project_id): int
{
    if ($name === '' || !projectTaskLabelTablesExist($mysqli)) {
        return 0;
    }
    $scope_sql = $project_id ? "label_project_id = " . intval($project_id) : "label_project_id IS NULL";
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT label_id FROM task_labels WHERE label_name = '$name' AND $scope_sql LIMIT 1"));
    if ($row) {
        return intval($row['label_id']);
    }
    $color = projectTaskNormalizeColor($color) ?? '#206bc4';
    $project_sql = $project_id ? intval($project_id) : 'NULL';
    mysqli_query($mysqli, "INSERT INTO task_labels SET label_name = '$name', label_color = '$color', label_project_id = $project_sql");

    return intval(mysqli_insert_id($mysqli));
}

/**
 * Replace a task's labels with $label_ids, keeping only labels that are global or belong to $project_id (the label-scoping rule:
 * a label from another project can never be attached, whatever is posted). Returns the ids actually linked.
 * @param int[] $label_ids
 * @return int[]
 */
function projectTaskSetLabels($mysqli, int $task_id, int $project_id, array $label_ids): array
{
    if (!projectTaskLabelTablesExist($mysqli)) {
        return [];
    }
    $label_ids = array_values(array_unique(array_filter(array_map('intval', $label_ids))));
    $keep = [];
    if ($label_ids) {
        $list = implode(',', $label_ids);
        $res = mysqli_query($mysqli, "SELECT label_id FROM task_labels WHERE label_id IN ($list) AND (label_project_id IS NULL OR label_project_id = $project_id)");
        while ($r = mysqli_fetch_assoc($res)) {
            $keep[] = intval($r['label_id']);
        }
    }
    mysqli_query($mysqli, "DELETE FROM task_label_links WHERE task_id = $task_id");
    foreach ($keep as $lid) {
        mysqli_query($mysqli, "INSERT IGNORE INTO task_label_links SET task_id = $task_id, label_id = $lid");
    }

    return $keep;
}

/**
 * The task row plus where it lives, for access checks and logging. A task belongs to a project directly (task_project_id) or through a
 * project ticket (tickets.ticket_project_id); client_id comes from the project, else from the ticket (same rule the edit handlers use).
 * Returns null when the task does not exist.
 *
 * IT-RT3-TASK-ACCESS: also carries
 *  - access_client_ids: every department that governs the task, never 0: the department of its own project (task_project_id) and of its
 *    ticket. A global ticket (client 0) that merely sits in a department project stays global: tech who can open the ticket can use its
 *    checklist (the same rule complete_all_tasks, add_task and the approval handlers always applied), so project_id/client_id (display,
 *    logging, milestones) may name a department that is NOT in this list;
 *  - orphan: the task names a ticket or a project that no longer exists. An orphan is nobody's department, so only an administrator may
 *    reach it (it used to read as a global task that every department could edit and approve).
 * @return array{row:array, project_id:int, client_id:int, access_client_ids:int[], orphan:bool}|null
 */
function projectTaskContext($mysqli, int $task_id): ?array
{
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT tasks.*, tickets.ticket_id AS ticket_row_id, tickets.ticket_client_id, tickets.ticket_project_id FROM tasks LEFT JOIN tickets ON tickets.ticket_id = tasks.task_ticket_id WHERE tasks.task_id = $task_id LIMIT 1"));
    if (!$row) {
        return null;
    }
    $orphan = false;
    $access = [];
    $ticket_client = intval($row['ticket_client_id'] ?? 0);
    if (intval($row['task_ticket_id'] ?? 0) > 0) {
        if ($row['ticket_row_id'] === null) {
            $orphan = true;
        } elseif ($ticket_client > 0) {
            $access[] = $ticket_client;
        }
    }
    $project_id = intval($row['task_project_id']);
    if ($project_id) {
        $prow = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT project_client_id FROM projects WHERE project_id = $project_id LIMIT 1"));
        if (!$prow) {
            $orphan = true;
            $client_id = 0;
        } else {
            $client_id = intval($prow['project_client_id']);
            if ($client_id > 0) {
                $access[] = $client_id;
            }
        }
    } else {
        $project_id = intval($row['ticket_project_id'] ?? 0);
        $client_id = $ticket_client;
        if (!$client_id && $project_id) {
            $client_id = intval(getFieldById('projects', $project_id, 'project_client_id'));
        }
    }

    // DB 2.6.257: a personal to-do belongs to one person (task_owner_user_id); nobody else may open it, an administrator included
    return ['row' => $row, 'project_id' => $project_id, 'client_id' => $client_id, 'access_client_ids' => array_values(array_unique($access)), 'orphan' => $orphan,
        'personal_owner' => intval($row['task_owner_user_id'] ?? 0)];
}

/** True when this task context is someone's personal to-do and $user_id is not that person. Such a task looks like a missing one to everyone else. */
function projectTaskPersonalBlocked(array $ctx, int $user_id): bool
{
    $owner = intval($ctx['personal_owner'] ?? 0);

    return $owner > 0 && $owner !== $user_id;
}

/** Non-redirecting department check for a task context (AJAX, downloads, API): every governing department, and no orphan for a non-admin. */
function projectTaskAccessOk($mysqli, int $user_id, bool $is_admin, array $ctx): bool
{
    if (projectTaskPersonalBlocked($ctx, $user_id)) {
        return false;
    }
    if ($is_admin) {
        return true;
    }
    if (!empty($ctx['orphan'])) {
        return false;
    }
    foreach ((array) ($ctx['access_client_ids'] ?? []) as $cid) {
        if (!projectTaskClientAccessOk($mysqli, $user_id, false, intval($cid))) {
            return false;
        }
    }

    return true;
}

/** The project id to show (milestones, fields) for a task: 0 when the project's own department is one the caller cannot open. */
function projectTaskVisibleProjectId($mysqli, int $user_id, bool $is_admin, int $project_id): int
{
    if ($project_id <= 0) {
        return 0;
    }

    return projectTaskClientAccessOk($mysqli, $user_id, $is_admin, intval(getFieldById('projects', $project_id, 'project_client_id'))) ? $project_id : 0;
}

/**
 * IT-RT4-TASK-PROJECT-WRITE: true when the task sits in a project whose department the caller cannot open. That happens for a global
 * ticket (client 0) linked into a department project: the checklist stays usable (access_client_ids is empty) but the project's
 * milestones, labels and task list are that department's, so no project-scoped write (milestone, labels, copy, move) may go there.
 */
function projectTaskProjectHidden($mysqli, int $user_id, bool $is_admin, array $ctx): bool
{
    $pid = intval($ctx['project_id'] ?? 0);

    return $pid > 0 && projectTaskVisibleProjectId($mysqli, $user_id, $is_admin, $pid) === 0;
}

/** True when $milestone_id is a milestone of $project_id. */
function projectTaskMilestoneInProject($mysqli, int $milestone_id, int $project_id): bool
{
    return $milestone_id > 0 && $project_id > 0 && (bool) mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM project_milestones WHERE milestone_id = $milestone_id AND milestone_project_id = $project_id LIMIT 1"));
}

/**
 * IT-RT2: department gate for ANY task handler. A task belongs to a department through its ticket, its project, or both;
 * check every one that resolves (a project-only task has no ticket, so reading only the ticket treats it as global).
 * Returns projectTaskContext() or null when the task does not exist (or is an orphan and the caller is not an administrator).
 * A caller without access is bounced by enforceClientAccess().
 */
function taskEnforceAccess($mysqli, int $task_id): ?array
{
    global $session_is_admin;
    $ctx = projectTaskContext($mysqli, $task_id);
    if (!$ctx) {
        return null;
    }
    if (projectTaskPersonalBlocked($ctx, intval($GLOBALS['session_user_id'] ?? 0))) {
        return null;
    }
    if (!empty($ctx['orphan']) && empty($session_is_admin)) {
        return null;
    }
    foreach ($ctx['access_client_ids'] as $cid) {
        enforceClientAccess($cid);
    }

    return $ctx;
}

/**
 * SET fragment (no leading comma) that moves a task into a lane with the same rules as the Kanban drag in agent/ajax.php:
 * Done completes it (keeping an earlier completion time/author), any other lane clears completion. Returns '' for an unknown lane.
 */
/** IR20 / IT-DS-99: true when this task has a pending or declined approval, so no path may complete it. */
function projectTaskDoneBlocked($mysqli, int $task_id): bool
{
    require_once __DIR__ . '/task_approval_guard.php';

    return taskApprovalBlocks($mysqli, $task_id);
}

function projectTaskStatusSql($mysqli, string $status, int $user_id, bool $personal = false): string
{
    if (!in_array($status, projectTaskLanes($personal), true)) {
        return '';
    }
    $status_esc = mysqli_real_escape_string($mysqli, $status);
    if ($status === 'Done') {
        return "task_status = '$status_esc', task_progress = 100, task_completed_at = COALESCE(task_completed_at, NOW()), task_completed_by = COALESCE(task_completed_by, $user_id)";
    }

    return "task_status = '$status_esc', task_progress = IF(task_progress >= 100, 0, task_progress), task_completed_at = NULL, task_completed_by = NULL";
}

/**
 * Delete a task and everything hanging off it: label links, checklist, comments, assignees and attachments (rows and files), schedule
 * dependencies in both directions. Its subtasks are NOT deleted: they stop being subtasks and stay in the project as ordinary tasks.
 * Returns true if a row went.
 */
function projectTaskDelete($mysqli, int $task_id): bool
{
    // The child tables also cascade by foreign key; deleting them here keeps it correct on any engine/setup that skipped the keys,
    // and the attachment files have to be removed by hand either way.
    if (projectTaskIsPersonal($mysqli, $task_id)) {
        // a personal to-do takes its subtasks with it (they have no project to stay in)
        $kids = @mysqli_query($mysqli, "SELECT task_id FROM tasks WHERE task_parent_id = $task_id AND task_owner_user_id IS NOT NULL");
        while ($kids && ($k = mysqli_fetch_row($kids))) {
            projectTaskDelete($mysqli, intval($k[0]));
        }
    }
    projectTaskReleaseSubtasks($mysqli, $task_id);
    projectTaskAttachmentsPurge($mysqli, $task_id);
    foreach (['task_label_links' => 'task_id', 'task_checklist_items' => 'item_task_id', 'task_comments' => 'comment_task_id', 'task_assignees' => 'task_id'] as $table => $col) {
        if (projectTaskTableExists($mysqli, $table)) {
            mysqli_query($mysqli, "DELETE FROM `$table` WHERE `$col` = $task_id");
        }
    }
    $dep = @mysqli_query($mysqli, "SHOW TABLES LIKE 'project_task_dependencies'");
    if ($dep && mysqli_num_rows($dep) > 0) {
        mysqli_query($mysqli, "DELETE FROM project_task_dependencies WHERE task_id = $task_id OR predecessor_id = $task_id");
    }
    mysqli_query($mysqli, "DELETE FROM task_approvals WHERE approval_task_id = $task_id");   // IT-RT4: no approval outlives its task
    approvalRecipientsPurge($mysqli);   // IT-RT17: nor do its recipient rows (contact e-mails, link keys)
    mysqli_query($mysqli, "DELETE FROM tasks WHERE task_id = $task_id");

    return mysqli_affected_rows($mysqli) > 0;
}

/**
 * IT-RT3-TICKET-TASKS: remove a deleted ticket's checklist tasks with their approvals, attachments and children. Without it the tasks
 * outlived the ticket and read as department-less (global) rows that any department could edit and approve.
 */
function ticketTasksPurge($mysqli, int $ticket_id): int
{
    if ($ticket_id <= 0) {
        return 0;
    }
    $n = 0;
    $res = mysqli_query($mysqli, "SELECT task_id FROM tasks WHERE task_ticket_id = $ticket_id");
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $tid = intval($r['task_id']);
        if (projectTaskDelete($mysqli, $tid)) {
            $n++;
        }
    }

    return $n;
}

/**
 * Copy a task row into a new task of the same project. Options ($o):
 *   suffix         text appended to the name (default ' (copy)')
 *   due / start / reminder   override those dates (a 'Y-m-d' / 'Y-m-d H:i:s' string, or null to clear); absent = copy the source's
 *                            (a copied reminder that is already in the past is dropped, it would fire at once)
 *   keep_parent    a subtask is copied as a sibling under the same parent (default false)
 *   parent_id      make the copy a subtask of this task
 *   copy_children  also copy the subtasks, as subtasks of the copy (default false)
 * Never copied: completion state, progress, ticket links, schedule dependencies, comments, attachments. Copied: description, priority,
 * colour, labels, milestone, assignees, estimate, repeat settings, and the checklist (every item unticked).
 * Returns the new task id (0 on failure).
 */
function projectTaskCopy($mysqli, array $ctx, array $o = []): int
{
    $src = $ctx['row'];
    $src_id = intval($src['task_id']);
    $project_id = intval($ctx['project_id']);
    $suffix = array_key_exists('suffix', $o) ? (string) $o['suffix'] : ' (copy)';
    $name = mb_substr((string) $src['task_name'], 0, 255 - mb_strlen($suffix)) . $suffix;
    $name_esc = mysqli_real_escape_string($mysqli, $name);
    $date_sql = function ($v) use ($mysqli) {
        return $v ? "'" . mysqli_real_escape_string($mysqli, (string) $v) . "'" : 'NULL';
    };
    $milestone = $src['task_milestone_id'] !== null ? intval($src['task_milestone_id']) : 'NULL';
    $assigned = $src['task_assigned_to'] !== null ? intval($src['task_assigned_to']) : 'NULL';
    $start = $date_sql(array_key_exists('start', $o) ? $o['start'] : $src['task_start']);
    $due = $date_sql(array_key_exists('due', $o) ? $o['due'] : $src['task_due']);
    $estimate = intval($src['task_completion_estimate']);
    $order = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(task_order), 0) + 1 FROM tasks WHERE task_project_id = $project_id"))[0] ?? 1);

    $extra = '';
    if (projectTaskColumnsExist($mysqli)) {
        $color = projectTaskNormalizeColor($src['task_color'] ?? '');
        $extra .= ", task_priority = " . projectTaskNormalizePriority($src['task_priority'] ?? 0)
            . ", task_description = " . (($src['task_description'] ?? '') !== '' && $src['task_description'] !== null ? "'" . mysqli_real_escape_string($mysqli, $src['task_description']) . "'" : 'NULL')
            . ", task_color = " . ($color ? "'$color'" : 'NULL');
    }
    $parent_id = null;
    if (!empty($o['parent_id'])) {
        $parent_id = intval($o['parent_id']);
    } elseif (!empty($o['keep_parent']) && !empty($src['task_parent_id'])) {
        $parent_id = intval($src['task_parent_id']);
    }
    if (projectTaskHasColumn($mysqli, 'task_parent_id') && $parent_id) {
        $extra .= ", task_parent_id = $parent_id";
    }
    if (projectTaskPhase3Ready($mysqli)) {
        $reminder = array_key_exists('reminder', $o) ? $o['reminder'] : $src['task_reminder_at'];
        if ($reminder && strtotime((string) $reminder) <= time()) {
            $reminder = null;
        }
        $extra .= ', task_reminder_at = ' . $date_sql($reminder)
            . ', task_repeat_interval = ' . intval($src['task_repeat_interval'])
            . ", task_repeat_unit = '" . mysqli_real_escape_string($mysqli, (string) $src['task_repeat_unit']) . "'";
    }

    mysqli_query($mysqli, "INSERT INTO tasks SET task_name = '$name_esc', task_status = 'To Do', task_order = $order, task_project_id = $project_id, task_milestone_id = $milestone, task_assigned_to = $assigned, task_start = $start, task_due = $due, task_completion_estimate = $estimate$extra");
    $new_id = intval(mysqli_insert_id($mysqli));
    if (!$new_id) {
        return 0;
    }
    if (projectTaskLabelTablesExist($mysqli)) {
        mysqli_query($mysqli, "INSERT IGNORE INTO task_label_links (task_id, label_id) SELECT $new_id, label_id FROM task_label_links WHERE task_id = $src_id");
    }
    if (projectTaskPhase3Ready($mysqli)) {
        mysqli_query($mysqli, "INSERT IGNORE INTO task_assignees (task_id, user_id) SELECT $new_id, user_id FROM task_assignees WHERE task_id = $src_id");
        if ($src['task_assigned_to'] !== null) {
            mysqli_query($mysqli, "INSERT IGNORE INTO task_assignees (task_id, user_id) VALUES ($new_id, " . intval($src['task_assigned_to']) . ')');
        }
    }
    if (projectTaskPhase2Ready($mysqli)) {
        mysqli_query($mysqli, "INSERT INTO task_checklist_items (item_task_id, item_text, item_order) SELECT $new_id, item_text, item_order FROM task_checklist_items WHERE item_task_id = $src_id ORDER BY item_order, item_id");
        if (!empty($o['copy_children'])) {
            foreach (projectTaskSubtasks($mysqli, $src_id) as $child) {
                $child_ctx = projectTaskContext($mysqli, $child['task_id']);
                if ($child_ctx) {
                    projectTaskCopy($mysqli, $child_ctx, ['suffix' => '', 'parent_id' => $new_id, 'copy_children' => false]);
                }
            }
        }
    }

    return $new_id;
}

/**
 * Duplicate a task as a new, not-started project task in the same project ("(copy)" appended): description, priority, colour, labels,
 * milestone, assignees, dates, estimate, repeat settings, the checklist (unticked) and its subtasks; never the completion state,
 * progress, comments, attachments, ticket links or schedule dependencies. Returns the new task id (0 on failure).
 */
function projectTaskDuplicate($mysqli, array $ctx): int
{
    return projectTaskCopy($mysqli, $ctx, ['keep_parent' => true, 'copy_children' => true]);
}

/**
 * IT-RT14: the client approval links of project-only tasks stop working when the tasks change department (edit_project) or project (move_project_task): the links are
 * unauthenticated and key-only, so the OLD department's contact could still approve the new department's task. Every client-scope approval of $task_ids gets a new random
 * key (answered ones too); nothing is re-sent. A PENDING one is then withdrawn by a level-3 user (deleting an approval is a level-3 action; nobody can answer it any more and
 * the project page has no list to clear it), and kept (re-keyed) for a level-3 user otherwise. Used by both paths so they never drift apart.
 * @param list<int> $task_ids
 * @return array{rekeyed:int, pending:int, withdrawn_ids:list<int>, kept:int}
 */
function projectTaskRekeyApprovals($mysqli, array $task_ids, bool $can_withdraw): array
{
    $out = ['rekeyed' => 0, 'pending' => 0, 'withdrawn_ids' => [], 'kept' => 0];
    $task_ids = array_values(array_filter(array_map('intval', $task_ids)));
    if (!$task_ids) {
        return $out;
    }
    $res = mysqli_query($mysqli, "SELECT approval_id, approval_status FROM task_approvals WHERE approval_scope = 'client' AND approval_task_id IN (" . implode(',', $task_ids) . ")");
    $rows = [];
    while ($res && ($r = mysqli_fetch_row($res))) {
        $rows[] = [intval($r[0]), (string) $r[1]];
    }
    foreach ($rows as [$id, $status]) {
        approvalRotateKey($mysqli, $id);   // IT-RT16: also retires the per-recipient e-mailed links
        $out['rekeyed']++;
        if ($status !== 'pending') {
            continue;
        }
        $out['pending']++;
        if ($can_withdraw) {
            mysqli_query($mysqli, "DELETE FROM task_approvals WHERE approval_id = $id AND approval_status = 'pending'");
            approvalRecipientsPurge($mysqli);   // IT-RT17
            $out['withdrawn_ids'][] = $id;
        } else {
            $out['kept']++;
        }
    }

    return $out;
}

/**
 * Move a project task to another project (and optionally a milestone of that project). A ticket-linked checklist item is not movable
 * (it belongs to its ticket). Labels that are scoped to the old project are dropped (global ones stay); schedule dependencies are
 * dropped because their other end stays behind. Returns '' on success or an error message.
 */
function projectTaskMove($mysqli, array $ctx, int $target_project_id, int $target_milestone_id, ?array &$rekey = null): string
{
    $task_id = intval($ctx['row']['task_id']);
    if (intval($ctx['row']['task_ticket_id'])) {
        return 'A task that belongs to a ticket cannot be moved to another project.';
    }
    if (!empty($ctx['row']['task_parent_id'])) {
        return 'A subtask moves with its parent task. Detach it from the parent first.';
    }
    $project = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT project_id FROM projects WHERE project_id = $target_project_id AND project_completed_at IS NULL LIMIT 1"));
    if (!$project) {
        return 'That project does not exist or is already completed.';
    }
    $milestone_sql = 'NULL';
    if ($target_milestone_id) {
        $m = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT milestone_id FROM project_milestones WHERE milestone_id = $target_milestone_id AND milestone_project_id = $target_project_id LIMIT 1"));
        if (!$m) {
            return 'That milestone does not belong to the chosen project.';
        }
        $milestone_sql = $target_milestone_id;
    }
    $order = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(task_order), 0) + 1 FROM tasks WHERE task_project_id = $target_project_id"))[0] ?? 1);
    // The task and its subtasks (a subtask must stay in its parent's project) move together
    $moving = [$task_id];
    if (projectTaskHasColumn($mysqli, 'task_parent_id')) {
        foreach (projectTaskSubtasks($mysqli, $task_id) as $child) {
            $moving[] = $child['task_id'];
        }
    }
    $moving_list = implode(',', $moving);
    // IT-RT15: THE sign-off rule (approvalGateLockedFor): below level 3 a task with a pending client approval does not change department (a move to a project of another department)
    if ($target_project_id !== intval($ctx['project_id']) && function_exists('approvalGateLockedFor')
        && intval(getFieldById('projects', intval($ctx['project_id']), 'project_client_id')) !== intval(getFieldById('projects', $target_project_id, 'project_client_id'))
        && approvalGateLockedFor($mysqli, ['tasks' => $moving])) {
        global $session_name;
        logAction('Task', 'Modify', ($session_name ?? '') . " tried to move task #$task_id to a project of another department while a client sign-off approval is pending, without the level-3 permission (refused)", intval($ctx['client_id'] ?? 0), $task_id);

        return 'A client sign-off approval is pending on this task: only a level-3 user can move it to another department.';
    }
    if ($target_project_id !== intval($ctx['project_id'])) {
        if (projectTaskLabelTablesExist($mysqli)) {
            mysqli_query($mysqli, "DELETE l FROM task_label_links l JOIN task_labels t ON t.label_id = l.label_id WHERE l.task_id IN ($moving_list) AND t.label_project_id IS NOT NULL AND t.label_project_id <> $target_project_id");
        }
        $dep = @mysqli_query($mysqli, "SHOW TABLES LIKE 'project_task_dependencies'");
        if ($dep && mysqli_num_rows($dep) > 0) {
            mysqli_query($mysqli, "DELETE FROM project_task_dependencies WHERE task_id IN ($moving_list) OR predecessor_id IN ($moving_list)");
        }
    }
    mysqli_query($mysqli, "UPDATE tasks SET task_project_id = $target_project_id, task_milestone_id = $milestone_sql, task_order = $order WHERE task_id = $task_id");
    if (count($moving) > 1) {
        mysqli_query($mysqli, "UPDATE tasks SET task_project_id = $target_project_id, task_milestone_id = $milestone_sql WHERE task_parent_id = $task_id");
    }
    // IT-RT14: a task that moves to a project of ANOTHER department changes department with it: the client approval links e-mailed for it must stop working (see
    // projectTaskRekeyApprovals). A move inside one department keeps its links: the same contacts still answer them.
    if ($target_project_id !== intval($ctx['project_id'])
        && intval(getFieldById('projects', intval($ctx['project_id']), 'project_client_id')) !== intval(getFieldById('projects', $target_project_id, 'project_client_id'))) {
        $rekey = projectTaskRekeyApprovals($mysqli, $moving, function_exists('lookupUserPermission') && lookupUserPermission('module_support') >= 3);
    }

    return '';
}

/**
 * Apply the DB 2.6.207 fields from the current POST to a task that was just inserted or updated by the caller: priority, description,
 * colour, lane (status, only when posted), and labels (chosen ids plus new names, created in the project or, with
 * label_global = 1 and $can_global, in every project). A no-op before the upgrade. Posted label ids that are not global or from this
 * project are ignored. Returns a short summary for the audit log ('' when nothing applies).
 */
function projectTaskApplyPostedExtras($mysqli, int $task_id, int $project_id, int $user_id, bool $can_global, int $old_primary = 0): string
{
    if (!projectTaskColumnsExist($mysqli)) {
        return '';
    }
    $sets = [];
    if (isset($_POST['priority'])) {
        $sets[] = 'task_priority = ' . projectTaskNormalizePriority($_POST['priority']);
    }
    if (isset($_POST['description'])) {
        // sanitizeInput() strips tags and trims; newlines are kept and the text is escaped again on output.
        $description = sanitizeInput(mb_substr((string) $_POST['description'], 0, 20000));
        $sets[] = $description === '' ? 'task_description = NULL' : "task_description = '$description'";
    }
    if (isset($_POST['color']) || isset($_POST['color_clear'])) {
        $color = empty($_POST['color_clear']) ? projectTaskNormalizeColor($_POST['color'] ?? '') : null;
        $sets[] = $color ? "task_color = '$color'" : 'task_color = NULL';
    }
    if ($sets) {
        mysqli_query($mysqli, 'UPDATE tasks SET ' . implode(', ', $sets) . " WHERE task_id = $task_id");
    }
    // Only a lane the person actually changed is applied (an untouched lane must not undo a progress they typed)
    $became_done = false;
    if (!empty($_POST['status']) && (string) $_POST['status'] !== (string) ($_POST['status_orig'] ?? '')
        && !((string) $_POST['status'] === 'Done' && projectTaskDoneBlocked($mysqli, $task_id))) {   // IR20: a task waiting for approval is not completed from the form
        $status_sql = projectTaskStatusSql($mysqli, (string) $_POST['status'], $user_id, projectTaskIsPersonal($mysqli, $task_id));
        if ($status_sql !== '') {
            mysqli_query($mysqli, "UPDATE tasks SET $status_sql WHERE task_id = $task_id");
            $became_done = (string) $_POST['status'] === 'Done';
        }
    }

    // DB 2.6.209: assignees, reminder, repeat (each only when the form says it carried that field)
    if (projectTaskPhase3Ready($mysqli)) {
        if (isset($_POST['assigned_to']) || !empty($_POST['assignees_present'])) {
            $primary = intval($_POST['assigned_to'] ?? 0);
            $others = !empty($_POST['assignees_present']) ? (is_array($_POST['assignee_ids'] ?? null) ? $_POST['assignee_ids'] : []) : null;
            projectTaskSyncAssignees($mysqli, $task_id, $primary, $old_primary, $others);
        }
        if (!empty($_POST['reminder_present'])) {
            $due = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT task_due FROM tasks WHERE task_id = $task_id"))[0] ?? '');
            $reminder = projectTaskReminderFromDue($due !== '' ? $due : null, (string) ($_POST['reminder_from_due'] ?? ''));
            if ($reminder === null) {
                $reminder = projectTaskNormalizeReminder($_POST['reminder_at'] ?? '');
            }
            if ($reminder !== false) {
                // The delivered flag is cleared only when the time really changes (the assignment is evaluated before task_reminder_at)
                $r = $reminder === null ? 'NULL' : "'" . mysqli_real_escape_string($mysqli, $reminder) . "'";
                mysqli_query($mysqli, "UPDATE tasks SET task_reminder_sent_at = IF(task_reminder_at <=> $r, task_reminder_sent_at, NULL), task_reminder_at = $r WHERE task_id = $task_id");
            }
        }
        if (!empty($_POST['repeat_present'])) {
            [$n, $u] = projectTaskNormalizeRepeat($_POST['repeat_interval'] ?? 0, $_POST['repeat_unit'] ?? 'day');
            $u_esc = mysqli_real_escape_string($mysqli, $u);
            mysqli_query($mysqli, "UPDATE tasks SET task_repeat_interval = $n, task_repeat_unit = '$u_esc' WHERE task_id = $task_id");
        }
        if ($became_done) {
            projectTaskCompleted($mysqli, $task_id, $user_id);
        }
    }

    $summary = '';
    if (projectTaskLabelTablesExist($mysqli) && (isset($_POST['label_ids']) || !empty($_POST['new_labels']) || isset($_POST['labels_present']))) {
        $ids = is_array($_POST['label_ids'] ?? null) ? $_POST['label_ids'] : [];
        $color = projectTaskNormalizeColor($_POST['new_label_color'] ?? '');
        $global = $can_global && !empty($_POST['label_global']);
        foreach (explode(',', (string) ($_POST['new_labels'] ?? '')) as $raw) {
            $name = sanitizeInput(mb_substr($raw, 0, 100));
            if ($name !== '') {
                $lid = projectTaskCreateLabel($mysqli, $name, $color, $global ? null : $project_id);
                if ($lid) {
                    $ids[] = $lid;
                }
            }
        }
        $linked = projectTaskSetLabels($mysqli, $task_id, $project_id, $ids);
        $summary = count($linked) . ' label(s)';
    }

    return $summary;
}

/**
 * The additive API fields for a task row (DB 2.6.207): priority (0-4), priority_name, description, color, labels. Before the upgrade they
 * are the neutral defaults (0 / 'None' / null / null / []), so a client can always read them.
 * @param array<int, array> $labels_by_task projectTaskLabelsByTask() result for the rows being serialised
 */
function projectTaskApiExtras(array $row, array $labels_by_task): array
{
    $priority = projectTaskNormalizePriority($row['task_priority'] ?? 0);
    $description = $row['task_description'] ?? null;
    $labels = [];
    foreach ($labels_by_task[intval($row['task_id'])] ?? [] as $l) {
        $labels[] = ['id' => $l['label_id'], 'name' => $l['label_name'], 'color' => $l['label_color']];
    }

    return [
        'priority' => $priority,
        'priority_name' => projectTaskPriorityMeta($priority)['name'],
        'description' => ($description === null || $description === '') ? null : (string) $description,
        'color' => projectTaskNormalizeColor($row['task_color'] ?? ''),
        'labels' => $labels,
    ];
}

/**
 * IT-RT10: SQL condition (starts with " AND") for "this contact can sign in to the client portal right now": the portal is switched on and the contact's linked login
 * is an active, unarchived department login of a department that is not archived (the same gate as client/includes/check_login.php, which also refuses an archived department). IT-RT11: the department check; the column must belong to the `contacts` table of the query.
 */
function taskPortalLoginSql(string $userIdColumn): string
{
    return " AND (SELECT config_client_portal_enable FROM settings WHERE company_id = 1 LIMIT 1) = 1 AND EXISTS (SELECT 1 FROM users pu WHERE pu.user_id = $userIdColumn AND pu.user_type = 2 AND pu.user_status = 1 AND pu.user_archived_at IS NULL) AND EXISTS (SELECT 1 FROM clients pc WHERE pc.client_id = contacts.contact_client_id AND pc.client_archived_at IS NULL)";
}

/**
 * IT-RT9: the recipients of a department (client-scope) technical / billing approval: the department's FLAGGED contacts (not archived, valid e-mail); only when
 * none of them can be reached, its primary contacts as the fallback. (IT-RT8 sent to flagged AND primary contacts, which widened who could act on the link.)
 * @return list<array{contact_id:int,contact_name:string,contact_email:string}> raw database values (escape on output)
 */
function taskClientApprovalRecipients($mysqli, string $type, int $contactsClientId, bool $portalOnly = false, int $ticketContactId = 0): array
{
    if (($type !== 'technical' && $type !== 'billing') || $contactsClientId < 1) {
        return [];
    }
    $flag = $type === 'technical' ? 'contact_technical' : 'contact_billing';
    foreach (["$flag = 1", 'contact_primary = 1'] as $cond) {
        $out = [];
        // $portalOnly (no outgoing mail configured): only a contact who can really sign in to the portal and open the ticket can ever see the approval, and no e-mail address
        // is needed. IT-RT10: that is an ACTIVE, unarchived department login (user_type 2) with the portal switched on, and, for billing, a contact the portal lets open the
        // ticket (primary, technical, or the ticket's own contact: client/ticket.php), not any billing-flagged login.
        $portalWhere = $portalOnly ? taskPortalLoginSql('contacts.contact_user_id') . ($type === 'billing' ? ' AND (contact_primary = 1 OR contact_technical = 1 OR contact_id = ' . max(0, $ticketContactId) . ')' : '') : " AND contact_email IS NOT NULL AND contact_email != ''";
        $res = mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_email FROM contacts WHERE contact_client_id = $contactsClientId AND $cond AND contact_archived_at IS NULL" . $portalWhere . ' LIMIT 200');
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            if ($portalOnly || filter_var((string) $r['contact_email'], FILTER_VALIDATE_EMAIL) !== false) {
                $out[] = ['contact_id' => (int) $r['contact_id'], 'contact_name' => (string) $r['contact_name'], 'contact_email' => (string) $r['contact_email']];
            }
        }
        if ($out !== []) {
            return $out;
        }
    }

    return [];
}

/**
 * IT-RT10: is outgoing mail configured? ONE predicate for "mail is on", used by the approval reachability check AND by every place that sends an approval mail
 * (agent/post/task.php used to test only smtp_host while reachability also counted smtp_provider, so on Microsoft 365 / Google OAuth installs an approval was accepted
 * as reachable and never mailed). cron/mail_queue.php sends when a provider is set as well as when a host is (IT-RT11: it used to exit on an empty provider, so a host-only install that never re-saved its mail settings accepted approvals that were never mailed; it now treats a host alone as standard SMTP, which is what the sender below already did).
 */
function mailConfigured($mysqli): bool
{
    $set = mysqli_fetch_assoc(mysqli_query($mysqli, 'SELECT config_smtp_host, config_smtp_provider FROM settings WHERE company_id = 1')) ?: [];

    return !empty($set['config_smtp_host']) || !empty($set['config_smtp_provider']);
}

/**
 * IT-RT8: could a department (client-scope) approval of this type ever reach somebody? 'any' goes to the ticket's own contact (not archived, with a valid
 * e-mail); technical / billing go to the department's flagged contacts, or its primary contacts when none is flagged (taskClientApprovalRecipients). Used by the save handler and
 * the modal, so the form offers only what can be answered.
 */
function taskClientApprovalReachable($mysqli, string $type, int $contactsClientId, int $ticketContactId, bool $taskHasTicket = true, bool $portalOnly = false): bool
{
    if ($type !== 'technical' && $type !== 'billing' && $type !== 'any') {
        return false;
    }
    // IT-RT9: with no outgoing mail configured nothing is e-mailed: the approval is reachable only through the department portal, which lists approvals per TICKET
    // (never for a project-only task) and only for a contact that has a portal login
    // IT-RT12: $portalOnly = nothing will be e-mailed (a department move re-keys the links and re-sends nothing): judge by the portal login whatever the mail setting
    $mailOn = !$portalOnly && mailConfigured($mysqli);
    if ($type !== 'any') {
        if (!$mailOn && !$taskHasTicket) {
            return false;
        }
        return taskClientApprovalRecipients($mysqli, $type, $contactsClientId, !$mailOn, $ticketContactId) !== [];
    }
    $where = 'contact_id = ' . $ticketContactId;
    if (!$mailOn) {
        if (!$taskHasTicket) {
            return false;
        }
        $portal = taskPortalLoginSql('contacts.contact_user_id');
        // IT-RT13: the portal is wider than the ticket's own contact: a primary or technical contact sees every ticket of the department (client/ticket.php) and is offered Approve on
        // an 'any' approval, so one of them with a portal login can answer it too (a department move with no contact would otherwise call it unanswerable while the portal shows it).
        $where = '(' . $where . ($contactsClientId > 0 ? ' OR (contact_client_id = ' . $contactsClientId . ' AND (contact_primary = 1 OR contact_technical = 1))' : '') . ')' . $portal;
    }
    $res = mysqli_query($mysqli, "SELECT contact_email FROM contacts WHERE $where AND contact_archived_at IS NULL" . ($mailOn ? " AND contact_email IS NOT NULL AND contact_email != ''" : '') . " LIMIT 200");
    while ($res && ($r = mysqli_fetch_row($res))) {
        if (!$mailOn) {
            return true;   // a portal login is enough: nothing is mailed
        }
        if (filter_var((string) $r[0], FILTER_VALIDATE_EMAIL) !== false) {
            return true;
        }
    }

    return false;
}


/**
 * IT-RT16 (DB 2.6.239): is the recipient table there? Before the update an approval is asked unbound (the old shared link and the old identity rule).
 */
function taskApprovalRecipientsAvailable($mysqli): bool
{
    static $known = null;
    if ($known === null) {
        $res = mysqli_query($mysqli, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_approvals' AND COLUMN_NAME = 'approval_recipient_bound'");
        $t = mysqli_query($mysqli, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_approval_recipients'");
        $known = $res && $t && (int) mysqli_fetch_row($res)[0] === 1 && (int) mysqli_fetch_row($t)[0] === 1;
    }

    return $known;
}

/**
 * IT-RT16: WHO a department (client-scope) approval is asked of, resolved at ask time. The union of
 *   - the contacts that are MAILED (valid e-mail, mail configured): 'any' = the ticket's own contact; technical / billing = taskClientApprovalRecipients(); each gets its own link;
 *   - the contacts that can answer in the signed-in portal (an active department login; client/ticket.php offers Approve to a primary contact for every type, to a technical /
 *     billing contact for its own type, and to the ticket's own contact for 'any'; a technical contact also sees an 'any' approval of any ticket of the department).
 * @return list<array{contact_id:int,contact_name:string,contact_email:string,primary:int,technical:int,billing:int,mail:bool}>
 */
function taskClientApprovalRecipientSet($mysqli, string $type, int $contactsClientId, int $ticketContactId, bool $taskHasTicket): array
{
    if ($type !== 'any' && $type !== 'technical' && $type !== 'billing') {
        return [];
    }
    $mailOn = mailConfigured($mysqli);
    $ids = [];
    $mailIds = [];
    if ($mailOn) {
        if ($type === 'any') {
            if ($taskHasTicket && $ticketContactId > 0) {
                $res = mysqli_query($mysqli, "SELECT contact_id, contact_email FROM contacts WHERE contact_id = $ticketContactId AND contact_archived_at IS NULL AND contact_email IS NOT NULL AND contact_email != ''");
                while ($res && ($r = mysqli_fetch_row($res))) {
                    if (filter_var((string) $r[1], FILTER_VALIDATE_EMAIL) !== false) { $ids[] = $mailIds[] = (int) $r[0]; }
                }
            }
        } else {
            foreach (taskClientApprovalRecipients($mysqli, $type, $contactsClientId) as $rc) { $ids[] = $mailIds[] = (int) $rc['contact_id']; }
        }
    }
    if ($taskHasTicket) {
        $portal = taskPortalLoginSql('contacts.contact_user_id');
        $roleSql = $type === 'technical' ? 'contact_primary = 1 OR contact_technical = 1' : ($type === 'billing' ? 'contact_primary = 1 OR contact_billing = 1' : 'contact_primary = 1 OR contact_technical = 1' . ($ticketContactId > 0 ? ' OR contact_id = ' . $ticketContactId : ''));
        $res = mysqli_query($mysqli, "SELECT contact_id FROM contacts WHERE contact_client_id = $contactsClientId AND contact_archived_at IS NULL AND ($roleSql)" . $portal . ' LIMIT 200');
        while ($res && ($r = mysqli_fetch_row($res))) { $ids[] = (int) $r[0]; }
    }
    $ids = array_values(array_unique(array_filter($ids)));
    if ($ids === []) {
        return [];
    }
    $out = [];
    $res = mysqli_query($mysqli, 'SELECT contact_id, contact_name, contact_email, contact_primary, contact_technical, contact_billing FROM contacts WHERE contact_id IN (' . implode(',', $ids) . ')');
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $out[] = ['contact_id' => (int) $r['contact_id'], 'contact_name' => (string) $r['contact_name'], 'contact_email' => (string) $r['contact_email'],
            'primary' => (int) $r['contact_primary'], 'technical' => (int) $r['contact_technical'], 'billing' => (int) $r['contact_billing'], 'mail' => in_array((int) $r['contact_id'], $mailIds, true)];
    }

    return $out;
}

/**
 * IT-RT17: what the level-3 asker is SHOWN (and confirms) before a client approval is asked: the recipient set (taskClientApprovalRecipientSet) plus, per contact, who changed the
 * contact last and when (the newest Contact Create / Edit / Modify audit row of that contact; contact_updated_at when the log has none). A recipient staged by a level-2 user shows
 * his name here. No migration: the audit log already carries it.
 * @param list<array<string,mixed>> $set taskClientApprovalRecipientSet() rows
 * @return list<array<string,mixed>> the same rows + last_by (string), last_at (string), has_login (bool), last_below3 (bool), agent_below3 (bool: the address is a low-level agent's), is_ticket_contact (bool)
 */
function taskApprovalRecipientReview($mysqli, array $set, int $ticketContactId = 0): array
{
    require_once __DIR__ . '/portal_approval_guard.php';
    $out = [];
    foreach ($set as $r) {
        $cid = (int) $r['contact_id'];
        $lastBy = '';
        $lastAt = '';
        $lastUid = 0;
        $res = mysqli_query($mysqli, "SELECT l.log_created_at, COALESCE(u.user_name, ''), l.log_user_id FROM logs l LEFT JOIN users u ON u.user_id = l.log_user_id WHERE l.log_type = 'Contact' AND l.log_action IN ('Create', 'Edit', 'Modify') AND l.log_entity_id = $cid ORDER BY l.log_id DESC LIMIT 1");
        if ($res && ($lr = mysqli_fetch_row($res))) {
            $lastAt = (string) $lr[0];
            $lastBy = (string) $lr[1];
            $lastUid = (int) $lr[2];
        }
        $cu = mysqli_query($mysqli, "SELECT contact_updated_at, contact_user_id FROM contacts WHERE contact_id = $cid");
        $crow = $cu ? mysqli_fetch_row($cu) : null;
        if ($lastAt === '' && $crow) {
            $lastAt = (string) $crow[0];
        }
        // IT-RT18: the asker is told when the last change came from a user BELOW level 3 (who may have staged the address) and that the ticket contact is set on the ticket, not vetted here
        $below3 = false;
        if ($lastUid > 0) {
            try { $below3 = portalApprovalRequesterLevel($mysqli, $lastUid) < 3; } catch (\Throwable $e) { $below3 = true; }
        }
        $vet = approvalContactVetting($mysqli, $cid);   // IT-RT20: asked once per recipient
        $out[] = $r + ['last_by' => $lastBy, 'last_at' => $lastAt, 'has_login' => $crow && (int) $crow[1] > 0, 'last_below3' => $below3, 'unvetted' => !$vet['vetted'], 'unvetted_reason' => $vet['reason'], 'agent_below3' => approvalEmailIsLowAgent($mysqli, (string) $r['contact_email']), 'is_ticket_contact' => $ticketContactId > 0 && $cid === $ticketContactId];
    }

    return $out;
}

/** IT-RT17: a fingerprint of a recipient set (contact, e-mail, flags, mailed): the form carries it, the handler recomputes it, so a list that changed after the asker looked is refused. */
function taskApprovalRecipientDigest(array $set): string
{
    $lines = [];
    foreach ($set as $r) {
        $lines[] = (int) $r['contact_id'] . '|' . strtolower(trim((string) $r['contact_email'])) . '|' . (int) $r['primary'] . (int) $r['technical'] . (int) $r['billing'] . '|' . (!empty($r['mail']) ? 1 : 0);
    }
    sort($lines);

    return hash('sha256', implode("\n", $lines));
}

/**
 * IT-RT16: record the recipients of an approval (inside the ask transaction) and mark it bound. Each MAILED recipient gets its own random link key. Throws on a database error
 * (the ask rolls back). @param list<array<string,mixed>> $recipients taskClientApprovalRecipientSet() rows
 * @return array<int,string> contact_id => recipient link key ('' for a portal-only recipient)
 */
function taskApprovalRecordRecipients($mysqli, int $approvalId, array $recipients): array
{
    $keys = [];
    mysqli_query($mysqli, "DELETE FROM task_approval_recipients WHERE recipient_approval_id = $approvalId");   // an auto-increment id that was handed out before leaves nothing behind
    foreach ($recipients as $r) {
        $cid = (int) $r['contact_id'];
        $key = !empty($r['mail']) ? randomString(32) : '';
        $keys[$cid] = $key;
        $stmt = $mysqli->prepare('INSERT INTO task_approval_recipients (recipient_approval_id, recipient_contact_id, recipient_email, recipient_primary, recipient_technical, recipient_billing, recipient_key) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $email = (string) $r['contact_email'];
        $kk = $key !== '' ? $key : null;
        $p = (int) $r['primary']; $t = (int) $r['technical']; $b = (int) $r['billing'];
        $stmt->bind_param('iisiiis', $approvalId, $cid, $email, $p, $t, $b, $kk);
        $stmt->execute();
        $stmt->close();
    }
    if ($recipients !== []) {
        mysqli_query($mysqli, "UPDATE task_approvals SET approval_recipient_bound = 1 WHERE approval_id = $approvalId");
    }

    return $keys;
}
