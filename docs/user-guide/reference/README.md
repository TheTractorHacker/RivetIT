# RivetIT settings reference

Every setting in the RivetIT administration area, one line each, with a longer entry for the settings that matter or can cause trouble. The task guides explain how to do things; this reference answers "what does this setting do, and should I change it?".

## How to read an entry

- **Brief row:** every setting has one: its name as shown on screen, its default, and what it does and when to change it.
- **Detailed block:** settings that affect security, data, mail, money, SLA clocks, updates or integrations also get a block with what it affects, the default, an example and what goes wrong if it is set badly.
- **Notes** flag behaviour that is surprising, and **not verified** marks things that need an outside service the demo does not have.
- Screenshots show the settings page once; the task guides show the workflows.

## Chapters

| Chapter | Settings | Detailed blocks | What it covers |
|---|---|---|---|
| [General, appearance, modules and custom fields: settings reference](01-general-and-appearance.md) | 60 | 18 | This chapter lists every setting on the general pages of **Administration → Settings**: company details, language and region, theme, appearance, defaults, modules, calendar sync, custom fields and cus |
| [Mail, notifications and templates: settings reference](02-mail-and-notifications.md) | 68 | 13 | This chapter lists every setting on the pages that control how RivetIT sends email, reads mailboxes, tells staff about events and words its ticket emails: **Settings → Mail**, **Settings → Notificatio |
| [Tickets, SLA, catalog and request settings: settings reference](03-tickets-and-service-desk.md) | 162 | 21 | This chapter lists every setting that shapes the service desk in RivetIT: how tickets are numbered, assigned, closed and rated; the statuses, labor types and categories agents pick from; the business- |
| [Users, roles, sign-in security, compliance and audit: settings reference (part A)](04-users-roles-and-security-a.md) | 50 | 18 | This chapter lists every setting on the pages that decide who can sign in to RivetIT, what they can do, how long they stay signed in and what is recorded about it: **Users**, **Roles**, **API Keys**,  |
| [Users, roles, sign-in security, compliance and audit: settings reference (part B)](04-users-roles-and-security-b.md) | 66 | 7 | Part B of the chapter that starts in [part A](04-users-roles-and-security-a.md) (Security, Users, Roles, API Keys, Identity provider). |
| [Portal, onboarding and document templates: settings reference](05-portal-and-templates.md) | 142 | 18 | This chapter lists every setting that shapes the employee (department) portal and the reusable templates RivetIT keeps: employee workflow templates, onboarding, project, contract, document, vendor and |
| [Training (LMS): settings reference](07-training.md) | 60 | 13 | Every setting for the Training module lives on one page, **Administration → Settings → Training**. |
| [Endpoints and RMM: settings reference (part 1 of 2)](08-endpoints-and-rmm-a.md) | 45 | 7 | This chapter lists every setting on **Administration → Settings → Endpoint agent**, the control room of the built-in RivetIT agent and the whole **Managed devices** area, plus the small **Integration  |
| [Endpoints and RMM: settings reference (part 2 of 2)](08-endpoints-and-rmm-b.md) | 44 | 5 | This is the second half of the Endpoint agent settings reference. |
| [Integrations, automation, webhooks, AI, MCP and chat: settings reference (part 1)](09-integrations-automation-ai-a.md) | 88 | 20 | This chapter lists every setting on the pages that connect RivetIT to other systems or let it act by itself. |
| [Integrations page: settings reference (part 2)](09-integrations-automation-ai-b.md) | 58 | 11 | This part covers **Administration → Settings → Integrations**, the page where RivetIT connects to outside systems it reads from: third-party RMM tools, Comet backup, Sophos Central firewalls, UniFi, M |
| [Backups, updates, jobs and server maintenance: settings reference](10-operations-and-maintenance.md) | 47 | 15 | This chapter lists every setting on the Maintenance pages that have settings: **Backups** (including remote storage, the restore drill and recovery alerts), **Update** (release channel), **Scheduled j |

## Worked example: staged agent updates

The release **Rollout %** is a fixed per-device bucket, so a pilot ring at 10% leaves most test devices outside the rollout. See [Agent updates and rings](08-endpoints-and-rmm-a.md#agent-updates-and-rings-the-rollout-percentage) in the endpoints chapter.

## Keeping the reference complete

`python3 docs/user-guide/tools/check-reference.py` lists every settings field found in `admin/` that is not documented here. Settings that need no entry are listed with a reason in [coverage-exclusions.txt](coverage-exclusions.txt).
