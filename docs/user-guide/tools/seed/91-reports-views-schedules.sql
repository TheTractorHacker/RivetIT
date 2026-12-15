-- Demo data for the "Dashboard and reports" guide pages (group 8, second seed).
--
--   * a second reporting login (a user with the built-in role "Help Desk Lead": Reporting read; Jordan Reyes is created only if nobody holds the role) so "shared by" views and
--     a second dashboard (all defaults) can be shown;
--   * Alex Morgan's dashboard: 12 widgets, some switched to bar/pie charts. the Help Desk Lead has NO saved layout, so his
--     dashboard is the default (every widget his role may read, cut at 30);
--   * saved report views (private and shared), two recipient groups, five scheduled reports (headline summary,
--     tables, CSV, PDF, recipient groups with a view each), and the administrator-approved external recipients.
--   Every address is on the reserved .example domain. Nothing here sends mail: the demo has no mail server, so the
--   "Last run" column is example data, not a live connection.
--
-- Depends on 00-core.sql (users, roles) and 90-reports.sql (tickets). Idempotent: rows are looked up by name.
-- Apply with: mysql -u root rivetit_demo --init-command="SET time_zone='-05:00'" < 91-reports-views-schedules.sql

SET NAMES utf8mb4;

-- ---- 1. Jordan Reyes, Help Desk Lead (only when nobody holds that role yet) -------------------------------------
SET @ug_lead_role := (SELECT role_id FROM user_roles WHERE role_name = 'Help Desk Lead' LIMIT 1);
INSERT INTO users (user_name, user_title, user_email, user_password, user_type, user_status, user_role_id, user_color)
SELECT 'Jordan Reyes', 'Help Desk Lead', 'jordan.reyes@summitridge.example', u.user_password, 1, 1, @ug_lead_role, '#8e44ad'
FROM users u
WHERE u.user_email = 'priya.nair@summitridge.example' AND @ug_lead_role IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM users x WHERE x.user_email = 'jordan.reyes@summitridge.example')
  AND NOT EXISTS (SELECT 1 FROM users y WHERE y.user_role_id = @ug_lead_role AND y.user_archived_at IS NULL);
INSERT INTO user_settings (user_id)
SELECT user_id FROM users WHERE user_email = 'jordan.reyes@summitridge.example'
  AND user_id NOT IN (SELECT user_id FROM user_settings);

SET @u_alex   := (SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example' LIMIT 1);
SET @u_priya  := (SELECT user_id FROM users WHERE user_email = 'priya.nair@summitridge.example' LIMIT 1);
SET @u_marcus := (SELECT user_id FROM users WHERE user_email = 'marcus.lee@summitridge.example' LIMIT 1);
-- The Help Desk Lead (Reporting read) who owns the shared views: whoever holds the role (another chapter may have created
-- one), else Alex.
SET @u_lead   := COALESCE((SELECT user_id FROM users WHERE user_role_id = @ug_lead_role AND user_status = 1 AND user_archived_at IS NULL ORDER BY user_id LIMIT 1), @u_alex);
SET @e_lead   := (SELECT user_email FROM users WHERE user_id = @u_lead);
-- Earlier runs may have filed the lead's views under Alex (no lead existed yet): move them.
UPDATE saved_reports SET saved_report_user_id = @u_lead
 WHERE saved_report_user_id = @u_alex AND @u_lead <> @u_alex
   AND saved_report_name IN ('Backlog, 26 weeks', 'Help desk monthly review', 'Network tickets, last 90 days');
UPDATE report_schedules SET schedule_owner_user_id = @u_lead, schedule_recipients = @e_lead
 WHERE schedule_owner_user_id = @u_alex AND @u_lead <> @u_alex AND schedule_report = 'technician_performance' AND schedule_format = 'csv';

-- ---- 2. Administrator-approved external recipients (only when none are set) ---------------------------------------
UPDATE settings SET config_report_schedule_allowed_recipients = 'helen.brandt@summitridge.example, raj.patel@summitridge.example'
 WHERE company_id = 1 AND (config_report_schedule_allowed_recipients IS NULL OR config_report_schedule_allowed_recipients = '');

-- ---- 3. Saved views -------------------------------------------------------------------------------------------------
SET @cat_net := (SELECT category_id FROM categories WHERE category_name = 'Network' AND category_type = 'Ticket' LIMIT 1);

INSERT INTO saved_reports (saved_report_user_id, saved_report_key, saved_report_name, saved_report_params, saved_report_shared, saved_report_updated_at)
SELECT v.uid, v.k, v.n, v.p, v.sh, NOW() FROM (
  SELECT @u_alex AS uid, 'service_desk' AS k, 'Last 90 days, high priority' AS n, '{"canned_date":"last90","f_priority":"High"}' AS p, 0 AS sh
  UNION ALL SELECT @u_alex, 'ticket_day_breakdown', 'Last 30 days, Priya''s queue', CONCAT('{"canned_date":"last30","f_tech":"', @u_priya, '"}'), 0
  UNION ALL SELECT @u_alex, 'csat', 'Customer satisfaction, last 90 days', '{"canned_date":"last90"}', 1
  UNION ALL SELECT @u_alex, 'sla_breach_aging', 'SLA misses this quarter', '{"canned_date":"thisquarter"}', 0
  UNION ALL SELECT @u_lead, 'ticket_backlog', 'Backlog, 26 weeks', '{"weeks":"26"}', 1
  UNION ALL SELECT @u_lead, 'technician_performance', 'Help desk monthly review', '{"canned_date":"lastmonth"}', 1
  UNION ALL SELECT @u_lead, 'service_desk', 'Network tickets, last 90 days', CONCAT('{"canned_date":"last90","f_category":"', COALESCE(@cat_net, 1), '"}'), 1
) v
WHERE v.uid IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM saved_reports s WHERE s.saved_report_user_id = v.uid AND s.saved_report_key = v.k AND s.saved_report_name = v.n);

