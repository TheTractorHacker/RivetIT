# Automation and Event Rules

Event rules let RivetIT do things by itself. A rule says **When** something happens (a ticket is created, an SLA is about to be missed, a laptop is handed to someone), **If** it matches your conditions, **Then** do something (notify a technician, create a ticket, assign it in turn, send an email, call another system). Everything that runs on its own is gathered on one page, **Administration → Settings → Automation**: event rules, the older ticket rules, employee lifecycle workflows and a log of every run.

| | |
|---|---|
| **Where to find it** | Click your name at the top right → **Administration** → **Settings**, then the **Automation** tile (overview, switches, run log) or the **Event rules** tile (the rule list and editor). |
| **Who can use it** | Administrators only. Every Automation page and every change is limited to an administrator, and every change is written to the activity log and audit trail. |
| **Turn it on** | Nothing to enable. The **Enable automation rules** switch is on by default, but nothing happens until you create a rule. |

**New in 26.10.** The page called *Ticket Automation* in earlier guides is now one tab of Automation. Event rules are new: they react to about 180 different events (not only tickets), can combine conditions, can do thirteen kinds of things, are tested before use, and keep a run log with automatic retries. The older ticket rules keep working exactly as before.

## What it's for

- Tell the right people the moment something urgent happens (a High or Critical ticket, a failed sign-in, a revealed credential).
- Keep tickets moving without a person: hand new tickets to technicians in turn, raise the priority when someone replies to a ticket on hold, add a follow-up task when an SLA is at risk.
- Start the offboarding checklist when an employee is terminated, or open a ticket when an automated workflow step fails.
- Pass events on to other systems (a chat channel, an automation tool) with a webhook. See [Webhooks, Chat and Notifications](101-webhooks-chat-and-notifications.md).

## A quick tour

### The Automation hub

![The Automation page with the master switch, the action switches, the four tabs and the event rules overview](images/automation/01-automation-hub.png)

*Figure 1 — Administration → Settings → Automation. (1) **Enable automation rules**. (2) **Action switches**. (3) The four tabs. (4) The **Event rules** tab, which lists every rule and, below them, the older ticket rules. The demo company's example rules are shown.*

