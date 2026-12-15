# RivetIT UI issues found while documenting beta 26.10.91

Found by the writers who re-shot the user guide against the demo (beta 26.10.91, DB 2.6.254), and by reading the code behind each page.
Nothing here was fixed; the app code was not changed. Severity: **functional** = something does not work or is wrong; **cosmetic** = layout, wording or label.

"Seen" means the writer saw it in the demo. "Code" means it was read in the code and not reproduced.

| # | Severity | Where | Problem | Evidence |
|---|---|---|---|---|
| 1 | functional | Asset list, row "..." menu | Archive, Restore and Move to Trash show only for role id above 2 (administrators and custom roles). The built-in Technician and Accountant roles do not see them there, although the asset Manage menu and the bulk menu follow the permission levels (Archive needs Support Modify, Move to Trash needs Full). Probably a bug. | Code |
| 2 | functional | Administration > Settings > RivetDocs | The page cannot be saved. It says "Run the database update first", but no database update creates `config_rivetdocs_enabled` and `config_rivetdocs_url` (the page code says update 2.6.151 does). | Seen + code |
| 3 | cosmetic | Managed devices > Execution audit | The When column shows about "6 h ago" for events just created. Looks like a UTC versus company-time offset. | Seen |
| 4 | cosmetic | Managed devices > Approvals | The Kind column wraps ("Schedu le"). | Seen |
| 5 | cosmetic | Run script dialog | The script picker renders blank until it is opened. | Seen |
| 6 | functional | Managed devices > Execution control | Only active suspensions are listed. Lifted suspensions never appear, although the page code handles them (they are visible only in Execution audit). | Seen + code |
| 7 | cosmetic | Department approval pop-up | The "not vetted" badges are clipped. | Seen |
| 8 | cosmetic | Asset page, Edit pop-up | The Relationships pop-up opens stacked on the Edit pop-up and shows two close buttons. | Seen |
| 9 | cosmetic | Onboarding Packet window | The window says notes are not hidden in the ticket copy, but the PDF masks them as `********`. Wording and behaviour disagree. | Code |
| 10 | cosmetic | People import; Start a workflow for many people | "Also start an onboarding workflow" is still offered when the onboarding/offboarding switch is off, although every start is refused. The breadcrumb reads "Bulk Onboarding" while the card title is "Start a workflow for many people". | Seen + code |
| 11 | cosmetic | Administration > Service catalog, item pop-up | Fixed 720 px width, so the Request form and Approval steps tables are cramped. | Seen |
| 12 | cosmetic | New User and Edit User pop-ups | The hint says "Minimum 8 characters", but the server enforces the sign-in policy minimum (12 by default). | Seen |

## Seen on 26.10.83, not rechecked on 26.10.91

Please recheck these on the current beta; they may already be fixed.

- Assets and Domains lists: the Name column wraps one character per line at 1440 px with the sidebar open.
- Date-range picker: the "Last year" label wraps letter by letter.
- Department portal: the top bar clips the user menu and Sign out for managers and department administrators, even at 1920 px.

## Where the user guide documents each one

The guide describes the current behaviour as a **Note** where a reader would hit it: pages 32 (assets), 50 to 53 (managed devices), 23 (workflows and the Onboarding Packet), 22 and the settings reference chapters 01, 04 and 08.
