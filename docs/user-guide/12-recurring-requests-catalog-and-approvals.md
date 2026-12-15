# Service Desk: Recurring Tickets, the Request Catalog and Approvals

This page covers three ways tickets are raised on purpose rather than by accident. **Recurring tickets** raise the same ticket on a schedule, for routine jobs such as a monthly health check. The **request catalog** (the sidebar item **Request service**, on a page headed **Request Something**) is a menu of standard requests, each with its own questions, a risk score and, when needed, a chain of approvers. **HR requests** are onboarding, offboarding and role-change requests that managers send from the employee portal and an agent approves. For the ticket itself, see [Working a Ticket](11-working-a-ticket.md).

| | |
|---|---|
| **Where to find it** | Sidebar → **Service Desk** → **Recurring Tickets**, **Request service**, **Approvals** and **HR requests**. Administrators build the catalog under Administration → Templates → **Service Catalog** (the **Manage Catalog** button on the request page). |
| **Who can use it** | **Tickets, assets & docs**: **Read** to open all of these pages except HR requests, to decide approvals addressed to you and to set your out-of-office delegate. **Modify** to add, edit and force recurring tickets and to create a ticket from a catalog tile. **Full** to delete recurring tickets. **HR requests** needs **Departments** at **Modify** and only lists departments you may access. Administrators build the catalog and may decide any pending approval. |
| **Turn it on** | **Show Ticketing** under Administration → Settings → Modules. Recurring tickets are raised by the scheduler (`cron/cron.php`). Reminders, escalation and time-outs on approvals need **Approval worker** on the **Service Catalog** page. HR requests need the HR switch under Administration → Settings → Employee portal. |

## What it's for

- **Recurring tickets:** patch checks, inspections, renewals and anything else that comes round on a calendar.
- **Request catalog:** give people one place to ask for common things, get the right questions answered up front, and route risky requests to the right approvers before any work starts.
- **Approvals:** hold a request until the people who must agree have decided, and keep a record of who said yes, who said no and why.
- **HR requests:** let managers ask for a new-hire, leaver or role-change workflow without starting anything until HR agrees.

## Recurring tickets

![The Recurring Tickets list with numbered call-outs](images/service-desk/37-recurring-tickets-list.png)

*Figure 1 — **Recurring Tickets**. (1) **New Recurring Ticket**. (2) **Next Run Date**, with a chip such as "In 27 days". (3) The chip. (4) **Frequency**. (5) The row menu.*

| # | What it does |
|---|---|
| **(1)** | Opens the new schedule form. |
| **(2)** | The day the next ticket is raised. The list sorts by it. |
| **(3)** | A relative reminder of how far away that day is. |
| **(4)** | How often: **Three Days**, **Weekly**, **Biweekly**, **Monthly**, **Quarterly**, **Biannually** or **Annually**. |
| **(5)** | **Edit**, **Create Ticket Now** and, at Full, **Delete**. |

Search, **All Categories**, **All Agents** and **All Billing** narrow the list. Tick rows for **Bulk Action**: **Create Tickets Now**, **Assign Agent**, **Set Category**, **Set Priority**, **Set Billable**, **Set Next Run Date** and **Delete**. The **Billable** column (a tick, or **No**) and filters are left over from the removed billing features; billing is not part of this release and the flag changes nothing you can see.

### Create a recurring ticket

1. Click **New Recurring Ticket**.
2. On **Details**, enter the **Subject**, the details, **Priority**, **Category** and **Assign to**.
3. On **Contact**, choose the **Department** and the person the ticket is for.
4. On **Schedule**, choose the **Frequency** and the **Starting date**. The first ticket is raised on that date.
5. On **Assets**, optionally pick an **Asset** and **Additional Assets**.
6. Click **Create**.

Every ticket it raises has the source **Recurring**, starts as **New** (or the **Default Status**) and copies the subject, details, category, priority, person, assets and agent.

### Edit a schedule, create one now, pause or stop

Use the row menu → **Edit**. The form has the same tabs; **Schedule** shows **Frequency** and **Next run date**.

![The Schedule tab with Frequency and Next run date](images/service-desk/39-recurring-edit-schedule.png)

*Figure 2 — **Schedule**. Changing **Next run date** moves the next ticket.*

![The row menu with Edit, Create Ticket Now and Delete](images/service-desk/38-recurring-row-menu.png)

*Figure 3 — The row menu. **Delete** shows only at Full.*

