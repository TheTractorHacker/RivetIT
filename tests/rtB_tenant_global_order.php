<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-TENANT-8: install-wide ordering (ticket status columns, template order) is not writable by any Tickets-Modify agent (scratch DB).
 * The real handler blocks are cut out of agent/ajax.php and run in a child process. */
require __DIR__ . '/rtB_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
foreach (['ticket_statuses', 'task_templates', 'project_template_ticket_templates'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO ticket_statuses SET ticket_status_id = 1, ticket_status_name = 'Open', ticket_status_order = 1");
$db->query("INSERT INTO task_templates SET task_template_id = 1, task_template_name = 't', task_template_ticket_template_id = 7, task_template_order = 1");
$db->query("INSERT INTO project_template_ticket_templates SET project_template_id = 3, ticket_template_id = 4, ticket_template_order = 1");
$q = fn(string $s) => (int) $db->query($s)->fetch_row()[0];
$pos = [['status_id' => 1, 'status_kanban' => 9]];
$kan = rtB_handler_block($root . '/agent/ajax.php', "if (isset(\$_POST['update_kanban_status_position']))");
$tpl = rtB_handler_block($root . '/agent/ajax.php', "if (isset(\$_POST['update_task_templates_order']))");
$prj = rtB_handler_block($root . '/agent/ajax.php', "if (isset(\$_POST['update_project_template_ticket_order']))");
$K = fn(bool $admin, int $moving) => rtB_run_code($kan, ['update_kanban_status_position' => 1, 'csrf_token' => 'x', 'positions' => $pos], [], ['session_is_admin' => $admin, 'config_ticket_moving_columns' => $moving]);
$K(false, 0);
dsF_ok($q("SELECT ticket_status_order FROM ticket_statuses WHERE ticket_status_id = 1") === 1, 'T8: an agent cannot reorder status columns while "move columns" is off');
$K(false, 1);
dsF_ok($q("SELECT ticket_status_order FROM ticket_statuses WHERE ticket_status_id = 1") === 9, 'T8: with the admin setting on, the board drag still saves (technician drag-and-drop unchanged)');
$db->query("UPDATE ticket_statuses SET ticket_status_order = 1"); $K(true, 0);
dsF_ok($q("SELECT ticket_status_order FROM ticket_statuses WHERE ticket_status_id = 1") === 9, 'T8: an administrator can always reorder');
$T = fn(bool $admin) => rtB_run_code($tpl, ['update_task_templates_order' => 1, 'csrf_token' => 'x', 'ticket_template_id' => 7, 'positions' => [['id' => 1, 'order' => 5]]], [], ['session_is_admin' => $admin]);
$T(false);
dsF_ok($q("SELECT task_template_order FROM task_templates WHERE task_template_id = 1") === 1, 'T8: an agent cannot reorder task templates');
$T(true);
dsF_ok($q("SELECT task_template_order FROM task_templates WHERE task_template_id = 1") === 5, 'T8: an administrator can reorder task templates');
$P = fn(bool $admin) => rtB_run_code($prj, ['update_project_template_ticket_order' => 1, 'csrf_token' => 'x', 'project_template_id' => 3, 'positions' => [['id' => 4, 'order' => 8]]], [], ['session_is_admin' => $admin]);
$P(false);
dsF_ok($q("SELECT ticket_template_order FROM project_template_ticket_templates WHERE project_template_id = 3") === 1, 'T8: an agent cannot reorder project-template tickets');
$P(true);
dsF_ok($q("SELECT ticket_template_order FROM project_template_ticket_templates WHERE project_template_id = 3") === 8, 'T8: an administrator can reorder project-template tickets');
foreach (['ticket_statuses', 'task_templates', 'project_template_ticket_templates'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