-- ---- 4. Recipient groups -----------------------------------------------------------------------------------------------
INSERT INTO report_recipient_groups (group_name, group_recipients, group_created_by)
SELECT g.n, g.r, @u_alex FROM (
  SELECT 'IT team' AS n, 'alex.morgan@summitridge.example, priya.nair@summitridge.example, marcus.lee@summitridge.example' AS r
  UNION ALL SELECT 'Executives', 'helen.brandt@summitridge.example, raj.patel@summitridge.example'
) g WHERE NOT EXISTS (SELECT 1 FROM report_recipient_groups x WHERE x.group_name = g.n);

-- ---- 5. Schedules ---------------------------------------------------------------------------------------------------------
-- The first version of this demo created owner-less schedules for people who are not agents; remove those.
DELETE FROM report_schedules WHERE schedule_owner_user_id IS NULL
  AND schedule_recipients IN ('it-leads@summitridge.example, raj.patel@summitridge.example', 'helen.brandt@summitridge.example', 'raj.patel@summitridge.example');

SET @v_exec := (SELECT saved_report_id FROM saved_reports WHERE saved_report_user_id = @u_alex AND saved_report_name = 'Customer satisfaction, last 90 days' LIMIT 1);
SET @v_back := (SELECT saved_report_id FROM saved_reports WHERE saved_report_user_id = @u_lead AND saved_report_name = 'Backlog, 26 weeks' LIMIT 1);

-- schedule_format: html = headline summary, csv = download link, tables = tables in the email, pdf = PDF attached
INSERT INTO report_schedules (schedule_report, schedule_frequency, schedule_recipients, schedule_last_sent, schedule_active, schedule_created_at,
                              schedule_saved_report_id, schedule_format, schedule_owner_user_id, schedule_last_run_at, schedule_last_status)
