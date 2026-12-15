# Managed devices: overview and alerts

**Managed devices** is the part of RivetIT that watches the computers and servers your company depends on: which ones are online, which are running out of disk or waiting for a restart, which have unapplied updates, and which problems need a person right now. This page introduces the area, the **RMM Dashboard**, and the **Alerts** centre where every problem from every source lands, plus the two tools that keep alerts useful: **maintenance windows** (planned work should not page anyone) and **escalation policies** (an unanswered alert must not be forgotten).

"RMM" means remote monitoring and management. RivetIT can do this with its own **endpoint agent** (a small program on each machine, covered in the [next guide](51-endpoint-agent-installing-and-fleet.md)) and can also read from an RMM tool you already run (see [third-party RMM, Intune, MDM, UniFi and backups](55-intune-mdm-unifi-backups-and-third-party-rmm.md)). Both feed the same dashboard and the same alert list.

| | |
|---|---|
| **Where to find it** | Sidebar: **Managed devices**, then **Overview > RMM Dashboard**. **Alerts** is its own sidebar entry above **Organization**. |
| **Who can use it** | A role with **RMM devices** (Read) sees the menu, dashboard, devices and the pages below. **Device groups** and **Device approvals** are visible to such a role but only an administrator changes anything on them. **Execution audit** needs the role module **RMM execution control** (Read) and **Asset Trash** needs **Assets** level 3. The **Alerts** page needs **RMM alerts**; acknowledging and resolving needs **Acknowledge RMM alerts**; the **Sync Now** button needs **RMM sync**; making a ticket from an alert needs **Tickets, assets & docs** (Modify). Maintenance windows and escalation policies are managed by roles with **RMM devices** (Modify) and administrators. |
| **Turn it on** | An administrator switches the module on under **Administration > Settings > Endpoint agent** ([administration guide](56-administration-endpoint-agent.md)). Nothing shows in the menu while it is off. |

> **Example data, not a live connection.** Every device, alert and number in these screenshots is sample data from the fictional Summit Ridge Manufacturing demo. No real agent or RMM tool is attached.

## What it's for

- See fleet health at a glance: online and offline counts, machines under pressure, machines waiting for a restart, patch status.
- Deal with problems in one list, whether they come from the endpoint agent, a connected RMM tool, a backup product or a network device.
- Turn an alert into a ticket, or let RivetIT do it for the severities you choose.
- Keep planned work (patching, restarts) from creating noise, and make sure a critical alert reaches a second person if the first does not react.

## A quick tour

### The menu

![The Managed devices part of the sidebar with its groups expanded](images/endpoints/50-01-sidebar.png)

*Figure 1 — The Managed devices menu.*

The menu has five groups, each remembering whether you left it open. Entries only appear when the matching switch is on and your role allows them:

| Group | Entries |
|---|---|
| **Overview** (1) | **RMM Dashboard** (2), **Agent Fleet** (3) |
| **Devices** | **Add device** (4), **Device groups**, **Device approvals**, **Approvals**, **Hypervisors**, **Assets**, **Asset Trash**, **Network**, **Mobile devices**, **Intune Devices** |
| **Automation** | **Policies**, **Scripts**, **Starter pack**, **Schedules**, **Execution control**, **Execution audit**, **Maintenance windows**, **Escalation policies**, **Log rules**, **Check Policies** |
| **Patching & software** | **Patch compliance**, **Patch approvals**, **Linux fleet**, **Patch policies**, **Software catalog**, **Software assignments**, **Software report** |
| **Settings & logs** | **Custom fields**, **Logs** |

