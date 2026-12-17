# RivetIT UI issues found while documenting beta 26.10.91

Found by the writers who re-shot the user guide against the demo (beta 26.10.91, DB 2.6.257), and by reading the code behind each page.
Seven of the twelve issues were fixed in the current beta (see "Fixed in the current beta" below); five are still open. Severity: **functional** = something does not work or is wrong; **cosmetic** = layout, wording or label.

"Seen" means the writer saw it in the demo. "Code" means it was read in the code and not reproduced.

## Still open

| # | Severity | Where | Problem | Evidence |
|---|---|---|---|---|
| 3 | cosmetic | Managed devices > Execution audit | The When column shows about "6 h ago" for events just created. Looks like a UTC versus company-time offset. | Seen |
| 5 | cosmetic | Run script dialog | The script picker renders blank until it is opened. | Seen |
| 7 | cosmetic | Department approval pop-up | The "not vetted" badges are clipped. The beta only fixed badges in card headers on a phone (see below), not this pop-up; whether the pop-up is now correct was not verified. | Seen |
| 8 | cosmetic | Asset page, Edit pop-up | The Relationships pop-up opens stacked on the Edit pop-up and shows two close buttons. | Seen |
| 9 | cosmetic | Onboarding Packet window | The window says notes are not hidden in the ticket copy, but the PDF masks them as `********`. Wording and behaviour disagree. | Code |

## Fixed in the current beta

These were listed here as open. The beta (merged from origin/beta) changes the code behind each one.

| # | Where | What changed |
|---|---|---|
| 1 | Asset list, row "..." menu | Archive and Restore show for anyone with Modify access to Assets, and Move to Trash for Full, the same levels the server enforces. Technicians no longer need the asset page for these. |
| 2 | Administration > Settings > RivetDocs | The page can be saved. Database update 2.6.256 adds the two missing settings columns; run Administration > Update > Update Database. |
| 4 | Managed devices > Approvals | The Kind column no longer wraps. |
| 6 | Managed devices > Execution control | Lifted suspensions are listed too, with the lifting person, and a lifted whole-instance suspension no longer shows the red banner. |
| 10 | People import and Start a workflow for many people | The workflow picker lists only templates that can be started (no onboarding or offboarding while that switch is off) and the breadcrumb matches the card title. |
| 11 | Administration > Service catalog, item pop-up | New and Edit open at the extra-large size, so the Request form and Approval steps tables are no longer cramped. |
| 12 | New User and Edit User pop-ups | The password hint shows the configured sign-in policy minimum (12 by default) instead of "Minimum 8 characters". |

Related fixes in the same beta, not tracked as numbered issues: status badges in card headers wrap below the title on a phone instead of running off the card (for example "Cannot reach server" on integration settings pages), badges inside a line of small text are sized to the text, and the Online / Offline / Stale / Never legend on the Endpoint agent settings page is compact and centred.

## Seen on 26.10.83, not rechecked on 26.10.91

The current beta does not change the code behind these three, so they are expected to be still present. Recheck them when the demo is next opened.

- Assets and Domains lists: the Name column wraps one character per line at 1440 px with the sidebar open.
- Date-range picker: the "Last year" label wraps letter by letter.
- Department portal: the top bar clips the user menu and Sign out for managers and department administrators, even at 1920 px.

## Where the user guide documents each one

The guide describes the behaviour as a **Note** where a reader would hit it. Notes for the fixed issues (1, 2, 4, 6, 10, 11, 12) may describe the old behaviour and should be checked against the list above: pages 32 (assets), 50 to 53 (managed devices), 23 (workflows and the Onboarding Packet), 22 and the settings reference chapters 01, 04 and 08.
