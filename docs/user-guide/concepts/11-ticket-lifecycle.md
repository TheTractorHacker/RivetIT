# Ticket lifecycle

What happens to a ticket from the moment it exists until it is closed: which status it is in, what the status does to the SLA clock and to the lists, who can close it, and what runs by itself. Read this to answer "why is this ticket not on my list?" or "why is the SLA still running?".

## In one minute

A ticket always sits in one **status**. A status is more than a label: an administrator can mark it as **Counts as closed**, as **Pauses the SLA clock**, or as **Parked**. These three switches are independent and each changes something different.

**Closed** (and any status that counts as closed) takes the ticket off the open lists and counts. **Pausing** stops the SLA clock while you wait for someone else. **Parked** hides a ticket from dashboards, the default list and alerts while keeping it unresolved. Parked does not stop the clock, so a parked ticket can still breach its SLA unseen unless the status also pauses the clock.

The SLA clock sets a due time for the first response and for the resolution, counted in business hours if a calendar is set. Rules can run by themselves when a ticket is created or when time passes. A request from the service catalog can be held until approvers agree.

## How it works

![A flow chart of a ticket's life: approval hold, SLA due times, automation, status changes with pause and parked, closing and the rating reminder](diagrams/ticket-lifecycle.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1 | functions.php, addTicket, resolveTicketCreationStatus; cron/cron.php (recurring tickets) |
| 2, 3 | src/ITSM/ServiceCatalogService.php (holdStatusId, holdTicket, releaseTicket, closeRejected) |
| 4 | includes/sla_functions.php (slaGetPolicyForTicket, recalculateTicketSla); includes/ticket_category_rules.php |
| 5 | includes/ticket_automation_dispatch.php (runTicketCreatedAutomation); src/Automation/RuleEngine.php |
| 6 | functions.php, addReply; agent/post/ticket.php (edit_ticket_status) |
| 7, 8 | includes/sla_functions.php (slaAccruePause, slaSyncPause, slaResumeFromPause); cron/cron.php (slaReconcilePauses) |
| 9, 10 | includes/ticket_parked.php; src/Automation/SlaEventEmitter.php |
| 11 | includes/ticket_outtake_gate.php (ticketStatusClosesTicket); functions.php (ticketSyncClosingStatus) |
| 12, 13 | includes/ticket_outtake_gate.php (ticketOuttakeBlockReason) |
| 14 | agent/post/ticket.php (resolve_ticket, close_ticket); includes/task_approval_guard.php (approvalsWithdrawForClosedTickets) |
| 15 | cron/cron.php (CSAT REMINDER) |
| 16 | agent/post/ticket.php (reopen_ticket); cron/cron.php (scheduled reopen) |

</details>

### The same flow as text

1. **You:** A ticket is created: email, portal, agent, API, schedule or alert. It gets a starting status → go to step 2.
2. **RivetIT:** Is it a catalog request that needs approval? → yes: go to step 3; no: go to step 4.
3. **RivetIT:** Held in Pending Approval or On Hold until every step approves; a rejection closes it → approved: go to step 4.
4. **RivetIT:** An SLA policy sets due times in business hours (none for SLA-exempt categories) → go to step 5.
5. **RivetIT:** Automation rules for new tickets run (email, agent, API and RMM alert tickets; not portal or recurring) → go to step 6.
6. **You:** Work: an agent or rule changes the status; a customer reply moves an unclosed ticket to Open → go to step 7.
7. **RivetIT:** Does the new status pause the SLA clock? → yes: go to step 8; no: go to step 9.
8. **RivetIT:** Clock stops; on resume the due times move later by the time paused → go to step 9.
9. **RivetIT:** Is the status parked? → yes: go to step 10; no: go to step 11.
10. **RivetIT:** Still unresolved but hidden from dashboards, default lists, open counts and alerts. Clock runs unless paused → go to step 11.
11. **RivetIT:** Is it Resolved, Closed, or a status marked Counts as closed? → no: work goes on: go to step 6; yes: go to step 12.
12. **RivetIT:** Is an outtake form unsigned or an outtake worksheet not finalized? (security check) → yes: go to step 13; no: go to step 14.
13. **RivetIT:** Closing is refused until the outtake is complete
14. **RivetIT:** Closed and time-stamped; pending task approvals withdrawn. The Resolve and Close actions email the client with rating links (if client notifications, SMTP and CSAT are on); the status dropdown does not → go to step 15.
15. **Cron:** If unrated, one rating reminder after the set number of days → go to step 16.
16. **You:** Closed. Reopen, or a move to an open status, starts it again

## Details

### Statuses and their three switches

Five statuses are built in: **New**, **Open**, **On Hold**, **Resolved** and **Closed** (ids 1 to 5). **Unresolved** is added by a database update and behaves like one you made yourself. The built-in five cannot be deleted, and the edit form does not let you rename or deactivate them. Ids differ between installations, so RivetIT finds Resolved and Closed by name, never by id.

| Switch | What it does | What it does not do |
|---|---|---|
| **Counts as closed** | The ticket leaves open lists and counts like Closed and gets resolved and closed time stamps. Nothing is emailed, no "closed" entry and no rating request are created. Moving it to an open status reopens it. Saving the status updates tickets already in it. | It does not trigger the closing email or rating link. |
| **Pauses the SLA clock** | The clock stops. On resume, the business time spent paused is added to the due times. Open tickets already in the status are updated when you save. | It does not hide the ticket. |
| **Parked** | Hidden from dashboards, the default ticket list and board, stat cards, open-ticket counts, overdue alerts and SLA warning or breach events. Still found by search, the All view, a status filter, **Show parked**, and the ticket tabs of a department, person, asset or project. | It does not pause the SLA clock, change time worked or change billing. |

On a database upgrade to 26.10.89, **On Hold** is ticked as Parked and, in an earlier update, On Hold and every status starting with "Waiting" were ticked as pausing the clock. After that only an administrator changes them. Only an administrator can set Parked, and the change is audited. Settings: [Ticket statuses](../reference/03-tickets-and-service-desk.md#ticket-statuses), [Counts as closed](../reference/03-tickets-and-service-desk.md#counts-as-closed), [Parked](../reference/03-tickets-and-service-desk.md#parked), [Pauses the SLA clock](../reference/03-tickets-and-service-desk.md#pauses-the-sla-clock). Task page: [Ticketing set-up, Ticket statuses](../92-ticketing-setup-templates-and-categories.md#ticket-statuses).

### What "counts as closed" means

A ticket counts as closed when its status is named Closed or Resolved, or is marked **Counts as closed**. The same test decides the outtake gate (below) and whether a status change stamps the ticket closed. One exception to know: the mail reader decides "ticket is closed" for an incoming reply by the status name **Closed** only, so a reply to a ticket in a Counts-as-closed status (such as Unresolved) is added and reopens the ticket.

### Starting status

The **Default Status** setting wins. Otherwise an unassigned ticket gets New (else Open, else the first active status), and an assigned ticket gets Assigned (a standard install has no such status, so usually Open). The **Default technician** and **Default Category** settings fill the assignee and category when none was chosen. See [Ticket Settings](../reference/03-tickets-and-service-desk.md#ticket-settings).

### Resolved is not a resting state

In the web app, the API and the board, choosing **Resolved** closes the ticket at once (status Closed, both stamps set). The setting **Number of hours to auto close resolved tickets** (default 72) makes the scheduler close any ticket still sitting in a status named Resolved once its last update is older than that, and email the contact if SMTP and client notifications are on. It skips a ticket, with an internal note, if an outtake is incomplete. See [Number of hours to auto close resolved tickets](../reference/03-tickets-and-service-desk.md#number-of-hours-to-auto-close-resolved-tickets).

### The SLA clock

- **Which policy:** one pinned on the ticket, else a contract policy or a department policy where those links exist, else the policy marked default, else the older contract hours. A ticket in an **SLA exempt** category has no policy and no due dates.
- **Due times:** response and resolution targets in minutes by priority (Low, Medium, everything else counts as High), added in business time from the calendar of the policy, from ticket creation. With no calendar the clock runs around the clock.
- **Pause:** a status flagged **Pauses the SLA clock**, or listed as a pause status on the policy, stops the clock. The pause is applied when the status changes by any route and is repaired by the scheduler for open tickets. A paused ticket is breached only if it was already past due when paused.
- **First response:** stamped at the first public reply, and at closing if there was none.
- **Events:** the scheduler emits `ticket.sla_warning` (default at 80% used) and `ticket.sla_breached` once per ticket and clock, only for open, unparked tickets, and only when a webhook or rule listens. A breach already long overdue is recorded but not announced.

Settings: [SLA business hours calendars](../reference/03-tickets-and-service-desk.md#sla-business-hours-calendars), [SLA policies](../reference/03-tickets-and-service-desk.md#sla-policies), [Holidays](../reference/03-tickets-and-service-desk.md#holidays), [SLA exempt and Non-billable](../reference/03-tickets-and-service-desk.md#sla-exempt-and-non-billable). Task page: [Set up SLA targets](../92-ticketing-setup-templates-and-categories.md#set-up-sla-targets).

### Closing rules

- Closing (Resolve, Close, choosing a closing status, the board, the API) is refused while an outtake form is unsigned or an outtake worksheet is not finalized. The scheduler, automation and monitoring integrations skip such a ticket, leave an internal note once, and leave it open.
- Closing withdraws pending task approvals on that ticket (kept as declined, marked withdrawn), so a closed ticket never freezes a department.
- **Reopen** and moving a ticket to an open status clear the closed stamps and restart the resolution timer. A reopen can be scheduled; the scheduler does it and adds a system note.
- A customer reply to an unclosed ticket moves it to Open (id 2).

### Rating (CSAT)

The Resolve and Close actions (and the auto-close job) email the contact with rating links if client notifications, SMTP and CSAT are on. Changing the status from the status dropdown to Closed closes the ticket without emailing. If CSAT, client notifications and SMTP are on and a ticket in Closed has no rating after the set number of days from closing (default 3), the scheduler sends one reminder; the ticket is then marked reminded even if the contact has no valid address, and never gets another. Statuses that merely count as closed send neither. See [Enable CSAT ratings](../reference/03-tickets-and-service-desk.md#enable-csat-ratings) and [Problems, changes and CSAT](../13-problems-changes-and-csat.md).

### Automation

Two engines exist. **Ticket rules** (the older engine) run when a ticket is created by email, an agent, the API or an RMM alert (tickets raised in the client portal and recurring tickets do not run them), and on a schedule from the scheduler; the schedule pass skips parked tickets. **Event rules** react to events such as ticket created or SLA breached. They have a loop guard (a rule runs once per chain, at most 3 rules deep), a per-rule limit (30 runs a minute by default) and up to 3 tries per action. Automation closers follow the same outtake gate. See [Webhooks and event rules](09-webhooks-and-event-rules.md), [Automation and event rules](../100-automation-and-event-rules.md) and [Ticket automation rules](../reference/03-tickets-and-service-desk.md#ticket-automation-rules).

### Approvals

A catalog item with approval steps creates the ticket and holds it in a status named **Pending Approval** if an administrator made one, else **On Hold**. When every step approves, the ticket is released to its normal starting status with a system note. Any rejection closes the ticket with the reason. If On Hold is Parked, a held ticket stays off the default list; if the hold status pauses the clock, so does the wait (the SLA pause is re-synced on hold and release). Reminders, escalation and time-outs run only when the **Approval worker** is switched on, off by default. Separate approvals can also be attached to tasks and block completing the task until approved. See [Requests and approvals](../12-recurring-requests-catalog-and-approvals.md#what-happens-to-a-request-that-needs-approval) and [Service catalog](../reference/03-tickets-and-service-desk.md#service-catalog).

### What goes wrong

| Symptom | Cause | Fix |
|---|---|---|
| A ticket vanished from the default list | Its status is Parked | Use **Show parked**, or untick Parked |
| A parked ticket breached unseen | Parked does not pause the clock | Also tick **Pauses the SLA clock** |
| Ticket will not close | Unsigned outtake form or unfinalized outtake worksheet | Complete the outtake |
| A customer reply did not reach a closed ticket | Ticket is Closed; the sender was told to open a new one | Open a new ticket, or Reopen |
| Open counts differ between pages | Parked and counts-as-closed statuses are left out of different views | Check the status switches |

### Who can change it

Statuses, SLA policies, calendars and holidays are administrator settings; setting Parked is administrators only. Agents with Tickets level 2 can change a ticket's status and close it.

## Related guides

- [Working a ticket](../11-working-a-ticket.md)
- [Tickets: list and views](../10-tickets-list-and-views.md)
- [Ticketing set-up, templates and categories](../92-ticketing-setup-templates-and-categories.md)
- [Tickets, SLA, catalog and request settings reference](../reference/03-tickets-and-service-desk.md)
- [Mail in and out](10-mail-in-and-out.md)
- [Webhooks and event rules](09-webhooks-and-event-rules.md)
