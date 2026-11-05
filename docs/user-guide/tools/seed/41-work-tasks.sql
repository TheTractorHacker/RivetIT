-- Demo data for the "Projects and tasks" guide page (group: work).
-- Adds the new project-task features to the projects created by 40-work.sql:
--   priorities, a card colour, descriptions, labels (one for every project, one for a single project),
--   extra assignees, checklists, subtasks, comments, a reminder, a repeating task, and one attached file row
--   (the file itself is written by 42-work-task-file.php).
-- Also adds two small projects so the health strip on the project list shows an overdue, an at-risk and a
-- no-due-date project next to the on-track ones.
--
-- Parents are looked up by NAME, never by numeric id; every insert is guarded, so re-running adds nothing.
-- Depends on 00-core (users) and 40-work.sql (projects and tasks). Fictional data only.

SET @mgr_marcus = (SELECT user_id FROM users WHERE user_email = 'marcus.lee@summitridge.example');
SET @mgr_priya  = (SELECT user_id FROM users WHERE user_email = 'priya.nair@summitridge.example');
SET @mgr_alex   = (SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example');

-- ---- 1. Two more projects (project numbers come from the app counter, like the app does) ---------
UPDATE settings SET config_project_next_number = LAST_INSERT_ID(config_project_next_number) + 1
 WHERE company_id = 1 AND NOT EXISTS (SELECT 1 FROM projects WHERE project_name = 'Warehouse Scanner Replacement');
INSERT INTO projects (project_prefix, project_number, project_name, project_description, project_due, project_manager,
                      project_created_at, project_completed_at, project_archived_at, project_client_id, project_start, project_estimated_hours)
SELECT (SELECT config_project_prefix FROM settings WHERE company_id = 1), LAST_INSERT_ID(), 'Warehouse Scanner Replacement',
       'Swap the handheld barcode scanners on the loading dock before the peak season.',
       CURDATE() + INTERVAL 4 DAY, COALESCE(@mgr_marcus, 0), NOW() - INTERVAL 20 DAY, NULL, NULL,
       COALESCE((SELECT client_id FROM clients WHERE client_name = 'Warehouse & Logistics'), 0), CURDATE() - INTERVAL 20 DAY, 30
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM projects WHERE project_name = 'Warehouse Scanner Replacement');

UPDATE settings SET config_project_next_number = LAST_INSERT_ID(config_project_next_number) + 1
 WHERE company_id = 1 AND NOT EXISTS (SELECT 1 FROM projects WHERE project_name = 'Guest Wi-Fi Captive Portal');
INSERT INTO projects (project_prefix, project_number, project_name, project_description, project_due, project_manager,
                      project_created_at, project_completed_at, project_archived_at, project_client_id, project_start, project_estimated_hours)
SELECT (SELECT config_project_prefix FROM settings WHERE company_id = 1), LAST_INSERT_ID(), 'Guest Wi-Fi Captive Portal',
       'A branded sign-in page for visitors on the guest network.',
       CURDATE() - INTERVAL 6 DAY, COALESCE(@mgr_priya, 0), NOW() - INTERVAL 45 DAY, NULL, NULL,
       COALESCE((SELECT client_id FROM clients WHERE client_name = 'Executive Office'), 0), CURDATE() - INTERVAL 45 DAY, 16
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM projects WHERE project_name = 'Guest Wi-Fi Captive Portal');

