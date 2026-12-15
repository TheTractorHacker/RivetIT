<?php

require_once "includes/inc_all.php";
require_once dirname(__DIR__) . '/includes/todo_functions.php';

// A personal list: any technician or administrator account, never a module-only login (rivetTodoCanUse()). It is nobody else's business, so there is no per-department scope.
enforceUserPermission('module_support');
if (!rivetTodoCanUse()) {
    itflow_render_denied('The to-do list is not available to this account.', 'To-do');
    return;
}

$todo = rivetTodoService($mysqli);
$h = static fn($v) => nullable_htmlentities((string) $v);

if ($todo === null) {
    ?>
    <div class="card"><div class="card-body text-secondary">The to-do list needs the latest RivetCore and database update. An administrator can run Administration &gt; Update to get it.</div></div>
    <?php
    require_once "../includes/footer.php";
    return;
}

$owner = intval($session_user_id);
$open = $todo->open($owner);
$done = $todo->done($owner);
$csrf = $_SESSION['csrf_token'];

/** One small POST button (a checkbox, a star, a delete) that posts a single action for one item. */
$actionForm = static function (int $id, string $action, array $extra, string $btnClass, string $icon, string $label, string $confirm = '') use ($csrf): string {
    $f = '<form action="post.php" method="post" class="d-inline"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="todo_action" value="' . $action . '"><input type="hidden" name="todo_id" value="' . $id . '">';
    foreach ($extra as $k => $v) {
        $f .= '<input type="hidden" name="' . $k . '" value="' . $v . '">';
    }

    return $f . '<button type="submit" class="' . $btnClass . ($confirm !== '' ? ' js-confirm-native' : '') . '" title="' . $label . '" aria-label="' . $label . '"' . ($confirm !== '' ? ' data-confirm-message="' . $confirm . '"' : '') . ' formnovalidate><i class="' . $icon . '" aria-hidden="true"></i></button></form>';
};

$dueChip = static function ($i) use ($h): string {
    if ($i->dueDate === null) {
        return '';
    }
    $label = $i->dueState === 'today' ? 'Today' : date('M j', strtotime($i->dueDate));
    $cls = $i->dueState === 'overdue' ? 'text-bg-danger' : ($i->dueState === 'today' ? 'text-bg-warning' : 'text-bg-light border');

    return '<span class="badge ' . $cls . ' ms-2">' . ($i->dueState === 'overdue' ? 'Overdue &middot; ' : '') . $h($label) . '</span>';
};

$itemRow = static function ($i) use ($actionForm, $dueChip, $h, $csrf): string {
    $id = (int) $i->id;
    $isDone = $i->isDone();
    $tick = $actionForm($id, 'toggle', $isDone ? ['done' => 0] : ['done' => 1], 'btn btn-link p-0 me-2 ' . ($isDone ? 'text-success' : 'text-secondary'), $isDone ? 'fas fa-check-circle fa-lg' : 'far fa-circle fa-lg', $isDone ? 'Mark as not done' : 'Mark as done');
    $star = $actionForm($id, 'star', ['starred' => $i->starred ? 0 : 1], 'btn btn-link p-0 ms-2 ' . ($i->starred ? 'text-warning' : 'text-secondary'), ($i->starred ? 'fas' : 'far') . ' fa-star', $i->starred ? 'Remove the star' : 'Star this item');
    $del = $actionForm($id, 'delete', [], 'btn btn-link p-0 ms-2 text-danger', 'fas fa-trash-alt', 'Delete this item', 'Delete this item?');
    $title = '<span class="' . ($isDone ? 'text-decoration-line-through text-secondary' : 'fw-semibold') . '">' . $h($i->title) . '</span>';
    $notes = $i->notes !== null && $i->notes !== '' ? '<div class="small text-secondary ms-4 ps-2" style="white-space:pre-wrap">' . $h($i->notes) . '</div>' : '';
    $dueVal = $i->dueDate ?? '';
    $edit = '<details class="ms-4 ps-2 mt-1"><summary class="small text-secondary" style="cursor:pointer">Edit</summary>'
        . '<form action="post.php" method="post" class="row g-2 mt-1"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="todo_action" value="update"><input type="hidden" name="todo_id" value="' . $id . '">'
        . '<div class="col-12 col-md-6"><input type="text" class="form-control form-control-sm" name="title" maxlength="500" required value="' . $h($i->title) . '" aria-label="Title"></div>'
        . '<div class="col-6 col-md-3"><input type="date" class="form-control form-control-sm" name="due" value="' . $h($dueVal) . '" aria-label="Due date"></div>'
        . '<div class="col-6 col-md-3 d-flex align-items-center"><div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="starred" value="1" id="st' . $id . '"' . ($i->starred ? ' checked' : '') . '><label class="form-check-label small" for="st' . $id . '">Star</label></div></div>'
        . '<div class="col-12"><textarea class="form-control form-control-sm" name="notes" rows="2" maxlength="5000" placeholder="Notes" aria-label="Notes">' . $h($i->notes ?? '') . '</textarea></div>'
        . '<div class="col-12"><button type="submit" class="btn btn-sm btn-primary">Save</button></div></form></details>';

    return '<li class="list-group-item"><div class="d-flex align-items-center">' . $tick . '<div class="me-auto min-w-0 text-break">' . $title . $dueChip($i) . '</div>' . $star . $del . '</div>' . $notes . $edit . '</li>';
};
?>

<div class="card">
    <div class="card-header py-2">
        <h3 class="card-title"><i class="fas fa-fw fa-check-double mr-2"></i>My to-do list</h3>
        <div class="card-tools small text-secondary">Only you can see this list.</div>
    </div>
    <div class="card-body">
        <form action="post.php" method="post" autocomplete="off" class="row g-2 align-items-center mb-3">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="todo_action" value="add">
            <div class="col-12 col-md"><input type="text" class="form-control" name="title" maxlength="500" required placeholder="Add a to-do&hellip;" aria-label="New to-do"></div>
            <div class="col-6 col-md-auto">
                <select class="form-select" name="due" aria-label="Due">
                    <option value="">No date</option>
                    <option value="today">Today</option>
                    <option value="tomorrow">Tomorrow</option>
                </select>
            </div>
            <div class="col-6 col-md-auto"><input type="date" class="form-control" name="due_date" aria-label="Or pick a date" title="Or pick a date (used instead of the choice on the left)"></div>
            <div class="col-auto"><div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="starred" value="1" id="newstar"><label class="form-check-label" for="newstar">Star</label></div></div>
            <div class="col-auto"><button type="submit" class="btn btn-primary"><i class="fas fa-plus mr-2"></i>Add</button></div>
        </form>

        <?php if (!$open) { ?>
            <p class="text-secondary mb-0">Nothing to do. Add something above.</p>
        <?php } else { ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($open as $i) { echo $itemRow($i); } ?>
            </ul>
        <?php } ?>

        <?php if ($done) { ?>
            <details class="mt-4">
                <summary class="text-secondary" style="cursor:pointer">Done (<?= count($done) ?>)</summary>
                <ul class="list-group list-group-flush mt-2">
                    <?php foreach ($done as $i) { echo $itemRow($i); } ?>
                </ul>
                <form action="post.php" method="post" class="mt-2">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="todo_action" value="clear_done">
                    <button type="submit" class="btn btn-sm btn-outline-secondary js-confirm-native" data-confirm-message="Clear all done items?" formnovalidate><i class="fas fa-broom mr-2"></i>Clear done</button>
                </form>
            </details>
        <?php } ?>
    </div>
</div>

<?php
require_once "../includes/footer.php";
