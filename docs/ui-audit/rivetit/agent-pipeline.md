# agent/pipeline.php

Page title: Summit Ridge Manufacturing - Pipeline

Automated pass on 26.10.91 (demo, dark theme). Not a manual click-through of every control; see 00-summary.md for what this covers.

| Role / width | Result |
|---|---|
| Administrator, 1440 px | 200 - no problem found |
| Technician, 1440 px | 200 - no problem found |
| Administrator, 390 px (phone) | 200 - horizontal overflow 36px |
| Portal user / kiosk user | not tested (not seeded on this demo) |

Severity of what was found: **cosmetic**

Screenshot (administrator, 1440 px): `/home/sysadmin/ui-audit-shots/agent_pipeline.php.png`

Fix status: Phone width: the kanban board is wider than the screen; it scrolls sideways by design. No change.
