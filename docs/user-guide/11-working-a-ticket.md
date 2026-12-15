# Service Desk: Working a Ticket

Everything you do with one ticket happens on its page: reading the conversation, replying or leaving a private note, changing the status, logging the time, ticking off tasks, booking a visit, collecting a signature, and finally resolving and closing it. This page walks through that screen from top to bottom. To find and filter tickets, see [The Ticket List and Ticket Views](10-tickets-list-and-views.md).

| | |
|---|---|
| **Where to find it** | Click a ticket's number or subject in **Service Desk → Tickets**. The page has the breadcrumb **All Tickets / TCK-17**. |
| **Who can use it** | Module **Tickets, assets & docs**: **Read** to see the ticket, its replies (including internal notes) and its cards. **Modify** to reply, change status, priority and agent, log time, add tasks, worksheets and outtake forms, book appointments, merge and resolve. **Full** to delete a ticket. |
| **Turn it on** | **Show Ticketing** under Administration → Settings → Modules. **Live Chat** needs **Show Live Chat on Tickets** in the same place. **Draft with AI** and **Summarize** need AI switched on. Email to the person needs a mail server. |

## What it's for

- Keep the customer-facing conversation and your private notes apart.
- Track priority, response and resolution targets, time worked, tasks, signed forms and site visits.
- Close the ticket, collect a satisfaction rating and reopen it if the fix did not hold.

## A quick tour

![A ticket page with numbered call-outs](images/service-desk/18-ticket-page-tour.png)

*Figure 1 — A ticket. (1) The status pill. (2) **Resolve**. (3) **+ New**. (4) The three-dot menu. (5) The assigned agent. (6) The service-level meters. (7) The reply type. (8) **Time Entry**. (9) The comment filter tabs.*

