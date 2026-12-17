# Administration: Users, Roles and Department Logins

The Administration area is where administrators decide who can sign in to RivetIT and what each person can do. This guide covers the three lists that answer those questions: **Users** (the technicians and other staff who work in the main application), **Department logins** (supervisors and managers who sign in to the Department Portal) and **Roles** (named sets of permissions). Sign-in rules, single sign-on, audit and compliance have their own guides, listed at the end.

| | |
|---|---|
| **Where to find it** | Select your name at the top right, then **Administration**. Under **ACCESS** in the left menu: **Users** and **Roles**. A switch at the top of **Users** flips between **Technicians** and **Department logins**. |
| **Who can use it** | Administrators only: people whose role has **Admin access: Yes**. Everyone else is told they do not have access. No Read / Modify / Full level applies to these pages; the levels in this guide are what the people you manage can do. |
| **Turn it on** | Nothing to switch on. A department login only does something while the Department Portal is on (**Administration → Settings → Modules**). Some permission rows only take effect when their module is on. |

## What it's for

- **Users**: add a person, give them a role, limit them to some departments, reset a password or their two-factor sign-in, and disable or archive them when they leave.
- **Department logins**: give a supervisor or manager a portal sign-in, set what they see in the portal **Training** tab, and optionally give them access to one module of the main application.
- **Roles**: decide, module by module, what everyone holding the role can see and change.

New in this release (26.10): posture chips on the **Users** list, a one-line summary of each role, a live "This role will see" preview in the role editor, the **Training Manager** starting point, and **Include archived users** in the export.

## A quick tour

![The name menu open on the dashboard, with Administration marked 1 and the name button marked 2](images/admin-accounts/01-administration-menu.png)

*Figure 1 — (1) Administration opens the Administration area. (2) Select your name to open this menu; it also holds Account, Sign out and, when Quality is set up, Open Quality.*

![The Administration area on the Users page with the left menu entries marked 1 to 5](images/admin-accounts/02-administration-layout.png)

*Figure 2 — The Administration area. (1) The back arrow returns to the application. (2) **Users**, with **Roles**, **API Keys**, **Single sign-on provider**, **Quality** and **API Docs** below it. (3) **Quality**. (4) **Maintenance** opens an overview that holds the audit log and audit trail. (5) **Settings** opens an overview that holds **Security** and **Identity provider**.*

**Maintenance** and **Settings** are overview pages: select a tile to open a page. A breadcrumb such as **All settings / Security** takes you back. **API Keys** and **API Docs** are covered in the [API getting started guide](110-api-getting-started.md).

## Users

**Administration → Users** lists the people who work in RivetIT. Ordinary employees who only use the Department Portal are managed from **People**, not here (see the [Departments and people guide](22-departments-and-people.md)).

![The Users list with the Technicians and Department logins switch, New User, search, Archived, the filter chips, the MFA column and the row actions marked 1 to 7](images/admin-accounts/03-users-list.png)

*Figure 3 — The Users list. (1) The **Technicians** / **Department logins** switch. (2) **New User**; its arrow opens **Export** and **IR**. (3) Search by name or email. (4) **Archived** switches to archived people. (5) Filter chips that count people by posture. (6) The **MFA** column. (7) **Edit** and the row menu.*

- **Filter chips** are both a summary and a filter: **All**, **Active**, **Disabled**, **No MFA**, **Never signed in**. A chip with a count of zero is hidden. **No MFA** is the quickest way to see who still has no authenticator app.
- **Status** is **Active** (green) or **Disabled** (red).
- **MFA** shows a green closed padlock when the person has set up an authenticator app and a red open padlock when not. A passkey does not change the icon.
- **Last Login** shows the date, system, browser and address of the latest sign-in, or **Never logged in**. It is read from the audit log, so it follows the log retention setting.
- Your own row has **Edit** but no row menu: you cannot disable or archive yourself. The **API integration service** row is a built-in, always-disabled account; leave it as it is.

## Common tasks

### Add a user

