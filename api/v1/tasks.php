<?php
// GET    /api/v1/tasks/{id}           one task (scope api:tasks:read)
// POST   /api/v1/tasks                create a project task (api:tasks:write); body: project_id, name + any field below
// PATCH  /api/v1/tasks/{id}           change fields of a task (api:tasks:write); PUT is the same
// DELETE /api/v1/tasks/{id}           delete a task (api:tasks:delete)
// POST   /api/v1/tasks/{id}/toggle    toggle a task's completed state (api:tasks:write)
//
// Writable fields: name, status (To Do | In Progress | Blocked | Done), progress (0-100), start_at, due_at (YYYY-MM-DD or null),
// milestone_id, assigned_user_id, estimate_minutes, and, from DB 2.6.207: priority (0 none .. 4 urgent), description, color (#rrggbb or
// null), labels (list of label names, or {name, color}; new names are created in the task's project; replaces the task's labels)
// and label_ids (list of existing label ids that are global or belong to the task's project).
// Phases 2 and 3 (DB 2.6.208 / 2.6.209), also writable: parent_id (make it a subtask; null/0 detaches), assignee_ids (everyone on the task;
// assigned_user_id stays the primary), reminder_at ('YYYY-MM-DD HH:MM[:SS]' or null), repeat ({interval 1-999, unit day|week|month|year} or null).
// Sub-resources (same scopes and roles as the task itself):
//   GET|POST /tasks/{id}/checklist, PATCH|DELETE /tasks/{id}/checklist/{item}      checklist items {text, done}
//   GET|POST /tasks/{id}/subtasks                                                   list / create a subtask {name}
//   GET|POST /tasks/{id}/comments, PATCH|DELETE /tasks/{id}/comments/{comment}      comments {body}; edit own only, delete own (admin: any)
//   GET|POST /tasks/{id}/attachments, GET|DELETE /tasks/{id}/attachments/{file}     files (multipart field "file"); GET one = the download
// The scope check (api:tasks:read / write / delete by HTTP verb) runs in index.php before this file; the role check below mirrors the
// web handlers (module_support level 1 read, 2 write, 3 delete).
defined('FROM_API') || require __DIR__ . '/includes/direct_call.php';
require_once __DIR__ . '/includes/api_permissions.php';
require_once dirname(__DIR__, 2) . '/includes/project_tasks.php';

$uid = $api_user_id;
// Attribute the audit log rows (logAction) to the API caller
$session_user_id = $uid;

/**
 * Everything a create or edit does is one transaction: api_error() ends the request, and the connection closing rolls back whatever was
 * written so far, so a 400 halfway through (bad priority, milestone, parent, repeat ...) never leaves a placeholder task or half an edit.
 */
function api_task_tx_begin(mysqli $mysqli): void
{
    mysqli_begin_transaction($mysqli);
    $GLOBALS['api_task_tx_open'] = true;
    register_shutdown_function(function () use ($mysqli) {
        if (!empty($GLOBALS['api_task_tx_open'])) {
            @mysqli_rollback($mysqli);
        }
    });
}
function api_task_tx_commit(mysqli $mysqli): void
{
    mysqli_commit($mysqli);
    $GLOBALS['api_task_tx_open'] = false;
}