New since the earlier release: **Device groups** and **Device approvals** (see [the fleet guide](51-endpoint-agent-installing-and-fleet.md#device-groups)), **Approvals**, which moved from **Automation** to **Devices**, **Execution control** and **Execution audit** ([policies guide](52-rmm-policies-scripts-schedules-and-checks.md#execution-control-and-execution-audit)), **Linux fleet** ([patching guide](53-patching-software-logs-and-hypervisors.md#linux-fleet)) and **Asset Trash** (deleted assets wait there 30 days; see [Assets](32-assets.md)). Entries whose switch is off (for example **Hypervisors** or **Linux fleet**) are left out, and **Execution audit**, **Starter pack** and the patching pages also need the matching ability.

Callouts: 1 the group, 2 the dashboard, 3 the fleet of agent devices, 4 the installer builder.

### The RMM Dashboard

![The RMM Dashboard with stat cards, Fleet Health and Patch Compliance](images/endpoints/50-02-rmm-dashboard.png)

*Figure 2 — The RMM Dashboard.*

1. **Create installer** opens the same builder as **Add device**. It is hidden for people who may not install agents.
2. The first row of cards: **Online**, **Offline**, **Managed** (every linked device from any source), **New Alerts** (with how many are critical or error), **Open Tickets** and **Script Runs** in the last 24 hours.
3. **New Alerts** shows the number waiting for someone, with how many of them are critical or error.
4. **Fleet Health** lists devices under pressure (by their custom name when a technician has set one, see [rename a device](51-endpoint-agent-installing-and-fleet.md#give-a-device-a-friendly-name)) with CPU, RAM and Disk percentages (colour-coded green, amber or red) and a flag when a restart is needed or the device is in maintenance. The badges above it count **need reboot**, **pressured** and **maintenance**.
5. **Patch Compliance** shows **Up to date**, **Pending** and **Unknown** devices, the percentage compliant, and a **Needs updates** list.

The header also shows **Last sync**, an **Alerts** button, an integration picker and **Sync Now** for the connected RMM tool. Lower down, **Alert Volume (last 30 days)** and **Alerts by Severity** show trends.

![The whole RMM Dashboard on one tall screen](images/endpoints/50-03-rmm-dashboard-full.png)

*Figure 3 — The full dashboard, including the charts and the recent alerts.*

> **Note.** The dashboard mixes devices from the endpoint agent and from a connected RMM tool, so **Managed** can be larger than the **Agent Fleet** count. Every figure counts one device per asset: an asset watched by two RMM tools is counted once. **New Alerts** also counts alerts whose automatic ticket failed.

### The Alerts centre

![The Alerts page with counters, filters and the alert list](images/endpoints/50-04-alert-centre.png)

*Figure 4 — The Alerts centre.*

1. Four counters: **New alerts** (open, not yet acknowledged), **Critical + error open**, **Acknowledged** and **Resolved**.
2. **Source**: **Endpoint agent**, **RMM integrations**, **Backup** or **Network**.
3. **State**: **New**, **Acknowledged**, **Resolved**, **New + acknowledged** or **All**.
4. **View**: **List**, **Grouped by device** or **Grouped by check**. Grouping turns twenty alerts from one broken PC into one line.
5. Row buttons: **Ticket**, **Acknowledge**, **Resolve**.
6. **Apply** runs the filter; **Reset** clears it.

You can also filter by **Severity** (Critical, Error, Warning, Info), **Department** and free-text **Search** (message, device, check or department). Tick rows to act on several at once.

![Alerts grouped by device](images/endpoints/50-05-alerts-grouped.png)

*Figure 5 — Grouped by device.*

## Common tasks

### Work through new alerts

1. Open **Alerts**. The state filter starts on **New**.
2. Open the device (its name is a link) to see why it is unhappy; the [device page](51-endpoint-agent-installing-and-fleet.md#the-device-page) shows live health, checks and history.
3. Press **Acknowledge** to tell colleagues you are on it. Escalation stops for an acknowledged alert.
4. When fixed, press **Resolve**. For endpoint-agent checks, an alert also closes by itself once the check passes the configured number of times in a row (the **Successes before it recovers** setting, 2 by default).
5. If the work needs tracking, press **Ticket**. The ticket is created for the device's department.

### Create tickets automatically

An administrator picks the severities in **Administration > Settings > Integrations > RMM > Automatic Ticket Creation** (Critical, Error, Warning, Info). The same tab has **Alert tickets**: a **Category for alert tickets**, and optional routes ("When the alert is" a kind of check such as **Disk space** or **Service**, a source such as **RivetIT endpoint agent**, or a severity; "use this category" and a **Priority**). The most specific route wins.

### Plan a maintenance window

1. **Managed devices > Automation > Maintenance windows**, then **New window**.
2. Give it a **Name** and choose **What happens during the window**: **Mute** (alerts that would open are held back and open after the window if the check is still bad; escalation pauses; scripts still run) or **Suppress** (results are recorded but not evaluated, and scheduled scripts for the device pause until the window ends).
3. Choose **Applies to** (**All devices**, or one department, site, group, tag or device) and **Schedule**: **One time** (**Starts** and **Ends**, up to 366 days) or a repeating schedule, with a **Time zone**.
4. Add a **Note**, leave **Window is on** ticked, and press **Create window**.

![The New maintenance window form above the list of windows](images/endpoints/50-07-new-maintenance-window.png)

*Figure 6 — A new maintenance window.*

![The list of maintenance windows with mode, scope, schedule and on/off](images/endpoints/50-06-maintenance-windows.png)

*Figure 7 — Windows: the demo has one live window (Patch Tuesday reboots, every Tuesday 22:00 for 2 hours) and three Starter windows that were created switched off.*

> **Note.** The three Starter windows say "local time" in their description but are created in **UTC**. Check **Time zone** before you switch one on. The **Open now / Next start** column can briefly read "Next 0 s ago" for a window whose next start is still in the future.

### Make sure a critical alert is not forgotten

1. **Managed devices > Automation > Escalation policies**, then **New policy**.
2. Choose which devices it covers and the lowest severity (the demo uses **Critical only**).
3. Add steps: after how many minutes, whom to tell (a technician or user). The demo notifies Priya Nair at once and Alex Morgan after 30 minutes.
4. Set the repeat: every N minutes, at most M times.

![The Escalation policies page with a policy, the fallback contact and storm control](images/endpoints/50-08-escalation-policies.png)

*Figure 8 — Escalation policies.*

1. **New policy** starts a policy.
2. **Fallback contact**: whoever is told when a step reaches nobody, and who is copied on every critical alert. Set it in **Administration > Settings > Endpoint agent > Security and policy > Alerting > Escalation contact**. A step that reaches nobody is silently dropped, so set it.

**Storm control** limits runaway alerts: by default 500 new alerts in 10 minutes in total, or 100 for one department. Beyond that, new alerts are held back (not lost) and one summary alert says so.

## Reference

### Alert severities and states

| Severity | Meaning |
|---|---|
| **Critical** | Something is down or about to be (a failed disk check, a failed VM backup) |
| **Error** | A failure that needs action |
| **Warning** | Worth attention (for example a restart is waiting) |
| **Info** | Informational |

| State | Meaning |
|---|---|
| **New** | Open, nobody has taken it |
| **Acknowledged** | Someone is on it; escalation stops |
| **Resolved** | Closed by a person or by the check recovering |

### Where alerts come from

Endpoint-agent checks (disk, services, restart, thresholds), log rules, change monitoring, hypervisor events (**hv.\*** checks), RMM integrations, Comet backup failures and Sophos Central firewall events.

## Tips and good practice

- Group by **device** when one machine is noisy; group by **check** when one problem hits many machines.
- Put a maintenance window around patching so the restart does not create a wave of "offline" alerts.
- Set the **Fallback contact** before relying on escalation.
- Keep automatic ticket creation to **Critical** and **Error** at first.

## Related guides

- [Installing the agent and the Agent Fleet](51-endpoint-agent-installing-and-fleet.md)
- [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md)
- [Third-party RMM, Intune, MDM, UniFi and backups](55-intune-mdm-unifi-backups-and-third-party-rmm.md)
- [Assets and Asset Trash](32-assets.md)
- [Administration: Endpoint agent](56-administration-endpoint-agent.md)