-- Tasks for the two new projects (a few open ones so the health badges have something to count)
INSERT INTO tasks (task_name, task_status, task_order, task_completion_estimate, task_created_at, task_project_id, task_assigned_to, task_start, task_due, task_progress)
SELECT x.name, x.st, x.ord, x.est, NOW() - INTERVAL 15 DAY, p.project_id, x.who, CURDATE() - INTERVAL 14 DAY, CURDATE() + INTERVAL x.due DAY, x.prog
FROM (
  SELECT 'Warehouse Scanner Replacement' AS pname, 'Pair the new scanners with the warehouse app' AS name, 'To Do' AS st, 1 AS ord, 60 AS est, @mgr_marcus AS who, 2 AS due, 0 AS prog
  UNION ALL SELECT 'Warehouse Scanner Replacement', 'Label and hand out the scanners', 'To Do', 2, 45, @mgr_marcus, 3, 0
  UNION ALL SELECT 'Warehouse Scanner Replacement', 'Collect and wipe the old scanners', 'To Do', 3, 45, @mgr_priya, 4, 0
  UNION ALL SELECT 'Guest Wi-Fi Captive Portal', 'Draft the portal page text', 'In Progress', 1, 60, @mgr_priya, -8, 40
  UNION ALL SELECT 'Guest Wi-Fi Captive Portal', 'Test the portal on phones', 'To Do', 2, 45, @mgr_priya, -6, 0
) x
JOIN projects p ON p.project_name = x.pname
WHERE NOT EXISTS (SELECT 1 FROM tasks t WHERE t.task_project_id = p.project_id AND t.task_name = x.name);

-- ---- 2. Labels ----------------------------------------------------------------------------------------
INSERT INTO task_labels (label_name, label_color, label_project_id)
SELECT 'Hardware', '#206bc4', NULL FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM task_labels WHERE label_name = 'Hardware' AND label_project_id IS NULL);
INSERT INTO task_labels (label_name, label_color, label_project_id)
SELECT 'Needs vendor', '#f76707', NULL FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM task_labels WHERE label_name = 'Needs vendor' AND label_project_id IS NULL);
INSERT INTO task_labels (label_name, label_color, label_project_id)
SELECT 'Plant floor', '#2fb344', p.project_id FROM projects p
WHERE p.project_name = 'Plant Floor Wi-Fi Upgrade'
  AND NOT EXISTS (SELECT 1 FROM task_labels l WHERE l.label_name = 'Plant floor' AND l.label_project_id = p.project_id);

-- ---- 3. Priority, description, colour, reminder and repeat on existing tasks ---------------------------
UPDATE tasks t JOIN projects p ON p.project_id = t.task_project_id AND p.project_name = 'Plant Floor Wi-Fi Upgrade'
   SET t.task_priority = 4, t.task_description = 'The cable run must be finished before the access points can be powered. Use the approved Cat6A cable and keep every run under 90 m.\nCheck the conduit on the east wall first: it was blocked during the survey.'
 WHERE t.task_name = 'Run cabling to the new mounting points';
UPDATE tasks t JOIN projects p ON p.project_id = t.task_project_id AND p.project_name = 'Plant Floor Wi-Fi Upgrade'
   SET t.task_priority = 3, t.task_color = '#f59f00',
       t.task_description = 'Mount each access point on the marked bracket, connect it to the PoE switch and note the port number in the asset record.',
       t.task_reminder_at = CONCAT(CURDATE() + INTERVAL 1 DAY, ' 09:00:00')
 WHERE t.task_name = 'Mount and power the access points';
UPDATE tasks t JOIN projects p ON p.project_id = t.task_project_id AND p.project_name = 'Plant Floor Wi-Fi Upgrade'
   SET t.task_priority = 2, t.task_description = 'Create the scanner SSID on VLAN 40 with WPA2-Enterprise and push it to every access point.'
 WHERE t.task_name = 'Configure SSID and VLAN for scanners';
UPDATE tasks t JOIN projects p ON p.project_id = t.task_project_id AND p.project_name = 'Plant Floor Wi-Fi Upgrade'
   SET t.task_priority = 3
 WHERE t.task_name = 'Test roaming with the handheld scanners';
UPDATE tasks t JOIN projects p ON p.project_id = t.task_project_id AND p.project_name = 'Plant Floor Wi-Fi Upgrade'
   SET t.task_priority = 1
 WHERE t.task_name = 'Update the plant network diagram';
UPDATE tasks t JOIN projects p ON p.project_id = t.task_project_id AND p.project_name = 'Plant Floor Wi-Fi Upgrade'
   SET t.task_priority = 4, t.task_description = 'Waiting for the vendor to send the licence key. Chase them if it has not arrived by Friday.'
 WHERE t.task_name = 'Activate the controller licence';

