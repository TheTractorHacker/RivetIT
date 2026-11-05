-- Demo data for the Service Desk guide, part 2 (pages 10-13): saved ticket views and a default view, worksheets and outtake
-- forms on tickets, the HR requests inbox. Everything is fictional; addresses use the reserved .example domain.
-- Run AFTER 00-core.sql, 15-organization (workflow templates) and 30-service-desk.sql:
--   mysql -u root rivetit_demo --init-command="SET time_zone='-06:00'" < docs/user-guide/tools/seed/31-service-desk-views-and-forms.sql
--
-- Idempotent: every insert is guarded by a natural key (view name + owner, ticket + template, request type + person).
-- Tickets are looked up by SUBJECT, users by e-mail, categories by name; no numeric id is hard-coded.
SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------------------------
-- 0. Company clock (US daylight-saving rules for America/Chicago), same trick as 30-service-desk.sql
-- ---------------------------------------------------------------------------------------------
SET @sd_company_tz := (SELECT config_timezone FROM settings WHERE company_id = 1 LIMIT 1);
SET @sd_year := YEAR(UTC_TIMESTAMP());
SET @sd_mar1 := DATE(CONCAT(@sd_year, '-03-01'));
SET @sd_dst_start := DATE_ADD(@sd_mar1, INTERVAL ((8 - DAYOFWEEK(@sd_mar1)) % 7 + 7) DAY);
SET @sd_nov1 := DATE(CONCAT(@sd_year, '-11-01'));
SET @sd_dst_end := DATE_ADD(@sd_nov1, INTERVAL ((8 - DAYOFWEEK(@sd_nov1)) % 7) DAY);
SET @sd_is_dst := (UTC_TIMESTAMP() >= TIMESTAMP(@sd_dst_start, '08:00:00') AND UTC_TIMESTAMP() < TIMESTAMP(@sd_dst_end, '07:00:00'));
SET @sd_offset := CASE WHEN @sd_company_tz = 'America/Chicago' THEN IF(@sd_is_dst, '-05:00', '-06:00') ELSE '+00:00' END;
SET time_zone = @sd_offset;

SET @u_alex  := (SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example' LIMIT 1);
SET @u_priya := (SELECT user_id FROM users WHERE user_email = 'priya.nair@summitridge.example' LIMIT 1);
SET @u_marcus := (SELECT user_id FROM users WHERE user_email = 'marcus.lee@summitridge.example' LIMIT 1);

-- ---------------------------------------------------------------------------------------------
-- 1. Saved ticket views (the five built-in shared views already exist; add personal ones, one shared one, and a default)
-- ---------------------------------------------------------------------------------------------
SET @board_plant := (SELECT category_id FROM categories WHERE category_type = 'Ticket' AND category_name = 'Hardware' AND category_parent = 0 LIMIT 1);
SET @st_hold := (SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_name = 'On Hold' LIMIT 1);
SET @st_vendor := (SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_name = 'Waiting on Vendor' LIMIT 1);

-- Alex: two personal views
INSERT INTO ticket_saved_views (ticket_saved_view_name, ticket_saved_view_icon, ticket_saved_view_query, ticket_saved_view_user_id, ticket_saved_view_order)
SELECT 'High priority, open', 'fa-fire', 'priority[0]=High&status=Open', @u_alex, 10
WHERE @u_alex IS NOT NULL AND NOT EXISTS (SELECT 1 FROM ticket_saved_views v WHERE v.ticket_saved_view_name = 'High priority, open' AND v.ticket_saved_view_user_id = @u_alex AND v.ticket_saved_view_archived_at IS NULL);

INSERT INTO ticket_saved_views (ticket_saved_view_name, ticket_saved_view_icon, ticket_saved_view_query, ticket_saved_view_user_id, ticket_saved_view_order)
SELECT 'Waiting on someone else', 'fa-hourglass-half', CONCAT('status[0]=', @st_hold, '&status[1]=', @st_vendor), @u_alex, 11
WHERE @u_alex IS NOT NULL AND @st_hold IS NOT NULL AND @st_vendor IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ticket_saved_views v WHERE v.ticket_saved_view_name = 'Waiting on someone else' AND v.ticket_saved_view_user_id = @u_alex AND v.ticket_saved_view_archived_at IS NULL);

