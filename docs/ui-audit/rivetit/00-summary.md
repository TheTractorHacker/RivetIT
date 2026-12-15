# RivetIT beta 26.10.91 UI audit: summary

Demo: Summit Ridge, dark theme, administrator Alex Morgan and technician Priya Nair. Fixes are on separate branches (never merged): `qa-known-issues`, `qa-audit-fixes`. Screenshots are kept outside the repo in `/home/sysadmin/ui-audit-shots/` (31 MB).

## What was covered, and what was not

- **Automated pass, 265 of the Agent and Administration top-level pages**: loaded as administrator at 1440 px, as technician at 1440 px and as administrator at 390 px. Each load was checked for server errors, PHP warnings, raw `undefined`/`NaN`/`Array`/`[object Object]` text, browser console errors, sideways overflow and clipped labels. One file per page: `<area>-<page>.md`.
- **The known-issues list**: all 12 plus the 3 rechecks, in `00-known-issues.md`.
- **Permission consistency**: every link the technician's menu shows was loaded as the technician; none returned "Access denied" (the technician is refused 155 pages, and none of them is linked from the menu).
- **Not done**: clicking every button, row menu, bulk action, tab, filter, form (valid, empty, invalid), Escape and reload mid-flow, keyboard use, 1280 and 1920 px, light theme; pages that need an id in the address (about 12 returned 404 without one); the 914-field settings walk (`scan-fields.py` was not run); portal and kiosk users (not seeded); a fresh demo (`build-demo.sh` needs MySQL root, which this machine does not give me). Managed-devices pages were only loaded after I switched Policies, Scripts and Alerting on in the demo.
- A page reporting "no problem found" means only that the automated checks passed.

## Findings

| Severity | Found | Fixed | Open |
|---|---|---|---|
| Functional | 5 (RivetDocs cannot save; asset row menu permissions; lifted suspensions hidden; bare ticket.php returns 500; hint/limit mismatch counted under cosmetic) | 4 | 0 (Execution audit "6 h ago" clock mismatch needs a decision) |
| Cosmetic | 9 confirmed or fixed (Kind wrap, people-import picker, breadcrumb, password hint, service catalog width, workflows phone overflow, card-header badges at phone width, and the earlier badge and tooltip fixes) | 8 | compliance report at phone width, Run script picker, department approval badges, Onboarding Packet wording, Date-range "Last year", department portal top bar (not reproducible here) |

Not reproduced: Assets and Domains Name column wrapping (fine at 1440 px).
Intended: stacked Relationships pop-up over Edit.

## Guide pages and screenshots to re-shoot

| Change | Guide page | Picture |
|---|---|---|
| Archive/Restore in the asset row menu for Technicians | 32 assets | asset list row menu, as a technician |
| RivetDocs settings saves (no "update first" notice) | 90 / reference 01 | Administration > Settings > RivetDocs |
| Execution control lists lifted suspensions | 50-53 | Execution control (Suspensions card) |
| Password hint shows the policy minimum | 80 | New User, Edit User pop-ups |
| People import and bulk start only offer startable templates; breadcrumb | 23 | People import, Start a workflow for many people |
| Service catalog item pop-up is wider | 12 / reference 05 | item pop-up (Request form, Approval steps) |
| Workflows list table scrolls on a phone | 23 | none unless phone shots exist |
| Card-header badges wrap at phone width | integration settings pages | phone-width shots only |