/** Task row + owner, in the shape the endpoints return. */
function api_task_payload(mysqli $mysqli, int $task_id): ?array
{
    $t = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT tasks.*, tt.ticket_prefix, tt.ticket_number, u.user_name AS assigned_to_name
         FROM tasks
         LEFT JOIN tickets tt ON tt.ticket_id = tasks.task_ticket_id
         LEFT JOIN users u ON u.user_id = tasks.task_assigned_to
         WHERE tasks.task_id = $task_id LIMIT 1"
    ));
    if (!$t) return null;

    // IT-RT9: a task of a project of ANOTHER department (a global ticket's checklist item linked into it) shows that department's milestone and project labels to nobody
    // outside it: the web modal hides them, and so does the API
    $hidden = false;
    $ptx = projectTaskContext($mysqli, $task_id);
    $pid = intval($ptx['project_id'] ?? 0);
    if ($pid > 0) {
        $pc = intval(getFieldById('projects', $pid, 'project_client_id'));
        $hidden = $pc > 0 ? !api_client_scope_ok($pc) : !api_internal_records_ok();
    }
    $labels_by_task = projectTaskLabelsByTask($mysqli, [$task_id]);
    if ($hidden) {
        $labels_by_task[$task_id] = array_values(array_filter($labels_by_task[$task_id] ?? [], static fn($l) => ($l['label_project_id'] ?? null) === null));
    }

    return [
        'id'           => intval($t['task_id']),
        'name'         => $t['task_name'],
        'status'       => $t['task_status'],
        'progress'     => intval($t['task_progress']),
        'due_at'       => $t['task_due'],
        'start_at'     => $t['task_start'],
        'milestone_id' => !$hidden && $t['task_milestone_id'] !== null ? intval($t['task_milestone_id']) : null,
        'completed_at' => $t['task_completed_at'],
        'assigned_to'  => $t['assigned_to_name'],
        'ticket_number'=> $t['ticket_number'] !== null ? $t['ticket_prefix'] . $t['ticket_number'] : null,
    ] + projectTaskApiExtras($t, $labels_by_task) + (projectTaskApiExtras2($mysqli, [$t])[$task_id] ?? []);
}

/** Client that owns a task (via its project, else its ticket), checked against the caller's department scope. Returns the task context. */
function api_task_context(mysqli $mysqli, int $task_id): array
{
    $ctx = projectTaskContext($mysqli, $task_id);
    if (!$ctx) api_error(404, 'Task not found');
    // DB 2.6.257: someone's personal to-do is nobody else's, an administrator included; it looks like a missing task
    if (projectTaskPersonalBlocked($ctx, intval($GLOBALS['api_user_id'] ?? 0))) api_error(404, 'Task not found');
    // IT-RT4: the same rule as the web (taskEnforceAccess): the departments that govern the task (its ticket's and its project's) decide;
    // client_id is for display and logging only. A task with no governing department is internal (a global ticket's checklist).
    if (!$ctx['access_client_ids'] && !api_internal_records_ok()) api_error(403, 'Access denied');
    // IT-RT3-TASK-ACCESS: a task also belongs to its ticket's and its project's departments; an orphan (deleted ticket/project) is not reachable
    foreach ($ctx['access_client_ids'] as $cid) {
        if (!api_client_scope_ok($cid)) api_error(403, 'Access denied');
    }
    // IT-RT4: the web lets an administrator reach an orphan (projectTaskContext(): "only an administrator may"); the API answered 404 to admins too
    if (!empty($ctx['orphan'])) {
        require_once __DIR__ . '/includes/api_mobile.php';
        if (!api_mobile_is_admin()) api_error(404, 'Task not found');
    }

    return $ctx;
}

/** Date field: null/'' clears, YYYY-MM-DD sets, anything else is a 400. Returns the SQL fragment. */
function api_task_date(mysqli $mysqli, $value, string $field): string
{
    if ($value === null || $value === '') return 'NULL';
    $d = DateTime::createFromFormat('Y-m-d', (string) $value);
    if (!$d || $d->format('Y-m-d') !== (string) $value) api_error(400, "$field must be YYYY-MM-DD or null");

    return "'" . $d->format('Y-m-d') . "'";
}

