<?php

// Task detail pop-up: every field of a project task, shown read-only first; Edit swaps the values for the form (Save and Cancel swap back).
// The checklist, subtasks, comments and files below stay usable in both states. Plus the basic actions (duplicate, move, delete).
// Opened from the Kanban card title / expand icon and from the project's task list.

require_once '../../../includes/modal_header.php';
require_once '../../../includes/project_tasks.php';
require_once '../../../includes/project_task_form.php';
require_once '../../../includes/project_task_panels.php';

$task_id = intval($_GET['id'] ?? 0);

$ctx = taskEnforceAccess($mysqli, $task_id);   // IT-RT3-TASK-ACCESS
if (!$ctx) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'That task no longer exists.']);
    exit;
}
$row = $ctx['row'];
$task_project_hidden = projectTaskProjectHidden($mysqli, intval($session_user_id), !empty($session_is_admin), $ctx);   // IT-RT8: decided on the real project, before it is replaced by 0
$task_project_id = projectTaskVisibleProjectId($mysqli, intval($session_user_id), !empty($session_is_admin), $ctx['project_id']);   // IT-RT3: not another department's project via a global ticket
$client_id = $ctx['client_id'];

$task_name = nullable_htmlentities($row['task_name']);
$task_priority = projectTaskNormalizePriority($row['task_priority'] ?? 0);
$priority_meta = projectTaskPriorityMeta($task_priority);
$task_color = projectTaskNormalizeColor($row['task_color'] ?? '');
$t_completed = !empty($row['task_completed_at']);
$t_ticket_id = intval($row['task_ticket_id']);
$t_created_ticket_id = intval($row['task_created_ticket_id'] ?? 0);
$is_project_task = !$t_ticket_id && $task_project_id;
$is_personal = !empty($ctx['personal_owner']);   // DB 2.6.257: the owner of a personal to-do may always edit and delete it
$can_delete = $is_personal || lookupUserPermission('module_support') >= 3;
$can_write = $is_personal || lookupUserPermission('module_support') >= 2;
$ready = projectTaskPhase1Ready($mysqli);
$labels = $ready ? (projectTaskLabelsByTask($mysqli, [$task_id])[$task_id] ?? []) : [];
if ($task_project_hidden) {   // IT-RT9: the labels of another department's project are that department's: only the global ones show
    $labels = array_values(array_filter($labels, static fn($l) => ($l['label_project_id'] ?? null) === null));
}

// Other (open) projects the person may move this task to
$move_targets = [];
if ($is_project_task && $can_write) {
    $project_scope = (!empty($client_access_string) && empty($session_is_admin)) ? "AND (project_client_id IN ($client_access_string) OR project_client_id = 0)" : '';
    $sql_projects = mysqli_query($mysqli, "SELECT project_id, project_prefix, project_number, project_name FROM projects WHERE project_completed_at IS NULL AND project_id <> $task_project_id $project_scope ORDER BY project_name ASC LIMIT 300");
    while ($p = mysqli_fetch_assoc($sql_projects)) {
        $move_targets[] = $p;
    }
}

// Generate the HTML form content using output buffering.
ob_start();
?>

