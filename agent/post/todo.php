<?php

/*
 * Personal to-do list actions (agent/todo.php). Private by construction: the owner is the signed-in user, the service filters every statement on it, and
 * another person's item looks exactly like a missing one. One POST field names the action: add, update, toggle, star, delete, clear_done.
 * Text is plain text; the page escapes it on output.
 */

if (isset($_POST['todo_action'])) {

    validateCSRFToken($_POST['csrf_token']);

    require_once dirname(__DIR__, 2) . '/includes/todo_functions.php';

    $todo = rivetTodoService($mysqli);
    if ($todo === null) {
        http_response_code(403);
        flash_alert('The to-do list is not available to this account.', 'error');
        redirect('todo.php');
    }

    $owner = intval($session_user_id);
    $id = intval($_POST['todo_id'] ?? 0);
    $text = static fn (string $k): string => trim((string) ($_POST[$k] ?? ''));
    // due: '' (none), 'today', 'tomorrow' or a date; Core validates it
    $due = static function () use ($text): ?string {
        $d = strtolower($text('due_date') !== '' ? $text('due_date') : $text('due'));

        return $d === '' ? null : $d;
    };

    try {
        switch ((string) $_POST['todo_action']) {
            case 'add':
                $todo->add($owner, $text('title'), $due(), !empty($_POST['starred']), $text('notes') !== '' ? $text('notes') : null);
                break;
            case 'update':
                $changes = ['title' => $text('title'), 'notes' => $text('notes') !== '' ? $text('notes') : null, 'due' => $due(), 'starred' => !empty($_POST['starred'])];
                $todo->update($owner, $id, $changes);
                break;
            case 'toggle':
                if (!empty($_POST['done'])) {
                    $todo->complete($owner, $id);
                } else {
                    $todo->reopen($owner, $id);
                }
                break;
            case 'move':   // the Board: a card dropped on a column. Columns are by when it is due; the last one is Done.
                $to = (string) ($_POST['to'] ?? '');
                if ($to === 'done') {
                    $todo->complete($owner, $id);
                } elseif (in_array($to, ['overdue', 'today', 'tomorrow', 'week', 'none'], true)) {
                    $item = $todo->get($owner, $id);
                    if ($item->isDone()) {
                        $todo->reopen($owner, $id);
                    }
                    $base = strtotime($todo->today() . ' 12:00:00');
                    $due = match ($to) {
                        'overdue' => date('Y-m-d', strtotime('-1 day', $base)),
                        'today' => 'today',
                        'tomorrow' => 'tomorrow',
                        'week' => date('Y-m-d', strtotime('+3 days', $base)),
                        default => null,
                    };
                    $todo->update($owner, $id, ['due' => $due]);
                }
                if (!empty($_POST['ajax'])) {
                    http_response_code(204);
                    exit;
                }
                break;
            case 'star':
                $todo->setStarred($owner, $id, !empty($_POST['starred']));
                break;
            case 'delete':
                $todo->delete($owner, $id);
                break;
            case 'clear_done':
                $n = $todo->clearDone($owner);
                flash_alert($n === 1 ? 'Cleared 1 done item.' : "Cleared $n done items.");
                break;
        }
    } catch (\RivetCore\Todo\TodoNotFound) {
        http_response_code(404);
        flash_alert('That item no longer exists.', 'error');
    } catch (\RivetCore\Todo\TodoLimitReached|\InvalidArgumentException $e) {
        flash_alert(nullable_htmlentities($e->getMessage()), 'error');
    } catch (\Throwable $e) {
        error_log('todo: ' . $e->getMessage());
        flash_alert('Something went wrong. Nothing was changed.', 'error');
    }

    redirect('todo.php' . (in_array($_POST['view'] ?? '', ['list', 'board', 'calendar'], true) ? '?view=' . $_POST['view'] : ''));
}