- **Create Ticket Now** (called **Force Reoccur** in earlier releases) asks you to confirm ("Create a ticket now from this recurring ticket? Its next run date moves forward as usual."), then raises the ticket immediately and moves the next run on by one period from the scheduled date. The bulk action **Create Tickets Now** does the same for every ticked row.
- There is no pause. Move **Next run date** far into the future with **Edit** or **Set Next Run Date**, or **Delete** (Full), which asks you to confirm and cannot be undone. Tickets it already created are kept.
- The scheduler raises tickets whose next run date is today. A date in the past is not raised; the scheduler sends a notification "next run date is in the past!" instead, and you edit the date.
- If a mail server is set up, the person receives a "ticket created (scheduled)" email, and the address under **Email address to notify when new tickets are raised** is told too.

## The request catalog

Open **Request service**. The page is headed **Request Something**.

![The Request Something page with category tiles and request tiles](images/service-desk/40-request-something.png)

*Figure 4 — **Request Something**. (1) Category tiles: click one to show only its requests, or **Everything** to show all. (2) A request that needs approval carries a yellow **Needs approval** badge and a **Risk** badge. (3) **Manage Catalog**, for administrators. (4) **Popular this month** counts the tickets raised from each item over the last 30 days.*

A request tile shows its name, a description and badges for the ticket category, the default priority, **Needs approval** and, when the item is rated, **Risk 20 (Low)**. The risk bands are **Low** (1–33), **Medium** (34–66) and **High** (67–100); an item with no score shows no badge.

### Raise a request

1. Click a tile. The **New Ticket** form opens with the **Subject**, **Priority** and **Category** already filled in.
2. Choose the **Department** and the **Contact**.
3. Answer the questions under **Request details**. A red star marks a required question; some questions appear only after an earlier answer (here the CAD question appears when **Device type** is **CAD workstation**).
4. A blue note says when the request needs approval: "the ticket is held until every approval step approves it."
5. Click **Create**.

![The New Ticket form opened from a tile, with the request questions, a conditional question and a table question](images/service-desk/41-request-form-with-questions.png)

*Figure 5 — A request form. The **Equipment to order** question is a **Table**: the requester fills in rows (item, quantity, date). Up to 25 rows are kept, and blank rows are ignored.*

The questions come from the catalog item. The answer types are **Text**, **Textarea** (long text), **Select** (a choice), **Checkbox**, **Date**, **Number** and **Table**. A question can be shown only when earlier answers match (up to three conditions, all or any). An item with no questions only fills in the form, as the old catalog did; its tile starts no approval and creates nothing until you click **Create**.

If **Category** opens empty, the tile points at a top-level category that has sub-categories, and the form lists only sub-categories. Choose one and ask an administrator to edit the item.

Employees raise the same requests from the portal; see [Employee portal for employees](70-employee-portal-for-employees.md).

### What happens to a request that needs approval

