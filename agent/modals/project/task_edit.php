<?php

require_once '../../../includes/modal_header.php';
require_once '../../../includes/project_tasks.php';
require_once '../../../includes/project_task_form.php';

$task_id = intval($_GET['id']);

// IT-RT3-TASK-ACCESS: the same department gate as the save handlers and task_detail (ticket, project and the ticket's project)
$ctx = taskEnforceAccess($mysqli, $task_id);
if (!$ctx) {
    http_response_code(404);
    exit;
}
$row = $ctx['row'];
$task_name = nullable_htmlentities($row['task_name']);
$task_project_id = $ctx['project_id'];
$task_ticket_id = intval($row['task_ticket_id']);
// A global ticket that sits in a department project: never list that project's milestones to someone who cannot open the project
$task_project_id = projectTaskVisibleProjectId($mysqli, intval($session_user_id), !empty($session_is_admin), $task_project_id);

// Generate the HTML form content using output buffering.
ob_start();
?>

<div class="modal-header bg-dark">
    <h5 class="modal-title">
        <i class="fas fa-fw fa-tasks me-2"></i>Editing Task: <strong><?php echo $task_name; ?></strong>
    </h5>
    <button type="button" class="close text-white" data-bs-dismiss="modal">
        <span>&times;</span>
    </button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="task_id" value="<?php echo $task_id; ?>">
    <div class="modal-body">
        <?php projectTaskRenderFields($mysqli, ['project_id' => $task_project_id, 'task' => $row, 'project_hidden' => projectTaskProjectHidden($mysqli, intval($session_user_id), !empty($session_is_admin), ['project_id' => intval($ctx['project_id'])])]);   // IT-RT8: judged on the task's REAL project (the id above is zeroed when it is hidden) ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="edit_project_task" class="btn btn-primary text-bold">
            <i class="fas fa-check me-2"></i>Save
        </button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">
            <i class="fa fa-times me-2"></i>Cancel
        </button>
    </div>
</form>

<?php

require_once '../../../includes/modal_footer.php';
