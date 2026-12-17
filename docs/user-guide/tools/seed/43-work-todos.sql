-- Demo data for the "My to-do list" section of the Projects and tasks guide page (group: work).
-- Gives Priya Nair (technician) a private to-do list: an overdue item, items due today and tomorrow, this week and later,
-- one with no date, two starred (high priority), one on the Back Burner, a checklist, subtasks and a done item.
-- A to-do is a task with task_owner_user_id set and no project or ticket. Rows are looked up by NAME, so re-running adds nothing.
-- Depends on 00-core (users). Fictional data only.

SET @owner = (SELECT user_id FROM users WHERE user_email = 'priya.nair@summitridge.example');

INSERT INTO tasks (task_name, task_status, task_order, task_due, task_priority, task_description, task_completed_at, task_created_at, task_owner_user_id)
SELECT x.name, x.st, x.ord, IF(x.due IS NULL, NULL, CURDATE() + INTERVAL x.due DAY), x.pri, x.descr,
       IF(x.st = 'Done', NOW() - INTERVAL 1 DAY, NULL), NOW() - INTERVAL 6 DAY, @owner
FROM (
  SELECT 'Renew the SSL certificate on the VPN gateway' AS name, 'To Do' AS st, 1 AS ord, -2 AS due, 3 AS pri, 'Expires this week. CSR is on the admin share.' AS descr
  UNION ALL SELECT 'Call the copier vendor about the toner contract', 'To Do', 2, 0, 0, NULL
  UNION ALL SELECT 'Review the firewall change request', 'In Progress', 3, 0, 3, 'Compare against the change calendar before approving.'
  UNION ALL SELECT 'Order spare laptop chargers', 'To Do', 4, 1, 0, NULL
  UNION ALL SELECT 'Draft the quarterly patching summary', 'In Progress', 5, 4, 0, NULL
  UNION ALL SELECT 'Clean up stale accounts in the directory', 'Back Burner', 6, NULL, 0, 'Wait for HR to confirm the leavers list.'
  UNION ALL SELECT 'Plan the conference room display refresh', 'Back Burner', 7, 21, 0, NULL
  UNION ALL SELECT 'Label the new patch panel', 'To Do', 8, NULL, 0, NULL
  UNION ALL SELECT 'Update the on-call runbook', 'Done', 9, -1, 0, NULL
) x
WHERE @owner IS NOT NULL AND NOT EXISTS (SELECT 1 FROM tasks t WHERE t.task_owner_user_id = @owner AND t.task_name = x.name);

-- A checklist on the patching summary
INSERT INTO task_checklist_items (item_task_id, item_text, item_done, item_order, item_created_at)
SELECT t.task_id, c.txt, c.done, c.ord, NOW()
FROM (SELECT 'Pull the compliance numbers' AS txt, 1 AS done, 1 AS ord UNION ALL SELECT 'List the exceptions', 0, 2 UNION ALL SELECT 'Send to Marcus', 0, 3) c
JOIN tasks t ON t.task_owner_user_id = @owner AND t.task_name = 'Draft the quarterly patching summary'
WHERE NOT EXISTS (SELECT 1 FROM task_checklist_items i WHERE i.item_task_id = t.task_id);

-- Two subtasks on the firewall review (a subtask belongs to its parent and is private with it)
INSERT INTO tasks (task_name, task_status, task_order, task_parent_id, task_owner_user_id, task_completed_at, task_created_at)
SELECT s.name, IF(s.done, 'Done', 'To Do'), s.ord, p.task_id, @owner, IF(s.done, NOW(), NULL), NOW()
FROM (SELECT 'Read the request' AS name, 1 AS done, 1 AS ord UNION ALL SELECT 'Ask the requester for the source range', 0, 2) s
JOIN tasks p ON p.task_owner_user_id = @owner AND p.task_name = 'Review the firewall change request'
WHERE NOT EXISTS (SELECT 1 FROM tasks q WHERE q.task_parent_id = p.task_id AND q.task_name = s.name);
