# Training: Overview and Permissions

Training is RivetIT's learning management module (LMS). You build courses and required documents, give them to people, collect proof that they were completed, and report on who is up to date. This page is the starting point for all of it: it explains how Training is switched on, who can do what at each permission level, and what every page in the **Training** menu is for. The detailed guides are linked from the map near the end.

| | |
|---|---|
| **Where to find it** | Sidebar → **Training** (the hard-hat icon). **Overview** is the first item. Training is an app-level menu; there is no separate Training menu inside a department workspace. Administrators also have **Administration → Settings → Training**. |
| **Who can use it** | Permission **Training**: **Read**, **Modify** or **Full**. Devices and PINs have their own permission, **Training kiosk**. Administrators always have everything. |
| **Turn it on** | An administrator switches on **Show Training (LMS)** under **Administration → Settings → Modules**. Until then the Training menu is hidden and any Training page says "Training is turned off". |

## What it's for

- **Authoring**: build training courses (sections of lessons with quizzes and an optional final exam) and required documents (a policy people read and sign). Courses are published as numbered versions, so you can always show what someone was taught. See [Training: Courses and Content](41-courses-and-content.md).
- **Quizzes, banks, paths, badges and covers**: reusable question banks, learning paths, achievements and the course cover gallery. See [Training: Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md).
- **Delivery and proof**: assignments and rules, records, certificates, compliance reports, kiosk tablets and the learner experience. These have their own guides, listed in [the map below](#a-map-of-the-training-menu).

Employees never see your work in progress. A course is a private draft until someone with **Training Full** publishes it.

## A quick tour

### The Training menu

![The Training group in the sidebar with call-outs on Overview, the Courses badge, the Assignments badge, Question Library and Devices and PINs](images/training-authoring/01-training-menu.png)

*Figure 1 — The Training menu as an administrator sees it. Someone with a lower permission sees fewer items.*

1. **Overview** is the landing page for Training.
2. The amber number on **Courses** counts courses that need attention: drafts that were never published, and published courses with newer edits that are not published yet. Only people with **Modify** or **Full** see it.
3. **Question Library** is one of the items that need **Modify**. **Achievements**, **Cover Library**, **Locked courses** and **Awarded badges** need it too.
4. The red number on **Assignments** counts overdue required assignments, within the departments the person is allowed to see. Selecting **Assignments** opens the overdue list first.
5. **Devices & PINs** shows only to people who also have the separate **Training kiosk** permission. The whole Training menu needs **Training Read** or higher, so a role that holds only **Training kiosk** gets no Training menu at all.

### The Training overview

**Training → Overview** is the compliance summary. It fills in only once required training has been assigned to people (see [Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md)); until then it says "No required training yet" and offers **New rule** to people with **Full**.

![The Training overview with call-outs on the filters, the overdue banner and the key numbers](images/training-authoring/02-training-overview.png)

*Figure 2 — Training → Overview. The numbers shown are demo data.*

1. Filters for **Department**, **Course** and **Period** (last 3, 6 or 12 months). The line below them says how many people are on the training roster and when compliance was last recalculated.
2. The overdue banner appears when something is overdue and the person has **Modify** or higher. **Work the overdue list** opens Assignments filtered to overdue.
3. The five key numbers: **Compliance**, **Overdue**, **Expiring in 30 days**, **Completions this month** and **Average score**.

Below the key numbers are the **Compliance trend** against your target, **Overdue by age**, a **Department × course** heat map (select a cell to see who is missing), **Expiring soon** (30, 60 or 90 days) and **Recent completions**. **Export CSV** and **Print** are at the top right. The compliance target and the other defaults are set in the Training administration settings; see [Training Administration and Odoo](47-training-administration-and-odoo.md).

## Common tasks

### Switch Training on

1. Sign in as an administrator and go to **Administration → Settings → Modules**.
2. Turn on **Show Training (LMS)** and select **Save**. (The Modules page is described in [Settings Reference](90-settings-reference.md).)

![The Modules page with a call-out on the Show Training (LMS) switch](images/training-authoring/03-modules-switch.png)

*Figure 3 — Administration → Settings → Modules. Call-out 1 is the **Show Training (LMS)** switch.*

The switch appears only after the Training database update has been installed (**Administration → Maintenance → Update**, then **Update Database**; see [Backup, Update, Jobs and Server](93-backup-update-jobs-and-server.md)). If you cannot see it, run the update first. Turning Training off hides the menu and pages but deletes nothing.

### Give someone access to Training

Training access is a **role** permission, the same way every other module is. Open **Administration → Roles**. The role list shows each role's permissions in one line, for example "Training Full · Training kiosk Full".

![The Roles list with a call-out on the Training Manager role](images/training-authoring/04-roles-list.png)

*Figure 4 — Administration → Roles. The Training Manager role holds Training Full, Training kiosk Full and Knowledge base Modify.*

1. Select **New Role** (or open an existing role from its **...** menu).
2. Open the **Permissions** tab. Under the **Training** heading set **Training** and, if the person will manage tablets, **Training kiosk** to the level they need.
3. Optional: pick a preset in **Start from…** to fill the form. It changes the form only; nothing is saved until you select **Create**.
4. Save, then assign the role to the person under **Administration → Users**.
5. For **Read** and **Modify** roles, open the user's **Access** tab and tick the departments they are responsible for (see [Which people a person can see](#which-people-a-person-can-see) below).

![The New Role window on the Permissions tab showing the Training section and the This role will see panel](images/training-authoring/05-role-training-levels.png)

*Figure 5 — The Training group in the role editor, after choosing the Training Manager preset. The panel on the right previews the sidebar the role will see.*

The role editor offers three Training presets under **Start from…**:

| Preset | What it sets |
|---|---|
| **Training Manager** | Training **Full**, Training kiosk **Full** and Knowledge base **Modify** (so they can also edit the articles learners read). Sees every department. Devices are set up as "not in Assets" unless you also give Assets **Read**. |
| **Training Supervisor (department)** | Training **Modify** and Training kiosk **Read**. Tick each supervisor's departments on their Access tab. |
| **Learner** | Training **Read** only. |

Signing in on a kiosk tablet with a PIN does not need any of these permissions. They are for staff who work in the agent app.

## Reference

### Permission levels

| Level | What the role editor says | In practice |
|---|---|---|
| **None** | No Training menu. | The person cannot open any Training page. |
| **Read** | View published courses, paths, assignments, records and reports, for people in the departments ticked on the user's Access tab. No ticks = nobody. | Sees the Overview, Courses (published only), Learning Paths, Assignments, Records and sessions, Reports and People. Can preview a published version. Cannot open the course builder. |
| **Modify** | Also write courses, quizzes and question banks, assign training, award badges and unlock locked courses. Still only the ticked departments. | Creates and edits courses, quizzes, question banks, paths, achievements and covers; assigns, extends and waives assignments; records completions and sessions; sees drafts. Cannot publish. |
| **Full** | Everything in Training, for every department (Access-tab ticks are ignored). | Also publishes, archives, restores, deletes drafts, manages categories, creates assignment rules, manages trainers and groups, voids records and changes Training settings. |

### Who can do what in authoring

| Task | Needed |
|---|---|
| See published courses; preview a published version | Read |
| See drafts and the **Status** filter; **Mine** filter; create, edit and duplicate courses; add content; build quizzes | Modify |
| Question Library, Learning Paths (edit), Achievements, Awarded badges, Cover Library, Locked courses | Modify (Learning Paths can be viewed with Read) |
| Publish a course; archive or restore it; delete a never-published draft; manage categories | Full |
| Export a question bank to CSV (the file contains the answer key) | Full |
| **Send this course to Odoo as a certification** switch on a course | Full |
| Training settings: **Training → Training settings** for a Full user who is not an administrator, **Administration → Settings → Training** for administrators | Full |

An author with **Modify** sees the **Publish** button greyed out. Hovering over it names the people who can publish ("Only Training admins can publish. Ask …").

### Training kiosk levels

| Level | What the role editor says |
|---|---|
| **None** | No Devices & PINs page. |
| **Read** | See kiosk devices and people's PIN status. |
| **Modify** | Also unlock PINs, print PIN slips and clear kiosk cooldowns. |
| **Full** | Also set up, reissue and revoke kiosk devices. Picking the device from Assets also needs Assets **Read**; without it, devices are set up as "not in Assets". |

PIN slips show learners' PINs, so give **Modify** or **Full** with care. See [Kiosks, Devices, PINs and Fleet Links](45-kiosks-devices-pins-and-fleet-links.md).

### Which people a person can see

Courses, paths, banks and badges are company-wide. **People** are not. For **Read** and **Modify**, Training shows only people in the departments ticked on the user's **Access** tab (Administration → Users → Edit → Access). If nothing is ticked, the person sees no people at all, and people pages show a notice. This is stricter than the rest of the app, where no ticks means every department. **Full** and administrators see every department, including people not yet assigned to one.

### A map of the Training menu

| Menu item | What it is for | Needs | Guide |
|---|---|---|---|
| **Overview** | Compliance summary, overdue list entry, expiring soon, recent completions. | Read | This page |
| **Courses** | List, create, edit, preview and publish courses and required documents. | Read to view, Modify to author, Full to publish | [Courses and Content](41-courses-and-content.md) |
| **Question Library** | Reusable question banks that quizzes can draw from. | Modify | [Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md) |
| **Learning Paths** | Ordered sets of courses, optionally earning a badge; the prerequisites table. | Read to view, Modify to edit | [Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md) |
| **Assignments** | Who must take what, by when; assignment rules; extend, waive and restart. | Read; Modify to change; Full for rules | [Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md) |
| **Records & sessions** | The record of every completion, trainer sessions, certificates. | Read | [Records, Sessions, Certificates and Reports](44-records-sessions-certificates-and-reports.md) |
| **Reports** | Completion funnel, scores, hardest questions, expiring qualifications, compliance matrix. | Read | [Records, Sessions, Certificates and Reports](44-records-sessions-certificates-and-reports.md) |
| **Achievements** | Define badges and the rules that award them. | Modify | [Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md) |
| **Cover Library** | Browse, upload and manage course cover pictures. New in 26.10. | Modify | [Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md#the-cover-library) |
| **People** | The training roster: who is included, groups, archive and restore. | Read; Full to change | [Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md) |
| **Devices & PINs** | Kiosk tablets, PINs, PIN slips, fleet links. | Training kiosk Read | [Kiosks, Devices, PINs and Fleet Links](45-kiosks-devices-pins-and-fleet-links.md) |
| **Locked courses** | Kiosk courses someone cannot continue (out of tries, or a lesson video changed), with a way to give another try or restart them. | Modify | [Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md) |
| **Awarded badges** | Every badge earned, and manual awards. | Modify | [Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md#awarded-badges) |
| **Training settings** | Settings for a **Full** user who is not an administrator. | Full | [Training Administration and Odoo](47-training-administration-and-odoo.md) |

Learners use the kiosk, not this menu; see [The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md).

![The Administration settings hub with a call-out on the Training tile](images/training-authoring/06-settings-hub-tile.png)

*Figure 6 — Administration → Settings, Workflows group. The Training tile opens the administration settings (pass mark defaults, media limits, kiosk and certificate options, reminders and the Odoo links).*

### New in 26.10

- **Cover Library** page, with upload of many pictures at once, and uploaded covers that can be shared with every author.
- A tidier **Learning Paths** page with search, sort and a **New learning path** tile.
- A **Certification** card on the course Settings tab, so a Training manager can send a course to Odoo without an administrator account. This needs an Odoo server, which the demo does not have: **UNVERIFIED LIVE**.
- **Archive** and **Restore** for people on the training roster.
- **Overview** improvements: an overdue banner, an honest compliance trend that shows no history before the first nightly snapshot, and an overdue-first Assignments list.
- Reorganised **Administration → Settings → Training** with named sections.

## Tips and good practice

- Create a **Training Manager** role for the one or two people who own the programme, and a **Training Supervisor** role for department leads. Keep **Full** to as few people as you can, because it also publishes.
- Remember the **Access** tab. A supervisor with **Modify** and no ticked departments will see an empty roster, and that can look like a bug.
- Turn the module off only to hide it. Nothing is deleted, and records stay intact.
- Use **Preview** before you publish. It records nothing.

## Related guides

- [Training: Courses and Content](41-courses-and-content.md)
- [Training: Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md)
- [Training: Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md)
- [Training: Records, Sessions, Certificates and Reports](44-records-sessions-certificates-and-reports.md)
- [Training: Kiosks, Devices, PINs and Fleet Links](45-kiosks-devices-pins-and-fleet-links.md)
- [Training: The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md)
- [Training: Administration and Odoo](47-training-administration-and-odoo.md)
- [Users, Roles and Department Logins](80-users-roles-and-department-logins.md)
- [Departments and People](22-departments-and-people.md)
- [Settings Reference](90-settings-reference.md)
