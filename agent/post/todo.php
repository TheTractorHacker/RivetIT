<?php

/*
 * Personal to-do list actions (agent/todo.php). Private by construction: the owner is the signed-in user, every statement filters on task_owner_user_id, and
 * another person's to-do looks exactly like a missing one. One POST field names the action: add, toggle, star, move (a due-date column), lane (a status
 * column and position), clear_done. Editing, deleting, subtasks, checklist and comments go through the task pop-up (edit_project_task and friends).
 * Text is plain text; the page escapes it on output.
 */

if (isset($_POST['todo_action'])) {

    validateCSRFToken($_POST['csrf_token']);

    require_once dirname(__DIR__, 2) . '/includes/todo_functions.php';
    require_once dirname(__DIR__, 2) . '/includes/project_tasks.php';

    $back = 'todo.php' . (in_array($_POST['view'] ?? '', ['list', 'board', 'schedule', 'calendar'], true) ? '?view=' . $_POST['view'] : '');

    if (!rivetTodoReady($mysqli)) {
        http_response_code(403);
        flash_alert('The to-do list is not available to this account.', 'error');
        redirect('todo.php');
    }

    $owner = intval($session_user_id);
    $id = intval($_POST['todo_id'] ?? 0);
    $text = static fn (string $k): string => trim((string) ($_POST[$k] ?? ''));
    // only the owner's own to-do: anyone else's (or a project task) is a missing one
    $mine = static fn (int $task_id): bool => projectTaskIsOwnPersonal($mysqli, $task_id, $owner);

    try {
        switch ((string) $_POST['todo_action']) {
            case 'add':
                $due = $text('due_date') !== '' ? $text('due_date') : $text('due');
                $priority = !empty($_POST['starred']) ? 3 : (isset($_POST['priority']) ? intval($_POST['priority']) : 0);
                $status = $text('status') !== '' ? $text('status') : 'To Do';
                if (rivetTodoAdd($mysqli, $owner, $text('title'), $due, $priority, $status) === 0) {
                    flash_alert('Give the to-do a title and a valid date.', 'error');
                }
                break;
            case 'toggle':
                if ($mine($id)) {
                    projectTaskSetDone($mysqli, $id, !empty($_POST['done']), $owner);
                }
                break;
            case 'star':   // the star is the High priority
                if ($mine($id)) {
                    mysqli_query($mysqli, 'UPDATE tasks SET task_priority = ' . (!empty($_POST['starred']) ? 3 : 0) . " WHERE task_id = $id AND task_owner_user_id = $owner");
                }
                break;
            case 'move':   // the Schedule view: a card dropped on a column by when it is due; the last one is Done
                $to = (string) ($_POST['to'] ?? '');
                if ($mine($id)) {
                    if ($to === 'done') {
                        projectTaskSetDone($mysqli, $id, true, $owner);
                    } elseif (in_array($to, ['overdue', 'today', 'tomorrow', 'week', 'none'], true)) {
                        $due = match ($to) {
                            'overdue' => date('Y-m-d', strtotime('-1 day')),
                            'today' => date('Y-m-d'),
                            'tomorrow' => date('Y-m-d', strtotime('+1 day')),
                            'week' => date('Y-m-d', strtotime('+3 days')),
                            default => null,
                        };
                        if (mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM tasks WHERE task_id = $id AND task_completed_at IS NOT NULL"))) {
                            projectTaskSetDone($mysqli, $id, false, $owner);
                        }
                        mysqli_query($mysqli, 'UPDATE tasks SET task_due = ' . ($due === null ? 'NULL' : "'$due'") . " WHERE task_id = $id AND task_owner_user_id = $owner");
                    }
                }
                break;
            case 'lane':   // the Board: a card dropped on a status column, at a 0-based position in it
                $lane = (string) ($_POST['to'] ?? '');
                $pos = max(0, intval($_POST['pos'] ?? 0));
                if ($mine($id) && in_array($lane, projectTaskLanes(true), true) && !($lane === 'Done' && projectTaskDoneBlocked($mysqli, $id))) {
                    $was = (bool) mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM tasks WHERE task_id = $id AND task_completed_at IS NOT NULL"));
                    mysqli_query($mysqli, 'UPDATE tasks SET ' . projectTaskStatusSql($mysqli, $lane, $owner, true) . " WHERE task_id = $id AND task_owner_user_id = $owner");
                    if ($lane === 'Done' && !$was) {
                        projectTaskCompleted($mysqli, $id, $owner);   // a repeating to-do repeats
                    }
                    // position: this column's other cards keep their order, the dropped one goes in at $pos
                    $laneSql = $lane === 'Done' ? 'task_completed_at IS NOT NULL' : "task_completed_at IS NULL AND COALESCE(task_status, 'To Do') = '" . mysqli_real_escape_string($mysqli, $lane) . "'";
                    $ids = [];
                    $res = mysqli_query($mysqli, "SELECT task_id FROM tasks WHERE task_owner_user_id = $owner AND task_parent_id IS NULL AND task_id <> $id AND $laneSql ORDER BY task_order ASC, task_id ASC");
                    while ($res && ($r = mysqli_fetch_row($res))) {
                        $ids[] = intval($r[0]);
                    }
                    array_splice($ids, min($pos, count($ids)), 0, [$id]);
                    foreach ($ids as $i => $tid) {
                        mysqli_query($mysqli, 'UPDATE tasks SET task_order = ' . ($i + 1) . " WHERE task_id = $tid AND task_owner_user_id = $owner");
                    }
                }
                break;
            case 'clear_done':
                $res = mysqli_query($mysqli, "SELECT task_id FROM tasks WHERE task_owner_user_id = $owner AND task_completed_at IS NOT NULL AND task_parent_id IS NULL");
                $n = 0;
                while ($res && ($r = mysqli_fetch_row($res))) {
                    if (projectTaskDelete($mysqli, intval($r[0]))) {
                        $n++;
                    }
                }
                flash_alert($n === 1 ? 'Cleared 1 done item.' : "Cleared $n done items.");
                break;
        }
    } catch (\Throwable $e) {
        error_log('todo: ' . $e->getMessage());
        flash_alert('Something went wrong. Nothing was changed.', 'error');
    }

    redirect($back);
}
