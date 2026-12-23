<?php

/*
 * Static index of admin Settings pages/sections, used by the global search
 * (agent/ajax.php's global_search_live + agent/global_search.php) so settings
 * are findable the same way departments/tickets/etc. are - Settings pages
 * aren't database rows, so there's nothing to LIKE-match in SQL; this is a
 * plain PHP array instead, filtered in-process against the search query.
 *
 * Each entry's "visible" key controls whether that destination appears in
 * search. The settings directory also applies feature flags to its links.
 *
 * An entry for a page with in-page sections may carry 'sections' (anchor,
 * label, keywords), and a section may carry 'parts': cards inside it with
 * their own anchor, label and keywords. Their words match the entry too, and
 * the result opens the most specific place the query names:
 *   - the entry's own label or keywords -> the page itself;
 *   - else the first section whose label or keywords hold it -> '#anchor',
 *     titled "Page › Section";
 *   - else the first part whose label or keywords hold it -> that card's
 *     '#anchor', titled "Page › Card".
 * Still one result per page.
 */

function getSettingsSearchIndex(): array {
    global $config_module_enable_ticketing, $config_module_enable_itdoc,
           $config_module_enable_rmm, $config_module_enable_unifi,
           $config_module_enable_intune, $config_client_portal_enable;

    // Quality and the sign-on provider that serves it exist only while the Quality module is on (Admin > Modules).
    $quality_on = isset($GLOBALS['mysqli']) && $GLOBALS['mysqli'] instanceof \mysqli && class_exists(\ITFlow\Quality\QualityConfig::class)
        && \ITFlow\Quality\QualityConfig::moduleOn($GLOBALS['mysqli']);

    return [
        ['label' => 'All settings',           'keywords' => ['admin settings', 'configure', 'preferences'],                         'url' => '/admin/settings.php',                    'visible' => true],
        ['label' => 'Tags & categories',       'keywords' => ['tags', 'categories', 'custom links', 'people import', 'workflow templates'], 'url' => '/admin/catalog_setup.php',           'visible' => true],
        ['label' => 'Ticketing setup',         'keywords' => ['ticket statuses', 'labor types', 'mailboxes', 'sla', 'holidays'],      'url' => '/admin/ticketing_setup.php',             'visible' => (bool) $config_module_enable_ticketing],
        ['label' => 'Templates',               'keywords' => ['ticket template', 'project template', 'contract template', 'canned response'], 'url' => '/admin/template_library.php',     'visible' => (bool) $config_module_enable_itdoc],
        ['label' => 'Maintenance',             'keywords' => ['cron', 'scheduled jobs', 'logs', 'backup', 'update'],                'url' => '/admin/maintenance.php',               'visible' => true],
        ['label' => 'Company Details',        'keywords' => ['company', 'address', 'logo', 'business info'],                          'url' => '/admin/settings_company.php',            'visible' => true],
        ['label' => 'Localization',            'keywords' => ['locale', 'timezone', 'currency', 'language', 'date format'],            'url' => '/admin/settings_localization.php',       'visible' => true],
        ['label' => 'Theme',                   'keywords' => ['theme', 'dark mode', 'color', 'accent', 'favicon'],                     'url' => '/admin/settings_theme.php',              'visible' => true],
        ['label' => 'Knowledge Base Settings', 'keywords' => ['knowledge base', 'kb', 'articles', 'documentation'],                  'url' => '/admin/settings_kb.php',                 'visible' => true],
        ['label' => 'Appearance',              'keywords' => ['appearance', 'logo', 'branding'],                                       'url' => '/admin/settings_appearance.php',         'visible' => true],
        ['label' => 'Security',                'keywords' => ['security', 'vault', 'encryption', 'login key', 'passkey'],              'url' => '/admin/settings_security.php',           'visible' => true],
        ['label' => 'Compliance',                'keywords' => ['compliance', 'retention', 'audit', 'iso 27001', 'soc 2', 'pci', 'hipaa', 'logs', 'keep records'],              'url' => '/admin/settings_compliance.php',           'visible' => true],
        ['label' => 'RivetDocs',                 'keywords' => ['rivetdocs', 'documentation', 'docs', 'add-on', 'companion', 'link'],                                      'url' => '/admin/settings_rivetdocs.php',            'visible' => true],
        ['label' => 'Compliance status',         'keywords' => ['compliance', 'checklist', 'audit report', 'auditor', 'iso 27001', 'soc 2', 'pci', 'hipaa', 'export'],      'url' => '/admin/compliance_status.php',             'visible' => true],
        ['label' => 'Compliance framework',      'keywords' => ['framework', 'profile', 'compliance', 'retention minimum', 'backup rpo', 'restore test', 'import', 'export', 'contract'],      'url' => '/admin/compliance_framework.php',          'visible' => true],
        ['label' => 'Security and trust',         'keywords' => ['trust', 'security claims', 'asvs', 'baseline', 'self-assessment', 'controls', 'disclosure'],      'url' => '/admin/security_trust.php',             'visible' => true],
        ['label' => 'Reporting / Power BI',      'keywords' => ['power bi', 'reporting', 'bi', 'rpt', 'views', 'odbc', 'dashboard data', 'analytics'],      'url' => '/admin/reporting.php',             'visible' => true],
        ['label' => 'Automation',                'keywords' => ['automation', 'rules', 'run log', 'switch', 'enable', 'ticket rules', 'workflows'],                         'url' => '/admin/automation.php',                    'visible' => true],
        ['label' => 'Event rules',               'keywords' => ['automation', 'rules', 'event', 'trigger', 'when', 'webhook'],                                                'url' => '/admin/event_rules.php',                   'visible' => true],
        ['label' => 'Job queue',                 'keywords' => ['jobs', 'queue', 'retry', 'failed', 'webhook delivery', 'background'],                                       'url' => '/admin/job_queue.php',                     'visible' => true],
        ['label' => 'Audit trail',               'keywords' => ['audit', 'trail', 'who did', 'history', 'sign-in', 'login', 'security log', 'export', 'tamper', 'hash chain', 'syslog', 'siem', 'json lines'],            'url' => '/admin/audit_trail.php',                   'visible' => true],
        ['label' => 'Mail',                    'keywords' => ['smtp', 'imap', 'email', 'oauth', 'mail'],                               'url' => '/admin/settings_mail.php',               'visible' => true],
        ['label' => 'Notifications',           'keywords' => ['notification', 'alert'],                                                'url' => '/admin/settings_notification.php',       'visible' => true],
        ['label' => 'Email Templates',         'keywords' => ['email', 'template', 'ticket email', 'password reset email'],              'url' => '/admin/settings_mail_templates.php',      'visible' => true],
        ['label' => 'Defaults',                'keywords' => ['default', 'default technician'],                                        'url' => '/admin/settings_default.php',            'visible' => true],
        ['label' => 'Project Settings',        'keywords' => ['project'],                                                              'url' => '/admin/settings_project.php',            'visible' => true],
        ['label' => 'Ticket Settings',         'keywords' => ['ticket', 'csat', 'customer satisfaction', 'rating', 'survey'],           'url' => '/admin/settings_ticket.php',             'visible' => true],
        ['label' => 'Outlook Calendar Sync',   'keywords' => ['outlook', 'calendar', 'azure', 'sync', 'appointment'],                   'url' => '/admin/settings_calendar_sync.php',      'visible' => true],
        ['label' => 'Modules',                 'keywords' => ['module', 'documentation', 'knowledge base', 'live chat', 'department portal', 'enable'], 'url' => '/admin/settings_module.php', 'visible' => true],
        // One page, seven sections (formerly three pages: 'Training (LMS)', 'Training compliance' and
        // 'Training kiosk'; those names still find it). A query opens the section or card it names.
        ['label' => 'Training',                'keywords' => ['training', 'lms', 'training settings', 'training (lms)'], 'url' => '/admin/settings_training.php', 'visible' => true,
         'sections' => [
            ['anchor' => 'general',    'label' => 'General & media',          'keywords' => ['course', 'quiz', 'safety', 'language', 'spanish', 'pass mark', 'attempts', 'attestation'],
             'parts' => [
                ['anchor' => 'media-limits',  'label' => 'Media limits',         'keywords' => ['upload', 'video', 'pdf', 'image', 'file size', 'media budget']],
                ['anchor' => 'youtube',       'label' => 'YouTube Data API key', 'keywords' => ['youtube', 'api key']],
                ['anchor' => 'media-storage', 'label' => 'Media storage',        'keywords' => ['purge', 'unreferenced', 'backup size', 'disk']],
             ]],
            ['anchor' => 'compliance', 'label' => 'Compliance & assignments', 'keywords' => ['training compliance', 'assignment', 'due soon', 'reissue', 'reopen', 'target', 'evidence', 'hire date'],
             'parts' => [
                ['anchor' => 'maintenance',   'label' => 'Maintenance',          'keywords' => ['recalculate', 'reconcile', 'snapshot']],
             ]],
            ['anchor' => 'odoo',       'label' => 'Employee links (Odoo)',    'keywords' => ['employee link', 'links', 'relink', 'unlink', 'accept target'],
             'parts' => [
                ['anchor' => 'odoo-sync',     'label' => 'Nightly Odoo directory sync', 'keywords' => ['nightly sync', 'directory sync']],
             ]],
            ['anchor' => 'kiosk',      'label' => 'Kiosk & sign-in',          'keywords' => ['training kiosk', 'ipad', 'pin', 'odoo pin', 'lockout', 'idle', 'sign-in', 'sign in', 'setup slip', 'setup code']],
            ['anchor' => 'ledger',     'label' => 'Records ledger',           'keywords' => ['integrity', 'verify', 'tamper', 'hash']],
            // LMS Phase 5 (DB 2.6.96; formerly planned as a separate "Training automation" page). Listed after the ledger
            // so a bare "verify" still opens Records ledger; "verify page" / "certificate check" open Certificates.
            ['anchor' => 'certificates', 'label' => 'Certificates',           'keywords' => ['certificate', 'signatory', 'signature', 'signer', 'certificate pdf', 'qr', 'certificate check', 'verify page', 'sample certificate']],
            ['anchor' => 'automation', 'label' => 'Automation',               'keywords' => ['training automation', 'automation', 'worker', 'cron', 'schedule'],
             'parts' => [
                ['anchor' => 'reminders',      'label' => 'Reminder digests',       'keywords' => ['reminder', 'digest', 'escalation', 'overdue alert', 'weekdays']],
                ['anchor' => 'video-watch',    'label' => 'External video checks',  'keywords' => ['video check', 'video watch', 'youtube check', 'vimeo', 'broken video', 'private video']],
                ['anchor' => 'odoo-writeback', 'label' => 'Odoo write-back',        'keywords' => ['write-back', 'writeback', 'resume', 'résumé', 'outbox', 'send to odoo', 'odoo key', 'key expiry', 'certification skill', 'skills', 'hr note', 'chatter']],
                ['anchor' => 'automation-worker', 'label' => 'Automation worker',   'keywords' => ['training worker', 'last run']],
             ]],
         ]],
        ['label' => 'Endpoint agent',           'keywords' => ['agent', 'endpoint', 'rmm', 'meshcentral', 'enrollment', 'remote', 'windows'],        'url' => '/admin/settings_endpoint_agent.php',    'visible' => true,
         'sections' => [
            ['anchor' => 'rmm-parts', 'label' => 'Parts of the RMM', 'keywords' => ['jobs', 'agent updates', 'monitoring', 'health and checks', 'performance readings', 'metrics', 'disk space scan', 'storage scan', 'other remote access', 'emergency stop', 'switch off']],
         ]],
        ['label' => 'Remote access (MeshCentral) setup', 'keywords' => ['meshcentral', 'mesh', 'remote', 'remote access', 'wizard', 'login token', 'device group', 'certificate', 'pin'], 'url' => '/admin/settings_mesh_wizard.php', 'visible' => true],
        ['label' => 'Webhooks',                'keywords' => ['webhook', 'api', 'delivery log'],                                       'url' => '/admin/settings_webhooks.php',           'visible' => true],
        ['label' => 'Chat (Slack and Teams)',   'keywords' => ['slack', 'teams', 'chat', 'bot', 'virtual agent', 'slash command'],                                       'url' => '/admin/settings_chat.php',           'visible' => true],
        ['label' => 'RMM Integration',         'keywords' => ['rmm', 'remote monitoring', 'tactical', 'level.io', 'sophos', 'action1', 'connectwise', 'client mapping', 'needs mapping', 'stale assets', 'retire'], 'url' => '/admin/settings_integrations.php?tab=rmm', 'visible' => true],
        ['label' => 'Backups Integration',     'keywords' => ['backup', 'comet'],                                                      'url' => '/admin/settings_integrations.php?tab=backups', 'visible' => true],
        ['label' => 'Firewalls Integration',   'keywords' => ['firewall', 'sophos central'],                                           'url' => '/admin/settings_integrations.php?tab=firewalls', 'visible' => true],
        ['label' => 'UniFi Integration',       'keywords' => ['unifi', 'wifi', 'network', 'ubiquiti'],                                  'url' => '/admin/settings_integrations.php?tab=unifi', 'visible' => true],
        ['label' => 'ManageEngine MDM',        'keywords' => ['manageengine', 'mdm', 'mobile device manager', 'ipad', 'android', 'tablet', 'phone', 'zoho', 'api key', 'on-premises', 'msp', 'kiosk devices', 'mobile devices'],   'url' => '/admin/settings_integrations.php?tab=devicesync', 'visible' => true],
        ['label' => 'Intune Devices Module',   'keywords' => ['intune', 'devices', 'microsoft', 'entra', 'azure ad', 'mdm'],            'url' => '/admin/settings_integrations.php?tab=directorysync', 'visible' => true],
        ['label' => 'Microsoft 365 / Entra ID','keywords' => ['microsoft 365', 'entra', 'azure ad', 'tenant', 'graph api'],             'url' => '/admin/settings_integrations.php?tab=directorysync', 'visible' => true],
        ['label' => 'Odoo Integration',        'keywords' => ['odoo', 'erp'],                                                          'url' => '/admin/settings_integrations.php?tab=directorysync', 'visible' => true],
        ['label' => 'Custom Fields',           'keywords' => ['custom field'],                                                         'url' => '/admin/settings_custom_fields.php',      'visible' => true],
        ['label' => 'API Keys',                'keywords' => ['api key', 'api keys', 'api access', 'integration', 'integration client', 'oauth', 'client credentials', 'client id', 'client secret', 'qms', 'machine credentials', 'lms api', 'api scopes', 'rest api', 'service account', 'secret'],  'url' => '/admin/api_keys.php',                    'visible' => true],
        ['label' => 'Single sign-on provider', 'keywords' => ['sso', 'openid', 'oidc', 'identity provider', 'quality', 'datum', 'qms', 'jwks'],       'url' => '/admin/sso_provider.php',                'visible' => $quality_on],
        ['label' => 'Quality',                 'keywords' => ['quality', 'qms', 'datum', 'quality management', 'corrective action', 'acknowledge', 'events', 'webhook', 'sync health', 'department quality'], 'url' => '/admin/quality.php',                'visible' => $quality_on],
        ['label' => 'API Documentation',       'keywords' => ['api docs', 'api reference', 'openapi'],                                 'url' => '/admin/api_docs.php',                    'visible' => true],
        ['label' => 'Users',                   'keywords' => ['user', 'technician', 'agent', 'staff'],                                 'url' => '/admin/users.php',                       'visible' => true],
        ['label' => 'Department logins',       'keywords' => ['supervisor', 'manager', 'portal', 'department', 'login', 'training'],  'url' => '/admin/portal_users.php',                'visible' => true],
        ['label' => 'Roles',                   'keywords' => ['role', 'permission'],                                                   'url' => '/admin/roles.php',                       'visible' => true],
        ['label' => 'Department Portal Preview', 'keywords' => ['portal preview', 'view portal', 'department portal', 'impersonate', 'log in as', 'client portal'], 'url' => '/admin/portal_preview.php', 'visible' => (bool) $config_client_portal_enable],
        ['label' => 'Entra / Intune sync status', 'keywords' => ['entra', 'intune', 'microsoft', 'sync status', 'last sync', 'dry run', 'preview', 'delta', 'groups', 'licenses', 'license', 'secret expiry', 'compliance', 'apps'], 'url' => '/admin/entra_status.php', 'visible' => true],
        ['label' => 'Server status & tasks',   'keywords' => ['server', 'health', 'disk', 'backup status', 'harden', 'restore', 'command', 'cli', 'terminal'], 'url' => '/admin/server_tasks.php',               'visible' => true],
        ['label' => 'Redis',                   'keywords' => ['redis', 'cache', 'rate limit', 'memory', 'live updates'],              'url' => '/admin/settings_redis.php',              'visible' => true],
        ['label' => 'Remote MCP (AI tools)',   'keywords' => ['mcp', 'ai', 'claude', 'authentik', 'oauth', 'model context protocol'],         'url' => '/admin/settings_mcp.php',                'visible' => true],
        ['label' => 'Identity Provider (SSO)', 'keywords' => ['sso', 'saml', 'identity provider', 'single sign-on'],                    'url' => '/admin/identity_provider.php',           'visible' => (bool) $config_client_portal_enable],
    ];
}