/** Apply the writable fields of $body to a task (it must exist). $project_id scopes milestone and labels. */
function api_task_apply(mysqli $mysqli, int $task_id, int $project_id, array $body, int $uid, bool $is_create): void
{
    $sets = [];
    if (array_key_exists('name', $body)) {
        $name = sanitizeInput(mb_substr((string) $body['name'], 0, 255));
        if ($name === '') api_error(400, 'name cannot be empty');
        // IT-RT16: a client approval is an answer to THIS task text: below Service Desk level 3 a task that has one (pending or answered) is not renamed (PATCH with a level-2 token renamed
        // an approved task, which agent/post/task.php edit_project_task already refuses). The shared helper is used when it is loaded; the one-line query is the fallback, and fails closed.
        if (!$is_create && !api_has_module_permission($mysqli, $uid, 'module_support', 3)) {
            $cur = mysqli_query($mysqli, "SELECT task_name FROM tasks WHERE task_id = $task_id");
            $curRow = $cur ? mysqli_fetch_assoc($cur) : null;
            if ($curRow && $name !== sanitizeInput((string) $curRow['task_name'])) {
                if (!function_exists('taskNameLockedByClientApproval') && is_file(dirname(__DIR__, 2) . '/includes/task_approval_guard.php')) {
                    require_once dirname(__DIR__, 2) . '/includes/task_approval_guard.php';
                }
                if (function_exists('taskNameLockedByClientApproval')) {
                    $locked = taskNameLockedByClientApproval($mysqli, $task_id);
                } else {
                    $q = mysqli_query($mysqli, "SELECT 1 FROM task_approvals WHERE approval_task_id = $task_id AND approval_scope = 'client' LIMIT 1");
                    $locked = $q === false || (bool) mysqli_fetch_row($q);
                }
                if ($locked) {
                    // IT-RT17: api_error() ends the request and the shutdown hook rolls the open transaction back, the refusal row with it: end the transaction first, then write the row
                    if (!empty($GLOBALS['api_task_tx_open'])) {
                        @mysqli_rollback($mysqli);
                        $GLOBALS['api_task_tx_open'] = false;
                    }
                    logAction('Task', 'Modify', 'API tried to rename task ' . logPlain((string) $curRow['task_name']) . ' that has a client approval, without Service Desk level 3 (refused)', 0, $task_id);
                    api_error(403, 'This task has a client approval, which was given for its current wording. Only a level 3 user can rename it.');
                }
            }
        }
        $sets[] = "task_name = '$name'";
    }
    if (array_key_exists('progress', $body)) {
        $sets[] = 'task_progress = ' . max(0, min(100, intval($body['progress'])));
    }
    if (array_key_exists('start_at', $body)) $sets[] = 'task_start = ' . api_task_date($mysqli, $body['start_at'], 'start_at');
    if (array_key_exists('due_at', $body))   $sets[] = 'task_due = ' . api_task_date($mysqli, $body['due_at'], 'due_at');
    if (array_key_exists('estimate_minutes', $body)) $sets[] = 'task_completion_estimate = ' . max(0, intval($body['estimate_minutes']));
    if (array_key_exists('milestone_id', $body)) {
        $mid = intval($body['milestone_id']);
        if ($mid) {
            $m = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT milestone_id FROM project_milestones WHERE milestone_id = $mid AND milestone_project_id = $project_id LIMIT 1"));
            if (!$m) api_error(400, 'milestone_id does not belong to the task\'s project');
        }
        $sets[] = 'task_milestone_id = ' . ($mid ?: 'NULL');
    }
    if (array_key_exists('assigned_user_id', $body)) {
        $aid = intval($body['assigned_user_id']);
        if ($aid) {
            $u = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_id FROM users WHERE user_id = $aid AND user_status = 1 AND user_archived_at IS NULL LIMIT 1"));
            if (!$u) api_error(400, 'assigned_user_id is not an active user');
        }
        $old_primary = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(task_assigned_to, 0) FROM tasks WHERE task_id = $task_id"))[0] ?? 0);
        $sets[] = 'task_assigned_to = ' . ($aid ?: 'NULL');
    }

    // DB 2.6.207 fields: silently ignored (with the neutral defaults on read) until Update Database has run
    if (projectTaskColumnsExist($mysqli)) {
        if (array_key_exists('priority', $body)) {
            $p = intval($body['priority']);
            if ($p < 0 || $p > 4) api_error(400, 'priority must be 0 (none) to 4 (urgent)');
            $sets[] = "task_priority = $p";
        }
        if (array_key_exists('description', $body)) {
            $desc = $body['description'] === null ? '' : sanitizeInput(mb_substr((string) $body['description'], 0, 20000));
            $sets[] = $desc === '' ? 'task_description = NULL' : "task_description = '$desc'";
        }
        if (array_key_exists('color', $body)) {
            if ($body['color'] === null || $body['color'] === '') {
                $sets[] = 'task_color = NULL';
            } else {
                $c = projectTaskNormalizeColor($body['color']);
                if (!$c) api_error(400, 'color must be #rrggbb or null');
                $sets[] = "task_color = '$c'";
            }
        }
    }
    if ($sets) {
        mysqli_query($mysqli, 'UPDATE tasks SET ' . implode(', ', $sets) . " WHERE task_id = $task_id");
    }

    // DB 2.6.208 / 2.6.209 fields (ignored, like the 2.6.207 ones, until Update Database has run)
    if (array_key_exists('parent_id', $body) && projectTaskPhase2Ready($mysqli)) {
        $pid = $body['parent_id'] === null ? 0 : intval($body['parent_id']);
        $err = projectTaskSetParent($mysqli, $task_id, $pid ?: null);
        if ($err !== '') api_error(400, $err);
    }
    if (projectTaskPhase3Ready($mysqli)) {
        if (array_key_exists('assigned_user_id', $body)) {
            projectTaskSyncAssignees($mysqli, $task_id, intval($body['assigned_user_id']), $old_primary ?? 0, array_key_exists('assignee_ids', $body) ? [] : null);
        }
        if (array_key_exists('assignee_ids', $body)) {
            if (!is_array($body['assignee_ids'])) api_error(400, 'assignee_ids must be a list of user ids');
            $want = array_values(array_unique(array_filter(array_map('intval', $body['assignee_ids']))));
            if (count(projectTaskActiveUserIds($mysqli, $want)) !== count($want)) api_error(400, 'assignee_ids must all be active users');
            $primary_now = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(task_assigned_to, 0) FROM tasks WHERE task_id = $task_id"))[0] ?? 0);
            // The team is exactly this list; the current primary stays primary when it is still in it, otherwise the first one is
            projectTaskSyncAssignees($mysqli, $task_id, in_array($primary_now, $want, true) ? $primary_now : 0, $primary_now, $want);
        }
        if (array_key_exists('reminder_at', $body)) {
            $rem = projectTaskNormalizeReminder($body['reminder_at']);
            if ($rem === false) api_error(400, "reminder_at must be 'YYYY-MM-DD HH:MM[:SS]' or null");
            $r = $rem === null ? 'NULL' : "'" . mysqli_real_escape_string($mysqli, $rem) . "'";
            mysqli_query($mysqli, "UPDATE tasks SET task_reminder_sent_at = IF(task_reminder_at <=> $r, task_reminder_sent_at, NULL), task_reminder_at = $r WHERE task_id = $task_id");
        }
        if (array_key_exists('repeat', $body)) {
            if ($body['repeat'] === null) {
                $n = 0; $u = 'day';
            } else {
                if (!is_array($body['repeat'])) api_error(400, 'repeat must be {interval, unit} or null');
                $n = intval($body['repeat']['interval'] ?? 0);
                $u = (string) ($body['repeat']['unit'] ?? '');
                if ($n < 1 || $n > 999 || !isset(projectTaskRepeatUnits()[$u])) api_error(400, 'repeat needs an interval of 1-999 and a unit of day, week, month or year');
            }
            mysqli_query($mysqli, "UPDATE tasks SET task_repeat_interval = $n, task_repeat_unit = '" . mysqli_real_escape_string($mysqli, $u) . "' WHERE task_id = $task_id");
        }
    }

    // IT-RT12: a task created on the web has no status (NULL), and GET shows that as null: a client that sends the whole object back (status null) is not refused, the null / empty
    // status is simply "no change" (it answered 400 'status must be one of' for every web-created checklist task)
    if (array_key_exists('status', $body) && ($body['status'] === null || $body['status'] === '')) {
        unset($body['status']);
    }
    if (array_key_exists('status', $body)) {
        $sql = projectTaskStatusSql($mysqli, (string) $body['status'], $uid, projectTaskIsPersonal($mysqli, $task_id));
        if ($sql === '') api_error(400, 'status must be one of: ' . implode(', ', projectTaskLanes(projectTaskIsPersonal($mysqli, $task_id))));
        if ((string) $body['status'] === 'Done' && projectTaskDoneBlocked($mysqli, $task_id)) api_error(409, 'This task is waiting for approval (or was declined) and cannot be completed.');   // IR20
        $was_done = (bool) mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM tasks WHERE task_id = $task_id AND task_completed_at IS NOT NULL"));
        mysqli_query($mysqli, "UPDATE tasks SET $sql WHERE task_id = $task_id");
        if ((string) $body['status'] === 'Done' && !$was_done) projectTaskCompleted($mysqli, $task_id, $uid);
    }

    if (projectTaskLabelTablesExist($mysqli) && (array_key_exists('labels', $body) || array_key_exists('label_ids', $body))) {
        $ids = is_array($body['label_ids'] ?? null) ? $body['label_ids'] : [];
        foreach ((is_array($body['labels'] ?? null) ? $body['labels'] : []) as $lab) {
            $lname = sanitizeInput(mb_substr(is_array($lab) ? (string) ($lab['name'] ?? '') : (string) $lab, 0, 100));
            // IT-RT9: ONE rule for the writer and the unreachable-project comparator below: an object with a name is that name; an object with no name but an id / label_id is
            // that existing label (projectTaskSetLabels keeps only labels that are global or the project's own). It used to be dropped here, so {id: N} silently cleared the labels.
            if ($lname === '' && is_array($lab)) {
                $given = intval($lab['id'] ?? ($lab['label_id'] ?? 0));
                if ($given > 0) { $ids[] = $given; }
                continue;
            }
            if ($lname === '') continue;
            // IT-RT12: the object GET returned ({id, name, color}) goes back as it came: an id that names an existing label reachable here (global, or this project's own) whose NAME
            // is the one sent IS that label. By name alone a global label was looked up in the task's project scope only and became a project-local duplicate on every round trip.
            if (is_array($lab)) {
                $given = intval($lab['id'] ?? ($lab['label_id'] ?? 0));
                if ($given > 0) {
                    $chk = mysqli_query($mysqli, "SELECT 1 FROM task_labels WHERE label_id = $given AND label_name = '$lname' AND (label_project_id IS NULL" . ($project_id ? " OR label_project_id = " . intval($project_id) : '') . ") LIMIT 1");
                    if ($chk && mysqli_fetch_row($chk)) { $ids[] = $given; continue; }
                }
            }
            $lid = projectTaskCreateLabel($mysqli, $lname, is_array($lab) ? ($lab['color'] ?? null) : null, $project_id ?: null);
            if ($lid) $ids[] = $lid;
        }
        projectTaskSetLabels($mysqli, $task_id, $project_id, $ids);
    }
}

