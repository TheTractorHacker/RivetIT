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
$today = $todo->today();
$view = in_array($_GET['view'] ?? '', ['list', 'board', 'calendar'], true) ? $_GET['view'] : 'list';

/** Which "when" group an item belongs to: overdue, today, tomorrow, week (the next days), later, none, or done. */
$bucket = static function ($i) use ($today): string {
    if ($i->isDone()) {
        return 'done';
    }
    if ($i->dueDate === null) {
        return 'none';
    }
    if ($i->dueDate < $today) {
        return 'overdue';
    }
    if ($i->dueDate === $today) {
        return 'today';
    }
    $days = (int) round((strtotime($i->dueDate) - strtotime($today)) / 86400);

    return $days === 1 ? 'tomorrow' : ($days <= 7 ? 'week' : 'later');
};
$bucketMeta = [
    'overdue'  => ['Overdue', 'fa-exclamation-circle', 'danger'],
    'today'    => ['Today', 'fa-sun', 'warning'],
    'tomorrow' => ['Tomorrow', 'fa-calendar-day', 'primary'],
    'week'     => ['This week', 'fa-calendar-week', 'info'],
    'later'    => ['Later', 'fa-calendar-alt', 'secondary'],
    'none'     => ['No date', 'fa-inbox', 'secondary'],
    'done'     => ['Done', 'fa-check-circle', 'success'],
];

$groups = array_fill_keys(array_keys($bucketMeta), []);
foreach ($open as $i) {
    $groups[$bucket($i)][] = $i;
}
$groups['done'] = $done;
$starredCount = count(array_filter($open, static fn($i) => $i->starred));

/** One small POST button that posts a single action for one item. */
$actionForm = static function (int $id, string $action, array $extra, string $btnClass, string $icon, string $label) use ($csrf, $view): string {
    $f = '<form action="post.php" method="post" class="d-inline"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="view" value="' . $view . '"><input type="hidden" name="todo_action" value="' . $action . '"><input type="hidden" name="todo_id" value="' . $id . '">';
    foreach ($extra as $k => $v) {
        $f .= '<input type="hidden" name="' . $k . '" value="' . $v . '">';
    }

    return $f . '<button type="submit" class="' . $btnClass . '" title="' . $label . '" aria-label="' . $label . '" formnovalidate><i class="' . $icon . '" aria-hidden="true"></i></button></form>';
};

$dueChip = static function ($i) use ($h, $today): string {
    if ($i->dueDate === null) {
        return '';
    }
    $label = $i->dueState === 'today' ? 'Today' : date(substr($i->dueDate, 0, 4) === substr($today, 0, 4) ? 'D, M j' : 'M j, Y', strtotime($i->dueDate));
    $cls = $i->dueState === 'overdue' ? 'text-danger' : ($i->dueState === 'today' ? 'text-warning' : 'text-secondary');

    return '<span class="todo-due small ' . $cls . '"><i class="far fa-calendar me-1" aria-hidden="true"></i>' . $h($label) . '</span>';
};

/** The attributes the edit pop-up reads from the item that opened it. */
$editAttrs = static fn($i): string => ' data-todo-id="' . (int) $i->id . '" data-todo-title="' . htmlspecialchars($i->title, ENT_QUOTES) . '" data-todo-notes="' . htmlspecialchars((string) $i->notes, ENT_QUOTES) . '" data-todo-due="' . $h($i->dueDate ?? '') . '" data-todo-starred="' . ($i->starred ? 1 : 0) . '"';