-- Priya: one personal view (the Hardware board), which is also her default
INSERT INTO ticket_saved_views (ticket_saved_view_name, ticket_saved_view_icon, ticket_saved_view_query, ticket_saved_view_user_id, ticket_saved_view_order)
SELECT 'Hardware, open', 'fa-laptop', CONCAT('board[0]=', @board_plant, '&status=Open'), @u_priya, 10
WHERE @u_priya IS NOT NULL AND @board_plant IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ticket_saved_views v WHERE v.ticket_saved_view_name = 'Hardware, open' AND v.ticket_saved_view_user_id = @u_priya AND v.ticket_saved_view_archived_at IS NULL);

-- One more shared view (user 0), added after the built-in ones: everything overdue
INSERT INTO ticket_saved_views (ticket_saved_view_name, ticket_saved_view_icon, ticket_saved_view_query, ticket_saved_view_user_id, ticket_saved_view_order)
SELECT 'Overdue', 'fa-fire-alt', 'status=Open&overdue=1', 0, 6
WHERE NOT EXISTS (SELECT 1 FROM ticket_saved_views v WHERE v.ticket_saved_view_name = 'Overdue' AND v.ticket_saved_view_user_id = 0 AND v.ticket_saved_view_archived_at IS NULL);

-- Priya's personal default
INSERT INTO ticket_view_defaults (default_key, default_scope, default_user_id, default_view_id, default_set_by)
SELECT CONCAT('u:', @u_priya), 'personal', @u_priya, v.ticket_saved_view_id, @u_priya
FROM ticket_saved_views v
WHERE v.ticket_saved_view_name = 'Hardware, open' AND v.ticket_saved_view_user_id = @u_priya AND v.ticket_saved_view_archived_at IS NULL
  AND @u_priya IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ticket_view_defaults d WHERE d.default_key = CONCAT('u:', @u_priya))
LIMIT 1;

-- ---------------------------------------------------------------------------------------------
-- 2. HR requests from the portal: the switch (Administration > Settings > Employee portal) and four requests
-- ---------------------------------------------------------------------------------------------
UPDATE settings SET config_portal_hr_requests = 1 WHERE company_id = 1;

SET @c_nina  := (SELECT contact_id FROM contacts WHERE contact_email = 'nina.rossi@summitridge.example' LIMIT 1);
SET @c_carlos := (SELECT contact_id FROM contacts WHERE contact_email = 'carlos.mendoza@summitridge.example' LIMIT 1);
SET @c_yuki  := (SELECT contact_id FROM contacts WHERE contact_email = 'yuki.tanaka@summitridge.example' LIMIT 1);
SET @c_jake  := (SELECT contact_id FROM contacts WHERE contact_email = 'jake.sullivan@summitridge.example' LIMIT 1);
SET @c_owen  := (SELECT contact_id FROM contacts WHERE contact_email = 'owen.baker@summitridge.example' LIMIT 1);
SET @cl_sales := (SELECT client_id FROM clients WHERE client_name = 'Sales & Marketing' LIMIT 1);
SET @cl_prod  := (SELECT client_id FROM clients WHERE client_name = 'Production' LIMIT 1);
SET @cl_eng   := (SELECT client_id FROM clients WHERE client_name = 'Engineering' LIMIT 1);
SET @wf_onb := (SELECT workflow_template_id FROM workflow_templates WHERE type = 'onboarding' AND is_active = 1 AND archived_at IS NULL ORDER BY workflow_template_id LIMIT 1);

-- Pending: onboarding asked by Nina Rossi (Sales & Marketing manager)
INSERT INTO hr_workflow_requests (hr_type, hr_client_id, hr_requested_by_contact_id, hr_subject_contact_id, hr_subject_name, hr_effective_date, hr_payload, hr_status, hr_created_at)
SELECT 'onboarding', @cl_sales, @c_nina, NULL, 'Priyanka Desai', CURDATE() + INTERVAL 12 DAY,
       JSON_OBJECT('type', 'onboarding', 'name', 'Priyanka Desai', 'email', 'priyanka.desai@summitridge.example', 'start_date', DATE_FORMAT(CURDATE() + INTERVAL 12 DAY, '%Y-%m-%d'), 'title', 'Regional Sales Representative', 'notes', 'Hybrid role. Needs a laptop and a phone before the first day.'),
       'pending', NOW() - INTERVAL 5 HOUR
WHERE @cl_sales IS NOT NULL AND @c_nina IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM hr_workflow_requests r WHERE r.hr_type = 'onboarding' AND r.hr_subject_name = 'Priyanka Desai');

