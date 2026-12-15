# Service Desk: The Ticket List and Ticket Views

A ticket is one request or fault from one person, with the whole conversation, the time spent and the outcome kept in one place. This page covers the **Tickets** list: how to find tickets, how to keep your favourite filters as **Ticket Views**, how to change several tickets at once, how to see tickets as a board and how to create a new one. It also covers **Requests**, the page that holds email from senders the app does not know. Working inside one ticket is in [Working a Ticket](11-working-a-ticket.md).

| | |
|---|---|
| **Where to find it** | Sidebar → **Service Desk** → **Tickets** and **Requests**. Inside a department workspace, **Support → Tickets** shows only that department's tickets. |
| **Who can use it** | Module **Tickets, assets & docs**: **Read** to see tickets (including internal notes) and the **Requests** page. **Modify** to create tickets, use the quick pills in the list, run bulk actions, save your own views and set your own default view. **Full** to delete tickets, share a view with every agent and set the default view for everyone. |
| **Turn it on** | **Show Ticketing** under Administration → Settings → Modules. Anything that sends email also needs a mail server (see [Mail intake and email templates](91-mail-intake-and-email-templates.md)). |

## What it's for

- See every open request at a glance, grouped by category, with the priority, status, agent and service-level state of each.
- Narrow the list with filters, remember a combination as a **Ticket View**, and have **Tickets** open on the view you use most.
- Log a request that arrived by phone, in person or by email, and check first that nobody has already logged the same fault.
- Start an onboarding or offboarding workflow for a person straight from the list (**New from workflow**).
- Triage emailed requests from unknown senders before they become tickets.

![The Service Desk group open in the sidebar, listing Tickets, Recurring Tickets, Request service, Approvals, HR requests, CSAT Ratings, Requests, Problems and Changes](images/service-desk/01-sidebar-service-desk.png)

