<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane D: agent/post/task.php add_ticket_task_approver ("Ask again"). (1) a level-2 technician cannot replace a customer's PENDING client approval (a level-3 action) and send
 * the replacement to a recipient he chose; he may still add one when none of that type is pending, and internal approvals are unaffected. (2) level 3 supersedes it, and the old row is
 * deleted only together with the insert of the new one: concurrent re-asks never leave zero approvals. (3) the audit row keeps a backslash in the task name. Scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'task_approvals', 'user_client_permissions', 'users', 'contacts', 'clients', 'logs', 'projects', 'companies'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r14d.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO companies SET company_id = 1, company_name = 'Co'");
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_smtp_host = 'smtp.example.test', config_smtp_provider = '' WHERE company_id = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO contacts SET contact_id = 101, contact_name = 'Pat', contact_email = 'pat@r14d.test', contact_client_id = 1");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_contact_id = 101, ticket_prefix = 'T', ticket_number = 7, ticket_subject = 'S', ticket_details = 'd', ticket_status = 1, ticket_url_key = 'guestkey1'");
$db->query("INSERT INTO tasks SET task_id = 1, task_name = 'Copy C:\\\\new share', task_ticket_id = 1");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$post = ['add_ticket_task_approver' => 1, 'csrf_token' => 'x', 'task_id' => 1, 'approval_scope' => 'client', 'approval_type' => 'any', 'recipients_confirm' => 1];
$run = function (array $p, int $level, string $handler = 'agent/post/task.php'): array {
    putenv("RT12_LEVEL=$level");
    $r = rtB_run($handler, [], $p, 1, true, ['tests/support/rt14_stub_task.php']);
    putenv('RT12_LEVEL');
    return $r;
};
$handler = getenv('RT14_HANDLER') ?: 'agent/post/task.php';   // a "before" copy of the handler can be tested the same way
$pending = fn() => (int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_task_id = 1 AND approval_scope = 'client' AND approval_type = 'any' AND approval_status = 'pending'");
// 1: none pending: level 2 may add one
$r = $run($post, 2, $handler);
dsF_ok($pending() === 0, '1a: (IT-RT16) level 2 cannot ask a client approval at all, even when none is pending');
$r = $run($post, 3, $handler);
dsF_ok($pending() === 1, '1b: level 3 adds a client approval when none is pending');
$orig = (int) $val("SELECT approval_id FROM task_approvals WHERE approval_task_id = 1");
// 2: pending exists: level 2 is refused, the customer's approval stays untouched, nothing new is mailed
$r = $run($post, 2, $handler);
dsF_ok($pending() === 1 && (int) $val("SELECT approval_id FROM task_approvals WHERE approval_task_id = 1") === $orig, '2a: level 2 re-ask: the customer\'s pending approval is NOT deleted or replaced');
dsF_ok(count($r['mails'] ?? []) === 0, '2b: and no replacement e-mail goes out (' . count($r['mails'] ?? []) . ' mails)');
dsF_ok(str_contains(json_encode($r['flashes'] ?? []), 'level-3'), '2c: the agent is told why (' . substr(json_encode($r['flashes'] ?? []), 0, 140) . ')');
dsF_ok(str_contains(json_encode($r['logs'] ?? []), 'without the level-3 permission'), '2d: the refused attempt is audited');
// 3: level 3 supersedes; audit row keeps the backslash of the task name
$r = $run($post, 3, $handler);
$now = (int) $val("SELECT approval_id FROM task_approvals WHERE approval_task_id = 1");
dsF_ok($pending() === 1 && $now !== $orig && $now > $orig, '3a: level 3 replaces the pending approval (one pending, new id)');
dsF_ok(count($r['mails'] ?? []) === 1, '3b: and the replacement is mailed');
$l = ''; foreach ($r['logs'] ?? [] as $lg) { if (str_contains($lg[3], 'superseded')) { $l = $lg[3]; } }
dsF_ok(str_contains($l, 'Copy C:\\new share'), '3c: the supersede audit row keeps the backslash in the task name (' . $l . ')');
// 4: internal approvals: level 2 adds one (no supersede rule applies to them)
$r = $run(['approval_scope' => 'internal', 'approval_type' => 'any'] + $post, 2, $handler);
dsF_ok((int) $val("SELECT COUNT(*) FROM task_approvals WHERE approval_scope = 'internal'") === 1, '4: level 2 may still add an internal approval');
// 5: concurrent re-asks at level 3: never zero, exactly one pending left, every round
$ok = true; $detail = [];
for ($round = 0; $round < 6; $round++) {
    $procs = [];
    for ($i = 0; $i < 6; $i++) {
        $root = dirname(__DIR__);
        $p = proc_open([PHP_BINARY, '-d', 'mysqli.default_socket=' . rtB_db_socket(), $root . '/tests/support/rtB_runner.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, ['RT12_LEVEL' => '3'] + getenv());
        fwrite($pipes[0], json_encode(['handler' => $handler, 'get' => [], 'post' => $post, 'user_id' => 1, 'is_admin' => true, 'preload' => ['tests/support/rt14_stub_task.php']])); fclose($pipes[0]);
        $procs[] = [$p, $pipes];
    }
    foreach ($procs as [$p, $pipes]) { stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($p); }
    $n = $pending(); $detail[] = $n;
    if ($n !== 1) { $ok = false; }
}
dsF_ok($ok, '5: six concurrent re-asks x 6 rounds: exactly one pending approval each round (' . implode(',', $detail) . ')');
dsF_done();
