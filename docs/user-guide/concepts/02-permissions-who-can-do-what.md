# Permissions: who can do what

## In one minute

Every staff person has exactly one role. A role gives a level for each part of RivetIT, called a module: None, Read, Modify or Full. Read lets you look, Modify lets you add and edit, and Full lets you delete as well. Administrators skip the table and have Full everywhere. Separately, a person can be limited to some departments: with no departments ticked they see all of them, and with some ticked they see only those. Portal users, kiosk devices and API tokens do not use roles in the same way, and each has its own, narrower rule. Roles are checked on every click, so a change applies from the person's next request. The level check and the department check are called separately by each page, in the order that page chooses; both must pass.

## How it works

![Flow chart of the staff permission check: valid session, module-only fence, admin shortcut, role level lookup, module switch (where a page checks it), then department ticks](diagrams/permission-check.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2 | includes/check_login.php; includes/auth_check.php; includes/load_user_session.php (user type, active, archived) |
| 4, 5 | includes/module_access.php, itflow_is_limited_user and itflow_limited_access_decision; includes/check_login.php (calls them on every staff request) |
| 6, 7 | functions.php, lookupUserPermission (admin returns 3); includes/load_user_session.php (admin flag from the role) |
| 8 | functions.php, lookupUserPermission (modules joined to user_role_permissions; no row returns false) |
| 9, 10 | functions.php, enforceUserPermission; includes/module_access.php, itflow_render_denied |
| 11, 12 | Menus and optional-module pages test the install-wide switches (agent/includes/side_nav.php; src/Training/Core/Access.php, enabled and pageGuard) |
| 13 to 16 | functions.php, enforceClientAccess; includes/access_guard.php, userMayAccessClient; includes/load_user_session.php (department list for list pages) |

</details>

### The same flow as text

A department is called a client in the code. Steps 6 to 14 are the checks that apply: each page calls the level check and the department check separately, in the order that page chooses, and both must pass. The module switch is checked by menus and by some module pages, not inside the level lookup; do not rely on it as an access control.

1. **You:** Open a staff page or submit a form → go to step 2.
2. **RivetIT:** Is the session valid and the login an active, unarchived staff account? (security check) → no: go to step 3; yes: go to step 4.
3. **RivetIT:** Sent to the sign-in page
4. **RivetIT:** Module-only login asking for a page outside its allowed list? (landing pages go to its home) (security check) → yes: go to step 5; no: go to step 6.
5. **RivetIT:** 403 page, or a landing page redirects to the login's home
6. **RivetIT:** Does the role have Admin access? → yes: go to step 7; no: go to step 8.
7. **RivetIT:** Level is Full (3) for every module → go to step 11.
8. **Database:** Look up the role's level for this module; no row means None (0) (stored data) → go to step 9.
9. **RivetIT:** Is the level at least what this page or action needs? (security check) → no: go to step 10; yes: go to step 11.
10. **RivetIT:** 403 page names the access needed
11. **RivetIT:** Optional module: is it switched on in Settings, Modules? (only some pages check; Training checks before the level) → no: go to step 12; yes: go to step 13.
12. **RivetIT:** Menu entry hidden; a page that checks says the module is off
13. **RivetIT:** Does the record belong to a department? Is the user an admin? → no department, or admin: go to step 16; department, not admin: go to step 14.
14. **RivetIT:** Does the user have department ticks, and is this department ticked? (security check) → no ticks, or ticked: go to step 16; ticks, not this one: go to step 15.
15. **RivetIT:** Access Denied, back to the department list, and the denial is logged
16. **RivetIT:** Allowed

## Details

### Levels: 0 to 3, and the stale comment

The level a role holds for a module is a number from 0 to 3, and an administrator always resolves to 3. The screen shows names:

| Number | On screen | Meaning |
|---|---|---|
| 0 | None (or Off for switch-style modules) | No access. A role with no row for a module is the same as None |
| 1 | Read | View |
| 2 | Modify | Also add and edit |
| 3 | Full | Also delete (and a few extra actions, listed per module) |

Each level includes the one before it. A few modules are switches: Reporting, RMM alerts, Acknowledge RMM alerts, RMM sync, RMM remote connect and RMM final approval only ask whether the level is above zero, so they show as Off or On. RMM execution control stops at level 2, and RMM devices treats 3 the same as 2.

A code comment on the internal authorization class says levels run 0 to 2. That comment is out of date. The lookup returns 3 for administrators and the role editor stores 0 to 3; where this guide and that comment differ, this guide is right. Denial messages use the words "view", "edit" and "full" for the same three levels.

What each module unlocks is in [Users, roles and department logins](../80-users-roles-and-department-logins.md#what-each-permission-unlocks). Roles are edited under **Administration → Roles**; the field list is in the [settings reference](../reference/04-users-roles-and-security-a.md#roles).

### Roles that exist from the start

| Role | Admin access | Levels it starts with |
|---|---|---|
| Administrator | Yes | Everything (the table is ignored) |
| Technician | No | Departments, Tickets, assets & docs, Credentials, Sales, Knowledge base and Assets at Modify. No Reporting |
| Accountant | No | Departments, Tickets, assets & docs, Sales and Assets at Read; Financial at Modify; Reporting on |

"Built-in" appears only in the description. Technician and Accountant can be edited like any role you create. These are the values a new installation starts with; an older installation may have changed them.

### Department scoping (the Access tab)

Department scoping is a second, independent check. It answers "which departments' records can this person reach", while the role answers "what may they do".

| Situation | Result |
|---|---|
| Administrator | Every department |
| Staff user with no departments ticked | Every department. An empty list means no restriction, not "nothing" |
| Staff user with some ticked | Only those departments. Lists and searches are filtered, and opening a record in another department is refused |
| A record that belongs to no department | Open to any staff member who passes the role check, as for an administrator |
| A user whose only tick is "no department" | Treated as restricted, so no real department is reachable |

A refusal on a page shows "Access Denied" and returns the person to the department list; it is logged when the person has ticks and the department is not among them. API and JSON requests answer 403 instead of redirecting. The role level and the department check are both needed: Modify on Tickets does not open a department the person has not been ticked for.

Training is the exception to "no ticks means everything". At Read and Modify, the role editor says the person sees only people in the ticked departments, and with no ticks sees nobody; at Full the ticks are ignored. See [Training overview and permissions](../40-training-overview-and-permissions.md).

### Module-only logins

A role that is not an administrator and holds none of Departments, Tickets, assets & docs and Assets at Read or above is a module-only login (a Training manager, a learner, a knowledge base editor). It is fenced to its own modules' pages, its account pages and its notifications. Landing pages (the agent start page and the dashboards) redirect it to its own home; every other page outside the allow-list answers a 403 page. Its home is the first of Training (or Training kiosk), Knowledge base, Reports, RMM and Alerts that the role holds and, for Training, Knowledge base and RMM, that is switched on; otherwise the account page. A role holding any of the three IT modules is never limited. Details: [Module-only logins](../80-users-roles-and-department-logins.md#module-only-logins).

### Who is who: administrator, technician, portal user, kiosk user

| | Administrator | Technician (staff, any non-admin role) | Portal user (department login) | Kiosk user |
|---|---|---|---|---|
| Account type | Staff account whose role has Admin access | Staff account | Separate portal account tied to one contact in one department | No account: an enrolled device plus a training PIN |
| Where | Staff area and Administration | Staff area only | `/client/` | `/kiosk/` |
| What decides access | Level 3 on every module, all departments | Role levels, then department ticks | The contact's department, its portal role (none, supervisor or manager) and the contact's primary or technical flag | The kiosk session role: learner, trainer, check-in or hand-off |
| Can open Administration | Yes | No: the page answers 403 | No | No |
| Sees other departments | Yes | Only if no ticks, or ticked | No: one department | No |
| Time limits | Session idle and absolute limits | Same | Session also ends if the contact or department is archived or the portal is switched off | Device and session expire on their own timers |

Extra points:

- **Portal users have no roles or modules.** What they see in the portal depends on their department, their contact flags and portal role. An administrator may give a portal login a module-only staff role, which opens that one module in the staff area (for example Training). It never opens the IT side: a role holding Departments, Tickets, assets & docs, Assets or Admin access cannot be given to a portal login.
- **A department login that holds a staff role cannot be rewritten by a department contact.** Only administrators change those.
- **The portal preview** lets an administrator see a department's portal read-only. It is re-checked against the database on every request and borrows no employee identity.
- **Kiosk devices never keep a staff session.** The device cookie and the session cookie are separate from the staff cookies, and the staff cookies are cleared on a kiosk. Administrators or people with the Training kiosk permission set devices and PINs up from the staff area.
- **Guest links** carry a random token for one record and no account. They grant nothing else.
- **API.** A user token acts as that person: it needs the same module level, and the department list applies the same way (no ticks means all). An integration client (its Client ID and secret give a short-lived access token; the old API key header is no longer accepted) is not a role holder: its scopes and its department list are its only authority, and a route it holds no scope for answers 403. See [API: getting started](../110-api-getting-started.md).
- **Remote MCP.** The person who signs in is checked against their role for each tool, with the same department rule, and calls are rate limited (60 calls per user per 60 seconds). The API default is 300 per minute per token. With Redis down these limits are not enforced. See [AI and Remote MCP](../103-ai-and-remote-mcp.md).

### The install-wide module switch is separate

**Administration → Settings → General → Modules** decides whether an optional module exists at all (Knowledge Base, Training, Remote MCP and others). The switch hides menu entries and is enforced by some module pages (Training checks the switch first, then the level). Not every optional-module page re-checks it, so a typed address may still open for a role that holds the level. Do not rely on the switch as an access control. A switched-on module still needs the role level. The role editor marks a module that is off, for example "RMM is off". The level lookup itself does not read the switch. See the [Modules reference](../reference/01-general-and-appearance.md#modules).

### What goes wrong

- **"Your role needs view access to ..." on a page you used to open.** The role was lowered or archived, or the module was switched off. Ask an administrator; changes apply from the next request.
- **A technician sees no departments, or too many.** Open **Users → Edit → Access**. Unticked means all; ticks restrict.
- **A role editor change does nothing.** Check the Modules switch for that module; where a page enforces it, the switch wins.
- **Devices & PINs is missing from the Training menu.** The menu entry sits inside the Training menu, which needs Training at Read. The page itself only checks Training kiosk, and a role holding only Training kiosk lands on it directly.
- **A department contact cannot edit contact sign-off details.** Editing a contact's email or primary, technical or billing flags needs Full in both Departments and Tickets, assets & docs.

### Who can change permissions

Only administrators, from **Administration → Roles** and **Users**. The last administrator role that still has an active user cannot lose admin access or be archived.

### Not verified

- Exact department-tick rules inside the Training module beyond what the role editor states.
- Not covered by the diagram: the two-factor gate (an agent who must enrol is confined to account pages), idle and absolute session timeouts, and remember-me restoration. See [Sign-in and sessions](03-sign-in-and-sessions.md).
- Portal role effects page by page; the [portal guides](../72-portal-administration.md) describe the screens.

## Related guides

- [Architecture and the life of a request](01-architecture-and-request-lifecycle.md)
- [Users, roles and department logins](../80-users-roles-and-department-logins.md)
- [Sign-in security and single sign-on](../81-sign-in-security-and-single-sign-on.md)
- [Training overview and permissions](../40-training-overview-and-permissions.md)
- [Settings reference: Roles](../reference/04-users-roles-and-security-a.md#roles)
- [Settings reference: Modules](../reference/01-general-and-appearance.md#modules)