/*
 * Returns up to $limit matching settings entries (label or keyword contains
 * $query, case-insensitive), shaped the same as every other search group's
 * rows: title/subtitle/url. Admin-only - settings aren't relevant/visible to
 * a non-admin technician, mirroring $session_is_admin checks elsewhere.
 */
function searchSettingsIndex(string $query, int $limit = 5): array {
    global $session_is_admin;

    if (empty($session_is_admin) || $query === '') {
        return [];
    }

    require_once __DIR__ . '/settings_switch_index.php';
    $needle = mb_strtolower($query);
    $matches = [];
    $controls = [];

    foreach (getSettingsSearchIndex() as $entry) {
        if (!$entry['visible']) {
            continue;
        }
        // a switch or named field of the page whose label holds the words: the most exact place to open
        foreach (mb_strlen($needle) >= 4 ? rivetSettingsPageFiles($entry['url']) : [] as $file) {
            foreach (rivetSettingsSwitches((string) file_get_contents($file)) as $control) {
                if (mb_strpos(mb_strtolower($control['label']), $needle) !== false) {
                    $controls[] = ['title' => $entry['label'] . ' › ' . $control['label'], 'subtitle' => 'Settings', 'url' => $entry['url'] . '#' . $control['id']];
                    break 2;
                }
            }
        }
        $title = $entry['label'];
        $url = $entry['url'];
        if (mb_strpos(mb_strtolower($entry['label'] . ' ' . implode(' ', $entry['keywords'])), $needle) === false) {
            // Not the page's own name: the first section, then the first card, that the query names.
            $spots = $entry['sections'] ?? [];
            foreach ($entry['sections'] ?? [] as $section) {
                foreach ($section['parts'] ?? [] as $part) {
                    $spots[] = $part;
                }
            }
            $hit = null;
            foreach ($spots as $spot) {
                if (mb_strpos(mb_strtolower($spot['label'] . ' ' . implode(' ', $spot['keywords'])), $needle) !== false) {
                    $hit = $spot;
                    break;
                }
            }
            if ($hit === null) {
                continue;
            }
            $title .= ' › ' . $hit['label'];
            $url .= '#' . $hit['anchor'];
        }
        $matches[] = [
            'title' => $title,
            'subtitle' => 'Settings',
            'url' => $url,
        ];
    }

    // exact controls first; a page already listed for its own name is not repeated by them
    $urls = array_map(static fn (array $c): string => strtok($c['url'], '#'), $controls);
    $matches = array_slice(array_merge($controls, array_values(array_filter($matches, static fn (array $x): bool => !in_array(strtok($x['url'], '#'), $urls, true)))), 0, $limit);

    return $matches;
}
