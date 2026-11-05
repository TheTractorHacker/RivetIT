# Reports, saved views, exports and schedules

Reports answer the questions the [Dashboard](60-dashboard-and-widgets.md) cannot: how many tickets came in last quarter, how fast the team answered, who logged the hours, how satisfied people were, which warranties are about to end. This page explains what every report has in common: the Reports hub, date ranges, the universal **Filters**, saved views, CSV and PDF downloads, printing and scheduled emails. The individual reports are described in the [Report reference](62-report-reference.md).

New in 26.10: universal **Filters** (department, location, technician, category, priority, status, asset); **saved views** that can be shared; **Download PDF**; schedules that can be quarterly, can attach a PDF and can send a different saved view to each **recipient group**; three new reports (**SLA Breach and Aging**, **Ticket Backlog**, **Asset Lifecycle and Warranty**); and an "answer first" headline sentence at the top of most reports.

| | |
|---|---|
| **Where to find it** | Sidebar → **Reports**. The sidebar switches to the report menu (the arrow at its top, **Reports**, goes back). Saved views and schedules are under **Delivery** in the same menu. |
| **Who can use it** | A role needs **Reporting** switched **On** (Roles, in the **Business** group, described as "The Reports menu (every report)"). Each report also needs read access to its own area: **Tickets, assets & docs** for the ticket reports, **Assets** for Asset Lifecycle and Warranty, **Credentials** for the two credential reports, and **Sales** for two older reports (see the reference). Administrators have everything. The built-in Technician role does not have Reporting. Scheduling is narrower; see [Who can schedule](#who-can-schedule). |
| **Turn it on** | Nothing to enable. Scheduled email needs the scheduler (Administration → Settings → **Notifications** → **Enable Cron Job**) and working outgoing mail. The CSAT report needs **Enable CSAT ratings** in Administration → Settings → **Ticketing**. |

## What it's for

- **Monthly and quarterly reviews.** Pick a period, read the headline, export the table.
- **Finding the cause.** Narrow any ticket report to one department, technician, category or priority with **Filters**.
- **Repeating the same question.** Save a combination of filters as a view and open it again in one click, or share it with colleagues.
- **Getting reports to people who do not sign in.** Schedule a report so a summary, a link to a CSV or a PDF arrives by email.

## A quick tour

### The Reports hub

![The Reports hub with the report menu, snapshot tiles and report cards](images/reports/20-reports-hub.png)

*Figure 1 — The Reports hub.*

1. The report menu on the left, grouped **Technical** and **Delivery**. Its labels are a little shorter than the cards (for example **Tickets by day** for **Tickets: Day by Day**).
2. **Snapshot** tiles: **Open Tickets**, **Mean Resolution Time (30 days)**, **SLA Compliance (30 days)** (red when below 90%), **Tickets This Month**, **User Satisfaction (30 days)** (only when CSAT is on), **Unassigned Tickets** and **Opened Today**. Each tile opens the report behind it.
3. A report card: its name and the question it answers. Sixteen reports exist; the hub shows those your role may open.
4. **Scheduled Reports**, in the **Delivery** group.

If you hold Reporting but no read access to Tickets, assets & docs, the hub says *No reporting area unlocked yet*; the credential and asset reports, if your role may open them, are still listed. Department restrictions on your account apply to every report and to the snapshot tiles.

### The toolbar above every report

Every catalogued report starts with the same bar, then a one-sentence headline, then the report itself.

![The toolbar above the Service Desk and SLA report with saved view list, Filters, Save this view, Manage, Export CSV, Download PDF, Print and Schedule](images/reports/21-report-toolbar.png)

*Figure 2 — The report toolbar on Service Desk & SLA, set to the last 90 days.*

1. **Saved view**: choose one of your own or a shared view; the page reloads with its filters. The number in brackets is how many are available for this report.
2. **Filters**: opens the filter panel. A blue number on the button counts the filters in use.
3. **Save this view**: opens a small form to name and keep the current filters.
4. **Manage**: opens the list of all your saved views.
5. **Export CSV**: downloads the report's tables as a spreadsheet file.
6. **Download PDF**: downloads the same tables as a PDF.
7. **Print**: opens a clean print version and the browser's print dialog.
8. **Schedule**: opens the scheduling page. Only people who may manage schedules see it.
9. The headline: a plain sentence that states what the report says, with one or two key numbers on the right. Its colour (blue, green, amber or red) shows whether the news is good or bad.

## Common tasks

### Choose a date range

Most reports have a **Date range** control under the heading.

1. Click the control. A panel opens with presets in groups: **Quick** (Today, Yesterday), **Days** (Last 7, 14, 30 and 90 days), **Weeks** (This week, Last week), **Months** (This month, Last month, Last 12 months), **Quarters/Years** (This quarter, Last quarter, This year, Last year), **Upcoming** (Next 7 days, Next 30 days) and **Other** (**All time**, **Custom range**).
2. Click a preset. The report reloads at once.
3. For your own dates choose **Custom range** and fill in both dates.
4. Use the small cross beside the control to return to the report's default range.

![The date range panel open with grouped presets and the dates each one covers](images/reports/22-date-range-picker.png)

*Figure 3 — The date range panel. Number 1 is the control and 2 the preset list; each preset shows the dates it covers today.*

A line under the control (for example *Showing 2026-08-07 to 2026-11-04*) states the exact dates. Check it when a number surprises you. Weeks start on Monday. The default differs by report: most use **All time**, **Tickets: Day by Day** uses the last 30 days and **SLA Breach and Aging** uses this month. A few reports use a year or a count of days instead; the reference says which.

### Narrow a report with Filters

Eight reports (**Service Desk & SLA**, **Tickets**, **Tickets: Day by Day**, **Time by Technician**, **Technician Performance**, **Customer Satisfaction**, **SLA Breach and Aging** and **Ticket Backlog**) accept the seven ticket filters. **Asset Lifecycle and Warranty** accepts the first two. The other reports have no **Filters** button.

1. Click **Filters (1)**.
2. Set one or more of **Department (2)**, **Location**, **Technician**, **Category**, **Priority (3)**, **Status** and **Asset**. Leave a box at **Any** to ignore it. **Asset** is a number box that takes an asset's ID.
3. Click **Apply (4)**. The report reloads; the button shows how many filters are on. **Clear** removes them.

![The filters panel open with the priority filter set to High](images/reports/23-filters-panel.png)

*Figure 4 — Filters on Service Desk & SLA with Priority set to High: 25 tickets instead of 144.*

Filters narrow the tickets behind every number on the page, in addition to your department restrictions. Choosing the date range afterwards keeps the filters. **Priority** offers Low, Medium, High and Critical.

### Save a view

A saved view remembers a report together with its date range and filters.

1. Open the report and set the range and filters you want.
2. Click **Save this view**. A form opens.
3. Type a **Name (1)**, for example *Last 90 days, high priority*. Names can be up to 100 characters.
4. Tick **Share with everyone who has Reporting access (2)** if colleagues should see it too.
5. Click **Save view (3)**. The report reloads and a green message confirms *Saved view created*.

![The save view form with a name typed and the share tickbox](images/reports/24-save-view.png)

*Figure 5 — Saving a view.*

Each person can keep up to 200 views. A saved view stores only the range and the filters, never the numbers, so opening it next month shows next month's data for a relative range such as **Last 90 days**.

To use a view, pick it from **Saved view** on the report, or from the **Saved Views** page.

### Manage and share saved views

Open **Reports** → **Delivery** → **Saved Views** (or click **Manage** on any report).

![The Saved Views page with My saved views and Shared with me](images/reports/25-saved-views.png)

*Figure 6 — The Saved Views page. In My saved views you can rename a view (1), tick or clear Shared (2) and then click Save, or Delete it (3). Shared with me lists views other people shared, with their name.*

- Rename or change sharing in the row, then click **Save** in that row.
- **Delete** removes a view for good. If a schedule used it, that schedule reports *saved view no longer exists* on its next run.
- You cannot change a view someone else shared with you. Open it, change the filters and save the result as your own.
- A shared view appears only for people who can open that report. If your role later loses access to the area, the view stops opening for you.
- Administrators can rename or delete anyone's view.

### Download CSV or PDF, or print

- **Export CSV** gives a UTF-8 file that opens in Excel. It holds the tables the report shows, one after another, each introduced by its title and separated by a blank row. Text that starts with `=`, `+`, `-` or `@` gets a leading apostrophe so a spreadsheet cannot run it as a formula. The file name starts with the report name and the date.
- **Download PDF** produces an A4 document with the report title, a "Generated" line with the date range and, when filters are on, a **Filters:** line, then the same tables, and a footer with page numbers. Charts and the headline sentence are not in the PDF. A PDF holds at most 5,000 table rows.
- **Print** hides the menus and buttons and opens the print dialog; choose *Save as PDF* there if you want the charts and layout as on screen.

![The first page of a downloaded PDF for Service Desk and SLA](images/reports/26-pdf-download.png)

*Figure 7 — The first page of a downloaded PDF. The range line shows the preset's code (*last90*) rather than its friendly name.*

CSV, PDF and print all respect the filters and the range on screen. **Service Catalog Requests** also has its own **Export CSV** and **Print** buttons in its title bar; they do the same as the toolbar's.

### Schedule a report

A schedule sends a report by email every day, week, month or quarter. Scheduling needs more than Reporting; see [Who can schedule](#who-can-schedule).

1. Open **Reports** → **Delivery** → **Scheduled Reports**. (On a report, **Schedule** leads here too.)
2. Under **Report or saved view (1)** choose a report from the **Reports** group, or one of your saved views from **Saved views (CSV, PDF or tables only)**.
3. Choose the **Delivery (2)**; see the table in the reference.
4. Choose the **Frequency (3)**: **Daily**, **Weekly**, **Monthly** or **Quarterly**.
5. Type the **Recipients (4)**, separated by commas, semicolons or spaces.
6. Optionally tick one or more **recipient groups (6)** and choose which saved view each group receives.
7. Click **Add (5)**. A green message says *Report schedule added.* The row appears in the list as **Active** and **Never** sent.

![The schedule form with a report, delivery, frequency, recipients and recipient group tickboxes](images/reports/27-schedule-form.png)

*Figure 8 — The Add form on Scheduled & Emailed Reports. Example data, not a live connection: no mail server is connected to the demo, so nothing is sent.*

Recipients must be **active agents** or addresses an administrator has approved (see [Approved external recipients](#approved-external-recipients)). Anything else is refused with a message that names the addresses.

#### Recipient groups

A recipient group is a named list of addresses, such as **IT team** or **Executives**. One schedule can feed several groups, and each group can receive a different saved view, so the IT team gets the detailed backlog while the executives get the summary.

1. On the Scheduled Reports page, click **Recipient groups (N)** to open the group list.
2. Type a **Group name (1)** and the **Recipients (2)**, then click **Add group**. A group holds up to 50 addresses.
3. In the table (3) you can see which groups exist and how many schedules use each. **Delete** removes a group from every schedule that used it. Only the person who created a group, or an administrator, can delete it.

![The recipient groups panel with the add group form and a table of groups](images/reports/28-recipient-groups.png)

*Figure 9 — Recipient groups.*

Recipient groups work with the **CSV**, **Tables** and **PDF** deliveries. The headline summary has no per-group views and is refused if you tick a group.

#### Read the schedule list

![The list of schedules with delivery, frequency, recipients, owner, status, last sent and last run](images/reports/29-schedule-list.png)

*Figure 10 — The schedule list. Delivery (1) says what is sent; the Recipients column (2) shows the typed addresses and, under them, each group and its view; Status (3) is Active or Paused; Actions (4) are Pause or Resume and Delete.*

- **Last sent** is when the last email batch was queued. **Last run** shows the outcome, for example *ok: queued 4 email(s)* or *error: ...* with the reason (a missing owner, a saved view that no longer exists, a PDF larger than 8 MB).
- **Pause** stops a schedule without losing it; **Resume** starts it again. **Delete** removes it after a confirmation.
- You see your own schedules. Administrators see everyone's.

#### When does it send?

The scheduler runs inside RivetIT's main cron job, normally every five minutes. On each run an active schedule is sent when it has never been sent, or when its interval (one day, seven days, one month or three months) has passed since **Last sent**. The send time therefore drifts to whenever the cron job first runs after the interval; there is no time-of-day setting. Messages go into the mail queue and are delivered through your outgoing mail settings.

1. In Administration → Settings → **Notifications**, turn on **Enable Cron Job** in the **Scheduler** section. While it is off, nothing is sent.
2. Make sure the server runs the cron entry (Administration → Maintenance shows the jobs; see [Backup, update, jobs and server](93-backup-update-jobs-and-server.md)).
3. Configure outgoing mail under Administration → Settings → **Mail**.

**UNVERIFIED LIVE:** the demo used for these pictures has no outgoing mail and no cron runner, so the emails, the attached PDF and the download link described here could not be received. The behaviour comes from the product's code.

#### Approved external recipients

Administrators only. Under the schedule form, **Approved external recipients** holds addresses (or whole domains written as `@example.com`) that may receive scheduled reports although they are not agents. Executives who do not use RivetIT are the usual case.

![The approved external recipients box with two addresses and a Save button](images/reports/30-approved-recipients.png)

*Figure 11 — Approved external recipients. Type addresses or `@domain` entries, separated by commas, then click Save.*

The list is checked when you add a schedule and again every time the scheduler sends, so removing an address stops mail to it at once.

### Who can schedule

Seeing reports needs only **Reporting On**. Adding, pausing or deleting a schedule, and creating a recipient group, needs the Reporting permission at level 2. Administrators have it. In the role editor, Reporting is a plain **Off / On** switch, and **On** stores level 1. So for an ordinary role the **Schedule** button, the form and the group form do not appear; the page then says *You can see the schedules; adding, pausing or deleting one needs Reporting modify access.* In practice scheduling is for administrators.

Two more rules protect the data in a schedule. CSV, PDF and table schedules run **as the person who created them**, so that person's role and department restrictions decide what is in the email, and a schedule stops when its owner is deactivated or loses Reporting. Anyone with the CSV link can download the file without signing in (see below), so the link is a credential.

### What the delivery choices send

| Delivery | What arrives | Available for |
|---|---|---|
| **Headline summary (email)** | A short table of key figures in the email body, for the current month or year. | Four reports: **Service Desk & SLA**, **Technician Performance**, **Tickets** and **Customer Satisfaction**. Not with saved views or recipient groups. |
| **CSV download link (7 days)** | An email with a **Download the CSV** link. The link needs no sign-in, carries a random 256-bit token and expires after 7 days. | Every report and saved view. |
| **Report tables in the email** | The report's tables in the message body. | Every report and saved view. |
| **PDF attached to the email** | The report as a PDF attachment (up to 8 MB). | Every report and saved view. |

The subject reads *company name report: report name (date)*, with the view's name added for a saved view.

### What a role without Reporting sees

![The page shown when a role without Reporting opens a report address](images/reports/31-no-access.png)

*Figure 12 — A technician who opens a report address sees this message. The sidebar has no Reports item.*

To grant access: Administration → **Roles**, edit the role and switch **Reporting** to **On**. It opens every report the role's other permissions allow.

## Reference

### Toolbar permissions

| Control | Needs |
|---|---|
| Report pages, **Filters**, **Export CSV**, **Download PDF**, **Print** | Reporting On, plus the report's own area (see the reference). |
| **Save this view**, **Manage**, opening a view | Reporting On. |
| **Schedule** button, Add schedule, Pause, Delete, recipient groups | Reporting at level 2 (administrators). Non-administrators change only their own schedules. |
| **Approved external recipients** | Administrator. |

### Limits

| Item | Limit |
|---|---|
| Saved views per person | 200 |
| Saved view name | 100 characters |
| Recipients in a recipient group | 50 |
| PDF size when scheduled | 8 MB |
| CSV link lifetime | 7 days |
| Rows in a PDF | 5,000 |
| Frequencies | Daily, Weekly, Monthly (one month), Quarterly (three months) |

### Filter keys

| Filter | Takes | Applies to |
|---|---|---|
| **Department** | A department from the list | Ticket reports, Asset Lifecycle and Warranty |
| **Location** | A location from the list (with its department) | Ticket reports, Asset Lifecycle and Warranty |
| **Technician** | An active agent | Ticket reports |
| **Category** | A ticket category | Ticket reports |
| **Priority** | Low, Medium, High, Critical | Ticket reports |
| **Status** | An active ticket status | Ticket reports |
| **Asset** | An asset ID (number) | Ticket reports |

## Tips and good practice

- Save the two or three views you open every week and share the ones your team should agree on, for example *Last 90 days, high priority*.
- Compare like with like. Dashboard widgets show the situation now; reports show a period. A ticket opened last month and still open appears in **Open Now** today but in last month's **Opened** count.
- When a report is empty, check the **Showing** line first, then the filters badge, then whether the data exists (time reports are empty until technicians log time; the CSAT report until people rate tickets).
- Schedule **Ticket Backlog** weekly as a PDF for the service desk lead and **Customer Satisfaction** monthly for management.
- Give executives a recipient group with a saved view narrowed to what they care about instead of the full report.
- Keep the approved external recipient list short and review it when people leave.

## Related guides

- [Dashboard and widgets](60-dashboard-and-widgets.md)
- [Report reference](62-report-reference.md): every report, its filters and columns.
- [Power BI and reporting views](63-power-bi-and-reporting-views.md): for analysis outside RivetIT.
- [Users, roles and department logins](80-users-roles-and-department-logins.md): the Reporting permission.
- [Backup, update, jobs and server](93-backup-update-jobs-and-server.md): the cron job that sends schedules.
