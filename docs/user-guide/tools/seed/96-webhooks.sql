-- Demo data for the "Webhooks, chat and notifications" guide page (Summit Ridge Manufacturing).
-- Example data, not a live connection: every address is a made-up .example host that cannot be reached.
-- Adds three webhooks (Slack, n8n, Discord-style failing one) beside the two from 85-admin-config.sql, and a
-- delivery history with successes, one retry chain that ends in a failure, and one "no response".
-- Idempotent: webhooks looked up by name; the deliveries of OUR webhooks are rebuilt each run.
INSERT INTO webhooks (webhook_name, webhook_url, webhook_secret, webhook_events, webhook_enabled, webhook_type, webhook_destination, webhook_min_priority)
SELECT x.n, x.u, x.s, x.e, 1, x.t, x.d, x.p FROM (
  SELECT 'Slack #it-alerts' n, 'https://chat.summitridge.example/slack/rivetit-it-alerts' u, 'demo-signing-secret-not-real' s,
         'ticket.created,ticket.sla_breached,ticket.sla_warning' e, 'slack' t, 'slack' d, 'High' p
  UNION ALL SELECT 'n8n: new-hire automation', 'https://automation.summitridge.example/webhook/new-hire', 'demo-signing-secret-not-real',
         'employee.created,employee.terminated,workflow.task_completed', 'generic', 'n8n', ''
  UNION ALL SELECT 'Plant floor push (ntfy)', 'https://push.summitridge.example/rivetit-plant', '',
         'asset.offline,asset.online', 'generic', 'ntfy', ''
) x WHERE NOT EXISTS (SELECT 1 FROM webhooks w WHERE w.webhook_name = x.n);

DELETE d FROM webhook_deliveries d JOIN webhooks w ON w.webhook_id = d.webhook_id
 WHERE w.webhook_name IN ('Slack #it-alerts', 'n8n: new-hire automation', 'Plant floor push (ntfy)');

INSERT INTO webhook_deliveries (webhook_id, event_type, http_status, duration_ms, attempt_number, request_payload_json, response_body_snippet, created_at)
SELECT w.webhook_id, x.ev, x.hs, x.ms, x.at, x.pl, x.rb, NOW() - INTERVAL x.ago MINUTE FROM (
  SELECT 'Slack #it-alerts' n, 'ticket.created' ev, 200 hs, 310 ms, 1 at, '{"text":"New High ticket SRM-1044: Press 4 hydraulic leak (Production)"}' pl, 'ok' rb, 95 ago
  UNION ALL SELECT 'Slack #it-alerts', 'ticket.sla_warning', 200, 288, 1, '{"text":"SLA at risk on SRM-1038 (resolution 80% used)"}', 'ok', 410
  UNION ALL SELECT 'Slack #it-alerts', 'ticket.sla_breached', 200, 301, 1, '{"text":"SLA breached on SRM-1032 (resolution)"}', 'ok', 1300
  UNION ALL SELECT 'n8n: new-hire automation', 'employee.created', 200, 142, 1, '{"event":"employee.created","contact_name":"Jordan Ellis","department":"Production"}', '{"started":true}', 180
  UNION ALL SELECT 'n8n: new-hire automation', 'workflow.task_completed', 200, 120, 1, '{"event":"workflow.task_completed","summary":"Laptop prepared"}', '{"started":true}', 140
  UNION ALL SELECT 'Plant floor push (ntfy)', 'asset.offline', 503, 1210, 1, '{"event":"asset.offline","asset_name":"SRV-PLANT-01"}', 'Service Unavailable', 300
  UNION ALL SELECT 'Plant floor push (ntfy)', 'asset.offline', 503, 1185, 2, '{"event":"asset.offline","asset_name":"SRV-PLANT-01"}', 'Service Unavailable', 295
  UNION ALL SELECT 'Plant floor push (ntfy)', 'asset.offline', NULL, 5000, 3, '{"event":"asset.offline","asset_name":"SRV-PLANT-01"}', 'Connection timed out', 265
) x JOIN webhooks w ON w.webhook_name = x.n;

-- Internal-network allow-list (Administration > Webhooks > Internal network access): one private range, so the
-- on-premises n8n example in the guide passes the address check.
UPDATE settings SET config_webhook_allowed_networks = '192.168.50.0/24' WHERE company_id = 1;
