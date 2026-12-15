# Departments and people

Departments are the teams in your company; people are the employees who belong to them. This page shows how to keep both up to date, how to open a department's own workspace, and how to move a person to another department. The [org chart](24-org-chart.md) has its own guide.

| | |
|---|---|
| **Where to find it** | Sidebar → **Organization** → **Departments** and **Org Chart**. **People** is near the bottom of the sidebar (the page it opens is titled **Contacts**). Inside a department: **Contacts** in the department sidebar. |
| **Who can use it** | The **Departments** module (Administration → Roles). **Read** to view departments, people and the org chart. **Modify** to add, edit, move, bulk-archive and restore. **Full** to delete, and for the single-row **Archive**, **Anonymize & Archive** and **Delete** in a person's menu. The built-in Technician role has Modify; the Administrator role has Full. |
| **Turn it on** | Nothing to turn on. The **Department Portal** fields on a person appear only when Settings → Modules → **Enable Department Portal** is on. A single-row **Delete** appears only when **Allow permanent deletes of archived records** is on (Administration → Settings → Security). |

> **New in 26.10.84-91.** A person's **New** menu has **Onboarding Packet** (a printable PDF of first sign-in details); **Service Desk → Workflows** lists every workflow; the Edit form has a **Relationships** button instead of a card at the foot of the page; changing an email address or the Primary, Technical or Billing flags now needs level 3 (below).
>
> **New in 26.10.** The Departments list has a **Health** column; **Move department** moves a person between departments from the People list; the Edit Department form no longer clears the department type; person Edit offers shared sites as locations; archive and delete follow the Full level; and the org chart moved to its own guide.

## What it's for

RivetIT calls a team a **Department** and an employee a **person** (the screens also say **contact**). Every ticket, asset, credential and document belongs to a department, and every person belongs to exactly one department. Managers are recorded on each person, and the **Org Chart** draws those reporting lines.

## The three views

Many lists exist in more than one view. The records are the same; only the filter changes.

| View | How you get there | What you see |
|---|---|---|
| **App-level** | The main sidebar (Dashboard, Organization, Service Desk, ...). | Lists cover every department together. |
| **Department workspace** | Click a department's name in **Departments**, or find it with **Search everywhere**. | The sidebar switches to that department's own menu, a header strip shows its name, tags and summary, and every list shows only that department. |
| **Company-wide** | **People** in the main sidebar. | The sidebar is headed **Company-wide** and lists Contacts, Locations and the documentation lists across all departments. |

To leave a department workspace or the company-wide view, click **All Departments** at the top of the sidebar. To see the same list for everyone, use the main sidebar (or the **Department** filter on a company-wide list).

## A quick tour of Departments

![The Departments list with numbered call-outs on the search box, filter button, Archived button, New Department button and a row Action menu](images/organization/01-departments-list.png)

*Figure 1 — Sidebar → Organization → Departments.*

1. **Search departments (1).** Matches the name, short name, type, referral, tags, primary contact and location.
2. **Filter button (2).** Opens Date range, Tag, Industry and Referral filters.
3. **Archived (3).** Switches between active and archived departments.
4. **New Department (4).** The arrow next to it offers **Import** and **Export**.
5. **Action (5).** **Edit** and **Archive** (**Restore** in the archived view).

Under each department name you see its **type** (grey text) and its tags. **Primary Contact** shows the person marked as primary. **Primary Location** is the first location linked to the department. Click a column heading to sort. With more than five rows, a footer lets you choose how many rows to show per page.

The **Health** column answers "does this department need attention?" with chips. Each chip is a link:

| Chip | Meaning |
|---|---|
| **N open** (blue) | Open tickets. Opens the department's ticket list. |
| **N stale** (orange) | Open tickets with no activity for 7 days or more. |
| **N expired** (red) | Domains, certificates or licenses past their expiry date. |
| **N expiring** (yellow) | Domains, certificates or licenses that expire within 45 days. |
| **All clear** (green) | None of the above. |

