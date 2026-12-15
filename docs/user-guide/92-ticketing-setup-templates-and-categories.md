# Administration: Ticketing Set-up, Templates and Categories

This guide covers the Administration pages that shape how the service desk behaves: ticket settings, statuses, labor types, SLA calendars, SLA policies and holidays; the reusable content agents pick from (ticket templates, canned responses, worksheet templates and the service catalog); and the lists that keep data tidy (categories, tags and custom links). Mail pages are in [Mail Intake and Email Templates](91-mail-intake-and-email-templates.md). Rules that act on tickets are in [Automation and Event Rules](100-automation-and-event-rules.md).

| | |
|---|---|
| **Where to find it** | Administration → **Ticketing**, **Templates** or **Tags & Categories**, and **Settings → Ticketing**. Each sidebar entry opens a directory of tiles; click a tile to open the page. |
| **Who can use it** | Administrators only. Agents use the results (statuses, templates, categories) but cannot change them here. |
| **Turn it on** | **Settings → Ticketing** and **Settings → Projects** need **Show Ticketing** on (**Settings → Modules**). |

## What it's for

- Decide how tickets are numbered, assigned, closed and rated.
- Define response and resolution targets (SLAs) that follow business hours and holidays.
- Save time with ticket templates, canned replies, worksheets and a one-click request catalog.
- Keep the categories, tags and links that agents choose from tidy.

New in 26.10: statuses can **pause the SLA clock**; categories can be **SLA exempt** or **Non-billable**; the Ticket settings page is split into sections with a jump bar; the service catalog gained categories and approvals; the "Ticket automation" tile now leads to the new automation area (see [100](100-automation-and-event-rules.md)).