| # | What it is | What it does |
|---|---|---|
| **(1)** | Status pill | Click it to change the status; see [Change the status](#change-the-status). Beside it sit the tags (with a pencil to edit them) and, at the right, when it was created and last updated. |
| **(2)** | **Resolve** | Closes the ticket after you confirm. It shows only while every task is done. |
| **(3)** | **+ New** | **Upload Attachment**, **Add Outtake Form** and, when the ticket has a department, **Onboarding Packet** (a printable welcome packet for a new hire in that department; see [The Onboarding Packet](23-people-import-lifecycle-workflows-and-org-chart.md#the-onboarding-packet-pdf-for-a-new-hire)). |
| **(4)** | Three-dot menu | **Summarize** (needs AI), **Merge Ticket**, **Edit schedule**, **Add Contact**, **Add Asset**, **Add Vendor**, **Add Watcher**, **Change Department** and, at Full, **Delete**. |
| **(5)** | Agent box | Choosing an agent assigns the ticket at once. A **New** ticket becomes **Open**. The next items are the priority (click to change), the category, **Edit schedule** (an appointment time, **Remote** or **Onsite**) and the delivery method. |
| **(6)** | SLA | One meter for **Response**, one for **Resolution**; see [Service-level targets](#service-level-targets-and-pausing). |
| **(7)** | Reply type | **Internal**, **Public + Email** or **Public Note**. |
| **(8)** | **Time Entry** | Hours, minutes and seconds, **Start** and **Reset**, and a **Labor Type**. |
| **(9)** | Tabs | **All Comments**, **Department**, **Internal** and **System** filter the thread below. |

The pencil beside the subject opens **Ticket: TCK-17 - department** with **Details**, **Contact** and **Assignment** tabs. **Due** is set there (it feeds the **Due Today** and **Overdue** tiles), and so are **Additional Assets**, **Location**, **Vendor**, **Vendor Ticket Number** and **Project**. **Vendor** offers the department's own vendors and the shared central vendors (see [Locations, vendors, licenses, domains and certificates](33-locations-vendors-licenses-domains-certificates.md)); a vendor or location that has since been archived stays selected and is marked "(archived)", and one that belongs to another department shows as "Linked ... (another department)" so that saving the form does not drop it. Another agent looking at the same ticket shows as "<Name> is viewing this ticket." When the live-update service is running, new replies from the person or another agent can appear without reloading.

![A whole ticket page, from the header to the first message](images/service-desk/23-ticket-full-page.png)

*Figure 2 — The thread, newest entry first. The linked asset is listed under the thread, with its status if it reports to the endpoint agent.*

## Common tasks

### Reply, or leave a note

1. Choose a reply type:
   - **Internal** (the default) is seen by agents only.
   - **Public + Email** is shown in the portal and emailed to the person and every watcher. It appears only when the person has an email address.
   - **Public Note** is shown in the portal but not emailed.
2. Optionally open **Insert Canned Response** and pick a saved reply. Edit it before sending. Canned responses are managed by an administrator (see [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md)).
3. Type your reply. Your draft is kept in this browser; if you come back before sending, a banner says **You have an unsaved draft for this ticket** and offers **Restore Draft** and **Discard**.
4. Optionally enter time worked in **Time Entry**, or press **Start** to time it, and pick a **Labor Type**.
5. Click **Submit**, or the arrow beside it to send and set a status in one step.

![The reply box with the Insert Canned Response list open](images/service-desk/20-reply-composer-canned.png)

*Figure 3 — (1) Reply type. (2) **Insert Canned Response**. (3) The editor. (4) **Submit**.*

![The Submit arrow open, listing Open, On Hold, Unresolved and Waiting on Vendor](images/service-desk/21-reply-status-menu.png)

*Figure 4 — **Submit & set status to…** skips **New** and **Closed**. **Resolved** is left out while tasks are open.*

Time in the **Time Entry** boxes is saved with the reply. With no text it becomes a **Labor Note** reading "Time logged". A **Public + Email** reply adds your signature if you have one. The email tells the person to reply above a marked line, and their reply comes back into the ticket when email-to-ticket is set up.

**Draft with AI** appears beside **Insert Canned Response** when AI is switched on for the department. It writes a reply for you to review before sending. **UNVERIFIED LIVE:** the demo has no AI provider, so this button and **Summarize** were read from the code, not run. The AI setup is in [AI and remote MCP](103-ai-and-remote-mcp.md).

Each entry in the thread is labelled by type; see [Entry types](#entry-types). Its three-dot menu offers **Redact** (replace text that should not have been written), and, for entries written by agents while the ticket is open, **Edit** (**Internal** and **Public** entries only), **Archive** and **Delete**. A reply from the person offers **Redact** only.

### Change the status

Click the status pill in the ticket header and pick a status.

![The status menu: Resolved and Closed show "click again to confirm"](images/service-desk/19-status-pill-menu.png)

*Figure 5 — **Resolved** and **Closed** are marked "closes ticket" (so would a status that counts as closed); the first click only arms them (here **Resolved** reads "click again to confirm").*

- Most statuses change at once and show a short message ("Status changed from Open to On Hold").
- **Resolved**, **Closed** and any status that an administrator has set to **Counts as closed** are marked "closes ticket" and need a second click. The page reloads showing the closed ticket.
- Choosing **Resolved** closes the ticket: the app has no resting "Resolved" state.
- A status that **Counts as closed** (for example **Unresolved**, when an administrator uses it for "finished without a fix") closes the ticket silently: the person gets no email, the thread gets no "Ticket closed." entry and no satisfaction rating is asked for. It is the same from the status pill, the reply form, the list, the board and the API.
- A closed ticket can be reopened (see [Resolve, close and reopen](#resolve-close-and-reopen-a-ticket)); **Reopen** works on a ticket closed this way too.
- Every other status leaves the ticket open. A custom status may also pause the service-level clock (below), and a status marked **Parked** (usually **On Hold**) keeps the ticket out of the dashboards and the default list; see [Tickets the lists leave out](10-tickets-list-and-views.md#tickets-the-lists-leave-out).

### Change a ticket's details

Use the three-dot menu at the top right.

![The ticket menu listing Merge Ticket, Edit schedule, Add Contact, Add Asset, Add Vendor, Add Watcher, Change Department and Delete](images/service-desk/22-ticket-action-menu.png)

*Figure 6 — The ticket menu. **Summarize** is added when AI is on. **Delete** shows at Full.*

- **Add Contact**, **Add Asset**, **Add Vendor** and **Add Watcher** attach more to the ticket. A watcher is an email address, inside or outside the company, that follows the ticket.
- **Change Department** moves the ticket (and optionally a **New Contact**) and marks every existing reply **Internal**, so the new department cannot read them. The **New Contact** list loads when you pick the department; if it cannot be loaded within 15 seconds it reads "Could not load contacts - select this to retry", and selecting that line asks again. Changing the department quickly never lets an older, slower answer overwrite the list.
- **Delete** removes the ticket for good. Close it instead when in doubt.

### Service-level targets and pausing

When the department's contract or the default policy gives the ticket targets, the header shows **SLA (policy · calendar)** with two meters.

![An On Hold ticket whose resolution meter reads Paused](images/service-desk/33-sla-paused.png)

*Figure 7 — (1) The meters. (2) The status. A status that the policy lists as a pause status stops the clock.*

| Meter text | Meaning |
|---|---|
| A countdown such as **in 3h 12m** | The clock is running. The bar turns amber at 75 per cent and red at 90 per cent. |
| **Met** | Answered (**Response**) or closed (**Resolution**) in time. |
| **Breached** | The target passed. |
| **Paused** | The ticket is in a status the policy pauses on, for example **On Hold** or **Waiting on Vendor** in the demo. |
| **Outside hours** | The policy's business-hours calendar is closed right now. |

The list shows a matching **SLA ok**, **SLA paused** or **SLA breached** tag. Policies, calendars, holidays and the pause statuses are set under Administration → Ticketing; see [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md).

### Track time, tasks, contact and attachments

The side cards hold the working details.

![The Tasks and Contact cards, with Their other tickets](images/service-desk/24-ticket-tasks-contact-cards.png)

*Figure 8 — **Tasks** with a progress bar, and **Contact** with the person's other tickets.*

| Card | Use it to |
|---|---|
| **Time Entry** | Time the work. When the department has an included-issues allowance, a line such as "Remote: 0 / 10 issues used this month" shows beside it. On a closed ticket it reads "Ticket closed". |
| **Tasks** | Keep a checklist; type a task and click **Add**. A ticket template can fill it in. The three-dot menu of a task edits it or adds approvers. **Resolve** is available when every task is done. |
| **Contact** | See who asked. **Their other tickets** lists up to five more, with a **View all** link. The pencil changes the person. |
| **Attachments** | **Upload File** or **Add Outtake Form** (see below). Click a file's name, or **View** in its three-dot menu, to open it in a new tab; **Download** saves it. Photos, PDFs and video play in the tab; other types download. **Delete** shows while the ticket is open. A reply's own attachments show **Download** and **View** links under the reply. |
| **Watchers** | Shows once the ticket has watchers. |
| **Appointments**, **Technicians** | See [Book a visit and add technicians](#book-a-visit-and-add-technicians). |
| **Time Entry Log** | Lists each entry with who, when, remote or onsite, a **Labor Type** you can change, and the total. |
| **Worksheets** | Fill in a checklist form; see [Worksheets and outtake forms](#worksheets-and-outtake-forms). |
| **Live Chat** | Chat with the person while they have the ticket open in the portal. Shown when **Show Live Chat on Tickets** is on. |
| **Activity Summary** | Dates, source, first response, total time, who closed it and the person's rating. |

Only **Time Entry**, **Tasks**, **Contact** and **Attachments** stay open; click the title of any other card to unfold it. Each automatic note, such as a status change or "Ticket closed.", logs one minute of time. That counts toward the totals.

![The Time Entry Log, Live Chat and Activity Summary cards opened](images/service-desk/26-ticket-log-chat-activity-cards.png)

*Figure 9 — The folded cards opened.*

#### Tasks that need approval

A task can need a decision before it may be ticked off. Open the task's three-dot menu and choose **Add Approvers**.

![The New approver for task pop-up with Approval scope set to Internal](images/service-desk/25-task-approver-modal.png)

*Figure 10 — **Approval scope** is **Internal** (agents) or **Department** (the person's department). **Who can approve?** then offers the kinds of approver for that scope; for an internal approval you can name one **specific internal approver**.*

Until the approval is granted a shield icon marks the task and it cannot be completed. An internal approver sees a thumbs-up to approve; the approval request is emailed. A department approver gets an emailed link to a sign-in-free approval page. Because the page cannot know who clicks it, internal approvals never use that page.

A **Department** approval asks the customer to sign something off, so it has stricter rules:

- Asking for one needs **Tickets, assets & docs** at **Full** (level 3). With less, the **Department** choice is not offered.
- Before you save, the pop-up lists the people the sign-off will reach (name, email, flags, how it arrives, who last changed the contact and when) and you tick **I have checked this list**. A contact that a level-3 user has not yet opened and saved shows a red **not vetted** badge, and the sign-off is refused until one does.
- The approval is tied to the person it was addressed to. Only that person, signed in to the portal or using their own emailed link, can answer it: not the agent who asked, and not an agent account with less than level 3. If the contact's email or flags change after the ask, the answer is refused and the approval stays pending. Each recipient gets their own link.
- Closing the ticket withdraws its pending department approvals (the approvals list shows "Declined (withdrawn: ticket closed)"); reopening the ticket does not bring them back.
- While one is pending, people below level 3 cannot change the ticket's contact or department.

![The New approver pop-up with Department scope, the list of people the sign-off reaches and the confirmation box](images/service-desk/62-task-approver-department.png)

*Figure 11 — A **Department** approval. The pop-up lists who it reaches, with a red note on each contact that has not been vetted yet, and asks you to confirm the list. The pop-up is shown wider than usual so the table fits.*

### Book a visit and add technicians

1. Open **Appointments** and click **+**. Choose the **Appointment Type** (**Remote** or **Onsite**), the **Start**, the **Duration** or **End Time**, tick the technicians who go (each gets an entry) and add internal **Notes**.
2. Open **Technicians** to add helpers. The first is **Primary**.

![The Watchers, Appointments and Technicians cards filled in](images/service-desk/27-ticket-appointments-technicians-cards.png)

*Figure 12 — Two technicians booked for the same visit.*

Appointments appear in the calendar. The **Edit schedule** entry in the header menu edits the ticket's main appointment (one technician, location and notes).

### Worksheets and outtake forms

A **worksheet** is a checklist form from a worksheet template (for example **Onsite Visit Checklist**: arrival check, asset tag, type of work, work performed, a signature box). An **outtake form** is a short work summary the person signs to confirm the work was done.

1. On the **Worksheets** card, click **+** and choose a **Template**. Switch **Is Required** on when the ticket must not close until the worksheet is finalized.
2. Fill it in on the card, or follow the **Fill it out now** link shown right after you add it, which opens the worksheet's own page. **Save Worksheet** keeps your answers; **Save & Mark Complete** finalizes it. A finalized optional worksheet shows **Finalized** with **Unfinalize** until it is signed.
3. A required worksheet shows **Customer Sign Link** on its page. The person opens the link, with no sign-in, and signs.

![The Add Worksheet to Ticket pop-up with Is Required switched on](images/service-desk/28-worksheet-add-modal.png)

*Figure 13 — **Select Worksheet Template** and **Is Required** ("ticket cannot close until finalized").*

![A worksheet page with the sign link, the questions and the Save & Mark Complete button](images/service-desk/29-worksheet-fill-in.png)

*Figure 14 — (1) **Customer Sign Link** (required worksheets). (2) The questions; a red star marks required ones. (3) **Save & Mark Complete**.*

For an outtake form:

1. Choose **Add Outtake Form** under **+ New** or on the **Attachments** card. The signing pop-up opens straight away for an in-person signature: type the **Full Name**, draw the **Signature**, tick the terms box and click **Sign & Save**.
2. If the person is not there, close the pop-up. The unsigned form stays on the **Attachments** card marked **Awaiting Signature**, with buttons to sign in person, open it and delete it.
3. Open the form to write **Tech Notes / Work Summary** (shown on the form) and click **Save Notes**. **Email Link to <address>** sends the person a signing link; without an email address on the ticket you get **Copy Link** instead.

![The Attachments card with an outtake form awaiting signature](images/service-desk/30-outtake-on-ticket.png)

*Figure 15 — The **Attachments** card. (1) **Add Outtake Form**. (2) Sign in person. (3) Open the form.*

![The outtake form page with the signing link, the Email Link button, Sign In-Person and the tech notes](images/service-desk/31-outtake-form-page.png)

*Figure 16 — (1) The form is awaiting signature. (2) **Email Link to …**. (3) **Sign In-Person**. (4) **Tech Notes / Work Summary**.*

![The Sign Outtake Form pop-up with a drawn signature](images/service-desk/32-outtake-sign-modal.png)

*Figure 17 — Signing in person. Nothing is saved until **Sign & Save**.*

> **Note**
> An unsigned outtake form or an unfinished required worksheet stops the **Resolve** button, with a message such as "Cannot resolve ticket — there is an unsigned outtake form. Have the customer sign it first." The status pill and the list's status pills do not make this check, so choosing **Closed** there closes the ticket anyway. The in-person signing pop-up links the **Terms & Conditions link** from Administration → Ticketing when one is set.

### Merge duplicate tickets

1. Open the duplicate and choose **Merge Ticket** in the three-dot menu.
2. Pick the ticket to keep in **Ticket number to merge this ticket into** and enter a **Reason for merge**.
3. Tick **Move notes & replies to the new parent ticket** to carry the conversation across.
4. Click **Merge**.

![The Merge and Close pop-up](images/service-desk/34-ticket-merge-modal.png)

*Figure 18 — The duplicate is closed when you merge.*

The duplicate is closed and shows **Merged** in the list. Both tickets get a system note. To merge from the list, tick the tickets and use **Merge** in **Bulk Action**.

### Resolve, close and reopen a ticket

1. Click **Resolve** and confirm. The ticket becomes **Closed**, a system note "Ticket closed." is added, and the person is emailed a resolution notice with the rating faces (needs a mail server).
2. To send a closing message of your own, reply with the status **Resolved** instead.
3. To reopen, click **Reopen** on the closed ticket. The status returns to **Open**. **Schedule Reopen** picks a date and time instead; the button then reads **Reopen Scheduled** and the scheduler reopens the ticket then, with a system note.

![A closed ticket with Reopen and Schedule Reopen, and the Activity Summary showing the rating](images/service-desk/35-closed-ticket.png)

*Figure 19 — A closed ticket. (1) **Reopen**. (2) **Schedule Reopen**. (3) **Activity Summary** with the person's rating.*

The person rates from the email or the portal. A rating at or below the low-rating threshold reopens the ticket with an internal note. Ratings are reviewed in [CSAT Ratings](13-problems-changes-and-csat.md#csat-ratings).

### What the person sees

Emails about a ticket carry a link to a page that needs no sign-in. It shows the subject, the status and priority, the details and every entry that is not an **Internal** note, and then either the rating faces, a thank-you with the rating and an optional comment, or, on a closed ticket, **Reopen ticket**. The person replies by email or signs in to the portal.

![The sign-in-free ticket page showing a closed ticket, the rating and the replies](images/service-desk/36-guest-ticket-view.png)

*Figure 20 — The sign-in-free page for a rated ticket. If the person rates 4 or 5 and a Google review link is set under Administration → Ticketing, the page also offers a review button.*

## Reference

### Statuses

| Status | Meaning | How a ticket gets there |
|---|---|---|
| **New** | Nobody has picked it up. | Creation, or **Default Status** in Administration → Ticketing. |
| **Open** | Being worked. | Assigning a **New** ticket; an answer from the person; **Reopen**; a scheduled reopen; a low CSAT rating; choosing it. |
| **On Hold** | Waiting. | Choosing it, or a catalog request held for approval. The SLA clock pauses only if the policy lists it. Administrators can mark it **Parked**, which hides its tickets from the dashboards and the default list. |
| **Resolved** | A trigger, not a resting state. | Choosing it closes the ticket. |
| **Unresolved** | An open status with no special behaviour, unless an administrator ticks **Counts as closed** on it: the ticket is then treated as closed (silently, with no email, entry or rating request). | Choosing it. Administrators can rename, reorder or switch it off. |
| **Closed** | Finished. Resolved and closed dates are stamped. | **Resolve**, choosing **Resolved** or **Closed**, or merging. |
| Custom | Added under Administration → Ticketing, such as **Waiting on Vendor** in the demo. It can be marked **Parked** or **Counts as closed**. | Choosing it. |

Only a closed ticket can be reopened (this includes a ticket in a status that counts as closed). Reopening clears the resolved and closed dates.

### Entry types

| Label | What it is |
|---|---|
| **Initial Issue** | The original request. |
| **Internal Note** | Agents only. |
| **Email Sent** | A public reply that was set to email. It also shows when no mail server is set up, so check the mail queue before trusting it. |
| **Public Note** | Visible to the person, not emailed. |
| **Department Reply** | From the person. |
| **System Note** | Written by the app, such as a reassignment or "Ticket closed." |
| **Automation Note**, **RMM Alert Note** | From automation rules and endpoint monitoring. |
| **Labor Note** | Time with no text. |

### Emails

| When | To | Needs |
|---|---|---|
| Ticket created on the form | Person and watchers | Mail server |
| **Public + Email** reply | Person and watchers | Mail server |
| **Resolve** button, or a **Resolved** reply set to email | Person | Mail server |
| Outtake **Email Link** | Person | Mail server and an email address on the person |

Email is queued and sent by the scheduler, so nothing leaves without it. **Example data, not a live connection:** the demo has no mail server, so these were read from the code and not sent (**UNVERIFIED LIVE**).

## Tips and good practice

- Prefer **Internal** when unsure; you can always follow with a public reply.
- Use a **Public Note** for things the person should see in the portal but that do not need an email.
- Log time as you go; the totals feed the reports.
- Use a status that pauses the clock (**On Hold**, **Waiting on Vendor**) when the ball is in someone else's court, so the service-level meter stays honest. Parking a status hides its tickets but does not pause the clock.
- Merge rather than delete duplicates, so history is kept.
- Add a required worksheet or an outtake form for site work that the person should sign off.

## Related guides

- [The Ticket List and Ticket Views](10-tickets-list-and-views.md)
- [Recurring Tickets, the Request Catalog and Approvals](12-recurring-requests-catalog-and-approvals.md)
- [Problems, Changes and CSAT](13-problems-changes-and-csat.md)
- [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md)
- [Employee portal for employees](70-employee-portal-for-employees.md)
