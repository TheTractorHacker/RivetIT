-- Demo data for the Administration chapters on settings, mail, ticketing set-up and operations
-- (group "admin-config": pages 90-settings-reference, 91-mail-intake-and-email-templates,
--  92-ticketing-setup-templates-and-categories, 93-backup-update-jobs-and-server).
--
-- Depends on 00-core.sql and 85-admin-config.sql (mailboxes, categories, templates). Everything is fictional:
-- addresses use the reserved .example domain; no password, token or key is stored.
-- IDEMPOTENT: each insert is guarded by a natural key or by the marker 'guide-seed-86' in a free-text column.
--
-- Apply with:  mysql -u root rivetit_demo --init-command="SET time_zone='-05:00'" < 86-admin-ops.sql
--
-- WHAT IT ADDS
--   Mail: example SMTP settings (host only, no password) so the Settings hub and the Mail page look configured;
--         mailbox health states (one healthy, one failing with an example error); two quarantined messages;
--         two mail alert rows.
--   Ticketing: three labor types, one SLA-exempt, non-billable category ("Internal IT Work").
--   Operations: update history (activity-log rows), two restore-drill log rows, a few queue jobs (waiting, completed,
--         failed for good) marked "Example data, not a live connection".

-- ---- Example outgoing mail settings (no password stored; nothing is ever sent from the demo) --------------------
UPDATE settings SET
    config_smtp_provider = 'standard_smtp',
    config_smtp_host = 'smtp.summitridge.example',
    config_smtp_port = 587,
    config_smtp_encryption = 'tls',
    config_smtp_username = 'it-support@summitridge.example',
    config_mail_from_email = 'it-support@summitridge.example',
    config_mail_from_name = 'Summit Ridge IT Support',
    config_ticket_from_email = 'it-support@summitridge.example',
    config_ticket_from_name = 'Summit Ridge IT Support'
WHERE company_id = 1 AND (config_smtp_host IS NULL OR config_smtp_host = '');

-- ---- Mailbox health -------------------------------------------------------------------------------------------
UPDATE mailboxes SET mailbox_last_polled_at = NOW() - INTERVAL 2 MINUTE, mailbox_last_success_at = NOW() - INTERVAL 2 MINUTE,
       mailbox_consecutive_failures = 0, mailbox_last_error = NULL
WHERE mailbox_email = 'it-support@summitridge.example' AND mailbox_last_polled_at IS NULL;

UPDATE mailboxes SET mailbox_last_polled_at = NOW() - INTERVAL 3 MINUTE, mailbox_last_success_at = NOW() - INTERVAL 19 HOUR,
       mailbox_consecutive_failures = 4,
       mailbox_last_error = 'Example error: the sign-in token for this mailbox was refused (invalid_grant). Reconnect the mailbox.',
       mailbox_last_error_at = NOW() - INTERVAL 3 MINUTE
WHERE mailbox_email = 'plant-it@summitridge.example' AND mailbox_last_polled_at IS NULL;

-- ---- Quarantined messages (set aside after repeated failures) ---------------------------------------------------
INSERT INTO mail_intake_state (intake_mailbox_id, intake_key, intake_message_id, intake_from_email, intake_subject,
                               intake_attempts, intake_last_error, intake_state, intake_first_seen_at, intake_last_attempt_at, intake_quarantined_at)
SELECT m.mailbox_id, SHA1(x.k), x.mid, x.f, x.s, 3, x.err, 'quarantined', NOW() - INTERVAL x.h HOUR, NOW() - INTERVAL (x.h - 1) HOUR, NOW() - INTERVAL (x.h - 1) HOUR
FROM (
  SELECT 'guide-seed-86-a' AS k, '<guide-86-a@mail.example>' AS mid, 'orders@parts-supplier.example' AS f, 'Spare parts price list (large attachment)' AS s,
         'Example error: the message could not be read (corrupt MIME part).' AS err, 20 AS h
  UNION ALL SELECT 'guide-seed-86-b', '<guide-86-b@mail.example>', 'unknown.sender@webmail.example', 'Help',
         'Example: matched no contact or domain 3 times in a row.', 8
) x
JOIN mailboxes m ON m.mailbox_email = 'it-support@summitridge.example'
WHERE NOT EXISTS (SELECT 1 FROM mail_intake_state s WHERE s.intake_mailbox_id = m.mailbox_id AND s.intake_key = SHA1(x.k));

-- ---- Mail alerts (de-duplication rows) ------------------------------------------------------------------------
INSERT INTO mail_alerts (alert_key, alert_last_sent_at, alert_last_detail, alert_count)
SELECT x.k, NOW() - INTERVAL x.h HOUR, x.d, x.c FROM (
  SELECT 'guide-seed-86:mailbox_down' AS k, 3 AS h, 'Mailbox unreachable: Plant Floor Requests (example)' AS d, 2 AS c
) x WHERE NOT EXISTS (SELECT 1 FROM mail_alerts a WHERE a.alert_key = x.k);

-- ---- Labor types (label the time on a ticket reply) -------------------------------------------------------------
INSERT INTO labor_types (labor_type_name, labor_type_rate, labor_type_color, labor_type_order)
SELECT x.n, x.r, x.c, x.o FROM (
  SELECT 'Remote support' AS n, 95.00 AS r, '#0d6efd' AS c, 1 AS o
  UNION ALL SELECT 'Onsite visit', 125.00, '#198754', 2
  UNION ALL SELECT 'After hours', 160.00, '#fd7e14', 3
  UNION ALL SELECT 'Internal (no charge)', 0.00, '#6c757d', 4
) x WHERE NOT EXISTS (SELECT 1 FROM labor_types l WHERE l.labor_type_name = x.n);

