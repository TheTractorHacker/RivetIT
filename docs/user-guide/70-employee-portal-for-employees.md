# The Employee Portal for Employees

The employee portal is the web site where people at your company ask IT for help. You sign in, see your own open requests and devices on one page, search for a quick answer, submit a ticket, ask for common things such as a new laptop, and read what IT has announced. It has its own look, follows the colour theme your administrator chose, and never shows you the screens IT staff use.

This chapter is for **employees**. If you manage people, also read [Portal for leads: HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md). If you switch the portal on and look after it, read [Portal administration](72-portal-administration.md).

| | |
|---|---|
| **Where to find it** | Sign in at your company's RivetIT address (the same page IT staff use). The portal opens at `/client/index.php`. |
| **Who can use it** | Anyone IT has given a portal login (a **Department Portal** setting on their record). No RivetIT role or permission module is needed. |
| **Turn it on** | An administrator: **Administration → Settings → Modules → Enable Department Portal**. See [Portal administration](72-portal-administration.md). |

**New in 26.10.84 to 26.10.91.** "Raise a ticket" is now **Submit a ticket** everywhere in the portal (the help box button, the form heading **Submit a new ticket** and the button **Submit ticket**). A new ticket starts on IT's default category, or on the category named **Remote** when your company has one. **View** on a ticket attachment now opens photos, PDFs and videos in a new tab. **New hire** and **Leaver** requests may appear under **Request service** (see below).

**New in 26.10.** The Home page is now built around you: a **How can we help?** box that suggests answers before you submit a ticket, **My open requests**, **My devices** with live status, **Waiting on me** for managers, an onboarding checklist, announcements from IT, a **Notifications** feed with an unread badge, popular **Help articles**, a **My devices** page, and a layout that stacks into cards on a phone.

## What it's for

- Getting help quickly: search first, submit a ticket only if you still need IT.
- Following your own tickets and answering IT without email.
- Asking for standard things (software, equipment, access) from a menu, with an approval step when the item needs one.
- Seeing which devices are assigned to you and when each was last seen.
- Reading company notices and your own notifications in one place.
- Changing your password and setting up two-factor authentication.

## Signing in

Employees and IT staff share one sign-in page. Type your work email address (1) and your password (2), then select **Sign In** (3). The portal opens on **Home**.

![The sign-in page with the email box marked 1, the password box marked 2 and the Sign In button marked 3](images/portal/01-sign-in.png)

*Figure 1 — The sign-in page.*

- If the same email address belongs to both an IT staff account and a portal login, the page asks whether to **Log in as Agent** or **Log in as Department**. Choose **Log in as Department** for the portal.
- If two-factor authentication is on for your login, the page then asks for the 6 digit code from your authenticator app.
- Under the form you may also see **Forgot password?**, **Login with Microsoft Entra**, **Login with company SSO** or **Login with Odoo**. Which ones appear depends on how IT set things up. These single sign-on buttons are **UNVERIFIED LIVE** in the guide's demo (there is no identity provider in the sandbox).
- A wrong password, or a portal that has been switched off, only shows "Incorrect username or password." To sign out, select your name at the top right and choose **Sign out**. The moon button beside your name switches between light and dark mode; the portal remembers your choice in that browser.

## A quick tour

This is Sophie Tran's Home page. Sophie is an HR Coordinator and an ordinary employee. The heading greets you by first name and names your department.

![The employee Home page with five numbered areas](images/portal/02-employee-home.png)

*Figure 2 — The Home page. Example data from the Summit Ridge Manufacturing demo.*

1. **Menu.** Home, Tickets, **Request service**, **My devices**, **Notifications** (with a red unread count), **Knowledge Base**, **Training**, **Quality** and any extra links IT has added (here, Employee Handbook). An item shows only when IT has that feature on and you are allowed to use it.
2. **Announcements.** Notices from IT for everyone or for your department. A pin means it stays at the top. Red means urgent, amber important, blue information.
3. **How can we help?** Type what you need in your own words. Popular and Recent requests appear as small buttons under the box.
4. **My open requests.** Your own tickets that are not closed, most recently touched first.
5. **My devices.** Equipment assigned to you, with its operating system and last-seen status.

