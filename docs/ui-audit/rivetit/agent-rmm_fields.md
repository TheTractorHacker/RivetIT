# agent/rmm_fields.php

Page title: Summit Ridge Manufacturing - RMM Fields

Automated pass on 26.10.91 (demo, dark theme). Not a manual click-through of every control; see 00-summary.md for what this covers.

| Role / width | Result |
|---|---|
| Administrator, 1440 px | 200 - raw text: {{ …partment, site or device. Put {{field.name}} in a script parameter and |
| Technician, 1440 px | 403 - no problem found |
| Administrator, 390 px (phone) | 200 - raw text: {{ …partment, site or device. Put {{field.name}} in a script parameter and |
| Portal user / kiosk user | not tested (not seeded on this demo) |

Severity of what was found: **none**

Screenshot (administrator, 1440 px): `/home/sysadmin/ui-audit-shots/agent_rmm_fields.php.png`

Fix status: "{{field.name}}" is literal help text, not a template leak. No change.