*Figure 1 — The Service Desk group. The badges are live counts. **CSAT Ratings** appears only when ratings are switched on (see [Problems, Changes and CSAT](13-problems-changes-and-csat.md#csat-ratings)). **HR requests** appears only for people who can edit departments and only when the Employee portal allows HR requests (see [Recurring tickets, the request catalog and approvals](12-recurring-requests-catalog-and-approvals.md#hr-requests)). The catalog entry is labelled **Request service**; its page is headed **Request Something**.*

## A quick tour

![The ticket list filtered to the Hardware board, with numbered call-outs](images/service-desk/02-ticket-list-tour.png)

*Figure 2 — The ticket list, filtered to the Hardware board. The window is wide enough here for the Ticket Views panel and every column.*

| # | What it is | What it does |
|---|---|---|
| **(1)** | Stat tiles | **All Tickets**, **Unassigned**, **Unresolved**, **Due Today**, **Overdue**, **On-Site Open** and **My Active**. Click one to filter the list to it. **Unresolved** counts every ticket that has not been resolved or closed, whatever its status (see below for the two kinds of status it leaves out); it is not the same thing as the **Unresolved** status. **Due Today** and **Overdue** use the ticket's **Due** date, not the service-level target. |
| **(2)** | **Ticket Views** | Saved filter sets (shared ones first, then your own) with a star to make one your default, then **Boards**, the top-level categories. |
| **(3)** | Filter bar | Search, **Board**, **Category**, the status button, **Priority**, **Assigned to**, the date range, **Reset filters** (or **Reset**) and **More filters**. See [Filters at a glance](#filters-at-a-glance). |
| **(4)** | **Filtered by** chips | One chip for each filter you chose, such as **Board: Hardware**, each with a cross to remove it, and **Clear all**. |
| **(5)** | **New Ticket** | Opens the new-ticket form. The arrow beside it holds **New from workflow…** and **Export**. |
| **(6)** | **Hide filters** / **Show filters** | Folds the stat tiles and the whole filter bar away so the table gets the space. The choice is remembered in your browser. |
| **(7)** | **Hide views** / **Show views** | Folds the Ticket Views panel away to give the table the full width. The choice is remembered in your browser. On windows narrower than about 1,700 pixels the panel starts hidden. |
| **(8)** | Column headings | Click a heading to sort. Tickets sit under a header for each category; click a header to fold the group. |

Each row shows the ticket number (a plain grey chip), the subject (with a thin bar and a count such as 2/3 when the ticket has tasks), the category and priority (each a coloured dot and a word), the department and person, a **CSAT** face once the person has rated it, the status (the only coloured pill in the row), the assigned agent (initials in the agent's colour, then the name), tags, the last response and when it was created. The **CSAT** and **Tags** columns drop away on windows narrower than about 1,500 pixels so the table fits a laptop screen. A **SLA ok**, **SLA paused** or **SLA breached** tag sits under the priority of an unresolved ticket that has a service-level target; it turns amber when under two hours remain. A bold row has never been updated. A shaded row means the last entry came from the person, so the ticket is waiting for you. A **Merged** label marks a ticket that was merged into another.

#### Tickets the lists leave out

Two settings that an administrator makes on a ticket status (Administration → **Ticket Statuses**, see [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md)) change what the open lists show:

- **Counts as closed.** A ticket in such a status (for example **Unresolved**, when it is meant as "finished without a fix") is treated as closed: it leaves the open lists and every open count, and appears under **Closed**. Nothing is emailed to the person, no "closed" entry is written and no rating is asked for. The status list there has an **Open**/**Closed** column that shows which statuses count as closed.
- **Parked.** A ticket in a parked status (the usual example is **On Hold**) stays unresolved, but it is left out of the dashboards, the default list and board, the stat tiles, the **Open** counter and the service-level warning and breach alerts. When any status is parked, a **Show parked (n)** button appears in the filter bar; click it to bring parked tickets back into the list, and again to hide them. Parked tickets are also shown when you type a search, pick that status in the status button, or use the **All** view, and on a department's own **Support → Tickets** list. Parking does not pause the service-level clock and does not change time or billing. On an installation that was upgraded, **On Hold** is ticked as parked once; on a new installation no status is parked until an administrator ticks it, so on an installation without that step **On Hold** tickets stay in the list.

## Common tasks

### Find tickets

1. Click a stat tile, or the **Open** and **Closed** counters beside the title.
2. Use the filter bar. Search matches the ticket number, department, subject, status, priority, agent, person, asset, vendor and vendor ticket number. It does not search the text of replies.
3. Open **Board**, **Category**, the status button, **Priority** or **Assigned to**. Each is a list of tick boxes: tick as many as you like, and the list applies when you close it. Inside a group the choices are "or" (High or Medium); between groups they are "and" (High priority and assigned to Marcus). A filter button that is in use shows a count and a darker outline.
4. Read the **Filtered by** line under the bar: it lists what is narrowing the list. Click the cross on a chip to remove that one filter, or **Clear all** to remove them all. Filters that only come from your default view are not listed there (they are already shown on the buttons), and removing a chip does not let the default view quietly come back.
5. Click a column heading to sort. Sorting applies inside each category group.
6. Click **Reset filters** to start again. When you have a default view this button is shortened to **Reset** and takes you back to that view.
7. Click **Hide filters** (top right of the list) when you only want the table; the stat tiles and the filter bar fold away until you click **Show filters**.

When nothing matches, the empty list says why: it names the filters that are applied (including those from a default view) and offers **Show all open tickets** and **Include closed**.

![The Assigned to menu open with Me, Unassigned and every agent as tick boxes](images/service-desk/03-filter-assigned-menu.png)

*Figure 3 — **Assigned to** offers **Me**, **Unassigned** and each active agent. **Select all** and **Clear** sit above the list.*

The status button names what you are showing (**Open**, **Closed** or **Open + Closed**). Its menu has two parts.

![The status menu: Show all open, all closed or both, and a list of specific statuses](images/service-desk/04-filter-status-menu.png)

*Figure 4 — Under **Show**, choose **All open**, **All closed** or **All (open + closed)**. Under **Or specific statuses**, tick one or more (for example **On Hold** and **Waiting on Vendor**). Picking a specific status switches the **Show** choice off.*

#### Filter by date

The date picker next to the search box limits the list to a period. The **Date field** box, which sits under **More filters**, says which date of the ticket the period applies to.

![The date range list open, with Date field showing Created](images/service-desk/05-date-range-picker.png)

*Figure 5 — (1) The date range: quick ranges such as **Today** and **Last 7 days**, weeks, months, quarters, years, upcoming ranges, **All time** and **Custom range**. (2) **Date field**, under **More filters**.*

**Date field** offers **Created** (the default), **Updated**, **Resolved**, **Closed**, **Due date** and **SLA resolution due**. An open ticket has no resolved or closed date, so when you filter by **Resolved** or **Closed** also set the status button to **All closed** or **All (open + closed)**.

> **Note**
> A custom range with only one end filled in shows "From <date>" or "Up to <date>". A range that shows `1970-01-01` or `2099-12-31` means no limit at that end.

#### More filters

Click **More filters** for the filters you need only now and then: **Tags Filter**, **Date field** (see above), **Where** (**On-site** or **Remote**), **Due** (**Overdue**, **Due today**) and **Project**. The button shows a number when some of these are in use.

![The More filters row showing Tags Filter, the date field, Where, Due and Project](images/service-desk/06-more-filters.png)

*Figure 6 — **More filters**.*

The list shows the number of rows set in your **Records per page** preference (see [Your account](02-your-account.md)). A category can repeat on the next page because grouping happens before paging.

### Change a ticket from the list

With **Modify**, the category, priority, status and agent in each row can be clicked. Pick a value from the menu and the change is saved at once, with no page reload. Every menu shows a coloured dot beside each choice: the status colour, the priority colour (red, amber, blue), the category colour from Administration → **Ticket Categories**, and the agent's own colour. The row's own dot or pill changes colour straight away.

![The status pill of a ticket open in the list, offering New, Open, On Hold, Resolved, Closed, Unresolved and Waiting on Vendor, each with a colour dot](images/service-desk/07-ticket-list-status-menu.png)

*Figure 7 — The status menu lists every active status. An administrator can rename, reorder, add or switch off statuses (see [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md)).*

![The category cell of a ticket open in the list: Set Category with Uncategorized and the sub-categories grouped under their boards, each with its colour dot](images/service-desk/59-ticket-list-category-menu.png)

*Figure 8 — **Set Category** groups the sub-categories under their board and shows each category's colour.*

Assigning a **New** ticket makes it **Open**. Choosing **Resolved**, **Closed** or a status that **Counts as closed** closes the ticket at once, with no confirmation: use the ticket's own status pill (which asks you to click twice) when you want that safety. Changes made from the list send no email. Closed tickets show plain, non-clickable pills.

### Act on several tickets at once

1. Tick the boxes at the start of the rows. The box in the header ticks the current page only.
2. Open **Bulk Action (n)**, which appears once something is ticked.
3. Choose **Assign Agent**, **Set Category**, **Set Priority**, **Update/Reply**, **Set Project**, **Merge** or **Resolve**. **Delete** shows only at **Full**.

![Two tickets ticked with the Bulk Action menu open](images/service-desk/08-ticket-list-bulk-actions.png)

*Figure 9 — The **Bulk Action** menu.*

- **Update/Reply** posts one reply or note to every ticket you ticked. You choose the status, type the text, set the time worked (it defaults to one minute) and can tick **Mark as internal**.
- **Resolve** closes every ticket you ticked with one closing remark, time worked and an **Mark as Internal** option.
- **Merge** closes the ticked tickets into one you name. It asks for the **Ticket number to merge this ticket into** and a **Reason for merge**.
- **Delete** cannot be undone.

### Export the list

Click the arrow beside **New Ticket** and choose **Export**, then **Download CSV**. The file holds what you can see under the current filters and opens in any spreadsheet. The arrow shows only when the list has tickets.

### See tickets as a board

The board shows one column per active status, except **Closed**, so you can drag a card from **New** to **Open** or **On Hold** to change its status. Dropping a card on **Resolved**, or on a status that **Counts as closed**, closes the ticket. Columns of parked statuses are left out of the default board; **Show parked** brings them back. A card shows priority, category, department and person, asset, subject and agent. The board obeys the same filters as the list.

There is no button for the board. Two things open it:

- Add `view=kanban` to the address of the Tickets page.
- An administrator sets **Tickets Default View** to **Kanban** under Administration → Ticketing → **Views & Kanban**. The choices there are **List**, **Compact** and **Kanban**; in this release **Compact** opens the same list as **List**. **Kanban Settings** on the same page decide whether cards can be ordered within a column (otherwise they sort by priority and number) and whether columns can be moved.

![The ticket board with columns New, Open, On Hold and Resolved](images/service-desk/09-ticket-kanban.png)

*Figure 10 — The board, scrolled to its first columns. **Closed** has no column.*

### Create a ticket

1. Click **New Ticket**. The form is titled **New Ticket**.
2. On **Details**, choose the **Department** first (required). Then, optionally, the **Contact**: type at least two letters of a name. Everything else on the form (the contact search, the asset list and the similar-ticket check) depends on the department.
3. Optionally choose a **Template**. It fills the subject and details and copies the template's tasks.
4. Enter the **Subject** (required), the **Details**, the **Priority** (required) and a **Category**. The category starts as the **Default Category** under Administration → Ticketing; when none is chosen there it starts as the ticket category named **Remote**, if the installation has one (the demo has none, so its pictures show **Not Categorized**). Change it if the work is on site. Leave **Assign to** as **Unassigned** to let the team pick it up.
5. On **Asset & vendor**, optionally choose an **Asset**, **Location**, **Vendor** and **Vendor Ticket Number**. The three lists are searchable: click the box and type part of a name. An asset reads "name (type, make model) - user", and only the chosen department's assets are offered. Long names end in an ellipsis rather than being cut off.
6. Click **Create**. The ticket opens.

![The Details tab of the New Ticket form with a "Already open, is this the same issue?" hint under the subject](images/service-desk/10-new-ticket-details.png)

*Figure 11 — **Details**. (1) **Department**. (2) The similar-ticket hint. (3) **Subject**.*

While you type the subject (six or more characters), the form looks through open tickets for matching words and lists up to four under **Already open, is this the same issue?**. Click one to open it in a new tab. With a department chosen the search is limited to that department. It is a hint only; nothing stops you creating the ticket.

![The Asset and vendor tab with Asset, Location, Vendor and Vendor Ticket Number](images/service-desk/11-new-ticket-asset-vendor.png)

*Figure 12 — **Asset & vendor**.*

The pickers on this form (and on most forms in the app) are searchable lists with a small clear button: type to narrow the list, click a choice, and use the cross to empty the box again. There is no empty "Select ..." row to pick.

The number comes from the **Ticket Prefix** and **Next Number** under Administration → Ticketing. A ticket created here starts as **New**, even when you pick an agent, unless an administrator set a **Default Status**. If you pick someone else as the agent, they get a bell notification. The person and any watchers are emailed only when a mail server is set up. Opening the form from a person's or an asset's page gives an older layout titled **New Ticket (v1)**.

### Start a workflow from the list

**New from workflow…** starts an Employee Workflow (an onboarding, an offboarding or another template) for a person without first opening that person's page.

1. Click the arrow beside **New Ticket** and choose **New from workflow…**.
2. Choose the **Person**. Inside a department's own ticket list only that department's people are offered.
3. Choose the **Workflow**. Its description appears under the box; a template with its own questions then shows a **Form** to fill in.
4. Click **Start workflow**.

The workflow then starts exactly as it does from the person's page: every "Create a ticket" step opens a ticket in the person's department, and the other tasks appear on the workflow's page (see [People import, lifecycle workflows and the org chart](23-people-import-lifecycle-workflows-and-org-chart.md#the-workflows-page)). The choice needs **Modify** on **Clients** and respects which departments you may access. Onboarding and offboarding templates are listed only while **Use workflows for onboarding and offboarding** is switched on under Administration → **Employee Workflow Templates**; it is off by default, and the dialog then says so when there is nothing to start.

![The New Ticket arrow open, offering New from workflow and Export](images/service-desk/60-new-ticket-menu.png)

*Figure 13 — The arrow beside **New Ticket**.*

![The New from workflow pop-up with a person and an onboarding template chosen](images/service-desk/61-new-from-workflow.png)

*Figure 14 — **New from workflow**. Nothing starts until you click **Start workflow**.*

### Keep a filtered list as a view

1. Set the filters you want.
2. Click the **+** at the top of **Ticket Views**.
3. Enter a **Name**, optionally pick an **Icon**, check the filters listed under **Filters this view uses** (you can change them here), and click **Save View**.

![The Save Current View pop-up](images/service-desk/12-save-view-modal.png)

*Figure 15 — **Save Current View**. Below the filters are **Make this my default view** and, at Full only, **Share with all agents** and **Default for everyone who has no personal default**.*

A view stores the filters, including a date range and **Date field**. A relative range such as **Last 7 days** keeps moving with the calendar. Your own views are private to you. Views shared with all agents are listed first.

Use the three-dot menu that appears when you point at a view you may change: **Edit** (rename, new icon, new filters), **Move Up**, **Move Down** and **Delete**. At Full, shared views have the same menu, plus **Make default for everyone**.

### Set a default view

A default view is what **Tickets** opens on when you arrive without a filter of your own.

1. Click the star beside a view. A filled star marks your default. Click it again to clear it.
2. Or tick **Make this my default view** when you save or edit a view.

![Tickets opened on the user's default view, with the star, the banner and the plus button marked](images/service-desk/17-default-view-banner.png)

*Figure 16 — (1) The one-line banner says which default view is applied and offers **Show all open tickets**. (2) The star on the default view. (3) **+** saves another view.*

At Full, an administrator can also give everyone without a default of their own one: share the view with all agents, then choose **Make default for everyone** from its menu. It then carries a **Default for all** tag. Your own default beats the shared one. A filter in the address (for example from a stat tile) always beats both, and when you leave the default view a hint reads **Your default view is …** with **Reset to my default**. The **Reset** button in the filter bar does the same. Deleting a view removes it as anyone's default.

### Work in one department

Open a department, then **Support → Tickets**. The list, the counters and **New Ticket** are limited to that department, and the **Department** box is filled in for you. The Ticket Views panel is not shown there.

![The Tickets list inside the Finance and Accounting department workspace](images/service-desk/13-department-ticket-list.png)

*Figure 17 — The same list inside a department workspace.*

## Requests: email from unknown senders

Email from someone who is not a known contact or on a registered domain lands in **Requests** instead of becoming a ticket, so a stranger cannot open tickets unseen. The page needs **Read**; converting or dismissing needs **Modify**.

![The Requests list with a message preview, View, Convert to Ticket and Dismiss](images/service-desk/14-requests-list.png)

*Figure 18 — **Requests**. (1) The subject and the start of the message. (2) **View**. (3) **Convert to Ticket**. **Dismiss** is the red button at the end of the row. A paperclip badge counts attachments.*

1. Read the preview. Click **View** to read the whole message and see the attachments.
2. Click **Convert to Ticket**, choose the **Department** and click **Create Ticket**. **None (Guest / unassigned)** makes an unassigned ticket with the sender as a watcher. With a department, the sender is added there as a person if they are not already.
3. Or click **Dismiss** and confirm. This deletes the stored message and attachments and cannot be undone.

![The View Request pop-up](images/service-desk/15-request-view.png)

*Figure 19 — A request.*

![The Convert to Ticket pop-up](images/service-desk/16-request-convert.png)

*Figure 20 — Choosing the department.*

The new ticket's source is **Email**. The page fills only when a mailbox has **Queue unknown senders as Requests** switched on and email-to-ticket is running (see [Mail intake and email templates](91-mail-intake-and-email-templates.md)). **Example data, not a live connection:** the demo has no mail server, so the requests in these pictures were seeded and the intake itself was not run (**UNVERIFIED LIVE**).

## Reference

### Filters at a glance

| Filter | Choices | Notes |
|---|---|---|
| **Board** | Top-level categories | A board also matches its sub-categories. |
| **Category** | Every ticket category | |
| Status button | **All open**, **All closed**, **All (open + closed)**, or specific statuses | Default is **All open**. |
| **Priority** | **High**, **Medium**, **Low** | |
| **Assigned to** | **Me**, **Unassigned**, each active agent | |
| Search | Text | Number, department, subject, status, priority, agent, person, asset, vendor, vendor ticket number. |
| Date range and **Date field** | Quick ranges, **Custom range**; **Created**, **Updated**, **Resolved**, **Closed**, **Due date**, **SLA resolution due** | **Date field** is under **More filters**. |
| **Show parked** | A button, not a list | Only when an administrator has parked a status. Brings parked tickets back into the list. |
| **Tags Filter** | Ticket tags | Under **More filters**. |
| **Where** | **On-site**, **Remote** | Under **More filters**. |
| **Due** | **Overdue**, **Due today** | Under **More filters**. |
| **Project** | Any project | Under **More filters**. |

### What each role can do

| Action | Read | Modify | Full |
|---|---|---|---|
| See the list, the board and **Requests** | Yes | Yes | Yes |
| Create tickets, use list pills, bulk actions, **Export** | | Yes | Yes |
| Start a workflow with **New from workflow…** | | Needs **Modify** on **Clients** | Needs **Modify** on **Clients** |
| Convert or dismiss a **Request** | | Yes | Yes |
| Save, rename and delete your own views; set your own default | | Yes | Yes |
| Share a view, set the default for everyone, edit shared views | | | Yes |
| Delete tickets | | | Yes |

## Tips and good practice

- Keep three or four views for your daily routine, such as high-priority open tickets, tickets waiting on someone else and your own queue, and make the one you open first your default.
- Use the **Due** filter and **Date field = SLA resolution due** to see what is about to breach.
- Merge rather than delete duplicates, so the history is kept.
- Use **Hide filters** and **Hide views** when you work through a long list; the table then has the whole window.
- Clear **Requests** daily; unknown senders are waiting.
- Assign as soon as you take a ticket, so it moves from **New** to **Open** and leaves **Unassigned**.

## Related guides

- [Working a Ticket](11-working-a-ticket.md)
- [Recurring Tickets, the Request Catalog and Approvals](12-recurring-requests-catalog-and-approvals.md)
- [Problems, Changes and CSAT](13-problems-changes-and-csat.md)
- [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md)
- [Mail intake and email templates](91-mail-intake-and-email-templates.md)
