# Calendar and appointments

The calendar shows your team's events, maintenance windows and scheduled ticket visits in one place. You can add your own events, hide the kinds of entry you do not need, and subscribe to your personal schedule from Outlook, Apple Calendar or Google Calendar.

| | |
|---|---|
| **Where to find it** | Sidebar → **Work** → **Calendar**. Inside a department workspace, **Calendar** in that department's sidebar shows only that department's entries. |
| **Who can use it** | Permission module **Tickets, assets & docs**. **Read** to view the calendar. **Modify** to add, rename and edit calendars and to add, change and delete events. **Full** to delete a calendar, and in this edition **Delete** on a calendar is shown to the Administrator role. Each built-in entry type also needs the module that owns it (see [What appears by itself](#what-appears-on-the-calendar-by-itself)). |
| **Turn it on** | Nothing to turn on. Ticket appointments come from the ticket (see [Working a ticket](11-working-a-ticket.md)). Outlook two-way sync is set up by an administrator (see [Sync with Outlook](#sync-with-outlook-two-way)). |

> **New in 26.10.84 to 26.10.91.** Your calendar subscription link is now **secret**: a long random address made for you alone, with a **Regenerate calendar link** button. **Every link copied before this update stopped working.** Open **Calendar → Calendar Sync** once and copy or subscribe with the new link.

> **New in 26.10.** Events are coloured chips with a legend you can switch on and off, clicking an event opens it for editing (it did not in 26.10.14), editing an event keeps its department, and the **Repeat** field was removed from the form.

## What it's for

- Plan meetings and maintenance windows on shared, colour-coded calendars.
- See a technician's scheduled ticket visits (appointments) next to everything else.
- Hand your own schedule to your phone or desktop calendar.

## A quick tour

![The calendar in month view inside the Production workspace](images/work/12-calendar-month.png)

*Figure 1 — The calendar in month view, shown inside the Production workspace. At application level (**Work → Calendar**) it looks the same but lists every department's entries, which can fill the month with ticket entries. Numbers are explained below.*

1. **Calendars:** your own calendars, each with a colour and a tick box that shows or hides its events. The **+** creates a calendar; the **⋮** beside a calendar renames it.
2. **Built-in:** the colour key and tick boxes for entries the app draws by itself.
3. Previous, next and **Today** buttons and the month title.
4. **Month**, **Week**, **Day** and **List** views.
5. **New Event**.

The tick boxes are remembered in your browser only. Untick **Tickets (Created)** on a busy service desk; in the figure it is unticked and shown struck through.

Month view shows up to three entries a day and a **+N more** link. **Week** and **Day** show a time grid, **List** shows the month as a list. Click a day number or weekday name to jump to that day or week. Choose the first day of the week under your account **Preferences → Calendar starts on**.

## Common tasks

### Add a calendar

1. On **Work → Calendar** click **+** on the **Calendars** card.
2. Enter a **Name**, pick a **Color** and click **Create**.
3. To rename or recolour it, open its **⋮** menu and choose **Rename**. **Delete** (Administrator role) also deletes every event in that calendar.

An administrator picks the calendar that is preselected on new events under **Administration → Settings → General → Defaults → Calendar**.

### Create an event

1. Click **New Event**.
2. On **Event** choose the **Calendar**, enter a **Title** and set **Start** and **End**. When you leave the start field the end moves to one hour later.
3. On **Details** add a **Location** and a **Description**.
4. On **Attendees** choose the **Department** the event is for (inside a department workspace this is fixed). If outgoing mail is set up, **Email Event** also sends a notice to that department's primary contact.
5. Click **Create**.

![The New Event form](images/work/14-new-event.png)

*Figure 2 — The New Event form. (1) **Calendar** decides the colour. (2) **Start / End**. (3) The **Event**, **Details** and **Attendees** tabs.*

The form has no all-day switch, reminders, invitation list or repeat rule, so enter each occurrence of a weekly meeting as its own event.

### Change or delete an event

Click an event on the calendar. The **Editing** pop-up opens with the same fields as the New Event form.

![Editing an event](images/work/21-edit-event.png)

*Figure 3 — Editing an event. (1) Calendar. (2) Start. (3) **Delete**.*

Click **Save** to keep your changes, or **Delete** to remove the event for good (Modify access is enough). **Email Event** sends the notice again. The event keeps its department when you save from the application-level calendar.

Entries the app draws itself (tickets, vendors, departments) open the thing they stand for instead of an edit form.

### Look at a department's schedule

![A department calendar in week view](images/work/13-department-calendar-week.png)

*Figure 4 — Week view in the Production workspace. (1) **Calendar** in the department sidebar; the count is that department's events. (2) An event you created. (3) A scheduled ticket visit in the technician's colour.*

The department calendar shows events linked to that department and that department's tickets. An event with no department appears only on the application-level calendar.

### What appears on the calendar by itself

| Entry (legend name) | Meaning | Needs |
|---|---|---|
| Your events | In the colour of their calendar. | Tickets, assets & docs |
| **Tickets (Created)** | One entry on each ticket's creation day, coloured by status: New red, Open blue, On Hold grey, any other status black. Click it to open the ticket. | Tickets, assets & docs |
| **Tickets (Scheduled)** | Ticket appointments, drawn at their start and end times in the assigned technician's colour. Set your colour on your account page **Integrations → My Calendar Color**; without one the entry is red (past) or grey (future). | Tickets, assets & docs |
| **Recurring Tickets** | The next run of each recurring ticket. | Tickets, assets & docs |
| **Vendors** | The day each vendor was added. | Tickets, assets & docs |
| **Departments** | The day each department was added. Application level only. | Departments |

Project due dates, task due dates and milestones do not appear on the calendar; use the Gantt tab of the project (see [Projects and tasks](20-projects-and-tasks.md)).

### Schedule a ticket visit (appointment)

An appointment is a time slot on a ticket, with an assigned technician. You set it on the ticket itself; how is covered in [Working a ticket](11-working-a-ticket.md). Once saved, the slot shows under **Tickets (Scheduled)** in the technician's colour and in their calendar subscription (below).

### Sync your schedule to another calendar app

![The Calendar Sync card](images/work/15-calendar-sync.png)

*Figure 5 — The **Calendar Sync** card (click its title to open it). (1) The Outlook address and **Copy**. (2) **Subscribe Now**. (3) The Google address and **Copy**. (4) **Regenerate calendar link**.*

The **Calendar Sync** card gives you a personal subscription link. Your calendar app reads it on its own schedule. The link is a password for your schedule: it carries a random 64-character code that is created the first time you open the Calendar page and belongs to you alone.

> **After the update: re-copy your link once.** Earlier versions built the link from numbers that could be worked out, so the update replaced it. Every subscription made with an old link stops receiving updates (the feed answers **Unauthorized**). Open the card, copy or subscribe with the new address and remove the old subscription from Outlook, Apple or Google.

1. **Outlook (Classic):** click **Copy** under the first address, then in Outlook choose **Calendar → Open Calendar → From Internet** and paste it.
2. **Apple / Outlook (New):** click **Subscribe Now**.
3. **Google Calendar:** click **Copy** under the third address, then **Settings → Add calendar → From URL** and paste it.

The link carries only tickets assigned to you that have an appointment, from 30 days ago onward. Events you create on the calendar are not included. Anyone who has the link can read your schedule, so keep it private. If it was shared or leaked, choose **Regenerate calendar link** (4) at the foot of the card and confirm: a new random code replaces the old one at once, every calendar app that still uses the old link stops updating, and you paste the new link into each. Regenerating is written to the audit log. The link also stops working if an administrator requires two-step sign-in for you and you have not set it up yet. The address is built from the app's configured web address, so Google can read it only if that address is reachable from the internet. **UNVERIFIED LIVE:** these steps depend on your own Outlook, Apple or Google account and were not exercised in the demo.

### Sync with Outlook, two-way

An administrator can push ticket appointments into each technician's own Outlook calendar and update or cancel them when the schedule changes. It needs a Microsoft 365 or Azure account with administrator rights. **UNVERIFIED LIVE:** not exercised against a real tenant.

1. Go to **Administration → Settings → Connections & data → Calendar sync**. Copy the **Redirect URI**.
2. In the Azure portal register an app (single tenant) with that redirect URI and copy its **Application (client) ID** and **Directory (tenant) ID**.
3. Add the Microsoft Graph delegated permissions `Calendars.ReadWrite` and `offline_access` and grant administrator consent.
4. Create a client secret and copy its value.
5. Enter **Tenant ID**, **Application (Client) ID** and **Client Secret** in RivetIT and click **Save Credentials**. A **Sync appointments to Outlook** card appears: choose a **Scope** (**Upcoming appointments only** or all appointments) and click **Sync Now**. Appointments with no assigned technician, or whose technician has not connected Outlook, are skipped.
6. Each technician opens their account pages, then **Integrations → Connect Outlook Calendar**, and signs in to Microsoft once. **Disconnect Outlook Calendar** removes the link.

## Reference

| Control | What it does |
|---|---|
| **Month / Week / Day / List** | Calendar views. |
| **Today** | Jumps to today. |
| **New Event** | Opens the New Event form. |
| Calendar tick boxes | Show or hide a calendar or a built-in kind; remembered in this browser. |
| **Rename** (calendar **⋮**) | Rename or recolour a calendar (Modify). |
| **Delete** (calendar **⋮**) | Deletes the calendar and all its events (Full; shown to the Administrator role). |

| Event field | Notes |
|---|---|
| **Calendar** | Required. |
| **Title** | Required, up to 200 characters. |
| **Start / End** | Required; end defaults to one hour after start. |
| **Location**, **Description** | Optional. |
| **Department** | Optional; fixed inside a department workspace. |
| **Email Event** | Only when outgoing mail is configured. |

## Tips and good practice

- Create separate calendars for different purposes (**Maintenance Windows**, **Training**, **Leave**) so the colours tell the story.
- Put the affected department on a maintenance window so it shows in that department's own calendar.
- Hide **Tickets (Created)** on the company calendar; it is useful in a department view and noisy everywhere else.
- Subscribe your phone to the calendar link so scheduled visits follow you around.

## Related guides

- [Projects and tasks](20-projects-and-tasks.md)
- [Working a ticket](11-working-a-ticket.md): appointments on a ticket
- [Your account](02-your-account.md): calendar start day, calendar colour and Outlook connection
- [Settings reference](90-settings-reference.md): default calendar and modules