1. Go to **Administration → Users** and select **New User**.
2. On the **Details** tab, fill in **Name**, **Email** (also the sign-in name) and **Role**. The role decides everything the person can do.
3. Enter a **Password**. The eye button shows it and the dice button fills in a readable random one. Staff passwords follow the policy under **Settings → Security** (at least 12 characters by default, and not the person's name or email); the hint under the box shows the current minimum. See the [sign-in security guide](81-sign-in-security-and-single-sign-on.md#staff-passwords-and-sessions).
4. Tick **Force MFA on next login** if the person must set up an authenticator app straight away.
5. Optionally choose an **Avatar**.
6. Open the **Access** tab to limit the person to some departments (next task). Leave everything unticked for all departments.
7. Select **Create**. The person can sign in at once.

![The New User pop-up filled in with example values, with Email, Role, Password, Force MFA and the Access tab marked 1 to 5](images/admin-accounts/05-new-user.png)

*Figure 4 — The New User pop-up. (1) Email, which is also the sign-in name. (2) Role. (3) Password. (4) **Force MFA on next login**. (5) The **Access** tab.*

If outgoing mail is set up, a tick box offers to email the person a welcome message with the sign-in link. The password is never included, so hand it over separately. If mail is not set up, the pop-up says so and nothing is sent. Two logins cannot share an email address, and archived people keep theirs.

**Note.** The hint under the password box shows the minimum from the staff password policy under **Settings → Security** (12 characters by default), for example "Minimum 12 characters (the sign-in policy setting)". **Edit** shows the same minimum under **New Password**. The server refuses a shorter password with a message.

Create users and set passwords while you are signed in with your password, not a passkey. The new person's vault key is made from your unlocked session.

### Limit a person to some departments

Open **Edit** on the person and choose the **Access** tab. Tick the departments this person works with. The blue box at the top changes with the chosen role and says what your ticks will mean for that role.

![The Access tab for Casey Brooks, who holds the Training Manager role, with the explanation box, Select all and the department list marked 1 to 3](images/admin-accounts/07-edit-user-access.png)

*Figure 5 — The Access tab. (1) What the ticks mean for this role. (2) **Select all**. (3) The department list.*

| Situation | Result |
|---|---|
| Most pages (tickets, people, assets, documents) with no ticks | The person sees every department. |
| Most pages with some ticks | Only the ticked departments. |
| Training at Read or Modify with no ticks | The person sees nobody in Training. |
| Training at Read or Modify with ticks | Only people in the ticked departments. |
| Training at Full, and administrators | Every department; ticks are ignored. |

Changing the ticks is written to the audit trail as a "department access changed" event.

### Change a role, a password or other details

1. Select **Edit** on the person's row, or select their name.
2. Change **Name**, **Email**, **Role** or **New Password**. Leave **New Password** empty to keep the current one.
3. Select **Save**.

A new role applies on the person's next click; they do not need to sign in again. A new password signs the person out everywhere. The audit trail records a role change (who, from which role, to which); the plain audit log records only that the user was edited.

The **Details** tab also holds two optional sign-in links. **Company SSO sign-in** appears only while "Let agents sign in with company SSO" is on (see the [sign-in security guide](81-sign-in-security-and-single-sign-on.md#agents-and-company-single-sign-on)). **Remote MCP identity** (marked Experimental) links the person's account at an outside assistant; it is covered in the [AI and Remote MCP guide](103-ai-and-remote-mcp.md).

You cannot move the last active administrator to a role without admin access: the save is refused with a message.

### Reset a password

- **You set it**: **Edit**, type a **New Password**, **Save**, then give it to the person by phone or in person.
- **The person changes it**: name menu → **Account** → **Security** → password. This needs their current password (see the [Your account guide](02-your-account.md)).
- **Everyone at once**: use **IR**, described below.

Agents cannot reset a forgotten password by email. The **Forgot password?** link on the sign-in page is for Department Portal accounts only.

### Require MFA and reset it

**Force MFA on next login** (on the **Details** tab) sends a person who has no authenticator app to a "Multi-Factor Authentication Enforced" page after they sign in. They scan a QR code and enter a 6-digit code. To require MFA for everyone or for administrators at once, use the sign-in policy instead.

To reset MFA for someone who lost their phone, open **Edit → Security**.

![The Security tab of the Edit user pop-up for Jordan Ellis, with Disable and Revoke All marked 1 and 2](images/admin-accounts/06-edit-user-security.png)

*Figure 6 — The Security tab. (1) **Disable** turns off the person's two-factor sign-in and deletes their recovery codes; they can set it up again under **Account → Security**, or are sent to do so if MFA is required for them. (2) **Revoke All** ends every "trusted device" that skips the code.*

The tab also lists the person's passkeys, each with a delete button. The row menu offers the same revoke as **Revoke N Remember Tokens**.

![The Users list with Jordan Ellis's row menu open, showing Revoke 1 Remember Tokens, Disable and Archive](images/admin-accounts/04-user-row-menu.png)

*Figure 7 — The row menu (three dots). It offers **Revoke N Remember Tokens** when the person has trusted devices, then **Disable** (or **Activate**) and **Archive** (or **Restore**).*

### Disable or archive a user

Open the row menu and choose **Disable** or **Archive**.

| | Disable | Archive |
|---|---|---|
| Confirmation | A confirm prompt, then it takes effect at once. | A pop-up asks who takes over their open tickets and recurring tickets. Choose a person or **No one**, then select **Archive**. |
| Can sign in | No. A person who is signed in is signed out on their next click. | No, likewise. |
| Their tickets | Open and recurring tickets become unassigned. | Reassigned as you chose. |
| Name and password | Unchanged. | " (archived)" is added to the name and the password is replaced by one nobody knows. |
| Where they appear | In the list, marked **Disabled**. | Only under **Archived**. |
| Undo | **Activate** in the row menu. | **Restore**. |

![The Archive user pop-up asking who should take over open tickets](images/admin-accounts/08-archive-user.png)

*Figure 8 — Archiving asks what happens to the person's open tickets.*

Both also delete the person's mobile app tokens. Nothing deletes a user: archive people who have left, and their tickets and history stay in place.

### Restore an archived user

Select **Archived** above the list, open the row menu, choose **Restore**, set a new password if needed, check the **Role** and select **Restore**. The person is active again under their original name. Do not use **Activate** on an archived person: it makes the status Active but leaves them archived and unable to sign in.

### Export users, and IR

The arrow on **New User** opens two more actions. They appear only when there is more than one user.

- **Export** downloads a CSV with **Name**, **Email**, **Role**, **Status** and **Creation Date** for the technicians shown here. Tick **Include archived users** to add archived people, listed with the status **Archived**.
- **IR** (incident response) resets passwords in one step. Enter your own password and select **Reset passwords**. Every technician account that is not archived, except yours, gets a new random password, and the list of email addresses and passwords appears once on a plain page. Copy it before you leave and pass the passwords on by phone, not email. Department logins are not touched. There is no undo.

## Department logins

Select **Department logins** above the Users list to manage supervisors and managers who use the Department Portal. A department login is a portal account tied to a person in a department. It signs in on the same login page as everyone else and lands in the Department Portal. See the [portal guide for employees](70-employee-portal-for-employees.md) and the [portal administration guide](72-portal-administration.md) for what the person then sees.

![The Department logins list with the switch, New Department Login, Include other portal logins, the Role and Team columns and the row actions marked 1 to 6](images/admin-accounts/09-department-logins.png)

*Figure 9 — The Department logins list. (1) The switch. (2) **New Department Login**. (3) **Include other portal logins**. (4) **Role**. (5) **Team**. (6) **Edit** and the row menu.*

- The list shows only logins whose portal role is **Supervisor** or **Manager**. **Include other portal logins** adds the ordinary employees, whose role is **Standard**.
- **Role** carries badges: **SSO** (no local password), a purple badge with an agent role name (module access, below), **2FA** (on) and **2FA pending** (required, not set up yet).
- **Team** counts the people who have this person as their **Manager** on their contact record. A supervisor with 0 shows it in orange, because nobody reports to them yet.
- Department logins are disabled and activated from the row menu. They cannot be archived from here.

The portal role decides what the person sees in the portal **Training** tab: **Standard** their own training, **Supervisor** the training of the people who report to them, **Manager** the whole department's.

### Create a department login

1. Select **Department logins**, then **New Department Login**.
2. Choose the **Department**. **Person** then lists people in it who have no login yet. Pick one, or keep **New person** and enter a **Name**, **Email** (also the sign-in name) and optional **Title**.
3. Choose the **Role**: **Supervisor** or **Manager**. Set **Standard** later with **Edit**.
4. Optionally choose **Agent module access** (below). Keep **None - portal only** otherwise.
5. Enter a **Password** of at least 8 characters (the dice button makes one). Department logins have their own fixed minimum of 8 and do not follow the staff password policy. Nothing is emailed; hand it over separately.
6. Tick **Require 2FA** if the person must set up an authenticator app at first sign-in.
7. Select **Create**.

![The New Department Login pop-up filled in with example values, with Department, Person, Role, Agent module access and Require 2FA marked 1 to 5](images/admin-accounts/10-new-department-login.png)

*Figure 10 — The New Department Login pop-up. (1) Department. (2) Person. (3) Role. (4) Agent module access. (5) Require 2FA.*

A person who already has a login keeps it: change their role with **Edit**. An email address can belong to only one department login.

**Agent module access** gives the login one module of the main application, company-wide rather than for one department. Only roles that are not administrators and hold none of **Departments**, **Tickets, assets & docs** or **Assets** are listed (see "Module-only logins" below). Training roles open the full Training module from **Manage training** in the portal; other roles add an agent workspace link to the portal menu.

### Edit a login, reset its password or 2FA

**Edit** changes the **Role**, **Name**, **Email**, **Sign-in method**, **Title**, **Agent module access** and, for local logins, the password.

![The Edit Department Login pop-up for Raj Patel, with Role, Sign-in method, New local password and Disable 2FA marked 1 to 4](images/admin-accounts/11-edit-department-login.png)

*Figure 11 — The Edit Department Login pop-up. (1) **Role**, which here also offers **Standard**. (2) **Sign-in method**: **Local password**, plus **Microsoft Entra**, **OpenID Connect** and **Odoo employee** when each is set up. (3) **New local password**; leave it empty to keep the current one. (4) **Disable** two-factor for someone who lost their phone.*

- A new password, a changed sign-in method or **Disable** also signs out the person's remembered devices.
- **OpenID Connect** needs the person's provider subject (**OpenID Connect subject (sub)**), or a blank subject when first-sign-in linking is on. **Odoo employee** needs an active Odoo integration and a linked employee. Both are explained in the [sign-in security guide](81-sign-in-security-and-single-sign-on.md).
- **Require 2FA** makes the person set up an authenticator app at their next sign-in. When 2FA is on, the pop-up says **Enabled**; after **Disable** they set it up again from **Profile** in the portal.

## Roles and permissions

A role is a named set of permissions. Every user has exactly one role. **Administration → Roles** lists them.

![The Roles list with New Role, a role's permission summary, its members, the lock icon and the row menu marked 1 to 5](images/admin-accounts/12-roles-list.png)

*Figure 12 — The Roles list. (1) **New Role**. (2) A one-line summary of what the role holds, so similar names can be told apart. (3) The people in the role. (4) The lock: the only administrator role in use cannot be edited or archived. (5) The row menu.*

Three roles exist from the start: **Administrator**, **Technician** and **Accountant**. "Built-in" is only a word in their description; you can edit Technician and Accountant like any role you create. **Technician** holds Departments, Tickets, assets & docs, Assets, Credentials, Sales and Knowledge base at Modify; **Accountant** holds Departments, Tickets, assets & docs, Assets and Sales at Read, Financial at Modify and Reporting on. The **Help Desk Lead** and **Training Manager** roles in the pictures are examples created for this guide.

### Create a role

1. Select **New Role**.
2. On **Details**, enter a **Name** and **Description**, and choose **Admin access**. **No** uses the permissions tab. **Yes** gives full access, including Administration, and the permissions no longer apply.
3. On **Permissions**, optionally pick **Start from…**: **Training Manager**, **Training Supervisor (department)**, **Learner**, **Technician** or **Nothing (clear every permission)**. A preset only fills in the form.
4. Choose a level for each module; the line under the buttons says what it allows.
5. Check the **This role will see** panel, the sidebar people in this role will get.
6. Select **Create**. Nothing is saved until you do.

![The role editor's Details tab with the name, description and admin access marked 1 to 3](images/admin-accounts/13-role-details.png)

*Figure 13 — The Details tab. (1) **Name**. (2) **Description**. (3) **Admin access**. The line above the tabs says how many people the change reaches.*

![The role editor's Permissions tab with the preset box, the level buttons, the help line, more RMM permissions and the sidebar preview marked 1 to 5](images/admin-accounts/14-role-permissions.png)

*Figure 14 — The Permissions tab. (1) **Start from…**. (2) The level buttons. (3) What the chosen level allows. (4) **More RMM permissions** (seven rows, closed here; it holds **RMM final approval** and **RMM execution control**). (5) **This role will see**, the sidebar preview. The **Sales** and **Financial** rows belong to billing features that are not covered here and are left out of the picture.*

Then give the role to people with **Users → Edit → Role**. A grey badge such as **RMM is off** next to a module means it is switched off in **Settings → Modules**: you can set the level, but it does nothing until the module is on.

### Change or archive a role

- **Edit** changes what everyone in the role can do, from their next click. The pop-up says who is affected.
- If you edit the role you are in and remove admin access, the pop-up warns you.
- The **Administrator** role shows a lock while it is the only administrator role with an active user. It cannot lose admin access or be archived until another role has admin access and a user.
- **Archive** appears only for roles with no members, and asks you to confirm. Archived roles vanish from the list and the role pickers, and the interface has no way to bring one back.

## Reference

### What each permission unlocks

Each module has a level: **None**, **Read**, **Modify** or **Full** (0 to 3 in the code). Each level includes the one before it. Administrators always have level 3 everywhere.

| Module | Read | Modify | Full |
|---|---|---|---|
| **Departments** | View departments, contacts and locations; the org chart and People directory. | Also add, edit and archive them. | Also delete them. |
| **Tickets, assets & docs** | View tickets (including internal replies), projects, the calendar, assets and IT documents. | Also create and edit them and reply to tickets. | Also delete them. |
| **Assets** | View assets, and nothing else from Tickets, assets & docs. | Also add and edit assets. | Also delete assets. |
| **Credentials** | View and copy usernames, passwords and 2FA codes. | Also add and edit credentials. | Also delete them, and export credentials to a CSV file with the passwords in clear text. |
| **Knowledge base** | Read articles. | Also write and edit articles. | Also delete articles and categories. |
| **Training** | View published courses, paths, assignments, records and reports for people in the departments ticked on the user's Access tab. | Also write courses, quizzes and question banks, assign training, award badges and unlock locked courses; still only the ticked departments. | Everything in Training for every department, ticks ignored: trainers, groups, auto-assign rules, voiding records and Training settings. |
| **Training kiosk** | See kiosk devices and each person's PIN status. | Also unlock PINs, print PIN slips and clear kiosk cooldowns. | Also set up, reissue and revoke kiosk devices. |
| **RMM devices** | View the RMM dashboard, devices, checks and the network page. | Also edit checks and run patch scans and installs. | Same as Modify. |
| **RMM scripts** | View the script library. | Also run saved scripts and reboot devices. | Also add, edit, import and delete scripts, and run free-form scripts (scripts run as SYSTEM). |
| **RMM execution control** | Read the script execution audit trail (**Execution audit**). | Also suspend and resume script execution, the emergency stop (**Execution control**). | Same as Modify. |

Notes on the table:

- **Tickets, assets & docs** also opens the Service Desk, Work, Knowledge and Infrastructure menus, and already includes **Assets**; give **Assets** alone to someone who only handles equipment.
- **Departments** and **Tickets, assets & docs** at **Modify** (level 2) are not enough for the contact details that decide who can sign off client work. Editing a contact's e-mail address or its primary, technical or billing flags, adding a contact with one of those flags, and creating or changing a contact's portal login (typed password, e-mail, sign-in method) all need level 3 in **both** modules. At level 2 the rest of the form still saves, and the page names what was held back. Asking a client for sign-off also needs Tickets, assets & docs at level 3. A client approval can only be answered by the recipient it was addressed to, never by the person who asked; see [Recurring requests, catalog and approvals](12-recurring-requests-catalog-and-approvals.md).
- **Credentials** shows in the main menu only together with Tickets, assets & docs (Read). **Read** is enough to reveal and copy every password one at a time; the CSV export needs **Full**. Reveals are rate-limited and written to the audit log (see the [sign-in security guide](81-sign-in-security-and-single-sign-on.md#staff-passwords-and-sessions)).
- **Knowledge base**, **Training** and **Training kiosk** also need their module on. Administrators use **Administration → Settings → Training**; people with Training at Full but no admin access use **Training → Training settings**.
- **Training kiosk**: **Devices & PINs** sits inside the Training menu, so the role also needs Training at Read or higher. PIN slips show learners' PINs, so grant Modify with care. See the [Training overview](40-training-overview-and-permissions.md).
- **Sales** and **Financial** are leftovers of the removed billing features. Leave them at **None**.

Some permissions are switches (**Off** or **On**):

| Switch | When it is On |
|---|---|
| **Reporting** | The **Reports** menu opens, with **Scheduled Reports**. Each report also needs read access to its own area: ticket, service desk, time and satisfaction reports need Tickets, assets & docs (Read); credential rotation reports need Credentials (Read). |
| **RMM alerts** | The **Alerts** page and the alert count appear. |
| **Acknowledge RMM alerts** | The person can acknowledge and resolve alerts. Otherwise alerts are view-only. |
| **RMM sync** | The person can start syncs with the RMM and network integrations (**Sync now**). |
| **RMM remote connect** | The person can open remote sessions, reboot devices and run commands. |
| **RMM final approval** | The person can give the last approval of a System script run asked for by a technician, when the approval chain is on (**Managed devices → Automation → Execution control**). Administrators always may. Nobody approves their own request. |

**RMM final approval** is a switch. **RMM execution control** is not: it has two levels (Read, Modify) and is listed in the table above. Both sit under **More RMM permissions** in the role editor. See [RMM policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md) for the approval chain and the execution pages.

### Module-only logins

A role that is not an administrator and holds none of **Departments**, **Tickets, assets & docs** and **Assets** is a module-only (limited) login. The **Training Manager**, **Learner** and a Knowledge Base editor are typical examples. These logins:

- land on their own module: the first of Training, Knowledge Base, Reports, RMM and Alerts that the role holds, or their **Account** page if none;
- can open only that module's pages, their **Account** pages and their notifications; any other address answers "You don't have access to this page" and names the permission needed;
- have no Dashboard, Work menu or custom links, and get notifications only for their own modules.

A role that holds any of the three IT modules, such as Technician, is never limited.

## Tips and good practice

- Keep at least two administrators, and use named accounts for all of them.
- Give people the smallest role that lets them work. A custom role such as Help Desk Lead is safer than another administrator, and safer than editing **Technician** for everyone.
- Treat **Credentials: Read** as the power to reveal every password; give **Full** only to the few who must export or delete.
- Use the **No MFA** chip regularly, and turn on the MFA policy under **Settings → Security** rather than relying on each person's **Force MFA** tick.
- Archive people the day they leave, reassigning their tickets. Tell the person before you change their role or disable MFA: each takes effect at once.
- After a suspected incident: use **IR**, disable the accounts involved, then search the [audit log and audit trail](82-audit-compliance-and-trust.md) for failed or blocked sign-ins.

## Related guides

- [Sign-in security and single sign-on](81-sign-in-security-and-single-sign-on.md), for the password, MFA and session rules these accounts follow.
- [Audit, compliance and trust](82-audit-compliance-and-trust.md), for the record of who changed what.
- [Portal administration](72-portal-administration.md) and the [Department Portal for employees](70-employee-portal-for-employees.md), for what a department login sees.
- [Departments and people](22-departments-and-people.md), for the contacts that department logins attach to.
- [Training overview and permissions](40-training-overview-and-permissions.md), for the Training and Training kiosk levels.
- [API getting started](110-api-getting-started.md), for API keys.