// --- POST /tasks/{id}/toggle -------------------------------------------------------------------------------------------
if ($method === 'POST' && $id !== null && $sub === 'toggle') {
    api_require_module_permission($mysqli, $uid, 'module_support', 2);

    $ctx = api_task_context($mysqli, $id);

    $now_completed = $ctx['row']['task_completed_at'] === null;
    if ($now_completed) {
        if (projectTaskDoneBlocked($mysqli, $id)) api_error(409, 'This task is waiting for approval (or was declined) and cannot be completed.');   // IR20 / IT-DS-99
        mysqli_query($mysqli, "UPDATE tasks SET task_completed_at = NOW(), task_completed_by = $uid, task_progress = 100 WHERE task_id = $id");
        projectTaskCompleted($mysqli, $id, $uid);
    } else {
        mysqli_query($mysqli, "UPDATE tasks SET task_completed_at = NULL, task_completed_by = NULL WHERE task_id = $id");
    }

    api_response(200, api_task_payload($mysqli, $id));
}

// --- sub-resources: checklist, subtasks, comments, attachments (DB 2.6.208 / 2.6.209) ----------------------------------------------
if ($id !== null && in_array($sub, ['checklist', 'subtasks', 'comments', 'attachments'], true)) {
    $level = $method === 'GET' ? 1 : 2;
    api_require_module_permission($mysqli, $uid, 'module_support', $level);
    $ctx = api_task_context($mysqli, $id);
    if (!projectTaskIsProjectTask($ctx)) api_error(400, 'This only applies to project tasks');
    $needs3 = $sub === 'attachments';
    if (($needs3 && !projectTaskPhase3Ready($mysqli)) || (!$needs3 && !projectTaskPhase2Ready($mysqli))) api_error(409, 'Not available until an administrator runs Update Database');
    $sub_id = isset($segments[3]) && ctype_digit((string) $segments[3]) ? intval($segments[3]) : null;
    $is_admin = projectTaskUserIsAdmin($mysqli, $uid);
    $body = in_array($method, ['POST', 'PATCH', 'PUT'], true) && $sub !== 'attachments' ? json_decode(file_get_contents('php://input'), true) : [];
    if (!is_array($body)) api_error(400, 'JSON body required');
    $tname = sanitizeInput($ctx['row']['task_name']);

    if ($sub === 'checklist') {
        if ($method === 'GET' && $sub_id === null) api_response(200, ['items' => array_map(fn($i) => ['id' => $i['item_id'], 'text' => $i['item_text'], 'done' => (bool) $i['item_done']], projectTaskChecklist($mysqli, $id))]);
        if ($method === 'POST' && $sub_id === null) {
            $new = projectTaskChecklistAdd($mysqli, $id, (string) ($body['text'] ?? ''));
            if (!$new) api_error(400, 'text is required');
            api_response(201, ['id' => $new, 'text' => projectTaskPlainText($body['text'], 255), 'done' => false]);
        }
        if (in_array($method, ['PATCH', 'PUT'], true) && $sub_id !== null) {
            $text = array_key_exists('text', $body) ? (string) $body['text'] : null;
            if ($text !== null && projectTaskPlainText($text, 255) === '') api_error(400, 'text cannot be empty');
            if (!projectTaskChecklistUpdate($mysqli, $id, $sub_id, $text, array_key_exists('done', $body) ? (bool) $body['done'] : null)) api_error(404, 'Checklist item not found');
            $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT item_id, item_text, item_done FROM task_checklist_items WHERE item_id = $sub_id"));
            api_response(200, ['id' => intval($row['item_id']), 'text' => $row['item_text'], 'done' => (bool) $row['item_done']]);
        }
        if ($method === 'DELETE' && $sub_id !== null) {
            if (!projectTaskChecklistDelete($mysqli, $id, $sub_id)) api_error(404, 'Checklist item not found');
            api_response(200, ['deleted' => true, 'id' => $sub_id]);
        }
    } elseif ($sub === 'subtasks') {
        if ($method === 'GET' && $sub_id === null) api_response(200, ['subtasks' => array_map(fn($s) => ['id' => $s['task_id'], 'name' => $s['task_name'], 'done' => $s['done']], projectTaskSubtasks($mysqli, $id))]);
        if ($method === 'POST' && $sub_id === null) {
            $new = projectTaskAddSubtask($mysqli, $ctx, (string) ($body['name'] ?? ''));
            if (!$new) api_error(400, 'name is required (and a subtask cannot have subtasks)');
            logAction('Task', 'Create', 'API added a subtask to task ' . logPlain($tname), $ctx['client_id'], $new);
            api_response(201, api_task_payload($mysqli, $new));
        }
    } elseif ($sub === 'comments') {
        if ($method === 'GET' && $sub_id === null) api_response(200, ['comments' => array_map(fn($c) => ['id' => $c['comment_id'], 'user_id' => $c['comment_user_id'], 'user' => $c['user_name'], 'body' => $c['comment_body'], 'created_at' => $c['comment_created_at'], 'updated_at' => $c['comment_updated_at']], projectTaskComments($mysqli, $id))]);
        if ($method === 'POST' && $sub_id === null) {
            $new = projectTaskCommentAdd($mysqli, $id, $uid, (string) ($body['body'] ?? ''));
            if (!$new) api_error(400, 'body is required');
            logAction('Task', 'Edit', 'API commented on task ' . logPlain($tname), $ctx['client_id'], $id);
            api_response(201, ['id' => $new]);
        }
        if (in_array($method, ['PATCH', 'PUT'], true) && $sub_id !== null) {
            $err = projectTaskCommentEdit($mysqli, $id, $sub_id, $uid, (string) ($body['body'] ?? ''));
            if ($err !== '') api_error(str_contains($err, 'own') ? 403 : (str_contains($err, 'exist') ? 404 : 400), $err);
            api_response(200, ['id' => $sub_id]);
        }
        if ($method === 'DELETE' && $sub_id !== null) {
            $err = projectTaskCommentDelete($mysqli, $id, $sub_id, $uid, $is_admin);
            if ($err !== '') api_error(str_contains($err, 'own') ? 403 : 404, $err);
            api_response(200, ['deleted' => true, 'id' => $sub_id]);
        }
    } else {
        if ($method === 'GET' && $sub_id === null) api_response(200, ['attachments' => array_map(fn($a) => ['id' => $a['attachment_id'], 'name' => $a['attachment_name'], 'size' => $a['attachment_size'], 'mime' => $a['attachment_mime'], 'uploaded_by' => $a['user_name'], 'created_at' => $a['attachment_created_at']], projectTaskAttachments($mysqli, $id))]);
        if ($method === 'GET' && $sub_id !== null) {
            $row = projectTaskAttachmentRow($mysqli, $id, $sub_id);
            if (!$row) api_error(404, 'Attachment not found');
            projectTaskAttachmentServe($row);
        }
        if ($method === 'POST' && $sub_id === null) {
            if (projectTaskPostTooLarge()) api_error(413, 'That upload is larger than the server allows (the limit is ' . projectTaskHumanBytes(projectTaskUploadLimit()) . ')');
            $res = projectTaskAttachmentStore($mysqli, $ctx, $_FILES['file'] ?? [], $uid);
            if (!$res['ok']) api_error(400, $res['error']);
            logAction('Task', 'Edit', 'API attached a file to task ' . logPlain($tname), $ctx['client_id'], $id);
            api_response(201, ['id' => $res['id']]);
        }
        if ($method === 'DELETE' && $sub_id !== null) {
            $row = projectTaskAttachmentRow($mysqli, $id, $sub_id);
            if (!$row) api_error(404, 'Attachment not found');
            if (!$is_admin && intval($row['attachment_uploaded_by'] ?? 0) !== $uid && !api_has_module_permission($mysqli, $uid, 'module_support', 3)) api_error(403, 'Only the uploader or a Service Desk level 3 role can delete this file');
            projectTaskAttachmentDelete($mysqli, $id, $sub_id);
            api_response(200, ['deleted' => true, 'id' => $sub_id]);
        }
    }
    api_error(404, 'Not found');
}

