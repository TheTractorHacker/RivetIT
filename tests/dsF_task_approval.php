<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-99: tasks with a pending/declined approval cannot be completed server-side (scratch DB). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/task_approval_guard.php';
$db = dsF_db();
$db->query("DELETE FROM tasks"); $db->query("DELETE FROM task_approvals");
foreach ([1, 2, 3, 4] as $id) { $db->query("INSERT INTO tasks SET task_id = $id, task_name = 't$id', task_ticket_id = 50"); }
foreach ([[1, 'pending'], [2, 'declined'], [3, 'approved']] as [$t, $st]) {
    if (!$db->query("INSERT INTO task_approvals SET approval_scope = 'client', approval_type = 'any', approval_status = '$st', approval_created_by = 1, approval_url_key = 'k$t', approval_task_id = $t")) { fwrite(STDERR, $db->error . "\n"); exit(2); }
}
dsF_ok(taskApprovalBlocks($db, 1) && taskApprovalBlocks($db, 2), 'pending and declined approvals block');
dsF_ok(!taskApprovalBlocks($db, 3) && !taskApprovalBlocks($db, 4), 'approved / no approval do not block');
$db->query("UPDATE tasks SET task_completed_at = NOW() WHERE task_ticket_id = 50 AND task_completed_at IS NULL AND NOT " . TASK_APPROVAL_BLOCK_SQL);
$done = []; $r = $db->query("SELECT task_id FROM tasks WHERE task_completed_at IS NOT NULL ORDER BY 1"); while ($x = $r->fetch_row()) { $done[] = (int) $x[0]; }
dsF_ok($done === [3, 4], 'complete-all skips blocked tasks and completes the rest');
$s = (string) file_get_contents($root . '/agent/post/task.php');
dsF_ok(str_contains($s, 'taskApprovalBlocks($mysqli, $task_id)') && str_contains($s, 'TASK_APPROVAL_BLOCK_SQL'), 'complete_task and complete_all_tasks are wired');
$db->query("DELETE FROM tasks"); $db->query("DELETE FROM task_approvals");
dsF_done();
