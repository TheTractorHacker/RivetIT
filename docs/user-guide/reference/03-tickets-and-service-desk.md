# Tickets, SLA, catalog and request settings: settings reference

This chapter lists every setting that shapes the service desk in RivetIT: how tickets are numbered, assigned, closed and rated; the statuses, labor types and categories agents pick from; the business-hours calendars, holidays and SLA policies that set due times; the reusable templates (ticket, canned reply, worksheet); the request catalog with its approvals; and the ticket automation rules. The task-by-task steps are in [Ticketing set-up, templates and categories](../92-ticketing-setup-templates-and-categories.md), [Tickets list and views](../10-tickets-list-and-views.md), [Working a ticket](../11-working-a-ticket.md), [Recurring requests, catalog and approvals](../12-recurring-requests-catalog-and-approvals.md) and [Problems, changes and CSAT](../13-problems-changes-and-csat.md). This chapter does not repeat them.

**How to read this chapter.** Each page or pop-up has a table with one row per setting: its default and a one-line meaning. Settings that can cost you data, mail, money or an SLA clock also have a detailed block (a heading under the table) that says what it affects, an example and what goes wrong when it is set badly. Rows marked "Details" link to those blocks. Defaults are the values a new install starts with, taken from the code; where the demo differs it is said so.

**Who can use these pages.** The whole Administration area is for administrators only; an agent who opens an address gets "You don't have access to this page". The ticket settings, status, labor type and SLA pages need the **Ticketing** module on (Administration → Settings → Modules → **Show Ticketing**). Every change is written to the audit log. Billing does not exist in RivetIT, so labor rates are never charged to anyone.

**New in 26.10:** statuses can pause the SLA clock; categories can be **SLA exempt** or **Non-billable**; the catalog gained tile groups, approvals, risk scoring and an approval worker; Ticket Settings is split into sections with a jump bar.

## Ticket Settings

**Where:** Administration → Settings → **Ticketing**. **Permission:** administrator. **Turn on:** Modules → **Show Ticketing**. One **Save** button at the bottom saves the whole page.

![Ticket Settings with its five sections and the ON THIS PAGE bar](../images/reference/tickets/01-ticket-settings.png)

*Figure 1: Ticket Settings. The jump bar at the top leads to Numbering & intake, Defaults for new tickets, Reporting, Customer Satisfaction (CSAT) and Views & Kanban.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Google review link** <!--f:settings_ticket.php#config_ticket_csat_google_review_url--> | Empty | Public review address shown after a 4 or 5 star rating. HTTPS only. Leave empty to hide the prompt. |
| **Terms & Conditions link** <!--f:settings_ticket.php#config_terms_url--> | Empty | Linked from the outtake and worksheet signing pages. Must be an http or https address (500 characters). |
| **Ticket Prefix** <!--f:settings_ticket.php#config_ticket_prefix--> | Set at install (demo: `TCK-`) | Letters and hyphens put in front of every ticket number. [Details](#ticket-prefix). |
| **Next Number** | Set by the install (demo: 255) | The number the next new ticket gets. The page will not let you type a lower number than the current one. |
| **Email-to-ticket parsing** <!--f:settings_ticket.php#config_ticket_email_parse--> | Off | Lets the mail script read mailboxes and open tickets. [Details](#email-to-ticket-parsing). |
| **Autostart Ticket Timer** <!--f:settings_ticket.php#config_ticket_timer_autostart--> | Off | On: the ticket timer starts by itself when the ticket page opens (the page script reads this switch; not run in the demo). Off: agents press start. |
| **Number of hours to auto close resolved tickets** <!--f:settings_ticket.php#config_ticket_autoclose_hours--> | 72 | Hours a ticket may sit in **Resolved** before the scheduler closes it. [Details](#number-of-hours-to-auto-close-resolved-tickets). |
| **Default Ticket Assignee** <!--f:settings_ticket.php#config_ticket_default_technician_id--> | Not assigned | Active agent given every new ticket that nothing else assigned. Lists active agents only. |
| **Default Category** <!--f:settings_ticket.php#config_ticket_default_category_id--> | Not categorized | Category given to tickets created without one (also pre-selected in the New Ticket form). [Details](#default-category). |
| **Default Status** <!--f:settings_ticket.php#config_ticket_default_status_id--> | Use New/Assigned logic | Forces one start status on every new ticket. [Details](#default-status). |
| **Show Avg Resolution Time on the dashboard** <!--f:settings_ticket.php#config_dashboard_avg_resolution_enable--> | On | Shows or hides the average resolution time figure on the dashboard. |
| **Exclude project-linked tickets from Avg Resolution Time** <!--f:settings_ticket.php#config_avg_resolution_exclude_projects--> | On | Keeps long project work out of the average. Ordinary Remote or Onsite tickets always count. |
| **Enable CSAT ratings** <!--f:settings_ticket.php#config_ticket_csat_enable--> | On | Departments and guests can rate closed tickets with five faces. [Details](#enable-csat-ratings). |
| **Reminder email delay** <!--f:settings_ticket.php#config_ticket_csat_reminder_days--> | 3 days | Days after close before an unrated ticket gets one reminder email. Smallest value is 1. |
| **Low-rating follow-up threshold** <!--f:settings_ticket.php#config_ticket_csat_low_rating_threshold--> | Unhappy or below (2) | A rating at or below this reopens the ticket. [Details](#low-rating-follow-up-threshold). |
| **Email address to notify when new tickets are raised** <!--f:settings_ticket.php#config_ticket_new_ticket_notification_email--> | Empty | One address (ideally a shared mailbox) told about every new ticket. [Details](#email-address-to-notify-when-new-tickets-are-raised). |
| **Tickets Default View** <!--f:settings_ticket.php#config_ticket_default_view--> | List | What the Tickets page opens in: **List**, **Compact** or **Kanban**. Agents can still switch. |
| **Allow ticket ordering within its column** <!--f:settings_ticket.php#config_ticket_ordering--> | Off | Kanban: agents can drag cards up and down inside a column. Off: cards sort by priority, then id. |
| **Allow moving columns** <!--f:settings_ticket.php#config_ticket_moving_columns--> | On | Kanban: agents can drag a card to another column, which changes its status. |

