# Portal Administration

This chapter is for the administrators and IT staff who set the employee portal up and look after it: switching it on, giving people logins, choosing what the Home page shows, writing announcements, turning on onboarding and HR requests, and checking what a department sees. Employees and managers should read [The Employee Portal for Employees](70-employee-portal-for-employees.md) and [Portal for leads](71-portal-for-leads-hr-requests-and-approvals.md).

| | |
|---|---|
| **Where to find it** | **Administration → Settings**: **Modules**, **Employee portal**, **Portal announcements**, **Portal preview**, **Identity provider**. On a person: **People → Edit → Access**. **Administration → Users → Department logins**. |
| **Who can use it** | Administrators (the Administration area needs the *Administration* module). Giving a person access needs **Departments: Modify**. HR requests are decided with **Departments: Modify**. |
| **Turn it on** | **Administration → Settings → Modules → Enable Department Portal**. |

**New in 26.10.84 to 26.10.91.** Onboarding and offboarding are **tickets by default**: a new switch, **Use workflows for onboarding and offboarding** under **Administration → Employee Workflow Templates**, is off until you turn it on, and while it is off the portal hides **Request onboarding** and the onboarding and offboarding HR request types and offers **New hire** and **Leaver** under **Request service** instead. A new ticket in the portal starts on your **Default Category** (**Administration → Ticketing**) or, when none is set, on a ticket category named **Remote** if you have one. The words "Raise a ticket" became **Submit a ticket**.

**New in 26.10.** The **Employee portal** settings tile (Home page sections, onboarding requests, HR requests), **Portal announcements**, the notification feed, and the redesigned preview. The portal's internal name is still *Department Portal* in several places: it is one portal, with each person seeing their own department.

## What it's for

- Letting employees get help without email, and see their own devices and requests.
- Telling everyone (or one department) about planned work with announcements.
- Letting managers start onboarding or ask HR for workflows, with HR in control.
- Checking, before and after a rollout, exactly what a department sees.

## A quick tour

The four Settings tiles that control the portal sit under **Access & communication**. They appear only while the portal is switched on.

![The Settings page with Identity provider, Employee portal, Portal announcements and Portal preview marked](images/portal/41-settings-tiles.png)

*Figure 1 — Settings tiles. (1) Identity provider; (2) Employee portal; (3) Portal announcements; (4) Portal preview.*

## Common tasks

### Switch the portal on

1. Go to **Administration → Settings → Modules**.
2. Turn on **Enable Department Portal** (1) and select **Save**.

![Settings, Modules with the Enable Department Portal switch marked](images/portal/40-modules-toggle.png)

*Figure 2 — The switch that controls the whole portal.*

Switching it off stops new sign-ins and hides the **Department Portal** field on the People form. Pages do not re-check the switch, so someone who is already signed in may keep working until their session ends. Other module switches change what the portal offers: **Show Knowledge Base** (Knowledge Base menu and help articles), **Show Training (LMS)** (Training menu and button), **Show Live Chat on Tickets** (chat panel on tickets), **Show IT Documentation** (the IT resources menu for primary and technical contacts) and **Show Quality** (the Quality menu, for departments enabled for it).

### Give a person a portal login

1. Open **People**, find the person and choose **Edit** from the row's actions menu.
2. Open the **Access** tab.
3. Set **Department Portal** (1):
   - **No Access**: the person cannot sign in.
   - **Using Set Password**: the person signs in with their email address and a password you set. Type it in **Password**, or select **?** to generate one.
   - **Using Azure Credentials**: the person signs in with Microsoft. This needs an identity provider (below).
4. Tick **Send user e-mail with login details?** to email the login. This needs outgoing mail, and is offered only when you edit a person.
5. Tick **Technical** (2) if the person should also see the IT resources menu. The **Primary Contact** tick is on the **Details** tab.
6. Select **Save**.

![The Edit Contact pop-up on the Access tab with Department Portal and Technical marked](images/portal/46-people-portal-access.png)

*Figure 3 — The Access tab of a person's form.*

The roles matter: the **Primary Contact** tick and the **Technical** role make a person a department administrator in the portal; a person with people reporting to them (set by the **Manager** field on each person) is a manager. In the People list a small blue user icon marks people who have a login. Archiving a person also archives their login; **No Access** stops sign-in but keeps the login record. The Access tab also shows **Billing** (receives invoices), which is not used in this edition.

### Department logins with a portal role

**Administration → Users**, then the **Department logins** button at the top (the other is **Technicians**), lists portal logins that have a role. **New Department Login** creates one.

![Department logins list with New Department Login and the Include other portal logins button marked](images/portal/47-department-logins.png)

*Figure 4 — Department logins. (1) New Department Login; (2) Include other portal logins; (3) the list with Role, Team size, Status and Last Login.*

The edit form adds three things the People form does not have:

- **Role.** **Standard** sees only their own training; **Supervisor** also sees the people who have them as **Manager**; **Manager** sees the whole department's training. The list shows only Supervisors and Managers until you select **Include other portal logins**. Team shows how many people name the person as their Manager (a Supervisor with 0 is flagged).
- **Agent module access.** Optional. A role from **Administration → Roles** lets the login open those agent pages. A role with Training opens the full training module from **Manage training**; another role adds an **(agent workspace)** link under the person's name.
- **Two-Factor Authentication.** **Require 2FA** makes the person set it up at the next sign-in. Until then the portal only lets them reach **Profile**.

Details and the security rules for logins are in [Users, roles and department logins](80-users-roles-and-department-logins.md).

### Choose what the Home page shows

Go to **Administration → Settings → Employee portal**. Under **Home page sections** a switch for each block controls what an employee sees: **My open requests**, **Waiting on me**, **My devices**, **My onboarding / offboarding checklist**, **My training due**, **Request something (search, popular, recent)**, **Announcements** and **Help articles (popular and recently updated)**. Every section is read-only and shows only that person's own data. Department administrators keep their original Home page (counters, Recent tickets, Needs attention) and get the switched-on sections below it.

![Employee portal settings with the section switches, the onboarding switch and template, the HR switch and Save marked](images/portal/42-portal-settings.png)

*Figure 5 — Employee portal settings. (1) Section switches; (2) Allow onboarding requests; (3) Onboarding workflow to start; (4) Allow HR requests; (5) Save.*

Select **Save** (5). If the page says "Apply the database update before changing these settings", run the database update first (**Administration → Maintenance → Update**).

### Turn on onboarding and HR requests

Both are off by default. They are meant for managers and department administrators and are described in [Portal for leads](71-portal-for-leads-hr-requests-and-approvals.md).

**First decide how hires and leavers reach IT.** Go to **Administration → Employee Workflow Templates** and look at **Use workflows for onboarding and offboarding** (administrators only).

- **Off (the default, recommended):** a hire or a leaver is a ticket. Employees and managers use **Request service → New hire** and **Leaver**. **Request onboarding** is hidden even when its portal switch below is on, **HR requests** offers **Role change** only, and onboarding and offboarding templates cannot be started by anyone. Edit the two requests (wording, questions, priority) under **Administration → Templates → Service catalog**.
- **On:** the two settings below work as described, and onboarding and offboarding workflows start from the contact page, **Service Desk → Workflows**, event rules and approved HR requests.

Role change and transfer workflows work either way. Switching does not touch workflows already running.

- **Allow onboarding requests from the portal** (2): managers get **Request onboarding**. Under **Onboarding workflow to start** (3) pick an active onboarding template, or **None: open a ticket with the details instead**. The new hire's record is created as a pre-hire in the requester's own department. If the template has a manager approval task it waits for the new hire's manager as usual.
- **Allow HR requests from the portal** (4): managers get **HR requests**. Every request waits in **Service Desk → HR requests** for an agent with **Departments: Modify**; nothing starts until it is approved. Switching this on or off is written to the audit log (`settings.portal_hr_requests_changed`). The switch is greyed out until the database update has been applied.

You need at least one active workflow template of the right type (**Administration → Employee Workflow Templates**) before HR can approve a request.

### Write an announcement

Announcements are short plain-text notices at the top of the employee Home page. They also appear in each employee's **Notifications**.

1. Go to **Administration → Settings → Portal announcements** (or **Announcements** on the Employee portal page).
2. Type a **Title** (up to 200 characters) and the **Text** (up to 4,000 characters). Plain text only; line breaks are kept.
3. Choose **Importance** (1): **Information**, **Important** or **Urgent**. Urgent is shown in red and read out as an alert.
4. Choose **Who sees it** (2): **All departments** or one department.
5. Optionally set **Publish at** (3, blank means now) and **Expires at** (blank means never). The expiry must be after the publish time.
6. Turn on **Pin to the top** (4) to keep it above others. Otherwise announcements sort by importance, then newest.
7. Select **Publish** (5).

![The announcements form and the list of all announcements with their states](images/portal/43-announcements-form.png)

*Figure 6 — Portal announcements. The list below the form shows each announcement's audience, importance and State.*

The **State** column says **Live**, **Scheduled** (publish time is in the future) or **Expired**. **Edit** opens the notice in the form; **Remove** (after a confirmation) hides it from employees. Employees see at most four on Home; in Notifications, notices older than 30 days drop away unless pinned.

### Look at the portal as a department sees it

Administrators can open a read-only preview of any department's portal. Nothing can be changed while previewing, entering and leaving are written to the audit log, and a preview closes by itself after 12 hours.

1. Go to **Administration → Settings → Portal preview**. You can also use **View Department Portal** in a department's menu.
2. Find the department and select **View portal** (2). **Portal logins** shows how many people in it can sign in; the **Portal Enabled** badge (1) shows the module switch is on.
3. Select **Exit preview** on the orange banner when you have finished.