New in 26.10.84 to 26.10.91: a status can be marked **Counts as closed** or **Parked** (see [Ticket statuses](#ticket-statuses)); a ticket template can carry a **Worksheet**; ticket templates, worksheet templates and ticket automation rules have a **Clone** command; and Administration has a new tile, **Mail domain routing** (see [91](91-mail-intake-and-email-templates.md#choose-which-domains-may-file-mail-into-a-department)).

## A quick tour

![The Ticketing directory with numbered call-outs](images/admin-config/41-ticketing-hub.png)

*Figure 1 — The **Ticketing** directory. (1) **Mailboxes**, with a health chip ("1 needs attention"). (2) **SLA policies**, with a count. (3) **Ticket automation**.*

The directory has three groups. **Tickets**: Ticket statuses, Labor types, Ticket automation. **Email intake**: Mailboxes, Mail requests. **Service levels**: SLA policies, Business hours, Holidays.

![The Templates directory with numbered call-outs](images/admin-config/42-templates-hub.png)

*Figure 2 — The **Templates** directory. (1) The **New** button on a tile creates one without opening the list first. (2) **Service catalog**.*

![The Tags and categories directory with numbered call-outs](images/admin-config/43-tags-categories-hub.png)

*Figure 3 — **Tags & categories**. (1) **Categories**. (2) **Tags**. (3) **Custom links**. The other tiles are AI settings, People import and Employee workflow templates.*

| Page | Path | Use it to |
|---|---|---|
| Ticket Settings | Settings → Ticketing | Numbering, defaults, auto-close, CSAT, kanban |
| Ticket statuses | Ticketing → Ticket statuses | Add your own statuses; mark which count as closed, pause the SLA or are parked |
| Labor types | Ticketing → Labor types | Label the time on a ticket reply |
| Business hours, SLA policies | Ticketing → Business hours, SLA policies | Calendars and response/resolution targets |
| Holidays | Ticketing → Holidays | The list of holidays calendars pick from |
| Ticket templates, Canned responses, Worksheet templates, Service catalog | Templates | Faster ticket entry, replies and forms |
| Categories, Tags, Custom links | Tags & Categories | Lists agents choose from |

## Common tasks

### Ticket settings

Go to **Settings → Ticketing**, change what you need and click **Save**. The page has an **ON THIS PAGE** bar with five sections: **Numbering & intake**, **Defaults for new tickets**, **Reporting**, **Customer Satisfaction (CSAT)** and **Views & Kanban**.

![Ticket Settings with numbered call-outs](images/admin-config/44-ticket-settings.png)

*Figure 4 — Ticket Settings. (1) **Ticket Prefix**. (2) **Email-to-ticket parsing**. (3) Hours before resolved tickets close. (4) **Default Ticket Assignee**.*

| Field | What it does |
|---|---|
| **Google review link** | Optional. Departments see a "Leave us a Google review" prompt after a 4 or 5 star rating. |
| **Terms & Conditions link** | Optional. Linked from the outtake and worksheet signing pages; nothing is linked until you set it. |
| **Ticket Prefix** | Letters and hyphens in front of every ticket number, for example `TCK-`. Email replies are matched by this tag. |
| **Next Number** | The number the next ticket gets. It can be raised but not lowered. |
| **Email-to-ticket parsing** | Lets the mail script read mailboxes. Whether strangers become requests is set per mailbox. See [91](91-mail-intake-and-email-templates.md). |
| **Autostart Ticket Timer** | Starts the ticket timer automatically instead of by hand. |
| **Number of hours to auto close resolved tickets** | After this many hours (minimum 24) a ticket still in **Resolved** becomes **Closed**. Needs the scheduler. |
| **Default Ticket Assignee** | The technician given every new ticket that nobody else assigned. |
| **Default Category** | The category given to tickets created without one. |
| **Default Status** | Overrides the normal start status for every new ticket. Left unset, a ticket starts as **New**, or as a status named exactly **Assigned** when one exists and a technician is on it. |
| **Show Avg Resolution Time on the dashboard**, **Exclude project-linked tickets...** | Reporting switches for that dashboard figure. |
| **Enable CSAT ratings** | Departments and guests can rate closed tickets with faces. **Reminder email delay** sends one reminder after that many days. **Low-rating follow-up threshold** reopens a ticket rated at or below the chosen face (from **Very unhappy or below** to **Happy or below**). |
| **Email address to notify when new tickets are raised** | The same setting as **New Ticket Alert Email** under Notifications. A distribution list works well. |
| **Tickets Default View** | **List**, **Compact** or **Kanban**. Two kanban switches allow ordering inside a column and moving between columns. |

![The CSAT and views sections of Ticket Settings](images/admin-config/45-ticket-settings-csat.png)

*Figure 5 — The CSAT section. (1) **Enable CSAT ratings**, with the reminder delay and the low-rating threshold below it.*

### Ticket statuses

Five built-in statuses always exist: **New**, **Open**, **On Hold**, **Resolved** and **Closed**. A sixth, **Unresolved**, is added by a database update as an ordinary status that you can edit, deactivate or delete like your own. You can add more.

1. Go to **Ticketing → Ticket statuses** and click **New Ticket Status**.
2. Enter a **Name** and pick a **Color**.
3. Tick **Counts as closed** for a status that ends a ticket without resolving it (for example Unresolved).
4. Tick **Pauses the SLA clock** for statuses where the ticket waits on someone else (for example Waiting on Customer or Waiting on Vendor).
5. Tick **Parked (hidden from dashboards and metrics)** for statuses where you deliberately leave a ticket alone for a while.
6. Click **Create**.

![The Ticket statuses list with numbered call-outs](images/admin-config/46-ticket-statuses.png)

*Figure 6 — Ticket statuses. (1) **New Ticket Status**. (2) **Counts as**: **Open** or **Closed**. (3) **SLA clock**: **Runs** or **Paused**. (4) **Parked**. (5) A custom status; click its name to edit.*

![The New Ticket Status pop-up](images/admin-config/47-ticket-status-add.png)

*Figure 7 — New Ticket Status. (1) **Counts as closed**. (2) **Pauses the SLA clock**. (3) **Parked**.*

The three switches are independent:

| Switch | What a ticket in that status does |
|---|---|
| **Counts as closed** | The ticket leaves the open lists, tiles, sidebar counts and dashboards exactly like **Closed**, and gets resolved and closed time stamps. Nothing is emailed to the client, and no "closed" entry or satisfaction (CSAT) request is created. Moving it back to an open status reopens it. Saving the status also updates the tickets already in it. The **Counts as** column shows **Closed** for these, and for statuses named Resolved or Closed. |
| **Pauses the SLA clock** | The SLA does not run while a ticket is in this status, and it is never shown as breached because of the wait. |
| **Parked** | The ticket stays unresolved but disappears from the dashboards, the default ticket list and board, the open-ticket counts and the overdue and SLA-breach alerts. Search, the "All" view, **Show parked** on the ticket list and the ticket tabs of a department, person, asset or project still show it. **Parked does not pause the SLA clock**, so tick both for a "waiting" status. |

**On Hold** is ticked as **Parked** when a database update first adds the column (26.10.89, DB 2.6.238), so On Hold tickets drop out of the default list on an older installation. A new installation has no parked status until you tick one. The "Waiting on ..." statuses are never ticked for you, because they still need follow-up. How parked tickets show on the ticket list is in [Tickets: List and Views](10-tickets-list-and-views.md).

Only the statuses with an id above the built-in five have a clickable name. The **Edit** entry in the actions menu works for every status, but on a built-in one the name is read-only and **Inactive** is not allowed: you can still change its color, order and the three switches. The built-in five cannot be renamed, deactivated or deleted. Any other status can be deleted only after it is made inactive; the **Delete** entry then appears in its actions menu.

### Labor types

**Ticketing → Labor types** holds the labels agents pick for the time they log on a ticket reply (for example Remote support, Onsite visit, After hours). Click **New Labor Type** and give it a **Name**, a **Default Rate (per hour)** and a **Color**.

![The Labor types list with numbered call-outs](images/admin-config/54-labor-types.png)

*Figure 8 — Labor types. (1) **New Labor Type**. (2) **Default Rate**.*

This edition has no billing, so the rate is not charged to anyone. The only use the code makes of it is in technician reports: time worked on a reply whose labor type has a rate above zero counts as billable time, and a reply with no labor type or a zero rate counts as non-billable. Set the rate to 0 on a type such as "Internal (no charge)" to keep it out of billable figures.

### Set up SLA targets

An SLA here is a pair of due times on each ticket: a **response** target and a **resolution** target, counted in minutes of business time. Set it up in three steps.

**1. A business-hours calendar.** Go to **Ticketing → Business hours** and click **New Calendar**. Enter a name and time zone; the calendar starts as Monday to Friday, 09:00 to 17:00. Open it to tick the open days, set open and close times, tick **Default calendar** and manage holidays. A calendar with no open days counts as 24/7.

![The SLA Business Hours Calendars list with numbered call-outs](images/admin-config/48-sla-calendars.png)

*Figure 9 — Calendars. (1) **New Calendar**. (2) The open days. (3) The default calendar.*

![The Edit Calendar pop-up](images/admin-config/49-sla-calendar-edit.png)

*Figure 10 — Editing a calendar: **Business Hours** at the top, **Holidays** below. Pick a holiday from the catalog and click **Add**, or choose "Enter a custom holiday".*

Holidays you add to a calendar are copied in, so later edits to the catalog do not change calendars. Choose another default from the actions menu; the default calendar cannot be deleted. Deleting any other calendar switches its policies to 24/7.

**2. A policy.** Go to **Ticketing → SLA policies** and click **New Policy**. Enter a **Name**, choose the **Business Hours Calendar** (or "24/7 (no business-hours calendar)"), choose the **Pause Statuses**, set the response and resolution minutes for **Low**, **Medium** and **High** priority, and tick **Default policy** for the one that applies to everyone.

![The SLA Policies list with numbered call-outs](images/admin-config/50-sla-policies.png)

*Figure 11 — Policies. (1) The calendar each policy counts on. (2) Targets as response/resolution minutes for Low (L), Medium (M) and High (H). (3) The pause statuses. (4) The default policy.*

![The Edit SLA Policy pop-up](images/admin-config/51-sla-policy-edit.png)

*Figure 12 — Editing a policy. A blank target means no policy target for that priority; the ticket then falls back to the hours on its contract, if any.*

A status pauses the clock when it carries **Pauses the SLA clock** on the status page or is listed in the policy's **Pause Statuses**; the two lists add together.

**3. Watch it on tickets.** A ticket gets its due dates when it is created and again when its subject, category or priority changes. Its **SLA** panel shows Response and Resolution meters: a countdown, **Paused**, **Outside hours**, **Met** or **Breached**. See [Working a Ticket](11-working-a-ticket.md).

Good to know:

- A ticket keeps the policy it was given. Changing the default later affects new tickets only. A contract can name its own policy.
- Priorities other than Low and Medium use the High targets.
- Policies are archived, not deleted. **Show Archived** lists them and **Unarchive** restores one.
- A category marked **SLA exempt** gives its tickets no policy, due dates or breaches (see [Categories](#categories)).

### Holidays

**Ticketing → Holidays** is the catalog that SLA calendars pick from. Nothing in the catalog affects an SLA until you add a holiday to a calendar.

![The Holidays catalog with numbered call-outs](images/admin-config/52-holidays.png)

*Figure 13 — Holidays. (1) **Load Holidays**. (2) The arrow menu, which holds **Custom Holiday**. (3) **Source**: built-in entries show the country's term, such as **Federal Holidays**; your own show **Custom**.*

![The Load Holidays pop-up](images/admin-config/53-holiday-load.png)

*Figure 14 — Load Holidays: pick a country, then **From Year** and **To Year**.*

**Load Holidays** generates public holidays for the United States, United Kingdom, Canada or Australia for a range of up to ten years and skips dates already present. The country defaults to your company country. Filter the list by country and year, and bulk-delete with the checkboxes.

### Templates and canned responses

**Ticket templates.** A ticket template pre-fills the New Ticket form and adds a checklist of tasks.

1. Go to **Templates → Ticket templates** and click **New Ticket Template**.
2. Enter the **Template Name**, **Subject**, the details text and a short **Description**.
3. Under **Worksheet**, optionally choose a worksheet template. It is added to every ticket made from this template.
4. To include it in a project template, choose one under **Add it to a Project Template?**.
5. Click the template name to open it. Type a task in **Create a task**; drag the handle to reorder; use the task menu to edit it (its **Name** and **Estimated Completion Time** in minutes) or delete it.

![The Ticket templates list with numbered call-outs](images/admin-config/55-ticket-templates.png)

*Figure 15 — Ticket templates. (1) **New Ticket Template**. (2) The number of tasks in each. (3) The row menu, with **Clone** and **Delete**.*

![A ticket template with its tasks](images/admin-config/56-ticket-template-details.png)

*Figure 16 — A template. (1) **Clone**. (2) **Edit template**. (3) Add a task. (4) Drag to reorder.*

![The Edit Ticket Template pop-up with the Worksheet list](images/admin-config/65-ticket-template-edit.png)

*Figure 17 — Editing a template. (1) **Worksheet**: choose a worksheet template, or **- None -**.*

Agents use a template from the **Template** list on the New Ticket form: it fills the subject and details, and its tasks are added to the new ticket. When the template has a worksheet, a blank copy of it is attached to the ticket as well, ready for the technician to fill in on the ticket's **Worksheets** panel. The subject is used as typed, with no merge fields. **Delete** removes the template and its tasks permanently.

**Clone** (in the row menu, or the button on the template page) makes a copy named "... (copy)" with the same subject, details, description, worksheet and tasks, and opens it so you can rename and adjust it. The copy is not added to any project template.

**Canned responses.** Go to **Templates → Canned responses**, click **New Canned Response**, enter a **Name** and the **Message**, and click **Create Canned Response**. On a ticket, agents click **Insert Canned Response** above the reply box; the text lands in the reply for them to edit before sending. Deleting one is permanent.

![The Canned responses list with numbered call-outs](images/admin-config/57-canned-responses.png)

*Figure 18 — Canned responses. (1) **New Canned Response**. (2) Click a name to edit it.*

**Worksheet templates.** A worksheet is a form a technician fills in on a ticket's **Worksheets** panel, for example an onsite visit checklist. Go to **Templates → Worksheet templates**, click **New Template**, then open it and click **Add Field**. A field has a **Field Name**, a **Field Type** (**Text (single line)**, **Text Area (multi-line)**, **Checkbox**, **Dropdown (select)** with options one per line, **Signature** or **Section Heading**) and a **Required field** tick. Drag rows to reorder. An automation rule can attach a worksheet to a ticket automatically, and a ticket template can carry one (see [Templates and canned responses](#templates-and-canned-responses)). To reuse a worksheet as a starting point, use **Clone** in the row menu of the list: it copies the name (with "(copy)" added), the description and all the fields, and opens the copy.

![The Worksheet templates list with numbered call-outs](images/admin-config/58-worksheet-templates.png)

*Figure 19 — Worksheet templates. (1) **New Template**. (2) The number of fields. (3) The row menu: **Edit**, **Clone**, **Delete**.*

![A worksheet template and its fields](images/admin-config/59-worksheet-template-fields.png)

*Figure 20 — The fields of the Onsite Visit Checklist template, with type, options and required ticks.*

**Other templates** under **Templates**: **Project templates** (reusable plans made of ticket templates), **Onboarding templates** (a project template marked for onboarding a new department), **Document templates** (starting text for new documents), **Contract templates** (preset contract terms), **Vendor templates** and **License templates** (pre-filled records). **Employee workflow templates** live under **Tags & Categories**; see [People Import, Lifecycle Workflows and the Org Chart](23-people-import-lifecycle-workflows-and-org-chart.md).

### The service catalog list

**Templates → Service catalog** manages the tiles people click on **Request service**. Each item pre-fills the normal ticket form with a **Ticket Subject**, **Ticket Category** and **Default Priority**; an item can also carry request form fields, risk rules and approval steps. This page also holds the tile groups (**Categories**) and an **Approval worker** switch.

![The Service catalog with numbered call-outs](images/admin-config/60-service-catalog.png)

*Figure 21 — Service catalog. (1) **New Catalog Item**. (2) **Order** controls where a tile sits. (3) **Active**: an inactive item is hidden.*

Building items, forms, risk rules and approvals is covered in [Recurring Requests, the Catalog and Approvals](12-recurring-requests-catalog-and-approvals.md). For a basic item: click **New Catalog Item**, enter **Name**, **Description**, **Icon** and **Sort Order**, choose a **Catalog category**, the ticket subject, category and priority, leave **Active (visible on Request Something)** ticked and click **Create**. **Deactivate** hides an item without deleting it; **Delete** is permanent.

### Categories

Go to **Tags & Categories → Categories**.

![Ticket categories with numbered call-outs](images/admin-config/61-ticket-categories.png)

*Figure 22 — Ticket categories, on a wide screen because the tab row overlaps the search box at 1440 px. (1) The **Ticket** tab. (2) **New Ticket Category**. (3) A group; its children appear beneath as "Group / Name". Badges show **No SLA** and **Non-billable**.*

The page opens on the **Expense** tab. Expense, Income and Referral are leftovers from the removed billing features; click **Ticket** to manage ticket categories. The other tabs are option lists other modules use: Network Interface, Asset Status, Software Type, Rack Type and Contact Note Type.

A category at the top level is a **Group**. Give a category a Group and it becomes a child. In pick lists a group with children becomes a heading and only its children can be chosen; a group with no children is chosen itself. **Archive** hides a category; the **Archived** tab offers **Restore** and permanent **Delete**.

![The New Ticket Category pop-up with numbered call-outs](images/admin-config/62-category-add.png)

*Figure 23 — New Ticket Category. (1) **Group**: leave "New Group / Ungrouped" to create a group. (2) **SLA exempt**. (3) **Non-billable**.*

**SLA exempt** means tickets in the category get no SLA policy, due dates or breaches. **Non-billable** makes tickets in it default to not billable. Changing a flag affects only new tickets and tickets later moved into or out of the category. To change tickets that are already open, save the flag first, then edit the category again: the pop-up then offers **Apply to existing open tickets** and shows how many would change.

### Tags and custom links

**Tags.** Go to **Tags & Categories → Tags**. Tags come in six types: Department, Location, Contact, Credential, Asset and Ticket. Use the buttons above the list to switch type, then **New ... Tag** for a name, color and icon (a Font Awesome name without the `fa-` prefix, such as `star`). A tag's type is fixed when it is created. The **Archived** button lists archived tags.

![Ticket tags with numbered call-outs](images/admin-config/63-ticket-tags.png)

*Figure 24 — Ticket tags. (1) The **Ticket** type. (2) **New Ticket Tag**.*

**Custom links.** Go to **Tags & Categories → Custom links** and click **New Link**. Enter a **Name**, **Order**, the **URI** (tick the box beside it to open a new tab) and an **Icon**. **Location** decides where the link appears.

![Custom links with numbered call-outs](images/admin-config/64-custom-links.png)

*Figure 25 — Custom links. (1) **New Link**. (2) Address and new-tab flag. (3) Where each link shows.*

| Location | Where it appears |
|---|---|
| **Main Side Nav** | Bottom of the agent sidebar |
| **Top Nav (Icon Required)** | Icon in the top bar |
| **Department Portal Nav** | The employee portal menu |
| **Admin Nav** | Bottom of the Administration sidebar |
| **Reports Nav** | The Reports sidebar |

## Reference

| SLA meter on a ticket | Meaning |
|---|---|
| Countdown ("in 2h 15m") | Running inside business hours |
| **Paused** | The ticket is in a status that pauses the clock |
| **Outside hours** | The calendar is closed |
| **Met** / **Breached** | Target reached in time / missed |

| Ticket priority | Used by |
|---|---|
| Low, Medium, High | New Ticket form, catalog items, SLA targets (anything else uses High) |

| Built-in status | Pauses SLA by default | Parked by default |
|---|---|---|
| New, Open, On Hold, Resolved, Closed | No (add the policy's **Pause Statuses** or tick the status to pause) | No, except **On Hold** on an installation updated to 26.10.89 or later from an older release |

## Tips and good practice

- Start with one calendar and one default policy. Add a second only when a team truly needs different hours.
- Tick **Pauses the SLA clock** on every "waiting on someone else" status, so no one has to edit policies.
- Use **Parked** sparingly. A parked ticket is invisible on the default list and the dashboards, so it can be forgotten; park only statuses you review on purpose, and tick **Pauses the SLA clock** with it.
- Give a status that ends a ticket without resolving it (such as Unresolved) **Counts as closed**, so it stops showing as open work. Remember that the client is not told.
- Clone a ticket template, worksheet template or automation rule to make a variant; the copy of a rule starts switched off.
- Set the **Default Category** and **Default Ticket Assignee** so nothing lands unsorted.
- Name templates by task ("Laptop Replacement"), not by team.
- Archive rather than delete when a category or policy is retired, so history stays readable.
- Create an "Internal" category that is **SLA exempt** and **Non-billable** for IT housekeeping tickets so they do not distort SLA reports.

## Related guides

- [Mail Intake and Email Templates](91-mail-intake-and-email-templates.md)
- [Settings Reference](90-settings-reference.md)
- [Automation and Event Rules](100-automation-and-event-rules.md)
- [Tickets: List and Views](10-tickets-list-and-views.md)
- [Working a Ticket](11-working-a-ticket.md)