-- Pending: offboarding asked by Nina Rossi (Sales & Marketing) for Zoe Hartman
INSERT INTO hr_workflow_requests (hr_type, hr_client_id, hr_requested_by_contact_id, hr_subject_contact_id, hr_subject_name, hr_effective_date, hr_payload, hr_status, hr_created_at)
SELECT 'offboarding', @cl_sales, @c_nina, (SELECT contact_id FROM contacts WHERE contact_email = 'zoe.hartman@summitridge.example' LIMIT 1), 'Zoe Hartman', CURDATE() + INTERVAL 20 DAY,
       JSON_OBJECT('type', 'offboarding', 'subject_contact_id', (SELECT contact_id FROM contacts WHERE contact_email = 'zoe.hartman@summitridge.example' LIMIT 1), 'effective_date', DATE_FORMAT(CURDATE() + INTERVAL 20 DAY, '%Y-%m-%d'), 'notes', 'Moving to the Milwaukee office. Keep her mailbox for 30 days.'),
       'pending', NOW() - INTERVAL 1 DAY
WHERE @cl_sales IS NOT NULL AND @c_nina IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM hr_workflow_requests r WHERE r.hr_type = 'offboarding' AND r.hr_subject_name = 'Zoe Hartman');

-- Pending: role change asked by Yuki Tanaka (Engineering)
INSERT INTO hr_workflow_requests (hr_type, hr_client_id, hr_requested_by_contact_id, hr_subject_contact_id, hr_subject_name, hr_effective_date, hr_payload, hr_status, hr_created_at)
SELECT 'role_change', @cl_eng, @c_yuki, (SELECT contact_id FROM contacts WHERE contact_email = 'maya.singh@summitridge.example' LIMIT 1), 'Maya Singh', CURDATE() + INTERVAL 30 DAY,
       JSON_OBJECT('type', 'role_change', 'effective_date', DATE_FORMAT(CURDATE() + INTERVAL 30 DAY, '%Y-%m-%d'), 'new_title', 'Senior Design Engineer', 'notes', 'Promotion approved by the department head.'),
       'pending', NOW() - INTERVAL 2 DAY
WHERE @cl_eng IS NOT NULL AND @c_yuki IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM hr_workflow_requests r WHERE r.hr_type = 'role_change' AND r.hr_subject_name = 'Maya Singh');

-- Rejected, with the decision note the requester saw
INSERT INTO hr_workflow_requests (hr_type, hr_client_id, hr_requested_by_contact_id, hr_subject_contact_id, hr_subject_name, hr_effective_date, hr_payload, hr_status, hr_decided_by_user_id, hr_decided_at, hr_decision_comment, hr_created_at)
SELECT 'onboarding', @cl_sales, @c_nina, NULL, 'Test Candidate', CURDATE() + INTERVAL 3 DAY,
       JSON_OBJECT('type', 'onboarding', 'name', 'Test Candidate', 'email', 'test.candidate@summitridge.example', 'start_date', DATE_FORMAT(CURDATE() + INTERVAL 3 DAY, '%Y-%m-%d'), 'title', 'Intern', 'notes', ''),
       'rejected', @u_alex, NOW() - INTERVAL 3 DAY, 'Start date is too soon for equipment. Please ask again with at least five working days notice.', NOW() - INTERVAL 4 DAY
WHERE @cl_sales IS NOT NULL AND @c_nina IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM hr_workflow_requests r WHERE r.hr_type = 'onboarding' AND r.hr_subject_name = 'Test Candidate');

-- ---------------------------------------------------------------------------------------------
-- 3. Worksheets and outtake forms
-- ---------------------------------------------------------------------------------------------
SET @wst := (SELECT worksheet_template_id FROM worksheet_templates WHERE worksheet_template_name = 'Onsite Visit Checklist' AND worksheet_template_archived_at IS NULL LIMIT 1);
SET @t_scanner := (SELECT ticket_id FROM tickets WHERE ticket_subject = 'Handheld scanner will not sync to the inventory system' ORDER BY ticket_id LIMIT 1);
SET @t_cad     := (SELECT ticket_id FROM tickets WHERE ticket_subject = 'CAD workstation crashes when opening large assemblies' ORDER BY ticket_id LIMIT 1);
SET @t_label   := (SELECT ticket_id FROM tickets WHERE ticket_subject = 'Label printer prints blank labels' ORDER BY ticket_id LIMIT 1);
SET @t_monitor := (SELECT ticket_id FROM tickets WHERE ticket_subject = 'New monitor for the accounts payable desk' ORDER BY ticket_id LIMIT 1);