## Common tasks

### Find a department

1. Type in **Search departments** and press Enter, or open the filters with the funnel button.
2. Pick a **Tag**, **Industry** or **Referral**, or set a **Date range**. The date range filters on the day the department was created. Tag, Industry and Referral apply as soon as you pick a value.

![The filters open with the Regulated tag selected and three departments listed](images/organization/02-department-filters.png)

*Figure 2 — Date range (1), Tag (2), Industry (3) and Referral (4). Industry is the department's **type**. The date range starts as the full span, 1970-01-01 to 2099-12-31, which means no date limit.*

Hover over the **i** icon in the **Records** column to see how many contacts, assets, vendors, credentials, software items (licenses) and tickets the department has. A line appears only when the count is above zero, and each line links to that list for the department.

![The Records pop-up for Finance & Accounting listing counts of contacts, assets, credentials, software and tickets](images/organization/03-department-records-popup.png)

*Figure 3 — The Records pop-up.*

The **Search everywhere** box in the top bar also finds departments (by name or short name) and people. Type at least two characters.

### Create a department

1. On **Departments**, click **New Department**.
2. On **Details**, enter the **Name** (required). If the name looks like an existing department, a "Potential duplicate" note appears under the box.
3. Optionally fill in the other fields (see the [field reference](#department-fields)).
4. On **Locations**, tick the sites that apply. These are existing sites (Infrastructure → Locations); **New Location** adds one.
5. On **Contact**, enter the **Primary Contact** name (required). Title, phones and email are optional. If you forget, RivetIT jumps to this tab when you click **Create Department**.
6. Click **Create Department**.

![The New Department pop-up on the Details tab with call-outs on Name, Cost Center and the Contact tab](images/organization/04-new-department-details.png)

*Figure 4 — Details tab. Name (1) and Cost Center (2) are typed in; the Contact tab (3) is required.*

![The Contact tab with the required Primary Contact name, title, phone and email filled in](images/organization/05-new-department-contact.png)

*Figure 5 — Contact tab. The person you enter here becomes the department's primary contact and is marked **Important**.*

A person created this way has no **Department / Group** text, so that column shows a dash until you edit them.

### Edit a department

1. In the list, click **Action** → **Edit**. In the workspace, click the **⋮** menu → **Edit Department**.
2. Change what you need on **Details**, **Locations** or **Notes**, then click **Save**.

Two things to know:

- The form has no field for the department **type**, but saving no longer clears it. To set or change the type, tick the department in the list and choose **Action** → **Set Industry**.
- **Website** creates a Domains and Certificates entry only when you create a department, not when you edit one.

### Tag or update several departments

Tick one or more rows. An **Action** button appears next to **Archived**.

- **Assign Tags** adds the tags you pick. Tick **Remove Existing Tags** to replace what is there.
- **Set Industry** and **Set Referral** set the same value on every selected department.
- **Send Email** queues a message to the contacts of the selected departments. Choose **Primary**, **Important**, **Billing** or **Technical** contacts. If you tick none, everyone in those departments is included, archived people too. Sending needs outgoing mail to be set up; see [Administration settings](91-mail-intake-and-email-templates.md).
- **Open Tickets** creates one ticket for each selected department (see the [Service Desk guide](10-tickets-list-and-views.md)).
- **Archive** (or **Restore** in the archived view).

The menu also lists **Set Hourly Rate** and **Set Net Terms**. They are left over from the removed billing features and do nothing useful in this edition.

### Import and export departments

**New Department** arrow → **Export** downloads a CSV of every department, archived ones included. Location columns are empty for departments whose sites are linked on the **Locations** tab.

**Import** takes a CSV with exactly 22 columns in a fixed order; use **sample csv template** in the pop-up. Each row creates a department with one contact (who becomes primary) and one location. Rows whose name already exists are skipped. The imported location belongs to that department alone, so it does not appear as **Primary Location** in the list until you tick a shared site on the **Locations** tab.

### Archive and restore a department

1. Click **Action** → **Archive** on the row (or **⋮** → **Archive Department** in the workspace).
2. Confirm with **Yes**. RivetIT shows "Department ... archived".

An archived department leaves the department lists, dropdowns and the sidebar count, and its people leave the default People list. Nothing is deleted. To bring it back, click **Archived**, then **Action** → **Restore**.

![The archived view showing one department with its Action menu open on Restore](images/organization/06-departments-archived.png)

*Figure 6 — Click Archived (1), then Action → Restore (2).*

### Delete a department

Delete is permanent, so RivetIT makes you archive first.

1. Open the archived department (click its name in the **Archived** view).
2. Click **⋮** → **Delete Department**. This item appears only with **Full** access.
3. Type the department's name exactly, then click **Yes, Delete!**

![The delete confirmation pop-up with the department name typed in](images/organization/09-delete-department.png)

*Figure 7 — Deleting removes the department and all its tickets, documents, files, people and logs. It cannot be undone.*

A department that has training records cannot be deleted; RivetIT tells you to archive it instead.

## The department workspace

Click a department's name to open its workspace. The first page is the **Overview**.

![A department workspace with call-outs on the All Departments link, department name block, Contacts link, actions menu and summary tiles](images/organization/07-department-workspace.png)

*Figure 8 — The Production workspace.*

1. **All Departments (1)** returns to the list.
2. The **department block (2)** (abbreviation, name and type) returns to the Overview.
3. The **sidebar (3)** is the department's own menu. Its lists show this department only. It has **Overview**, **Contacts**, **Locations**, then **Support** (Tickets, Recurring Tickets, Projects, Vendors, Calendar, Knowledge Base) and **Documentation** (Assets, Licenses, Credentials, Networks, Printers, Network Drives, Racks, Certificates, Domains, Services, Contracts, Files). Numbers on the right count that department's records. Items appear only for modules that are switched on and that your role can use.
4. The **⋮ menu (4)** holds the department actions.
5. The **summary tiles (5)** count open tickets, contacts, assets, credentials and **Expired / expiring** items (the small line shows how many are already expired and how many fall within 45 days), and show the last activity. Each tile links to its list.

Below the tiles: **Open Tickets** (tickets idle for a week carry a **Stale** badge), **Recent Activity**, **Key Contacts** (people marked primary, important, technical or billing, up to five), **Quick Notes** (type and click away to save), **Locations**, favourite assets and credentials, and "needs attention" cards for stale tickets and expiring or expired items. The header strip above shows **Primary Location**, **Primary Contact** and **Support** (open and closed tickets); the chevron folds it away. When the department has assets linked to remote monitoring and you have access to it, an **RMM** strip with online, offline and alert counts and a **View RMM Assets** button sits between the header and the tiles. If a department has several sites, the strip names one and says how many are linked.

![The Department actions menu with call-outs on Edit Department, View Department Portal and Archive Department](images/organization/08-department-actions-menu.png)

*Figure 9 — The ⋮ menu.*

| Menu item | What it does |
|---|---|
| **New Ticket** | Starts a ticket for this department. |
| **Edit Department** | Opens the same form as the list. |
| **View Department Portal** | Administrators only. Opens a read-only preview of what the department sees in the portal. See the [Department Portal guide](70-employee-portal-for-employees.md). |
| **Export Data** | Full access. Builds a PDF of the department's records. |
| **Archive Department** / **Restore Department** | As above. |
| **Delete Department** | Archived departments only, with Full access. |

An archived department shows "(archived)" next to its name.

## People

### Find people

**People** in the sidebar opens the company-wide list. Inside a department, use **Contacts** for that department only.

![The company-wide People list with call-outs on search, tags filter, department filter, Archived and New Contact](images/organization/12-people-list.png)

*Figure 10 — Company-wide list. Search (1), Tags (2), Department (3), Archived (4), New Contact (5).*

The list puts the primary contact first, then people marked **Important** (bold names), then everyone else by name. A small blue person icon beside a name means the person has a portal login. **Records** shows the number of assets, credentials, licenses and tickets linked to them. Click a name to open the person's page. **Action** offers **Details** (a quick view), **Make Note**, **Edit**, **Move department** and, with Full access, **Archive**, **Anonymize & Archive** (and **Delete** when permanent deletes are allowed).

The **New Contact** arrow offers **Export** (a CSV of active people) and, inside a department, **Import**. Department **Import** expects 8 columns: Name, Title, Department, Email, Phone, Extension, Mobile, Location. To load many people across departments, see [People import](23-people-import-lifecycle-workflows-and-org-chart.md).

### Add a person

1. Click **New Contact**. Inside a department the person is added to that department; on the company-wide list you choose the **Department**.
2. On **Details**, enter the **Name** (required). Optionally set **Title**, **Department / Group**, **Start Date**, phones and **Email**. When you leave the email box, RivetIT warns about a duplicate address or a mail domain it cannot find.
3. Use **Photo** to upload a picture (JPG, PNG, GIF or WebP), **Access** for the PIN, portal login and roles, and **Notes** for notes and tags.
4. Click **Create**.

![The New Contact pop-up with call-outs on Department, the primary contact tick box, Department / Group and Start Date](images/organization/13-new-person-details.png)

*Figure 11 — Details tab. Department (1), Primary Contact tick box (2), Department / Group (3), Start Date (4).*

![The Access tab with the PIN, Department Portal choice and role tick boxes](images/organization/14-new-person-access.png)

*Figure 12 — Access tab: PIN (1), Department Portal (2), Important (3) and Technical (4).*

**Department / Group** is free text. Use it for a team inside the department, such as "Assembly Line 2". It does not move the person to another department.

### Edit a person

Click **Action** → **Edit**, or the edit button on the person's page. The edit form has the same tabs plus employment fields.

![The Edit Contact pop-up with call-outs on Employee ID, Manager, Employee Type, Employment Status and Work Arrangement](images/organization/15-edit-person.png)

*Figure 13 — Employment fields: Employee ID (1), Manager (2), Employee Type (3), Employment Status (4), Work Arrangement (5), Vacation dates (6).*

- **Relationships** (bottom left of the pop-up) opens the person's links to assets, credentials and other records. The page no longer has a Relationships card at its foot.
- **Manager** lists the other active people in the same department.
- **Employment Status**, **Employee Type** and **Work Arrangement** are labels for your records; they do not archive anyone or switch access off (see the [reference](#person-fields)).
- **Vacation dates (6)** take a start and an end date, both or neither, and the end cannot be before the start. They appear on the person's **Employment** card as **Vacation** with the two dates. The ticket automation rule **Requester returns from vacation** uses them (see [Ticketing and automation](92-ticketing-setup-templates-and-categories.md)).
- There is no **Department** field on this form. To move someone, use [Move department](#move-a-person-to-another-department).
- The **Location** list offers the department's own locations and the shared sites linked to it on its **Locations** tab.

#### Who may change an email address or roles

Changing a person's **email address** or their **Primary**, **Technical** or **Billing** flags, adding a person with any of those flags, and moving a flagged person (or one with a portal login) to another department all need level 3 on **both** **Departments** and **Support** (the lower of the two counts; administrators qualify). These fields decide who can be asked to sign off a client approval, and an approval can only be answered by the person it was addressed to. A person with Modify (level 2) can still change name, phone, title, notes and location and add an unflagged person; the held fields are left as they were, and the save message names them. An approval asked of a person is also refused unless a level-3 user saved that person with an address ("vetted") and has not changed the address since.

### Move a person to another department

Use **Move department** when someone changes teams. It keeps the person's record and history instead of making a second record.

1. In the People list, open the person's **Action** menu and choose **Move department** (needs Modify, and access to both departments; a Primary, Technical or Billing person or one with a portal login needs [level 3](#who-may-change-an-email-address-or-roles)).
2. Choose the **New department**.
3. Leave **Unassign their N device(s) and N licence seat(s)** ticked to free the equipment that belongs to the old department. Untick it to keep the assignments; the devices and seats stay in the old department either way.
4. Click **Move**.

![The Move department pop-up with the new department chosen](images/organization/33-move-department.png)

*Figure 14 — Move department. New department (1), unassign tick box (2), Move (3).*

What happens:

- Tickets, notes and credentials stay with the department they were created in.
- The person's location is kept only if it is also a site of the new department; otherwise it is cleared.
- A primary contact stops being the primary contact of the old department.
- The move is recorded in the audit log and raises the `employee.transferred` event, which can start a **Department transfer** workflow when [automatic workflows](23-people-import-lifecycle-workflows-and-org-chart.md#start-workflows-automatically) are on.
- Importing the person again with a different `department` also moves them (see [People import](23-people-import-lifecycle-workflows-and-org-chart.md#people-import)).

### Make someone the primary contact

The **primary contact** is the person shown in the department list, the department header and **Key Contacts**, and the people you reach with the **Primary Contacts** option when you email departments. Each department has one. Tick the box beside the name in **Edit**. The previous primary contact stays on the record but loses the flag. You cannot untick the box on the current primary contact; tick it on someone else. A primary contact has no **Archive** in the row menu, and bulk archive skips them.

### The person page

Click a name to open the person.

- **Left column:** profile card (edit button, photo or initials, tags, location, email, phones, PIN, role flags and the date the person was added), **Employment** (employee ID, type, status, work arrangement, start date, vacation dates when set, and who the person reports to), **Direct Reports** (when there are any), **Workflows**, **Training** (when Training is on) and **Notes**, which saves when you click away.
- **Right column:** **New** (ticket, recurring ticket, asset, credential, **Onboarding Packet**, document, file upload, note) and **Link** (attach an existing asset, license, credential, service, document or file). **History** lists changes made to the person. Cards for linked assets, credentials, licenses, tickets, services, documents, files and notes appear once there is something to show.

![A person's page with call-outs on the edit button, Employment card, Workflows card, New and Link buttons and History](images/organization/16-person-page.png)

*Figure 15 — A person's page.*

The **Workflows** card lists the person's workflows and is where a checklist is started. Onboarding and offboarding workflows are **off by default** (the card then offers only Role change and Department transfer templates; hires and leavers are tickets). Every workflow in the company is also on **Service Desk → Workflows**, and **Tickets → New from workflow...** starts one without opening the person. **New → Onboarding Packet** makes a printable PDF of the person's first sign-in details. See [Onboarding, offboarding and people import](23-people-import-lifecycle-workflows-and-org-chart.md) and [the Onboarding Packet](23-people-import-lifecycle-workflows-and-org-chart.md#the-onboarding-packet-pdf-for-a-new-hire).

### Archive, restore and delete a person

- **Archive:** **Action** → **Archive** (Full access), or tick people and use **Bulk Action** → **Archive** (Modify). Archiving clears their Important, Billing and Technical flags and revokes portal access. A primary contact cannot be archived.
- **Anonymize & Archive:** Full access, non-primary people. It replaces the name with `*****`, clears contact details and notes, and removes the person's name, email and phone from log entries and from the tickets they raised. It cannot be undone.
- **Restore:** click **Archived**, then **Action** → **Restore**, or use **Bulk Action** → **Restore**. Portal access returns.
- **Delete:** permanent and needs **Full** access. It is offered in the archived view under **Bulk Action** → **Delete**, and as a single-row **Delete** only when **Allow permanent deletes of archived records** is on. People with training records cannot be deleted; archive them.

![The archived People view with one person ticked and the Bulk Action menu showing Restore and Delete](images/organization/17-people-archived.png)

*Figure 16 — Archived (1) view; Restore (2) and Delete (3) in the Bulk Action menu.*

**Bulk Action** also offers **Set Phone Number**, **Set Department** (this sets the free-text Department / Group), **Set Roles**, **Assign Tags** and **Send Email**. Inside a department there is also **Assign Location**, which lists only the department's own locations.

## Reference

### Department fields

| Field | What it means |
|---|---|
| **Name** | Required. Up to 200 characters. |
| **Shortened Name** | Up to 6 characters. Shown in the sidebar badge, search results and pop-ups. If blank, RivetIT makes one from the name (Quality Assurance becomes QAS). |
| **Cost Center** | Free text, such as CC-410. Kept on the record only. |
| **Status** | Active, Inactive or On Hold. A label only; it does not hide the department. |
| **Security Classification** | General, Confidential or Restricted. A label only; the form says it controls nothing on its own. |
| **Referral** | Optional label for where the department came from. Use **+** to add an option. Most internal teams leave it empty. |
| **Website** | Optional. On create, a valid domain is also added to Domains, and to Certificates if it has an SSL certificate (needs internet access from the server). |
| **Tags** | Department tags. Use **+** to create one. Tags appear in the list and the filters. |
| **Locations** | Existing sites the department uses. A site can belong to several departments. |
| **Notes** | Free text; the same text as **Quick Notes** on the Overview. |
| **Type** (Industry) | Grey text under the name. Set only by **Set Industry** or import. |

### Person fields

| Field | What it means |
|---|---|
| **Primary Contact** tick box | Makes this the department's primary contact. |
| **Department / Group** | Free-text team name. Shown in the **Group** column and searchable. |
| **Start Date** | Hire date. Training rules use it to give new hires their own due date. |
| **Vacation dates** | Optional start and end of a planned absence (edit form only). Both or neither. Used by the ticket automation rule **Requester returns from vacation**. |
| **Employee ID** | Your HR number. Import matches existing people on it first. |
| **Employee Type** | employee, contractor, vendor, intern or service_account_owner. |
| **Employment Status** | pre-hire, active, leave, suspended, transfer_pending, termination_pending, terminated or archived. Shown on the person page and as a badge on the org chart. |
| **Work Arrangement** | remote, hybrid or onsite (or Not Set). |
| **PIN** | A security code kept on the record and shown on the person's page. Not a login. |
| **Department Portal** | **No Access**, **Using Set Password** or **Using Azure Credentials**. Creates a portal login for the person; it needs an email address. The login starts as a standard one (own records and training only). To make the person a **Supervisor** (sees the people who have them as **Manager**, at any depth) or a **Manager** (sees the whole department's training), or to give the login an agent role, edit it under Administration → Users → **Department logins**; see [Users, roles and security](80-users-roles-and-department-logins.md). On edit, **Send user e-mail with login details?** queues a welcome message. See the [Department Portal guide](70-employee-portal-for-employees.md). |
| **Important** | Pins the person near the top of lists and shows them in **Key Contacts**. |
| **Technical** | Marks a technical contact (the form's hint is "Access"); shown in **Key Contacts**. |
| **Billing** | Marks the invoice recipient. Leave it unticked for internal teams. |
| **Tags** | Person tags; **+** creates one. |

## Tips and good practice

- Keep **Manager** current; the org chart is only as good as those links.
- Use **Department / Group** for teams and tags for cross-cutting roles such as Fire Warden.
- Archive instead of deleting: history, tickets and reports keep their context.
- After editing a department, check its type and re-apply it with **Set Industry** if it vanished.
- Give every department a primary contact so tickets and emails have someone to reach.

## Related guides

- [Signing in and the app shell](01-signing-in-and-the-app-shell.md): navigation, lists and filters
- [People import, lifecycle workflows and HR requests](23-people-import-lifecycle-workflows-and-org-chart.md)
- [Org chart](24-org-chart.md)
- [Tickets: list and views](10-tickets-list-and-views.md): tickets for a department or person
- [Employee portal](70-employee-portal-for-employees.md): employee login and portal access
- [Users, roles and department logins](80-users-roles-and-department-logins.md): the Departments permission and per-user department access