$itemRow = static function ($i) use ($actionForm, $dueChip, $h, $editAttrs): string {
    $id = (int) $i->id;
    $isDone = $i->isDone();
    $tick = $actionForm($id, 'toggle', ['done' => $isDone ? 0 : 1], 'btn btn-link p-0 todo-tick ' . ($isDone ? 'text-success' : 'text-secondary'), $isDone ? 'fas fa-check-circle fa-lg' : 'far fa-circle fa-lg', $isDone ? 'Mark as not done' : 'Mark as done');
    $star = $actionForm($id, 'star', ['starred' => $i->starred ? 0 : 1], 'btn btn-link p-0 ' . ($i->starred ? 'text-warning' : 'text-secondary todo-faint'), ($i->starred ? 'fas' : 'far') . ' fa-star', $i->starred ? 'Remove the star' : 'Star this item');
    $notes = $i->notes !== null && $i->notes !== '' ? '<div class="small text-secondary todo-notes">' . $h($i->notes) . '</div>' : '';

    return '<li class="todo-item list-group-item d-flex align-items-start gap-2" data-search="' . $h(strtolower($i->title . ' ' . ($i->notes ?? ''))) . '" data-starred="' . ($i->starred ? 1 : 0) . '">'
        . $tick
        . '<div class="flex-grow-1 min-w-0"><a href="#" class="todo-open text-reset text-break ' . ($isDone ? 'text-decoration-line-through text-secondary' : 'fw-semibold') . '"' . $editAttrs($i) . '>' . $h($i->title) . '</a>'
        . ($i->dueDate !== null ? '<div>' . $dueChip($i) . '</div>' : '') . $notes . '</div>'
        . $star
        . '<a href="#" class="todo-open text-secondary todo-faint" aria-label="Edit"' . $editAttrs($i) . '><i class="fas fa-pen" aria-hidden="true"></i></a>'
        . '</li>';
};

$card = static function ($i) use ($actionForm, $dueChip, $h, $editAttrs): string {
    $id = (int) $i->id;
    $isDone = $i->isDone();
    $tick = $actionForm($id, 'toggle', ['done' => $isDone ? 0 : 1], 'btn btn-link p-0 ' . ($isDone ? 'text-success' : 'text-secondary'), $isDone ? 'fas fa-check-circle' : 'far fa-circle', $isDone ? 'Mark as not done' : 'Mark as done');
    $star = $actionForm($id, 'star', ['starred' => $i->starred ? 0 : 1], 'btn btn-link p-0 ' . ($i->starred ? 'text-warning' : 'text-secondary todo-faint'), ($i->starred ? 'fas' : 'far') . ' fa-star', $i->starred ? 'Remove the star' : 'Star this item');
    $notes = $i->notes !== null && $i->notes !== '' ? '<div class="small text-secondary todo-notes">' . $h(mb_strimwidth($i->notes, 0, 120, '…')) . '</div>' : '';

    return '<div class="todo-card todo-item card mb-2" draggable="true" data-todo-id="' . $id . '" data-search="' . $h(strtolower($i->title . ' ' . ($i->notes ?? ''))) . '" data-starred="' . ($i->starred ? 1 : 0) . '"><div class="card-body p-2 d-flex align-items-start gap-2">'
        . $tick . '<div class="flex-grow-1 min-w-0"><a href="#" draggable="false" class="todo-open text-reset text-break ' . ($isDone ? 'text-decoration-line-through text-secondary' : 'fw-semibold') . '"' . $editAttrs($i) . '>' . $h($i->title) . '</a>'
        . ($i->dueDate !== null ? '<div>' . $dueChip($i) . '</div>' : '') . $notes . '</div>' . $star . '</div></div>';
};