1. The ticket is created and held. Its status becomes **On Hold** (or **Pending Approval**, if an administrator has made a status of that name), and a system note reads "Held for approval. The ticket is released when every approval step has approved it." If an administrator has marked **On Hold** as **Parked**, a held ticket stays out of the default ticket list and the open counts until it is released; **Show parked** on the Tickets page lists it (see [Tickets the lists leave out](10-tickets-list-and-views.md#tickets-the-lists-leave-out)).
2. The risk score is worked out: the item's base score plus the points of every risk rule whose answer matches, never below 0 or above 100. The score decides which approval steps apply (each step has a risk band) and, if the item has **Auto-approve below**, whether approval is skipped.
3. The first step's approvers get a bell notification and an email (and a chat message where Slack or Teams actions are set up). Each approver is told to decide on the **Approvals** page.
4. Each approver approves or rejects. When every step has approved, the ticket is released to its normal creation status with the note "All approvals received. Ticket released." If anyone rejects, the request ends, the ticket is closed with the note "Request rejected: <reason>. Ticket closed.", and the requester is told.

![A held request ticket with the Request details block, the risk score and the approval trail](images/service-desk/42-request-ticket-approval-trail.png)

*Figure 6 — The ticket of a pending request. **Request details** carries the badge **Waiting for approval**, the **Risk 55 (Medium)** badge, the answers (the table question appears as a table), a risk breakdown ("base 20, device_type +25, needs_vpn +10") and an **Approvals** trail with each approver, their decision, the time and any comment. The ticket is **On Hold**, so its service-level clock is paused.*

The approval trail uses these words: **Pending**, **Approved**, **Rejected** and **Skipped** (a decision that was no longer needed, for example the second member of an "any one" step). A row marked **Escalated** was added by the approval worker, and "(covering for a colleague)" marks an approver who is covering for someone who is out of office.

### Decide an approval

Open **Service Desk → Approvals**.

![The Approvals page for an agent: out of office, then the request waiting for the agent](images/service-desk/43-approvals-inbox-agent.png)

*Figure 7 — **Approvals**. (1) **Out of office**. (2) The risk badge. (3) **Comment** (required if you reject). (4) **Approve**. (5) **Reject**.*

1. Under **Waiting for me**, read the request: the department, who asked, when, the linked ticket, the step it is on and every answer.
2. Optionally type a **Comment**.
3. Click **Approve**, or **Reject**. A reason is required to reject; without one the page says "Please give a reason when rejecting a request."

When everything has been decided you see "You are all caught up." A decision you already made, or one for a step that is no longer current, is refused with a message rather than applied twice.

#### Parallel steps and risk routing

Steps run in order. A step marked **Parallel** is decided at the same time as the step above it, and the next step starts only when every parallel branch is satisfied. Each branch is either **Any one approves** or **Everyone approves**. A step can also have a **risk band** (for example 34 to 100), so a low-risk request never meets the extra step. A risk level with no step that applies is approved without asking anyone. In the demo's **Order a laptop or workstation** item, Priya Nair and Alex Morgan decide in parallel in step 1, and the **Help Desk Lead** role decides step 2 only when the risk score is 34 or more. Nobody approves their own request when someone else can.

An approver who is a person is looked up as that agent. A role means every active agent with that role. **Requester's manager** means the person's manager from the contact's **Manager** field; managers decide in the employee portal (see [Portal for leads, HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md)). When a step resolves to nobody, for example because the requester has no manager on file, it falls back to the administrators so a request can never be stuck.

#### Administrators decide for others

Administrators also see **Other pending requests (administrator override: decides the current step for its approvers, and is recorded as such)**. Use it when an approver has no sign-in or is unavailable. The decision is stored with the comment prefix "[Administrator override]".

![The Approvals page for an administrator: waiting for me, then other pending requests](images/service-desk/44-approvals-inbox-admin-override.png)

*Figure 8 — The administrator's page. A request at step 2 (waiting for the **Help Desk Lead** role) and one for another approver appear below **Other pending requests**.*

### Out of office

When you are away, approvals addressed to you can go to a colleague.

1. On **Approvals**, under **Out of office**, choose **Delegate to**, the **From** date, the **Until (inclusive)** date and an optional **Note**.
2. Click **Add**. A delegation can last at most one year, and the delegate must be another active agent.
3. Click **End** beside a delegation to cancel it.

New approvals addressed to you during the period go to the delegate straight away, one hop only (a delegate's own delegate is not followed). Approvals you already had pending are handed over too, but only while the approval worker is on.

### Reminders, escalation and time-outs

Each catalog item has three optional settings, in hours (0 = off): **Remind every**, **Escalate to administrators after** and **Reject if undecided after**. They run only when an administrator ticks **Approval worker** on the **Service Catalog** page ("Send approval reminders, escalate and time out requests, and hand approvals to out-of-office delegates"), which is off by default and runs with the main scheduler. Reminders repeat, at most five times. Escalation adds the active administrators as approvers for the step. A request nobody decides in time is rejected and its ticket closed.

## Build the catalog (administrators)

Administrators build the catalog in Administration → Templates → **Service Catalog**. This is a short overview; the setup pages are in [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md).

![The Service Catalog administration page with categories, the approval worker switch and the item list](images/service-desk/45-admin-service-catalog.png)

*Figure 9 — Administration → **Service Catalog**. (1) **Categories**, the tile groups. (2) The **Approval worker** switch. (3) **New Catalog Item**. (4) An item that needs approval shows **Approval** and a **Risk** badge.*

An item has these parts:

| Part | What it does |
|---|---|
| **Name**, **Description**, **Icon**, **Sort Order** | What the tile looks like and where it sits. |
| **Catalog category** | The tile group on **Request Something**. |
| **Ticket Subject**, **Ticket Category**, **Default Priority** | What the ticket is created with. The subject is used as written; there are no merge fields. |
| **Active** | Whether the tile is visible. An inactive item is greyed out in the list. |
| **Request form** | The questions: **Order**, **Label**, **Type**, **Choices**, **Required** and up to three conditions that decide when a question shows. For **Select**, enter one choice per line. For **Table**, enter one column per line as `Heading`, `Heading|number` or `Heading|date` (up to 8 columns). |
| **Requires approval**, **Risk score**, **Auto-approve below** | Switches approval on, sets the base risk (0–100) and the score below which approval is skipped (0 = always ask). |
| **Risk rules** | A question, a test (**equals**, **is one of (a|b)**, **is answered**, **is at least (number)**, **is at most (number)**), a value and the points to add. For a **Table** question the number tested is its row count. |
| **Approval steps** | **Step**, **Parallel**, **Approver** (**A person**, **A role** or **Requester's manager**), **Mode** (**Any one approves** or **Everyone approves**) and the **Risk band**. |
| **Reminders and timeouts** | The three hour settings described above. |

![The top of the catalog item pop-up: name, description, tile group, ticket subject, category and priority](images/service-desk/46-catalog-item-form-top.png)

*Figure 10 — The top of **Edit Catalog Item**.*

![The Approval part of the pop-up: Requires approval, Risk score, Auto-approve below and the risk rules](images/service-desk/47-catalog-item-approval-and-risk.png)

*Figure 11 — **Approval** and **Risk rules**. This item starts at risk 20 and adds 25 for a CAD workstation, 15 for three or more table rows and 10 when remote access is needed.*

> **Note**
> The item pop-up is a fixed width, so its **Request form** and **Approval steps** tables are cramped on screen. Work in a wide window, and use **Preview the saved form** inside the pop-up to check how the questions and conditions behave before you save.

## HR requests

> **New in 26.10.84-91.** The onboarding and offboarding request types exist only while **Use workflows for onboarding and offboarding** is switched on under Administration → **Employee Workflow Templates**. It is off by default; the portal's **Request onboarding** and the HR onboarding and offboarding types are then hidden, only role changes are requested here, and the portal's **New hire** and **Leaver** forms open ordinary tickets instead (see [Portal for leads, HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md)).

Managers and department administrators ask for an onboarding, an offboarding or a role change from the employee portal (see [Portal for leads, HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md)). Nothing is started or changed until an agent approves the request here.

![The HR requests page with pending requests, each with a workflow chooser, a note and Approve and Reject buttons](images/service-desk/48-hr-requests-inbox.png)

*Figure 12 — **HR requests**. (1) The status buttons **Pending**, **Approved**, **Rejected** and **Withdrawn**. (2) **Workflow to start**. (3) **Note**. (4) **Approve**. (5) **Reject**.*

1. Open **Service Desk → HR requests**. It lists requests for departments you may access, in the status you picked. This page appears in the sidebar only when the Employee portal HR switch is on and you have **Departments** at **Modify**. If the database update that creates the feature has not been applied, the page says so instead of listing anything.
2. Read the request: an onboarding shows the email, start date, role or title and notes; an offboarding shows the last working day; a role change shows the new job title and the effective date.
3. Choose the **Workflow to start**. The list holds the active workflow templates of the matching type; with none, the page says "No active … template" and **Approve** is disabled (see [People import, lifecycle workflows and the org chart](23-people-import-lifecycle-workflows-and-org-chart.md)).
4. Click **Approve** to start the workflow. A link **Open the run** appears on the approved request. Or write a **Note** (required to reject; the requester sees it) and click **Reject**, which starts nothing.
5. Decided requests move to the **Approved**, **Rejected** or **Withdrawn** (cancelled by the requester) lists, where the decision note is shown.

## Reference

### Request states

| State | Meaning |
|---|---|
| **Waiting for approval** | The ticket is held; at least one approver is still to decide. |
| **Approved** | Every step approved, or no step applied at the risk score. The ticket was released. |
| **Rejected** | An approver rejected, or the request timed out. The ticket was closed with the reason. |
| No badge | The item has questions but no approval. |

### Permissions

| To do this | Tickets, assets & docs |
|---|---|
| Open recurring tickets, the request page and **Approvals** | **Read** |
| Decide an approval addressed to you; set an out-of-office delegate | **Read** |
| Add, edit, force or bulk-change recurring tickets; create a ticket from a tile | **Modify** |
| Delete recurring tickets | **Full** |
| Decide any pending approval (override); build the catalog; switch the approval worker | Administrator |
| Open **HR requests** and approve or reject | **Departments: Modify** |

## Tips and good practice

- Name schedules so the ticket reads well: "Monthly CAD workstation health check".
- Add the asset to a recurring ticket so the ticket links to the machine.
- Check **Next Run Date** after the scheduler was off; missed dates need editing.
- Keep the catalog short and group it: a dozen tiles under four headings is easier to scan than forty.
- Set the base risk low and let the risk rules raise it, so the common case needs few approvers and the unusual case gets more.
- Set an out-of-office delegate before you go, and switch the approval worker on if requests must not stand still.

## Related guides

- [The Ticket List and Ticket Views](10-tickets-list-and-views.md)
- [Working a Ticket](11-working-a-ticket.md)
- [Problems, Changes and CSAT](13-problems-changes-and-csat.md)
- [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md)
- [Employee portal for employees](70-employee-portal-for-employees.md)
- [Portal for leads, HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md)