Further down are **My training due**, **Help articles** (the most-read articles this month and new or updated ones), and **Quick links**. Managers also get **Waiting on me**; people with an onboarding or offboarding checklist get **My onboarding checklist**. An administrator can switch any of these sections off (see [Portal administration](72-portal-administration.md#choose-what-the-home-page-shows)), so your Home page may show fewer.

## Common tasks

### Ask for help with the search box

1. On **Home**, select the box under **How can we help?** and describe your problem, for example "Wi-Fi" (1).
2. After a moment a list (2) offers matching **Quick answers** (Knowledge Base articles you may read) and matching requests from the catalog. If nothing matches, it offers **Submit a ticket** with your words as the subject.
3. Select an answer to read it, a request to start it, or **Submit a ticket** (3) to open the ticket form with your text already in the Subject.

![The help box with the word Wi-Fi typed and a quick answer listed](images/portal/03-help-box.png)

*Figure 3 — The help box suggests answers before you open a ticket. (1) Your words; (2) suggestions; (3) Submit a ticket.*

You need at least two characters before suggestions appear. Only articles that IT has made visible to the portal are offered.

### Request something common

Select **Request service** in the menu. The page, **What do you need?**, shows one tile for each common request, with its category and default priority underneath.

1. Type in the search box (1) or select a category tile (2) to narrow the list. **Everything** shows all requests.
2. Select a request tile (3). The last tile, **Something else**, opens an empty ticket form.
3. The form opens with the subject, priority and category already filled in, and a banner names the request. **Change** takes you back to the tiles.

![Request Something with the search box, category tiles and request tiles marked](images/portal/04-request-something.png)

*Figure 4 — Request Something. (1) Search; (2) category tiles; (3) a request.*

IT may also have added **New hire** and **Leaver** to the tiles. They are ordinary requests: they ask for the person's name, the start date or last working day, the manager and equipment, and open a ticket for IT. They are how a hire or a leaver is reported while IT runs onboarding and offboarding as tickets (the default; see [Portal for leads](71-portal-for-leads-hr-requests-and-approvals.md#ask-for-a-new-hire-to-be-onboarded)). IT can edit or remove them under **Service catalog**.

Some requests ask extra questions under **Request details** (for example **Program name**). If the request needs approval, a blue note says so: "This request needs approval before the IT team starts on it. You will be told the outcome." Your ticket is created and held (its status shows **On Hold**) until the approver decides. Who approves is set by IT; often it is your manager. See [Approving requests as a manager](71-portal-for-leads-hr-requests-and-approvals.md#approve-a-request-from-your-team).

![A request form with an approval note, opened from a catalog request](images/portal/05-request-needs-approval.png)

*Figure 5 — A request that needs approval. (1) The request banner; (2) the approval note; (3) the pre-filled subject.*

### Submit a ticket

1. Select **New ticket** on Home, or **New ticket** on the Tickets page.
2. Type a short **Subject**, such as "Laptop fan is very loud".
3. Choose a **Priority**: **Low** for a question or small annoyance, **Medium** for something that slows you down, **High** when you cannot work.
4. Choose a **Category** if you know it. It is optional. The list starts on the category IT chose as the default or, failing that, on a category named **Remote** if the company has one; otherwise it reads **- No Category -**. Change it if that is wrong.
5. If you have equipment assigned, an **Asset** list appears. Pick the device the problem is about. (Or start from **Report a problem** on a device card and it is chosen for you.)
6. Describe the problem in **Details**: what you expected, what happened and when it started.
7. Select **Submit ticket**.

![The Submit a new ticket form with Subject, Priority, Category, Details and the Submit ticket button](images/portal/16-new-ticket.png)

*Figure 6 — The ticket form. (1) Subject. (2) Priority. (3) Category (here **- No Category -**, because this demo company has no default and no category named Remote). (4) Details. (5) **Submit ticket**.*

The ticket gets a number such as TCK-255 and IT is told. You cannot attach files when you submit a ticket, but you can add them when you reply.

### Find and follow your tickets

Select **Tickets**. The **My requests** page lists only your own tickets. The buttons above the list switch between **Open**, **Closed** and **All**, each with a count. **Open** means any ticket that is not closed, including on hold. Use **Filter by subject or number** to search.

![The Tickets page with the list, the filter buttons and New ticket marked](images/portal/06-ticket-list.png)

*Figure 7 — Your tickets. (1) The list; (2) the Open, Closed and All filter; (3) New ticket.*

Select a ticket number or subject to open it.

![An open ticket showing details, live chat and the reply box](images/portal/07-ticket.png)

*Figure 8 — An open ticket. (1) State, priority, category and who it is assigned to; (2) Live Chat; (3) Reply.*

- The top card shows the **State**, **Priority**, category, when it was opened, the last update and who it is **Assigned to**. Replies are listed underneath, newest first.
- To reply, type in the box, add files if you need to (**Choose Files** or drop them in), and select **Reply**. Replying puts the ticket back to **Open**.
- **Live Chat** is for quick back-and-forth while IT is on the ticket. Type a message and press the paper-plane button. It appears only when IT has switched live chat on.
- Files that IT or you attached to the ticket are listed with the file name, **Download** and **View**. **Download** saves the file; **View** opens a photo, a PDF or a video in a new browser tab so you can look at it without saving it. Other file types (a Word document, a spreadsheet) are always downloaded.
- If a task on the ticket needs your approval, an **Approvals** box with an **Approve task** link appears. A sign-off is addressed to a named person: only that person can answer it, from their own portal login or their own e-mailed link, and the technician who asked cannot answer it for them. If that person's e-mail address or roles changed after the request, the answer is refused and IT has to ask again.
- **Resolve ticket** (top right of the ticket) closes the ticket yourself once the problem is fixed. It asks you to confirm.

### Reopen or close a resolved ticket

Sometimes IT marks a ticket **Resolved** but leaves it open for you to confirm. The page then says "Your ticket has been resolved" and offers two buttons: **Reopen ticket** (1) if the problem is not fixed, and **Close ticket** (2) if it is.

![A resolved ticket with Reopen ticket and Close ticket marked](images/portal/08-ticket-resolved.png)

*Figure 9 — A resolved ticket waiting for your decision.*

### Rate a closed ticket

When a ticket is closed and you have not rated it, the page shows **How did we do?** with five faces from very unhappy to very happy. Select a face (1), add a comment if you like, and select **Submit rating** (2). You can rate a ticket once. If IT has set a "low rating" level and your face is at or below it, the ticket is reopened so IT can follow up. Ratings only appear when your administrator has turned on CSAT ratings.

![A closed ticket with the rating faces and Submit rating marked](images/portal/09-rate-ticket.png)

*Figure 10 — Rating a closed ticket.*

### Check your devices

Select **My devices** in the menu (or **Details** on the Home card). Each device assigned to you is a card showing its type, make and model, serial number, operating system, status, **Last seen**, **Warranty**, purchase date and the date it went into service.

![My devices showing one laptop card](images/portal/10-my-devices.png)

*Figure 11 — My devices. (1) A device card; (2) Report a problem opens a ticket for that device.*

- **Last seen** says **Online now** (seen in the last 15 minutes), **Seen today**, or **Last seen N days ago**. It shows **Not reporting** when IT has no agent or monitoring data for the device. If a restart is waiting, the card says so.
- **Warranty** is green while in warranty, amber when it ends within 60 days, and red when it has ended.
- Devices are read-only. The card never shows passwords, network addresses or IT's notes.

### Read your notifications

**Notifications** collects what concerns you: new announcements, new replies on your tickets, tickets that were closed, approvals waiting on you, checklist tasks that are due soon or overdue, and device warranties that are ending. The red number on the menu item counts the unread ones. Items are kept for 30 days (pinned announcements stay).

![The Notifications page with the Mark all as read button, a feed item and a New badge](images/portal/11-notifications.png)

*Figure 12 — Notifications. (1) Mark all as read; (2) an item, which links to what it is about; (3) the New badge on an unread item.*

Select **Mark all as read** to clear the count. Reading the page does not clear it by itself.

### See your onboarding checklist

If IT started an onboarding (or offboarding) checklist for you, **Home** shows **My onboarding checklist** with how many steps are done. Each row has the step, its owner in brackets (IT, HR or Manager), its due date and whether it is **Done**, **To do**, **Awaiting approval** or **Not started**. You cannot tick steps yourself; the owner does. Due and overdue steps also appear in Notifications.

![The onboarding checklist card for a new hire](images/portal/14-onboarding-checklist.png)

*Figure 13 — The checklist. (1) The card; (2) progress, here 1 of 3 done.*

### Read the Knowledge Base

Select **Knowledge Base**. Articles are grouped by category. Use the search box to search titles and text. Articles are read-only, and some contain checklists that remember what you have ticked. A **Central** label marks an article for the whole company; others are shown only to your department.

![The Knowledge Base list](images/portal/12-knowledge-base.png)

*Figure 14 — The Knowledge Base as an employee sees it.*

### Change your password, details and two-factor authentication

Select your name, then **Profile**.

![The Profile page with Your details, Employee details, Phone numbers, Password and Two-factor authentication](images/portal/13-profile.png)

*Figure 15 — Profile. (1) New password; (2) Save password; (3) the 6 digit code box for two-factor authentication.*

1. Under **Password** type a new password (at least 8 characters) in **New password** (1) and select **Save password** (2). The Password and Two-factor cards appear only if you sign in with a password; people who sign in with Microsoft or company SSO manage this with their provider.
2. **Your details** and **Employee details** (title, manager, department, location, start date, your devices) are read-only. Your **Training PIN** shows **Not set** until IT gives you one.
3. Under **Phone numbers** you can change your **Phone** and **Mobile** and select **Save**. Everything else on your record is managed by IT.
4. To turn on **Two-factor authentication**, scan the QR code with an authenticator app (or type the key shown), type the 6 digit code (3) and select **Enable 2FA**. From then on you enter a code at every sign-in. **Turn off 2FA** asks for your password and is not offered if your administrator requires two-factor.

### Use the portal on a phone

On a narrow screen the menu collapses into a button at the top right, and tables turn into stacked cards.

![The Home page on a phone](images/portal/15-phone-home.png)

*Figure 16 — Home on a 390 pixel wide screen.*

## Links you may receive without signing in

Some secure links work without an account. Anyone with the whole link can open it, so do not forward one.

- **View ticket** in an email shows the ticket and its replies. You cannot reply there; sign in or reply to the email. If it is resolved you can reopen or close it, and once closed you can rate it.
- An **approval link** shows a task waiting for your approval with an **Approve Task** link. Each person asked gets their own link; it is made for you alone, so do not forward it.
- A **shared document, file or login** link opens one item IT chose to share, with its view count and expiry. For a shared login keep the whole link including the part after the `#`.

## Reference

### Ticket statuses as you see them

| Status | Meaning |
|---|---|
| **New** | Nobody has picked it up yet. |
| **Open** | IT is working on it. Replying sets this. |
| **On Hold** | IT is waiting for something, or the request is waiting for approval. |
| **Resolved** | IT thinks it is fixed; you can reopen or close it. |
| **Closed** | Finished. You can rate it but not reply. |

IT can rename statuses, so yours may differ slightly.

### What an employee does and does not see

| Item | Employee |
|---|---|
| Home, Tickets, Request service, My devices, Notifications, Knowledge Base, Profile | Yes |
| Training, Quality | Only when IT has switched the module on for you (see [The learner and trainer experience](46-the-learner-and-trainer-experience.md)) |
| Other people's tickets or devices | No (see [leads](71-portal-for-leads-hr-requests-and-approvals.md)) |
| IT resources menu, Needs attention list | No (department primary and technical contacts only) |
| My approvals, Waiting on me, Request onboarding, HR requests | Only for managers, and only when switched on |

## Tips and good practice

- Search first for password, Wi-Fi and email questions; many answers take a minute.
- Put one problem in each ticket with a subject you could search for, and say what you already tried.
- Use **High** only when work has stopped. Never put a password in a ticket.
- Use **Report a problem** on a device card so IT knows exactly which machine you mean.
- If a problem returns after you rated a ticket, raise a new one and mention the old number.

## Related guides

- [Portal for leads: HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md)
- [Portal administration](72-portal-administration.md)
- [Working a ticket](11-working-a-ticket.md), for how IT works the tickets you raise.
- [Knowledge Base](30-knowledge-base.md), for the articles you read.
