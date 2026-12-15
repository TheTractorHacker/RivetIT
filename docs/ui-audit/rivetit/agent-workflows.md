# agent/workflows.php

Page title: Summit Ridge Manufacturing - Workflows

Automated pass on 26.10.91 (demo, dark theme). Not a manual click-through of every control; see 00-summary.md for what this covers.

| Role / width | Result |
|---|---|
| Administrator, 1440 px | 200 - no problem found |
| Technician, 1440 px | 200 - no problem found |
| Administrator, 390 px (phone) | 200 - horizontal overflow 265px |
| Portal user / kiosk user | not tested (not seeded on this demo) |

Severity of what was found: **cosmetic**

Screenshot (administrator, 1440 px): `/home/sysadmin/ui-audit-shots/agent_workflows.php.png`

Fix status: Fixed on qa-audit-fixes: table in a responsive wrapper; phone overflow gone (verified).
