<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT13 lane D: changing a ticket's project (edit_ticket_project here; edit_ticket and the bulk add use the same helper) takes the OLD project's milestone and project labels
 * off the ticket's tasks; the new project's milestone and global labels stay. Scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['task_label_links', 'task_labels', 'tasks', 'tickets', 'project_milestones', 'projects', 'clients', 'users'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r13p.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$db->query("INSERT INTO projects SET project_id = 1, project_name = 'Old', project_client_id = 1"); $db->query("INSERT INTO projects SET project_id = 2, project_name = 'New', project_client_id = 1");
$db->query("INSERT INTO project_milestones SET milestone_id = 11, milestone_project_id = 1, milestone_name = 'm-old'"); $db->query("INSERT INTO project_milestones SET milestone_id = 22, milestone_project_id = 2, milestone_name = 'm-new'");
$db->query("INSERT INTO task_labels SET label_id = 31, label_name = 'old-label', label_project_id = 1"); $db->query("INSERT INTO task_labels SET label_id = 32, label_name = 'global'"); $db->query("INSERT INTO task_labels SET label_id = 33, label_name = 'new-label', label_project_id = 2");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_project_id = 1, ticket_subject = 's', ticket_details = 'd', ticket_status = 1");
$db->query("INSERT INTO tasks SET task_id = 1, task_name = 'a', task_ticket_id = 1, task_project_id = 1, task_milestone_id = 11");
$db->query("INSERT INTO tasks SET task_id = 2, task_name = 'b', task_ticket_id = 1, task_project_id = 1, task_milestone_id = 22");
foreach ([31, 32, 33] as $l) { $db->query("INSERT INTO task_label_links SET task_id = 1, label_id = $l"); }
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
putenv('RT12_LEVEL=2');
$r = rtB_run('agent/post/ticket.php', [], ['edit_ticket_project' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'project' => 2], 1, true, ['tests/support/rt12_stub_move.php']);
putenv('RT12_LEVEL');
dsF_ok((int) $val("SELECT ticket_project_id FROM tickets WHERE ticket_id = 1") === 2, '1a: the ticket moved to project New (' . ($r['outcome'] ?? '?') . ')');
dsF_ok($val("SELECT task_milestone_id FROM tasks WHERE task_id = 1") === null && (int) $val("SELECT task_milestone_id FROM tasks WHERE task_id = 2") === 22, '1b: the old project\'s milestone is cleared, the new project\'s milestone stays');
dsF_ok((int) $val("SELECT COUNT(*) FROM task_label_links WHERE label_id = 31") === 0 && (int) $val("SELECT COUNT(*) FROM task_label_links WHERE label_id = 32") === 1 && (int) $val("SELECT COUNT(*) FROM task_label_links WHERE label_id = 33") === 1, '1c: the old project\'s label goes; the global and the new project\'s labels stay');
dsF_done();
