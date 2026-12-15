# Dashboard and widgets

The Dashboard is the page many people land on when they sign in. It is a single page of small cards called **widgets**: a count of tickets opened today, a list of your open tickets, a chart of tickets opened against resolved, and so on. Each person arranges their own: you choose which widgets to show, how wide each one is, what order they come in and, for some, whether the numbers appear as a list, a bar chart or a pie chart. Nobody else sees your arrangement and changing it never changes anyone else's page.

New in 26.10: the old fixed Dashboard and the separate "My dashboard" page have been merged into this one customisable page. Every number the old Dashboard showed is now a widget you can add, and there are 38 widgets in total. The finance widgets disappeared together with billing.

| | |
|---|---|
| **Where to find it** | Sidebar → **Dashboard** (the first item). The page heading reads **My dashboard**. The older address `dashboard.php` still works and leads here. |
| **Who can use it** | Any agent whose role holds at least one of **Departments**, **Tickets, assets & docs** or **Assets**. Each widget also checks its own permission, listed in [the widget reference](#the-38-widgets). Logins that only hold module permissions (for example Training or Reports) have no Dashboard; they go to their own home page instead. Administrators see every widget. |
| **Turn it on** | Nothing to turn on. An administrator can make it everyone's start page (Administration → Settings → **Defaults** → **Start Page** → **Dashboard (each user arranges their own widgets)**). Two settings change what a few widgets show; see [Settings that affect widgets](#settings-that-affect-widgets). |

## What it's for

- **Start of day.** See what is open, what is yours, what is about to breach its SLA and what needs attention, on one screen.
- **A page that fits your job.** A service desk lead wants queue and SLA widgets; a manager wants satisfaction and yearly totals; an administrator may add RMM and training widgets.
- **A doorway into the lists.** Ticket numbers in the table widgets open the ticket itself.

Longer-range questions ("how did we do last quarter?") belong in [Reports](61-reports-saved-views-exports-and-schedules.md). The Dashboard shows the state of things now.

## A quick tour

![The top of an administrator's Dashboard with three number widgets, a bar chart, a pie chart and two table widgets](images/reports/01-dashboard-top.png)

*Figure 1 — The top of Alex Morgan's Dashboard. Alex has chosen 12 widgets.*

1. **Dashboard** in the sidebar.
2. **Customise**, which turns on edit mode (see [Customise your dashboard](#customise-your-dashboard)).
3. A number widget: one big figure and a caption.
4. A chart widget. This one is **Open tickets by status** drawn as bars.
5. A table widget. The ticket number in the first column opens the ticket.

![A tall picture of the whole Dashboard showing widgets of different sizes packed together](images/reports/02-dashboard-full.png)

*Figure 2 — The whole page. On a wide screen the widgets pack into a 12-column grid, so a short card never leaves a gap beside it.*

Widgets come in three widths. **Small** takes a third of the row, **Medium** half and **Wide** the full row. On a narrower window Small and Medium both become half width, and on a phone every widget fills the row.

Every widget is limited to the departments you are allowed to see. If an administrator restricted your account to some departments, the counts and lists on your Dashboard cover only those departments, and the same holds in every report.

### Chart types

Eleven widgets can be shown as something other than their default. A list of categories (**Open tickets by status**, for example) can be a **List** of bars, a **Bar** chart or a **Pie**. The two widgets that plot a number over time (**Tickets created vs closed (30 days)** and **Tickets opened vs resolved (this year)**) can be **Bar** or **Line**.

![Two widgets side by side: open tickets by status as a bar chart and open tickets by priority as a pie chart](images/reports/03-dashboard-chart-types.png)

*Figure 3 — The same kind of widget as a bar chart and as a pie chart.*

## Common tasks

### Add a widget

1. Click **Customise** (top right). The page reloads in edit mode with an **Add a widget** card at the top.
2. Click the **N available** button (the number is how many widgets you do not have yet). The card opens a list of widgets grouped by category: **Tickets**, **Assets**, **Departments**, **RMM**, **Training**, **Projects** and **General**.
3. Click the widget you want. It is added at the bottom of the page. Scroll down to find it, or drag it up.
4. Click **Done** when you have finished.

![Customise mode with the Add a widget panel open and widgets grouped by category](images/reports/06-add-a-widget.png)

*Figure 4 — The Add a widget panel. Number 1 opens and closes it, 2 is a category with the count of widgets still available in it, and 3 is a widget you can add.*

Only widgets your role may read are offered. If a category is missing, you either have all of it already or your role does not cover it. A widget you already have is not listed again.

### Customise your dashboard

![Customise mode: Reset to default, Done, Add a widget, and the controls on each widget](images/reports/04-customise-mode.png)

*Figure 5 — Customise mode. Reset to default (1) and Done (2) are at the top right. The Add a widget card (3) has its own N available toggle (4). Every widget gets a drag handle (5) and a row of buttons (6).*

Each widget in edit mode has a header with these controls.

![The header of a widget in edit mode with a drag handle, size buttons, chart type buttons, hide and remove](images/reports/05-card-controls.png)

*Figure 6 — The controls on one widget. 1 is the drag handle, 2 the three size buttons (Small, Medium, Wide), 3 the chart type buttons (List, Bar, Pie), 4 hides the widget and 5 removes it.*

- **Move.** Drag the handle (the six dots) to a new place. The order is saved the moment you drop it, and a short "Order saved." message appears under the grid. If it says "Could not save the order" or "Network error", reload the page and try again.
- **Resize.** Click **Small**, **Medium** or **Wide**. The button for the current size is shaded. Number widgets are small by default; lists, tables and charts are medium or wide.
- **Change the chart type.** The chart buttons appear only on widgets that offer a choice. The current one is shaded.
- **Hide.** The eye button keeps the widget in your layout but removes it from the page when you leave edit mode. Hidden widgets still count toward the 30-widget limit. Use **Show** (the same button) to bring it back.
- **Remove.** The red cross takes the widget out of your layout. You can add it again later.

![A hidden widget in edit mode, greyed out with the text Hidden. Choose Show to bring it back.](images/reports/07-hidden-widget.png)

*Figure 7 — A hidden widget. Click the button numbered 1 to show it again.*

Every button saves straight away. There is no separate Save button; **Done** only leaves edit mode.

### Reset to the default layout

1. Click **Customise**, then **Reset to default**.
2. Read the confirmation (*Your widgets, their order, sizes and chart types go back to the default layout. This only changes your own dashboard.*) and click **Reset to default** again.

The default layout is every widget your role may read, in the order of the [widget reference](#the-38-widgets), up to 30. For an administrator that means the first 30 of the 38, so eight widgets (the "this year" resolved and created counts, **Open tickets by category**, **Open tickets by technician**, **Resolved by technician (this year)**, **Average resolution time (this year)**, **Recently resolved tickets** and **My recent automation activity**) start out in the Add a widget list instead. Someone who has never customised their page also gets this default.

### Choose the year for the "this year" widgets

Eight widgets are "for a year": **Departments added this year**, **New contacts this year**, **New assets this year**, **Tickets opened vs resolved (this year)**, **Tickets created this year**, **Tickets resolved this year**, **Average resolution time (this year)** and **Resolved by technician (this year)**. When at least one of them is on your page, a **Year** list appears above the widgets with the current year and the five before it.

![A technician's Dashboard with the Year list, Customise and a yearly chart](images/reports/08-year-picker.png)

*Figure 8 — The Year list (1), Customise (2) and a widget that follows the year (3). This is the default Dashboard of Priya Nair, a technician.*

Your choice applies only to this visit; it is not saved, and next time the page shows the current year again.

### What happens at 30 widgets

One Dashboard holds at most 30 widgets. A technician's default is exactly 30, so it is a good place to see the limit.

![The Add a widget panel at the limit with a warning that the dashboard already has 30 widgets](images/reports/09-widget-limit.png)

*Figure 9 — At the limit. The warning (1) says to remove one to add another, the toggle (2) shows how many are left to add, and the widget buttons (3) are greyed out.*

Hidden widgets count toward the limit, so hiding one does not free a place. Click the red cross on a widget you do not need and the buttons in the panel work again.

### Make the Dashboard your start page (administrators)

1. Open Administration → Settings → **Defaults**.
2. Set **Start Page** to **Dashboard (each user arranges their own widgets)** and save.

The start page applies to everyone. The company name at the top of the sidebar always leads there.

### Settings that affect widgets

Two switches and one tickbox change what a widget shows. An administrator sets them in Administration → Settings → **Ticketing**.

![The Reporting and Customer Satisfaction sections of the Ticketing settings](images/reports/15-ticketing-reporting-settings.png)

*Figure 10 — Settings that change widgets.*

1. **Show Avg Resolution Time on the dashboard.** When off, **Average resolution time (this year)** shows a dash and the caption "Average resolution time is turned off."
2. **Exclude project-linked tickets from Avg Resolution Time.** When on, tickets that belong to a project are left out of **Average resolution time (30 days)**, because long project work would skew the figure. An ordinary Remote or Onsite ticket always counts.
3. **Enable CSAT ratings.** When off, **Customer satisfaction (30 days)** shows a dash and "Customer satisfaction surveys are turned off."

## Reference

### The 38 widgets

The **Needs** column names the role permission (see [Users, roles and department logins](80-users-roles-and-department-logins.md)) a person must hold at Read or higher. A widget with two names needs either one. **T** means Tickets, assets & docs, **A** means Assets, **D** means Departments. Sizes are the starting size when you add the widget. "Chart" lists the extra display types in the edit-mode buttons.

#### Tickets (19)

Ticket widgets count a ticket as open only when it is unresolved, not archived and not in a **Parked** status. Parked is a tick box on **Administration → Ticket Statuses** (**On Hold** is ticked by the 26.10.84 to 26.10.91 update); tickets in a parked status are hidden from these widgets and from the stat cards, but stay in search and in single-ticket views. See [Ticketing setup](92-ticketing-setup-templates-and-categories.md).

| Widget | What it shows | Size | Chart | Needs |
|---|---|---|---|---|
| **Open tickets by status** | Open tickets (not resolved, closed or archived) counted per status. | Medium | List, Bar, Pie | T |
| **Open tickets by priority** | Open tickets per priority: High, Medium, Low, None. | Medium | List, Bar, Pie | T |
| **SLA breached or due in 4 hours** | Up to 10 open tickets whose resolution target has passed or falls in the next four hours, soonest first: ticket, subject, due time. Tickets with a paused SLA clock or exempt from SLA are left out. | Medium | | T |
| **My open tickets** | Up to 10 open tickets assigned to you, most recently updated first: ticket, subject, priority. | Medium | | T |
| **Tickets created vs closed (30 days)** | Two series by day over the last 30 days: created and closed. | Wide | Bar, Line | T |
| **Average resolution time (30 days)** | Average hours from the start of work to resolution for tickets resolved in the last 30 days, with the number of tickets. | Small | | T |
| **Customer satisfaction (30 days)** | Average rating out of 5 for ratings received in the last 30 days, with the count. | Small | | T |
| **Tickets opened today** | Tickets created today, whatever their status. | Small | | T |
| **Tickets resolved this week** | Tickets closed in the last 7 days. | Small | | T |
| **Waiting on employee** | Open tickets whose status is named *Waiting on Employee* or *Waiting on Customer*, or whose status pauses the SLA clock. | Small | | T |
| **Tickets opened vs resolved (this year)** | Twelve months, Jan to Dec, opened against closed. Follows the **Year** list. | Wide | Bar, Line | T |
| **Open tickets by category** | The eight categories with the most open tickets; tickets without one count as Uncategorized. | Medium | List, Bar, Pie | T |
| **Open tickets by technician** | The eight technicians holding the most open tickets. Unassigned tickets are not counted. | Medium | List, Bar, Pie | T |
| **Tickets created this year** | Count of tickets created in the chosen year. | Small | | T |
| **Tickets resolved this year** | Count of tickets closed in the chosen year. | Small | | T |
| **Average resolution time (this year)** | Average resolution hours for the chosen year. Needs the Ticketing switch described above. | Small | | T |
| **Resolved by technician (this year)** | The eight technicians who closed the most tickets in the chosen year. | Medium | | T |
| **Recently resolved tickets** | The 10 most recently closed tickets: number, subject, department, priority badge. | Wide | | T |
| **My recent automation activity** | Up to 10 recent runs of ticket automation rules on tickets assigned to you: rule, trigger (**Scheduled check**, **New RMM alert**, **Asset offline**, **Asset online**), ticket and result. | Wide | | T |

#### Assets (4)

| Widget | What it shows | Size | Chart | Needs |
|---|---|---|---|---|
| **Assets by type** | Up to 12 asset types with the most assets (archived assets are left out). | Medium | List, Bar, Pie | A or T |
| **Expiring warranties, licenses and domains (60 days)** | Up to 15 rows, soonest first: type (**Warranty**, **License**, **Domain**), name, expiry date. Warranties need Assets or Tickets, licences and domains need Departments. | Wide | | A, T or D |
| **Assets by status** | Assets per status (Deployed, Ready to Deploy, Out for Repair, Spare and so on). | Medium | List, Bar, Pie | A or T |
| **New assets this year** | Assets created in the chosen year. | Small | | A or T |

#### Departments (5)

| Widget | What it shows | Size | Chart | Needs |
|---|---|---|---|---|
| **Active departments** | Departments that are not archived. | Small | | D |
| **Departments added this year** | Departments created in the chosen year. | Small | | D |
| **New contacts this year** | Contacts created in the chosen year. | Small | | D |
| **Onboarding / offboarding in progress** | Up to 15 running employee workflows: person, type badge (**Onboarding** green, **Offboarding** red), department, start time. A row opens the workflow run. | Wide | | D |
| **Workflow tasks due** | Up to 10 open workflow tasks due in the next 7 days: task, person, due time. | Medium | | D |

#### RMM (3)

| Widget | What it shows | Size | Chart | Needs |
|---|---|---|---|---|
| **RMM devices offline** | Linked endpoint-agent devices that have not checked in for 15 minutes or more. Retired and revoked devices are left out. | Small | | RMM |
| **Open RMM alerts** | Alerts that are not resolved, grouped by severity (Critical, Warning, Info and so on). | Medium | List, Bar, Pie | RMM or RMM alerts |
| **Patches pending** | Two bars: **Pending approval** and **Approved, not yet installed**. | Medium | List, Bar, Pie | RMM |

#### Training (3)

| Widget | What it shows | Size | Chart | Needs |
|---|---|---|---|---|
| **Training expiring (60 days)** | Up to 15 completions expiring in the next 60 days (or already expired), soonest first: person, course, expiry date. Voided records are left out. | Wide | | Training |
| **Overdue required training** | Required assignments that are open and past their due date. | Small | | Training |
| **Achievements this month** | Badges awarded since the first of the month, counted per badge name. | Medium | List, Bar, Pie | Training |

#### Projects (3)

| Widget | What it shows | Size | Chart | Needs |
|---|---|---|---|---|
| **Open projects** | Projects that are neither completed nor archived. | Small | | T |
| **Project tasks due (7 days)** | Up to 10 open project tasks (tickets that belong to a project) due in the next 7 days. | Medium | | T |
| **Overdue project tasks** | Up to 10 open project tasks past their due date, with the date they were due. | Medium | | T |

#### General (1)

| Widget | What it shows | Size | Chart | Needs |
|---|---|---|---|---|
| **Needs attention** | Three counts with a bar each: **Unassigned tickets**, **Domains expiring (30d)** and **Certificates expiring (30d)**. Each bar opens the matching list. Already expired items are not counted. | Wide | | T |

The Departments, RMM and Training widgets also appear only when the matching module is switched on for the installation.

### A tour of the widgets

The next four pictures show the widgets as a technician sees them. Titles match the tables above.

![Number widgets: opened today, resolved this week, waiting, average resolution time, satisfaction, yearly counts, departments, contacts, assets and open projects](images/reports/10-widgets-numbers.png)

*Figure 11 — Number widgets. Each shows one figure and a caption that says what it counts and for which period.*

![List widgets: open tickets by status, priority, category and technician, resolved by technician, assets by type and status, needs attention](images/reports/11-widgets-lists.png)

*Figure 12 — List widgets. The bar length is relative to the biggest value in the list. Long names are cut off with three dots; point at one to see the full text.*

![Table widgets: SLA due, my open tickets, expiring items, onboarding runs, workflow tasks and project tasks](images/reports/13-widgets-tables.png)

*Figure 13 — Table widgets. Where a row refers to a ticket, the first cell opens it. An empty table says so in words, for example "No workflow tasks due in the next 7 days."*

![Two chart widgets: tickets created vs closed in 30 days and tickets opened vs resolved this year](images/reports/14-widgets-charts.png)

*Figure 14 — The two time-series widgets in their default bar form.*

![RMM and training widgets: devices offline, open alerts, patches pending, training expiring, achievements and overdue training](images/reports/12-widgets-rmm-training.png)

*Figure 15 — RMM and Training widgets. Example data, not a live connection: the demo has no real agents, so the offline and patch counts are zero.*

### Edit mode buttons

| Button | Label (hover text) | What it does |
|---|---|---|
| Compress arrows | **Size: Small** | One third of the row. |
| Columns | **Size: Medium** | Half of the row. |
| Expand arrows | **Size: Wide** | The full row. |
| List | **Chart: List** | Horizontal bars with numbers. |
| Bar chart | **Chart: Bar** | A column chart. |
| Pie chart | **Chart: Pie** | A pie chart with a legend. |
| Eye | **Hide** / **Show** | Hides or shows the widget. |
| Cross | **Remove** | Takes it off the dashboard. |

## Tips and good practice

- Start from the default, remove what you never look at, and keep the page short enough to read without scrolling much. Eight to twelve widgets is plenty.
- Put **SLA breached or due in 4 hours** and **My open tickets** at the top if you work the queue. Put **Needs attention** near the top if you also look after domains and certificates.
- Use Wide for tables with a long subject column and Small for single numbers.
- A number that surprises you is easier to check in a report. The widget **Tickets created vs closed (30 days)** and the report [Tickets: Day by Day](62-report-reference.md#tickets-day-by-day) agree, because they read the same tickets.
- Two widgets count by the closed date: **Tickets resolved this week** and the "resolved this year" ones count tickets that were closed, so a ticket that is resolved but not yet closed is not in them. **Average resolution time** counts resolved tickets. If numbers differ between widgets, that is usually why.
- If a widget you expected is not offered, ask an administrator whether your role holds the permission in the **Needs** column.

## Related guides

- [Reports, saved views, exports and schedules](61-reports-saved-views-exports-and-schedules.md): the longer-range view.
- [Report reference](62-report-reference.md): every report and what its numbers mean.
- [Working a ticket](11-working-a-ticket.md): tickets, statuses and SLA.
- [Problems, changes and customer satisfaction](13-problems-changes-and-csat.md): where CSAT ratings come from.
- [Users, roles and department logins](80-users-roles-and-department-logins.md): roles and department restrictions.
- [Ticketing setup](92-ticketing-setup-templates-and-categories.md): the Ticketing settings page.
