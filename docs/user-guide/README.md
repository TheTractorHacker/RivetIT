# RivetIT user guide

How each part of RivetIT works, one topic per page, with screenshots. This guide describes release **26.10** (the beta line), updated to **26.10.91** (database version 2.6.257), of RivetIT, an internal IT operations platform: service desk, documentation, assets, training, managed devices, reporting, an employee portal, automation and administration.

Every page has the same shape: what the feature is for, where to find it, who can use it, a screenshot tour with numbered call-outs, step-by-step tasks, a reference section and tips. If you only want pictures, the [visual tour](visual-tour.md) shows every area on one page.

## Who this guide is for

| Audience | Who they are | What they need |
|---|---|---|
| **A. IT agent** | Technicians and the people who write documentation, manage assets and author training | Daily service desk, documentation, assets, projects, training content |
| **B. Administrator** | The people who install, secure and configure RivetIT | Setup, users and roles, sign-in security, settings, mail, backups, integrations |
| **C. Employee or department lead** | Staff who raise tickets and approve requests in the Department Portal | The portal pages |
| **D. Trainer or learner** | People who run or take training at a kiosk or in the portal | The training delivery pages |
| **E. Integrator** | People who connect other systems through the API or Remote MCP | API keys, tokens and endpoint reference |

## Start here

| If you are... | Read |
|---|---|
| Installing RivetIT for the first time | [First-time setup](00-first-time-setup.md), then [Settings reference](90-settings-reference.md) |
| A technician on your first day | [Signing in and the app shell](01-signing-in-and-the-app-shell.md), [Your account](02-your-account.md), then [Tickets list and views](10-tickets-list-and-views.md) |
| An administrator adding your team | [Users, roles and department logins](80-users-roles-and-department-logins.md), then [Sign-in security and single sign-on](81-sign-in-security-and-single-sign-on.md) |
| Responsible for documentation | [Knowledge Base](30-knowledge-base.md), [Assets](32-assets.md) and [Credentials, printers and network drives](31-credentials-printers-and-network-drives.md) |
| Running compliance training | [Training overview and permissions](40-training-overview-and-permissions.md), then [Assignments, rules and reminders](43-assignments-rules-and-reminders.md) |
| Rolling the portal out to employees | [Portal administration](72-portal-administration.md) |
| Connecting another system | [API: getting started](110-api-getting-started.md) |

## Reading map by role

Read the pages in the order shown. Each row lists the pages that role needs most; everything else is there when you need it.

