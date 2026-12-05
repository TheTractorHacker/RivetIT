<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT9 lane A, agent handlers (scratch DB, wipes the tables it uses):
 *  1  edit_ticket on a global ticket with a stale reference (a vendor that was deleted, an asset that moved department) saves; a full form is still judged
 *  2  change_client_ticket drops the references and the project that do not belong to the new department; refuses when the project is out of reach
 *  3  approve_ticket_task: a name ending in a backslash / with \n, ticket and project-only wording and links
 *  4  client-scope approvals with no mail configured need a portal login and a ticket
 *  5  closed-ticket link: parity with the batch link, own messages */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
foreach (['tasks', 'tickets', 'projects', 'task_approvals', 'user_client_permissions', 'users', 'assets', 'locations', 'vendors', 'ticket_assets', 'notifications', 'contacts', 'clients', 'logs', 'task_label_links', 'task_labels'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("DELETE FROM modules"); $db->query("DELETE FROM user_role_permissions"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO modules SET module_id = 1, module_name = 'module_support'");
$db->query("INSERT INTO user_roles SET role_id = 1, role_name = 'adm', role_is_admin = 1"); $db->query("INSERT INTO user_roles SET role_id = 2, role_name = 'tech'");
$db->query("INSERT INTO user_role_permissions SET user_role_id = 2, module_id = 1, user_role_permission_level = 3");
$db->query("INSERT INTO users SET user_id = 1, user_name = 'adm', user_email = 'adm@r9a.test', user_type = 1, user_status = 1, user_role_id = 1");
$db->query("INSERT INTO users SET user_id = 5, user_name = 'techB', user_email = 'tb@r9a.test', user_type = 1, user_status = 1, user_role_id = 2");
$db->query("INSERT INTO users SET user_id = 6, user_name = 'techAll', user_email = 'ta@r9a.test', user_type = 1, user_status = 1, user_role_id = 2");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'"); $db->query("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 2");   // techB: department B only
$db->query("INSERT INTO assets SET asset_id = 10, asset_name = 'a-asset', asset_client_id = 1, asset_type = 'Laptop'");
$db->query("INSERT INTO locations SET location_id = 20, location_name = 'a-loc', location_client_id = 1");
$db->query("INSERT INTO vendors SET vendor_id = 30, vendor_name = 'a-vendor', vendor_client_id = 1");
$db->query("INSERT INTO projects SET project_id = 40, project_name = 'A project', project_client_id = 1, project_prefix = 'P', project_number = 1");
$db->query("INSERT INTO projects SET project_id = 41, project_name = 'B project', project_client_id = 2, project_prefix = 'P', project_number = 2");
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$pre = ['tests/support/rt9_stub_ticket.php'];
$h = 'agent/post/ticket.php';
$run = fn(array $post, int $u = 1, bool $admin = true) => rtB_run($h, [], $post, $u, $admin, $pre);

// ---- 1: edit_ticket with stale kept references
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 0, ticket_subject = 'global old', ticket_details = 'd', ticket_priority = 'Low', ticket_asset_id = 10, ticket_location_id = 20, ticket_vendor_id = 30, ticket_status = 1");
$r = $run(['edit_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'subject' => 'global new', 'priority' => 'High', 'details' => 'dd']);
dsF_ok($val("SELECT ticket_subject FROM tickets WHERE ticket_id = 1") === 'global new' && (int) $val("SELECT ticket_asset_id FROM tickets WHERE ticket_id = 1") === 10, '1a: a global ticket whose kept asset / location / vendor belong to a department is saved by the form that does not show them (it was refused and nothing saved), the references are kept (' . json_encode($r['flashes'] ?? []) . ')');
$db->query("UPDATE tickets SET ticket_client_id = 2 WHERE ticket_id = 1");
$r = $run(['edit_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 1, 'subject' => 's', 'priority' => 'High', 'details' => 'dd', 'contact_id' => 0, 'assigned_to' => 0, 'category_id' => 0, 'vendor_id' => 0, 'vendor_ticket_number' => '', 'asset_id' => 10, 'location_id' => 0]);
dsF_ok($val("SELECT ticket_subject FROM tickets WHERE ticket_id = 1") === 'global new' && str_contains(json_encode($r['flashes'] ?? []), 'asset'), '1b: the FULL form still judges what it posts: a department-A asset on a department-B ticket is refused');
$db->query("DELETE FROM tickets");

// ---- 2: change_client_ticket
$mk = fn(int $id, int $client, int $project) => $db->query("INSERT INTO tickets SET ticket_id = $id, ticket_client_id = $client, ticket_subject = 't$id', ticket_asset_id = 10, ticket_location_id = 20, ticket_vendor_id = 30, ticket_vendor_ticket_number = 'V-1', ticket_project_id = $project, ticket_status = 1");
$db->query("INSERT INTO assets SET asset_id = 11, asset_name = 'extra-a', asset_client_id = 1, asset_type = 'Laptop'");
$mk(2, 1, 40); $db->query("INSERT INTO ticket_assets SET ticket_id = 2, asset_id = 11");
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 2, 'new_client_id' => 2, 'new_contact_id' => 0]);
$row = $db->query("SELECT ticket_client_id, ticket_project_id, ticket_asset_id, ticket_location_id, ticket_vendor_id, ticket_vendor_ticket_number FROM tickets WHERE ticket_id = 2")->fetch_assoc();
dsF_ok((int) $row['ticket_client_id'] === 2 && (int) $row['ticket_project_id'] === 0 && (int) $row['ticket_asset_id'] === 0 && (int) $row['ticket_location_id'] === 0 && (int) $row['ticket_vendor_id'] === 0 && $row['ticket_vendor_ticket_number'] === null && (int) $val("SELECT COUNT(*) FROM ticket_assets WHERE ticket_id = 2") === 0, '2a: moving a ticket A -> B drops the A project, asset, location, vendor and additional assets (they stayed and froze the Edit form)');
$mk(3, 0, 40);   // a global ticket linked into department A's project; techB (B only) moves it to B
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 3, 'new_client_id' => 2, 'new_contact_id' => 0], 5, false);
dsF_ok((int) $val("SELECT ticket_project_id FROM tickets WHERE ticket_id = 3") === 40 && (int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 3") === 0, '2b: an agent who cannot reach department A cannot move a global ticket out of its project by assigning it to B (' . json_encode($r['flashes'] ?? []) . ')');
$mk(4, 0, 40);
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 4, 'new_client_id' => 2, 'new_contact_id' => 0], 6, false);
dsF_ok((int) $val("SELECT ticket_project_id FROM tickets WHERE ticket_id = 4") === 0 && (int) $val("SELECT ticket_client_id FROM tickets WHERE ticket_id = 4") === 2, '2c: an agent with access to both departments may (the link is dropped)');
$mk(5, 2, 41);
$r = $run(['change_client_ticket' => 1, 'csrf_token' => 'x', 'ticket_id' => 5, 'new_client_id' => 2, 'new_contact_id' => 0]);
dsF_ok((int) $val("SELECT ticket_project_id FROM tickets WHERE ticket_id = 5") === 41, '2d: a "move" within the same department keeps the project');
// 5: closed ticket link
$h2 = 'agent/post/project.php';
$db->query("UPDATE tickets SET ticket_number = 7005 WHERE ticket_id = 5"); $db->query("UPDATE tickets SET ticket_project_id = 41, ticket_client_id = 2, ticket_number = 7006 WHERE ticket_id = 4");
$db->query("INSERT INTO projects SET project_id = 42, project_name = 'B project 2', project_client_id = 2, project_prefix = 'P', project_number = 3");
$r = rtB_run($h2, [], ['link_closed_ticket_to_project' => 1, 'csrf_token' => 'x', 'project_id' => 42, 'ticket_number' => 7006], 1, true, $pre);
dsF_ok((int) $val("SELECT ticket_project_id FROM tickets WHERE ticket_id = 4") === 41 && str_contains(json_encode($r['flashes'] ?? []), 'already in another project'), '5a: a ticket that already sits in another project is not pulled out of it by the closed-ticket link (as link_ticket_to_project), with its own message (' . json_encode($r['flashes'] ?? []) . ')');
$db->query("DELETE FROM tickets"); $db->query("DELETE FROM ticket_assets");

// ---- 3: approve_ticket_task
$hT = 'agent/post/task.php'; $preT = ['tests/support/rtB_stub_task.php'];
$db->query("INSERT INTO tickets SET ticket_id = 8, ticket_client_id = 2, ticket_subject = 'tk', ticket_status = 1");
$db->query("INSERT INTO tasks SET task_id = 80, task_name = 'Path C:\\\\', task_ticket_id = 8");
$db->query("INSERT INTO tasks SET task_id = 81, task_name = 'proj only C:\\\\new\\\\0', task_ticket_id = 0, task_project_id = 41");
$ins = fn(int $task) => $db->query("INSERT INTO task_approvals SET approval_scope = 'internal', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'k" . random_int(1, 999999) . "', approval_task_id = $task");
$ins(80); $ap80 = $db->insert_id; $ins(81); $ap81 = $db->insert_id;
$r = rtB_run($hT, ['approve_ticket_task' => 80, 'approval_id' => $ap80, 'csrf_token' => 'x'], [], 6, false, $preT);
$n80 = $db->query("SELECT notification, notification_action FROM notifications WHERE notification_user_id = 1 ORDER BY notification_id DESC LIMIT 1")->fetch_assoc();
dsF_ok($r['outcome'] !== 'crash' && $val("SELECT approval_status FROM task_approvals WHERE approval_id = $ap80") === 'approved' && $n80 && str_contains($n80['notification'], 'ticket task Path C:') && $n80['notification_action'] === 'ticket.php?ticket_id=8', '3a: a ticket task named "Path C:\\" is approved WITHOUT a server error and the notice is written (it was HTTP 500 after the approval was saved, no notice, no log) (' . json_encode($n80) . ')');
$db->query("DELETE FROM notifications");
$r = rtB_run($hT, ['approve_ticket_task' => 81, 'approval_id' => $ap81, 'csrf_token' => 'x'], [], 6, false, $preT);
$n81 = $db->query("SELECT notification, notification_action FROM notifications WHERE notification_user_id = 1 ORDER BY notification_id DESC LIMIT 1")->fetch_assoc();
dsF_ok($n81 && str_contains($n81['notification'], 'approved task proj only C:\\new\\0') && !str_contains($n81['notification'], 'ticket') && $n81['notification_action'] === 'project_details.php?project_id=41', '3b: a project-only task approval says "approved task <name>" (name stored exactly, \\n and \\0 not interpreted) and links the project, not ticket 0 (' . json_encode($n81) . ')');

// ---- 4: client approvals with no mail
require_once dirname(__DIR__) . '/includes/project_tasks.php';
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");   // IT-RT13: a schema-only scratch DB has no settings row: the UPDATEs below would match nothing
$db->query("UPDATE settings SET config_smtp_host = '', config_smtp_provider = '' WHERE company_id = 1");
$db->query("INSERT INTO users SET user_id = 9, user_name = 'portal', user_email = 'portal@r9a.test', user_type = 2, user_status = 1");
$db->query("INSERT INTO contacts SET contact_id = 90, contact_name = 'With login', contact_email = 'wl@r9a.test', contact_client_id = 2, contact_technical = 1, contact_user_id = 9");
$db->query("INSERT INTO contacts SET contact_id = 91, contact_name = 'No login', contact_email = 'nl@r9a.test', contact_client_id = 1, contact_technical = 1");
$GLOBALS['mysqli'] = $db;
dsF_ok(taskClientApprovalReachable($db, 'technical', 2, 0, true) === true && taskClientApprovalReachable($db, 'technical', 1, 0, true) === false && taskClientApprovalReachable($db, 'technical', 2, 0, false) === false && taskClientApprovalReachable($db, 'any', 0, 90, true) === true && taskClientApprovalReachable($db, 'any', 0, 91, true) === false, '4a: with no outgoing mail an approval is reachable only through a portal login on a ticket task (project-only: never; contact without a login: never)');
$db->query("UPDATE settings SET config_smtp_host = 'smtp.example.test' WHERE company_id = 1");
dsF_ok(taskClientApprovalReachable($db, 'technical', 1, 0, true) === true && taskClientApprovalReachable($db, 'technical', 1, 0, false) === true, '4b: with mail on, a contact with a valid address is enough (unchanged)');
$db->query("UPDATE settings SET config_smtp_host = '' WHERE company_id = 1");
dsF_done();
