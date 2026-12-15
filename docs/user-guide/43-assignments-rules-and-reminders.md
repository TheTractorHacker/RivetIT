# Training: Assignments, Rules and Reminders

Once a course is published (see [Training: Courses and Content](41-courses-and-content.md)), this is where you decide who has to take it and by when. An **assignment** says one person owes one course by one date. A **rule** is a standing requirement ("everyone in Production completes HazCom within 30 days") that creates and maintains assignments for you. This guide covers both, the people who can be assigned (the training **roster**), the **Locked courses** page, and how people are reminded.

| | |
|---|---|
| **Where to find it** | Sidebar → **Training** → **Assignments** (two tabs: **Assignments** and **Rules**), **People**, and **Locked courses**. Training is an app-level menu; there is no Training menu inside a department workspace. |
| **Who can use it** | Permission **Training**. **Read** (1): see assignments, rules and the roster. **Modify** (2): also **Assign training**, **Extend…**, **Waive…** (with an end date), **Reset progress…**, **Un-waive…**, **Recalculate now**, and **Locked courses**. **Full** (3): also create and archive rules, **Reset (take again)…**, waive with no end date, and change the roster, hire dates and job groups. Read and Modify only see people in the departments ticked on the user's **Access** tab (**Administration → Users**); with no ticks they see nobody. Full and administrators see every department. |
| **Turn it on** | An administrator switches on **Administration → Settings → Modules → Show Training (LMS)**. Nothing useful appears until at least one course is published. |

## What it's for

- **Assign** a course to named people (**Assign training**), or to a whole group with a **rule**.
- **Track** who is overdue, who is due soon and who has not started.
- **Excuse** someone for a while (**Waive**), give them more time (**Extend**) or let them start over (**Reset progress**).
- **Remind** people. They see their required courses on the kiosk and on the **Training** tab of the Department Portal, and agents can get a daily in-app digest.

Employees do the courses themselves, on a training kiosk or from the portal; see [The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md). What they finish becomes a record, covered in [Records, Sessions, Certificates and Reports](44-records-sessions-certificates-and-reports.md).

## How the pieces fit together

1. A **rule** or an **Assign training** action creates an **assignment** for each matching person: one person, one course, one due date.
2. The employee finishes the course, or the office records it (external card, paper record, class, practical evaluation). That writes a **record**.
3. The record closes the open assignment as **Completed**. A course that expires (for example "valid 12 months") gets a renewal assignment on its own before the record runs out. How early is set on the course, not on the rule.
4. The **Overview** and **Reports** are calculated from assignments and records, so they are always current.

