# Administration: Settings Reference

The Administration area is where an administrator decides which parts of RivetIT are switched on, how the company appears, which emails and alerts go out, and how the server is kept healthy. This page is a tour of the **Settings** directory and a reference for its everyday pages: company details, language and region, theme, appearance, defaults, modules, notifications and custom fields. Mail has its own guide, [Mail Intake and Email Templates](91-mail-intake-and-email-templates.md). Ticketing set-up is in [Ticketing Set-up, Templates and Categories](92-ticketing-setup-templates-and-categories.md). Backups, updates, scheduled jobs and the server pages are in [Backups, Updates, Jobs and Server Status](93-backup-update-jobs-and-server.md).

| | |
|---|---|
| **Where to find it** | Click your name at the top right, then **Administration**. The Administration sidebar replaces the normal sidebar. The **Administration** arrow at its top returns you to the app. |
| **Who can use it** | Administrators only: users whose role is flagged as Administrator (Administration → **Roles**). Anyone else who opens an `/admin/` address sees "You don't have access to this page". There are no Read, Modify or Full levels here, because the permission modules of the role editor do not apply to administrators. |
| **Turn it on** | Nothing to enable. Some tiles appear only when a module is on (see [Turn modules on or off](#turn-modules-on-or-off)). |


> **Every setting, one by one.** This page is a tour of the settings hubs. For each individual setting, with defaults and what goes wrong when it is set badly, see the [settings reference](reference/README.md).

## What it's for

- Switch modules on or off, and set company details, language, time zone and look.
- Decide which notifications go out and turn on the scheduler that sends them.
- Reach every other configuration page (mail, security, webhooks, AI, training, the endpoint agent) from one directory.
- Keep an at-a-glance check on whether the essentials are set up.

New in 26.10: the four configuration directories (Settings, Ticketing, Templates, Tags & Categories, plus Maintenance) now share one layout with a filter box, a jump bar and a "Needs attention" strip. There are many new tiles (Automation, Event rules, Job queue, Email Templates, Employee portal, Portal announcements, Remote MCP, Endpoint agent, Chat, Compliance status). The Invoices, Quotes, Billing, Taxes and Payment tiles are gone because billing was removed in 26.10.69.

New in 26.10.84 to 26.10.91: the **IT department details** tile, tiles for **Compliance framework**, **Security and trust** and **Reporting / Power BI**, the **RivetDocs** tile (the page can be saved once database update 2.6.256 has run) and the **Quality** and **Single sign-on provider** menu entries that appear only with the Quality module on. The **Telemetry** page is gone.

## A quick tour

![The user menu open, with the Administration entry highlighted](images/admin-config/01-open-administration.png)

*Figure 1 — Open the user menu (1) and choose **Administration** (2). The entry is shown only to administrators.*

The Administration sidebar has two groups. **ACCESS** holds **Users**, **Roles**, **API Keys**, **Single sign-on provider**, **Quality** and **API Docs**. **Single sign-on provider** and **Quality** are listed only while the **Quality** module is on (see [Turn modules on or off](#turn-modules-on-or-off)). These are covered in the guides for [users and roles](80-users-roles-and-department-logins.md) and [API keys](110-api-getting-started.md). **CONFIGURATION** holds five entries, each of which opens a directory of tiles:

| Sidebar entry | What its directory holds | Covered in |
|---|---|---|
| **Tags & Categories** | Tags, Categories, Custom links, AI settings, People import, Employee workflow templates | [92](92-ticketing-setup-templates-and-categories.md#categories); AI in [103](103-ai-and-remote-mcp.md) |
| **Ticketing** | Ticket statuses, Labor types, Ticket automation, Mailboxes, Mail requests, SLA policies, Business hours, Holidays | [92](92-ticketing-setup-templates-and-categories.md) and [91](91-mail-intake-and-email-templates.md) |
| **Templates** | Ticket templates, Service catalog, Canned responses, Worksheet templates, Contract, Project and Document templates, Onboarding, Vendor and License templates | [92](92-ticketing-setup-templates-and-categories.md#templates-and-canned-responses) |
| **Maintenance** | Scheduled jobs, Mail queue, Email log, Audit log, Audit trail, App log, Debug, Server status & tasks, Redis, Backups, Credential restore, Update | [93](93-backup-update-jobs-and-server.md); logs in [82](82-audit-compliance-and-trust.md) |
| **Settings** | Four groups of tiles, described next | This page and the guides linked in the table below |

Custom links you create with the location **Admin Nav** appear below these entries in the sidebar.

![The Settings directory with numbered call-outs](images/admin-config/02-settings-hub.png)

*Figure 2 — The Settings directory. (1) **Settings** in the sidebar. (2) The status strip: it reads "Needs attention" with a yellow chip for each tile that reports a problem, or "Everything essential is set up". (3) The filter box. (4) Jump links to the four groups. (5) A tile; the green chip under it is its status.*

Each tile shows a title, a one-line description and, for some, a status chip: **Complete**, **America/Chicago** (the time zone), **Sending on, receiving off**, **4 active** (webhooks), **On** or **Off**. A yellow chip counts toward the "Needs attention" strip. The page also shows how many tiles it lists, for example "33 pages".

![The Settings directory filtered to the word mail](images/admin-config/03-settings-filter.png)

*Figure 3 — Typing in the filter box (1) hides tiles that do not match; the counter (2) reads "2 of 37 shown". The filter looks at the tile title, its description and the page name.*

Since 26.10.84 the **Access & communication** group also carries tiles for **Compliance framework**, **Security and trust** and **Reporting / Power BI**, which used to be reachable only by address or search. A few other pages still have no tile; press Ctrl+K (the command palette) or use **Search everywhere** at the top of the page and type the name to jump to them.

Tiles appear only when they apply. **Ticketing** and **Projects** need the Ticketing module. **Identity provider**, **Employee portal**, **Portal announcements** and **Portal preview** need the Department Portal. **Knowledge Base** needs the Knowledge Base permission.

## Common tasks

### Turn modules on or off

1. Go to **Settings → Modules**.
2. Switch each module on or off.
3. Click **Save**. The change applies to everyone at once.

![The Modules page with numbered call-outs](images/admin-config/09-modules.png)

*Figure 4 — Modules. (1) Return to the app. (2) **Show IT Documentation**. (3) **Show Training (LMS)**. (4) **Enable Remote MCP**, marked **Experimental**. (5) **Save**.*

| Switch | What it turns on or off |
|---|---|
| **Show IT Documentation** | Passwords (credentials), assets, networks, documents and the other documentation sections in the agent menu, and the same sections in each department workspace. |
| **Show Ticketing** | Tickets, the ticket board and everything that depends on them, including Projects, **Settings → Ticketing** and **Settings → Projects**. Hiding it deletes nothing. |
| **Show Knowledge Base** | A Knowledge Base for agents and departments: per-department articles plus a Central (company-wide) library. |
| **Show Training (LMS)** | Courses, quizzes, assignments, records, certificates and the training kiosk. Visible only to roles with the Training permission. |
| **Show Quality (quality system integration)** | The Quality pages in the department portal, linked to your separate quality management system. Off by default; set it up under **Quality** first. Turning it off keeps every setting. |
| **Show Live Chat on Tickets** | A real-time chat panel on ticket views, next to the normal email-style replies. |
| **Enable Department Portal** | The employee portal, plus the portal tiles listed above. |
| **Enable Remote MCP** (**Experimental**) | Optional read-only access for AI clients. It needs an OAuth provider and server configuration, and live testing is still pending. See [AI and Remote MCP](103-ai-and-remote-mcp.md). |

A switch hides menu entries; it does not delete data. Switching a module back on restores its pages and everything in them. Even with a switch on, a person still needs the matching permission in their role to see the menu entry. The Training switch is offered only when the Training pages are installed. Other modules (RMM, Intune, UniFi, ManageEngine MDM, Comet) are switched in their own settings pages, not here.

Note: CRM, Payroll, Accounting and ticket-charge billing cannot be switched on. The app forces them off every time **Modules** is saved, and there is no toggle. They are not part of this edition.

### Update company details

1. Go to **Settings → Company details**.
2. Edit the name, address, phone, email, website and tax ID. Choose a logo (JPG or PNG) if you want one. It appears on the sign-in page, in the agent sidebar and on the employee portal. A dark logo can vanish on those dark surfaces; fix that with **Logo Background** under Appearance.
3. In **IT & Directory**, set the Microsoft/Entra Tenant ID, the default email domain and the security and HR contact emails. They are used by directory sync and employee-lifecycle notifications once those are configured.
4. Click **Save company details**.

![The Company Details form with numbered call-outs](images/admin-config/04-company-details.png)

*Figure 5 — Company Details. (1) The logo upload. (2) The company name, the only required field. (3) The Entra tenant ID. (4) **Save company details**. The IT & Directory values were typed in for the picture and not saved.*

The company country matters elsewhere: it pre-selects the country when you load holidays for SLA calendars (see [Holidays](92-ticketing-setup-templates-and-categories.md#holidays)). The **Company details** tile shows **Complete** once phone, email and address are all filled in; otherwise it shows what is missing.

### Set language, currency and time zone

Go to **Settings → Language & region**.

![The Language and region page with numbered call-outs](images/admin-config/05-language-region.png)

*Figure 6 — Language & region. (1) **Language** (the locale used for number and date formats). (2) **Currency**. (3) **Timezone**. (4) The WhatsApp switch in the **Phone Numbers** card.*

The **Timezone** is the company time zone. The app uses it wherever it displays a time, and it is also the time zone chip on the Settings directory. The **Phone Numbers** card has its own **Save**. It sets the **Default Country Code** used to pre-fill and group new phone fields, and **Enable WhatsApp click-to-chat links** shows a WhatsApp icon beside mobile numbers.

### Change the look and the start page

- **Settings → Appearance** sets the accent colour (fifteen presets, or a custom hex code that overrides the preset), the **Card Corner Radius** (optional; default 14 px), the **Logo Background** and the **Dark Mode** default.
- **Settings → Theme** is an older, second picker: seventeen colour names and a favicon upload (an `.ico` file, square). Picking a colour saves at once, and it writes the same accent setting as Appearance, so whichever you save last wins. Use Appearance for everyday changes and Theme for the favicon.
- **Settings → Defaults** sets where people land after sign-in, and a default calendar.

![The Appearance page with numbered call-outs](images/admin-config/07-appearance.png)

*Figure 7 — Appearance. (1) Preset accent colours. (2) A custom hex colour overrides the preset. (3) The company-wide dark mode default; individual users can still choose their own in their Preferences.*

The sign-in page and agent sidebar are dark, so the company logo sits on a backing there: white by default (the **#FFFFFF** field, with a reset arrow), any colour you pick, or tick **No backing** to show a light or transparent logo directly on the backdrop.

![The Theme page](images/admin-config/06-theme.png)

*Figure 8 — Theme: the colour names, and the **Favicon** card with **Upload Icon**.*

![The Defaults page with numbered call-outs](images/admin-config/08-defaults.png)

*Figure 9 — Defaults. (1) **Start Page**. (2) **Calendar**. (3) **Net Terms**, a leftover from the removed billing features.*

The **Start Page** choices are **Dashboard (each user arranges their own widgets)**, **Support Tickets** and **Department Management**. The **Calendar** is pre-selected on new calendar events. **Net Terms** and **Department Hourly Rate** are leftovers: they pre-fill the department form but this edition has no billing, so leave them alone.

### Choose which notifications go out

1. Go to **Settings → Notifications**.
2. Set the options you need, then click **Save Settings**.

![The Notification Settings form with numbered call-outs](images/admin-config/10-notifications.png)

*Figure 10 — Notification Settings. (1) The scheduler switch. (2) The alert email for new tickets. (3) Emails to departments. (4) Expiry alerts.*

| Setting | What it does |
|---|---|
| **Enable Cron Job** | Master switch for scheduled work: reminders, expiry alerts, recurring tickets, ticket automation, automatic backups and sending queued email. Off by default. The server must also run the cron scripts. See [Scheduled jobs](93-backup-update-jobs-and-server.md#scheduled-jobs-cron). |
| **New Ticket Alert Email** | Emails this address whenever a ticket is created. Leave it blank for none. **Settings → Ticketing** has the same field; both edit one setting. |
| **Department Portal Notifications** | Emails departments automatically when their tickets are opened or closed. |
| **Domain & Certificate Expiry** | In-app alerts at 1, 7 and 45 days before a domain or SSL certificate expires. |

Below the form is the **Mobile App Push Notifications** card. It sends push messages to staff phones through a Firebase project and shows setup steps for a service-account key. It depends on a Firebase project and the mobile app, so it is not exercised in this guide (**UNVERIFIED LIVE**).

![The In-App Notifications card](images/admin-config/11-notifications-inapp.png)

*Figure 11 — In-App Notifications. (1) The card. (2) **Save Categories**. Each switch is a category: Tickets, Expirations, Backups, Training, System & Admin.*

Staff can switch on the bell for a category only when it is switched on here. Turning a category off hides it in-app for everyone, independently of mobile push.

### Custom fields

Go to **Settings → Custom fields** (in the Workflows group). You can define **Text** fields for **Assets** or **Departments**.

![The Custom fields page](images/admin-config/12-custom-fields.png)

*Figure 12 — Custom fields. The yellow notice says it plainly: stored only, not shown on records yet.*

The definitions are saved, but no asset or department page displays or edits values for them in this release. Do not rely on them.

### Other settings pages

| Tile | What it holds | Covered in |
|---|---|---|
| **Ticketing** | Ticket numbering, defaults, auto-close, CSAT, kanban | [92](92-ticketing-setup-templates-and-categories.md#ticket-settings) |
| **Projects** | A **Project Prefix** (letters before the number) and the **Next Number**, for example PRJ-8 | [Projects and Tasks](20-projects-and-tasks.md) |
| **Training** | Seven sections: General & media, Compliance & assignments, Employee links (Odoo), Kiosk & sign-in, Certificates, Reminders & automation, Records ledger | [47](47-training-administration-and-odoo.md) |
| **Knowledge Base** | **Enable the Knowledge Base**, and a read-only summary of who can see articles | [Knowledge Base](30-knowledge-base.md) |
| **Security**, **Identity provider** | Sign-in rules, single sign-on | [81](81-sign-in-security-and-single-sign-on.md) |
| **Compliance**, **Compliance status**, **Compliance framework**, **Security and trust** | Retention presets, checks, framework profile, security statement | [82](82-audit-compliance-and-trust.md) |
| **Reporting / Power BI** | Read-only reporting views and a database login for Power BI or ODBC | [63](63-power-bi-and-reporting-views.md) |
| **IT department details** | Who people contact for IT help: name, phone, email, hours. The onboarding packet's "Need help?" box shows them in place of the company details | [reference](reference/01-general-and-appearance.md#it-department-details) |
| **RivetDocs** | Optional link to a separate RivetDocs documentation app: **Show the RivetDocs link on client pages** and **RivetDocs address**. Off by default. Run the database update (2.6.256 or later) first, otherwise the page shows only "Run the database update first" | [reference](reference/01-general-and-appearance.md#rivetdocs) |
| **Automation**, **Event rules**, **Job queue** | Rules, run log, background queue | [100](100-automation-and-event-rules.md); job queue in [93](93-backup-update-jobs-and-server.md#job-queue) |
| **Mail**, **Email Templates** | Sending, receiving, and the emails RivetIT sends | [91](91-mail-intake-and-email-templates.md) |
| **Employee portal**, **Portal announcements**, **Portal preview** | Home page sections, announcements, preview | [72](72-portal-administration.md) |
| **Integrations**, **Endpoint agent**, **Remote access (MeshCentral) setup**, **Calendar sync**, **Webhooks**, **Chat**, **AI**, **Remote MCP** | Connections to other systems | [56](56-administration-endpoint-agent.md), [101](101-webhooks-chat-and-notifications.md), [102](102-directory-entra-intune-and-odoo.md), [103](103-ai-and-remote-mcp.md) |

## Reference

| Status chip on a Settings tile | Meaning |
|---|---|
| Green with a tick | Set up (for example **Complete**, **On**, **4 active**) |
| Yellow with an exclamation mark | Needs attention; also listed in the "Needs attention" strip (for example **Email sending not set up**) |
| Grey | Off or not configured (for example **Not configured**, **Sharing off**) |

| Page | Fields and defaults |
|---|---|
| IT department details | Name, phone, email and hours of the IT help desk, all optional; shown in the onboarding packet's "Need help?" box |
| RivetDocs | A switch for the **Open in RivetDocs** link on department pages and the RivetDocs address (http or https) |
| Company details | Name (required), address, city, state or province, postal code, country, phone, email, website, tax ID; Entra tenant ID, default email domain, security and HR contact emails |
| Language & region | Language, Currency, Timezone; default phone country code and WhatsApp links |
| Appearance | Accent preset or custom hex; card corner radius (default 14 px); logo background (default white) or **No backing**; dark mode default (off) |
| Defaults | Start page, calendar, net terms, department hourly rate |
| Notifications | Cron switch (off), new-ticket alert email (blank), department notifications, expiry alerts, in-app categories |

## Tips and good practice

- Turn on **Enable Cron Job** early. Missing emails, reminders and recurring tickets usually mean the scheduler is off.
- Set the time zone before you create SLA calendars and schedules.
- Tell your team before you switch a module off, because its pages vanish for everyone.
- Check the "Needs attention" strip after every change to mail, security or integrations.
- Never paste API keys or secrets into tickets or screenshots.

## Related guides

- [Mail Intake and Email Templates](91-mail-intake-and-email-templates.md)
- [Ticketing Set-up, Templates and Categories](92-ticketing-setup-templates-and-categories.md)
- [Backups, Updates, Jobs and Server Status](93-backup-update-jobs-and-server.md)
- [Users, Roles and Department Logins](80-users-roles-and-department-logins.md)
