# Projects and tasks

Projects group the tickets, milestones and tasks for a piece of work that takes weeks, such as a Wi-Fi upgrade or a laptop refresh, so you can see how far along it is. This release rebuilds the **tasks** inside a project: every task can now carry a priority, labels, a checklist, subtasks, comments, files, several owners, a reminder and a repeat rule, and the Kanban board shows all of it on the card.

| | |
|---|---|
| **Where to find it** | Sidebar → **Work** → **Projects**. Inside a department workspace, **Projects** in that department's sidebar lists only that department's projects. |
| **Who can use it** | Permission module **Tickets, assets & docs**. **Read** to view projects, the Details, Gantt and Kanban tabs and task pop-ups. **Modify** to create and edit projects, milestones and tasks, drag cards, close and archive a project, and add checklist items, subtasks, comments and files. **Full** to delete a project, a task or a milestone. The built-in Technician role has Modify; the Accountant role has Read. |
| **Your own list** | **Work → My to-do** is a separate, private list for technician and administrator accounts; it needs no module switch (see [Your own to-do list](#your-own-to-do-list)). |
| **Turn it on** | **Work → Projects** appears when **Show Ticketing** is on under **Administration → Settings → General → Modules**. Project templates and the project number prefix are set up by an administrator (see [Set up project templates](#set-up-project-templates-administrators)). |

> **New: My to-do list.** **Work → My to-do** is a private list of your own to-dos with List, Board, Schedule and Calendar views, a **Back burner** lane, search, a starred filter and an overdue badge. See [Your own to-do list](#your-own-to-do-list).

> **New in 26.10.84 to 26.10.91.** A task pop-up now opens **read-only** with an **Edit** button. The project page's summary card holds the **Hours** bar next to **Tickets** and **Tasks** (there is no separate **Effort** card any more), the **Tasks** list is wider, an empty Gantt tab shows a centred hint, and the task form's **Priority**, **Status**, **Reminder** and **Repeat** drop-downs use the same polished picker as the other fields.

> **New in 26.10.** Project tasks have priority, description, labels, card colour, a pop-up with checklist, subtasks, comments and files, several assignees, reminders and repeating tasks. The Kanban board has a new card design, whole-card dragging, sorting and filters. The project list has a health strip and a health badge on every project. A task can be moved to another project and duplicated. Calendar and appointments moved to [their own guide](21-calendar-and-appointments.md).

## What it's for

- Keep the tickets, tasks and milestones of one job together and see one progress bar for the whole job.
- Give each task an owner, a priority and a due date, and watch tasks move across a Kanban board or a Gantt timeline.
- Break a task into a checklist or subtasks, discuss it in comments and attach the plan or a photo.
- Start a repeatable job (laptop refresh, new department) from a **project template** that creates the tickets and their checklists for you.

## A quick tour

### The project list

![The Projects list with a health strip and numbered call-outs](images/work/01-projects-list.png)

*Figure 1 — Work → Projects. Numbers are explained below.*

1. **Work → Projects** in the sidebar. The badge counts open projects.
2. **New Project** (needs Modify).
3. Search box and filter button. Search matches the project number, name, description and manager. The filter button opens a **Date range** that filters on the day the project was created.
4. **Open**, **Closed** and **Archived** buttons.
5. The **Action** menu of a row (**Edit**, **Archive**, **Restore**, **Delete**, depending on the project's state).

Above the table, the **health strip** counts the open projects: **open**, **overdue**, **due within 7 days** and **no due date**. Click a count to show only those rows; click **open** to show all again. The strip ignores the search box and date range on purpose, so it always describes every open project you can see.

Each open project also carries a **health badge** under its due date:

| Badge | Meaning |
|---|---|
| **On track** | Due date is more than 7 days away, or fewer than 7 days away with at least 80% of tasks done. Inside 7 days it reads "On track, due in 3d". |
| **At risk, due in Nd** | Due within 7 days and fewer than 80% of the project's tasks are done. "At risk, due today" on the due date itself. |
| **Overdue Nd** | The due date has passed and the project is not closed. |
| **No due date** | The project has no due date. |

Click a column heading to sort. The **Tickets / Tasks** column shows the share of linked tickets that are closed and the share of tasks that are done.

### A project page

![A project page with tabs, header, summary card with progress bars, milestones and tasks](images/work/03-project-page.png)

*Figure 2 — A project page. Numbers are explained below.*

1. Tabs: **Details**, **Gantt** and **Kanban** show the same tasks three ways.
2. **New** adds a **Ticket**, **Milestone** or **Task**.
3. **Link** attaches an existing **Open Ticket** or **Closed Ticket**.
4. The **⋮** menu: **Edit** while the project is open, **Archive** once it is closed, **Delete** once it is archived.
5. The progress bars inside the summary card (below). Above them the card shows the project name and description, its **Department**, **Manager**, **Due** date and **Time worked**.

Next to the project number the header shows the status (**Open**) and the same health badge as the list. The summary card carries all the progress in one place, side by side:

- **Tickets**: how many linked tickets are closed.
- **Tasks**: how many tasks are done.
- **Hours**: hours worked against the estimate. The bar turns red above 100%. It appears once the project has an estimate (**Est. Hours**, or the sum of the task estimates) or any time worked.
- **Collaborators**: the people who have worked on the project's tickets.

Below the card, **Milestones** lists each milestone with its tasks, **Project Tickets** lists the linked tickets and **Tasks** (or **Other Tasks**, when milestones exist) lists tasks that belong to no milestone. On a wide window the milestones and tickets take the left two thirds and the task list the right third; on a narrow window they stack.

> **Note.** A **Budget** bar used to sit beside **Hours**. It appears only when the old accounting module is on, and this edition switches that module off, so you will not see it.

> **Note.** The Details tab and the task counts list a subtask as an ordinary task row, so a task with three subtasks adds three to the "tasks done" total. The Kanban board shows subtasks only as a count on the parent card. The project has no separate notes field; the **Description** holds the background.

## Common tasks

### Create a project

1. Go to **Work → Projects** and click **New Project**. Inside a department workspace the project is created for that department and the **Department** field is hidden.
2. Fill in the form (Figure 3). **Project Name** and **Date Due** are required.
3. Click **Create**. The project opens as **Open** and gets a number such as PRJ-8.

![New Project form with a template selected](images/work/02-new-project.png)

*Figure 3 — The New Project form.*

| Field | What it does |
|---|---|
| **Department** | The department that owns the project. **- No Department -** makes a company-wide project that appears only in the application-level list. |
| **Project Name** | Required. |
| **Template** | Optional. Creates tickets and tasks from a project template (next section). |
| **Description** | One line shown in the list and on the project page. |
| **Start Date**, **Date Due** | Due date is required. |
| **Est. Hours** | The estimate the **Hours** bar compares against. If blank, the page adds up the task time estimates instead. |
| **Budget**, **Rate / hr** | Money fields left over from the earlier billing features. This edition does not show or use them (there is no **Budget** bar); leave them blank. |
| **Project Manager** | An active agent. |

To change a project later, use **⋮ → Edit** (open projects only). It shows the same fields except **Template**.

### Create a project from a template

1. Follow the steps above and choose a **Template**, for example **Device Refresh**.
2. Click **Create**.
3. Open the project. For each ticket template in the project template the app has created one ticket in this project with the template's subject and description and one task per task template.

![A project created from the Device Refresh template](images/work/08-template-project.png)

*Figure 4 — A project created from a template. (1) One ticket per ticket template. (2) One task per task template. (3) Progress.*

The tickets start as **New** and unassigned unless a default assignee is set under **Administration → Settings → Workflows → Ticketing**. The template supplies tickets and their tasks only: add milestones, due dates and task owners by hand.

### Add milestones and tasks

Use a milestone to group tasks into a phase.

1. On the project page click **New → Milestone**. Enter a **Milestone Name**, optional **Description**, a **Due Date** and an **Order**.
2. Click **New → Task**, or use **Add Task** in a milestone's **⋮** menu to preselect that milestone.
3. Fill in the task form and click **Create**.

![The New Task form](images/work/05-new-task.png)

*Figure 5 — The New Task form. The Edit Task form and the task pop-up share the same fields.*

| Field | What it does |
|---|---|
| **Task Name** | Required. |
| **Description** | Plain text up to 20,000 characters; line breaks are kept. A small "lines" icon on the task shows it has one. |
| **Priority** | **None**, **Low**, **Medium**, **High** or **Urgent**. Shown as a coloured badge and a coloured edge on the Kanban card. |
| **Status** | **To Do**, **In Progress**, **Blocked** or **Done**: the Kanban lane. A to-do on your own list offers **Back Burner** instead of **Blocked** (see [Your own to-do list](#your-own-to-do-list)). |
| **Labels** | Pick existing labels or type new ones, comma separated, with a colour. Users with Full access can tick **Make new labels available in every project**; other new labels belong to this project only. |
| **Milestone** | Puts the task under a milestone. |
| **Assigned To (primary)** | The main owner. |
| **Also assigned to** | More people. Everyone listed sees the task under their name in the Kanban filter and gets its reminder. |
| **Start Date**, **Due Date** | A task needs both to appear on the Gantt tab. |
| **Time Estimate (minutes)** | Counted as time worked when the task is completed. |
| **Progress (%)** | 0 to 100. |
| **Reminder** | A date and time, or "relative to the due date": on the due date at 9:00, a day before, or a week before. |
| **Repeat** | Every N days, weeks, months or years. 0 means no repeat. |
| **Card colour** | An optional accent along the top of the Kanban card; tick **No colour** to remove it. |

### Work through tasks on the Details tab

![Milestones and tasks](images/work/04-milestones-tasks.png)

*Figure 6 — Milestones and tasks. (1) A milestone with its progress bar and **⋮** menu. (2) The tick box. (3) Due date. (4) Progress badge. (5) The task's **⋮** menu.*

- **Complete a task:** click its tick box. It is struck through and set to 100%. Click again to reopen it.
- **Open a task:** click its name, or use **⋮ → Details**, to open the task pop-up (next section).
- **Turn a task into a ticket:** **⋮ → Create Ticket** opens the New Ticket form with the task name as subject; the task then shows a badge with the ticket number.
- **Complete a milestone:** **⋮ → Mark Complete** on the milestone. This does not tick its tasks. **Reopen** undoes it.
- **Delete:** **⋮ → Delete** on a task or milestone (Full access). Deleting a milestone keeps its tasks, which move to **Other Tasks**.

Overdue tasks and milestones show their date in red. Ticking a task that belongs to a ticket also adds a note to that ticket and logs the task's time estimate as time worked.

### Move work on the Kanban board

Open the **Kanban** tab. Four lanes show task status: **To Do**, **In Progress**, **Blocked** and **Done**.

![The Kanban board with numbered call-outs](images/work/06-project-kanban.png)

*Figure 7 — The Kanban board. (1) Tabs. (2) Sort and filters. (3) A lane and its count. (4) A task card. (5) **New Task**.*

1. **Drag a card** anywhere on its surface to another lane. The change saves at once and needs Modify. Dragging into **Done** completes the task; dragging out reopens it.
2. Drag within a lane to set the manual order. **Touch screens:** press and hold a card for about a quarter of a second to lift it; a quick swipe still scrolls the page.
3. Click a card's title, or the expand icon, to open the task pop-up.

A card shows, from top to bottom: the title; the priority badge, labels, a description icon, a linked ticket number and the due date (red with **Overdue** when late); a progress bar; then small counters for the checklist (**2/5**), subtasks (**1/1**), comments, files, a repeat symbol and a bell for a pending reminder; and the owners' initials. The primary owner's circle is solid blue. A coloured left edge is the priority; a coloured top edge is the card colour.

| Lane | A task is here when |
|---|---|
| **To Do** | It has no status yet or the status is To Do, and no progress. |
| **In Progress** | Its status is In Progress, or it has some progress. |
| **Blocked** | You moved it to Blocked. |
| **Done** | It is completed, or you moved it to Done. |

#### Sort and filter

The bar above the lanes changes only what you see, never the saved order.

- **Sort: manual order** or **Sort: priority**.
- **Any priority** and **Any label** (the label list appears when the board uses labels).
- **Anyone**, **Unassigned** or one person. A card matches if that person is its primary owner or an additional one.
- **Clear filters** appears once a filter is on, and a count such as "Showing 4 of 11 tasks" tells you how many cards match.

![The board filtered to High priority](images/work/16-kanban-filtered.png)

*Figure 8 — Filtering to High priority. (1) The priority filter. (2) **Clear filters**. (3) The "showing" count.*

#### The card menu

![A card with its action menu open](images/work/17-kanban-card-menu.png)

*Figure 9 — The card menu. (1) Expand icon: open the pop-up. (2) The **⋮** menu.*

| Item | What it does |
|---|---|
| **Edit** | Opens the task form. |
| **Create ticket** | Creates a ticket from the task (project open and no ticket yet). |
| **Mark complete** / **Mark incomplete** | Needs Modify. |
| **Duplicate** | Copies the task (Modify). Not offered for ticket tasks. |
| **Delete** | Full access only. |

### Use the task pop-up

Click a task title anywhere (the Details tab, the Kanban card) to open its pop-up. It **opens read-only**: every field is shown as a plain value, with **Not set** where nothing was entered, so you can read a task without changing it by accident.

![The task pop-up in view mode, top part](images/work/18-task-detail.png)

*Figure 10 — The task pop-up when it opens. (1) Summary: completed state, ticket links, created date. (2) Description. (3) Priority. (4) Labels. (5) **Assigned to**. (6) **Edit**.*

- **Edit** (6, bottom right) swaps the values for the form. It is shown only to people with Modify access to tickets, assets and docs; without it the pop-up has no **Edit** button and no form at all.
- In edit mode the footer changes to **Save** and **Cancel**. Both return you to the read-only view; **Cancel** throws away what you typed, **Save** keeps it and shows the new values.
- **Duplicate** (a project task, Modify) and **Delete** (Full access) are in the footer of the read-only view. **Close** shuts the pop-up.

![The task pop-up in edit mode, with the form fields](images/work/22-task-detail-edit.png)

*Figure 11 — After **Edit**: the same fields as the New Task form. (1) **Priority**, **Status**, **Reminder** and **Repeat** use the same styled pickers as the other fields (readable options in the dark theme). (2) **Save** keeps your changes. (3) **Cancel** discards them. Both return to the read-only view.*

![The task pop-up, reminder, repeat and checklist](images/work/19-task-detail-options.png)

*Figure 12 — Lower down in edit mode: (1) **Reminder** and (2) **Repeat** each have a row of their own, so the repeat number shows all three digits and the unit ("day(s)") is not cut off, on a phone as well. (3) The checklist.*

The panels below the fields (checklist, subtasks, comments, files) work **in both states**, with their own buttons, so you can tick a checklist item or add a comment without pressing **Edit**. They save as you go and are separate from **Save**.

![The task pop-up, subtasks, comments, files and move](images/work/20-task-detail-panels.png)

*Figure 13 — (1) **Subtasks**. (2) **Comments**. (3) **Files**. (4) **Move to another project**.*

- **Checklist.** Type in **Add an item** and click **Add**. Tick items off, reorder with the arrows, edit or delete. The card shows **done/total**.
- **Subtasks.** Type in **Add a subtask**. A subtask has a name and a done box only and lives in the parent's project and milestone. Subtasks go one level deep. **Make it a regular task** turns a subtask into a normal task.
- **Comments.** Write and click **Comment**. You can edit your own comments; administrators can delete any.
- **Files.** **Attach files** accepts up to 25 MB each (or less if the server's upload limit is lower) and up to 50 files per task. Scripts, web pages and installers are refused. Files are stored outside the web root and downloaded through the app.
- **Move to another project.** Choose an open project and click **Move**. Labels that belong only to the old project do not move with the task.
- **Reminder.** A background job notifies everyone on the task inside the app (and by phone push if the mobile app is set up). It sends no email. Change the time to be reminded again.
- **Repeat.** When a repeating task is completed, the next copy is created with its dates moved on and its checklist reset. Subtasks are not copied.

### Your own to-do list

**Work → My to-do** (the **My to-do list** page) keeps your own to-dos, apart from any project. A to-do is a task that belongs to you alone: it has no project and no ticket, and it opens in the same task pop-up described above, read-only first with an **Edit** button, with the same checklist, subtasks, comments, files, priority, reminder and repeat.

| | |
|---|---|
| **Where to find it** | Sidebar → **Work** → **My to-do**. A red badge beside the entry counts your overdue to-dos. |
| **Who can use it** | Technician and administrator accounts with at least **Read** on **Tickets, assets & docs**. A module-only login does not see the entry or the page. There is no switch to turn it on. |
| **What it needs** | RivetCore 1.0.0-rc.83 and database version 2.6.257 (**Administration → Update** runs the database step). Until then the page says the list needs a database update. |

![My to-do list in the List view with numbered call-outs](images/work/24-todo-list.png)

*Figure 14 — The **List** view. (1) **My to-do** with the overdue badge. (2) The four views. (3) The add row. (4) Search. (5) **Starred only**. (6) A group heading with its count. (7) The star.*

The heading shows how many to-dos are open, how many are overdue and how many are due today, with the reminder "only you can see this list".

**Add a to-do.** Type a title in the add row, choose **No date**, **Today** or **Tomorrow** (or pick a date, which wins over the buttons), tick **Star** for a high-priority item and click **Add**. Open the to-do afterwards to add a description, labels, checklist and the rest.

**Complete, star and open.** Click the circle to complete a to-do, and again to reopen it. Click the star to mark it high priority (the star is the **High** priority; a starred item shows a filled star). Click a title to open the task pop-up.

**Search and filter.** The search box filters the List, Board and Schedule views as you type, on the title and description. **Starred only** shows high-priority items. Both filters work together. The Calendar view has neither.

#### The four views

Use the buttons at the top right to switch. Each view shows the same to-dos.

| View | What it shows |
|---|---|
| **List** | Groups by when the to-do is due: **Overdue**, **Today**, **Tomorrow**, **This week**, **Later** and **No date**. Done items sit in a collapsed **Done** group with a **Clear done** button that removes them after you confirm. |
| **Board** | One lane per status: **To do**, **In progress**, **Back burner** and **Done**. Drag a card to another lane to change its status, or up and down to reorder it. Dropping on **Done** completes it. |
| **Schedule** | One column per due date bucket: **Overdue**, **Today**, **Tomorrow**, **Later** (this week and beyond), **No date** and **Done**. Drag a card to another column to change when it is due. Dropping on **Done** completes it. |
| **Calendar** | A month grid with each to-do on its due date. Click an entry to open it. Use the arrows to change month and **Today** to come back. Entries past due are shaded red and done ones are struck through. To-dos without a date are not shown, and a note says how many. |

![The Board view with the Back burner lane](images/work/25-todo-board.png)

*Figure 15 — The **Board** view. (1) The **Back burner** lane, for items you are parking. (2) A card: tick, title, due date, subtask and checklist counts, star.*

![The Schedule view](images/work/26-todo-schedule.png)

*Figure 16 — The **Schedule** view. (1) The **Today** column.*

![The Calendar view](images/work/27-todo-calendar.png)

*Figure 17 — The **Calendar** view. (1) Today. (2) An overdue entry.*

A card or row also shows small facts under the title: the due date (red when overdue, amber for today), the priority when it is set and is not High, the subtasks done out of the total, and the checklist items done out of the total.

![A to-do in the task pop-up](images/work/28-todo-popup.png)

*Figure 18 — A to-do opened from the list. (1) **Edit** switches the pop-up to the editing form.*

#### How a to-do differs from a project task

- **Status lanes differ.** A to-do uses **To Do**, **In Progress**, **Back Burner** and **Done**. **Blocked** exists only on project tasks, and **Back Burner** only on to-dos.
- **No assignees.** The **Assigned To** and **Also assigned to** fields are hidden in the edit form, because the to-do is yours. The read-only pop-up shows **Assigned to** as **Unassigned**. Nobody else is notified about it.
- **Private.** Nobody else can open a to-do, an administrator included; to everyone else it looks like a task that does not exist. It never appears on a project page, the Kanban board or the Gantt tab.
- **Subtasks stay private.** A subtask of a to-do belongs to its parent and is private with it.

#### Copied from the first to-do list

An earlier build of the to-do list lived in RivetCore's own to-do module. When the database moves to 2.6.257 the items of that list are copied across once, if you have no to-dos in the new list yet: title (cut at 255 characters), due date, notes (as the description), done state and owner, with a star becoming **High** priority. Deleted items are left out, and the old rows stay where they are but are no longer used. The copy does not run again, so changes made later in either place do not carry over.

### See the schedule on the Gantt tab

Open the **Gantt** tab and choose **Day**, **Week** or **Month**.

![The Gantt tab](images/work/07-project-gantt.png)

*Figure 19 — The Gantt tab. (1) Zoom. (2) A task bar; the dark part is progress. (3) A milestone diamond. (4) Today.*

A summary line above the chart reads "Nothing overdue" or "N overdue of M unfinished", with a key for **Progress**, **Remaining** and **Overdue**; bars past their end date and not finished are red. Only tasks with both a start and a due date appear, plus milestones with a due date. Drag a bar to move it, drag its ends to change the dates, or drag the progress handle. Changes save at once and need Modify.

A project with no task that has both dates shows a centred hint instead of an empty grid: "No scheduled tasks yet. Add a start and due date to a task to see it on the timeline."

![The Gantt tab of a project that has no scheduled task](images/work/23-gantt-empty.png)

*Figure 20 — The empty Gantt tab.*

### Link tickets to a project

- **New → Ticket** creates a ticket already linked to the project.
- **Link → Open Ticket** lets you tick open tickets that are in no project yet, then **Link Ticket(s)**.
- **Link → Closed Ticket**: type the ticket number. The ticket must belong to the project's department.
- On a ticket, use **Edit** and its **Project** field to change the project. Only open projects are offered.

### Close and archive a project

![Closing and archiving](images/work/10-close-archive.png)

*Figure 21 — The Closed list with the **Action** menu open. (1) **Closed**. (2) **Action**. (3) **Archive**.*

1. **Close:** the **Close** button appears in the project header when every linked ticket is closed or resolved, or the project has no tickets. Tasks are not checked. A closed project can no longer be edited.
2. **Archive:** in the **Closed** list open **Action → Archive**, or use the project's **⋮** menu.
3. **Find archived projects:** click **Closed**, then **Archived**.
4. **Restore:** in the archived list choose **Restore**; the project returns to **Closed**.
5. **Delete:** in the archived list choose **Delete** (Full access). Its tickets are not deleted.

### Projects in a department workspace

![Projects inside the Production department](images/work/11-department-projects.png)

*Figure 22 — Projects in a department workspace. (1) **Projects** in the sidebar with its open count. (2) The department header. (3) **New Project**.*

A project with **No Department** is not listed in any department; find it at **Work → Projects**.

## Set up project templates (administrators)

A project template is an ordered list of ticket templates. Each ticket template carries its own task checklist.

![A project template](images/work/09-project-template.png)

*Figure 23 — A project template. (1) **Add Ticket Template**. (2) Ticket templates in order. (3) Their tasks.*

1. Create the ticket templates and their tasks under **Administration → Templates → Ticket templates** (see [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md)).
2. Go to **Administration → Templates → Project templates** and click **New Project Template**.
3. Open the template and click **Add Ticket Template**. Pick one and an **Order** number. Drag the handle to reorder or click **X** to remove.
4. To change the numbering, go to **Administration → Settings → Workflows → Projects** and edit **Project Prefix** and **Next Number**. Existing projects keep their numbers.

Template tasks only supply a name and an estimate; priority, labels and owners are added after the project is created. Changes to a template affect only projects created afterwards.

## Reference

| Project state | How it is set | Where it shows |
|---|---|---|
| Open | New projects | **Open** list, sidebar count |
| Closed | **Close** | **Closed** list, with a **Completed** date |
| Archived | **Archive** on a closed project | **Closed** plus **Archived** |

| Priority | Colour |
|---|---|
| None | Grey, no badge on the card |
| Low | Green |
| Medium | Amber |
| High | Orange |
| Urgent | Red |

| Task limits | Value |
|---|---|
| Description, comment | 20,000 characters |
| Checklist item, subtask name, task name | 255 characters |
| Files per task | 50, up to 25 MB each |
| Repeat interval | 1 to 999 days, weeks, months or years |
| Subtask depth | One level |

Task data is also available through the API under the `/tasks` family (scopes `api:tasks:read`, `api:tasks:write`, `api:tasks:delete`); see the [API reference guide](111-api-reference-guide.md).

## Tips and good practice

- Put every ticket for a job into the project as it is raised, so the progress bar means something.
- Give each task an owner and both dates: the Kanban card shows the owner and the Gantt needs both dates.
- Use priority sparingly: if everything is Urgent the filter stops helping. Filter to **High** at the weekly review.
- Use a checklist for steps one person does, a subtask for a step someone else owns, and a comment for anything you would otherwise say in a chat.
- Use milestones for phases that end with a decision, such as "plan approved".
- Use a template for jobs you repeat, then add dates and owners on day one.
- Close a project only when the work is done; you cannot edit it afterwards.

## Related guides

- [Calendar and appointments](21-calendar-and-appointments.md)
- [Departments and people](22-departments-and-people.md): department workspaces
- [Working a ticket](11-working-a-ticket.md): tickets, time and appointments
- [Ticketing setup, templates and categories](92-ticketing-setup-templates-and-categories.md): ticket and project templates
- [Users, roles and department logins](80-users-roles-and-department-logins.md): who gets Modify or Full access
