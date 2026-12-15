# Portal for Leads: HR Requests and Approvals

People who lead others get more from the employee portal than ordinary employees do. A **manager** (anyone who has people reporting to them) can approve requests from their team and, when IT allows it, ask for a new hire to be onboarded or ask HR to start an offboarding or a role change. A department's **primary contact** and anyone with the **Technical** role (together called **department administrators** in this chapter) also see the whole department's tickets and equipment and a list of things that need attention.

This chapter covers those extra pages. The pages every employee has are in [The Employee Portal for Employees](70-employee-portal-for-employees.md). How IT switches the features on is in [Portal administration](72-portal-administration.md).

| | |
|---|---|
| **Where to find it** | The portal menu (**My approvals**, **Request onboarding**, **HR requests**, **IT resources**). On the IT side, **Service Desk → HR requests** (`/agent/hr_requests.php`). |
| **Who can use it** | Portal: managers and department administrators, as listed below. IT side: agents with **Departments** (module name *Departments*) at **Modify** or higher, within the departments they may access, and administrators. |
| **Turn it on** | **Administration → Settings → Employee portal**: **Allow onboarding requests from the portal** and **Allow HR requests from the portal**. Both are off by default. Onboarding and offboarding also need **Use workflows for onboarding and offboarding** (**Administration → Employee Workflow Templates**), which is **off by default**: see [Onboarding and offboarding as tickets](#onboarding-and-offboarding-as-tickets-the-default). |

**New in 26.10.84 to 26.10.91.** Onboarding and offboarding are **tickets by default**. Until an administrator turns on **Use workflows for onboarding and offboarding**, **Request onboarding** and the onboarding and offboarding choices on **HR requests** are hidden, and managers report a hire or a leaver with the **New hire** and **Leaver** requests under **Request service**. A role change is unaffected.

**New in 26.10.** **HR requests** (portal and the Service Desk queue), **Request onboarding**, **My approvals** and **Waiting on me**, and employee-style Home sections for department administrators.

## What it's for

- Approving or rejecting catalog requests that your team members make and that name you as approver.
- Asking IT or HR to prepare for a new starter, or to run an offboarding or role-change workflow, without sending an email.
- Seeing everything open in your department and the contracts, certificates, domains and warranties that are about to run out.

## Onboarding and offboarding as tickets (the default)

A switch under **Administration → Employee Workflow Templates**, **Use workflows for onboarding and offboarding**, decides how a hire and a leaver reach IT. It is **off** on a new or upgraded installation.

| | Off (default) | On |
|---|---|---|
| **Request service** | Has **New hire** and **Leaver** tiles. Each opens a short form (name, email, start date or last working day, manager, equipment, notes) and creates a ticket for IT. Anyone in the department can use them. | The same tiles are still there unless IT removed them. |
| **Request onboarding** (menu) | Hidden. | Shown to managers and department administrators when **Allow onboarding requests from the portal** is on. |
| **HR requests** | Offers **Role change** only. | Offers **Onboarding (new hire)**, **Offboarding (leaver)** and **Role change**. |
| Agents | Onboarding and offboarding templates cannot be started (contact page, **Start workflow**, event rules, HR request approval). Role change and transfer workflows still start. | Everything starts as before. |

Turning the switch on or off does not touch workflows that are already running or the templates themselves. Edit the **New hire** and **Leaver** wording and questions under **Administration → Templates → Service catalog**.

## Who sees what

Three kinds of person are involved. One person can be more than one.

| You are... | How the portal knows | Extra menu items |
|---|---|---|
| **Manager** | Somebody has you as their **Manager** on their People record (or you were named as approver on a request) | **My approvals** (once you are an approver), **Request onboarding** and **HR requests** (when IT has switched those on) |
| **Primary contact** | The **Primary Contact** tick on your record | **IT resources**, plus Request onboarding and HR requests when on |
| **Technical contact** | The **Technical** role on your record | Same as primary contact |

Everyone else sees none of these. An ordinary employee who opens one of the IT resources pages (for example from a saved link) is sent back to Home with a message such as "Contacts is only available to your department's primary or technical contacts".

## A quick tour

### A manager's Home page

Aisha Rahman is a Production Supervisor with three people reporting to her. Her menu shows three items an employee does not have, and her Home page shows **Waiting on me**.

![A manager's Home page with My approvals, Request onboarding and HR requests in the menu and the Waiting on me card marked](images/portal/20-manager-home.png)

*Figure 1 — A manager's Home page. (1) My approvals; (2) Request onboarding; (3) HR requests; (4) Waiting on me, with one line for each request waiting for her decision.*

The long menu can run past the right edge of a narrow desktop window, hiding your name and the sign-out menu. Zoom out the browser or maximise the window if that happens.

### A department administrator's Home page

Carlos Mendoza is the Plant Manager and the Production department's primary contact. His Home page opens with three counters, then **Recent tickets** and **Your assigned assets**. The employee sections follow, then **Needs attention** and **Quick links** with extra tiles (Assets, Domains, Documents, Contacts).

![A department administrator's Home page with counters, the Needs attention list and the IT resources menu marked](images/portal/25-lead-home.png)

*Figure 2 — A department administrator's Home page. (1) Counters for open tickets, items needing attention and assigned assets; (2) Needs attention; (3) the IT resources menu.*

**Needs attention** lists domains, certificates, licenses and equipment warranties in your department that expire within 45 days or have already expired, each marked **Expiring soon** or **Expired**. It covers the whole department, not only your own devices.

## Common tasks

### Approve a request from your team

Some catalog requests wait for an approval before IT starts work (the **Request a software license** item in the demo). When the approver is "the requester's manager", it is you.

1. A line appears under **Waiting on me** on Home, a notification arrives (see **Notifications**), and the **My approvals** menu item appears.
2. Select **My approvals**. Each request is a card: its name with a **Risk** badge when IT rated it (1), who asked, when, the ticket number (2), and the answers they gave to the request's questions.
3. Type a **Comment** (3). It is required if you reject.
4. Select **Approve** (4) or **Reject** (5).

![My approvals with the request, the answers, the comment box and the Approve and Reject buttons marked](images/portal/21-my-approvals.png)

*Figure 3 — My approvals.*

Approving releases the ticket to IT. Rejecting closes it with your comment, and the person who asked is told. A request moves on to the next approval step, if the request has more than one. You can only decide requests that were assigned to you; if the request has no manager on file it goes to an administrator instead. Approvers who are out of office can have a delegate; that is set up on the IT side (see [Recurring requests, catalog and approvals](12-recurring-requests-catalog-and-approvals.md)).

### Ask for a new hire to be onboarded

This page, **Request onboarding**, appears for managers and department administrators when **Allow onboarding requests from the portal** is on **and** onboarding and offboarding use workflows (see [above](#onboarding-and-offboarding-as-tickets-the-default)). It creates the new person straight away and starts their checklist. With workflows off, use **Request service → New hire** instead; it opens a ticket for IT and creates no person record.

1. Select **Request onboarding**.
2. Enter **Full name** (1) and **Email, personal or work**. The email can be a personal one until the new hire has a company address.
3. Choose the **Start date** (2). It must be between 30 days ago and one year ahead.
4. Choose the **Manager** (3). A manager can only name themselves; a department administrator can pick anyone in the department.
5. Add a **Role / title** and **Notes** (equipment, access, anything IT should know).
6. Select **Request onboarding** (4).

![The Request onboarding form with name, start date, manager and the button marked](images/portal/22-onboarding-request.png)

*Figure 4 — Request onboarding.*

What happens next depends on **Onboarding workflow to start** under **Administration → Settings → Employee portal**:

- With a workflow chosen, the new hire's record is created in **your own department** with the status **Pre-hire** and the checklist starts. The message says "Onboarding requested. Their checklist has started."
- With **None**, a ticket with the details is opened instead ("Onboarding requested. The IT team has a ticket for it.").
- If the same email is already a pre-hire in your department, nothing is duplicated ("Onboarding was already requested for this person"). If an active person already has the email, you are told so.

Unlike the HR request below, this page does **not** wait for an HR decision. Use **HR requests** when your company wants HR to approve first.

### Ask HR to start a workflow

**HR requests** is for onboarding (new hire), offboarding (leaver) and role changes. With workflows for onboarding and offboarding switched off, only **Role change** is offered. Every request waits for an agent to approve it; nothing starts and nobody's record changes until then.

1. Select **HR requests**.
2. In **What do you need?** (1) choose **Onboarding (new hire)**, **Offboarding (leaver)** or **Role change**.
3. For onboarding, fill in the same fields as on Request onboarding. For the other two, choose the **Person** (2) from your team (a manager sees their direct reports; a department administrator sees everyone active in the department except themselves) and the date: **Last working day** or **Effective date**. For a role change, type the **New job title** (3); it must differ from the current one.
4. Add **Notes** if useful and select **Send to HR** (4).

![The HR request form set to Role change, with the type, person, new job title and Send to HR marked](images/portal/23-hr-request-form.png)

*Figure 5 — Asking HR for a role change. The list below the form is your own requests.*

Dates must be within 30 days back and one year ahead. A repeat of a still-pending request for the same person (or the same new hire email) is not stored twice.

Under the form, **My HR requests** lists what you asked for, with a status:

| Status shown | Meaning |
|---|---|
| **Waiting for HR** | Pending. You can **Withdraw** it. |
| **Approved, started** | An agent approved it and the workflow has started. |
| **Rejected** | An agent said no and gave a reason, which is shown under the status. |
| **Withdrawn** | You withdrew it. |

![My HR requests with the table and the Withdraw button marked](images/portal/24-hr-requests-list.png)

*Figure 6 — My HR requests. (1) The list; (2) Withdraw.*

### Decide an HR request (IT and HR staff)

Agents see requests under **Service Desk → HR requests** (module **Departments**, level **Modify** or higher, and only for departments they may access; administrators always can). The page has filters **Pending**, **Approved**, **Rejected** and **Withdrawn** (1). Each request is a card (2) showing the department, who asked, the details they gave, and:

- **Workflow to start**: the active template of the matching type (onboarding, offboarding or role change). You must choose one to approve. If no template of that type exists, create one first under **Administration → Employee Workflow Templates**.
- **Note**: required to reject (the requester sees it), optional to approve.
- **Approve** starts the workflow, with the same code as every other workflow start. **Reject** starts nothing.

![The HR requests queue with the status filter and a request card marked](images/portal/30-hr-requests-queue.png)

*Figure 7 — Service Desk → HR requests. (1) Status filter; (2) a pending request with its template list, note and buttons. Example data.*

Approving an onboarding request creates the pre-hire person and starts the chosen workflow. Approving an offboarding request records the last working day on the person and starts the workflow. A role-change request starts the workflow and adds the requested new title to its notes; **the person's job title is not changed automatically**, HR does that. Every submit, approve, reject and withdraw is written to the audit log, and the agents who can decide are notified when a request arrives. See [People import, workflows and the org chart](23-people-import-lifecycle-workflows-and-org-chart.md) for the templates themselves.

### Look at IT resources (department administrators)

Primary and technical contacts get an **IT resources** menu (it needs **Show IT Documentation** to be on).

![The IT resources menu open, listing Contacts, Assets, Contracts and Docs, Support Allowance, Documents, Domains, Certificates and All tickets](images/portal/26-it-resources-menu.png)

*Figure 8 — The IT resources menu. (1) The menu; (2) its pages.*

- **All tickets** lists every ticket in the department with who raised it and a status filter. You can open, reply to, resolve and close any of them.

  ![All Company Tickets for the Production department](images/portal/27-all-tickets.png)

  *Figure 9 — All Company Tickets.*

- **Assets** lists every asset recorded for the department. **Mine** and **All in my department** (1) switch between your own device cards and the table (2), which shows type, model, serial, who has it, purchase and warranty dates, status and a **Report a problem** button on your own devices.

  ![The department Assets table](images/portal/28-department-assets.png)

  *Figure 10 — Assets for the department.*

- **Documents** lists the documents IT has made visible to the department. You can read them, create one (**Create New Document**) or upload a file (**Upload File**).
- **Domains** and **Certificates** list expiry dates with a status pill.
- **Contracts & Docs** and **Support Allowance** show contract and included-hours information. They are not covered in this guide.

### Add a colleague to the portal

1. Open **IT resources → Contacts**. It lists everyone in the department with a role label (**Primary contact**, **Team member**).
2. Select **New Contact**.
3. Enter **Name** and **Email**. Tick **Technical** only if the person should also get the IT resources menu. A **Billing** tick is also shown, but billing is not part of this edition and it has no effect you will see.
4. Under **Portal authentication** choose **No portal access**, **Local (Email and password)**, or **Azure (Microsoft 365)** (offered only when IT has set up Microsoft sign-in).
5. Select **Add**.

![The department Contacts page with New Contact and the Edit buttons](images/portal/29-contacts.png)

*Figure 11 — Contacts. The primary contact and you yourself show "Managed by IT" instead of an Edit button.*

A colleague added with a local login has no usable password until it is set: they must use **Forgot password?** (this needs outgoing mail) or ask IT to set one on the person's record.

## Reference

### Requests that managers can raise from the portal

| Page | Needs setting | Who may use it | Waits for approval? | Result |
|---|---|---|---|---|
| **Request onboarding** | **Allow onboarding requests from the portal** and **Use workflows for onboarding and offboarding** | Managers, department administrators | No | Pre-hire person in your department, plus checklist (or a ticket if no workflow is chosen) |
| **HR requests** → Onboarding | **Allow HR requests from the portal** and **Use workflows for onboarding and offboarding** | Managers, department administrators | Yes, by an HR agent | Same, after approval |
| **HR requests** → Offboarding | Same two settings as Onboarding | Same (manager: direct reports only) | Yes | Workflow started after approval |
| **HR requests** → Role change | **Allow HR requests from the portal** | Same | Yes | Workflow started after approval |
| **Request service** → New hire, Leaver | None (catalog items) | Everyone with a portal login | No | A ticket for IT |
| **My approvals** | None (the catalog item must have an approval step) | Whoever is named approver, usually the requester's manager | n/a | Ticket released or closed |

Request onboarding and HR requests are not available in an administrator's portal preview.

### Permissions on the IT side

| Task | Module | Level |
|---|---|---|
| See and decide HR requests | Departments | Modify (2) |
| Switch the two settings and the workflows switch on | Administration | Administrator |
| Approve a request on a user's behalf | Tickets / catalog approvals | See [Recurring requests, catalog and approvals](12-recurring-requests-catalog-and-approvals.md) |

## Tips and good practice

- Use **HR requests** when HR must approve first; use **Request onboarding** when managers can be trusted to start a new hire's checklist themselves. Do not turn on both unless you want both paths.
- Give managers a short note when you reject: the requester sees it.
- Keep the **Technical** role to people who really need the IT resources menu.
- Check **Needs attention** weekly: expired certificates and domains are the usual surprises.
- Make sure each person's **Manager** is set on their People record. Without it, manager approvals fall back to administrators and the manager sees nothing.

## Related guides

- [The Employee Portal for Employees](70-employee-portal-for-employees.md)
- [Portal administration](72-portal-administration.md)
- [Recurring requests, catalog and approvals](12-recurring-requests-catalog-and-approvals.md)
- [People import, workflows and the org chart](23-people-import-lifecycle-workflows-and-org-chart.md)