$tabs = ['list' => ['List', 'fa-list'], 'board' => ['Board', 'fa-columns'], 'calendar' => ['Calendar', 'fa-calendar-alt']];
?>
<style>
.todo-faint { opacity: .45; } .todo-item:hover .todo-faint, .todo-faint:focus { opacity: 1; }
.todo-notes { white-space: pre-wrap; max-height: 3.2em; overflow: hidden; }
.todo-board { display: flex; gap: .75rem; overflow-x: auto; align-items: stretch; padding-bottom: .5rem; }
.todo-col { min-height: 14rem; flex: 1 1 9.5rem; min-width: 9.5rem; background: var(--bs-tertiary-bg, #f4f5f7); border-radius: .5rem; padding: .5rem; }
.todo-col.todo-over { outline: 2px dashed var(--bs-primary, #206bc4); outline-offset: -2px; }
.todo-col-body { min-height: 3rem; }
.todo-item button.btn-link { min-width: 0 !important; min-height: 0 !important; padding: 0 !important; line-height: 1.2; }
.todo-card { cursor: grab; } .todo-card.dragging { opacity: .4; }
.todo-cal { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 1px; background: var(--bs-border-color, #dee2e6); border: 1px solid var(--bs-border-color, #dee2e6); }
.todo-cal > div { background: var(--bs-body-bg, #fff); min-height: 5.5rem; padding: .25rem; font-size: .8rem; min-width: 0; }
.todo-cal .todo-cal-head { min-height: 0; text-align: center; font-weight: 600; background: var(--bs-tertiary-bg, #f4f5f7); }
.todo-cal .todo-cal-out { opacity: .45; } .todo-cal .todo-cal-today { box-shadow: inset 0 0 0 2px var(--bs-primary, #206bc4); }
.todo-cal a.todo-chip { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; border-radius: .25rem; padding: 0 .3rem; margin-top: 2px; background: var(--bs-primary-bg-subtle, #e7f0fb); text-decoration: none; }
.todo-cal a.todo-chip.todo-chip-done { text-decoration: line-through; opacity: .6; } .todo-cal a.todo-chip.todo-chip-late { background: var(--bs-danger-bg-subtle, #fbe9e7); }
@media (max-width: 767.98px) { .todo-cal > div { min-height: 3.5rem; } .todo-col { flex: 0 0 85%; } }
</style>

<div class="card">
    <div class="card-header py-2 d-flex flex-wrap align-items-center gap-2">
        <h3 class="card-title mb-0"><i class="fas fa-fw fa-check-double mr-2"></i>My to-do list</h3>
        <span class="small text-secondary"><?= count($open) ?> open<?= $groups['overdue'] ? ' &middot; <span class="text-danger">' . count($groups['overdue']) . ' overdue</span>' : '' ?><?= $groups['today'] ? ' &middot; ' . count($groups['today']) . ' today' : '' ?> &middot; only you can see this list</span>
        <div class="ms-auto d-flex flex-wrap gap-2 align-items-center">
            <div class="btn-group btn-group-sm" role="group" aria-label="View">
                <?php foreach ($tabs as $k => [$label, $icon]) { ?>
                    <a href="todo.php?view=<?= $k ?>" class="btn btn-outline-primary<?= $view === $k ? ' active' : '' ?>"<?= $view === $k ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?> me-1" aria-hidden="true"></i><?= $label ?></a>
                <?php } ?>
            </div>
        </div>
    </div>
    <div class="card-body">
        <form action="post.php" method="post" autocomplete="off" class="row g-2 align-items-center mb-3">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="view" value="<?= $view ?>">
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

        <?php if ($view !== 'calendar') { ?>
        <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
            <input type="search" class="form-control form-control-sm" id="todoSearch" style="max-width:18rem" placeholder="Search your to-dos" aria-label="Search your to-dos">
            <div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" id="todoStarOnly"><label class="form-check-label small" for="todoStarOnly">Starred only (<?= $starredCount ?>)</label></div>
        </div>
        <?php } ?>

        <?php if ($view === 'list') { ?>
            <?php if (!$open && !$done) { ?>
                <p class="text-secondary mb-0">Nothing to do. Add something above.</p>
            <?php } ?>
            <?php foreach ($groups as $key => $items) {
                if (!$items) { continue; }
                [$label, $icon, $color] = $bucketMeta[$key];
                $isDoneGroup = $key === 'done';
                ?>
                <section class="todo-group mb-3">
                    <?php if ($isDoneGroup) { ?><details><summary class="mb-2" style="cursor:pointer"><?php } else { ?><div class="mb-1"><?php } ?>
                        <span class="fw-semibold text-<?= $color ?>"><i class="fas <?= $icon ?> me-1" aria-hidden="true"></i><?= $label ?></span> <span class="badge text-bg-light border"><?= count($items) ?></span>
                    <?php if ($isDoneGroup) { ?></summary><?php } else { ?></div><?php } ?>
                    <ul class="list-group list-group-flush border-top">
                        <?php foreach ($items as $i) { echo $itemRow($i); } ?>
                    </ul>
                    <?php if ($isDoneGroup) { ?>
                        <form action="post.php" method="post" class="mt-2">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="view" value="<?= $view ?>">
                            <input type="hidden" name="todo_action" value="clear_done">
                            <button type="submit" class="btn btn-sm btn-outline-secondary js-confirm-native" data-confirm-message="Clear all done items?" formnovalidate><i class="fas fa-broom mr-2"></i>Clear done</button>
                        </form></details>
                    <?php } ?>
                </section>
            <?php } ?>

        <?php } elseif ($view === 'board') { ?>
            <p class="small text-secondary">Drag a card to a column to change when it is due. Dropping on Done completes it.</p>
            <div class="todo-board" id="todoBoard">
                <?php foreach (['overdue', 'today', 'tomorrow', 'week', 'none', 'done'] as $key) {
                    [$label, $icon, $color] = $bucketMeta[$key];
                    $items = $groups[$key];
                    if ($key === 'week') { $items = array_merge($items, $groups['later']); $label = 'Later this week and beyond'; }
                    ?>
                    <div class="todo-col" data-to="<?= $key ?>">
                        <div class="fw-semibold mb-2 text-<?= $color ?>"><i class="fas <?= $icon ?> me-1" aria-hidden="true"></i><?= $h($label) ?> <span class="badge text-bg-light border"><?= count($items) ?></span></div>
                        <div class="todo-col-body"><?php foreach ($items as $i) { echo $card($i); } ?></div>
                    </div>
                <?php } ?>
            </div>

        <?php } else {
            $ym = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['m'] ?? '')) ? $_GET['m'] : substr($today, 0, 7);
            $first = strtotime($ym . '-01');
            if ($first === false) { $first = strtotime(substr($today, 0, 7) . '-01'); $ym = substr($today, 0, 7); }
            $prev = date('Y-m', strtotime('-1 month', $first));
            $next = date('Y-m', strtotime('+1 month', $first));
            $gridStart = strtotime('-' . (int) date('w', $first) . ' days', $first);
            $byDay = [];
            foreach (array_merge($open, $done) as $i) {
                if ($i->dueDate !== null) { $byDay[$i->dueDate][] = $i; }
            }
            ?>
            <div class="d-flex align-items-center gap-2 mb-2">
                <a class="btn btn-sm btn-outline-secondary" href="todo.php?view=calendar&amp;m=<?= $prev ?>" aria-label="Previous month"><i class="fas fa-chevron-left"></i></a>
                <strong><?= date('F Y', $first) ?></strong>
                <a class="btn btn-sm btn-outline-secondary" href="todo.php?view=calendar&amp;m=<?= $next ?>" aria-label="Next month"><i class="fas fa-chevron-right"></i></a>
                <a class="btn btn-sm btn-link" href="todo.php?view=calendar">Today</a>
                <?php if ($groups['none']) { ?><span class="small text-secondary ms-auto"><?= count($groups['none']) ?> with no date are not shown here</span><?php } ?>
            </div>
            <div class="todo-cal">
                <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $d) { echo '<div class="todo-cal-head">' . $d . '</div>'; } ?>
                <?php for ($n = 0; $n < 42; $n++) {
                    $t = strtotime("+$n days", $gridStart);
                    if ($n >= 35 && date('Y-m', $t) !== $ym) { break; }
                    $ds = date('Y-m-d', $t);
                    $cls = (date('Y-m', $t) !== $ym ? ' todo-cal-out' : '') . ($ds === $today ? ' todo-cal-today' : '');
                    ?>
                    <div class="<?= trim($cls) ?>"><div class="text-secondary"><?= (int) date('j', $t) ?></div>
                        <?php foreach ($byDay[$ds] ?? [] as $i) {
                            $c = 'todo-chip' . ($i->isDone() ? ' todo-chip-done' : '') . ($i->dueState === 'overdue' ? ' todo-chip-late' : '');
                            echo '<a href="#" class="todo-open ' . $c . '" title="' . $h($i->title) . '"' . $editAttrs($i) . '>' . $h($i->title) . '</a>';
                        } ?>
                    </div>
                <?php } ?>
            </div>
        <?php } ?>
    </div>
</div>

<div class="modal fade" id="todoModal" tabindex="-1" aria-labelledby="todoModalTitle" aria-hidden="true">
    <div class="modal-dialog"><div class="modal-content">
        <form action="post.php" method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="view" value="<?= $view ?>">
            <input type="hidden" name="todo_action" value="update">
            <input type="hidden" name="todo_id" id="todoEditId" value="">
            <div class="modal-header"><h5 class="modal-title" id="todoModalTitle">Edit to-do</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <div class="mb-3"><label class="form-label" for="todoEditTitle">Title</label><input type="text" class="form-control" id="todoEditTitle" name="title" maxlength="500" required></div>
                <div class="row g-2 mb-3">
                    <div class="col-7"><label class="form-label" for="todoEditDue">Due date</label><input type="date" class="form-control" id="todoEditDue" name="due"></div>
                    <div class="col-5 d-flex align-items-end"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="starred" value="1" id="todoEditStar"><label class="form-check-label" for="todoEditStar">Star</label></div></div>
                </div>
                <div class="mb-0"><label class="form-label" for="todoEditNotes">Notes</label><textarea class="form-control" id="todoEditNotes" name="notes" rows="4" maxlength="5000"></textarea></div>
            </div>
            <div class="modal-footer">
                <button type="submit" name="todo_action" value="delete" class="btn btn-outline-danger me-auto js-confirm-native" data-confirm-message="Delete this item?" formnovalidate><i class="fas fa-trash-alt me-1"></i>Delete</button>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-check me-1"></i>Save</button>
            </div>
        </form>
    </div></div>
</div>

<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
(function () {
    var modalEl = document.getElementById('todoModal');
    document.addEventListener('click', function (e) {
        var a = e.target.closest('.todo-open');
        if (!a || !window.bootstrap) { return; }
        e.preventDefault();
        document.getElementById('todoEditId').value = a.dataset.todoId;
        document.getElementById('todoEditTitle').value = a.dataset.todoTitle || '';
        document.getElementById('todoEditNotes').value = a.dataset.todoNotes || '';
        document.getElementById('todoEditDue').value = a.dataset.todoDue || '';
        document.getElementById('todoEditStar').checked = a.dataset.todoStarred === '1';
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    });
    modalEl.addEventListener('shown.bs.modal', function () { document.getElementById('todoEditTitle').focus(); });

    // Search and starred-only filter (List and Board)
    var q = document.getElementById('todoSearch'), s = document.getElementById('todoStarOnly');
    function filter() {
        var term = q ? q.value.trim().toLowerCase() : '', star = s && s.checked;
        document.querySelectorAll('.todo-item').forEach(function (el) {
            var hide = (term && (el.dataset.search || '').indexOf(term) < 0) || (star && el.dataset.starred !== '1');
            el.classList.toggle('d-none', !!hide);
        });
    }
    if (q) { q.addEventListener('input', filter); }
    if (s) { s.addEventListener('change', filter); }

    // Board: drag a card onto a column
    var board = document.getElementById('todoBoard');
    if (board) {
        var dragId = null;
        board.addEventListener('dragstart', function (e) {
            var c = e.target.closest('.todo-card'); if (!c) { return; }
            dragId = c.dataset.todoId; c.classList.add('dragging');
            e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', dragId);
        });
        board.addEventListener('dragend', function (e) {
            var c = e.target.closest('.todo-card'); if (c) { c.classList.remove('dragging'); }
            board.querySelectorAll('.todo-over').forEach(function (x) { x.classList.remove('todo-over'); });
        });
        board.addEventListener('dragover', function (e) {
            var col = e.target.closest('.todo-col'); if (!col || !dragId) { return; }
            e.preventDefault(); e.dataTransfer.dropEffect = 'move'; board.querySelectorAll('.todo-over').forEach(function (x) { x.classList.remove('todo-over'); }); col.classList.add('todo-over');
        });
        board.addEventListener('drop', function (e) {
            var col = e.target.closest('.todo-col'); if (!col || !dragId) { return; }
            e.preventDefault();
            var f = document.createElement('form'); f.method = 'post'; f.action = 'post.php';
            [['csrf_token', <?= json_encode($csrf) ?>], ['view', 'board'], ['todo_action', 'move'], ['todo_id', dragId], ['to', col.dataset.to]].forEach(function (p) {
                var i = document.createElement('input'); i.type = 'hidden'; i.name = p[0]; i.value = p[1]; f.appendChild(i);
            });
            document.body.appendChild(f); f.submit();
        });
    }
})();
</script>

<?php
require_once "../includes/footer.php";