// --- GET /tasks/{id} ---------------------------------------------------------------------------------------------------
if ($method === 'GET' && $id !== null && $sub === null) {
    api_require_module_permission($mysqli, $uid, 'module_support', 1);
    api_task_context($mysqli, $id);

    api_response(200, api_task_payload($mysqli, $id));
}

// --- POST /tasks (create a project task) -------------------------------------------------------------------------------
if ($method === 'POST' && $id === null && $sub === null) {
    api_require_module_permission($mysqli, $uid, 'module_support', 2);

    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) api_error(400, 'JSON body required');
    $project_id = intval($body['project_id'] ?? 0);
    if (!$project_id) api_error(400, 'project_id is required');
    if (!array_key_exists('name', $body) || trim((string) $body['name']) === '') api_error(400, 'name is required');

    $project = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT project_id, project_client_id FROM projects WHERE project_id = $project_id LIMIT 1"));
    if (!$project) api_error(404, 'Project not found');
    $owner = intval($project['project_client_id']);
    if (!api_client_scope_or_internal_ok($owner)) api_error(403, 'Access denied');

    // A subtask must be valid BEFORE anything is created (same project, a project task, not itself a subtask)
    if (!empty($body['parent_id']) && projectTaskPhase2Ready($mysqli)) {
        $par = mysqli_fetch_assoc(mysqli_query($mysqli, 'SELECT task_project_id, task_ticket_id, task_parent_id FROM tasks WHERE task_id = ' . intval($body['parent_id']) . ' LIMIT 1'));
        if (!$par) api_error(400, 'parent_id: the parent task does not exist');
        if (intval($par['task_project_id']) !== $project_id || intval($par['task_ticket_id'])) api_error(400, 'parent_id must be a task of the same project');
        if ($par['task_parent_id'] !== null) api_error(400, 'parent_id: subtasks can only go one level deep');
    }
    $placeholder = sanitizeInput(mb_substr((string) $body['name'], 0, 255));
    api_task_tx_begin($mysqli);
    mysqli_query($mysqli, "INSERT INTO tasks SET task_name = '$placeholder', task_project_id = $project_id");
    $new_id = intval(mysqli_insert_id($mysqli));
    api_task_apply($mysqli, $new_id, $project_id, $body, $uid, true);
    api_task_tx_commit($mysqli);

    logAction('Task', 'Create', 'API created task ' . $placeholder, $owner, $new_id);

    api_response(201, api_task_payload($mysqli, $new_id));
}

