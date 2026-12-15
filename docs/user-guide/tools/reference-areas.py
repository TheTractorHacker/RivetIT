#!/usr/bin/env python3
"""Group the scanned admin form fields into the reference chapters.
Usage: reference-areas.py FIELDS.json {it|msp} OUTDIR   -> OUTDIR/<NN-slug>.json plus OUTDIR/_unassigned.json"""
import json, re, sys, os
fields, product, outdir = sys.argv[1], sys.argv[2], sys.argv[3]
COMMON = [
 ('01', 'general-and-appearance', 'General, appearance, modules and custom fields', r'settings_(company|localization|appearance|theme|default|telemetry|custom_fields|module|calendar_sync)|^settings\.php|^modules|custom_(field|link)|modals/(custom|module)'),
 ('02', 'mail-and-notifications', 'Mail, notifications and templates', r'settings_(mail|mail_templates|notification)|mailbox|mail_request|mail_queue|email_log'),
 ('03', 'tickets-and-service-desk', 'Tickets, SLA, catalog and request settings', r'settings_ticket|ticket_(status|template|automation)|ticketing_setup|sla_|canned|catalog|service_catalog|labor_type|holiday|^category|modals/(category|tag|labor|holiday|sla|canned|ticket|service_catalog)|^tag|worksheet|modals/worksheet'),
 ('04', 'users-roles-and-security', 'Users, roles, sign-in security, compliance and audit', r'^users|^roles|modals/(user|role)|settings_security|identity_provider|sso_provider|^quality|api_keys|modals/api|audit_|compliance|security_trust|settings_compliance|credential_restore'),
 ('05', 'portal-and-templates', 'Portal, onboarding and document templates', r'settings_portal|portal_|modals/portal|template|onboarding|employee_workflow|workflow_template|bulk_onboarding|people_import|settings_(kb|project)|kb_articles|modals/(project|document|onboarding|employee_workflow|workflow|structured)'),
 ('07', 'training', 'Training (LMS)', r'settings_training'),
 ('08', 'endpoints-and-rmm', 'Endpoints, RMM and device integrations', r'settings_(endpoint_agent|rmm|mesh|comet|unifi|manageengine)|comet_status|software_template|vendor_template|sync_watch'),
 ('09', 'integrations-automation-ai', 'Integrations, automation, webhooks, AI, MCP and chat', r'settings_(integrations|webhooks|ai|mcp|chat|webhook_guides)|webhook|^ai_|modals/(ai|webhook)|event_rules|^automation|integration_clients|entra_status|reporting'),
 ('10', 'operations-and-maintenance', 'Backups, updates, jobs and server maintenance', r'^backup|^update|database_updates|^cron|job_queue|server_tasks|maintenance|^debug|app_log|settings_redis|backup_recovery'),
]
MSP_ONLY = [('11', 'billing-contracts-and-payments', 'Billing, quotes, contracts, payments, payroll and accounting', r'settings_(invoice|quote|accounting|pax8)|payment|saved_payment|^tax|modals/tax|contract_template|modals/contract|payroll|modals/payroll')]
AREAS = COMMON + (MSP_ONLY if product == 'msp' else [])
os.makedirs(outdir, exist_ok=True)
data = json.load(open(fields)); out = {a[0]: {} for a in AREAS}; left = {}
order = ['11'] if product == 'msp' else []   # billing patterns win over the generic ones (e.g. 'template')
for path, v in data.items():
    rel = path.split('admin/', 1)[1]; hit = None
    for a in sorted(AREAS, key=lambda a: (a[0] not in order, a[0])):
        if re.search(a[3], rel): hit = a[0]; break
    for fl in v['fields']: fl['key'] = rel + '#' + fl['name']
    (out[hit] if hit else left)[path] = v
for a in AREAS:
    json.dump({'area': a[0], 'slug': a[1], 'title': a[2], 'files': out[a[0]]}, open(f'{outdir}/{a[0]}-{a[1]}.json', 'w'), indent=1)
    print(a[0], a[1], len(out[a[0]]), 'files', sum(len(x['fields']) for x in out[a[0]].values()), 'fields')
json.dump(left, open(f'{outdir}/_unassigned.json', 'w'), indent=1)
print('unassigned:', sorted(k.split('admin/', 1)[1] for k in left))
