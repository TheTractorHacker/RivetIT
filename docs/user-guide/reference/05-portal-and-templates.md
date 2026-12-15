# Portal, onboarding and document templates: settings reference

This chapter lists every setting that shapes the employee (department) portal and the reusable templates RivetIT keeps: employee workflow templates, onboarding, project, contract, document, vendor and license templates. It also covers the bulk tools that feed them (People import, Start for many people), plus the Knowledge Base switch and the project ID prefix, because both show up in the portal and in projects. The task guides are [Portal administration](../72-portal-administration.md), [the employee view](../70-employee-portal-for-employees.md), [leads, HR requests and approvals](../71-portal-for-leads-hr-requests-and-approvals.md), [Departments and people](../22-departments-and-people.md) and [People import, lifecycle workflows and the org chart](../23-people-import-lifecycle-workflows-and-org-chart.md).

**How to read this chapter.** Each page has a table with one row per setting: the label on screen, the real default, and what it does. Settings that can bite (security, sign-in, live systems in Odoo or Okta, numbering, SLA hours that become contract text) also have a detailed block under the table, linked from the row. Every page in this chapter needs the **administrator** role; the workflow, bulk and import pages also need **Departments (module_client) edit** access. Pages are shown with demo data from the "Summit Ridge" demo company.

**New in this release:** HR requests from the portal, portal announcements, automatic lifecycle events, the Okta connector, bulk start of workflows and the built-in starter templates. **New in 26.10.84-91:** the switch **Use workflows for onboarding and offboarding** (off by default), the Workflows page, Clone for workflow templates, the "Open an onboarding / offboarding ticket" presets and the **Onboarding packet** wording page.

## Employee portal

**Where:** Administration → Settings → Employee portal. **Permission:** Administration (administrator role; module_admin). **Turn on:** the department portal itself must be on (Settings → Modules); the tile is hidden while it is off.

![Employee portal settings](../images/reference/portal-templates/01-employee-portal.png)

*Figure 1: Employee portal settings: home page sections, onboarding requests and HR requests.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Home page sections** (eight switches) <!--f:settings_portal.php#sections[]--> | All eight on | Picks which blocks an employee sees on the portal Home page. Switch one off to hide it for everyone. [Details](#home-page-sections) |
| **Allow onboarding requests from the portal** <!--f:settings_portal.php#onboarding_requests--> | Off | Lets managers and department administrators request onboarding for a new hire from the portal. Hidden in the portal while **Use workflows for onboarding and offboarding** is off. [Details](#allow-onboarding-requests-from-the-portal) |
| **Onboarding workflow to start** <!--f:settings_portal.php#onboarding_template_id--> | None (open a ticket instead) | Which active onboarding workflow starts for a portal onboarding request. Only active onboarding templates are offered. |
| **Allow HR requests from the portal** <!--f:settings_portal.php#hr_requests--> | Off | Lets managers and department administrators ask HR for an onboarding, offboarding or role-change workflow. While **Use workflows for onboarding and offboarding** is off, only role-change requests are offered. Greyed out until the database update is applied. [Details](#allow-hr-requests-from-the-portal) |

#### Home page sections
- **What it affects:** the Home page of every employee in the portal. The sections are My open requests, Waiting on me, My devices, My onboarding / offboarding checklist, My training due, Request something, Announcements and Help articles. Each shows only that person's own data.
- **Default:** all eight on (database default `requests,approvals,devices,onboarding,training,catalog,announcements,kb`). Saving with every switch off stores an empty list and the Home page then shows none of these blocks. Only a missing setting (an install that has not applied the database update) shows all eight.
- **Example:** switch off "My devices" if you do not track assets for employees.
- **If set badly:** employees ask where a block went. Help articles also needs the Knowledge Base module on, and Announcements shows nothing unless you have published one.
- **See also:** [Portal administration](../72-portal-administration.md), [the employee view](../70-employee-portal-for-employees.md).

#### Allow onboarding requests from the portal
- **What it affects:** managers (people with direct reports) and department administrators get an onboarding request form. The new hire is created in the requester's own department as a pre-hire.
- **Default:** off.
- **Example:** on, with "New Employee Onboarding" selected: a manager submits a request and the workflow starts; if the template has a manager approval task it waits for the new hire's manager.
- **If set badly:** with the template set to None, each request only opens a ticket, so nothing is created automatically. On save, a template that is not an active onboarding template (for example a forged id) is changed to None without a message.
- **See also:** [Leads, HR requests and approvals](../71-portal-for-leads-hr-requests-and-approvals.md).

#### Allow HR requests from the portal
- **What it affects:** requests wait in Service desk → HR requests for an agent with Departments edit access. Nothing starts and no person's record changes until it is approved.
- **Default:** off. Turning it on or off is written to the audit log.
- **If set badly:** left on with nobody watching the HR request queue, requests sit unanswered.
- **See also:** [Leads, HR requests and approvals](../71-portal-for-leads-hr-requests-and-approvals.md).

## Portal announcements

**Where:** Administration → Settings → Portal announcements (also the Announcements button on Employee portal). **Permission:** Administration. **Turn on:** the department portal.