1. **Enable automation rules** turns every event rule off at once when you switch it off and press **Save**. Events still reach webhooks, and ticket rules and lifecycle workflows are not affected. It is on by default.
2. **Action switches** hold two actions that are **off by default** because they can change things outside RivetIT: *Allow rules to run RMM scripts* and *Allow rules to create Odoo users*. The **Certificate warning (days)** box (default 30) sets when the `certificate.expiring` event first fires; it fires again at 7, 1 and 0 days. See [Reference](#reference).
3. The tabs are **Event rules**, **Ticket rules** (the older engine, read only here), **Lifecycle workflows** (a summary of onboarding and offboarding templates) and **Run log**.
4. The first tab lists each rule in a table; the **Add or edit rules** button opens the full Event rules page.

### The Event rules page

![The Event rules page showing rule totals, filters and the list of rules](images/automation/02-event-rules.png)

*Figure 2 — Administration → Settings → Event rules. (1) **New rule**. (2) Totals: rules, turned on, turned off and failed runs in the last 24 hours. (3) Search and filters. (4) The on/off switch of a rule. (5) The rule written as a plain sentence. (6) When it last ran, a seven-day bar of results and the run total. (7) **Edit**, **Test**, **History**, **Duplicate** and **Delete**.*

Each rule is one card. The switch turns a rule on or off at once, without reloading. The sentence under the name ("When a ticket is created, and priority is High or Critical, then notify all technicians: …") is generated from the rule, so you can always read what a rule does without opening it. The coloured left edge turns red when the rule's last run failed.

Filters let you search by text and narrow by event group, action and on/off or failing. When rules for the *same event* exist, the **#** number beside the name is the **Order**: the lower number runs first. In the default sort you can drag a rule by its handle (or use the arrows) to reorder it among rules for the same event; the order is stored as 10, 20, 30 and so on.

## Common tasks

### Start from a recipe

A recipe is a ready-made rule that fills in the editor for you. Nothing is saved until you press **Save rule**.

![The Start from a recipe gallery with eleven ready-made rules](images/automation/03-recipes.png)

*Figure 3 — **Start from a recipe** (a collapsed section at the bottom of the Event rules page; it is shown automatically when there are no rules). (1) The eleven recipes.*

1. Open **Administration → Settings → Event rules**.
2. Expand **Start from a recipe** and click one, for example **Tell me when a High or Critical ticket arrives**.
3. The editor opens with the event, condition and action already filled in. Change what you like and press **Save rule**.

The eleven recipes are: tell me when a High or Critical ticket arrives; post to Slack or Teams when an SLA is breached; start the offboarding workflow when an employee is terminated; raise the priority when someone replies to a ticket on hold; notify when a stored credential is revealed; alert when a sign-in fails (at most 5 alerts a minute); add a note when a ticket is resolved; email the technician when a ticket is assigned to them; hand new tickets to the team in turn; add a follow-up task when an SLA is at risk; and open a ticket when an automated workflow step fails. A recipe is offered only when its event and action exist on your installation and, for status-based recipes, when you have a ticket status of that name (for example **On Hold** or **Resolved**).

### Build a rule from scratch

Click **New rule**. The editor has four numbered cards beside a sticky **Rule summary** that rewrites the sentence and lists the problems of each section while you type.

![The editor's first card with the chosen event and the live rule summary on the right](images/automation/04-editor-when.png)

*Figure 4 — The editor. (1) **When this happens**: choose one event. (2) What the chosen event is and which fields it carries. (3) The **Rule summary** with **Save rule**, **Save and test**, **Test without saving** and **Cancel**.*

**1. When this happens.** Search or open a group and pick one event. The panel under the title explains the event and lists **Fields this event carries**; you can use those field names in conditions and as `{placeholders}` in messages. The picker offers about 180 events in 17 groups, for example Tickets, SLA & escalations, Approvals & service catalog, Workflows & lifecycle, Assets & network, Endpoint agent (RMM), Security & sign-in, Audit & compliance and Training. Four clock events, `schedule.hourly`, `schedule.daily`, `schedule.weekly` and `schedule.monthly`, let a rule run on a timetable.

**2. Only if (optional).** Add conditions to run the rule only for some events.

![The condition builder with two conditions and the Check against recent events button](images/automation/05-editor-if.png)

*Figure 5 — **Only if**. (1) The builder: **Match ALL** or **ANY** of the conditions. (2) **Check against recent events** tests the conditions, and only the conditions, against the 10 most recent matching events and changes nothing.*

Each row is a field, an operator and a value. The operators are **is**, **is not**, **is one of** (comma separated), **contains** (ignores upper and lower case), **is greater than**, **is less than** (both need numbers) and **is empty**. Priority, ticket status, technicians and departments offer pick lists. **Add group (any/all of several)** lets you combine a few rows with their own ALL/ANY, one level deep; a rule can have at most 20 conditions. A field the event does not carry never equals anything; **is not** and **is empty** are true for it. **is** compares exactly, including capitals.

For events about a person or an asset, RivetIT looks up extra fields from the database before the rules are matched, so you can write `asset_type is Laptop` and `department is Finance & Accounting` for an `asset.assigned` event that only carries ids. The look-up fields are `department`, `client_name`, `location_name`, `asset_name`, `asset_type`, `asset_status`, `asset_make`, `asset_model`, `contact_name`, `contact_email`, `contact_department`, `job_title`, `employment_status`, `employee_type`, `user_group` (use *contains*) and `user_role`. "Department" and "client" mean the same thing in RivetIT.

**3. Then do this.** Pick one action; its form opens underneath.

![The list of thirteen actions and the Notify a user message box with insertable values](images/automation/06-editor-then.png)

*Figure 6 — **Then do this**. (1) Search the actions. (2) The action cards. Below them the chosen action's form, with clickable `{placeholder}` chips and a preview.*

The actions are listed under [Reference](#reference). Placeholders such as `{ticket_number}` or `{client_name}` use the same names as conditions. Only free-text fields (messages, subjects, notes) are filled in; web addresses, recipients, assignees and priorities are never taken from the event, so an event cannot redirect a rule.

**4. Settings.**

![The Settings card with name, switch, order, rate limit and stop on first match](images/automation/07-editor-settings.png)

*Figure 7 — Settings. (1) **Rule name**. (2) **Rule is on**. (3) **Order (priority)**, default 100 for a new rule. (4) **Most runs per minute**, default 30 (1 to 1000). (5) **Stop on first match**.*

A rule that is off never runs, but you can still test it. **Stop on first match** skips the later rules for the same event when this one matches. Below the fields, the **loop guard** (always on) is explained: a rule never runs twice in one chain of events and a chain is at most 3 rules long.

Press **Save rule**. A refused save returns to the editor with what you typed and every problem listed. The ticket actions (set fields, note, assign, email, task) need an event about a ticket (`ticket.*` or `catalog.request_*`) and are refused for other events.

### Test a rule before you rely on it

1. On the Event rules page click **Test** on the rule (or **Test without saving** in the editor, which tests the form as it stands).
2. Choose a **Sample event**: a sample with plausible values, one of your recent tickets, or a recent audit event of the rule's type.
3. Press **Run test**.

![The Test drawer for a rule with no conditions, showing that the action would fail](images/automation/08-test-drawer.png)

*Figure 8 — The **Test** drawer. It lists each condition with its result and what the action would do, or why it would fail. It is a dry run: nothing is written, queued or sent.*

In the picture the conditions matched, but the test reports **Would fail** because the sample ticket has no assigned technician to email. That is the kind of mistake a test is for. Note that the made-up sample event carries only a few fields, so a rule that depends on look-up fields (department, asset type) can show **Conditions did not match** for the sample while working for a real event; test those rules against a recent audit event or use **Check against recent events**.

### Read a rule's history and run a failed rule again

Click **History** on a rule. Each row shows the time, event, result, message, how long it took and, for failed runs, **Run again**.

![The History drawer listing runs with try 2 of 3, try 3 of 3 (gave up), a manual re-run and Run again buttons](images/automation/09-history-drawer.png)

*Figure 9 — **History**. (1) A run that failed on its last try shows **try 3 of 3 (gave up)**. (2) **Run again** runs the rule once more with the event the failed run kept.*

A failing action is tried up to three times by the job queue; every try is a row ("try 2 of 3", then "gave up"). **Run again** starts a new run (marked *run again by hand*) with the same event. It is refused when the run did not fail, the rule is deleted or off, or a re-run already succeeded, so a double click cannot make two tickets or two emails. A manual re-run is not held back by the rate limit, but the loop guard still applies. Runs from before the update kept no event and cannot be re-run. Tick **Failed runs only** to filter.

### Use the Run log

**Automation → Run log** is the same record for all rules, newest first (the newest 200 runs). Filter by result.

![The Run log with results ok, failed, throttled and loop_blocked](images/automation/10-run-log.png)

*Figure 10 — **Run log**. (1) The result filter. (2) A failed run on its last try, with the link to the run that repeated it.*

| Result | Meaning |
|---|---|
| **ok** | The action ran. |
| **failed** | The action raised an error; it is retried, up to 3 tries. |
| **throttled** | The rule hit its runs-per-minute limit. This is a decision, not a failure, and is not retried. One throttled row per minute is kept. |
| **loop_blocked** | The loop guard stopped a rule that would have triggered itself. Not retried. |
| **skipped** | The rule was off or deleted by the time its turn came. |

Old rows are removed with the activity-log retention period set under Administration → Compliance.

### Move an older ticket rule to an event rule

Ticket rules (the older engine) scan tickets by age on every cron pass and react to ticket events. They keep running exactly as before. Only a few can be converted, because the two engines work differently: rules triggered by an asset going **offline** or coming back **online** with the *notify the assigned technician* action and conditions on asset id, department, hostname, integration or RMM status.

![The Ticket rules tab with the Move ticket rules to event rules table](images/automation/11-ticket-rules.png)

*Figure 11 — **Ticket rules** tab. (1) A rule that **can import**. (2) **Import selected as event rules (switched off)**. Every other rule says why it stays a ticket rule.*

1. Open **Automation → Ticket rules** (or use **Convert to event rule** beside the rule on the first tab).
2. Tick the rule and press **Import selected as event rules (switched off)**. The copy is made switched off and the old rule is untouched. Importing twice makes one copy.
3. Check the copy, switch it on, then use **Switch over**: after a confirmation it turns the copy on and the old rule off in one step so only one acts. A row marked **Both are on** in red would run twice.

A ticket rule with no condition is not imported, because the old engine never ran such a rule. The older rules are edited under **Administration → Ticketing → Ticket automation**.

### Edit, clone and run the older ticket rules

The older rules have their own page, **Administration → Ticketing → Ticket automation** (also reached with **All automation** and **Run Log** buttons beside it). Each row has an edit button, **Enable** or **Disable**, a **Clone** button (the two overlapping squares) and a delete button. The last-run column reads, for example, "1 run in 30 days".

![The Ticket Automation Rules page with the Enable and Clone buttons](images/admin-config/66-ticket-automation-rules.png)

*Figure 12 — Ticket Automation Rules. (1) **Clone**. (2) **Disable** or **Enable**.*

**Clone** makes a copy named "... (copy)" with the same trigger, conditions and actions, and **switches it off**. Edit the copy, then click **Enable**. Cloning is written to the activity log. The same **Clone** command exists for ticket templates and worksheet templates (see [Ticketing Set-up, Templates and Categories](92-ticketing-setup-templates-and-categories.md)).

Two things about what the older actions now do:

- **Assign** and **Escalate** refuse a person who is not an active technician, or who is limited to other departments than the ticket's. The run log says "refused" and the ticket is not changed; an escalation still applies its priority part.
- **Set status** and **Close ticket** follow the status settings: a status that **Counts as closed** closes the ticket (and the name **Resolved** closes it like **Closed**). A ticket that still has an unsigned outtake form or an unfinished outtake worksheet is not closed by a rule.

### Lifecycle workflows

![The Lifecycle workflows tab with template counts, workflows in progress and auto-start](images/automation/12-lifecycle-tab.png)

*Figure 13 — **Lifecycle workflows**: onboarding and offboarding templates, workflows in progress and whether auto-start is on. **Manage templates & auto-start** opens the template pages.*

A workflow starts from an event rule whose action is **Start an employee workflow**, or by hand. The events `employee.created`, `employee.disabled` and `employee.offboarded` are raised for lifecycle changes: the first two only while **Employee workflows auto-start** is on and a rule or webhook listens for them. See [People Import and Employee Workflows](23-people-import-lifecycle-workflows-and-org-chart.md).

## Reference

### Actions

| Action | Needs | What it does |
|---|---|---|
| **Create a ticket** | any event | Opens a ticket with the subject, details and priority you set. |
| **Send a webhook** | any event | POSTs the event to a web address (signed if you enter a secret). The address must be public, or inside an allowed internal network (see [Webhooks](101-webhooks-chat-and-notifications.md)). |
| **Notify a user** | any event | An in-app notification to all technicians. |
| **Start an employee workflow** | an event about a person | Starts an onboarding or offboarding checklist for that person, once while one is open. |
| **Set ticket fields** | a ticket event | Changes status (by name), priority (Low, Medium, High), category or assignee, only where different. Leaves an internal note. The assignee must be an active technician. |
| **Add an internal note to the ticket** | a ticket event | A staff-only note. |
| **Assign the ticket** | a ticket event | To one technician, or rotating through 2 to 50 (round robin remembers its place per rule and skips technicians who are no longer active). |
| **Send an email** | a ticket event | To the assigned technician, the ticket's contact, a technician or a fixed address, through the mail queue. The recipient is fixed by the rule. |
| **Add a task to the ticket** | a ticket event | A checklist task with an optional assignee and due date. |
| **Run an RMM script** | a device event (`rmm.*`) | Off until **Allow rules to run RMM scripts** is on. Runs a library script as the technician you choose, under that technician's permissions and the approval rules. **UNVERIFIED LIVE.** |
| **Create an Odoo user** | a person event | Off, and no Odoo write connection ships, so even when on it stops with a message. Exists for testing the rule shape. |
| **Send a chat message** | any event | Through the chat sender. With no sender installed the run fails with a clear message. **UNVERIFIED LIVE** (see [Webhooks, Chat and Notifications](101-webhooks-chat-and-notifications.md)). |
| **Entra: disable the person's account** / **add the person to groups** | an event about a person | Need **Allow RivetIT to change Entra accounts** (off by default; see [Directory, Entra, Intune and Odoo](102-directory-entra-intune-and-odoo.md)). **UNVERIFIED LIVE.** |

### Events raised by the clock and by cron

Cron raises these only while an enabled rule (or a webhook naming them) listens, and only once per thing.

| Event | When |
|---|---|
| `ticket.sla_warning` | Once per SLA clock when 80% of it is used and the clock is running. |
| `ticket.sla_breached` | Once when the clock runs out. A breach already more than a day old when first seen is recorded but not announced. |
| `asset.offline` / `asset.online` | When an RMM-linked asset changes status. |
| `certificate.expiring` | Within the **Certificate warning (days)** window (default 30), then at 7, 1 and 0 days. |
| `credential.rotation_due` | Once per rotation due date, up to 30 days overdue. The payload never includes the username, password or note. |
| `schedule.hourly`, `.daily`, `.weekly`, `.monthly` | A clock tick at the first cron pass of each period, with `hour`, `weekday` (1 = Monday) and `day_of_month` fields. Missed hours are not made up. |

For "every Monday at 8", use `schedule.hourly` with conditions `weekday` is 1 and `hour` is 8. The times are the server's.

### Safety limits

| Limit | Value |
|---|---|
| Runs per rule per minute | 30 by default, 1 to 1000 |
| Conditions per rule | 20 |
| Tries for a failing action | 3 |
| Loop guard | A rule cannot run twice in one chain; a chain is at most 3 rules |
| Run log | Newest 200 runs shown |

## Tips and good practice

- **Test first, switch on later.** Create the rule switched off, use **Test**, then turn it on.
- **Be specific.** A rule with no condition runs for every event of that type. The rate limit (30 a minute) stops a flood, but a quiet rule is easier to trust.
- **Notes.** The editor's placeholder preview and the sample event do not add the database look-up fields, so a message using `{department}` can look empty in the editor while filling in for a real event.
- **Note.** The reason shown next to an older ticket rule triggered by *Ticket created* reads "Unknown trigger"; it means the rule has no event-rule equivalent and keeps running as a ticket rule.
- Name rules after what they do ("Urgent ticket created") so the run log reads well.
- **UNVERIFIED LIVE:** running RMM scripts, the Entra actions and chat messages have been proven against recording test doubles, not against a real device, tenant or workspace.

## Related guides

- [Webhooks, Chat and Notifications](101-webhooks-chat-and-notifications.md)
- [Directory, Entra, Intune and Odoo](102-directory-entra-intune-and-odoo.md)
- [People Import and Employee Workflows](23-people-import-lifecycle-workflows-and-org-chart.md)
- [Ticketing Setup, Templates and Categories](92-ticketing-setup-templates-and-categories.md)
