# People import, lifecycle workflows and HR requests

This guide covers the administrator side of managing people: loading many people from a spreadsheet, building onboarding, offboarding, role-change and department-transfer checklists that can wait on each other, ask for approval and even do some of the work themselves, starting them for one person or many, and approving requests that managers send from the employee portal. The org chart that draws the reporting lines has [its own guide](24-org-chart.md).

| | |
|---|---|
| **Where to find it** | Click your name (top right) → **Administration** → **Tags & Categories** → **People & workflows**: **People import** and **Employee workflow templates**. Department checklists are under **Templates** → **Onboarding templates**. Workflows are started from a person's page (the **Workflows** card). HR requests are at Sidebar → **Service Desk** → **HR requests**. |
| **Who can use it** | Administration pages are for administrators. Starting and working a checklist, bulk starting, the People import page and approving HR requests need **Modify** on the **Departments** module. The settings cards on the template page (automatic start, Odoo, Okta) are for administrators only. |
| **Turn it on** | Nothing to turn on for imports and manual checklists. **Start workflows automatically** is off until you tick it. **HR requests** appear in the sidebar once an administrator ticks **Allow HR requests from the portal** under Administration → Settings → Employee portal. |

For the everyday people screens, see [Departments and people](22-departments-and-people.md).

> **New in 26.10.** Checklists are now real workflows: tasks can wait for other tasks, have an assignee and due date, need an approval, or run an automated action; templates can ask an onboarding form and include tasks only for some people; automated tasks can be delayed; there are Role change and Department transfer templates; a dry-run **Preview**; **Start for many people**; and automatic starts from hire and leaver events. People import now changes only the columns you supply. Starting a workflow opens its run page. HR requests from the portal are new in 26.10.83.

## What it's for

- **People import** creates or updates many people from one CSV file, with a preview you approve first.
- **Employee workflow templates** are reusable procedures for a person's whole life at the company: **Onboarding**, **Offboarding**, **Role change** and **Department transfer**. Starting one against a person copies its tasks onto a **run** that people work through and that the app can partly carry out.
- **HR requests** let a manager ask for a workflow from the portal while an agent stays in control of what actually starts.
- **Onboarding templates** (department level) set up a whole department rather than a person.

## People import

1. Open **People import**. The page is titled **People Import**.
2. Click **Download a sample CSV template** and fill it in.
3. Click **Choose File**, pick your CSV, then click **Preview Import**. Nothing is saved yet.
4. Read the preview. Fix your file and start again if needed.
5. Click **Approve & Import N Row(s)**, or **Cancel, Start Over**.

![The People Import page with call-outs on the sample template link, file chooser and Preview Import button](images/organization/18-people-import.png)

*Figure 1 — Download the template (1), choose the file (2), Preview Import (3).*

The first row must be a header row. Column order does not matter; columns are matched by name.

| Column | Required | Notes |
|---|---|---|
| `name` | Yes | Full name. |
| `email` | Yes | A valid address, unique within the file. |
| `department` | Yes | Must match an active department name exactly. |
| `employee_id`, `job_title`, `phone`, `mobile` | No | |
| `manager_email` | No | The manager must already exist when you preview. Import managers in an earlier file. |
| `site` | No | A location of that department or a shared site linked to it. |
| `start_date` | No | `YYYY-MM-DD`. |
| `employee_type` | No | employee, contractor, vendor, intern or service_account_owner. |
| `employment_status` | No | pre-hire, active, leave, suspended, transfer_pending, termination_pending, terminated or archived. Blank means active. |
| `work_arrangement` | No | remote, hybrid or onsite. |

![The import preview with one row to create, one to update and one skipped, and the Approve button](images/organization/19-people-import-preview.png)

*Figure 2 — The preview: summary (1), Create (2), Update (3), Skip (4) and Approve (5).*

Each row gets an action. **Create** adds a person. **Update** changes an existing one, matched on **employee ID** first and then on **email**. **Skip** (red) is not imported; the **Errors** column says why, for example `Department "Purchasing" not found`.

Things to know:

- **An update changes only the columns that have a value.** A blank cell keeps what is stored (earlier versions blanked it). Name, email and department are always written, so check the `department` of existing people.
- Importing an existing person with a different `department` moves them to that department. For one person, **Move department** on the People list is simpler (see [Departments and people](22-departments-and-people.md#move-a-person-to-another-department)).
- Imported people have no **Department / Group** text, are not primary contacts and get no portal login.
- If the file contains new people and an active onboarding template exists, the preview offers **Also start an onboarding workflow for the N new person(s)**. It applies only to people this import created, and a template with a required onboarding-form question cannot be used here; use [Start for many people](#start-a-workflow-for-many-people).
- Each row that creates a hire, a leaver, a new job title or a department move is checked for [automatic workflow starts](#start-workflows-automatically).
- Previewing and approving are both recorded in the audit log.

## Workflow templates

Open **Employee workflow templates**.

![The template list with the automatic-start card, starter templates and four template types](images/organization/25-workflow-template-list.png)

*Figure 3 — Automatic start card (1), **Start for many people** (2), a starter template button (3), a Type badge (4).*

The list shows each template's **Name**, **Type** (**Onboarding**, **Offboarding**, **Role change** or **Department transfer**), number of **Tasks** and **Status** (**Active** or **Inactive**). Use the gear or the name to open a template and the **...** menu to **Edit** or **Archive** it. Archiving hides a template; runs already started stay.

**Built-in starters** (one button per type) install an inactive template with sensible tasks. Edit it, then tick **Active** before use.

### Create a template

1. Click **New Template**.
2. Enter a **Template Name**, choose the **Type** and add a **Description**. Click **Create**.
3. Add its tasks (below). A template must be **Active** to be started by hand or by an event rule.

Editing a template never changes runs already started, because each run keeps its own copy of the tasks.

### Add tasks

Fill in **Add Task** on the template page and click **Add Task**. Use the arrows to reorder tasks and the red bin to remove one.

![The advanced template with call-outs](images/organization/26-advanced-template.png)

*Figure 4 — A template using the advanced options. (1) The **Onboarding form** summary. (2) An **approval** task. (3) An **automated** task. (4) **Waits for**. (5) A delayed task. (6) A condition.*

![The Add Task form with an automated action selected](images/organization/27-template-task-form.png)

*Figure 5 — The Add Task form. (1) **Task type**. (2) **Waits for**. (3) **Due (days)**. (4) **Action**. (5) **Delay (days)**. (6) **Only for some people (conditions)**.*

| Option | What it does |
|---|---|
| **Title** | Required. |
| **Category**, **Owner label**, **Instructions** | Free-text labels and guidance shown on the run. |
| **Required** | An optional task never blocks the run from completing. |
| **Task type** | **Manual (a person ticks it off)**, **Approval** or **Automated action**. |
| **Waits for** | Tasks that must be completed or skipped first. Until then the task is **blocked**. Ctrl/Cmd-click to pick several. A loop is refused. |
| **Assignee** | An active agent responsible for the task. **Nobody (label only)** keeps the owner label. |
| **Due (days)** and **Counted from** | A number of days, negative for before, counted from **Workflow start**, **Employee start date** or **Employee end date**. With no date on the person it falls back to the workflow start. The run marks tasks **Due soon** (within 24 hours) and **Overdue**. |
| **Approver** | For an approval task: **The employee's manager**, **A specific user** or **Anyone with a role**. |
| **Action** | For an automated task: what to do (below). |
| **Delay (days)** | Automated tasks only. Run no earlier than N days after the **Counted from** date. |
| **Only for some people (conditions)** | Departments, job-title words, employee types and form answers. A task is copied onto a run only if the person matches every box that is filled in; otherwise it does not exist on that run. |

### Approval tasks

The workflow waits at an approval task until the approver decides, and tasks that wait for it stay blocked. The approver is the employee's manager (through the manager's portal-linked agent login), a chosen user or anyone holding a role. Administrators can always decide, and when no approver can be found they are the approvers, so a run never gets stuck. A decision records who, when and a comment.

A **rejection pauses the whole run** and notifies whoever started it and the task's assignee. Reopen the task to ask again, or an administrator can skip it to carry on (recorded as an override).

### Automated actions

The actions you can choose depend on the template type.

| Action (as labelled) | Types | What it does |
|---|---|---|
| **Create a ticket** | all | Opens a ticket in the person's department. Subject and details accept placeholders. |
| **Send an email** | all | Puts one email on the outgoing mail queue: to the employee, the manager or one fixed address. |
| **Notify an agent** | all | In-app notification to one agent or every agent. |
| **Send a webhook event** | all | Emits an event (default `workflow.task_webhook`) that webhooks subscribed to it deliver. A task never holds a URL itself. |
| **Disable the employee's portal login** | offboarding | Archives the portal login. Nothing is deleted. |
| **Assign a device to the employee** | all | Takes one unassigned laptop (or the type and stock status you set, default **Ready to Deploy**) from the person's own department, links it to them and sets the status after (default **Deployed**). Two workflows cannot take the same device. With none in stock it becomes a manual task. |
| **Collect the employee's devices** | all | Unlinks every device assigned to the person and sets the status after. |
| **Archive the employee's record and portal login** | offboarding | Archives the person (not a delete). A primary contact is refused. Combine with **Delay** for "30 days after the end date". |
| Entra: create the account, add to groups, assign or remove licences, disable the account, set the mailbox automatic reply | various | Changes accounts in Microsoft Entra ID. **Off unless an administrator ticks "Allow RivetIT to change Entra accounts"** under Administration → Settings → Integrations → Directory Sync. A temporary password is shown once, only to the assigned technician. **UNVERIFIED LIVE:** tested only against a local mock. |
| Odoo: create or archive the employee | onboarding / offboarding | Off unless **Allow workflows to create / archive employees in Odoo** is ticked on the template list. **UNVERIFIED LIVE.** |
| Identity system: create or disable the account, add to groups | various | Only Okta has a connector; the others refuse and become manual tasks. Off until an administrator saves the Okta domain and API token and ticks **Allow workflows to change Okta**. **UNVERIFIED LIVE.** |

When an automated task becomes ready it runs, up to three attempts. If all fail it becomes **action failed**, which is a manual state: an agent finishes the work by hand and ticks it off, or runs it again. A failure notifies whoever started the run. An action never runs twice by itself.

Placeholders for subject, details and body: `{{employee_name}}`, `{{employee_email}}`, `{{employee_title}}`, `{{start_date}}`, `{{end_date}}`, `{{manager_name}}`, `{{manager_email}}`, `{{department}}`, `{{template_name}}`, `{{run_id}}`, `{{task_title}}` and any form answer as `{{var.field_name}}`.

### Built-in presets

On a template page, **Add a built-in preset** adds ready-made tasks: **Notify the manager**, **Phone extension**, **Building access** (manager approval, then the badge task), **Assign a laptop from stock**, **Collect equipment** and **Archive the record 30 days after the end date**. Presets are ordinary tasks you can edit, adding one twice adds nothing, and none of them uses an Entra, Odoo or connector action.

### Ask questions with an onboarding form

On **Edit Template**, the **Onboarding form** holds up to 12 questions that the person starting the workflow answers.

![The Edit Template pop-up with the onboarding form fields](images/organization/28-template-onboarding-form.png)

*Figure 6 — **Active** (1), a field name (2), its type (3) and the choices for a **Choose one** question (4).*

Each question has a **field_name** (lower-case letters, digits and underscores), a **Question**, a type (**Text**, **Yes / no**, **Choose one**, **Date**), choices for **Choose one**, and **Required**. An answer is available as `{{var.field_name}}` in action text and in task conditions such as `needs_laptop = yes`. Event rules cannot ask questions: they take the defaults, and a required question with no default stays empty.

## Start a workflow for a person

1. Open the person (for example from **People**).
2. In the **Workflows** card, choose a template in **Select workflow**. Templates are labelled with their type, such as **[Onboarding]**. If the template has an onboarding form, its questions appear.
3. Answer the questions, then optionally click **Preview** to see what would happen.
4. Click **Start**. RivetIT opens the run page.

![The Workflows card with a template chosen and the onboarding form showing](images/organization/29-start-workflow-form.png)

*Figure 7 — The template (1), onboarding form (2), **Preview** (3) and **Start** (4).*

If the card says no templates exist, an administrator must create an active one first.

### Preview (dry run)

**Preview** shows which tasks would run, in what order, with due dates resolved and what each automated task would do with placeholders filled in. It writes nothing, sends nothing and queues nothing. Tasks left out for this person are listed with the reason, and changing an answer and clicking **Update preview** shows the difference. **Start this workflow** at the bottom starts it.

![The preview page with call-outs](images/organization/30-workflow-preview.png)

*Figure 8 — The dry-run banner (1), the **Starts** column (2), **What would happen** (3) and **Start this workflow** (4).*

### Work the run

![A run with an approval, blocked tasks and a scheduled task](images/organization/31-workflow-run-advanced.png)

*Figure 9 — Progress (1), an approval with comment box and decision buttons (2), a blocked task (3), a scheduled task (4) and **run it now** (5).*

The run page shows the person, the type, the status and a progress bar (tasks done out of all). Each task shows badges for **approval** or **automated: …**, the assignee, **Due soon** or **Overdue**, what it is waiting for, and the approver. Under the checklist, an **Activity log** records every attempt of every automated task.

| Task state | Meaning and what you can do |
|---|---|
| Pending | Ready. A manual task has a green tick (complete) and an orange forward button (skip, with a required reason). |
| Blocked | Waiting for other tasks; nothing to do until they are resolved. Reopening a task blocks its dependants again. |
| Running | An automated task is in progress. |
| Scheduled | A delayed task waiting for its date. **Run it now** or **Skip** (which cancels it for good). It cannot be ticked off by hand. |
| Action failed | The action failed three times. Run it again, or do it by hand and tick it off. |
| Approval pending / rejected | Approvers see a comment box with approve and reject buttons. After a rejection use the undo arrow to ask again. |
| Completed / Skipped | Done. The undo arrow reopens it. |

| Run status | Meaning |
|---|---|
| **In Progress** | At least one required task is still open. |
| **Paused** | An approval was rejected. |
| **Completed** | Every required task is done and none were skipped. A required scheduled task keeps the run open. |
| **Completed With Exceptions** | Every required task is resolved but one was skipped. |
| **Cancelled** | Someone clicked **Cancel Workflow** (after a confirmation; it cannot be undone). |

A background job (every 15 minutes) releases scheduled tasks and sends in-app reminders to the assignee, or whoever started the run, for tasks due within a day and overdue ones. It sends no email. Starting, completing, skipping and cancelling appear in the person's **History**.

A simple checklist, with no advanced options, looks like this:

![A simple checklist with completed, skipped and pending tasks](images/organization/23-workflow-checklist.png)

*Figure 10 — The checklist for a new hire. Completed (green tick), skipped with its reason, and pending tasks with the tick and skip buttons.*

## Start a workflow for many people

Open **Employee workflow templates** → **Start for many people**.

![Start a workflow for many people](images/organization/32-bulk-start.png)

*Figure 11 — The template (1), email addresses or CSV text (2), **Preview** (3).*

1. Choose an active template.
2. Paste email addresses, one per line, or upload a CSV with an `email` column (plus one column per onboarding-form question, named by its field).
3. Click **Preview**. Each row shows **Start**, **Skip** (the person already has the workflow open) or **Problem** (an unknown or ambiguous email, a missing answer). Nothing is guessed.
4. Click **Start N workflow(s)**. At most 200 people per batch; each row is checked again when you confirm.

## Start workflows automatically

On the template list, the **Start workflows automatically** card has one switch, **Detect hires, departures, role changes and transfers and let event rules start workflows**. It is off by default; with it off nothing is detected and workflows start only when someone starts them.

When on, these events are raised when a person is edited, imported or synced from Microsoft, Google or Odoo:

| Event | Raised when | Starts a template of type |
|---|---|---|
| `employee.hired` | A person is created as active or pre-hire with a start date within 30 days of today, or becomes active from pre-hire, terminated or archived. | Onboarding |
| `employee.terminated` | The status becomes termination pending or terminated, or an end date is set on someone not already leaving. | Offboarding |
| `employee.role_changed` | The job title changes from one real title to another. | Role change |
| `employee.transferred` | The person moves to another department (**Move department**, import or sync). | Department transfer |

An event on its own starts nothing. Create a rule on **Administration → Settings → Event rules** whose action is **Start an employee workflow** and choose the template (see [Automation and event rules](100-automation-and-event-rules.md)). It is idempotent: while the person has an open run of that template, further events start nothing. A leaver never also raises a role change or transfer.

## HR requests

A manager or department administrator can ask HR for an onboarding, an offboarding or a role change from the employee portal. See [Portal for leads, HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md) for the requester's side and [Recurring tickets, request catalog and approvals](12-recurring-requests-catalog-and-approvals.md) for the service-desk view.

To switch it on, an administrator ticks **Allow HR requests from the portal** under Administration → Settings → Employee portal. **Nothing starts, no person is created and no record changes until an agent approves the request.**

Agents with Modify on Departments work the requests at **Service Desk → HR requests**, and see only requests for departments they can access.

![The HR requests inbox with pending requests](images/organization/34-hr-requests.png)

*Figure 12 — The inbox. The tabs (1) are **Pending**, **Approved**, **Rejected** and **Withdrawn**.*

Each pending request shows what was asked and has a **Workflow to start** list (an active template of the matching type), a **Note** and **Approve** and **Reject** buttons. A rejection needs a note, which the requester sees.

| Request | What **Approve** does |
|---|---|
| Onboarding (new hire) | Creates the person as a pre-hire in the requester's department with the named manager, then starts the chosen template. |
| Offboarding (leaver) | Sets the expected last working day (it anchors the template's due dates) and starts the chosen template. |
| Role change | Starts the role-change template and records the new title and effective date in the run's notes. **The job title is not changed behind HR's back.** |

Approval claims the request first, so two agents cannot both act. If starting fails (for example the named manager has left) the request stays pending with the reason shown. A run of the same template already open for the same person is never doubled. Submit, approve, reject and withdraw are all audited, and eligible agents get an in-app notification when a request arrives (no email).

The portal also has an **Onboarding requests** switch ("Allow onboarding requests from the portal") that creates the pre-hire straight away and either starts a chosen onboarding workflow or opens a ticket with the details.

## Department onboarding templates

**Administration → Templates → People & assets → Onboarding templates** lists checklists for a team that is new to IT support. Each has a name, a count of **Checklist Items** and an optional default contract template.

![An onboarding template's checklist with the add-item box, a drag handle and a row menu](images/organization/24-onboarding-template.png)

*Figure 13 — Add an item (1), drag to reorder (2), edit or delete an item (3).*

1. Click **New Onboarding Template**, enter a name and description and click **Create**.
2. Type each step in **Add a checklist item** and click the tick. Drag the handle to reorder.
3. To use it, create a project for the department (see [Projects and tasks](20-projects-and-tasks.md)) and pick the template in **Template**. RivetIT creates a ticket for the department with your checklist as its tasks.

Deleting an onboarding template also deletes its checklist, and only the Administrator role sees **Delete**.

## Reference

| Permission | What it allows |
|---|---|
| Departments **Modify** | Open the People import, template and bulk pages; start, work and cancel runs; approve HR requests. |
| Administrator | Automatic-start, Odoo and Okta settings; skip an approval; reveal a temporary password if assigned. |

| Limit | Value |
|---|---|
| Onboarding-form questions | 12 per template |
| People per bulk start | 200 |
| Attempts per automated task | 3 |
| Reminder job | every 15 minutes |
| Temporary Entra password | shown once, valid 7 days |

## Tips and good practice

- Start with a built-in starter, edit it, run **Preview** on a real person, then switch the template on.
- Put owners and due dates on tasks so the run page shows who is late.
- Prefer approvals and manual tasks first; add automated actions one at a time and watch the **Activity log** on the first few runs.
- Test imports with two or three rows and read the preview before approving a big file.
- Use **Skip** with a reason instead of leaving tasks pending; the reason stays on the record.
- Keep **Manager** current: manager approvals and the org chart depend on it.

## Related guides

- [Departments and people](22-departments-and-people.md)
- [Org chart](24-org-chart.md)
- [Automation and event rules](100-automation-and-event-rules.md): start workflows from events
- [Directory, Entra, Intune and Odoo](102-directory-entra-intune-and-odoo.md): the Entra and Odoo switches
- [Portal for leads, HR requests and approvals](71-portal-for-leads-hr-requests-and-approvals.md)
- [Projects and tasks](20-projects-and-tasks.md): creating a project from an onboarding template
