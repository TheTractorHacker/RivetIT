-- Demo data for the "Webhooks, chat and notifications" guide page: two chat identity links (Administration > Chat).
-- Example data, not a live connection: the Slack member id and Teams object id are made up.
-- Idempotent: keyed on the unique (platform, team, external id).
INSERT INTO chat_identities (identity_platform, identity_team_id, identity_external_id, identity_user_id, identity_contact_id, identity_created_by)
SELECT 'slack', 'T0EXAMPLE1', 'U0EXAMPLE01', u.user_id, 0, (SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example')
FROM users u WHERE u.user_email = 'priya.nair@summitridge.example'
  AND NOT EXISTS (SELECT 1 FROM chat_identities WHERE identity_platform = 'slack' AND identity_team_id = 'T0EXAMPLE1' AND identity_external_id = 'U0EXAMPLE01');
INSERT INTO chat_identities (identity_platform, identity_team_id, identity_external_id, identity_user_id, identity_contact_id, identity_created_by)
SELECT 'teams', '', '00000000-0000-0000-0000-0000000000a1', u.user_id, 0, (SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example')
FROM users u WHERE u.user_email = 'marcus.lee@summitridge.example'
  AND NOT EXISTS (SELECT 1 FROM chat_identities WHERE identity_platform = 'teams' AND identity_team_id = '' AND identity_external_id = '00000000-0000-0000-0000-0000000000a1');
