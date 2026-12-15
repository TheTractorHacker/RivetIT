# Service Desk: Problems, Changes and CSAT

Three smaller pages sit beside the ticket list. **Problems** group tickets that share one root cause, so you fix the cause once. **Changes** plan, approve and track work that alters your systems. **CSAT Ratings** collects how satisfied people were once a ticket closed, and reopens the ones that went badly. Tickets themselves are in [Working a Ticket](11-working-a-ticket.md); email from unknown senders (**Requests**) is in [The Ticket List and Ticket Views](10-tickets-list-and-views.md#requests-email-from-unknown-senders).

| | |
|---|---|
| **Where to find it** | Sidebar → **Service Desk** → **Problems**, **Changes** and **CSAT Ratings**. |
| **Who can use it** | **Tickets, assets & docs**: **Read** to look at all three pages. **Modify** to create and change problems and changes, link tickets, move statuses and switch a rating's **Public** toggle. Nothing here can be deleted. |
| **Turn it on** | **Show Ticketing** under Administration → Settings → Modules. **CSAT Ratings** also needs **Enable CSAT ratings** under Administration → Ticketing (see [CSAT settings](#csat-settings)). |

## What it's for

- **Problems:** spot that six "VPN keeps dropping" tickets are one fault, track the investigation once and close the tickets' common cause together.
- **Changes:** write down why, what and how to undo before you touch a firewall, get it approved, schedule it and record whether it worked.
- **CSAT:** see how people rated your service, follow up on the unhappy ones and, if you like, publish the happy comments.

## Problems

A problem is a record of an underlying cause behind several tickets, such as VPN drops that many people report separately. Fixing it once removes the pattern.

![The Problems list with call-outs](images/service-desk/49-problems-list.png)

*Figure 1 — **Problems**. (1) **New Problem**. (2) The status filter. (3) **Linked Tickets**, the count. (4) **Linked Change**, the planned fix.*

The list shows **Title**, **Status**, **Linked Tickets**, **Linked Change**, **Created By** and **Created**. Use **All Statuses** and the search box to narrow it; click the eye button to open a problem.

### Create and work a problem

1. Click **New Problem**, enter a **Title** (required) and an optional **Description** (root cause analysis, related incidents, anything known), then **Create Problem**.
2. Open it with the eye button.
3. Under **Linked Tickets**, type a ticket number (with or without the prefix) in **Link an existing ticket** and click **Link Ticket**. The red button beside a ticket unlinks it. A ticket can belong to one problem.
4. Move the status with the buttons under the description.
5. Click **Edit** to change the title or description.

![The New Problem pop-up](images/service-desk/50-problem-new.png)

*Figure 2 — **New Problem**. Only the title is required.*

![A problem in Investigating status, with the lifecycle strip, a linked change and linked tickets](images/service-desk/51-problem-details.png)

*Figure 3 — A problem. (1) The lifecycle strip shows where it is: done steps are green with a tick, the current step is blue. (2) The status buttons. (3) **Link Ticket**. (4) **Unlink** the change.*

The strip runs **Open → Investigating → Resolved → Closed**.

| Status | Buttons it offers |
|---|---|
| **Open** | **Start Investigating**, **Mark Resolved**, **Close** |
| **Investigating** | **Reopen** (back to Open), **Mark Resolved**, **Close** |
| **Resolved** | **Back to Investigating**, **Reopen**, **Close** |
| **Closed** | **Reopen**, **Reopen (Investigating)** |

A problem can have one change, the planned fix: pick it in **Select Change** and click **Link Existing Change**, or click **Create New Change**, which opens the change form already tied to the problem.

![A problem with no change, offering Link Existing Change and Create New Change](images/service-desk/52-problem-without-change.png)

*Figure 4 — A problem with no change yet.*

Problems cannot be deleted. Every move is written to the audit log; nobody is emailed.

## Changes

A change is planned work that could affect your systems. The page keeps the reason, the impact, the plan and the way back in one record and walks it through approval.

![The Changes list, with filters, risk and status](images/service-desk/53-changes-list.png)

*Figure 5 — **Changes**. (1) **New Change**. (2) The **All Statuses** and **All Risk** filters. (3) The **Status** column; **Scheduled** beside it shows when the work is planned.*

### Plan and run a change

1. Click **New Change**. Enter the **Title** and the **Risk** (**Low**, **Medium** or **High**), and optionally the **Reason**, **Impact**, **Implementation Plan**, **Rollback Plan** and **Scheduled For**, then **Create Change**.
2. Open the change. A new change is a **Draft**. Use the buttons under the text, and **Edit** to revise it.
3. **Submit for Approval**, then **Approve**. Any agent with **Modify** can approve, including the person who wrote it; the app has no separate approver.
4. **Schedule** (a date-and-time box appears beside the button) or **Start Now**.
5. When the work ends, **Mark Successful** or **Mark Failed**. A failed or successful change can be **Mark Rolled Back**.
6. To move the date, use **Reschedule** with the date box and **Update**.

![The New Change pop-up](images/service-desk/54-change-new.png)

*Figure 6 — **New Change**. Write the rollback plan before you approve.*

![A change in Awaiting Approval with Send Back to Draft, Approve and Cancel](images/service-desk/55-change-awaiting-approval.png)

*Figure 7 — A change waiting for approval.*

![A scheduled change with the lifecycle strip, Unschedule, Start Now, Cancel and Reschedule](images/service-desk/56-change-scheduled.png)

*Figure 8 — A scheduled change. (1) The lifecycle strip: **Draft → Approval → Approved → Scheduled → In progress → Done**. A failed, rolled-back or cancelled change shows its end state in a dark badge instead. (2) The next-step buttons. (3) **Reschedule**.*

| Status | Next steps |
|---|---|
| **Draft** | **Submit for Approval**, **Cancel** |
| **Awaiting Approval** | **Send Back to Draft**, **Approve**, **Cancel** |
| **Approved** | **Schedule**, **Start Now**, **Cancel** |
| **Scheduled** | **Unschedule**, **Start Now**, **Cancel** |
| **In Progress** | **Mark Successful**, **Mark Failed**, **Cancel** |
| **Failed** | **Mark Rolled Back**, **Cancel** |
| **Successful** | **Mark Rolled Back** |
| **Rolled Back**, **Cancelled** | None |

The **Linked Problems** card on a change lists the problems that point at it. Changes cannot be deleted and send no email.

## CSAT Ratings

When a ticket closes, the person is asked to rate it on five faces: **Very unhappy**, **Unhappy**, **Neutral**, **Happy** and **Very happy** (1 to 5). They rate once, from the face links in the resolution email, from the sign-in-free ticket page or from the portal. If they have not rated after the **Reminder email delay**, they get one reminder. A ticket that ends in a status set to **Counts as closed** (see [Working a Ticket](11-working-a-ticket.md#change-the-status)) is closed silently: no resolution email goes out and no rating is asked for. The rating, and an optional comment, appear on the ticket (in **Activity Summary** and as a face in the ticket list) and on this page.

![The CSAT Ratings list with call-outs](images/service-desk/57-csat-ratings.png)

*Figure 9 — **CSAT Ratings**. (1) **Analytics & Trends**. (2) The 90-day summary. (3) The rating filter. (4) **Needs Follow-up**. (5) A low rating on a ticket that is not closed. (6) The **Public** toggle.*

| # | What it does |
|---|---|
| **(1)** | Opens the CSAT report (trend, by technician and department); see [Report reference](62-report-reference.md). |
| **(2)** | **Average (90 days)** out of 5, **Satisfied (4-5)** as a percentage, **Ratings**, and **Needs follow-up**, which is a link that filters the list. |
| **(3)** | Filter by search text (ticket, department, technician, comment), by rating, by technician and by department. |
| **(4)** | **Needs Follow-up** shows ratings at or below the threshold on tickets that are not closed. |
| **(5)** | A pink row with a **Needs follow-up** tag. Read the comment before you close the ticket again. |
| **(6)** | **Public** appears only on ratings of **Happy** or better that have a comment. Switch it on to allow that comment in the public rating summary. |

A rating at or below the threshold reopens the ticket (status **Open**, closed and resolved dates cleared), adds an internal note "Automatically reopened — <name> rated this ticket 2/5" with the comment, and sends a notification, so the ticket returns to the agent's queue. The sign-in-free page shows the person a thank-you rather than telling them to log in.

### The public rating summary

`GET /api/v1/csat` needs no key and returns only the average, the number of ratings, the count of each face and recent comments that you switched **Public** on, with no names, departments or ticket subjects. It is meant for a "what our customers say" box on a company web site. Review comments before switching **Public** on, since free text can hold personal details. The API reference is in [API reference guide](111-api-reference-guide.md).

### CSAT settings

An administrator sets these under Administration → Ticketing, in the **Customer Satisfaction (CSAT)** part of the page (headed **Ticket Settings**).

![The CSAT part of Ticket Settings: Enable CSAT ratings, Reminder email delay and Low-rating follow-up threshold](images/service-desk/58-settings-csat.png)

*Figure 10 — (1) **Enable CSAT ratings**. (2) **Reminder email delay** in days. (3) **Low-rating follow-up threshold**.*

| Setting | Meaning |
|---|---|
| **Enable CSAT ratings** | Shows the **CSAT Ratings** page and the **CSAT** column, and puts the rating faces in emails and on the ticket pages. |
| **Reminder email delay** | Days after close before an unrated ticket gets one reminder (at least 1; the default is 3). |
| **Low-rating follow-up threshold** | A rating at or below this auto-reopens the ticket: **Very unhappy or below**, **Unhappy or below**, **Neutral or below** or **Happy or below**. The default is **Unhappy or below**. |
| **Google review link** | Optional, at the top of the page. A rating of 4 or 5 on the sign-in-free page then shows a **Leave us a Google review** button. |

## Reference

### Where each state appears

| Object | States |
|---|---|
| Problem | **Open**, **Investigating**, **Resolved**, **Closed** |
| Change | **Draft**, **Awaiting Approval**, **Approved**, **Scheduled**, **In Progress**, **Successful**, **Failed**, **Rolled Back**, **Cancelled** |
| Change risk | **Low**, **Medium**, **High** (a label you choose; it does not change the flow) |
| CSAT rating | 1 **Very unhappy** to 5 **Very happy** |

## Tips and good practice

- Link tickets to a problem as they arrive; the count shows how big it is.
- Write the rollback plan before you approve a change, and mark the outcome honestly so the history is useful.
- Check **Needs Follow-up** every day. The ticket was reopened for a reason.
- Read the comment on a low rating before you answer; it usually says what was missing.
- Only mark a comment **Public** when you would be happy to see it on your web site.

## Related guides

- [Working a Ticket](11-working-a-ticket.md)
- [The Ticket List and Ticket Views](10-tickets-list-and-views.md)
- [Recurring Tickets, the Request Catalog and Approvals](12-recurring-requests-catalog-and-approvals.md)
- [Report reference](62-report-reference.md)
- [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md)
