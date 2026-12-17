# Signing in and the app shell

This page shows how to sign in to RivetIT (including two-step sign-in, recovery codes and passkeys), how the screen is laid out, how to find things fast with the **command palette** and **Search everywhere**, and the controls almost every list shares. Read it first: the other guides assume you know these basics. Your own account pages are in [Your account](02-your-account.md).

| | |
|---|---|
| **Where to find it** | Sign-in page: your RivetIT address followed by `/login.php`. The rest of this page is about the screen you land on. |
| **Who can use it** | Everyone who signs in. Which sidebar entries and buttons you see depends on your role (see [Roles and what you see](#roles-and-what-you-see)). |
| **Turn it on** | Nothing to turn on. Administrators control the start page, the look of the sign-in page and session length under Administration → Settings (**Defaults**, **Appearance** and **Security**). |

## What it's for

This page is the map. It covers the sign-in page, the top bar and sidebar, the three kinds of sidebar, the quickest ways to jump to any page or record, notifications, themes, and the list controls (search, filter, sort, bulk actions, archive) that repeat everywhere.

New in 26.10.84 to 26.10.91: a more compact **account menu** (a small photo beside your name, a solid panel that sits clear of the top bar), more room around the **Ctrl K** chip in the search box and between sidebar rows, searchable **pick lists** in more forms (see [Pick lists you can type in](#pick-lists-you-can-type-in)), a **Workflows** entry under Service Desk, a **My to-do** entry under Work with a red overdue badge, **Asset Trash** under Infrastructure, and **Clear all dismissed** on the Notifications page.

New in 26.10: the **command palette** (Ctrl+K), recovery codes at the two-step sign-in, grouped results with jump chips on the search page, a **Request service**, **Approvals** and **HR requests** entry under Service Desk, **Price Quotes** under Infrastructure, **Managed devices** in place of "Endpoints", and a **Move department** action on people.

## A quick tour

### The sign-in page

![The sign-in page with numbered call-outs on the passkey button, email, password, Stay signed in and Sign In](images/getting-started/01-sign-in.png)

*Figure 1 — The sign-in page. Agents and employees use the same page.*

The page follows your company's look: the backdrop, **Sign In** button and links use the accent colour an administrator chose (Administration → Settings → **Appearance**), and your company logo sits on a white backing. Without a logo, the RivetIT mark is shown. An administrator can also show a notice at the top of the card.

### The main screen

![The Departments page with call-outs on a sidebar group, the fold button, Search everywhere, a custom link, the bell and the open user menu](images/getting-started/03-app-shell.png)

*Figure 2 — The main screen. The user menu is open so you can see its entries.*

| # | What it is | What it does |
|---|---|---|
| **(1)** | Sidebar group (here **Service Desk**) | Click a group name to open or close it. The group that holds the page you are on opens by itself. A number badge shows a live count, such as open tickets. |
| **(2)** | Fold button (three lines) | Shrinks the sidebar to icons and back. Your choice is remembered in this browser. On a narrow window the sidebar is hidden until you press it; **Esc** or a click outside closes it. |
| **(3)** | **Search everywhere** | Type two or more characters for live results. The **Ctrl K** chip inside the box opens the command palette (see [below](#the-command-palette-ctrlk)). On a narrow window only a magnifier icon shows. |
| **(4)** | Custom link icon | A link your administrator added to the top bar, such as an intranet. Hover for its name. |
| **(5)** | Bell | Your personal notifications. The number is how many you have not dismissed. |
| **(6)** | User menu | Your small photo and name open a compact panel with your name, photo and role, then **Administration** (administrators only), **Open Quality** (administrators, only when the Quality system is connected), **Account** and **Sign out**. A department login that was given agent module access (see [Users, roles and department logins](80-users-roles-and-department-logins.md)) sees **Back to portal** and **Profile** in place of **Account**. |

The company name at the top of the sidebar takes you to the **Dashboard** ([Dashboard and widgets](60-dashboard-and-widgets.md)). On a record page a breadcrumb trail shows where you are; click any part to go back. Administration pages show a back link such as **All settings** at the top. Agents who are also employees see **Back to portal** in the top bar.

## Common tasks

### Signing in

1. Open the sign-in address your administrator gave you.
2. Type your email address (2) and password (3).
3. Tick **Stay signed in** (4) only on a computer you trust (see [Stay signed in](#stay-signed-in-and-when-you-are-signed-out)).
4. Click **Sign In** (5).

You land on the **start page** an administrator chose (Administration → Settings → **Defaults** → **Start Page**: Dashboard, Department Management or Support Tickets). If you opened a specific page while signed out, RivetIT returns you there after sign-in. **Sign in with a Passkey** (1) needs no email or password: your device asks for your fingerprint, face or PIN. It works only after you add a passkey to your account (see [Your account](02-your-account.md#add-a-passkey)). **Sign in with company SSO** appears above the password form when an administrator has allowed agents to use the company identity provider.

### Two-step sign-in and recovery codes

If you turned on two-step sign-in (MFA), a second screen asks for the 6-digit code from your authenticator app.

![The two-step sign-in screen with the code box, the recovery code link and box, Remember Me and Verify & Sign In](images/getting-started/02-mfa-step.png)

*Figure 3 — The code screen. (1) **Verify your 2FA code**, (2) **Lost your authenticator? Use a recovery code**, (3) the recovery code box, (4) **Remember Me**, (5) **Verify & Sign In**.*

1. Type the 6-digit code (1) and click **Verify & Sign In** (5).
2. If you lost your phone, click **Lost your authenticator? Use a recovery code** (2), type one of the codes you saved when you turned MFA on (3, like `xxxxx-xxxxx`), and click **Verify & Sign In**. Each recovery code works once. Make a fresh set afterwards under **Account → Security**.
3. Tick **Remember Me** (4) to be trusted on this browser. It does not skip the code for administrators or for anyone who can open the credential vault, unless an administrator allowed that under Administration → Settings → **Security**.

You have two minutes to finish this screen; after that, "Your MFA session expired" tells you to start again. Too many wrong codes (or recovery codes) in a short time are slowed down for your account.

### Other things the sign-in page can ask

- **Choosing a side.** If the same email address belongs to both an agent and an employee, you see two buttons: **Log in as Agent** and **Log in as Department** ("Department" means the Department Portal, the employee site).
- **Employees** sign in on this same page and go straight to the Department Portal. See [Employee portal for employees](70-employee-portal-for-employees.md). Portal logins with 2FA see the same code box without **Remember Me** and have five minutes.
- **Below the card**, links appear only when an administrator set them up: **Forgot password?** (when outgoing email is configured), **Login with Microsoft Entra**, **Login with company SSO** and **Login with Odoo**. These sign in **Department Portal** accounts. If an agent forgets a password, an administrator sets a new one (Administration → Users → edit the user).
- **Blocked.** 15 failed sign-ins from one network address (an IPv4 address or an exact IPv6 address) in 10 minutes block that address until the window passes; a whole IPv6 /64 network is blocked only after 60. Each account also has its own budget of wrong passwords and codes, and an address that has signed in to an account before is still allowed through to that account's own limits. "Too many sign-in attempts. Please wait a few minutes and try again." means you hit a limit: wait and try again. Every failed attempt is logged. Details are in [Sign-in security and single sign-on](81-sign-in-security-and-single-sign-on.md).
- **HTTPS message.** On a new install opened over plain `http://` you may see "Login is restricted as RivetIT defaults to HTTPS-only". See [First-time setup](00-first-time-setup.md#if-sign-in-shows-an-https-message).

### Stay signed in, and when you are signed out

**Stay signed in** keeps you signed in on this browser for the number of days set in Administration → Settings → **Security** (**2FA Remember Me Expire**, at least 30 days). If the browser loses its session, RivetIT signs you straight back in from this setting.

Without it, a session still ends when it has sat **idle** for the idle limit (8 hours by default) or reaches the **maximum session length** (14 days by default, never more than 90). A page left open in the background does not count as activity. You can see and end your sessions under **Account → Security → Active sessions** ([details](02-your-account.md#active-sessions-and-sign-out-everywhere)). On a shared computer, leave **Stay signed in** unticked and use user menu → **Sign out**.

### Sidebar groups

Entries appear only when the feature is switched on (Administration → Settings → **Modules**) **and** your role may use it. Permission names are as shown in the role editor.

| Group | Entries | Shown when |
|---|---|---|
| **Dashboard** | Dashboard | Always, except for module-only logins. |
| **Alerts** | Alerts, with a red count of open critical and error alerts | RMM alerts: Read. One alert centre for endpoint agent, third-party RMM, backup and network alerts. |
| **Organization** | Departments (count), Org Chart | Departments: Read. |
| **Service Desk** | Tickets, Recurring Tickets, **Request service**, **Approvals**, **Workflows**, **HR requests**, CSAT Ratings, Requests, Problems, Changes | **Show Ticketing** on and Tickets, assets & docs: Read. Workflows needs Departments: Read; HR requests needs Departments: Modify and the portal HR-request switch; CSAT Ratings needs CSAT on. |
| **Work** | Projects, Calendar, My to-do (a red badge counts your overdue to-dos) | Tickets, assets & docs: Read. Projects also needs Ticketing on. My to-do is your own private list; it is not shown to module-only logins. |
| **Knowledge** | Knowledge Base, Credentials, Printers, Network Drives | Knowledge Base: **Show Knowledge Base** on and Knowledge base: Read. Printers and Network Drives: **Show IT Documentation** on and Tickets, assets & docs: Read. Credentials also needs Credentials: Read. |
| **Training** | Overview, Courses, Question Library, Learning Paths, Assignments, Records & sessions, Reports, Achievements, Cover Library, People, Devices & PINs and more | **Show Training (LMS)** on and Training: Read. Some entries need Modify or Full. |
| **Infrastructure** | Assets, **Asset Trash**, Locations, Vendors, Licenses, Domains, Certificates, **Price Quotes** | **Show IT Documentation** on and Tickets, assets & docs: Read. Asset Trash needs Assets (or Tickets, assets & docs) at Full. Price Quotes needs Departments: Read. A role with only the Assets permission sees only **Assets** (and **Asset Trash** at Full). |
| **Managed devices** | Sub-groups for overview, devices, automation, patching and software, settings and logs | RMM: Read (and the RMM module on). See [Managed devices](50-managed-devices-overview-and-alerts.md). |
| **Backups** | Backup status | RMM: Read and the backup integration on. |
| **People** | Opens the Company-wide list of people | Departments: Read. |
| **Reports** | Opens the report hub | Reports: Read. |
| Custom links | Links your administrator added, such as an intranet or password manager | Everyone except module-only logins. |

People are called **People** in the sidebar and **Contacts** on the page and inside a department; it is the same list. Billing, invoices, payments and expenses no longer exist; **Price Quotes** is a small separate tool for quoting prices (see [Price Quotes](35-price-quotes.md)).

### The three kinds of sidebar

The sidebar changes with how wide a view you are in. The scope is decided by the address of the page you open.

![Three sidebars side by side: app-level, department workspace and company-wide](images/getting-started/05-three-scopes.png)

*Figure 4 — The same app in three scopes. Call-outs (1) and (2) mark the way back and the scope label.*

- **App-level sidebar.** All departments together. Shown on the Dashboard, the Departments list and lists you open from a sidebar group, such as **Service Desk → Tickets**. Those lists cover every department, but you stay in this sidebar.
- **Department workspace.** When a page is opened for one department (you click it in the Departments list, or open a ticket that belongs to it), the sidebar becomes that department's own rail. The top shows its name and type, then **Overview**, **Contacts**, **Locations**, a **SUPPORT** section (Tickets, Recurring Tickets, RivetPanel when the endpoint agent is on, Projects), then Vendors, **Price Quotes**, Calendar, Knowledge Base and a **DOCUMENTATION** section (Assets, Licenses, Credentials, Networks, Printers, Network Drives, Racks, Certificates, Domains, Services, Contracts, Files). The **SUPPORT** and **DOCUMENTATION** headings fold open and shut. Every list and count is limited to that department.
- **Company-wide.** **People** opens a rail that says **Company-wide**. Its lists (Contacts, Locations and the documentation lists) span every department you may see.

To get back, click **All Departments** (1) at the top of either rail. If you cannot tell where you are, look at the top of the sidebar: it names the department or says **Company-wide**. The same list can look different in each scope: **Credentials** under **Knowledge** is the app-level list, while **Credentials** inside a department is limited to it. The Departments list starts with the department you opened most recently.

### The command palette (Ctrl+K)

The command palette is one box that jumps to any page or record. Press **Ctrl+K** (**Cmd+K** on a Mac), press **/** when you are not typing in a field, or click the **Ctrl K** chip in the search box.

![The command palette open with Recent and Go to sections](images/getting-started/06-command-palette.png)

*Figure 5 — The palette before you type. (1) Search box, (2) the **Recent** section, (3) the highlighted row, (4) key hints.*

1. Press **Ctrl+K**. Under **Recent** you see the last pages you opened from the palette (up to six, remembered in this browser only), then **Go to**, the first pages in your sidebar.
2. Type a few letters. Page names match loosely (**rcl** finds **Recurring Tickets**), and the list contains only pages you may see, because the palette reads your own sidebar. Administrators also find Settings pages by name.
3. After two characters, matching records appear below the pages, grouped by type. The last row, **Search everything for "…"**, opens the full results page.
4. Use **↑ ↓** to move, **Enter** to open, **Ctrl+Enter** (or **Cmd+Enter**) to open in a new tab and **Esc** to close.

![The palette after typing grace, showing tickets, a contact and linked records](images/getting-started/07-command-palette-search.png)

*Figure 6 — Typing finds records. (1) The box, (2) a record group, (3) the full-results row.*

Record groups include Departments, Contacts, Tickets, Assets, Knowledge Base, Credentials, Vendors, Domains, Software, Networks, Services, Documents, Recurring tickets and Linked records, all limited by your permissions. Nothing is stored on the server: recent pages live in your browser.

### Search everywhere

The search box in the top bar gives quick grouped results as you type.

![The live search dropdown for the word logistics showing grouped results](images/getting-started/08-search-everywhere.png)

*Figure 7 — Search everywhere. (1) The box, (2) a result group, (3) **See all results**.*

Type two or more characters. Results are grouped by type with up to five per group, and show only what your role may see. Archived records are not included. **Esc** closes the list. Choose **See all results** (or press Enter) for the full page.

![The full Global Search page with jump chips and result cards](images/getting-started/09-global-search.png)

*Figure 8 — The Global Search page for "printer". (1) Jump chips, one for each kind of result with its count. (2) A result card.*

Each chip scrolls to its group, so a search that returns six kinds of things can be scanned at a glance. Administrators also see matching Settings pages. Module-only logins have no search box.

### Notifications

![The notifications pop-up listing several notifications with Dismiss all and See all Notifications](images/getting-started/10-notifications.png)

*Figure 9 — The bell. (1) The bell, (2) one notification, (3) **Dismiss all**, (4) **See all Notifications**.*

Click the bell (1). Each entry (2) shows its type, time and text; click it to go to the related page. The pop-up lists eight to a page. **Dismiss all** (3) dismisses everything in the list; the notifications are kept and can be found again under **Dismissed**. **See all Notifications** (4) opens the full page. Notifications are yours alone: dismissing one does not remove it for anyone else.

![The Notifications page with search, Dismiss All, Dismissed and a feed of notifications](images/getting-started/11-notifications-page.png)

*Figure 10 — The Notifications page. (1) Search, (2) **Dismiss All**, (3) **Dismissed** (switches to dismissed ones; the button becomes **Active**), (4) one notification.*

On the page you can search, filter by date range (the funnel button), dismiss one at a time (check button), and send one to your phone as a push (phone button). **Dismiss All** dismisses every active notification after a confirmation.

To remove dismissed notifications for good, click **Dismissed**, then **Clear all dismissed** (the red button, shown only while you are looking at the dismissed list and it is not empty). RivetIT asks "Permanently delete all your dismissed notifications? This cannot be undone." and then deletes only your own dismissed ones; other people's are untouched, and the action is written to the audit log. Clearing cannot be undone, so use it only when you no longer need the history.

![The Dismissed notifications list with the Clear all dismissed and Active buttons](images/getting-started/32-notifications-dismissed.png)

*Figure 11 — The Dismissed view. (1) **Clear all dismissed** permanently deletes the list. (2) **Active** goes back to current notifications.* Ticket numbers in the text, such as **TCK-265**, are links to the ticket. Choose which categories reach your bell under **Account → Preferences** ([details](02-your-account.md#choose-what-reaches-your-phone-and-your-bell)).

### Themes

Each person can pick **Company default**, **Light** or **Dark** under **Account → Preferences**. The company default is set in Administration → Settings → **Theme**.

![The Departments page in the dark theme](images/getting-started/29-dark-theme.png)

*Figure 12 — The dark theme.*

### Roles and what you see

Every agent has one **role**. A role gives each area of the app a level: **None**, **Read** (view), **Modify** (add, edit and archive) or **Full** (also delete). Areas include Departments, Tickets, assets & docs, Assets, Credentials, Knowledge base, Reports, RMM, Training and Training kiosk. Administrators manage roles in Administration → Roles ([Users, roles and department logins](80-users-roles-and-department-logins.md)).

![The Administrator sidebar next to the Technician sidebar](images/getting-started/04-admin-vs-technician.png)

*Figure 13 — Same app, two roles. With the standard Technician role, Alerts, Training, Reports and the Administration area are missing.*

Compared with an administrator, a standard Technician:

- has no **Administration** entry; opening an Administration page shows "Administration is for administrators only";
- has no **Training**, **Reports** or **Alerts** entries until an administrator grants those permissions;
- can add and edit records but cannot delete them, because deleting needs **Full**.

Your administrator may have changed the standard roles.

![The No access page: You don't have access to this page, with a Go to Departments button](images/getting-started/12-no-access.png)

*Figure 14 — What you see when something is outside your role. (1) The message names the permission needed, (2) the button returns you to your home page.*

Two more limits apply:

- **Department access.** An administrator can restrict an agent to chosen departments (Administration → Users → edit → **Access** tab). You then see only those departments in lists and search, and opening another one shows "Access Denied - You do not have permission to access that department!".
- **Module-only (limited) logins.** A role that holds none of Departments, Tickets, assets & docs and Assets is a module-only login, typical for a Training manager or knowledge base editor. It has no Dashboard, no Work group, no search box, no custom links and no Integrations page. After sign-in it lands on its first module (Training, Knowledge Base, Reports, RMM, Alerts, then its own account page).

### Lists: search, filter, sort and page

Most list pages, such as People, Departments, Assets and Credentials, work the same way. The examples use People.

![The People list with call-outs on the search box, filters, Archived button, column heading and an open row menu](images/getting-started/13-list-anatomy.png)

*Figure 15 — A typical list, filtered to one department, with a row menu open.*

| # | Control | How it works |
|---|---|---|
| **(1)** | Search box | Type and press **Enter** or click the magnifier. It matches several fields at once (name, email, phone and so on). |
| **(2)** | Filters | Drop-downs beside the search box, here **Select Tags** and a department. They apply as soon as you choose. |
| **(3)** | **Archived** | Switches between active and archived records. |
| **(4)** | Column heading | Click to sort by that column; click again to reverse. An arrow marks the sorted column. |
| **(5)** | Row menu (**⋯**) | Actions for that row, for example **Details**, **Make Note**, **Edit**, **Move department** and **Archive**. What appears depends on the page and your role. |

Some pages hide the filters behind a funnel button.

![The Departments filter panel opened with Date range, Tag, Industry and Referral](images/getting-started/14-filter-panel.png)

*Figure 16 — Click the funnel (1) to open the filter panel. (2) is the date range, (3) the tag filter and (4) the industry filter.*

Change a filter to apply it. The date range filters by the date the record was created and starts as all time (`1970-01-01 - 2099-12-31`); click it to pick a range or a shortcut such as **This Month**. The panel opens by itself when a filter is active.

![Two rows ticked with the Bulk Action menu open](images/getting-started/15-bulk-actions.png)

*Figure 17 — Tick rows, then open **Bulk Action**. (1) Select-all box, (2) a row box, (3) the **Bulk Action** button.*

To act on several rows: tick the box beside each row (2), or the box in the header (1) to tick every row on the current page only; the **Bulk Action (n)** button (3) appears with the number selected (on Departments it is called **Action (n)**); choose an action. Some open a pop-up to ask for a value, such as **Set Department**. The footer of a long list offers 5, 10, 20, 50, 100 or 500 rows per page, saved as your **Records per page**. Add and edit forms open in a pop-up: red **\*** fields are required, **Create** or **Save** saves, and **Cancel**, **Esc** or a click outside closes it without saving. Saving shows a short message at the top for about five seconds (green for success, red for errors and for archive and delete).

### Pick lists you can type in

Wherever a form asks you to choose a department, contact, asset, location, vendor, category or similar, the list is a **searchable pick list**: click it, type a few letters to narrow it, and click a name. The same list works in the bulk-action bar of RMM Assets and in the **New Ticket** window.

- A single-choice list shows a small **x** (clear button) once something is chosen; click it to empty the list. There is no longer an empty "Select Contact" row to pick.
- While you type, the chosen value steps out of the way so the placeholder and your letters do not sit side by side, and the value shows straight away when you pick it.
- Long names end in an ellipsis instead of being cut off. A list inside a modal window scrolls the window so the open list is never hidden behind the buttons, and a list inside a scrolling table opens over the page.
- Lists depend on each other where they should: in **New Ticket** the **Asset** list offers only the chosen department's devices, and contacts load after you choose the department.

### Archive, Restore and Delete

These three actions are different, and only one of them can be undone.

| Action | What really happens | Who can do it |
|---|---|---|
| **Archive** | The record is hidden from lists, drop-downs, counts and search, but kept with all its links. | **Modify** on the area. |
| **Restore** | Brings an archived record back. Open the list, click **Archived**, then choose **Restore**. | **Modify**. |
| **Delete** | Removes the record permanently. | **Full**, so normally administrators. |

![The Archived view of People with the Bulk Action menu showing Restore and Delete](images/getting-started/16-archived-view.png)

*Figure 18 — The Archived view. (1) **Archived**, (2) **Restore**, (3) **Delete**.*

1. To remove something you no longer need, choose **Archive** and confirm.
2. To find it again, click **Archived** (1).
3. To bring it back, tick it and choose **Restore** (2).
4. Use **Delete** (3) only when the record must be gone for good. A bulk delete asks "Permanently delete N selected items? This cannot be undone."

Things to know:

- Deleting a department also removes everything filed under it, such as its people, assets, tickets and documents.
- **Archiving a person also archives their Department Portal sign-in.** Archiving a department stops its employees signing in to the portal.
- On **People**, **Anonymize & Archive** replaces the person's name and erases their contact details and notes. It cannot be reversed.
- On some lists the row-menu **Delete** is hidden unless an administrator enabled destructive deletes on the server.
- Archive, restore and delete are all written to the audit log.

### Words used in RivetIT

| Term | Meaning |
|---|---|
| **Department** | A part of the company, such as Finance & Accounting. Its people, tickets, assets and documents are filed under it. Also called a workspace when you view one. |
| **People** (Contacts) | An employee record. It belongs to one department. Not the same as an agent. |
| **Agent** | Staff who sign in to the RivetIT app to work: technicians and administrators. |
| **Role** | The set of levels (None, Read, Modify, Full) that decides what an agent can do. |
| **Department Portal** | The self-service site where employees sign in, on the same sign-in page as agents. |
| **Ticket** | A request or problem logged with the service desk. |
| **Asset** | A device or piece of equipment documented under a department. |
| **Credential** | A stored login kept in the encrypted vault. |
| **Module** | A feature area an administrator can switch on or off. |
| **Scope** | How wide the sidebar's view is: app-level, one department, or Company-wide. |
| **MFA / passkey / recovery code** | Three ways to prove it is you: an authenticator code, your device's fingerprint, face or PIN, and a one-time backup code. |

## Tips and good practice

- Learn **Ctrl+K**. It is the fastest way around, and it respects your role.
- Archive instead of deleting. You can always restore an archive, never a deletion.
- If a button or menu entry is missing, it is usually your role. Ask an administrator rather than looking for a workaround.
- Sign out on shared computers. Use **Account → Security → Active sessions** to end any browser you left behind.
- Keyboard: **Ctrl+K** or **/** opens the palette, **Esc** closes pop-ups, the search list and the narrow-window sidebar.

## Related guides

- [Your account](02-your-account.md): details, password, MFA, passkeys, preferences.
- [Dashboard and widgets](60-dashboard-and-widgets.md)
- [Employee portal for employees](70-employee-portal-for-employees.md)
- [Users, roles and department logins](80-users-roles-and-department-logins.md)
- [Settings reference](90-settings-reference.md)