SELECT s.r, s.f, s.rc, s.ls, s.a, s.ca, s.sv, s.fmt, s.o, s.lr, s.st FROM (
  SELECT 'service_desk' AS r, 'weekly' AS f, 'alex.morgan@summitridge.example, marcus.lee@summitridge.example' AS rc,
         UTC_TIMESTAMP() - INTERVAL 9 HOUR - INTERVAL 3 DAY AS ls, 1 AS a, UTC_TIMESTAMP() - INTERVAL 40 DAY AS ca,
         NULL AS sv, 'html' AS fmt, @u_alex AS o, NULL AS lr, NULL AS st
  UNION ALL SELECT 'csat', 'monthly', 'helen.brandt@summitridge.example',
         UTC_TIMESTAMP() - INTERVAL 9 HOUR - INTERVAL 12 DAY, 1, UTC_TIMESTAMP() - INTERVAL 75 DAY, NULL, 'html', @u_alex, NULL, NULL
  UNION ALL SELECT 'ticket_backlog', 'weekly', 'alex.morgan@summitridge.example',
         UTC_TIMESTAMP() - INTERVAL 9 HOUR - INTERVAL 2 DAY, 1, UTC_TIMESTAMP() - INTERVAL 30 DAY, NULL, 'pdf', @u_alex,
         UTC_TIMESTAMP() - INTERVAL 9 HOUR - INTERVAL 2 DAY, 'ok: queued 4 email(s)'
  UNION ALL SELECT 'sla_breach_aging', 'quarterly', CONCAT('alex.morgan@summitridge.example, ', @e_lead),
         NULL, 1, UTC_TIMESTAMP() - INTERVAL 10 DAY, NULL, 'tables', @u_alex, NULL, NULL
  UNION ALL SELECT 'technician_performance', 'monthly', @e_lead,
         UTC_TIMESTAMP() - INTERVAL 9 HOUR - INTERVAL 20 DAY, 0, UTC_TIMESTAMP() - INTERVAL 60 DAY, NULL, 'csv', @u_lead,
         UTC_TIMESTAMP() - INTERVAL 9 HOUR - INTERVAL 20 DAY, 'ok: queued 1 email(s)'
) s
WHERE s.o IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM report_schedules x WHERE x.schedule_report = s.r AND x.schedule_frequency = s.f AND x.schedule_format = s.fmt AND x.schedule_owner_user_id = s.o);

UPDATE report_schedules SET schedule_recipients = CONCAT('alex.morgan@summitridge.example, ', @e_lead)
 WHERE schedule_owner_user_id = @u_alex AND schedule_report = 'sla_breach_aging' AND schedule_format = 'tables' AND schedule_recipients LIKE '%jordan.reyes%' AND @u_lead <> @u_alex;

-- Recipient-group targets: the backlog PDF goes to the IT team (the shared "Backlog, 26 weeks" view) and to Executives
-- (the schedule's own report); the quarterly SLA tables also go to Executives.
INSERT IGNORE INTO report_schedule_targets (target_schedule_id, target_group_id, target_saved_report_id)
SELECT s.schedule_id, g.group_id, IF(g.group_name = 'IT team', @v_back, NULL)
FROM report_schedules s JOIN report_recipient_groups g ON g.group_name IN ('IT team', 'Executives')
WHERE s.schedule_report = 'ticket_backlog' AND s.schedule_format = 'pdf' AND s.schedule_owner_user_id = @u_alex;
INSERT IGNORE INTO report_schedule_targets (target_schedule_id, target_group_id, target_saved_report_id)
SELECT s.schedule_id, g.group_id, NULL
FROM report_schedules s JOIN report_recipient_groups g ON g.group_name = 'Executives'
WHERE s.schedule_report = 'sla_breach_aging' AND s.schedule_format = 'tables' AND s.schedule_owner_user_id = @u_alex;

-- ---- 6. Dashboard layouts ----------------------------------------------------------------------------------------------
-- Alex: 12 widgets. Jordan (and everybody else) keeps the default layout: no row.
INSERT INTO dashboard_layouts (layout_user_id, layout_widgets, layout_updated_at)
VALUES (@u_alex, '[{"id":"tickets_opened_today","size":"sm","hidden":false,"chart":null},{"id":"tickets_resolved_week","size":"sm","hidden":false,"chart":null},{"id":"csat","size":"sm","hidden":false,"chart":null},{"id":"tickets_by_status","size":"md","hidden":false,"chart":"bar"},{"id":"tickets_by_priority","size":"md","hidden":false,"chart":"pie"},{"id":"sla_at_risk","size":"md","hidden":false,"chart":null},{"id":"my_tickets","size":"md","hidden":false,"chart":null},{"id":"created_vs_closed","size":"lg","hidden":false,"chart":"bar"},{"id":"tickets_by_technician_open","size":"md","hidden":false,"chart":"list"},{"id":"tickets_by_category","size":"md","hidden":false,"chart":"pie"},{"id":"rmm_alerts_open","size":"md","hidden":false,"chart":"list"},{"id":"training_overdue","size":"sm","hidden":false,"chart":null}]', NOW())
ON DUPLICATE KEY UPDATE layout_widgets = VALUES(layout_widgets), layout_updated_at = NOW();