-- A repeating task: new, so it shows the repeat icon and the "every month" setting
INSERT INTO tasks (task_name, task_status, task_order, task_completion_estimate, task_created_at, task_project_id, task_assigned_to, task_start, task_due, task_progress,
                   task_priority, task_description, task_repeat_interval, task_repeat_unit)
SELECT 'Check access point firmware', 'To Do', 20, 30, NOW() - INTERVAL 3 DAY, p.project_id, @mgr_priya, CURDATE(), CURDATE() + INTERVAL 14 DAY, 0,
       1, 'Compare the firmware version on every access point with the latest approved release.', 1, 'month'
FROM projects p WHERE p.project_name = 'Plant Floor Wi-Fi Upgrade'
  AND NOT EXISTS (SELECT 1 FROM tasks t WHERE t.task_project_id = p.project_id AND t.task_name = 'Check access point firmware');

-- ---- 4. Labels on tasks ---------------------------------------------------------------------------------
INSERT IGNORE INTO task_label_links (task_id, label_id)
SELECT t.task_id, l.label_id
FROM (
  SELECT 'Run cabling to the new mounting points' AS tname, 'Hardware' AS lname
  UNION ALL SELECT 'Run cabling to the new mounting points', 'Plant floor'
  UNION ALL SELECT 'Mount and power the access points', 'Hardware'
  UNION ALL SELECT 'Mount and power the access points', 'Plant floor'
  UNION ALL SELECT 'Activate the controller licence', 'Needs vendor'
  UNION ALL SELECT 'Configure SSID and VLAN for scanners', 'Plant floor'
  UNION ALL SELECT 'Choose access point model and controller', 'Hardware'
) x
JOIN projects p ON p.project_name = 'Plant Floor Wi-Fi Upgrade'
JOIN tasks t ON t.task_project_id = p.project_id AND t.task_name = x.tname
JOIN task_labels l ON l.label_name = x.lname AND (l.label_project_id IS NULL OR l.label_project_id = p.project_id);

-- ---- 5. Extra assignees ---------------------------------------------------------------------------------
INSERT IGNORE INTO task_assignees (task_id, user_id)
SELECT t.task_id, u.user_id
FROM (
  SELECT 'Mount and power the access points' AS tname, 'marcus.lee@summitridge.example' AS email
  UNION ALL SELECT 'Mount and power the access points', 'alex.morgan@summitridge.example'
  UNION ALL SELECT 'Run cabling to the new mounting points', 'marcus.lee@summitridge.example'
) x
JOIN projects p ON p.project_name = 'Plant Floor Wi-Fi Upgrade'
JOIN tasks t ON t.task_project_id = p.project_id AND t.task_name = x.tname
JOIN users u ON u.user_email = x.email;

-- ---- 6. Checklists ----------------------------------------------------------------------------------------
INSERT INTO task_checklist_items (item_task_id, item_text, item_done, item_order, item_done_at)
SELECT t.task_id, x.txt, x.done, x.ord, IF(x.done = 1, NOW() - INTERVAL 1 DAY, NULL)
FROM (
  SELECT 'Mount and power the access points' AS tname, 'Collect brackets and mounting screws from stores' AS txt, 1 AS done, 1 AS ord
  UNION ALL SELECT 'Mount and power the access points', 'Mount access points 1 to 4 (west wall)', 1, 2
  UNION ALL SELECT 'Mount and power the access points', 'Mount access points 5 to 8 (east wall)', 0, 3
  UNION ALL SELECT 'Mount and power the access points', 'Connect each access point to its PoE port', 0, 4
  UNION ALL SELECT 'Mount and power the access points', 'Photograph each installation for the record', 0, 5
  UNION ALL SELECT 'Run cabling to the new mounting points', 'Check the conduit on the east wall', 1, 1
  UNION ALL SELECT 'Run cabling to the new mounting points', 'Pull cable for the west wall', 0, 2
  UNION ALL SELECT 'Run cabling to the new mounting points', 'Pull cable for the east wall', 0, 3
  UNION ALL SELECT 'Run cabling to the new mounting points', 'Label both ends of every cable', 0, 4
) x
JOIN projects p ON p.project_name = 'Plant Floor Wi-Fi Upgrade'
JOIN tasks t ON t.task_project_id = p.project_id AND t.task_name = x.tname
WHERE NOT EXISTS (SELECT 1 FROM task_checklist_items c WHERE c.item_task_id = t.task_id AND c.item_text = x.txt);