-- A finished, optional worksheet on the scanner visit
INSERT INTO ticket_worksheets (worksheet_ticket_id, worksheet_template_id, worksheet_created_by, worksheet_created_at, worksheet_completed_at, worksheet_is_outtake)
SELECT @t_scanner, @wst, @u_marcus, NOW() - INTERVAL 20 HOUR, NOW() - INTERVAL 19 HOUR, 0
WHERE @t_scanner IS NOT NULL AND @wst IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ticket_worksheets w WHERE w.worksheet_ticket_id = @t_scanner AND w.worksheet_template_id = @wst);

SET @ws_scanner := (SELECT worksheet_id FROM ticket_worksheets WHERE worksheet_ticket_id = @t_scanner AND worksheet_template_id = @wst ORDER BY worksheet_id LIMIT 1);
INSERT INTO ticket_worksheet_responses (response_worksheet_id, response_field_id, response_value)
SELECT @ws_scanner, f.field_id,
       CASE f.field_name
         WHEN 'Checked in with the department lead' THEN '1'
         WHEN 'Asset tag worked on' THEN 'HH-WH-04'
         WHEN 'Type of work' THEN 'Repair'
         WHEN 'Work performed' THEN 'Reseated the battery, re-paired the cradle and updated the scanner app. A test scan synced to the inventory system.'
         ELSE '' END
FROM worksheet_template_fields f
WHERE f.field_template_id = @wst AND f.field_type NOT IN ('heading', 'signature') AND @ws_scanner IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ticket_worksheet_responses r WHERE r.response_worksheet_id = @ws_scanner AND r.response_field_id = f.field_id);

-- A REQUIRED worksheet that is not finished on the CAD ticket (blocks Resolve until it is finalized)
INSERT INTO ticket_worksheets (worksheet_ticket_id, worksheet_template_id, worksheet_created_by, worksheet_created_at, worksheet_is_outtake, worksheet_sign_token)
SELECT @t_cad, @wst, @u_priya, NOW() - INTERVAL 3 HOUR, 1, MD5(CONCAT('sd-ws-token-', @t_cad))
WHERE @t_cad IS NOT NULL AND @wst IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ticket_worksheets w WHERE w.worksheet_ticket_id = @t_cad AND w.worksheet_template_id = @wst);

-- An outtake form that is waiting for the person to sign (label printer)
INSERT INTO ticket_outtake_forms (outtake_ticket_id, outtake_tech_notes, outtake_created_by, outtake_created_at, outtake_sign_token)
SELECT @t_label, 'Cleaned the print head, replaced the label roll and ran a test print of ten labels.', @u_marcus, NOW() - INTERVAL 2 HOUR, MD5(CONCAT('sd-outtake-token-', @t_label))
WHERE @t_label IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ticket_outtake_forms o WHERE o.outtake_ticket_id = @t_label);

-- A signed outtake form on a closed ticket (the signature is a small SVG drawing)
INSERT INTO ticket_outtake_forms (outtake_ticket_id, outtake_tech_notes, outtake_created_by, outtake_created_at, outtake_sign_token, outtake_signed_name, outtake_signed_at, outtake_signature)
SELECT @t_monitor, 'Installed a 27-inch monitor and checked both displays at 1920x1080.', @u_alex, NOW() - INTERVAL 6 DAY, MD5(CONCAT('sd-outtake-token-', @t_monitor)),
       'Daniel Kim', NOW() - INTERVAL 6 DAY + INTERVAL 20 MINUTE,
       CONCAT('data:image/svg+xml;base64,', TO_BASE64('<svg xmlns="http://www.w3.org/2000/svg" width="300" height="90" viewBox="0 0 300 90"><path d="M12 60 C30 10 45 10 50 45 S62 75 75 40 S95 15 100 50 S120 70 140 35 S170 20 180 55 S205 75 225 40 L288 46" fill="none" stroke="#1f3a5f" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>'))
WHERE @t_monitor IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ticket_outtake_forms o WHERE o.outtake_ticket_id = @t_monitor);

-- ---------------------------------------------------------------------------------------------
-- 4. A task that needs sign-off (the shield icon and the thumbs-up on the CAD ticket's checklist)
-- ---------------------------------------------------------------------------------------------
INSERT INTO task_approvals (approval_scope, approval_type, approval_required_user_id, approval_status, approval_created_by, approval_url_key, approval_task_id)
SELECT 'internal', 'any', NULL, 'pending', @u_priya, MD5(CONCAT('sd-task-approval-', k.task_id)), k.task_id
FROM (SELECT task_id FROM tasks WHERE task_ticket_id = @t_cad AND task_name LIKE 'Reinstall the CAD software%' ORDER BY task_id LIMIT 1) k
WHERE @t_cad IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM task_approvals a WHERE a.approval_task_id = k.task_id);

SET time_zone = 'SYSTEM';