<div class="modal-header bg-dark">
    <h5 class="modal-title">
        <i class="fas fa-fw fa-tasks me-2"></i><strong><?= $task_name ?></strong>
    </h5>
    <button type="button" class="close text-white" data-bs-dismiss="modal">
        <span>&times;</span>
    </button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="task_id" value="<?= $task_id ?>">
    <?php /* Enter in a field must Save, not hit whichever action button comes first */ ?>
    <button type="submit" name="edit_project_task" value="1" class="d-none" tabindex="-1" aria-hidden="true"></button>
    <div class="modal-body">

        <div class="d-flex flex-wrap align-items-center gap-2 mb-3 task-detail-summary" <?= $task_color ? 'style="border-left: 4px solid ' . $task_color . '; padding-left: .6rem;"' : '' ?>>
            <?php if ($t_completed) { ?>
                <span class="badge text-bg-success"><i class="fas fa-fw fa-check me-1"></i>Completed <?= nullable_htmlentities($row['task_completed_at']) ?></span>
            <?php } ?>
            <?php if ($t_ticket_id) { ?>
                <a href="ticket.php?ticket_id=<?= $t_ticket_id ?>" class="badge text-bg-light border">Checklist item of a ticket</a>
            <?php } ?>
            <?php if ($t_created_ticket_id) { ?>
                <a href="ticket.php?ticket_id=<?= $t_created_ticket_id ?>" class="badge text-bg-primary"><i class="fas fa-fw fa-life-ring me-1"></i>Ticket created from this task</a>
            <?php } ?>
            <span class="text-secondary small ms-auto">Created <?= nullable_htmlentities($row['task_created_at']) ?></span>
        </div>

        <?php /* View first; the form is in the page too (so Save posts it) but hidden until Edit. Without write access there is no Edit and the form is not rendered at all. */ ?>
        <div id="taskView">
            <?php projectTaskRenderView($mysqli, ['project_id' => $task_project_id, 'task' => $row, 'project_hidden' => $task_project_hidden]); ?>
        </div>
        <?php if ($can_write) { ?>
            <div id="taskEdit" hidden>
                <?php projectTaskRenderFields($mysqli, ['project_id' => $task_project_id, 'task' => $row, 'project_hidden' => $task_project_hidden]); ?>
            </div>
        <?php } ?>

        <?php /* Checklist, subtasks, comments, files (DB 2.6.208 / 2.6.209): their own buttons, saved as you go, separate from the form's Save */ ?>
        <?= projectTaskRenderPanels($mysqli, $ctx, ['write' => $can_write, 'user_id' => intval($session_user_id), 'is_admin' => !empty($session_is_admin), 'can_delete_file' => $can_delete || !empty($session_is_admin)]) ?>

        <?php if ($move_targets) { ?>
            <hr>
            <div class="form-group mb-0">
                <label>Move to another project</label>
                <div class="input-group">
                    <select class="form-control" name="target_project_id">
                        <option value="0">- Choose a project -</option>
                        <?php foreach ($move_targets as $p) { ?>
                            <option value="<?= intval($p['project_id']) ?>"><?= nullable_htmlentities($p['project_prefix'] . $p['project_number'] . ' ' . $p['project_name']) ?></option>
                        <?php } ?>
                    </select>
                    <button type="submit" name="move_project_task" value="1" class="btn btn-outline-secondary" formnovalidate><i class="fas fa-fw fa-arrow-right me-1"></i>Move</button>
                </div>
                <small class="text-secondary">Labels that belong to this project do not move with the task.</small>
            </div>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <div class="w-100" id="taskFooterView"><div class="d-flex flex-wrap gap-2 align-items-center w-100">
            <?php if ($can_delete) { ?>
                <button type="submit" name="delete_project_task" value="1" class="btn btn-outline-danger me-auto js-confirm-native" data-confirm-message="Delete this task? This cannot be undone." formnovalidate>
                    <i class="fas fa-trash me-2"></i>Delete
                </button>
            <?php } else { ?>
                <span class="me-auto"></span>
            <?php } ?>
            <?php if ($is_project_task && $can_write) { ?>
                <button type="submit" name="duplicate_project_task" value="1" class="btn btn-outline-secondary" formnovalidate>
                    <i class="fas fa-copy me-2"></i>Duplicate
                </button>
            <?php } ?>
            <?php if ($can_write) { ?>
                <button type="button" class="btn btn-primary text-bold" id="taskEditBtn">
                    <i class="fas fa-pen me-2"></i>Edit
                </button>
            <?php } ?>
            <button type="button" class="btn btn-light" data-bs-dismiss="modal">
                <i class="fa fa-times me-2"></i>Close
            </button>
        </div></div>
        <?php if ($can_write) { ?>
            <div class="w-100" id="taskFooterEdit" hidden><div class="d-flex flex-wrap gap-2 justify-content-end">
                <button type="submit" name="edit_project_task" value="1" class="btn btn-primary text-bold">
                    <i class="fas fa-check me-2"></i>Save
                </button>
                <button type="button" class="btn btn-light" id="taskEditCancel">
                    <i class="fa fa-times me-2"></i>Cancel
                </button>
            </div></div>
        <?php } ?>
    </div>
<?php if ($can_write) { ?>
<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
// View/Edit toggle for the task pop-up. Cancel resets the form to what was loaded.
(function () {
    var root = document.getElementById('taskEdit');
    if (!root) { return; }
    var form = root.closest('form');
    var view = document.getElementById('taskView');
    var fView = document.getElementById('taskFooterView');
    var fEdit = document.getElementById('taskFooterEdit');
    function mode(edit) {
        view.hidden = edit; root.hidden = !edit; fView.hidden = edit; fEdit.hidden = !edit;
        if (edit) {
            // Select2 boxes created while hidden have no width: size them now that they are visible
            if (window.jQuery) { window.jQuery(root).find('select.select2-hidden-accessible').each(function () { window.jQuery(this).next('.select2-container').css('width', '100%'); }); }
            var n = root.querySelector('input[name="name"]'); if (n) { n.focus(); }
        }
    }
    document.getElementById('taskEditBtn').addEventListener('click', function () { mode(true); });
    document.getElementById('taskEditCancel').addEventListener('click', function () {
        form.reset();
        if (window.jQuery) { window.jQuery(root).find('select').trigger('change.select2'); }
        mode(false);
    });
})();
</script>
<?php } ?>
</form>

<?php

require_once '../../../includes/modal_footer.php';
