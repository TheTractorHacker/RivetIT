# Report reference

This page describes every report in the Reports menu: the question it answers, who may open it, which filters and date range it takes, what each part of the page shows and how its main numbers are worked out. How reports work in general (the toolbar, **Filters**, saved views, CSV, PDF, print and schedules) is in [Reports, saved views, exports and schedules](61-reports-saved-views-exports-and-schedules.md); read that first.

New in 26.10: **SLA Breach and Aging**, **Ticket Backlog** and **Asset Lifecycle and Warranty** are new; **Service Catalog Requests** now exists as a report; most reports start with an "answer first" headline sentence; and every report offers **Filters** (where listed), saved views and PDF. The finance reports (income, expenses, receivables) are gone together with billing.

| | |
|---|---|
| **Where to find it** | Sidebar → **Reports**, then a card on the hub or an entry in the menu. |
| **Who can use it** | **Reporting** switched On, plus the area named in the **Needs** column below. Administrators open everything. |
| **Turn it on** | Nothing to enable. The CSAT report is meaningful only with **Enable CSAT ratings** on; time reports need technicians to log time on tickets. |

## What it's for

Use the table below to choose a report, then read its section for the details. Sixteen reports exist.

| Report | Answers | Needs | Filters | Default period |
|---|---|---|---|---|
| [Service Desk & SLA](#service-desk--sla) | Are we keeping up, and are we inside SLA? | Tickets | 7 | All time |
| [Tickets](#tickets) | How many tickets per month? | Tickets | 7 | This year |
| [Tickets: Day by Day](#tickets-day-by-day) | What came in and went out each day? | Tickets | 7 | Last 30 days |
| [Tickets by Department](#tickets-by-department) | Which departments raise the most work? | Tickets | none | This year and month |
| [Time by Technician](#time-by-technician) | Who logged how many hours? | Tickets | 7 | This year |
| [Technician Performance](#technician-performance) | Utilization, tickets closed, handling time, CSAT per technician | Tickets | 7 | All time |
| [Customer Satisfaction](#customer-satisfaction) | How do people rate us? | Tickets | 7 | All time |
| [Service Catalog Requests](#service-catalog-requests) | How are catalog requests approved? | Tickets | none | All time |
| [RMM Health](#rmm-health) | Which devices raise the most alerts? | Tickets | none | All time |
| [SLA Breach and Aging](#sla-breach-and-aging) | Which tickets missed their targets, and how overdue are the open ones? | Tickets | 7 | This month |
| [Ticket Backlog](#ticket-backlog) | How big and how old is the open queue? | Tickets | 7 | Last 12 weeks |
| [Asset Lifecycle and Warranty](#asset-lifecycle-and-warranty) | Which warranties end soon, which devices are old? | Assets | Department, Location | Next 90 days, age 5 years |
| [Credential rotation](#credential-rotation) | Which credentials have not changed lately? | Credentials | none | 90 days |
| [Credential rotation due](#credential-rotation-due) | Which credentials are overdue or due soon? | Credentials | none | 30 days |
| [Department Time Detail Audit](#department-time-detail-audit) | Every time entry behind a department's hours | Sales | none | This month |
| [Included Support Issues](#included-support-issues) | How much of each department's included support is used? | Sales | none | This month |

"Tickets" is the **Tickets, assets & docs** permission. "7" means the seven ticket filters (Department, Location, Technician, Category, Priority, Status, Asset).

**Training reports** are separate: Training → **Reports** has the completion funnel, score distribution, department results, hardest questions, expiring qualifications and overdue lists. See [Records, sessions, certificates and reports](44-records-sessions-certificates-and-reports.md).

## Common parts

- **Headline.** The sentence above the report, such as *Resolution SLA is 58.1%, below the 90% goal*. Green means good, amber needs a look, red needs action. It is not in CSV or PDF.
- **Open now and aging are snapshots.** Where a report shows the open queue or its age, it shows it as of now, whatever date range you chose.
- **Time worked** comes from time entries on ticket replies. A ticket with no time entries adds nothing to the hour reports.
- **Departments, locations and technicians** are the names used in the app. A department restriction on your account removes other departments' tickets from every figure.
- **Every report has Export CSV, Download PDF and Print** in the toolbar, with the filters and range on screen.

## A quick tour

The sections below follow the order of the report menu. Each picture is taken on the demo company, Summit Ridge Manufacturing; the numbers are invented.

### Service Desk & SLA

**Needs** Tickets. **Takes** date range and the seven filters. **Headline** states resolution SLA against a 90% goal and how many tickets are open and older than 7 days.

![Service Desk and SLA report: headline, tiles, volume trend and aging charts](images/reports/40-service-desk.png)

*Figure 1 — Service Desk & SLA for the last 90 days.*

1. The headline: resolution SLA, first-response SLA and the open queue.
2. The date range. The **Showing** line under it states the exact dates.
3. Six tiles: **Opened**, **Resolved**, **Open Now**, **Response SLA**, **Resolution SLA** and **CSAT** (with how many were rated and the share of satisfied ratings; only when CSAT is on).
4. **Ticket Volume Trend**: opened, resolved and the cumulative net backlog by month.
5. **Open Ticket Aging**: open tickets by age (0-1d, 1-3d, 3-7d, 7-30d, 30d+).

Below the charts: an **SLA** table (met, with an SLA target, compliance for first response and resolution), **Avg Response & Resolution by Priority**, and **Technician Workload** (open now, resolved in the range, average resolution).

SLA compliance counts only tickets that carry an SLA target. Tickets in categories marked SLA-exempt are left out.

### Tickets

**Needs** Tickets. **Takes** a year and the seven filters.

![Tickets report: headline, monthly line chart and month table](images/reports/41-tickets.png)

*Figure 2 — Tickets per month for 2026.*

1. The headline names the busiest month and the change against the month before.
2. **Year**: lists every year that has tickets.
3. The table: tickets created in each month and the total. Months after the current one show a dash, not zero.

### Tickets: Day by Day

**Needs** Tickets. **Takes** date range and the seven filters. The menu calls it **Tickets by day**.

![Day by Day report: headline, created versus closed chart, daily table](images/reports/42-day-by-day.png)

*Figure 3 — Created against closed for the last 30 days.*

1. The headline: whether the backlog grew or shrank over the range, the busiest day and the daily averages.
2. The chart, one point per day.
3. The table: **Date**, **Created**, **Closed** and **Net** (created minus closed). Days with no activity are not listed; a note says how many were left out. They still appear in the chart and the CSV.

### Tickets by Department

**Needs** Tickets. **Takes** a year and a month; no **Filters**. Ticket counts and times are per department.

![Tickets by Department report with year and month lists and two tables](images/reports/43-tickets-by-department.png)

*Figure 4 — The yearly and the monthly table.*

1. The headline: the department that raised the most tickets, its share and the department slowest to resolve.
2. **Year**.
3. **Month**.

Each table has **Raised**, **Priority: Low / Med / High**, **Resolved**, **Total time worked (H:M:S)**, **Avg time to respond** and **Avg time to resolve**. The first table is the whole year; the second is the chosen month.

### Time by Technician

**Needs** Tickets. **Takes** a year and the seven filters.

![Time by Technician report with a table of hours and share per technician](images/reports/44-time-by-technician.png)

*Figure 5 — Hours logged in 2026.*

1. The headline: who logged the most time and their share of the team's hours.
2. **Year**.
3. The table: **Tickets assigned**, **Tickets touched** (tickets the person added time to), **Total time worked** and **Share of team time**. Agents with no time show *no time logged*.

### Technician Performance

**Needs** Tickets. **Takes** date range and the seven filters.

![Technician Performance report with tiles, hours chart and detail table](images/reports/45-technician-performance.png)

*Figure 6 — Technician Performance for the last 90 days.*

1. The headline: who closed the most tickets and logged the most hours, and the lowest CSAT.
2. Three tiles: **Hours Logged**, **Team Utilization** and **Team CSAT**.
3. **Hours Logged by Technician**: a bar per person.
4. **Per-Technician Detail**: **Hours logged**, **Utilization**, **Tickets closed**, **Avg handle** (time worked per closed ticket) and **CSAT** (average and how many were rated).

Utilization is hours logged divided by capacity. Capacity is fixed at 8 hours a day for every business day in the range (the page states it: *8h/day x 64 business days = 512h capacity per tech*). It does not account for holidays or part-time staff, and the figure is not configurable. Because only logged time counts, utilization is low until technicians log time on tickets.

### Customer Satisfaction

**Needs** Tickets, and **Enable CSAT ratings** on in the Ticketing settings. **Takes** date range and the seven filters.

![Customer Satisfaction report with distribution and trend charts](images/reports/46-customer-satisfaction.png)

*Figure 7 — Ratings for the last 90 days.*

1. The headline: the average rating and the share satisfied, then how many unhappy ratings still need follow-up.
2. **Rating Distribution**: how many ratings of 1 to 5.
3. **Avg Rating Trend** by month.

The tiles are **Avg Rating**, **Response Rate** (rated tickets as a share of tickets closed in the range), **Satisfied** (ratings of 4 or 5) and **Needs Follow-up** (rated at or below the low-rating threshold in the Ticketing settings and not yet closed again). Below the charts: **By Technician** and **By Department** tables (rated, average rating, satisfied %) and the **Feedback** list, most recent first, with three tabs: **Needs attention**, **With comments** and **All**. The list is capped at 1,000 rows; the CSV holds the full range.

### Service Catalog Requests

**Needs** Tickets. **Takes** a date range; no **Filters**. It has its own **Export CSV** (one row per catalog item) and **Print** in the title bar as well as the toolbar.

![Service Catalog Requests report with tiles and a by-item table](images/reports/47-service-catalog.png)

*Figure 8 — Catalog requests for the last 90 days.*

1. Eight tiles: **Requests**, **Approved**, **Rejected**, **Waiting now**, **Rejection rate**, **Avg approval time**, **Longest approval** and **Auto-approved**.
2. **By item**: requests, approved, rejected, waiting, rejection rate, average and longest approval time per catalog item.

Further down: **By category** and **Requests per day**. Approval time runs from submission to the final decision and counts only requests that went through approval and were decided; auto-approved requests are not counted in it. See [Recurring tickets, the request catalog and approvals](12-recurring-requests-catalog-and-approvals.md).

### RMM Health

**Needs** Tickets (the report is not behind the RMM permission). **Takes** a date range; no **Filters**. It reads alerts from RMM and monitoring integrations.

![RMM Health report with alert volume trend, severity and noisiest devices](images/reports/48-rmm-health.png)

*Figure 9 — RMM Health for the last 90 days. Example data, not a live connection.*

1. The headline: the noisiest device, how many alerts were critical or error and what share became tickets.
2. **Alert Volume Trend**.

Tiles: **Alerts**, **Open**, **Resolved**, **MTTA** (mean time to acknowledge), **MTTR** (mean time to resolve) and **-> Ticket** (share of alerts that became a ticket). Then **Alerts by Severity**, **Alerts by Status**, **Noisiest Assets** (top 10 with average MTTR) and **Noisiest Departments** (with how many alerts became tickets).

### SLA Breach and Aging

**Needs** Tickets. **Takes** date range and the seven filters. Default period: this month.

![SLA Breach and Aging report with tiles, summary and overdue aging](images/reports/49-sla-breach-aging.png)

*Figure 10 — SLA misses over the last 90 days.*

1. The date range. The report covers tickets created in the range that carry an SLA target.
2. Four tiles: **SLA Compliance**, **Tickets with an SLA**, **Response breaches** and **Resolution breaches**. Compliance turns red below 90%.
3. **Summary**: targets set, breaches and compliance, with **Tickets with any breach** (a ticket that missed both counts once).

Below: **Open tickets by time overdue** (Under 4 hours, 4 to 24 hours, 1 to 3 days, 3 to 7 days, Over 7 days), **Breaches by priority**, **Breaches by technician**, **Breaches by department** (each with tickets, response and resolution breaches and compliance) and the list **Breached tickets** with the missed target (**Response**, **Resolution** or both), **State** (**Open** or **Closed late**) and how long an open ticket has been overdue. The list shows the first 200. SLA-exempt categories, and open tickets whose clock is paused (waiting on the employee, for example), are not counted as overdue.

### Ticket Backlog

**Needs** Tickets. **Takes** a trend length (4, 8, 12, 26 or 52 weeks; default 12) and the seven filters. The list of open tickets is live; the range controls only the weekly trend.

![Ticket Backlog report with tiles and open tickets by age](images/reports/50-ticket-backlog.png)

*Figure 11 — The open queue and its age.*

1. **Trend length**.
2. Four tiles: **Open Tickets**, **Unassigned**, **Older than 7 days** and **Older than 30 days**.
3. Cards and tables: **Open tickets by age** (Under 1 day, 1 to 3 days, 3 to 7 days, 7 to 30 days, Over 30 days).

Further down: **Backlog by status**, **by priority**, **by technician** and **by department** (open tickets and the age in days of the oldest), **Weekly backlog trend** (week ending, opened, closed, backlog at week end) and **Oldest open tickets** with their age in days. The summary includes **Average age (days)**.

### Asset Lifecycle and Warranty

**Needs** Assets. **Takes** two settings and the Department and Location filters.

![Asset Lifecycle and Warranty report with settings and tiles](images/reports/51-asset-lifecycle.png)

*Figure 12 — Warranty status and device age.*

1. **Warranty expiring within**: 30, 60, 90, 180 or 365 days.
2. **Replacement age**: 3, 4, 5, 6, 7 or 10 years. Devices older than this are replacement candidates.
3. Four tiles: **Assets**, **Warranty expired**, **Expiring within N days** and **Older than N years**.

Tables: **Summary** (including how many assets have no warranty date or no purchase or install date), **By asset type** (assets, average age, expired, older than the replacement age), **By department**, and a list of assets whose warranty has ended or is about to, or that are past replacement age: asset, type, make and model, serial, department, location, purchase date, warranty end, days left and age in years. Age counts from the purchase date, or the install date when there is none. Archived assets are not counted.

### Credential rotation

**Needs** Credentials. **Takes** a number of days (default 90); no **Filters**.

![Credential rotation report with the days box and a table of old credentials](images/reports/52-credential-rotation.png)

*Figure 13 — Credentials whose password has not changed in 90 days.*

1. **Days**: how long a password may go unchanged. Type a new number and the page reloads.
2. The headline: how many credentials are overdue, the oldest and how many departments they span.

The table lists the department, credential name, description and when the password was last changed.

### Credential rotation due

**Needs** Credentials. **Takes** a number of days ahead (default 30). The menu calls it **Credentials due for rotation**.

![Credential rotation due report with the days ahead box](images/reports/53-credential-rotation-due.png)

*Figure 14 — Credentials overdue or due soon.*

1. **Days ahead**.
2. The headline: how many are due or overdue and how many of those are still upcoming. A green headline says nothing is due.

This report uses the **rotation due** date set on each credential, so a credential with none never appears here. The table shows the department, credential, description, the due date (marked *overdue* when past) and when it was last rotated (*never* if not recorded). The credentials themselves are described in [Credentials, printers and network drives](31-credentials-printers-and-network-drives.md).

### Department Time Detail Audit

**Needs** Sales (an older permission group). **Takes** **From**, **To**, **Billing time increment** (0.1, 0.25 or 0.5 hour) and **Billable tickets only**. No **Filters**. The menu calls it **Department time audit**.

![Department Time Detail Audit with the date and increment form](images/reports/54-department-time-audit.png)

*Figure 15 — Every time entry for a month.*

1. The form at the top: dates, increment, **Apply**.

Below, each department lists its tickets, each time entry with its date, note and time worked, a rounded **Billable (hrs)** figure and totals per ticket and per department. Use it to check what is behind a department's hours. Billing and invoices were removed from RivetIT; the report remains as a time audit.

### Included Support Issues

**Needs** Sales. **Takes** a month and a year; no **Filters**.

![Included Support Issues report with included, used and remaining hours](images/reports/55-included-support-issues.png)

*Figure 16 — Included support hours.*

1. The headline: whether every department is within its included hours, or which has used the most.

The table shows, per department, the included, used and remaining remote hours and the percentage used, then the same for onsite hours. Remote tickets are counted at 30 minutes each and onsite at one hour each, as the column headings say. Included hours are set on the department.

## Reference

### Filters by report

| Report | Department | Location | Technician | Category | Priority | Status | Asset |
|---|---|---|---|---|---|---|---|
| Service Desk & SLA | x | x | x | x | x | x | x |
| Tickets | x | x | x | x | x | x | x |
| Tickets: Day by Day | x | x | x | x | x | x | x |
| Time by Technician | x | x | x | x | x | x | x |
| Technician Performance | x | x | x | x | x | x | x |
| Customer Satisfaction | x | x | x | x | x | x | x |
| SLA Breach and Aging | x | x | x | x | x | x | x |
| Ticket Backlog | x | x | x | x | x | x | x |
| Asset Lifecycle and Warranty | x | x | | | | | |
| All others | | | | | | | |

### Which reports can be scheduled how

Every report can be scheduled as a CSV link, tables in the email or a PDF attachment. Only **Service Desk & SLA**, **Technician Performance**, **Tickets** and **Customer Satisfaction** have a headline summary. See [the delivery table](61-reports-saved-views-exports-and-schedules.md#what-the-delivery-choices-send).

### Report menu names

| Menu | Report page title |
|---|---|
| Tickets by day | Tickets: Day by Day |
| Department time audit | Department Time Detail Audit |
| Credentials due for rotation | Credential rotation due |

## Tips and good practice

- Read the headline first, then the table; most questions are answered in the sentence.
- Use **Tickets by Department** with **Customer Satisfaction** to see whether the busiest departments are also the least satisfied.
- Open **SLA Breach and Aging** on Monday and work through the **Breached tickets** list from the oldest.
- Use **Ticket Backlog** with **Weekly backlog trend** to show whether the queue is shrinking.
- Filter before you export. A CSV of one department and one priority is far easier to share than the whole report.
- If a time report looks empty, ask technicians to log time on their replies.

## Related guides

- [Reports, saved views, exports and schedules](61-reports-saved-views-exports-and-schedules.md)
- [Dashboard and widgets](60-dashboard-and-widgets.md)
- [Working a ticket](11-working-a-ticket.md): time entries and SLA.
- [Problems, changes and customer satisfaction](13-problems-changes-and-csat.md): CSAT ratings.
- [Power BI and reporting views](63-power-bi-and-reporting-views.md)