// --- PATCH|PUT /tasks/{id} ---------------------------------------------------------------------------------------------
if (($method === 'PATCH' || $method === 'PUT') && $id !== null && $sub === null) {
    api_require_module_permission($mysqli, $uid, 'module_support', 2);

    $ctx = api_task_context($mysqli, $id);
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) api_error(400, 'JSON body required');

    // IT-RT4-TASK-PROJECT-WRITE: a global ticket's task inside a department project the caller cannot open keeps its milestone and labels
    $scope_project = intval($ctx['project_id']);
    if ($scope_project && !api_client_scope_or_internal_ok(intval(getFieldById('projects', $scope_project, 'project_client_id')))) {
        $scope_project = 0;
        // IT-RT5: say so instead of answering 200 for an edit that was not saved (the app showed it as saved): nothing is written, and the code is machine-readable.
        // IT-RT6: only for a value that would CHANGE something: a client that reads the task and sends the whole object back (same milestone_id, same labels) is
        // not refused, the unchanged keys are simply dropped.
        // IT-RT10: compared against what GET shows this caller (the hidden project's milestone is null, its project labels are gone), so a read -> PATCH round trip changes nothing
        $cur_ms = 0;
        $cur_labels = array_values(array_filter(projectTaskLabelsByTask($mysqli, [$id])[$id] ?? [], static fn($l) => ($l['label_project_id'] ?? null) === null));
        $cur_ids = array_map(fn($l) => intval($l['label_id']), $cur_labels);
        $cur_names = array_map(fn($l) => mb_strtolower((string) $l['label_name']), $cur_labels);
        $changes = array_key_exists('milestone_id', $body) && intval($body['milestone_id'] ?? 0) !== $cur_ms;
        if (!$changes && (array_key_exists('labels', $body) || array_key_exists('label_ids', $body))) {
            $want_ids = [];
            foreach ((is_array($body['label_ids'] ?? null) ? $body['label_ids'] : []) as $lid) {
                $want_ids[] = intval($lid);
            }
            foreach ((is_array($body['labels'] ?? null) ? $body['labels'] : []) as $lab) {
                // IT-RT8: judged the way the writer reads it (api_task_apply uses the NAME of an object and ignores its id): a name wins over an id
                if (is_array($lab) && trim((string) ($lab['name'] ?? '')) === '' && isset($lab['id']) && intval($lab['id']) > 0) {
                    $want_ids[] = intval($lab['id']);
                } elseif (is_array($lab) && trim((string) ($lab['name'] ?? '')) === '' && isset($lab['label_id']) && intval($lab['label_id']) > 0) {
                    $want_ids[] = intval($lab['label_id']);
                } else {
                    $lname = mb_strtolower(trim(is_array($lab) ? (string) ($lab['name'] ?? '') : (string) $lab));
                    $pos = $lname === '' ? false : array_search($lname, $cur_names, true);
                    if ($lname !== '') {
                        if ($pos === false) { $changes = true; } else { $want_ids[] = $cur_ids[$pos]; }
                    }
                }
            }
            $a = array_values(array_unique($want_ids)); $b = array_values(array_unique($cur_ids));
            sort($a); sort($b);
            $changes = $changes || $a !== $b;
        }
        if ($changes) {
            api_response(403, ['error' => "This task's project belongs to a department you cannot open, so its milestone and labels cannot be changed.", 'code' => 'project_not_accessible']);
        }
        unset($body['milestone_id'], $body['labels'], $body['label_ids']);
    }
    api_task_tx_begin($mysqli);
    api_task_apply($mysqli, $id, $scope_project, $body, $uid, false);
    api_task_tx_commit($mysqli);

    logAction('Task', 'Edit', 'API edited task ' . logPlain(sanitizeInput($ctx['row']['task_name'])), $ctx['client_id'], $id);

    api_response(200, api_task_payload($mysqli, $id));
}

// --- DELETE /tasks/{id} ------------------------------------------------------------------------------------------------
if ($method === 'DELETE' && $id !== null && $sub === null) {
    api_require_module_permission($mysqli, $uid, 'module_support', 3);

    $ctx = api_task_context($mysqli, $id);
    projectTaskDelete($mysqli, $id);

    logAction('Task', 'Delete', 'API deleted task ' . logPlain(sanitizeInput($ctx['row']['task_name'])), $ctx['client_id'], $id);

    api_response(200, ['deleted' => true, 'id' => $id]);
}

api_error(404, 'Not found');