#### Ticket Prefix
- **What it affects:** Every ticket number shown to people and printed in email subjects; incoming replies are matched to tickets by this tag.
- **Default:** Set when the system was installed. The page accepts letters and hyphens only.
- **Example:** `ITS-` makes tickets `ITS-256`, `ITS-257`.
- **If set badly:** A prefix that is also used by another tool, or changed while customers hold old emails, can make replies fail to match. Old tickets keep the prefix they were created with.
- **See also:** [Ticketing set-up](../92-ticketing-setup-templates-and-categories.md#ticket-settings).

#### Email-to-ticket parsing
- **What it affects:** Whether the mail script turns messages in your mailboxes into tickets and replies.
- **Default:** Off. It also needs `cron/ticket_email_parser.php` on the scheduler every few minutes and a mailbox set up under Ticketing → Mailboxes.
- **Example:** On, with the cron entry running every 5 minutes: mail to the support mailbox appears as a ticket within about 5 minutes.
- **If set badly:** On without the cron job: nothing happens and nobody is told. Whether strangers may open tickets is set per mailbox (**Parse unknown senders**), not here.
- **See also:** [Mail intake](../91-mail-intake-and-email-templates.md).

#### Number of hours to auto close resolved tickets
- **What it affects:** A ticket in **Resolved** is closed by the scheduler once its last update is older than this, and the requester is told.
- **Default:** 72 hours. The page warns below 24, but the server does not re-check it.
- **Example:** 48: a ticket resolved on Monday 10:00 and not touched again closes on Wednesday after about 10:00.
- **If set badly:** 0 closes every resolved ticket at the next scheduler run. The clock counts from the last update, not from the moment of resolving, so a late internal note restarts it. Needs the scheduler to be running.
- **See also:** [Working a ticket](../11-working-a-ticket.md).

#### Default Category
- **What it affects:** Tickets left without a category: a blank category in New Ticket, or tickets from the portal, API or email.
- **Default:** Not categorized. If unset the code also looks for a category named "Remote".
- **Example:** Set to **Other**: portal tickets without a choice land in Other and reports stay clean.
- **If set badly:** A category marked **SLA exempt** here gives every uncategorized ticket no SLA at all.
- **See also:** [Categories](#ticket-categories).

#### Default Status
- **What it affects:** The start status of every new ticket, whoever it is assigned to.
- **Default:** Use New/Assigned logic: a ticket starts as **New**, or as a status named exactly **Assigned** when one exists and a technician is on it.
- **Example:** Choose **Open** so tickets never wait in New.
- **If set badly:** Picking a status that pauses the SLA clock means new tickets start with a stopped clock. Only active statuses are listed.
- **See also:** [Ticket statuses](#ticket-statuses).

#### Enable CSAT ratings
- **What it affects:** Whether closed tickets can be rated (portal and one-click links in email) and whether reminder emails go out. The CSAT report and dashboard use the ratings.
- **Default:** On.
- **Example:** Off for an internal-only desk that does not want feedback.
- **If set badly:** Turning it off hides rating links already sent; the guest page then says rating is closed. Reminder emails also need working mail and client general notifications on.
- **See also:** [Problems, changes and CSAT](../13-problems-changes-and-csat.md).

#### Low-rating follow-up threshold
- **What it affects:** A rating at or below this value reopens the ticket (status **Open**), adds an internal note and notifies agents.
- **Default:** 2 (Unhappy or below). Choices run from **Very unhappy or below** to **Happy or below**.
- **Example:** 3: Neutral ratings also reopen the ticket.
- **If set badly:** Too high and tickets keep reopening on lukewarm feedback; set it to 4 and almost every rating reopens.
- **See also:** [Problems, changes and CSAT](../13-problems-changes-and-csat.md).

#### Email address to notify when new tickets are raised
- **What it affects:** One email per new ticket to this address. It is the same value as **New Ticket Alert Email** under Notifications.
- **Default:** Empty (no email).
- **Example:** `servicedesk@example.com` (example data) pointing at a shared mailbox.
- **If set badly:** An address that fails validation is silently saved as empty, with no warning. A personal address becomes a flood on busy days.
- **See also:** [Mail and notifications reference](02-mail-and-notifications.md).

## Ticket statuses

**Where:** Administration → Ticketing → **Ticket statuses**. **Permission:** administrator. **Turn on:** Show Ticketing.

![The Ticket statuses list](../images/reference/tickets/02-ticket-statuses.png)

*Figure 2: Ticket statuses. The **Counts as** column shows Open or Closed, the SLA clock column Runs or Paused, and the **Parked** column marks parked statuses.*

Five statuses are built in (New, Open, On Hold, Resolved, Closed, ids 1 to 5). A built-in status keeps its name and cannot be made inactive or deleted; you may still change its color, order and the **Counts as closed**, **Pauses the SLA clock** and **Parked** switches. Your own statuses can also be deleted once inactive.

![Editing a status](../images/reference/tickets/03-status-edit.png)

*Figure 3: Editing "Waiting on Vendor".*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Ticket Status name** / **Name** <!--f:modals/ticket_status/ticket_status_add.php#name--> <!--f:modals/ticket_status/ticket_status_edit.php#name--> | Required | Shown on tickets and in filters. Read-only on built-in statuses. |
| **Color** <!--f:modals/ticket_status/ticket_status_add.php#color--> <!--f:modals/ticket_status/ticket_status_edit.php#color--> | Required | Badge color on lists and kanban. |
| **Counts as closed** <!--f:modals/ticket_status/ticket_status_add.php#closes_ticket--> <!--f:modals/ticket_status/ticket_status_edit.php#closes_ticket--> | Off | For a status such as Unresolved that ends a ticket without resolving it. The ticket leaves open lists and counts like Closed, with no client email and no CSAT request. [Details](#counts-as-closed). |
| **Pauses the SLA clock** <!--f:modals/ticket_status/ticket_status_add.php#pauses_sla--> <!--f:modals/ticket_status/ticket_status_edit.php#pauses_sla--> | Off | For waiting statuses. [Details](#pauses-the-sla-clock). |
| **Parked (hidden from dashboards and metrics)** <!--f:modals/ticket_status/ticket_status_add.php#parked--> <!--f:modals/ticket_status/ticket_status_edit.php#parked--> | Off (On Hold is ticked once, when the update to 26.10.89 first adds the setting) | Hides tickets in this status from dashboards, the default list and board, open counts and overdue and breach alerts. [Details](#parked). |
| **Order** <!--f:modals/ticket_status/ticket_status_edit.php#order--> | 0 | Position in status pick lists and filters; lower first. Blank counts as 0. New statuses start at 0. |
| **Status** <!--f:modals/ticket_status/ticket_status_edit.php#status--> | Active | **Inactive** hides the status from pick lists. Not allowed for the built-in five. |

#### Counts as closed
- **What it affects:** A ticket in the status leaves the open lists, tiles, sidebar counts and dashboards exactly like **Closed** and gets resolved and closed time stamps. The client is not emailed, no "closed" entry is made and no CSAT request is sent. It works from the list, the ticket page, the reply form, the board and the API. Moving the ticket to an open status (or **Reopen**) reopens it. Saving a changed setting stamps (or reopens) the tickets already in the status; a status named Resolved or Closed stays closed whatever the switch says. The **Counts as** column reads **Closed** for these.
- **Default:** Off for every status.
- **Example:** **Unresolved** ticked: a ticket the user abandoned is finished without a resolution email.
- **If set badly:** Ticking it on a working status hides live tickets from every open view. Moving a ticket into it follows the same close rules as **Closed** (for example an unsigned outtake form blocks it). Because nothing is sent, the client is not told.
- **See also:** [Ticket statuses in the guide](../92-ticketing-setup-templates-and-categories.md#ticket-statuses).

#### Parked
- **What it affects:** A parked ticket stays unresolved but is left out of the dashboards, the default ticket list and board, the stat cards, the open-ticket counts, the SLA warning and breach events and the overdue alerts. It is still found by search, the **All** view, a status filter that picks the status, **Show parked** on the list, and the ticket tabs of a department, person, asset or project. The `rpt_tickets` reporting view has a trailing `is_parked` column; `is_open` is unchanged.
- **Default:** Off. The update that adds the setting ticks **On Hold** once; it never ticks the "Waiting on ..." statuses, and a later re-run never overrides your choice.
- **Example:** **On Hold** parked for tickets waiting for next quarter's budget.
- **If set badly:** A parked ticket can be forgotten. **Parked does not pause the SLA clock**, so a parked ticket whose clock still runs can breach unseen; tick **Pauses the SLA clock** as well. Changing it is written to the audit log.
- **See also:** [Tickets: list and views](../10-tickets-list-and-views.md), [Power BI and reporting views](../63-power-bi-and-reporting-views.md).

#### Pauses the SLA clock
- **What it affects:** While a ticket is in this status its response and resolution timers stop and it is not shown as breached for the wait. Saving an edit re-checks every open ticket already in the status.
- **Default:** Off for all built-in statuses.
- **Example:** "Waiting on Vendor" ticked: a 4-hour resolution target does not run while the vendor has the ticket.
- **If set badly:** Ticking it on a normal working status hides real delays; leaving it off on a waiting status causes false breaches. A policy can also list pause statuses; the two lists add together.
- **See also:** [SLA policies](#sla-policies), [Ticketing set-up](../92-ticketing-setup-templates-and-categories.md#ticket-statuses).

## Labor types

**Where:** Administration → Ticketing → **Labor types**. **Permission:** administrator.

![Labor types](../images/reference/tickets/04-labor-types.png)

*Figure 4: Labor types.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Name** <!--f:modals/labor_type/labor_type_add.php#name--> <!--f:modals/labor_type/labor_type_edit.php#name--> | Required | Label an agent picks when logging time on a reply, for example Remote support. |
| **Default Rate (per hour)** <!--f:modals/labor_type/labor_type_add.php#rate--> <!--f:modals/labor_type/labor_type_edit.php#rate--> | 0.00 | Rounded to two decimals. Not charged anywhere; time on a type with a rate above 0 counts as billable in technician reports, a zero rate as non-billable. Set 0 for "Internal (no charge)". |
| **Color** <!--f:modals/labor_type/labor_type_add.php#color--> <!--f:modals/labor_type/labor_type_edit.php#color--> | #6c757d (grey) | Badge color. |
| **Order** <!--f:modals/labor_type/labor_type_edit.php#order--> | Last | New types go to the end; edit to move them. Lower numbers first. |

**Note:** "Delete" on this page only archives the labor type; it is kept in the database (effect on logged time not verified).

## SLA business hours calendars

**Where:** Administration → Ticketing → **Business hours**. **Permission:** administrator. A calendar says when SLA clocks run.

![SLA calendars](../images/reference/tickets/05-sla-calendars.png)

*Figure 5: Calendars, with open days, holiday count, time zone and the default.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Calendar name** / **Name** <!--f:modals/sla/calendar_add.php#calendar_name--> <!--f:modals/sla/calendar_edit.php#calendar_name--> | Required | Name shown in the policy form. |
| **Timezone** <!--f:modals/sla/calendar_add.php#calendar_timezone--> <!--f:modals/sla/calendar_edit.php#calendar_timezone--> | Required | Open and close times are read in this zone. [Details](#timezone-and-business-hours). |
| **Set as default calendar** / **Default calendar** <!--f:modals/sla/calendar_add.php#calendar_is_default--> <!--f:modals/sla/calendar_edit.php#calendar_is_default--> | Off | Only one calendar is the default; ticking it clears the old one. The default cannot be deleted. |
| **Business Hours grid** (edit only) | New calendars: Mon to Fri, 09:00 to 17:00 | Tick a day to open it and set Open and Close. A window whose close is not later than its open is dropped. [Details](#timezone-and-business-hours). |
| **Holiday** (catalog pick-list) <!--f:modals/sla/calendar_edit.php#catalog_holiday_id--> | None | Copies a catalog holiday into this calendar (not a link). Later catalog edits do not change it. |
| **Date** <!--f:modals/sla/calendar_edit.php#holiday_date--> | None | For a one-off day not in the catalog; with **Name**, adds a custom closed day. |
| **Custom holiday name** <!--f:modals/sla/calendar_edit.php#holiday_name--> | None | Label for that custom day, for example Company Shutdown Day. |

![Editing a calendar](../images/reference/tickets/06-calendar-edit.png)

*Figure 6: Editing a calendar: hours at the top, holidays below.*

#### Timezone and business hours
- **What it affects:** When the response and resolution clocks run. Outside the windows, on unticked days and on holidays, the clock waits.
- **Default:** Mon to Fri 09:00 to 17:00 for a new calendar; an unrecognised zone is stored as UTC. A calendar with no open days counts as 24/7.
- **Example:** Plant Shift Coverage in America/Chicago, Mon to Sat: a Saturday ticket still gets time on the clock.
- **If set badly:** The wrong zone shifts every due time by hours. A resolution target of 480 minutes on a 4-hour window spans two days. Deleting a calendar switches its policies to 24/7 without a warning.
- **See also:** [Ticketing set-up](../92-ticketing-setup-templates-and-categories.md#set-up-sla-targets).

## SLA policies

**Where:** Administration → Ticketing → **SLA policies**. **Permission:** administrator.

![SLA policies](../images/reference/tickets/07-sla-policies.png)

*Figure 7: Policies. Targets read L, M, H as response/resolution minutes.*

![Editing a policy](../images/reference/tickets/08-policy-edit.png)

*Figure 8: Editing "Standard Support".*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Policy name** / **Name** <!--f:modals/sla/policy_add.php#policy_name--> <!--f:modals/sla/policy_edit.php#policy_name--> | Required | Name in lists and on contracts. |
| **Business Hours Calendar** <!--f:modals/sla/policy_add.php#policy_calendar_id--> <!--f:modals/sla/policy_edit.php#policy_calendar_id--> | 24/7 | Calendar the clocks count on. |
| **Pause Statuses** <!--f:modals/sla/policy_add.php#policy_pause_status_ids[]--> <!--f:modals/sla/policy_edit.php#policy_pause_status_ids[]--> | None | Extra statuses that stop this policy's clocks. [Details](#pause-statuses). |
| **Low, Response** <!--f:modals/sla/policy_add.php#policy_low_response--> <!--f:modals/sla/policy_edit.php#policy_low_response--> | Blank | Minutes of business time to first response for Low priority. [Details](#response-and-resolution-targets). |
| **Low, Resolution** <!--f:modals/sla/policy_add.php#policy_low_resolution--> <!--f:modals/sla/policy_edit.php#policy_low_resolution--> | Blank | Minutes to resolve Low priority tickets. |
| **Medium, Response** <!--f:modals/sla/policy_add.php#policy_medium_response--> <!--f:modals/sla/policy_edit.php#policy_medium_response--> | Blank | Same for Medium. |
| **Medium, Resolution** <!--f:modals/sla/policy_add.php#policy_medium_resolution--> <!--f:modals/sla/policy_edit.php#policy_medium_resolution--> | Blank | Same for Medium. |
| **High, Response** <!--f:modals/sla/policy_add.php#policy_high_response--> <!--f:modals/sla/policy_edit.php#policy_high_response--> | Blank | Same for High. Critical and any other priority use the High row. |
| **High, Resolution** <!--f:modals/sla/policy_add.php#policy_high_resolution--> <!--f:modals/sla/policy_edit.php#policy_high_resolution--> | Blank | Same for High. |
| **Set as default policy** / **Default policy** <!--f:modals/sla/policy_add.php#policy_is_default--> <!--f:modals/sla/policy_edit.php#policy_is_default--> | Off | The policy new tickets get. [Details](#default-policy). |

#### Pause Statuses
- **What it affects:** While a ticket sits in a listed status the clocks stop.
- **Default:** None. A status that is itself ticked **Pauses the SLA clock** also pauses every policy; the two lists add together.
- **Example:** Standard Support lists On Hold and Waiting on Vendor.
- **If set badly:** Listing Open or New stops the clock on all active work.

#### Response and resolution targets
- **What it affects:** The due times on each ticket, in minutes of business time. Minimum 0; blank means no target from this policy.
- **Default:** Blank. A blank target falls back to the hours on the ticket's contract, and to no due date when there is no contract either.
- **Example:** High 60 / 480: first response within 1 business hour, fix within 8.
- **If set badly:** 0 is saved as 0 but acts like blank: it gives no target and falls back to the contract. Targets are fixed on a ticket when it is created and recalculated when its subject, category or priority changes; editing a policy does not rewrite open tickets automatically.
- **See also:** [Working a ticket](../11-working-a-ticket.md).

#### Default policy
- **What it affects:** The policy a new ticket receives when its contract names none.
- **Default:** Off; there is no default until one is set. Setting it clears the old default.
- **Example:** Standard Support as default; Plant Floor Priority named on a contract.
- **If set badly:** With no default policy and no contract, tickets get no due dates. Archiving the default policy clears the default.

## Holidays

**Where:** Administration → Ticketing → **Holidays**. **Permission:** administrator. The catalog is the source calendars pick from; it does nothing to an SLA until a holiday is added to a calendar.

![Holidays](../images/reference/tickets/09-holidays.png)

*Figure 9: The holiday catalog. The search box, country and year filters, and the tick boxes for bulk delete are page controls, not settings.*

![Load Holidays](../images/reference/tickets/10-holiday-load.png)

*Figure 10: Load Holidays.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Country** (Load Holidays) <!--f:modals/holiday/holiday_load.php#holiday_country--> | Company country | United States, United Kingdom, Canada or Australia. [Details](#load-holidays). |
| **From Year** <!--f:modals/holiday/holiday_load.php#holiday_year_from--> | Current year | First year to generate (1970 or later). |
| **To Year** <!--f:modals/holiday/holiday_load.php#holiday_year_to--> | Next year | Last year; at most 10 years after the first. |
| **Holiday name** <!--f:modals/holiday/holiday_add.php#holiday_name--> <!--f:modals/holiday/holiday_edit.php#holiday_name--> | Required | Your own closed day, shown as Custom. |
| **Date** <!--f:modals/holiday/holiday_add.php#holiday_date--> <!--f:modals/holiday/holiday_edit.php#holiday_date--> | Required | The day, as a calendar date. |
| **Country** (custom) <!--f:modals/holiday/holiday_add.php#holiday_country--> <!--f:modals/holiday/holiday_edit.php#holiday_country--> | Company country | Which country's list the entry belongs to. |

#### Load Holidays
- **What it affects:** Adds public holidays for the chosen years to the catalog. Dates already present for that country are skipped, so it is safe to run again.
- **Default:** Your company country; years default to this and next year.
- **Example:** United States 2026 to 2027 adds the federal holidays for both years.
- **If set badly:** A country with no built-in rules is refused. Loading does not change any calendar; add the holidays to each calendar afterwards.
- **See also:** [Holidays in the guide](../92-ticketing-setup-templates-and-categories.md#holidays).

## Ticket templates

**Where:** Administration → Templates → **Ticket templates** (open one to manage its tasks). **Permission:** administrator.

![Ticket templates list](../images/reference/tickets/11-ticket-templates.png)

*Figure 11: Ticket templates, with the number of tasks in each.*

![A ticket template with its tasks](../images/reference/tickets/12-ticket-template-tasks.png)

*Figure 12: A template: its subject and body on the left, its task checklist on the right.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Template name** / **Template Name** <!--f:modals/ticket_template/ticket_template_add.php#name--> <!--f:modals/ticket_template/ticket_template_edit.php#name--> | Required | Name agents see in the Template list on New Ticket. |
| **Subject** <!--f:modals/ticket_template/ticket_template_add.php#subject--> <!--f:modals/ticket_template/ticket_template_edit.php#subject--> | Empty | Pre-fills the ticket subject. Used exactly as typed; there are no merge fields. |
| **Details** (ticket body) <!--f:modals/ticket_template/ticket_template_add.php#details--> <!--f:modals/ticket_template/ticket_template_edit.php#details--> | Empty | Pre-fills the ticket body; good for a short questions list. |
| **Short description** / **Description** <!--f:modals/ticket_template/ticket_template_add.php#description--> <!--f:modals/ticket_template/ticket_template_edit.php#description--> | Empty | One line shown under the name in the list. |
| **Worksheet (added to every ticket made from this template)** <!--f:modals/ticket_template/ticket_template_add.php#worksheet_template_id--> <!--f:modals/ticket_template/ticket_template_edit.php#worksheet_template_id--> | None | A worksheet template whose blank form is attached to every ticket created from this template. Archived worksheet templates are not offered. |
| **Add it to a Project Template?** <!--f:modals/ticket_template/ticket_template_add.php#project_template--> | No | Also attaches the new template to a project template. Create only. |
| **Create a task** <!--f:ticket_template_details.php#task_name--> | Empty | Adds a checklist task. Every ticket made from the template gets these tasks. |
| **Name** (Editing task) <!--f:modals/ticket_template/ticket_template_task_edit.php#name--> | Required | Task wording; drag the handle on the page to reorder. |
| **Estimated Completion Time (Minutes)** <!--f:modals/ticket_template/ticket_template_task_edit.php#completion_estimate--> | 0 | Minutes copied onto each task created from the template (also used by project templates). |
| **Ticket Template** (project template pop-up) <!--f:modals/project_template/project_template_ticket_template_add.php#ticket_template_id--> | Required | Which ticket template to add as a step of a project template. |
| **Order** (project template pop-up) <!--f:modals/project_template/project_template_ticket_template_add.php#order--> | 1 | Position of that step in the project; lower runs first. |

**Clone:** the row menu and the template page have a **Clone** command. It makes "<name> (copy)" with the same subject, details, description, worksheet and (not archived) tasks, and opens it. It does not copy project template membership.

**Note:** Deleting a ticket template is permanent and also deletes its tasks and its place in any project template. Tickets already made from it are not changed.

## Canned responses

**Where:** Administration → Templates → **Canned responses**. **Permission:** administrator.

![Canned responses](../images/reference/tickets/13-canned-responses.png)

*Figure 13: Canned responses.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Canned response name** / **Name** <!--f:modals/canned_response/canned_response_add.php#name--> <!--f:modals/canned_response/canned_response_edit.php#name--> | Required | Name agents see under **Insert Canned Response**. |
| **Message** <!--f:modals/canned_response/canned_response_add.php#message--> <!--f:modals/canned_response/canned_response_edit.php#message--> | Required | The reply text. It lands in the reply box for the agent to edit before sending. Deleting a response is permanent. |

## Worksheet templates

**Where:** Administration → Templates → **Worksheet templates**, then open a template. **Permission:** administrator (the Administration module at edit level; deleting needs delete level). A worksheet is a form an agent fills in on a ticket.

![Worksheet templates](../images/reference/tickets/14-worksheet-templates.png)

*Figure 14: Worksheet templates, with the number of fields.*

![The fields of a worksheet template](../images/reference/tickets/15-worksheet-fields.png)

*Figure 15: Onsite Visit Checklist with its six fields; drag rows to reorder.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Template name** (new) <!--f:modals/worksheet_template/worksheet_template_add.php#worksheet_template_name--> | Required | Name of the form. |
| **Optional description** (new) <!--f:modals/worksheet_template/worksheet_template_add.php#worksheet_template_description--> | Empty | What the form is for. |
| **Template Name** (on the template page) <!--f:worksheet_template_details.php#worksheet_template_name--> | Required | Rename the form; **Save** applies. |
| **Description** (on the template page) <!--f:worksheet_template_details.php#worksheet_template_description--> | Empty | Edit the description. |
| **Field Name** <!--f:modals/worksheet_template/worksheet_field_add.php#field_name--> <!--f:modals/worksheet_template/worksheet_field_edit.php#field_name--> | Required | The question or label, for example Device condition. |
| **Field Type** <!--f:modals/worksheet_template/worksheet_field_add.php#field_type--> <!--f:modals/worksheet_template/worksheet_field_edit.php#field_type--> | Text | **Text (single line)**, **Text Area (multi-line)**, **Checkbox**, **Dropdown (select)**, **Signature** or **Section Heading**. |
| **Options** <!--f:modals/worksheet_template/worksheet_field_add.php#field_options--> <!--f:modals/worksheet_template/worksheet_field_edit.php#field_options--> | Empty | One choice per line. Only used by **Dropdown (select)**. |
| **Required field** <!--f:modals/worksheet_template/worksheet_field_add.php#field_required--> <!--f:modals/worksheet_template/worksheet_field_edit.php#field_required--> | Off | Marks the field as required on the worksheet form. |

**Clone:** the row menu of the list has **Clone**: "<name> (copy)" with the same description and fields, opened for editing.

**Note:** Deleting a worksheet template archives it; deleting a field removes it for good. An automation rule can attach a worksheet to a ticket by template (see [Ticket automation rules](#ticket-automation-rules)).

## Service catalog

**Where:** Administration → Templates → **Service catalog**. **Permission:** administrator. **Turn on:** Show Ticketing. The page lists the tile groups (**Categories**), the **Approval worker** switch and the items people request from **Request Something**.

![Service catalog](../images/reference/tickets/16-service-catalog.png)

*Figure 16: Service catalog: tile groups and the approval worker on top, items below.*

The item form is long; its top and its approval part are shown in these existing pictures.

![The top of the catalog item pop-up](../images/service-desk/46-catalog-item-form-top.png)

*Figure 17: The top of Edit Catalog Item.*

![The approval part of the catalog item pop-up](../images/service-desk/47-catalog-item-approval-and-risk.png)

*Figure 18: Approval, risk score and risk rules.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Name** <!--f:modals/service_catalog/service_catalog_item_add.php#name--> <!--f:modals/service_catalog/service_catalog_item_edit.php#name--> | Required | The tile title, for example New Laptop Request. |
| **Description** <!--f:modals/service_catalog/service_catalog_item_add.php#description--> <!--f:modals/service_catalog/service_catalog_item_edit.php#description--> | Empty | Text under the tile title. |
| **Sort Order** <!--f:modals/service_catalog/service_catalog_item_add.php#sort_order--> <!--f:modals/service_catalog/service_catalog_item_edit.php#sort_order--> | 0 | Tile position; lower first. |
| **Catalog category** <!--f:modals/service_catalog/service_catalog_item_add.php#catalog_category_id--> <!--f:modals/service_catalog/service_catalog_item_edit.php#catalog_category_id--> | None (shown under Other) | The tile group the item sits in. |
| **Ticket Subject** <!--f:modals/service_catalog/service_catalog_item_add.php#ticket_subject_template--> <!--f:modals/service_catalog/service_catalog_item_edit.php#ticket_subject_template--> | Required | Subject of the ticket created. Used as written. |
| **Ticket Category** <!--f:modals/service_catalog/service_catalog_item_add.php#ticket_category_id--> <!--f:modals/service_catalog/service_catalog_item_edit.php#ticket_category_id--> | Not categorized | Category the ticket gets. An SLA-exempt category means no SLA on these requests. |
| **Default Priority** <!--f:modals/service_catalog/service_catalog_item_add.php#default_priority--> <!--f:modals/service_catalog/service_catalog_item_edit.php#default_priority--> | Not set | Low, Medium or High. Drives the SLA target. |
| **Active** <!--f:modals/service_catalog/service_catalog_item_add.php#is_active--> <!--f:modals/service_catalog/service_catalog_item_edit.php#is_active--> | On | Off hides the tile without deleting it. |
| **Requires approval** <!--f:modals/service_catalog/service_catalog_item_edit.php#requires_approval--> | Off | Holds the ticket until the approval steps agree. [Details](#requires-approval). |
| **Risk score (0-100)** <!--f:modals/service_catalog/service_catalog_item_edit.php#risk_score--> | 0 (not rated) | Base risk. Rules add points; 1 to 33 is Low, 34 to 66 Medium, 67 and up High. |
| **Auto-approve below (0 = always ask)** <!--f:modals/service_catalog/service_catalog_item_edit.php#auto_approve_below--> | 0 | Requests scoring under this skip approval. [Details](#requires-approval). |
| **Remind every (hours)** <!--f:modals/service_catalog/service_catalog_item_edit.php#reminder_after_hours--> | 0 (off) | Hours between reminders to approvers who have not decided; at most 5 reminders. 0 to 2160. |
| **Escalate to administrators after (hours)** <!--f:modals/service_catalog/service_catalog_item_edit.php#escalate_after_hours--> | 0 (off) | Adds the active administrators as approvers once. [Details](#escalate-and-reject-timers). |
| **Reject if undecided after (hours)** <!--f:modals/service_catalog/service_catalog_item_edit.php#expire_after_hours--> | 0 (off) | Rejects the request and closes its ticket. [Details](#escalate-and-reject-timers). |
| **Approval worker** <!--f:service_catalog.php#catalog_approval_cron--> | Off | Switch for reminders, escalation, time-outs and out-of-office hand-over. [Details](#approval-worker). |
| **Name** (tile group) <!--f:modals/service_catalog/service_catalog_category_edit.php#category_name--> | Required | Title of the tile group. |
| **Description** (tile group) <!--f:modals/service_catalog/service_catalog_category_edit.php#category_description--> | Empty | Text under the group title. |
| **Sort order** (tile group) <!--f:modals/service_catalog/service_catalog_category_edit.php#category_sort_order--> | 0 | Group position. |
| **Active** (tile group) <!--f:modals/service_catalog/service_catalog_category_edit.php#category_is_active--> | On | Off hides the whole group from Request Something. |

The **Request form**, **Risk rules** and **Approval steps** tables inside the item pop-up are described in [Recurring requests, catalog and approvals](../12-recurring-requests-catalog-and-approvals.md#build-the-catalog-administrators). Condition and ticket-subject rules are the same there.

#### Requires approval
- **What it affects:** A request holds its ticket until every approval step agrees. The item must also have at least one step, or approval is skipped.
- **Default:** Off.
- **Example:** Requires approval on, risk 20, **Auto-approve below** 25: a request scoring 20 is approved without anyone being asked; one scoring 40 waits.
- **If set badly:** On with no steps: nothing waits. **Auto-approve below** set to 101 approves everything. Leave it 0 to always ask.
- **See also:** [Approvals](../12-recurring-requests-catalog-and-approvals.md#what-happens-to-a-request-that-needs-approval).

#### Escalate and reject timers
- **What it affects:** When a stage has waited this many hours, the active administrators are added as approvers (escalate) or the request is rejected with "no decision in time" and its ticket closed (reject).
- **Default:** 0, meaning off. Needs the approval worker switched on.
- **Example:** Escalate after 24, reject after 120: administrators are asked after a day; after five days an unanswered request is closed.
- **If set badly:** A reject time shorter than the escalate time rejects before anyone senior sees it. The requester loses the request; they must submit it again.
- **See also:** [Reminders, escalation and time-outs](../12-recurring-requests-catalog-and-approvals.md#reminders-escalation-and-time-outs).

#### Approval worker
- **What it affects:** One switch for the whole catalog: reminders, escalations, time-outs and moving approvals to out-of-office delegates. Runs with the main scheduler.
- **Default:** Off, so an upgrade changes nothing by itself.
- **Example:** Turned on with items set to remind every 24 hours: approvers get an in-app notice and an email once a day.
- **If set badly:** Off while items carry timers: the timers never fire and requests wait forever. On needs the scheduler and working mail. The change is audited.
- **See also:** [Out of office](../12-recurring-requests-catalog-and-approvals.md#out-of-office).

**Note:** Deleting a catalog item is refused while requests for it wait for approval; deactivate it instead. Past requests keep their answers and trail, and their tickets lose the link to the item.

## Ticket categories

**Where:** Administration → Tags & categories → **Categories**, then the **Ticket** tab. **Permission:** administrator. The page opens on Expense; the Expense, Income and Referral tabs are left over from removed billing features. Other tabs hold option lists used by other modules.

![Ticket categories](../images/reference/tickets/18-ticket-categories.png)

*Figure 19: Ticket categories. A group shows a **Group** badge; badges also show No SLA and Non-billable.*

![New Ticket Category](../images/reference/tickets/19-category-add.png)

*Figure 20: New Ticket Category.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Type** <!--f:modals/category/category_add.php#type--> | The tab you opened it from | Which list the entry belongs to. Fixed on the Ticket tab. |
| **Group** <!--f:modals/category/category_add.php#category_parent--> <!--f:modals/category/category_edit.php#category_parent--> | New group | Blank makes this a group; choose a group to make it a child. [Details](#group). |
| **SLA exempt** <!--f:modals/category/category_add.php#category_sla_exempt--> <!--f:modals/category/category_edit.php#category_sla_exempt--> | Off | Tickets get no SLA policy, due dates or breaches. [Details](#sla-exempt-and-non-billable). |
| **Non-billable** <!--f:modals/category/category_add.php#category_non_billable--> <!--f:modals/category/category_edit.php#category_non_billable--> | Off | Tickets default to not billable. [Details](#sla-exempt-and-non-billable). |
| **Category name** / **Name** <!--f:modals/category/category_add.php#name--> <!--f:modals/category/category_edit.php#name--> | Required | The category as agents and portal users see it. |
| **Color** <!--f:modals/category/category_add.php#color--> <!--f:modals/category/category_edit.php#color--> | Required | Badge color. |
| **Description** <!--f:modals/category/category_add.php#description--> <!--f:modals/category/category_edit.php#description--> | Empty | Helper text under the name in the list. |

#### Group
- **What it affects:** In pick lists a group that has children becomes a heading and only its children can be chosen; a group with no children is chosen itself.
- **Default:** New category is a group until you give it one.
- **Example:** Group **Hardware** with children **Laptops and Desktops** and **Printers and Peripherals**.
- **If set badly:** A group that has children cannot be chosen on a ticket itself, so a ticket needing a category must use one of its children.
- **See also:** [Categories](../92-ticketing-setup-templates-and-categories.md#categories).

#### SLA exempt and Non-billable
- **What it affects:** SLA exempt removes the policy, due dates and breaches from tickets in the category; this beats the contract fallback too. Non-billable makes new tickets default to not billable.
- **Default:** Off. Only Ticket categories have these switches.
- **Example:** Internal IT Work is marked both: housekeeping tickets never breach and never count as billable time.
- **If set badly:** Changing a flag does not touch open tickets. After saving, edit the category again: the pop-up offers **Apply to existing open tickets** with the count, a deliberate one-time step that changes only open tickets.
- **See also:** [Categories](../92-ticketing-setup-templates-and-categories.md#categories).

**Note:** Archive hides a category; restore and permanent delete are under the **Archived** tab.

## Ticket tags

**Where:** Administration → Tags & categories → **Tags**, then the **Ticket** button. **Permission:** administrator.

![Ticket tags](../images/reference/tickets/20-ticket-tags.png)

*Figure 21: Ticket tags. The buttons above the list switch between the six tag types.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Tag name** / **Name** <!--f:modals/tag/tag_add.php#name--> <!--f:modals/tag/tag_edit.php#name--> | Required | Label shown on the ticket. |
| **Type** <!--f:modals/tag/tag_add.php#type--> | The type button you came from | Department, Location, Contact, Credential, Asset or Ticket. Fixed when the tag is created. |

The pop-up also has a color swatch and an icon name (a Font Awesome name without `fa-`, for example `star`); they have no field names in the scan and are not counted. Deleting a tag is permanent.

## Ticket automation rules

**Where:** Administration → Ticketing → **Ticket automation** (the **New Rule** button). **Permission:** administrator. Related: [Automation and event rules](../100-automation-and-event-rules.md).

![Ticket automation rules](../images/reference/tickets/21-ticket-automation.png)

*Figure 22: The rule list with trigger, conditions, actions and last fired time.*

![New Automation Rule](../images/reference/tickets/22-rule-add.png)

*Figure 23: New Automation Rule.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Rule Name** <!--f:modals/ticket_automation/add_rule.php#rule_name--> <!--f:modals/ticket_automation/edit_rule.php#rule_name--> | Required | Name in the list and in the run log. |
| **Trigger** <!--f:modals/ticket_automation/add_rule.php#rule_trigger--> <!--f:modals/ticket_automation/edit_rule.php#rule_trigger--> | Scheduled check | When the rule runs. [Details](#trigger-and-run-once-per-ticket). |
| **Run once per ticket** <!--f:modals/ticket_automation/add_rule.php#rule_run_once--> <!--f:modals/ticket_automation/edit_rule.php#rule_run_once--> | Off | Scheduled checks only: stop after the rule first acts on a ticket. |
| **Condition field** <!--f:modals/ticket_automation/add_rule.php#cond_field[]--> <!--f:modals/ticket_automation/edit_rule.php#cond_field[]--> | First field of the trigger | What to test. The list changes with the trigger. |
| **Condition operator** <!--f:modals/ticket_automation/add_rule.php#cond_op[]--> <!--f:modals/ticket_automation/edit_rule.php#cond_op[]--> | equals | equals, not equals, greater than, less than or contains. |
| **Condition value** <!--f:modals/ticket_automation/add_rule.php#cond_value[]--> <!--f:modals/ticket_automation/edit_rule.php#cond_value[]--> | Empty | What to compare to (category id for Ticket category). A condition with an empty value is dropped. All conditions must match. |
| **Action** <!--f:modals/ticket_automation/add_rule.php#action_name[]--> <!--f:modals/ticket_automation/edit_rule.php#action_name[]--> | Set ticket priority | What to do. Actions run in the order listed. [Details](#actions). |
| **Action value** <!--f:modals/ticket_automation/add_rule.php#action_value[]--> <!--f:modals/ticket_automation/edit_rule.php#action_value[]--> | Empty | The action's input, for example `critical`, a user id, `userID:priority`, a status id, note text, a worksheet or script id. An action with an empty value is dropped, except those that need none. |
| **Order (lower runs first)** <!--f:modals/ticket_automation/add_rule.php#rule_order--> <!--f:modals/ticket_automation/edit_rule.php#rule_order--> | 0 | Rules with a lower number run before higher ones. |

#### Trigger and Run once per ticket
- **What it affects:** Scheduled check runs on every open ticket at each scheduler pass. Ticket created runs once as each ticket opens. RMM alert, asset offline and asset online run when the scheduler processes new events. Requester returns from vacation works on closed tickets.
- **Default:** Scheduled check. **Run once** is saved only for scheduled checks; for any other trigger it is cleared.
- **Example:** "Hours since last reply is more than 24" with Add automation note and Run once on: each stale ticket gets one note, not one per pass.
- **If set badly:** A scheduled rule without Run once can repeat its action on every pass. All triggers except Ticket created and vacation return need at least one condition, or the rule is refused. A vacation-return rule must include **Reopen ticket**.
- **See also:** [Automation and event rules](../100-automation-and-event-rules.md).

#### Actions
- **What it affects:** Real changes to tickets: set priority (low, medium, high or critical), assign, escalate (`userID:priority`), set status, add a note, AI triage, notify the assignee, close, reopen, add a worksheet, run an RMM script, create or acknowledge an alert.
- **Default:** Set ticket priority.
- **Example:** Close ticket on "On Hold and more than 336 hours since last reply" (the disabled rule in the demo).
- **If set badly:** **Close ticket** or **Run RMM script** with loose conditions acts on many tickets or machines at once. What a wrong user, status or script id does was not verified; try a new rule on one test ticket first.

**Clone:** each row has a **Clone** button. The copy is named "<name> (copy)" and **starts disabled**; edit it and click **Enable**.

**Note:** A rule can be disabled and enabled from the list without losing its settings; deleting it is permanent. Assign and escalate actions refuse a user who is not an active technician or is limited to other departments than the ticket's; set status and close follow **Counts as closed** and the outtake checks.