| Role | Start with | Then | When you need it |
|---|---|---|---|
| **Technician (A)** | [Signing in](01-signing-in-and-the-app-shell.md), [Your account](02-your-account.md) | [Tickets list](10-tickets-list-and-views.md), [Working a ticket](11-working-a-ticket.md), [Projects](20-projects-and-tasks.md), [Calendar](21-calendar-and-appointments.md) | [Recurring tickets, requests and approvals](12-recurring-requests-catalog-and-approvals.md), [Problems and changes](13-problems-changes-and-csat.md), [Managed devices](50-managed-devices-overview-and-alerts.md) |
| **Documentation and asset owner (A)** | [Departments and people](22-departments-and-people.md) | [Knowledge Base](30-knowledge-base.md), [Assets](32-assets.md), [Credentials](31-credentials-printers-and-network-drives.md) | [Locations, vendors, licenses, domains, certificates](33-locations-vendors-licenses-domains-certificates.md), [Networks, racks, services, contracts, files](34-networks-racks-services-contracts-files.md), [Price Quotes](35-price-quotes.md) |
| **People and HR lead (A)** | [Departments and people](22-departments-and-people.md) | [Import, lifecycle workflows and org chart](23-people-import-lifecycle-workflows-and-org-chart.md), [Org chart](24-org-chart.md) | [HR requests](12-recurring-requests-catalog-and-approvals.md), [Portal for leads](71-portal-for-leads-hr-requests-and-approvals.md) |
| **Training author (A, D)** | [Training overview and permissions](40-training-overview-and-permissions.md) | [Courses and content](41-courses-and-content.md), [Quizzes, library, paths, badges and covers](42-quizzes-question-library-paths-badges-and-covers.md) | [Assignments](43-assignments-rules-and-reminders.md), [Records and certificates](44-records-sessions-certificates-and-reports.md) |
| **Training administrator or trainer (A, D)** | [Assignments, rules and reminders](43-assignments-rules-and-reminders.md) | [Records, sessions, certificates and reports](44-records-sessions-certificates-and-reports.md), [Kiosks, devices, PINs](45-kiosks-devices-pins-and-fleet-links.md), [Learner and trainer experience](46-the-learner-and-trainer-experience.md) | [Training administration and Odoo](47-training-administration-and-odoo.md) |
| **Endpoint and network administrator (A, B)** | [Managed devices and alerts](50-managed-devices-overview-and-alerts.md) | [Installing the agent and fleet](51-endpoint-agent-installing-and-fleet.md), [Policies, scripts, schedules, checks](52-rmm-policies-scripts-schedules-and-checks.md), [Patching, software, logs, hypervisors](53-patching-software-logs-and-hypervisors.md) | [Remote access and RivetPanel](54-remote-access-meshcentral-and-rivetpanel.md), [Intune, MDM, UniFi, backups, third-party RMM](55-intune-mdm-unifi-backups-and-third-party-rmm.md), [Administration: endpoint agent](56-administration-endpoint-agent.md), [Agent updates](57-agent-updates-how-they-work.md) |
| **Manager or reporting reader (A)** | [Dashboard and widgets](60-dashboard-and-widgets.md) | [Reports, saved views, exports, schedules](61-reports-saved-views-exports-and-schedules.md), [Report reference](62-report-reference.md) | [Power BI and reporting views](63-power-bi-and-reporting-views.md) |
| **System administrator (B)** | [First-time setup](00-first-time-setup.md), [Settings reference](90-settings-reference.md) | [Users, roles, department logins](80-users-roles-and-department-logins.md), [Sign-in security and SSO](81-sign-in-security-and-single-sign-on.md), [Mail intake and templates](91-mail-intake-and-email-templates.md) | [Ticketing setup](92-ticketing-setup-templates-and-categories.md), [Backups, updates, jobs, server](93-backup-update-jobs-and-server.md), [Audit, compliance and trust](82-audit-compliance-and-trust.md), [Quality and SSO provider](83-quality-module-and-sso-provider.md), [Portal administration](72-portal-administration.md) |
| **Automation and integration administrator (B)** | [Automation and event rules](100-automation-and-event-rules.md) | [Webhooks, chat and notifications](101-webhooks-chat-and-notifications.md), [Directory, Entra, Intune and Odoo](102-directory-entra-intune-and-odoo.md), [AI and Remote MCP](103-ai-and-remote-mcp.md) | |
| **Employee or department lead (C)** | [Employee portal for employees](70-employee-portal-for-employees.md) | [Portal for leads, HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md) | |
| **Integrator (E)** | [API: getting started](110-api-getting-started.md) | [API reference guide](111-api-reference-guide.md) | [AI and Remote MCP](103-ai-and-remote-mcp.md), [Webhooks](101-webhooks-chat-and-notifications.md) |

## All pages

### Start here

| Page | What it covers |
|---|---|
| [First-time setup](00-first-time-setup.md) | Install options, the browser installer step by step, and the jobs to finish afterwards. |
| [Signing in and the app shell](01-signing-in-and-the-app-shell.md) | Sign-in, two-step sign-in, the sidebar and its three scopes, the command palette, search, notifications and shared list controls. |
| [Your account](02-your-account.md) | Details, password, MFA and recovery codes, passkeys, sessions, preferences, activity. |

### Service desk

| Page | What it covers |
|---|---|
| [Tickets list and views](10-tickets-list-and-views.md) | The ticket list and board, saved views, filters, bulk actions, new tickets, mail requests. |
| [Working a ticket](11-working-a-ticket.md) | Replies, time, tasks, worksheets, SLA, live chat, merge, guest links. |
| [Recurring tickets, requests and approvals](12-recurring-requests-catalog-and-approvals.md) | Tickets on a schedule, the Request service catalog, the Approvals inbox and HR requests. |
| [Problems, changes and CSAT](13-problems-changes-and-csat.md) | Root-cause tracking, change planning, satisfaction ratings. |

### Work, people and organization

| Page | What it covers |
|---|---|
| [Projects and tasks](20-projects-and-tasks.md) | Projects, milestones, the task board and task details, and your private My to-do list. |
| [Calendar and appointments](21-calendar-and-appointments.md) | The shared calendar and ticket appointments. |
| [Departments and people](22-departments-and-people.md) | Departments, their workspaces, people, moving and archiving. |
| [People import, lifecycle workflows and org chart](23-people-import-lifecycle-workflows-and-org-chart.md) | Importing people, onboarding and offboarding workflows. |
| [Org chart](24-org-chart.md) | The reporting-line chart. |