-- ---- One category that is SLA exempt and non-billable ------------------------------------------------------------
INSERT INTO categories (category_name, category_type, category_color, category_description, category_parent, category_sla_exempt, category_non_billable)
SELECT 'Internal IT Work', 'Ticket', '#6c757d', 'IT team housekeeping: no SLA clock, not billable', 0, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM categories c WHERE c.category_name = 'Internal IT Work' AND c.category_type = 'Ticket');

-- ---- Update history (the Update page reads the activity log) ----------------------------------------------------
INSERT INTO logs (log_type, log_action, log_description, log_ip, log_user_agent, log_created_at, log_user_id)
SELECT x.t, 'Update', x.d, '10.0.0.15', 'Mozilla/5.0 (example)', NOW() - INTERVAL x.dd DAY,
       IFNULL((SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example' LIMIT 1), 0)
FROM (
  SELECT 'App' AS t, 'Alex Morgan ran updates' AS d, 21 AS dd
  UNION ALL SELECT 'Database', 'Alex Morgan updated the database structure', 21
  UNION ALL SELECT 'App', 'Alex Morgan set the release channel to beta (was production)', 9
  UNION ALL SELECT 'App', 'Alex Morgan ran updates', 9
  UNION ALL SELECT 'Database', 'Alex Morgan updated the database structure', 9
) x
WHERE NOT EXISTS (SELECT 1 FROM logs l WHERE l.log_action = 'Update' AND l.log_type = x.t AND l.log_description = x.d
                  AND DATE(l.log_created_at) = DATE(NOW() - INTERVAL x.dd DAY));

-- ---- Restore drill history (example rows; the demo has no drill account) -----------------------------------------
INSERT INTO restore_drill_log (drill_started_at, drill_finished_at, drill_trigger, drill_backup_kind, drill_backup_file, drill_status,
                               drill_message, drill_restore_seconds, drill_total_seconds, drill_scratch_db, drill_cleanup_ok, drill_checks)
SELECT NOW() - INTERVAL x.d DAY, NOW() - INTERVAL x.d DAY + INTERVAL 94 SECOND, x.trg, 'app_auto', x.f, x.st, x.msg, x.rs, x.ts,
       CONCAT('drill_', DATE_FORMAT(NOW() - INTERVAL x.d DAY, '%Y%m%d')), 1,
       '{"checks":[{"status":"pass","label":"File checksums","detail":"db.sql and uploads.zip match version.txt"},{"status":"pass","label":"Schema version","detail":"matches the backup"},{"status":"pass","label":"Row counts","detail":"within 5% of the snapshot"},{"status":"pass","label":"Stored secret","detail":"one secret decrypted with the manifest key"}]}'
FROM (
  SELECT 1 AS d, 'cron' AS trg, 'itflow_example_auto.zip' AS f, 'pass' AS st, 'Example data: restore verified in a scratch database.' AS msg, 41.20 AS rs, 94.00 AS ts
  UNION ALL SELECT 2, 'cron', 'itflow_example_auto.zip', 'pass', 'Example data: restore verified in a scratch database.', 39.80, 91.00
) x
WHERE NOT EXISTS (SELECT 1 FROM restore_drill_log r WHERE r.drill_message LIKE 'Example data:%' AND DATE(r.drill_started_at) = DATE(NOW() - INTERVAL x.d DAY));

-- ---- Job queue rows (example data, not a live connection) ---------------------------------------------------------
INSERT INTO integration_jobs (job_type, resource_type, status, attempts, max_attempts, available_at, started_at, completed_at, payload, error, created_at)
SELECT x.jt, x.rt, x.st, x.at, 5,
       IF(x.st = 'pending', NOW() + INTERVAL x.nx MINUTE, NOW() - INTERVAL x.age MINUTE),
       IF(x.st IN ('completed','dead_letter'), NOW() - INTERVAL x.age MINUTE, NULL),
       IF(x.st = 'completed', NOW() - INTERVAL (x.age - 1) MINUTE, NULL),
       CONCAT('{"guide_seed":"86","note":"', x.note, '"}'), x.err, NOW() - INTERVAL (x.age + 2) MINUTE
FROM (
  SELECT 'webhook.deliver' AS jt, 'webhook' AS rt, 'completed' AS st, 1 AS at, 0 AS nx, 180 AS age, 'Ops Chat Notifier: ticket.created' AS note, NULL AS err
  UNION ALL SELECT 'webhook.deliver', 'webhook', 'completed', 1, 0, 95, 'Ops Chat Notifier: ticket.resolved', NULL
  UNION ALL SELECT 'automation.action', 'event_rule', 'completed', 1, 0, 60, 'Event rule: notify on-call', NULL
  UNION ALL SELECT 'webhook.deliver', 'webhook', 'pending', 2, 12, 20, 'Ticket Archive Export: ticket.status_changed', 'Example error: connection timed out after 10 seconds'
  UNION ALL SELECT 'webhook.deliver', 'webhook', 'dead_letter', 5, 0, 600, 'Ticket Archive Export: ticket.replied', 'Example error: the receiving service answered 404 Not Found'
  UNION ALL SELECT 'automation.action', 'event_rule', 'dead_letter', 5, 0, 540, 'Event rule: call a service', 'Example error: the address is not on the allowed list'
) x
WHERE NOT EXISTS (SELECT 1 FROM integration_jobs j WHERE j.payload LIKE CONCAT('%"guide_seed":"86","note":"', x.note, '"%'));

-- ---- The custom status "Waiting on Vendor" pauses the SLA clock ("Pauses the SLA clock" tick on the status) ---------
UPDATE ticket_statuses SET ticket_status_pauses_sla = 1 WHERE ticket_status_name = 'Waiting on Vendor' AND ticket_status_pauses_sla = 0;