![The Portal Preview list with the Portal Enabled badge and a View portal button marked](images/portal/44-portal-preview-list.png)

*Figure 7 — Portal Preview.*

![A portal preview with the orange read-only banner](images/portal/45-preview-banner.png)

*Figure 8 — A preview. (1) The banner; (2) Exit preview.*

A preview has no employee behind it: it shows the department's menu and layout but not one person's tickets, devices, notifications, **Request onboarding** or **HR requests**. Use it to check layout and menus, not one person's data. Preview pages carry "[PREVIEW]" in the browser tab title.

### Sign-in options and Microsoft or company single sign-on

**Administration → Settings → Identity provider** sets up what the sign-in page offers.

![The Identity provider page with Microsoft Entra and OpenID Connect sections](images/portal/48-identity-provider.png)

*Figure 9 — Identity provider. The values shown are placeholders, not a live connection.*

- **Department Portal SSO via Microsoft Entra**: enter the **MS Entra OAuth App (Client) ID** and **Secret**. The sign-in page then shows **Login with Microsoft Entra**. The person's email address must match their Microsoft sign-in name and their **Department Portal** setting must be **Using Azure Credentials**.
- **OpenID Connect for Department Portal**: **Enable company SSO sign-in** adds **Login with company SSO**. Options let you link logins by email on first sign-in and require the provider to confirm the email is verified. (Agents can use it too if you tick **Let agents sign in with company SSO**.)
- With the Odoo integration set up, **Login with Odoo** also appears.
- **Forgot password?** appears only when outgoing mail is configured; the link lets a password-login person choose a new one. Without mail, set a new password on the person's Access tab.

These sign-in methods need a real identity provider or mail server and were **UNVERIFIED LIVE** in the guide's sandbox. The setup in full is in [Sign-in security and single sign-on](81-sign-in-security-and-single-sign-on.md).

### What else you control

| Task | Where |
|---|---|
| Add a link to the portal menu, such as an intranet page | **Administration → Tags & categories → Custom links**, **New Link**, with **Location** set to **Department Portal Nav** |
| Change the request tiles employees see | **Administration → Templates → Service catalog** |
| Publish a Knowledge Base article to employees | Set **Visible to Department Portal** to **Yes** on the article. Internal-only articles stay hidden |
| Publish a document to a department's leads | On the document, open **Portal Collaboration** and make it visible |
| Turn ticket ratings on or off | **Administration → Settings → Ticketing → Enable CSAT ratings** |
| Quality menu and Open Quality system tile | See [Quality module and single sign-on provider](83-quality-module-and-sso-provider.md) |

## Reference

### Where employees' Home page items come from

| Home item | Source |
|---|---|
| My open requests | The person's own tickets that are not closed (department-scoped) |
| Waiting on me | Catalog approvals assigned to the person |
| My devices | Assets assigned to the person; operating system and last seen from the endpoint agent or RMM link, whichever is newer |
| My onboarding checklist | The person's most relevant onboarding or offboarding workflow run (manual and approval tasks only) |
| Announcements | **Portal announcements** that are live for All departments or their department |
| Help articles | Popular this month (reads in the last 30 days) and New and updated, from articles visible to the portal |
| Notifications | Announcements, replies, closures, approvals, due checklist tasks and device warranties, last 30 days |

### Announcement fields

| Field | Limit or choices |
|---|---|
| Title | Required, 200 characters |
| Text | Required, 4,000 characters, plain text |
| Importance | Information, Important, Urgent |
| Who sees it | All departments, or one department |
| Publish at / Expires at | Optional; expiry after publish |
| Pin to the top | On or off |

### Employee API

The portal also has a small employee API for a mobile view (`portal_auth`, `portal_home`, `portal_devices`, `portal_checklist`, `portal_announcements`, `portal_notifications`). It uses its own tokens. It is outside this guide's scope and was **UNVERIFIED LIVE**; see [API reference guide](111-api-reference-guide.md).

## Tips and good practice

- Turn on outgoing mail before you roll the portal out; otherwise there is no **Forgot password?** link and no login emails.
- Use **Portal preview** after any change to switches, custom links or the request catalog.
- Keep announcements short, and use **Urgent** sparingly so it keeps its meaning.
- Make sure every person's **Manager** is set: it drives manager approvals, HR requests and Supervisor training views.
- Keep the **Technical** role to people who really need the IT resources menu, and check a document's portal visibility before you upload anything sensitive.

## Related guides

- [The Employee Portal for Employees](70-employee-portal-for-employees.md)
- [Portal for leads: HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md)
- [Users, roles and department logins](80-users-roles-and-department-logins.md)
- [Sign-in security and single sign-on](81-sign-in-security-and-single-sign-on.md)
- [Settings reference](90-settings-reference.md)