Everyone who belongs to a department is on the training **roster** automatically. People without a department, and people you exclude, are not (see [The roster and job groups](#the-roster-and-job-groups)).

## A quick tour

### The Assignments list

![The Assignments list opened on the Overdue view, with numbered call-outs on the status buttons, search, department filter, row menu, Assign training and Recalculate now](images/training-delivery/01-assignments-list.png)

*Figure 1 — Training → Assignments. The page opens on **Overdue** when anything is overdue.*

1. **Status buttons**, each with a count where it helps. See the [status table](#assignment-statuses).
2. **Search people or courses**.
3. **All departments** and **All courses** filters. The address changes as you filter, so you can share the filtered view as a link.
4. The row menu (three dots): **Extend…**, **Waive…**, **Reset progress…** and **History**. Completed rows offer **Reset (take again)…** (Full); waived rows offer **Un-waive…**.
5. **Assign training** (Modify).
6. **Recalculate now** (Modify). See [Recalculate now](#recalculate-now).

The columns are **Person** (with their job title), **Department**, **Course**, **Why** (the name of the rule that created it, or "Assigned by hand"), **Due**, **Status** and **Days overdue**. An extended row shows "moved from" the original date.

New in 26.10: with no explicit filter the list opens on **Overdue** instead of the whole open pile. The red number beside **Assignments** in the sidebar is the number of overdue assignments in your scope.

![The Assignments list showing every status with the All button selected](images/training-delivery/02-assignments-all.png)

*Figure 2 — **All** shows every assignment, finished or not.*

![The row menu of an overdue assignment with Extend, Waive, Reset progress and History](images/training-delivery/03-row-menu.png)

*Figure 3 — The row menu on an overdue assignment.*

## Common tasks

### Assign a course to specific people

1. Go to **Training → Assignments** and click **Assign training**.
2. Under **People**, type a name, title or department and pick each person. Only people on the roster in your departments are listed. You can add up to 200.
3. Choose the **Course or document**. Documents to sign are listed in their own group. The line under the box shows the version, estimated time, pass mark and validity.
4. Set the **Due date** (it cannot be in the past), or use **In 7 days**, **In 14 days** or **In 30 days**. Add a **Note** if you want the reason to show on the assignment.
5. Click **Assign to N people**.

![The Assign training side sheet with two people chosen, HazCom selected and a due date](images/training-delivery/04-assign-training.png)

*Figure 4 — Assign training. Nothing is assigned until you press the button.*

People who already have this course open or hold a current record are skipped, and the result tells you who was assigned and who was not. Each use of **Assign training** is stored as a one-time rule; find it under **Assignments → Rules → Made by hand**.

You can also start from a person: **Training → People** → row menu → **Assign training…**, or the **Assign training** button on a transcript.

### Extend a due date

1. In the list, open the row menu and choose **Extend…**.
2. Pick the **New due date** (after today) and write a **Reason** (at least five characters).
3. Click **Move due date**.

![The Extend due date side sheet showing the person, course, current due date and a reason](images/training-delivery/05-extend-due-date.png)

*Figure 5 — Extend due date. The original due date stays on record and shows as "moved from" under the new one.*

### Waive an assignment

A waiver says this person does not have to take this course for now. They are not asked to do it and are left out of the compliance numbers.

1. Row menu → **Waive…**.
2. Set **Waive until** and give a **Reason**.
3. Click **Waive**.

![The Waive assignment side sheet with an explanation of what waiving does](images/training-delivery/06-waive.png)

*Figure 6 — Waive assignment.*

Modify users must give an end date within one year. Only Full users may leave the end open or go further out. When a waiver ends, the assignment comes back. To end one early, open the waived row's menu and choose **Un-waive…** (Modify).

**Note.** The **Waive** sheet says "A waiver cannot be ended early, so prefer an end date", yet **Un-waive…** exists on a waived row. Treat the sheet's sentence as advice to set an end date, not as a limit.

![The Waived view of the Assignments list with one waived row](images/training-delivery/09-waived-list.png)

*Figure 7 — The **Waived** view.*

### See what happened to an assignment

Row menu → **History** shows the person, course, rule, due date, original due date and every event (assigned, extended, waived, completed, reset) with who did it and when.

![The Assignment history side sheet with the assignment facts and a What happened timeline](images/training-delivery/07-assignment-history.png)

*Figure 8 — Assignment history. **Reset progress…** is also offered from here.*

### Restart someone's progress, or let them take a course again

- **Reset progress…** (Modify, open assignment). The person's unfinished kiosk run is abandoned. Their next sign-in starts at lesson 1 with fresh tries, and earlier tries stay in the history but no longer count. The side sheet shows what will be cleared (when the run started, progress so far) and lets you pick a **New due date (optional)**. A **Reason** is required. Use it when someone is stuck or the content changed under them.
- **Reset (take again)…** (Full, completed assignment). This **voids the record**, which revokes its certificate, and gives the person a new assignment. It works only while the record is still their latest one, and voiding cannot be undone.

![The Reset progress side sheet showing what will be cleared, an optional new due date and a required reason](images/training-delivery/08-reset-progress.png)

*Figure 9 — Reset progress.*

### Unlock a course someone cannot continue

A kiosk course locks when a learner uses up the tries on a must-pass quiz or quick check, or when a lesson video changed or disappeared. **Training → Locked courses** (Modify) lists these runs with the person, course, why, and since when.

![The Locked courses page with one locked run and the buttons Give 1 more try and Restart on current version](images/training-delivery/15-locked-courses.png)

*Figure 10 — Locked courses. The demo row has no recorded tries, so it reads "0 used".*

Each row has two buttons, each asking for a reason:

- **Give N more try** lets the learner take the quiz again (you pick how many extra tries, 1 to 5).
- **Restart on current version** abandons the run and starts it again on the current published version of the course.

The department filter at the top narrows the list.

## Rules

Rules are for standing requirements. A rule looks at the roster, finds everyone who matches, assigns them, and keeps doing so for people who join or move later.

![The Rules tab listing active rules with who they cover, how many people match and how many are open and overdue](images/training-delivery/10-rules-list.png)

*Figure 11 — Assignments → Rules.*

1. The view buttons: **Active**, **Made by hand** and **Archived**.
2. **New rule** (Full).
3. **People**: how many people match, and how many of those are open and overdue. Click the open or overdue number to see those assignments.

The other columns are **Rule**, **Course**, **Who**, **Due** (the days for current staff and for new hires, and the renewal period) and **Created**. A rule's row menu has **Open**, **View assignments** and, for Full users, **Archive…**.

![The Made by hand view of the Rules tab listing the one-time rules that Assign training created](images/training-delivery/11-rules-made-by-hand.png)

*Figure 12 — **Made by hand** lists the one-time rules that **Assign training** creates.*

### Create a rule that assigns automatically

1. Go to **Training → Assignments → Rules** and click **New rule** (Full).
2. Under **1 What**, choose the course or document. Only published courses can be required, and the course cannot change after the rule is saved.
3. Under **2 Who**, click **Add condition** and choose what to match on. People must match **all** the condition types you add, and any of the values inside one type.
4. Under **3 When**, set how many days current staff have and how many days after hire new hires have. **Required** counts the assignment toward compliance and shows it on the kiosk as a must-do. **Assign once only** stops a renewal being assigned when the record expires.
5. Check the **Preview** on the right. It says how many people match and how many will be assigned, and lists them. The **In plain words** box restates the rule as a sentence.
6. The rule name fills itself in from the course and who it applies to; type your own if you prefer. Click **Save rule**. Assignments are created straight away.

![The Add condition menu on a new rule, offering Department, Job position, Work location, Job group, Specific people and Everyone on the roster](images/training-delivery/13-rule-add-condition.png)

*Figure 13 — **Add condition** offers five ways to say who, plus **Everyone on the roster**.*

![A new rule for the IT Acceptable Use Policy limited to Engineering, with the preview showing three people who will be assigned](images/training-delivery/14-rule-new-preview.png)

*Figure 14 — A new rule, not yet saved. (1) The name fills in itself. (2) The preview lists who will be assigned. (3) Current staff are due within the days you set.*

The condition types:

| Condition | Matches |
|---|---|
| **Department** | People in one or more departments (the same as picking a department group). |
| **Job position** | Job positions from Odoo, such as Welder. Needs the Odoo link ([Training administration and Odoo](47-training-administration-and-odoo.md)). |
| **Work location** | Work locations from Odoo, such as Main Shop. Needs the Odoo link. |
| **Job group** | A group you made, or a department's own group. See [job groups](#the-roster-and-job-groups). |
| **Specific people** | People picked by name. |
| **Everyone on the roster** | Replaces the other conditions. |

**New hires only** limits the rule to people whose hire date is on or after the day you save it. It uses the hire date held on the person's transcript, or filled from Odoo when that is switched on (**Administration → Training → Compliance & assignments**).

Editing an existing rule works the same way. This is the Workplace Safety rule from the demo, with its preview of thirteen matching people:

![The rule editor for an existing rule, with call-outs on the course, the who conditions and the live preview](images/training-delivery/12-rule-editor.png)

*Figure 15 — An existing rule. (1) The course. (2) The conditions. (3) The preview: 13 people match, none still to assign, eight current and five already assigned.*

A rule's course cannot be changed. To change it, archive the rule and make a new one. **Archive…** (Full) stops a rule assigning. Open assignments that no other rule requires are cancelled; completed records stay.

### Recalculate now

Assignments update automatically when a rule is saved, a person joins or changes department, or a record is written, and nightly. **Recalculate now** (Modify) re-checks every rule against the current roster and records. Use it after a bulk change in Organization. A toast says what changed.

## The roster and job groups

**Training → People** has four tabs: **Roster**, **Job groups**, **Trainers** and **Odoo links**.

![The Roster tab with search, a department filter and per-person training roster and Odoo link columns](images/training-delivery/16-people-roster.png)

*Figure 16 — Training → People → Roster. (1) Search by name or title. (2) Department filter. (3) The row menu.*

The roster shows each person's department, job and location (from Odoo), **Hire date** ("starts in 10 days" for a future hire), **Training roster** status and **Odoo link** status. The row menu (Full) offers **Exclude from training…** (takes the person out of every rule and the compliance numbers; a reason is required), **Include on the roster…** (for someone with no department), **Back to automatic…**, **Set hire date…** or **Change hire date / Rehired…**, and **Assign training…** (Modify). **Open transcript** and **Assignments** jump to that person.

New in 26.10: **Archive…** and **Restore…** on a roster row archive or restore the person's contact. It needs Training Full and write access to Departments, and an archived person leaves every rule.

The **Odoo link** column is only meaningful if your company uses the Odoo integration; see [Training administration and Odoo](47-training-administration-and-odoo.md).

![The Job groups tab showing a hand-made group and one automatic group per department](images/training-delivery/17-job-groups.png)

*Figure 17 — Job groups. **Your groups** are made by hand; **Department groups** are kept in sync automatically.*

A **job group** is a set of people a rule can target across departments, such as "Forklift operators". It can be made from job titles (new people with a matching title join automatically), from named people, or both. **New job group** and **Edit** need Full. Every department also has a group made for you; targeting one is the same as a **Department** condition.

## Reminders

Employees are not emailed by Training. They see overdue and due-soon courses in three places:

- At a kiosk, on **My training**, oldest overdue first (see [The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md)).
- On the **Training** tab of the Department Portal.
- Anyone who works with Training sees the red count on **Assignments** in the sidebar.

Agents can also get a daily in-app digest. It is off by default. Someone with Training at Full or an administrator turns it on in **Administration → Settings → Training → Reminders & automation → Reminder digests** (or **Training → Training settings** for Full users who are not administrators).

![The Reminder digests card, switched off, with the days of the week and the escalation threshold](images/training-delivery/18-reminder-digests.png)

*Figure 18 — Reminder digests. **Send daily Training digests** is off until you switch it on.*

Each person with Training access gets one in-app notification a day (the bell, and the phone app if they allow Training notifications) listing overdue, due-soon and renewal-due training for the departments they can see. **Send on** picks the days of the week. Training managers and administrators also get a separate note about people overdue more than **Tell Training managers about people overdue more than (days)** (default 14). **Preview today's digests** shows what would go out. No email is sent. Digests only go to people with RivetIT accounts and department access, and they go out after the daily Training worker runs (early morning); see [Training administration and Odoo](47-training-administration-and-odoo.md) for the worker.

## Reference

### Assignment statuses

These are the buttons on the Assignments list.

| Status | Meaning |
|---|---|
| **Overdue** | Open, and the due date has passed. |
| **Not qualified** | Open renewals whose earlier certificate has already expired. The button appears only when there are some. |
| **Due soon** | Open and due within the "due soon" window (default 30 days; **Administration → Settings → Training → Compliance & assignments**). |
| **Open** | Not finished and not waived. Includes overdue and due soon. |
| **Waived** | Excused for now. Not counted in compliance. |
| **Completed** | A record closed it. |
| **Cancelled** | No longer required, for example the rule was archived or the person left the roster. |
| **Cancelled while overdue** | Cancelled after its due date had passed. Kept so late work is not hidden. |
| **All** | Everything. |

### Who can do what

| Action | Level |
|---|---|
| See assignments, rules, roster, job groups | Read |
| Assign training, Extend, Waive (end date within a year), Un-waive, Reset progress, Recalculate now, Locked courses | Modify |
| Reset (take again), waive with no end date, create and archive rules, exclude or include people, hire dates, job groups, archive people | Full |

## Tips and good practice

- Prefer rules over repeated manual assignments. A rule keeps up with new hires and renewals.
- Use **Waive** with an end date. An ended waiver brings the assignment back.
- Write a real reason when extending or waiving. It shows in the history during an audit.
- Do not use **Reset (take again)** to fix a typo. It voids the record and revokes the certificate.
- Check the preview before saving a rule. "Will be assigned" is who gets a new assignment right now.
- Give department supervisors Training **Modify** and tick their departments on their **Access** tab.

## Related guides

- [Training: Courses and Content](41-courses-and-content.md)
- [Training: Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md)
- [Training: Records, Sessions, Certificates and Reports](44-records-sessions-certificates-and-reports.md)
- [Training: Kiosks, Devices, PINs and Fleet Links](45-kiosks-devices-pins-and-fleet-links.md)
- [Training: Administration and Odoo](47-training-administration-and-odoo.md)
