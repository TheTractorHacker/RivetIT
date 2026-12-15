<?php

/*
 * Personal to-do list. Since DB 2.6.257 a to-do is a project-style task that belongs to one person (tasks.task_owner_user_id, no project, no ticket), so it
 * gets everything a task has: the view-then-Edit pop-up, checklist, subtasks, comments, files, priority and labels.
 * Privacy: the owner is ALWAYS the signed-in session user (never a request value), and projectTaskContext()/taskEnforceAccess()/projectTaskAccessOk() treat
 * someone else's to-do as a missing task, an administrator included. Shows only for a full technician or administrator account with Tickets access, never
 * for a module-only login.
 * (RivetCore's own to-do module, migration 0063, is no longer used by RivetIT: its rows are copied across once by DB 2.6.257.)
 */

/** Is the tasks.task_owner_user_id column there yet (DB 2.6.257)? */
function rivetTodoAvailable(\mysqli $mysqli): bool
{
    static $ok = null;
    if ($ok === null) {
        $r = @mysqli_query($mysqli, "SHOW COLUMNS FROM tasks LIKE 'task_owner_user_id'");
        $ok = (bool) ($r && mysqli_num_rows($r) > 0);
    }

    return $ok;
}

/** True for a technician or administrator (module Tickets >= 1) who is not a limited (module-only) login. */
function rivetTodoCanUse(): bool
{
    return !(function_exists('itflow_is_limited_user') && itflow_is_limited_user()) && lookupUserPermission('module_support') >= 1;
}

/** Usable for the signed-in user: allowed, and the column exists. */
function rivetTodoReady(\mysqli $mysqli): bool
{
    return rivetTodoCanUse() && rivetTodoAvailable($mysqli);
}

/**
 * The owner's to-dos: top-level ones (subtasks are counted, not listed), open first. Each row: the tasks columns plus
 * sub_total / sub_done, check_total / check_done, due_state (overdue|today|upcoming|none) and is_done.
 *
 * @return list<array<string,mixed>>
 */
function rivetTodoList(\mysqli $mysqli, int $owner, int $doneLimit = 200): array
{
    $today = date('Y-m-d');
    $checks = @mysqli_query($mysqli, "SHOW TABLES LIKE 'task_checklist_items'");
    $has_checks = (bool) ($checks && mysqli_num_rows($checks) > 0);
    $sql = "SELECT t.*,
            (SELECT COUNT(*) FROM tasks s WHERE s.task_parent_id = t.task_id) AS sub_total,
            (SELECT COUNT(*) FROM tasks s WHERE s.task_parent_id = t.task_id AND s.task_completed_at IS NOT NULL) AS sub_done"
        . ($has_checks ? ",
            (SELECT COUNT(*) FROM task_checklist_items c WHERE c.item_task_id = t.task_id) AS check_total,
            (SELECT COUNT(*) FROM task_checklist_items c WHERE c.item_task_id = t.task_id AND c.item_done = 1) AS check_done" : ", 0 AS check_total, 0 AS check_done")
        . " FROM tasks t WHERE t.task_owner_user_id = $owner AND t.task_parent_id IS NULL
        ORDER BY (t.task_completed_at IS NOT NULL) ASC, t.task_order ASC, t.task_id ASC LIMIT 2000";
    $rows = [];
    $done_seen = 0;
    $res = mysqli_query($mysqli, $sql);
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        if ($r['task_completed_at'] !== null && ++$done_seen > $doneLimit) {
            continue;
        }
        $due = $r['task_due'];
        $r['due_state'] = $due === null ? 'none' : ($due < $today ? 'overdue' : ($due === $today ? 'today' : 'upcoming'));
        $r['is_done'] = $r['task_completed_at'] !== null;
        $rows[] = $r;
    }

    return $rows;
}

/** '' -> null (no date), 'today'/'tomorrow'/YYYY-MM-DD -> the date string, anything else -> false. */
function rivetTodoDueValue(string $due)
{
    $due = strtolower(trim($due));
    if ($due === '') {
        return null;
    }
    if ($due === 'today') {
        return date('Y-m-d');
    }
    if ($due === 'tomorrow') {
        return date('Y-m-d', strtotime('+1 day'));
    }
    $d = \DateTime::createFromFormat('Y-m-d', $due);

    return $d && $d->format('Y-m-d') === $due ? $due : false;
}

/** Add a to-do for $owner. $due: '' (none), 'today', 'tomorrow' or YYYY-MM-DD. Returns the new task id, or 0 when the title is empty or the date is not valid. */
function rivetTodoAdd(\mysqli $mysqli, int $owner, string $title, string $due = '', int $priority = 0, string $status = 'To Do'): int
{
    $title = trim(strip_tags($title));
    $title = mb_substr($title, 0, 255);
    $dueValue = rivetTodoDueValue($due);
    if ($title === '' || $dueValue === false || $owner <= 0) {
        return 0;
    }
    $priority = projectTaskNormalizePriority($priority);
    $lane = in_array($status, projectTaskLanes(true), true) && $status !== 'Done' ? $status : 'To Do';
    $order = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(task_order), 0) + 1 FROM tasks WHERE task_owner_user_id = $owner"))[0] ?? 1);
    $stmt = mysqli_prepare($mysqli, "INSERT INTO tasks (task_name, task_status, task_order, task_due, task_priority, task_owner_user_id) VALUES (?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, 'ssisii', $title, $lane, $order, $dueValue, $priority, $owner);
    mysqli_stmt_execute($stmt);
    $id = intval(mysqli_stmt_insert_id($stmt));
    mysqli_stmt_close($stmt);

    return $id;
}

/** The overdue count for the menu badge (0 when unavailable). One small query; never throws. */
function rivetTodoOverdueCount(\mysqli $mysqli, int $userId): int
{
    static $n = null;
    if ($n !== null) {
        return $n;
    }
    $n = 0;
    try {
        if (rivetTodoReady($mysqli)) {
            $today = date('Y-m-d');
            $r = mysqli_query($mysqli, "SELECT COUNT(*) FROM tasks WHERE task_owner_user_id = $userId AND task_completed_at IS NULL AND task_due < '$today'");
            $n = $r ? intval(mysqli_fetch_row($r)[0] ?? 0) : 0;
        }
    } catch (\Throwable) {
        $n = 0;
    }

    return $n;
}
