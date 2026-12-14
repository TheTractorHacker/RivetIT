<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 lane D: bulk_add_ticket_project says WHICH tickets were skipped because the project is in another department (it showed a bare warning), and shows an
 * apostrophe project name once-escaped; edit_ticket_project shows the project name HTML-encoded once (it was SQL-escaped and shown with a backslash). Scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'projects', 'user_client_permissions', 'users', 'clients', 'logs'] as $t) { $db->query("DELETE FROM `$t`"); }
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r12b.test', user_type = 1, user_status = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO projects SET project_id = 5, project_name = \"O'Neil's <b>rollout</b>\", project_client_id = 1");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_prefix = 'T', ticket_number = 11, ticket_client_id = 1, ticket_subject = 'a'");
$db->query("INSERT INTO tickets SET ticket_id = 2, ticket_prefix = 'T', ticket_number = 22, ticket_client_id = 2, ticket_subject = 'b'");
$run = fn(array $post) => rtB_run('agent/post/ticket.php', [], $post, 1, true, ['tests/support/rt9_stub_ticket.php']);
$r = $run(['bulk_add_ticket_project' => 1, 'csrf_token' => 'x', 'project_id' => 5, 'ticket_ids' => [1, 2]]);
$f = $r['flashes'][0] ?? ['', ''];
dsF_ok($f[0] === 'warning' && str_contains($f[1], 'T22') && str_contains($f[1], 'does not belong to their department'), '1a: the warning names the ticket that was skipped and why (' . $f[1] . ')');
dsF_ok(!str_contains($f[1], "\\'") && str_contains($f[1], '1 Tickets added') , '1b: and the project name has no backslash (' . $f[1] . ')');
$r = $run(['edit_ticket_project' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'project' => 5]);
$f = json_encode($r['flashes'] ?? []);
dsF_ok(!str_contains($f, "\\\\'") && str_contains($f, 'Project changed to'), '2: edit_ticket_project flash has no backslash-quote (' . $f . ')');
dsF_done();