### Knowledge, assets and infrastructure

| Page | What it covers |
|---|---|
| [Knowledge Base](30-knowledge-base.md) | Writing, importing, sharing and versioning articles. |
| [Credentials, printers and network drives](31-credentials-printers-and-network-drives.md) | The encrypted vault and two small reference lists. |
| [Assets](32-assets.md) | Devices: who has them, where they are, how they connect. |
| [Locations, vendors, licenses, domains and certificates](33-locations-vendors-licenses-domains-certificates.md) | The records around your devices, with expiry tracking. |
| [Networks, racks, services, contracts and files](34-networks-racks-services-contracts-files.md) | Network layout, rack diagrams, service dependencies, contracts, documents. |
| [Price Quotes](35-price-quotes.md) | The small tool that replaced billing. |

### Training

| Page | What it covers |
|---|---|
| [Training overview and permissions](40-training-overview-and-permissions.md) | Turning Training on, permission levels and a map of every Training page. |
| [Courses and content](41-courses-and-content.md) | Building and publishing courses and required documents. |
| [Quizzes, question library, paths, badges and covers](42-quizzes-question-library-paths-badges-and-covers.md) | Quizzes, learning paths, achievements and the cover library. |
| [Assignments, rules and reminders](43-assignments-rules-and-reminders.md) | Who must take what, by when. |
| [Records, sessions, certificates and reports](44-records-sessions-certificates-and-reports.md) | Checking completion, certificates and the compliance matrix. |
| [Kiosks, devices, PINs and fleet links](45-kiosks-devices-pins-and-fleet-links.md) | The training kiosk and the devices that run it. |
| [The learner and trainer experience](46-the-learner-and-trainer-experience.md) | What learners and trainers see. |
| [Training administration and Odoo](47-training-administration-and-odoo.md) | The Administration → Training settings and Odoo links. |

### Managed devices

| Page | What it covers |
|---|---|
| [Managed devices overview and alerts](50-managed-devices-overview-and-alerts.md) | The Managed devices menu and the unified alert centre. |
| [Endpoint agent: installing and fleet](51-endpoint-agent-installing-and-fleet.md) | Adding devices, installers, approval and the Agent Fleet. |
| [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md) | Automating work on devices. |
| [Patching, software, logs and hypervisors](53-patching-software-logs-and-hypervisors.md) | Patch compliance, software deployment, logs. |
| [Remote access and RivetPanel](54-remote-access-meshcentral-and-rivetpanel.md) | Remote sessions and the panel. |
| [Intune, MDM, UniFi, backups and third-party RMM](55-intune-mdm-unifi-backups-and-third-party-rmm.md) | Other device and backup sources. |
| [Administration: endpoint agent](56-administration-endpoint-agent.md) | Agent settings for administrators. |
| [Agent updates: how they work and how to roll one out](57-agent-updates-how-they-work.md) | Where agent builds come from, rings and rollout percent, every condition for an offer, failed updates, why a device is not offered an update, logs, audit events and a safe rollout routine. |
| [Agent updates: how they work](57-agent-updates-how-they-work.md) | Where builds come from, rings, rollout percent, failures and why a device is not updated. |

### Dashboard and reports

| Page | What it covers |
|---|---|
| [Dashboard and widgets](60-dashboard-and-widgets.md) | Arranging your dashboard. |
| [Reports, saved views, exports and schedules](61-reports-saved-views-exports-and-schedules.md) | Filters, PDF and CSV, scheduled reports. |
| [Report reference](62-report-reference.md) | Every report and how to read it. |
| [Power BI and reporting views](63-power-bi-and-reporting-views.md) | Feeding reporting tools. |

### Employee portal

| Page | What it covers |
|---|---|
| [Employee portal for employees](70-employee-portal-for-employees.md) | What employees see and do. |
| [Portal for leads, HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md) | Department leads' pages. |
| [Portal administration](72-portal-administration.md) | Switching the portal on, logins, announcements, preview. |

### Administration

| Page | What it covers |
|---|---|
| [Users, roles and department logins](80-users-roles-and-department-logins.md) | Accounts, roles and permissions. |
| [Sign-in security and single sign-on](81-sign-in-security-and-single-sign-on.md) | Password and MFA rules, identity providers. |
| [Audit, compliance and trust](82-audit-compliance-and-trust.md) | Audit logs, compliance status, retention. |
| [Quality module and SSO provider](83-quality-module-and-sso-provider.md) | The Quality integration and RivetIT as an identity provider. |
| [Settings reference](90-settings-reference.md) | The Settings hub, modules, company details, notifications. |
| [Mail intake and email templates](91-mail-intake-and-email-templates.md) | Outgoing and incoming mail. |
| [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md) | Statuses, SLAs, templates, categories. |
| [Backups, updates, jobs and the server](93-backup-update-jobs-and-server.md) | Backups, the Update page, cron, Redis. |