-- ---- 7. Subtasks (one level) -------------------------------------------------------------------------------
INSERT INTO tasks (task_name, task_status, task_order, task_project_id, task_milestone_id, task_parent_id, task_completed_at, task_progress)
SELECT x.name, IF(x.done = 1, 'Done', 'To Do'), x.ord, par.task_project_id, par.task_milestone_id, par.task_id,
       IF(x.done = 1, NOW() - INTERVAL 1 DAY, NULL), IF(x.done = 1, 100, 0)
FROM (
  SELECT 'Test roaming with the handheld scanners' AS pname, 'Walk the loading dock with a scanner' AS name, 1 AS ord, 0 AS done
  UNION ALL SELECT 'Test roaming with the handheld scanners', 'Walk the packing line with a scanner', 2, 0
  UNION ALL SELECT 'Test roaming with the handheld scanners', 'Record the signal strength at each door', 3, 0
  UNION ALL SELECT 'Mount and power the access points', 'Order extra mounting brackets', 1, 1
) x
JOIN projects p ON p.project_name = 'Plant Floor Wi-Fi Upgrade'
JOIN tasks par ON par.task_project_id = p.project_id AND par.task_name = x.pname AND par.task_parent_id IS NULL
WHERE NOT EXISTS (SELECT 1 FROM tasks s WHERE s.task_parent_id = par.task_id AND s.task_name = x.name);

-- ---- 8. Comments --------------------------------------------------------------------------------------------
INSERT INTO task_comments (comment_task_id, comment_user_id, comment_body, comment_created_at)
SELECT t.task_id, u.user_id, x.body, NOW() - INTERVAL x.ago HOUR
FROM (
  SELECT 'Mount and power the access points' AS tname, 'marcus.lee@summitridge.example' AS email, 'West wall is done. The east wall brackets arrive Thursday, so I will finish then.' AS body, 30 AS ago
  UNION ALL SELECT 'Mount and power the access points', 'priya.nair@summitridge.example', 'Thanks. Please add the PoE port numbers to the checklist item as you go.', 20
  UNION ALL SELECT 'Run cabling to the new mounting points', 'alex.morgan@summitridge.example', 'The plant manager has approved weekend access if we need it.', 8
) x
JOIN projects p ON p.project_name = 'Plant Floor Wi-Fi Upgrade'
JOIN tasks t ON t.task_project_id = p.project_id AND t.task_name = x.tname
JOIN users u ON u.user_email = x.email
WHERE NOT EXISTS (SELECT 1 FROM task_comments c WHERE c.comment_task_id = t.task_id AND c.comment_body = x.body);

-- ---- 9. One attached file (the bytes are written by 42-work-task-file.php) --------------------------------
INSERT INTO task_attachments (attachment_task_id, attachment_name, attachment_reference, attachment_size, attachment_mime, attachment_uploaded_by)
SELECT t.task_id, 'ap-placement-plan.txt', 'a11ce5d0c0de00000000000000000000000f10e1', 412, 'text/plain', @mgr_marcus
FROM projects p JOIN tasks t ON t.task_project_id = p.project_id AND t.task_name = 'Mount and power the access points'
WHERE p.project_name = 'Plant Floor Wi-Fi Upgrade'
  AND NOT EXISTS (SELECT 1 FROM task_attachments a WHERE a.attachment_task_id = t.task_id AND a.attachment_name = 'ap-placement-plan.txt');
