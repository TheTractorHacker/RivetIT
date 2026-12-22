<?php

require_once "includes/inc_all.php";
require_once dirname(__DIR__) . '/includes/todo_functions.php';
require_once dirname(__DIR__) . '/includes/project_tasks.php';

// A personal list: any technician or administrator account, never a module-only login (rivetTodoCanUse()). It is nobody else's business, so there is no per-department scope.
enforceUserPermission('module_support');
if (!rivetTodoCanUse()) {
    itflow_render_denied('The to-do list is not available to this account.', 'To-do');
    return;
}

$h = static fn($v) => nullable_htmlentities((string) $v);

if (!rivetTodoAvailable($mysqli)) {
    ?>
    <div class="card"><div class="card-body text-secondary">The to-do list needs a database update. An administrator can run Administration &gt; Update to get it.</div></div>
    <?php
    require_once "../includes/footer.php";
    return;
}

$owner = intval($session_user_id);
$tasks = rivetTodoList($mysqli, $owner);
$csrf = $_SESSION['csrf_token'];
$today = date('Y-m-d');
$view = in_array($_GET['view'] ?? '', ['list', 'board', 'schedule', 'calendar'], true) ? $_GET['view'] : 'list';
$lanes = projectTaskLanes(true);

/** Which "when" group a to-do belongs to: overdue, today, tomorrow, week, later, none, or done. */
$bucket = static function (array $t) use ($today): string {
    if ($t['is_done']) {
        return 'done';
    }
    if ($t['task_due'] === null) {
        return 'none';
    }
    if ($t['task_due'] < $today) {
        return 'overdue';
    }
    if ($t['task_due'] === $today) {
        return 'today';
    }
    $days = (int) round((strtotime($t['task_due']) - strtotime($today)) / 86400);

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
$laneMeta = [
    'To Do'       => ['To do', 'fa-circle', 'secondary'],
    'In Progress' => ['In progress', 'fa-spinner', 'primary'],
    'Back Burner' => ['Back burner', 'fa-pause-circle', 'warning'],
    'Done'        => ['Done', 'fa-check-circle', 'success'],
];
/** The status column of a to-do: Done when completed, else its lane (anything unknown is To Do). */
$laneOf = static function (array $t) use ($lanes): string {
    if ($t['is_done']) {
        return 'Done';
    }
    $s = trim((string) $t['task_status']);

    return in_array($s, $lanes, true) && $s !== 'Done' ? $s : 'To Do';
};

$groups = array_fill_keys(array_keys($bucketMeta), []);
$byLane = array_fill_keys($lanes, []);
$open = 0;
foreach ($tasks as $t) {
    $groups[$bucket($t)][] = $t;
    $byLane[$laneOf($t)][] = $t;
    if (!$t['is_done']) {
        $open++;
    }
}
$starredCount = count(array_filter($tasks, static fn($t) => !$t['is_done'] && intval($t['task_priority']) >= 3));

/** One small POST button that posts a single action for one to-do. */
$actionForm = static function (int $id, string $action, array $extra, string $btnClass, string $icon, string $label) use ($csrf, $view): string {
    $f = '<form action="post.php" method="post" class="d-inline"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="view" value="' . $view . '"><input type="hidden" name="todo_action" value="' . $action . '"><input type="hidden" name="todo_id" value="' . $id . '">';
    foreach ($extra as $k => $v) {
        $f .= '<input type="hidden" name="' . $k . '" value="' . $v . '">';
    }

    return $f . '<button type="submit" class="' . $btnClass . '" title="' . $label . '" aria-label="' . $label . '" formnovalidate><i class="' . $icon . '" aria-hidden="true"></i></button></form>';
};

$dueChip = static function (array $t) use ($h, $today): string {
    if ($t['task_due'] === null) {
        return '';
    }
    $label = $t['due_state'] === 'today' ? 'Today' : date(substr($t['task_due'], 0, 4) === substr($today, 0, 4) ? 'D, M j' : 'M j, Y', strtotime($t['task_due']));
    $cls = !$t['is_done'] && $t['due_state'] === 'overdue' ? 'text-danger' : (!$t['is_done'] && $t['due_state'] === 'today' ? 'text-warning' : 'text-secondary');

    return '<span class="todo-meta small ' . $cls . '"><i class="far fa-calendar me-1" aria-hidden="true"></i>' . $h($label) . '</span>';
};

/** Small facts under a title: due date, priority (when set), subtasks 2/5, checklist 1/3. */
$metaLine = static function (array $t) use ($dueChip): string {
    $bits = [$dueChip($t)];
    $p = intval($t['task_priority']);
    if ($p > 0 && $p !== 3) {   // High is the star, shown as the star
        $m = projectTaskPriorityMeta($p);
        $bits[] = '<span class="todo-meta small" style="color:' . $m['color'] . '"><i class="fas ' . $m['icon'] . ' me-1" aria-hidden="true"></i>' . $m['name'] . '</span>';
    }
    if (intval($t['sub_total']) > 0) {
        $bits[] = '<span class="todo-meta small text-secondary" title="Subtasks done"><i class="fas fa-sitemap me-1" aria-hidden="true"></i>' . intval($t['sub_done']) . '/' . intval($t['sub_total']) . '</span>';
    }
    if (intval($t['check_total']) > 0) {
        $bits[] = '<span class="todo-meta small text-secondary" title="Checklist done"><i class="far fa-check-square me-1" aria-hidden="true"></i>' . intval($t['check_done']) . '/' . intval($t['check_total']) . '</span>';
    }
    $bits = array_filter($bits);

    return $bits ? '<div class="d-flex flex-wrap gap-2 mt-1">' . implode('', $bits) . '</div>' : '';
};

/** The link that opens the task pop-up (view first, Edit inside it). */
$openLink = static fn(array $t): string => '<a href="#" class="todo-open text-break ' . ($t['is_done'] ? 'text-decoration-line-through text-secondary' : 'text-reset fw-semibold') . '" draggable="false" data-task-id="' . intval($t['task_id']) . '">' . $h($t['task_name']) . '</a>';

$tickBtn = static function (array $t) use ($actionForm): string {
    return $actionForm(intval($t['task_id']), 'toggle', ['done' => $t['is_done'] ? 0 : 1], 'btn btn-link p-0 todo-tick ' . ($t['is_done'] ? 'text-success' : 'text-secondary'), $t['is_done'] ? 'fas fa-check-circle fa-lg' : 'far fa-circle fa-lg', $t['is_done'] ? 'Mark as not done' : 'Mark as done');
};
$starBtn = static function (array $t) use ($actionForm): string {
    $on = intval($t['task_priority']) >= 3;

    return $actionForm(intval($t['task_id']), 'star', ['starred' => $on ? 0 : 1], 'btn btn-link p-0 ' . ($on ? 'text-warning' : 'text-secondary todo-faint'), ($on ? 'fas' : 'far') . ' fa-star', $on ? 'Remove the star' : 'Star this item (high priority)');
};
$search = static fn(array $t): string => $h(strtolower($t['task_name'] . ' ' . ($t['task_description'] ?? '')));

$itemRow = static function (array $t) use ($tickBtn, $starBtn, $openLink, $metaLine, $search): string {
    return '<li class="todo-item list-group-item d-flex align-items-start gap-2" data-search="' . $search($t) . '" data-starred="' . (intval($t['task_priority']) >= 3 ? 1 : 0) . '">'
        . $tickBtn($t) . '<div class="flex-grow-1 min-w-0">' . $openLink($t) . $metaLine($t) . '</div>' . $starBtn($t) . '</li>';
};

$card = static function (array $t) use ($tickBtn, $starBtn, $openLink, $metaLine, $search): string {
    return '<div class="todo-card todo-item card mb-2" draggable="true" data-todo-id="' . intval($t['task_id']) . '" data-search="' . $search($t) . '" data-starred="' . (intval($t['task_priority']) >= 3 ? 1 : 0) . '"><div class="card-body p-2 d-flex align-items-start gap-2">'
        . $tickBtn($t) . '<div class="flex-grow-1 min-w-0">' . $openLink($t) . $metaLine($t) . '</div>' . $starBtn($t) . '</div></div>';
};

$tabs = ['list' => ['List', 'fa-list'], 'board' => ['Board', 'fa-columns'], 'schedule' => ['Schedule', 'fa-stream'], 'calendar' => ['Calendar', 'fa-calendar-alt']];
?>
<style>
.todo-faint { opacity: .45; } .todo-item:hover .todo-faint, .todo-faint:focus { opacity: 1; }
.todo-item button.btn-link { min-width: 0 !important; min-height: 0 !important; padding: 0 !important; line-height: 1.2; }
.todo-board { display: flex; gap: .75rem; overflow-x: auto; align-items: stretch; padding-bottom: .5rem; }
.todo-col { min-height: 14rem; flex: 1 1 9.5rem; min-width: 9.5rem; background: var(--bs-tertiary-bg, #f4f5f7); border-radius: .5rem; padding: .5rem; display: flex; flex-direction: column; }
.todo-col.todo-over { outline: 2px dashed var(--bs-primary, #206bc4); outline-offset: -2px; }
.todo-col-head { display: flex; align-items: center; gap: .4rem; height: 2rem; margin-bottom: .5rem; font-weight: 600; white-space: nowrap; }
.todo-col-body { flex: 1; min-height: 3rem; }
.todo-card { cursor: grab; } .todo-card.dragging { opacity: .4; }
.todo-cal { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 1px; background: var(--bs-border-color, #dee2e6); border: 1px solid var(--bs-border-color, #dee2e6); }
.todo-cal > div { background: var(--bs-body-bg, #fff); min-height: 5.5rem; padding: .25rem; font-size: .8rem; min-width: 0; }
.todo-cal .todo-cal-head { min-height: 0; text-align: center; font-weight: 600; background: var(--bs-tertiary-bg, #f4f5f7); }
.todo-cal .todo-cal-out { opacity: .45; } .todo-cal .todo-cal-today { box-shadow: inset 0 0 0 2px var(--bs-primary, #206bc4); }
.todo-cal a.todo-chip { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; border-radius: .25rem; padding: 0 .3rem; margin-top: 2px; background: var(--bs-primary-bg-subtle, #e7f0fb); text-decoration: none; }
.todo-cal a.todo-chip.todo-chip-done { text-decoration: line-through; opacity: .6; } .todo-cal a.todo-chip.todo-chip-late { background: var(--bs-danger-bg-subtle, #fbe9e7); }
.todo-quick .btn { white-space: nowrap; } .todo-group .badge, .todo-col-head .badge { line-height: 1.1; }
@media (max-width: 767.98px) { .todo-cal > div { min-height: 3.5rem; } .todo-col { flex: 0 0 85%; } }
</style>

<div class="card">
    <div class="card-header py-2 d-flex flex-wrap align-items-center gap-2">
        <h3 class="card-title mb-0"><i class="fas fa-fw fa-check-double mr-2"></i>My to-do list</h3>
        <span class="small text-secondary"><?= $open ?> open<?= $groups['overdue'] ? ' &middot; <span class="text-danger">' . count($groups['overdue']) . ' overdue</span>' : '' ?><?= $groups['today'] ? ' &middot; ' . count($groups['today']) . ' today' : '' ?> &middot; only you can see this list</span>
        <div class="ms-auto d-flex flex-wrap gap-2 align-items-center">
            <div class="btn-group btn-group-sm" role="group" aria-label="View">
                <?php foreach ($tabs as $k => [$label, $icon]) { ?>
                    <a href="todo.php?view=<?= $k ?>" class="btn btn-outline-primary<?= $view === $k ? ' active' : '' ?>"<?= $view === $k ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?> me-1" aria-hidden="true"></i><?= $label ?></a>
                <?php } ?>
            </div>
        </div>
    </div>
    <div class="card-body">
        <form action="post.php" method="post" autocomplete="off" class="row g-2 align-items-center mb-3" id="todoAdd">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="view" value="<?= $view ?>">
            <input type="hidden" name="todo_action" value="add">
            <input type="hidden" name="due" id="todoAddDue" value="">
            <div class="col-12 col-lg"><input type="text" class="form-control" name="title" maxlength="255" required placeholder="Add a to-do&hellip;" aria-label="New to-do"></div>
            <div class="col-12 col-md-auto">
                <div class="btn-group todo-quick" role="group" aria-label="Due">
                    <button type="button" class="btn btn-outline-secondary active" data-due="">No date</button>
                    <button type="button" class="btn btn-outline-secondary" data-due="today">Today</button>
                    <button type="button" class="btn btn-outline-secondary" data-due="tomorrow">Tomorrow</button>
                </div>
            </div>
            <div class="col-6 col-md-auto"><input type="date" class="form-control" name="due_date" id="todoAddDate" aria-label="Or pick a date" title="Or pick a date"></div>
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
            <?php if (!$tasks) { ?>
                <p class="text-secondary mb-0">Nothing to do. Add something above.</p>
            <?php } ?>
            <?php foreach ($groups as $key => $items) {
                if (!$items) { continue; }
                [$label, $icon, $color] = $bucketMeta[$key];
                $isDoneGroup = $key === 'done';
                ?>
                <section class="todo-group mb-3">
                    <?php if ($isDoneGroup) { ?><details><summary class="mb-2 d-flex align-items-center gap-2" style="cursor:pointer"><?php } else { ?><div class="mb-1 d-flex align-items-center gap-2"><?php } ?>
                        <span class="fw-semibold text-<?= $color ?>"><i class="fas <?= $icon ?> me-1" aria-hidden="true"></i><?= $label ?></span> <span class="badge text-bg-light border"><?= count($items) ?></span>
                    <?php if ($isDoneGroup) { ?></summary><?php } else { ?></div><?php } ?>
                    <ul class="list-group list-group-flush border-top">
                        <?php foreach ($items as $t) { echo $itemRow($t); } ?>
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

        <?php } elseif ($view === 'board' || $view === 'schedule') { ?>
            <p class="small text-secondary"><?= $view === 'board' ? 'Drag a card to another column to change its status, or up and down to reorder it. Dropping on Done completes it.' : 'Drag a card to a column to change when it is due. Dropping on Done completes it.' ?></p>
            <div class="todo-board" id="todoBoard" data-action="<?= $view === 'board' ? 'lane' : 'move' ?>">
                <?php if ($view === 'board') {
                    foreach ($lanes as $lane) {
                        [$label, $icon, $color] = $laneMeta[$lane]; ?>
                        <div class="todo-col" data-to="<?= $h($lane) ?>">
                            <div class="todo-col-head text-<?= $color ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i><?= $h($label) ?> <span class="badge text-bg-light border"><?= count($byLane[$lane]) ?></span></div>
                            <div class="todo-col-body"><?php foreach ($byLane[$lane] as $t) { echo $card($t); } ?></div>
                        </div>
                    <?php }
                } else {
                    foreach (['overdue', 'today', 'tomorrow', 'week', 'none', 'done'] as $key) {
                        [$label, $icon, $color] = $bucketMeta[$key];
                        $items = $groups[$key];
                        if ($key === 'week') { $items = array_merge($items, $groups['later']); $label = 'Later'; } ?>
                        <div class="todo-col" data-to="<?= $key ?>">
                            <div class="todo-col-head text-<?= $color ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i><?= $h($label) ?> <span class="badge text-bg-light border"><?= count($items) ?></span></div>
                            <div class="todo-col-body"><?php foreach ($items as $t) { echo $card($t); } ?></div>
                        </div>
                    <?php }
                } ?>
            </div>

        <?php } else {
            $ym = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['m'] ?? '')) ? $_GET['m'] : substr($today, 0, 7);
            $first = strtotime($ym . '-01');
            if ($first === false) { $first = strtotime(substr($today, 0, 7) . '-01'); $ym = substr($today, 0, 7); }
            $prev = date('Y-m', strtotime('-1 month', $first));
            $next = date('Y-m', strtotime('+1 month', $first));
            $gridStart = strtotime('-' . (int) date('w', $first) . ' days', $first);
            $byDay = [];
            foreach ($tasks as $t) {
                if ($t['task_due'] !== null) { $byDay[$t['task_due']][] = $t; }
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
                    $ts = strtotime("+$n days", $gridStart);
                    if ($n >= 35 && date('Y-m', $ts) !== $ym) { break; }
                    $ds = date('Y-m-d', $ts);
                    $cls = (date('Y-m', $ts) !== $ym ? ' todo-cal-out' : '') . ($ds === $today ? ' todo-cal-today' : '');
                    ?>
                    <div class="<?= trim($cls) ?>"><div class="text-secondary"><?= (int) date('j', $ts) ?></div>
                        <?php foreach ($byDay[$ds] ?? [] as $t) {
                            $c = 'todo-chip' . ($t['is_done'] ? ' todo-chip-done' : '') . (!$t['is_done'] && $t['due_state'] === 'overdue' ? ' todo-chip-late' : '');
                            echo '<a href="#" class="todo-open ' . $c . '" title="' . $h($t['task_name']) . '" data-task-id="' . intval($t['task_id']) . '">' . $h($t['task_name']) . '</a>';
                        } ?>
                    </div>
                <?php } ?>
            </div>
        <?php } ?>
    </div>
</div>

<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
(function () {
    // Open a to-do in the task pop-up (view first; Edit inside it), the same pop-up as a project task. Reload when it closes so the lists stay current.
    document.addEventListener('click', function (e) {
        var a = e.target.closest('.todo-open');
        if (!a) { return; }
        e.preventDefault();
        window.openAjaxModal('modals/project/task_detail.php?id=' + a.dataset.taskId, 'lg', { onHidden: function () { location.reload(); } });
    });

    // Quick due buttons: one of None / Today / Tomorrow, or a picked date (the date wins)
    var due = document.getElementById('todoAddDue'), date = document.getElementById('todoAddDate');
    document.querySelectorAll('.todo-quick [data-due]').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('.todo-quick .btn').forEach(function (x) { x.classList.remove('active'); });
            b.classList.add('active'); due.value = b.dataset.due; date.value = '';
        });
    });
    date.addEventListener('input', function () { if (date.value) { document.querySelectorAll('.todo-quick .btn').forEach(function (x) { x.classList.remove('active'); }); due.value = ''; } });

    // Search and starred-only filter (List, Board and Schedule)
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

    // Board and Schedule: drag a card onto a column (Board also keeps the position inside the column)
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
            e.preventDefault(); e.dataTransfer.dropEffect = 'move';
            board.querySelectorAll('.todo-over').forEach(function (x) { x.classList.remove('todo-over'); }); col.classList.add('todo-over');
        });
        board.addEventListener('drop', function (e) {
            var col = e.target.closest('.todo-col'); if (!col || !dragId) { return; }
            e.preventDefault();
            var pos = 0;
            col.querySelectorAll('.todo-card').forEach(function (c) {
                if (c.dataset.todoId === dragId) { return; }
                var r = c.getBoundingClientRect();
                if (e.clientY > r.top + r.height / 2) { pos++; }
            });
            var f = document.createElement('form'); f.method = 'post'; f.action = 'post.php';
            [['csrf_token', <?= jsonForScript($csrf) ?>], ['view', <?= jsonForScript($view) ?>], ['todo_action', board.dataset.action], ['todo_id', dragId], ['to', col.dataset.to], ['pos', pos]].forEach(function (p) {
                var i = document.createElement('input'); i.type = 'hidden'; i.name = p[0]; i.value = p[1]; f.appendChild(i);
            });
            document.body.appendChild(f); f.submit();
        });
    }
})();
</script>

<?php
require_once "../includes/footer.php";