### Automation, integrations and API

| Page | What it covers |
|---|---|
| [Automation and event rules](100-automation-and-event-rules.md) | Rules that act on events. |
| [Webhooks, chat and notifications](101-webhooks-chat-and-notifications.md) | Outbound webhooks, Slack and Teams. |
| [Directory, Entra, Intune and Odoo](102-directory-entra-intune-and-odoo.md) | Directory and business-system links. |
| [AI and Remote MCP](103-ai-and-remote-mcp.md) | AI providers and the MCP endpoint. |
| [API: getting started](110-api-getting-started.md) | Keys, tokens, the first call, limits. |
| [API reference guide](111-api-reference-guide.md) | Endpoint families and scopes. |

## How it works, how to run it, and exact answers

The task pages above explain how to do things. These three sections explain the system itself, and give exact answers.

| Section | Read it when you want to know |
|---|---|
| [How RivetIT works](concepts/README.md) | What runs where, how permissions are checked, how sign-in, encryption keys, the audit log, the API, mail, tickets, backups and the endpoint agent really work. Each page has a flow chart and a one-minute version. |
| [Running RivetIT](operators/README.md) | Installing, hardening, upgrading, backing up and recovering the server; the command-line tools; every configuration option. |
| [Answers](answers/README.md) | [Facts and limits](answers/facts-and-limits.md), the [FAQ](answers/faq.md), [troubleshooting](answers/troubleshooting.md) and the [glossary](answers/glossary.md): exact values and the answers people most often get wrong. |

## Settings reference

Looking for what a single setting does? The [settings reference](reference/README.md) lists every administration setting in one line each, with a longer entry for the settings that matter or can cause trouble, covering general settings, mail, tickets, users and security, the portal, training, endpoints, integrations and maintenance.

## How to read the pages

- **Words in bold** are labels exactly as they appear on screen, for example **New Ticket**. An arrow shows a menu path: Administration → Settings → **Modules**.
- **Numbered call-outs.** Screenshots carry red numbered badges. The text below the picture says what each one points to, as **(1)**, **(2)** and so on.
- **Who can use it.** Each page names the permission module and the level it needs (Read, Modify or Full). Administrators can see everything; other roles see only what an administrator has granted. See [Roles and what you see](01-signing-in-and-the-app-shell.md#roles-and-what-you-see).
- **New in 26.10.** Where a feature is new or changed since the previous guide (release 26.10.14), the page says so. Items that arrived in 26.10.84 to 26.10.91 are marked the same way and the guide has been brought up to 26.10.91.
- **Notes about odd behaviour.** Where the application does something surprising, the page says so plainly in a **Note**, so you do not lose time wondering whether you did something wrong.
- **UNVERIFIED LIVE.** Some features need an outside service (Microsoft 365, Odoo, Slack, real endpoint agents, mail servers). The guide documents them from the application's own screens with example data and marks anything it could not test against the live service.
- **Names.** RivetIT calls a client a **Department**, an employee a **Person**, and a member of IT staff an **Agent**.

## What this edition covers

This guide documents RivetIT as an internal IT platform. **Billing, invoicing, payments, expenses, accounting, CRM and payroll are not part of this edition** and are not covered. Billing and its menus were removed in 26.10.69; **Price Quotes** is a small, separate tool and the one exception. A few leftovers of the old billing features (such as the Expense tab on the Categories page or a Billing tick on a contact) are still visible; ignore them. The CRM and payroll menus are switched off in this edition and cannot be turned on.

All the names, addresses and numbers in the screenshots belong to a made-up company, Summit Ridge Manufacturing. None of it is real.

## Screenshots without call-outs

The numbered red call-outs are drawn on top of the pictures in `images/`. A second copy of every picture, with the same folder and file names but no call-outs, is in [`images-clean/`](images-clean/README.md), for reuse outside the guide (a web site, slides).

## Keeping the screenshots current

The pictures are generated, not drawn by hand. One command builds a demo instance and another re-shoots every image, so they can be refreshed whenever the interface changes. See [tools/README.md](tools/README.md).