![Portal announcements](../images/reference/portal-templates/02-announcements.png)

*Figure 2: The announcement form and the list of announcements with their state.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Title** <!--f:portal_announcements.php#title--> | Empty (required) | Headline shown on the portal. 200 characters at most. |
| **Importance** <!--f:portal_announcements.php#severity--> | Information | Information, Important or Urgent; changes the badge colour on the portal. |
| **Text** <!--f:portal_announcements.php#body--> | Empty (required) | Plain text, 4,000 characters at most. It is never treated as HTML. |
| **Who sees it** | All departments | All departments or one department. The department is the one on the signed-in contact, never taken from the request. |
| **Publish at (blank = now)** <!--f:portal_announcements.php#publish_at--> | Now | Schedule a notice for later; it shows as Scheduled until then. [Details](#publish-at-and-expires-at) |
| **Expires at (blank = never)** <!--f:portal_announcements.php#expires_at--> | Never | The notice leaves the portal at this time and shows as Expired in the list. Must be after the publish time. |
| **Pin to the top** <!--f:portal_announcements.php#pinned--> | Off | Keeps the notice above unpinned ones, whatever its date. |

#### Publish at and Expires at
- **What it affects:** when employees see the notice, and when it drops off their Home page. Announcements also appear in each employee's notification feed.
- **Default:** publish now, never expire. Remove (the red button) archives the notice for everyone; there is no undo in the list.
- **Example:** publish at 2026-12-18 07:00 and expire at 2027-01-14 for a training campaign. The demo list shows it as Scheduled.
- **If set badly:** an expiry on or before the publish time is refused ("The expiry must be after the publish time"). Without an expiry an old maintenance notice stays live forever; set one.
- **See also:** [Portal administration](../72-portal-administration.md).

## Department logins

**Where:** Administration → Users → Department logins tab (also reached from Settings search "Department logins"). **Permission:** Administration. **Turn on:** the department portal.

![Department logins list](../images/reference/portal-templates/03-department-logins.png)

*Figure 3: Department logins: supervisors and managers, with their sign-in badges.*

![New Department Login pop-up](../images/reference/portal-templates/04-new-department-login.png)

*Figure 4: The New Department Login pop-up.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Person** <!--f:modals/portal_user/portal_user_add.php#contact_id--> | New person | Pick someone already in the department (name, email, title fill in) or create a new person. Only people without a login are listed. |
| **Name \*** <!--f:modals/portal_user/portal_user_add.php#name--> | Empty | Display name of the login and the person. Required. |
| **Email \*** <!--f:modals/portal_user/portal_user_add.php#email--> | Empty | Sign-in username. Must be a valid address and unique among department logins. |
| **Title** <!--f:modals/portal_user/portal_user_add.php#title--> | Empty | Job title shown on the person's record. |
| **Role \*** <!--f:modals/portal_user/portal_user_add.php#portal_role--> | Supervisor | Supervisor sees the people who report to them; Manager sees the whole department. [Details](#role) |
| **Agent module access** <!--f:modals/portal_user/portal_user_add.php#user_role_id--> | None - portal only | Optionally attach an agent role so this login can also open parts of the agent app. [Details](#agent-module-access) |
| **Password \*** <!--f:modals/portal_user/portal_user_add.php#password--> | Empty | At least 8 characters. Nothing is e-mailed; hand it over separately. The dice button generates a readable one. [Details](#password-and-new-local-password) |
| **Require 2FA** <!--f:modals/portal_user/portal_user_add.php#force_mfa--> | Off | They must set up two-factor sign-in at first sign-in. |
| **New local password** <!--f:modals/portal_user/portal_user_edit.php#new_password--> | Blank (keep current) | Edit pop-up only. Sets a new password for a local login; blank keeps the old one. |

The Edit pop-up also has a sign-in method list (Local password, Microsoft Entra, OpenID Connect, Odoo employee, each shown only when that sign-in is configured), an OpenID Connect subject box, and a 2FA reset. Those are not form fields scanned for this chapter; see [Sign-in security and single sign-on](../81-sign-in-security-and-single-sign-on.md) and [Users, roles and department logins](../80-users-roles-and-department-logins.md).

#### Role
- **What it affects:** what the login can see in the portal. A manager sees the whole department; a supervisor only people whose Manager field points at them (the Team column counts them).
- **Default:** Supervisor in the pop-up. A login with role "none" is not accepted.
- **If set badly:** a supervisor with an empty Team column sees nobody. Set the Manager field on each person first ([Departments and people](../22-departments-and-people.md)).

#### Agent module access
- **What it affects:** a department login is a portal account (user type 2). Choosing an agent role gives it module-only access to the agent app, company-wide, not limited to its department.
- **Default:** None - portal only. Only roles that pass the module-only rule are listed (no Departments, Tickets/assets/docs, Assets or admin access).
- **If set badly:** a training role opens the whole Manage training module for that person. Check the summary next to each role name before choosing.
- **See also:** [Users, roles and department logins](../80-users-roles-and-department-logins.md).

