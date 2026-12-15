# Known issues from docs/user-guide/tools/ui-issues-rivetit.md (checked on beta 26.10.91, DB 2.6.254)

Tested on the Summit Ridge demo (administrator Alex Morgan, technician Priya Nair), 1440 px wide, dark theme.
Fixes are on the branch `qa-known-issues` (not merged). "Re-shoot" lists the guide pages whose pictures change.

| # | Severity | Page | Role | Action | Expected | Actual | Status | Re-shoot |
|---|---|---|---|---|---|---|---|---|
| 1 | functional | Assets list, row menu | Technician, administrator | Open the row "..." menu on an active and on an archived asset | Archive and Restore for Support/Assets Modify, Move to Trash for Full, the levels the server enforces | Confirmed in code and on the demo: the menu used `role id > 2`, so Technicians saw Edit and Copy only | **Fixed** (a8308875c). Technician now sees Archive/Restore and no Trash; administrator sees all | guide 32 (asset list row menu) |
| 2 | functional | Administration > Settings > RivetDocs | Administrator | Open the page, tick On, enter an address, Save | Saved | Confirmed: `config_rivetdocs_enabled` / `config_rivetdocs_url` were never created by any update or by db.sql, so the page said "Run the database update first" | **Fixed**: DB 2.6.255 adds both columns (and db.sql). Ran the update on the demo, saved and reset on the page | guide 90 / reference 01 (RivetDocs page: the "update first" notice disappears) |
| 3 | cosmetic | Managed devices > Execution audit | Administrator | Read the When column on a fresh event | "just now" | Cause found: the page reads `audit_events.created_at` as UTC, but that column is filled with the database server's own clock (`NOW()`). On the demo the host runs in US Central, so it is six hours off. A server whose database clock is UTC shows it right | **Open**: needs a decision (store UTC, or read it in the server's zone). Not a display-only fix | none |
| 4 | cosmetic | Managed devices > Approvals | Administrator | Read the Kind column | One word per line | "Schedule" wrapped when detail rows made the table narrow | **Fixed** (no-wrap on the cell); not reproduced in a screenshot because the demo has no approval requests | guide 50-53 (Approvals) |
| 5 | cosmetic | Run script dialog | Administrator | Open the dialog | Script picker shows its choice | Not reproduced yet (no devices on the demo) | **Open** | |
| 6 | functional | Managed devices > Execution control | Administrator | Suspend all scripts, then resume | The lifted suspension stays listed as "Lifted" | Confirmed: the page asked the API for active suspensions only | **Fixed** (include_lifted=1; a lifted whole-instance suspension no longer shows the red banner). Verified on the demo: suspend, resume, row shows "Lifted by Alex Morgan: QA lifted" | guide 50-53 (Execution control) |
| 7 | cosmetic | Department approval pop-up | Administrator | Open | Badges fully visible | Not reproduced (no pending department approvals on the demo) | **Open** | |
| 8 | cosmetic | Asset page, Edit, Relationships | Administrator | Open Relationships from Edit | | Two dialogs stack by design so unsaved edits are kept; each has its own close button | **Intended** as built; a "Back" label would help | |
| 9 | cosmetic | Onboarding Packet window | Administrator | Read the note and the PDF | Note matches the PDF | Code: the ticket copy masks passwords only (`PacketPdf::render(... $mask)`); the note says notes are not hidden, which agrees. The reporter's "notes masked" was not reproduced; needs a PDF check | **Open** (needs the PDF) | |
| 10 | cosmetic | People import; Start a workflow for many people | Administrator | Open with the onboarding/offboarding switch off | No onboarding choice | Confirmed in code | **Fixed**: both pickers use `WorkflowService::startableTypesSql()`; the breadcrumb now matches the card title | guide 23 (import and bulk start) |
| 11 | cosmetic | Service catalog item pop-up | Administrator | Open an item | Tables readable | Not yet checked | **Open** | |
| 12 | cosmetic | New User / Edit User | Administrator | Read the hint | Real minimum | Confirmed: hint said 8, server enforces the sign-in policy minimum (12) | **Fixed**: shows the configured minimum. Verified: "Minimum 12 characters" on the demo | guide 80 (New User, Edit User) |

## The three to recheck

| Item | Result |
|---|---|
| Assets and Domains lists: Name column wraps one character per line at 1440 px | **Not reproduced** on 26.10.91: Assets Name column 170 px, Domains 220 px, no horizontal overflow |
| Date-range picker: "Last year" wraps letter by letter | **Not rechecked** (could not find the picker on the pages tried); open |
| Department portal: top bar clips the user menu and Sign out | **Not rechecked**: needs the portal seed, which this demo lacks; open |