#### Password and New local password
- **What it affects:** the sign-in of a local login. Setting a new password also removes that person's "remember me" tokens, so they are signed out on other browsers.
- **Default:** none; you must type one (8 or more characters). There is no password rule beyond length.
- **If set badly:** a weak shared password stays valid until changed. Prefer Require 2FA or single sign-on for managers who see a whole department.

## Knowledge Base settings

**Where:** Administration → Settings → Knowledge Base. **Permission:** Administration (and Knowledge Base view access to see the tile). **Turn on:** this page is the switch.

![Knowledge Base settings](../images/reference/portal-templates/05-knowledge-base-settings.png)

*Figure 5: Knowledge Base settings and the "where it appears" status cards.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Enable the Knowledge Base** <!--f:settings_kb.php#config_module_enable_kb--> | Off on a new install | Turns the Knowledge Base on for agents and for the portal. Articles are kept when you turn it off. [Details](#enable-the-knowledge-base) |

#### Enable the Knowledge Base
- **What it affects:** the agent sidebar, the department portal (Help articles block and nav link) and global search. The portal only shows it when both this and the portal are on.
- **Default:** off (database default 0). The same flag is also in Settings → Modules.
- **If set badly:** off hides every article, including those employees rely on, with no warning to them. Per-article "Visible to Department Portal" decides what portal users see; new articles default to Yes.
- **See also:** [Knowledge base](../30-knowledge-base.md).

## Project settings

**Where:** Administration → Settings → Projects. **Permission:** Administration. **Turn on:** Ticketing module (the tile is hidden without it).

![Project settings](../images/reference/portal-templates/06-project-settings.png)

*Figure 6: Project settings: prefix and next number.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Project Prefix** <!--f:settings_project.php#config_project_prefix--> | `PRJ-` | Letters shown before the number on every project ID. Required. [Details](#project-prefix-and-next-number) |
| **Next Number** <!--f:settings_project.php#config_project_next_number--> | 1 (demo shows 8) | Number given to the next new project; it then counts up. Whole number, 0 or more. |

#### Project prefix and next number
- **What it affects:** the ID on every new project, for example `PRJ-8`. Existing projects keep the ID they already have.
- **Default:** prefix `PRJ-`, next number 1.
- **Example:** prefix `IT-`, next number 100 gives `IT-100` for the next project.
- **If set badly:** lowering the next number below an existing one can create a duplicate-looking ID; the code does not check. Keep the dash in the prefix if you want `PRJ-8` rather than `PRJ8`.
- **See also:** [Projects and tasks](../20-projects-and-tasks.md).

## Employee workflow templates

**Where:** Administration → Tags & Categories → Employee workflow templates. **Permission:** Administration; templates need Departments (module_client) edit; the Okta cards are administrator only. **Turn on:** onboarding and offboarding workflows are **off** until the first switch below is turned on; automatic start is its own switch.

![Employee workflow templates](../images/reference/portal-templates/07-workflow-templates.png)

*Figure 7: The Onboarding and offboarding switch, automatic start, Okta actions and the template list.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Use workflows for onboarding and offboarding** <!--f:employee_workflow_templates.php#workflows_hire_leave--> | Off (from DB 2.6.236; an older database without the column behaves as on) | Administrators only. Off: Onboarding and Offboarding templates cannot be started and the portal offers **New hire** and **Leaver** ticket forms instead. Own **Save** button. [Details](#use-workflows-for-onboarding-and-offboarding) |
| **Detect hires, departures, role changes and transfers and let event rules start workflows** <!--f:employee_workflow_templates.php#lifecycle_auto_start--> | Off (the form shows the saved state) | Raises employee.hired, .terminated, .role_changed and .transferred events from contact edits, People import and directory syncs. [Details](#detect-hires-departures-role-changes-and-transfers) |
| **Allow workflows to create / archive employees in Odoo** <!--f:employee_workflow_templates.php#lifecycle_odoo_actions--> | Off | Lets workflow tasks change employees in a live Odoo. Shown only when the column exists. [Details](#allow-workflows-to-create--archive-employees-in-odoo) |
| **Okta domain** <!--f:employee_workflow_templates.php#okta_domain--> | Empty | Bare host such as `example.okta.com`, no `https://`, port or path. 253 characters at most. [Details](#okta-actions) |
| **API token** <!--f:employee_workflow_templates.php#okta_token--> | Empty ("saved" badge once set) | Okta SSWS token, stored encrypted and never shown again; blank keeps the saved one. 300 characters at most. |
| **Allow workflows to change Okta** <!--f:employee_workflow_templates.php#lifecycle_okta_actions--> | Off | Lets a workflow create a user, suspend a user (never delete) and add to groups. Without it the task becomes a manual task. |
| **Remove the saved token** <!--f:employee_workflow_templates.php#okta_clear_token--> | Unticked | Appears only when a token is saved; deletes it. |

Template pop-up (New Template and Edit; **Clone** and **Archive** are on the row menu and on the template's own page menu):

![New Employee Workflow Template pop-up](../images/reference/portal-templates/18-workflow-template-add.png)

*Figure 7a: The New Employee Workflow Template pop-up.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Template name** <!--f:modals/employee_workflow/employee_workflow_template_add.php#name--> <!--f:modals/employee_workflow/employee_workflow_template_edit.php#name--> | Empty (required) | Shown in event rules, the Start button and the bulk tools. |
| **Type \*** <!--f:modals/employee_workflow/employee_workflow_template_add.php#type--> <!--f:modals/employee_workflow/employee_workflow_template_edit.php#type--> | Onboarding | Onboarding, Offboarding, Role change or Department transfer. Decides which built-in presets fit and which tools list the template. |
| **Description** <!--f:modals/employee_workflow/employee_workflow_template_add.php#description--> <!--f:modals/employee_workflow/employee_workflow_template_edit.php#description--> | Empty | What the template is for and when to use it. |
| **Active** <!--f:modals/employee_workflow/employee_workflow_template_edit.php#is_active--> | Off for a starter, on once switched on | Edit only. Only active templates can be started, chosen by event rules, or used for portal requests. |
| **Add a built-in preset** <!--f:employee_workflow_template_details.php#preset--> | First in list | On a template's detail page: adds a group of tasks (open an onboarding ticket or open an offboarding ticket, notify the manager, phone extension, building access, laptop from stock, collect equipment, archive after 30 days). The two ticket presets are listed only for their own template type. Presets already present are skipped. |

**Clone** copies a template (description, form questions and tasks with their "waits for" links) as "name (copy)", inactive, so you can edit it and switch it on. A cloned template is not a starter. The task editor (the pencil on a task) opens a wider pop-up with the same fields as **Add Task**; **Required** is a switch there.

The four **Starter** buttons above the list install "Starter: new employee", "Starter: leaver", "Starter: role change" and "Starter: department transfer", inactive. Review the tasks, then switch each on in Edit.

#### Use workflows for onboarding and offboarding
- **What it affects:** whether onboarding and offboarding run as employee workflows (on) or as tickets (off). Role change and Department transfer workflows are not affected.
- **Default:** off. The Save button of this card saves only this switch; the card is shown to administrators only, and a change is written to the audit log.
- **Off means:** Onboarding and Offboarding templates stay listed but cannot be started from a person, **Start workflow**, **New from workflow...**, **Start for many people**, an event rule, People import's "Also start an onboarding workflow" box or an approved HR request (each refuses, saying the workflows are turned off). In the portal, **Request onboarding** and the onboarding and offboarding HR request types are hidden and **Request something** gets **New hire** and **Leaver**, short forms that open a ticket (edit them under Service Catalog).
- **Example:** off: a manager files **New hire** in the portal, the ticket appears in the queue, and an agent prints the Onboarding Packet from it. On: the manager's request (or an agent) starts a workflow, and its **Open an onboarding ticket** preset can still open the ticket.
- **If set badly:** switched off while event rules or portal settings still point at onboarding templates: those starts are refused, so check the Run log. Runs already started are never changed by the switch.
- **See also:** [People import, lifecycle workflows and the org chart](../23-people-import-lifecycle-workflows-and-org-chart.md#onboarding-and-offboarding-workflows-or-tickets), [Portal for leads, HR requests and approvals](../71-portal-for-leads-hr-requests-and-approvals.md).

#### Detect hires, departures, role changes and transfers
- **What it affects:** whether RivetIT notices people changes at all. An event rule with the action "Start an employee workflow" then starts the chosen template once per person.
- **Default:** off (database default 0). The form's checked state is read from the saved value, so a fresh install shows it unticked. Changes are audited.
- **Example:** on, plus an event rule "employee.hired starts New Employee Onboarding": adding a contact with start date and a department raises the event and the checklist appears.
- **If set badly:** on without any event rule does nothing visible; on with a loose rule starts workflows for every directory sync change.
- **See also:** [People import, lifecycle workflows and the org chart](../23-people-import-lifecycle-workflows-and-org-chart.md), [Automation and event rules](../100-automation-and-event-rules.md).

#### Allow workflows to create / archive employees in Odoo
- **What it affects:** workflow tasks that provision or disable an employee in Odoo, a live system.
- **Default:** off, on its own switch, separate from the Odoo connection. Changes are audited.
- **If set badly:** on, with a template that has an Odoo task and a wrong department or person, writes to your real Odoo.
- **See also:** [Directory, Entra, Intune and Odoo](../102-directory-entra-intune-and-odoo.md).

#### Okta actions
- **What it affects:** Okta user create, suspend and group membership from workflow tasks. Not verified against a real Okta organisation: the code was checked only against a local mock, and the page says so.
- **Default:** off, domain and token empty. Saving writes an audit entry that records the token as unchanged, replaced or removed, never its value.
- **Example:** `example.okta.com` (example data) with a token that can only manage users and groups.
- **If set badly:** a domain with `https://` or a path is refused; a token with wider rights than needed lets a workflow do more than intended. Create the token with only user and group permissions.
- **See also:** [Sign-in security and single sign-on](../81-sign-in-security-and-single-sign-on.md).

## Start for many people

**Where:** Administration → Tags & Categories → Employee workflow templates → Start for many people. **Permission:** Administration plus Departments edit. **Turn on:** needs at least one active workflow template.

![Start a workflow for many people](../images/reference/portal-templates/08-start-for-many.png)

*Figure 8: Pick a template, paste addresses or upload a CSV, then preview.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Workflow template** <!--f:bulk_onboarding.php#workflow_template_id--> | First active template | Active, non-archived templates of any type; the list shows the type and any form questions. |
| **Email addresses or CSV text** <!--f:bulk_onboarding.php#emails--> | Empty | One address per line, or CSV text with an `email` column. 40,000 characters at most. [Details](#bulk-start-rules) |
| **or a CSV file** <!--f:bulk_onboarding.php#file--> | None | A `.csv` file with an `email` column; it replaces the text box when given. Under 1 MB. |

#### Bulk start rules
- **What it affects:** nothing starts until you review the preview and press Start. Rows show Start, Skip (the person already has this workflow open) or Problem (skipped, for example an unknown email).
- **Default:** at most 200 people per run.
- **Example:** a CSV with columns `email`, `laptop_model` starts a template whose onboarding form has a `laptop_model` question; each column after `email` is an answer (a `var_` prefix is allowed).
- **If set badly:** a header-less list is read as one address per line. A file over 1 MB or not ending in `.csv` is refused (the page also prints a generic "500 MB per file" hint, which does not apply here).
- **See also:** [People import, lifecycle workflows and the org chart](../23-people-import-lifecycle-workflows-and-org-chart.md).

**Note:** the upload box prints "Server limit: 500 MB per file", but the handler refuses CSV files over 1 MB.

## People import

**Where:** Administration → Tags & Categories → People import. **Permission:** Administration plus Departments edit. **Turn on:** nothing.

![People import](../images/reference/portal-templates/09-people-import.png)

*Figure 9: People import: required and optional columns, sample CSV, file upload.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **CSV file** <!--f:people_import.php#file--> | None (required) | A `.csv` with `name`, `email` and `department` (matching an existing department exactly); optional columns are listed on the page. Nothing is written until you approve the preview. [Details](#people-import-preview) |
| **Also start an onboarding workflow for the new person(s)** <!--f:people_import.php#bulk_workflow_template_id--> | No, just import | Shown on the preview when rows will be created. Starts one active onboarding template for the people created, not for updated ones. |

#### People import preview
- **What it affects:** department contacts. The preview counts rows to create, to update and with errors; error rows are skipped on approval, and a run record (filename, counts) is kept.
- **Default:** workflow "No, just import".
- **If set badly:** a template with a required onboarding-form question cannot be started this way (use Start for many people). Matching an existing person by email turns a "create" into an "update".
- **See also:** [People import, lifecycle workflows and the org chart](../23-people-import-lifecycle-workflows-and-org-chart.md), [Departments and people](../22-departments-and-people.md).

## Templates library

**Where:** Administration → Templates. **Permission:** Administration. Each tile opens a list page; the New button opens the add pop-up.

![Templates library](../images/reference/portal-templates/10-template-library.png)

*Figure 10: The Templates hub. Ticket templates, service catalog, canned responses and worksheet templates belong to other chapters; **Onboarding packet** is in the Service desk group.*

## Contract templates

**Where:** Administration → Templates → Contract templates. **Permission:** Administration. **Turn on:** nothing. In RivetIT a contract is a record on a department; billing exists only in RivetMSP.

![New Contract Template pop-up](../images/reference/portal-templates/11-contract-template-add.png)

*Figure 11: The pop-up has four tabs: General Info, SLA, Rates & Support and Details.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Contract Template Name** <!--f:modals/contract_template/contract_template_add.php#name--> <!--f:modals/contract_template/contract_template_edit.php#name--> | Empty (required) | Becomes the contract name when applied. |
| **Contract Template Description** <!--f:modals/contract_template/contract_template_add.php#description--> <!--f:modals/contract_template/contract_template_edit.php#description--> | Empty (required) | Short summary, 200 characters at most. Not copied to the contract. |
| **Contract Type \*** <!--f:modals/contract_template/contract_template_add.php#type--> <!--f:modals/contract_template/contract_template_edit.php#type--> | Not chosen (required) | Fully Managed, Partially Managed or Break/Fix. |
| **Renewal Frequency** <!--f:modals/contract_template/contract_template_add.php#renewal_frequency--> <!--f:modals/contract_template/contract_template_edit.php#renewal_frequency--> | Not chosen | Manual, Annually, 2, 3, 5 or 7 Year. |
| **Low Priority Response (hrs)** <!--f:modals/contract_template/contract_template_add.php#sla_low_response_time--> <!--f:modals/contract_template/contract_template_edit.php#sla_low_response_time--> | 0 | Hours to first response promised for low-priority tickets. [Details](#sla-hours) |
| **Low Priority Resolution (hrs)** <!--f:modals/contract_template/contract_template_add.php#sla_low_resolution_time--> <!--f:modals/contract_template/contract_template_edit.php#sla_low_resolution_time--> | 0 | Hours to resolve low-priority tickets. |
| **Medium Priority Response (hrs)** <!--f:modals/contract_template/contract_template_add.php#sla_medium_response_time--> <!--f:modals/contract_template/contract_template_edit.php#sla_medium_response_time--> | 0 | Hours to first response, medium priority. |
| **Medium Priority Resolution (hrs)** <!--f:modals/contract_template/contract_template_add.php#sla_medium_resolution_time--> <!--f:modals/contract_template/contract_template_edit.php#sla_medium_resolution_time--> | 0 | Hours to resolve, medium priority. |
| **High Priority Response (hrs)** <!--f:modals/contract_template/contract_template_add.php#sla_high_response_time--> <!--f:modals/contract_template/contract_template_edit.php#sla_high_response_time--> | 0 | Hours to first response, high priority. |
| **High Priority Resolution (hrs)** <!--f:modals/contract_template/contract_template_add.php#sla_high_resolution_time--> <!--f:modals/contract_template/contract_template_edit.php#sla_high_resolution_time--> | 0 | Hours to resolve, high priority. |
| **Standard Hourly Rate** <!--f:modals/contract_template/contract_template_add.php#rate_standard--> <!--f:modals/contract_template/contract_template_edit.php#rate_standard--> | Empty (none) | Number only; non-numbers are stored as none. Copied to the contract when applied. |
| **After Hours Hourly Rate** <!--f:modals/contract_template/contract_template_add.php#rate_after_hours--> <!--f:modals/contract_template/contract_template_edit.php#rate_after_hours--> | Empty (none) | Same, for work outside support hours. |
| **Support Hours** <!--f:modals/contract_template/contract_template_add.php#support_hours--> <!--f:modals/contract_template/contract_template_edit.php#support_hours--> | Empty | Free text, for example `Mon-Fri 9am-5pm`. |
| **Net Terms** <!--f:modals/contract_template/contract_template_add.php#net_terms--> <!--f:modals/contract_template/contract_template_edit.php#net_terms--> | Empty | Free text, for example `Net 30`. |
| **Contract Details** <!--f:modals/contract_template/contract_template_add.php#details--> <!--f:modals/contract_template/contract_template_edit.php#details--> | Empty | Full contract wording; copied as-is to each contract. |

**Apply to departments** (row menu → Apply) creates one contract per selected department:

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Contract Status** <!--f:modals/contract_template/contract_template_apply.php#contract_status--> | Active | Active or Pending for the new contracts. |
| **Start Date** <!--f:modals/contract_template/contract_template_apply.php#contract_start_date--> | Empty | Start date on every new contract; blank stores none. |
| **Select All Departments** and the list of departments <!--f:modals/contract_template/contract_template_apply.php#client_ids[]--> | Nothing ticked | Each ticked department gets its own copy. With none ticked, nothing is created. [Details](#apply-a-contract-template) |

#### SLA hours
- **What it affects:** the values copied into contract records and shown on them. Whole numbers; blanks become 0.
- **Default:** 0 means "no promise" in the template.
- **Example:** low 24 / 48, medium 12 / 24, high 1 / 4 (the pop-up's example values).
- **If set badly:** the hours are text on a contract, not the SLA clock. Ticket timers come from SLA policies ([Ticketing setup](../92-ticketing-setup-templates-and-categories.md)). Do not assume a contract change moves a ticket deadline.

#### Apply a contract template
- **What it affects:** creates new contracts under each ticked department; it does not touch existing ones. A later edit of the template does not change contracts already created.
- **Default:** status Active, no departments selected.
- **If set badly:** applying twice creates two contracts per department. There is no duplicate check.
- **See also:** [Networks, racks, services, contracts and files](../34-networks-racks-services-contracts-files.md).

## Document templates

**Where:** Administration → Templates → Document templates. **Permission:** Administration. **Turn on:** the "Generate with AI" box needs an AI provider ([AI and remote MCP](../103-ai-and-remote-mcp.md)).

![Creating Document Template pop-up](../images/reference/portal-templates/13-document-template-add.png)

*Figure 12: The document template editor with the optional AI prompt box.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Template name** <!--f:modals/document_template/document_template_add.php#name--> <!--f:modals/document_template/document_template_edit.php#name--> | Empty | Name shown when an agent starts a document from a template. |
| **Content** (rich text editor) <!--f:modals/document_template/document_template_add.php#content--> <!--f:modals/document_template/document_template_edit.php#content--> | Empty | The body. Pasted images are saved as files. |
| **Short summary** <!--f:modals/document_template/document_template_add.php#description--> <!--f:modals/document_template/document_template_edit.php#description--> | Empty | One-line description shown in lists. |

## Onboarding templates

**Where:** Administration → Templates → Onboarding templates. **Permission:** Administration. **Turn on:** nothing. These are project templates flagged as onboarding; their checklist items become tasks.

![New Onboarding Template pop-up](../images/reference/portal-templates/14-onboarding-template-add.png)

*Figure 13: The New Onboarding Template pop-up.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Template Name** <!--f:modals/onboarding_template/onboarding_template_add.php#name--> <!--f:modals/onboarding_template/onboarding_template_edit.php#name--> | Empty (required) | For example "Department Onboarding". |
| **Description** <!--f:modals/onboarding_template/onboarding_template_add.php#description--> <!--f:modals/onboarding_template/onboarding_template_edit.php#description--> | Empty | What the template is for. |
| **Default Contract Template** <!--f:modals/onboarding_template/onboarding_template_add.php#default_contract_template_id--> <!--f:modals/onboarding_template/onboarding_template_edit.php#default_contract_template_id--> | None | Pre-selected contract when a project is created from this template. [Details](#default-contract-template) |
| **Add a checklist item** <!--f:onboarding_template_details.php#task_name--> | Empty (required) | On the template's detail page: adds one task (200 characters at most). Items can be reordered, renamed with a time estimate, or deleted. |

## Onboarding packet

**Where:** Administration → Templates → Service desk → Onboarding packet. **Permission:** Administration (Departments edit). **Turn on:** nothing; the PDF itself is made from a person's page or a ticket (see [People import, lifecycle workflows and the org chart](../23-people-import-lifecycle-workflows-and-org-chart.md#the-onboarding-packet-pdf-for-a-new-hire)).

![Onboarding packet wording](../images/organization/43-onboarding-packet-template.png)

*Figure 13a: The wording of the new-hire sign-in PDF.*

Seven plain-text boxes. A blank box uses the built-in text, shown under the box as "Default". Placeholders: `{first_name}`, `{name}`, `{department}`, `{company}`. HTML tags are removed. The page is disabled, with a warning, until the database update that adds `settings.config_onboarding_packet_template` (DB 2.6.241) is applied.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Small heading on the header band** <!--x:onboarding_packet_template.php#eyebrow--> | `ONBOARDING PACKET` | Short line above the title. 40 characters at most. |
| **Big title** <!--x:onboarding_packet_template.php#title--> | `Welcome, {first_name}` | The headline. 80 characters at most. |
| **Intro text** <!--x:onboarding_packet_template.php#intro--> | `Welcome to {department}! Here are the sign-in details for your new accounts.` | Three lines. 400 characters at most. |
| **Privacy line (bold, under the intro)** <!--x:onboarding_packet_template.php#private--> | `Keep this page private.` | 160 characters at most. |
| **Help box heading** <!--x:onboarding_packet_template.php#help_heading--> | `Need help?` | 60 characters at most. |
| **Help box text** <!--x:onboarding_packet_template.php#help_text--> | `If you cannot sign in, or something here doesn't work, get in touch:` | Sits above the IT contact lines. 300 characters at most. |
| **Footer on every page** <!--x:onboarding_packet_template.php#footer--> | `Confidential — contains sign-in details` | 120 characters at most. |

**Save** stores the boxes as one JSON value (only boxes that differ from the default are kept). **Restore defaults** asks first and clears them all. The packet's colours follow the company accent colour from Appearance (navy when none is set), and the help box shows the contact from IT department details (name, phone, email, hours; the company details when that page is empty); neither is set on this page. A text longer than its limit is refused with the field's name.

## Project templates

**Where:** Administration → Templates → Project templates. **Permission:** Administration. **Turn on:** Ticketing module for projects.

![New Project Template pop-up](../images/reference/portal-templates/15-project-template-add.png)

*Figure 14: The Project Template pop-up.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Project Template Name** <!--f:modals/project_template/project_template_add.php#name--> <!--f:modals/project_template/project_template_edit.php#name--> | Empty | Shown in the template list when you add a project. |
| **Description** <!--f:modals/project_template/project_template_add.php#description--> <!--f:modals/project_template/project_template_edit.php#description--> | Empty | What the project plan covers. |
| **Default Contract Template** <!--f:modals/project_template/project_template_add.php#default_contract_template_id--> <!--f:modals/project_template/project_template_edit.php#default_contract_template_id--> | None | Pre-selected contract when a project is created from this template. [Details](#default-contract-template) |

#### Default contract template
- **What it affects:** in the New Project pop-up, choosing this template pre-selects that contract template, so the department gets the contract automatically. The agent can still change it.
- **Default:** none.
- **If set badly:** a project for the wrong department type gets the wrong contract wording; check before saving the project.
- **See also:** [Projects and tasks](../20-projects-and-tasks.md).

## License templates

**Where:** Administration → Templates → License templates. **Permission:** Administration. **Turn on:** nothing.

![New License Template pop-up](../images/reference/portal-templates/16-license-template-add.png)

*Figure 15: The License Template pop-up.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Template Name** <!--f:modals/software_template/software_template_add.php#name--> <!--f:modals/software_template/software_template_edit.php#name--> | Empty (required) | Software name. |
| **Version** <!--f:modals/software_template/software_template_add.php#version--> <!--f:modals/software_template/software_template_edit.php#version--> | Empty | Software version. |
| **Description** <!--f:modals/software_template/software_template_add.php#description--> <!--f:modals/software_template/software_template_edit.php#description--> | Empty | Short description. |
| **Type \*** <!--f:modals/software_template/software_template_add.php#type--> <!--f:modals/software_template/software_template_edit.php#type--> | Not chosen (required) | Comes from the Software type list in Tags & Categories. |
| **License Type** <!--f:modals/software_template/software_template_add.php#license_type--> <!--f:modals/software_template/software_template_edit.php#license_type--> | Not chosen | Device, User, Site, Concurrent, Trial, Perpetual or Usage-based. |
| **Notes** <!--f:modals/software_template/software_template_add.php#notes--> <!--f:modals/software_template/software_template_edit.php#notes--> | Empty | Free text kept on the template. |

See [Locations, vendors, licenses, domains and certificates](../33-locations-vendors-licenses-domains-certificates.md).

## Vendor templates

**Where:** Administration → Templates → Vendor templates. **Permission:** Administration. **Turn on:** nothing. The pop-up has three tabs: Details, Support and Notes.

![New Vendor Template pop-up](../images/reference/portal-templates/17-vendor-template-add.png)

*Figure 16: The Vendor Template pop-up (Details tab).*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Vendor Name** <!--f:modals/vendor_template/vendor_template_add.php#name--> <!--f:modals/vendor_template/vendor_template_edit.php#name--> | Empty (required) | Vendor's name. |
| **Description** <!--f:modals/vendor_template/vendor_template_add.php#description--> <!--f:modals/vendor_template/vendor_template_edit.php#description--> | Empty | What they supply. |
| **Account number** <!--f:modals/vendor_template/vendor_template_add.php#account_number--> <!--f:modals/vendor_template/vendor_template_edit.php#account_number--> | Empty | Your account number with the vendor. |
| **Account manager's name** <!--f:modals/vendor_template/vendor_template_add.php#contact_name--> <!--f:modals/vendor_template/vendor_template_edit.php#contact_name--> | Empty | Contact person at the vendor. |
| **Country code** <!--f:modals/vendor_template/vendor_template_add.php#phone_country_code--> <!--f:modals/vendor_template/vendor_template_edit.php#phone_country_code--> | Empty | Digits only; other characters are removed. |
| **Phone Number** <!--f:modals/vendor_template/vendor_template_add.php#phone--> <!--f:modals/vendor_template/vendor_template_edit.php#phone--> | Empty | Digits only. |
| **ext.** (Prompts) <!--f:modals/vendor_template/vendor_template_add.php#extension--> <!--f:modals/vendor_template/vendor_template_edit.php#extension--> | Empty | Extension or menu prompts; digits only. |
| **Support Hours** <!--f:modals/vendor_template/vendor_template_add.php#hours--> <!--f:modals/vendor_template/vendor_template_edit.php#hours--> | Empty | Free text. |
| **Support Email** <!--f:modals/vendor_template/vendor_template_add.php#email--> <!--f:modals/vendor_template/vendor_template_edit.php#email--> | Empty | Vendor support address. |
| **Website** <!--f:modals/vendor_template/vendor_template_add.php#website--> <!--f:modals/vendor_template/vendor_template_edit.php#website--> | Empty | Without `http(s)://`; a leading one is removed. |
| **Access Code or Pin** <!--f:modals/vendor_template/vendor_template_add.php#code--> <!--f:modals/vendor_template/vendor_template_edit.php#code--> | Empty | Stored as plain text in the template; keep real PINs in a credential, not here. |
| **SLA Response Time** <!--f:modals/vendor_template/vendor_template_add.php#sla--> <!--f:modals/vendor_template/vendor_template_edit.php#sla--> | Empty | Free text. |
| **Notes** <!--f:modals/vendor_template/vendor_template_add.php#notes--> <!--f:modals/vendor_template/vendor_template_edit.php#notes--> | Empty | Free text. |
| **Update globally** checkboxes, one beside each field (name, description, account number, account manager, phone, hours, email, website, SLA, code, notes) <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_name--> <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_description--> <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_account_number--> <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_contact_name--> <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_phone--> <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_hours--> <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_email--> <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_website--> <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_sla--> <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_code--> <!--f:modals/vendor_template/vendor_template_edit.php#global_update_vendor_notes--> | Unticked | Edit only. Chosen fields are pushed to every vendor created from this template, but only if "Update All Base Vendors" at the bottom is also ticked. [Details](#update-globally) |

#### Update globally
- **What it affects:** the vendor records of every department that was created from this template (`vendors.vendor_template_id`). Phone, country code and extension travel together under the Phone box.
- **Default:** nothing ticked; saving only changes the template.
- **Example:** the vendor's support email changed: tick the Support Email box and "Update All Base Vendors", save, and every linked vendor gets the new address, overwriting any local edit.
- **If set badly:** ticking a box without "Update All Base Vendors" updates nothing; ticking it overwrites local changes in all linked vendors, with no undo. Deleting a template unlinks its vendors but keeps them.
- **See also:** [Locations, vendors, licenses, domains and certificates](../33-locations-vendors-licenses-domains-certificates.md).

## List search boxes

The list pages for contract, document, onboarding, project, license and vendor templates and for Department logins each have a search box (`q`). They only filter the list and are not settings; they are listed in the coverage exclusions file.
