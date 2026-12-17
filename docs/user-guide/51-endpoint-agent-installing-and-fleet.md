# Endpoint agent: installing and the Agent Fleet

The **endpoint agent** is a small program that runs on a Windows or Linux machine, reports its health to RivetIT and carries out the controlled jobs you send it. This guide covers the whole life of a device: building an installer in **Add device**, the new machine appearing (and, if RivetIT is not sure which asset it is, waiting for your approval on **Device approvals**), grouping devices on **Device groups**, watching the whole fleet in **Agent Fleet**, and everything on a single device's page. It replaces the old "Endpoints" page of the earlier guide, which did not describe the built-in agent at all.

| | |
|---|---|
| **Where to find it** | **Managed devices > Devices > Add device**, **Device groups** and **Device approvals**, **Managed devices > Overview > Agent Fleet**, and each device's own page (open it from the fleet list, an alert or the asset). |
| **Who can use it** | **RMM devices** (Read) to see the fleet, device pages, **Device groups** and **Device approvals**. **Add device**, creating or changing groups, approving devices and tokens are for administrators (and roles allowed to create enrollment tokens). On a device: **RMM devices** (Modify) to give it a custom name, **RMM scripts** (Modify) to run a saved script or reboot, **RMM scripts** (Full) for free-form scripts, **RMM remote connect** to open a remote session. Department limits apply: you only see devices of departments you may access. |
| **Turn it on** | An administrator switches the module on and publishes an agent program under **Administration > Settings > Endpoint agent** ([administration guide](56-administration-endpoint-agent.md)). |

> **Example data, not a live connection.** The demo has no real agent. The 15 devices you see were created by a seed script that plays the agent's part through the same server code, and the downloadable "agent" files are inert stand-ins. Installing on a real PC is described from the product's behaviour and is **UNVERIFIED LIVE** in this sandbox.

## What it's for

- Put an agent on a PC, laptop or server in a few minutes, with nothing to type on the machine: the installer already knows the server address, the department and a one-time enrollment token.
- Match each new machine to the right **asset** automatically (by serial number and network address) and park anything uncertain for a human decision.
- See which machines are online, offline, quiet for a long time or never seen, and which agents are out of date.
- Look at one machine: live CPU, memory and disk, installed software, alerts, patches, logs and history, and act on it.

## A quick tour

### Add device

![The Add device / Build installer page with department, update ring, device type and platform](images/endpoints/51-01-add-device.png)

*Figure 1 — Add device / Build installer.*

1. **Department** (required). Everything built on this page belongs to that department.
2. **Update ring**: **Stable** or **Pilot**. A pilot device receives new agent versions first.
3. **Device type**: **Detect automatically**, **Laptop**, **Desktop**, **Server**, **Virtual machine** or **Hypervisor**. Detection is usually right.
4. **Platform**: **Windows x64**, **Windows ARM64**, **Linux x64** or **Linux ARM64**.

A **Location** list (optional) appears next to **Department** when the department has locations; new devices are filed under it.

Further down the page:

- **Also install the MeshCentral agent (after the device is approved)**, for remote access (see [Remote access](54-remote-access-meshcentral-and-rivetpanel.md)).
- **Managed by another RMM**: tick it when the computers are already looked after by another RMM or patch tool. RivetIT then monitors them and collects inventory, but runs no scheduled scripts, installs no patches and deploys no software on them (automation is off from the start). It is off by default, it also applies to the token form in the administration area, and you can change it later for one computer (the **Automation** card on the device page) or for many (the bulk action on **RMM Assets**). Ticking the Mesh box still installs the Mesh agent.
- **Install with the agent**: tick catalog apps to install right after the agent (needs software deployment; see [Patching, software, logs and hypervisors](53-patching-software-logs-and-hypervisors.md)). When there is nothing to tick, a grey card says so: software deployment is switched off, or no catalog app is scoped to this department and operating system (with a link to the software catalog).
- **Advanced: how long the token works, how many machines**: token life in hours and the number of machines it may enroll (a department roll-out can use one token for many PCs).
- **Windows**: **Installer (.exe)** (the proven path: double-click, accept the administrator prompt), **MSI (.msi)** (for Intune, Group Policy or another tool; unsigned and not yet verified on Windows, so try it on one PC first) and **Show silent-install commands** (ready-to-paste commands for an RMM, Intune platform script or Group Policy startup script; run them as SYSTEM or an administrator).
- **What this server can build right now** lists the published agent versions per platform, or "not published".

Every download or command creates its **own enrollment token**. The token is audited and shown once.

![Add device with the Production department chosen and the Advanced section open](images/endpoints/51-02-add-device-advanced.png)

*Figure 2 — A department chosen and the Advanced section open.*

![The Linux section of Add device with the one-line install command button and the hosted Linux files](images/endpoints/51-03-add-device-linux.png)

*Figure 3 — Linux: **Create install command** prints a single command to run as root. It downloads `install-linux.sh` and the agent from this server and checks both against SHA-256 values printed in the command, so nothing is uploaded or unpacked by hand. The machine only needs to reach this server.*

The **Quick download** button at the top right opens a shortcut dialog for fetching an installer quickly.

### Agent Fleet

![The Agent fleet page with counters, fleet health, approval queue and recent job failures](images/endpoints/51-04-agent-fleet.png)

*Figure 4 — Agent Fleet.*

1. Status counters: **Online** (checked in recently), **Offline** (quiet up to 7 days), **Stale** (quiet over 7 days), **Never seen** (enrolled, no check-in), **Need approval** and **Open alerts**.
2. **Need approval** counts devices waiting for a decision.
3. **Fleet health**: a ring chart of the same states.
4. **Devices needing approval**: a read-only list with the reason each device did not match an asset. Administrators decide on [Device approvals](#device-approvals); the card's link opens the administration page with the same queue.

Below are **Offline and stale** (with how long ago each was seen), **Recent job failures**, **Agent versions and rings** (how many devices are on the pilot and stable rings, which versions they run, and whether any agent is outdated), **Outdated software** (search a product name and the oldest acceptable version to find the devices that fall short), and a **Performance and capacity** card for administrators.

![The full Agent Fleet page including the device list](images/endpoints/51-05-agent-fleet-devices.png)

*Figure 5 — The device list at the bottom: filter by hostname or serial, status, ring or installed software.*

### Device groups

![The Device groups page with the Pilot users group](images/endpoints/51-14-device-groups.png)

*Figure 6 — Device groups.*

A **group** collects devices so a policy, a script run or a report can aim at them together. **Managed devices > Devices > Device groups** lists them with **Group**, **Description**, **Devices**, **Follows tags** and the actions **Open** (**View** for people who cannot change groups) and a bin button.

1. **New group name** and **Description (optional)** with **Create group** (administrators).
2. **Open** a group to rename it (**Save**), see its **Members** and search for more devices to add.

![One group with its members and the search for devices to add](images/endpoints/51-15-device-group-members.png)

*Figure 7 — A group: its members, with how each one joined.*

The **Member** column says **Added by hand** (you can **Remove** it) or **By tag** (the group also includes every device carrying one of its tags; to take such a device out, change the tag, not the group). To add devices, type part of a name or serial under **Find devices by name or serial**, tick the matches and press **Add selected** (up to 200 at a time). Only linked devices of departments you may see are offered. You can also tick devices on the **RMM Assets** page and use its bulk action **Add to group** (see [RMM Assets](55-intune-mdm-unifi-backups-and-third-party-rmm.md)).

Deleting a group leaves its devices alone; policies and scripts aimed at it lose that target. Administrators create, rename, fill and delete groups; everyone else sees them read-only. Groups are also the clusters of the [Linux fleet](53-patching-software-logs-and-hypervisors.md#linux-fleet) page. The tags a group follows are set by RivetCore and cannot be edited here.

### Device approvals

![The Device approvals page with one device waiting](images/endpoints/51-16-device-approvals.png)

*Figure 8 — Device approvals.*

A new computer whose serial number or MAC address matches no asset, matches several, or matches only a hostname, waits here; it is never linked or merged on its own. The list shows the **Device** (make, model and operating system), its **Department**, **First seen** and **Why it waits** (with how many assets might match). Administrators decide in the **Decision** column: pick an asset and press **Link to asset**, press **New asset** (RivetIT creates one) or **Reject** (the credential is revoked and the machine has to enrol again). Everyone else sees the list but no buttons. There is no count badge in the menu.

To decide many at once, tick rows (or **Select all**) and press **Approve selected**: a device with exactly one matching asset that is in a department you may use and not owned by another device is linked to it, a device with none gets a new asset, and a device with several matches is left for you to choose on its own row. At most 100 per press.

### The device page

![A device page: status strip, tags, actions and the tabs](images/endpoints/51-07-device-page.png)

*Figure 9 — A device page. This is the RMM panel on the device's asset page.*

1. The status line: the device name (with a pencil to set a custom name and the real hostname in small type when you have), online or offline, operating system, last seen, agent version and ring, then **CPU**, **RAM**, **Disk C:** (bars, or "no data"), uptime and a **Reboot pending** badge. Under it come the device tags and the **Groups** the device belongs to. A **Clock** badge appears when the device's own clock is noticeably wrong (the Agent Fleet page shows badges such as "Clock 4 min behind"). Under the status line sits the **Agent update** line, described below.
2. **Run script** runs a library script on this one device.
3. **Reboot** queues a restart as a signed job (the device must be reachable; a destructive job is offered only once). While script execution is suspended for the device, a red banner on the **Jobs** card says so and links to **Execution control**.
4. **Map Mesh node** links the device to a MeshCentral node for remote access (see the remote access guide).
5. The tabs: **Overview**, **Inventory**, **Software**, **Jobs**, **Policy and fields**, **Alerting**, **Remote**, **Logs**, **Patches**, **Changes** and **Apps with agent**.

![The device Overview tab with live health and performance charts](images/endpoints/51-08-device-live-health.png)

*Figure 10 — Overview: **Live health** (CPU, Memory, Disk, Network, Uptime, **Agent contact** with "expected every 5 min; offline after 15 min") and **Performance** with ranges from 1 hour to 90 days. A reading the agent could not take shows as "no data", never as zero.*

On the per-core CPU chart, hovering a point lists the **eight busiest cores**, busiest first, with a "+ N more (see the legend)" line when the machine has more cores, so the tooltip always fits inside the chart.

#### The Agent update line and Push now

![A device page with the Agent update line and the Push 1.4.0 now button](images/endpoints/51-19-device-agent-update.png)

*Figure 11 — The **Agent update** line (1) says whether the device is offered the newest agent and, if not, why. **Push 1.4.0 now** (2) forces it.*

The line appears a moment after the page opens. It answers "what will this device be offered at its next check-in?": for example "Version 1.4.0 is not newer than the running agent (1.4.0)", "Version 1.4.0 is not built for linux amd64", or an offered version. When the newest version is held back for one of four reasons (the device is on a different **ring**, it is below the minimum version the update allows, that version is **marked failed** for it, or it falls **outside the rollout percentage**), a **Push X now** button (X is the version) appears next to the explanation. Pressing it offers that version to this device on its next check-in whatever its ring and the rollout percent say; the line then shows the answer and refreshes itself. Use it to move one machine ahead of a staged roll-out, or to retry after you fixed the cause of a failed update. [Agent updates: how they work](57-agent-updates-how-they-work.md) explains rings and rollout.

The line and the button need RivetCore 1.0.0-rc.83 or newer; on an older core the line stays hidden. Your permissions and the device's department are checked as for any other action on the device.

Below the live health, the **Overview** tab carries a row of cards: **Alerts**, **Remote access**, **Automation** (administrators: the switch **Another tool already manages this device** turns off this one device's scheduled scripts and scheduled patch installs, while monitoring, inventory and a deliberate manual run carry on) and **Department** (for people who may manage devices: **Move to Department**, see below).

| Tab | What it shows |
|---|---|
| **Inventory** | Make and model, serial, CPU, memory, operating system, logged-in user, pending reboot, disks and network adapters. |
| **Software** | The installed-software list (search, **Include removed**, **Ask for a full list**), change history, and deployment assignments with **Detect now**. |
| **Jobs** | Run a library script (the list starts on **Choose a script...** and the button stays off until you pick one; parameters appear when it has any; **Run as** chooses the [execution context](52-rmm-policies-scripts-schedules-and-checks.md#execution-contexts)), and the last 15 jobs with state, context and output (secrets redacted, size-capped). A job the agent declined shows **Refused**, one that ran in another context than requested shows **Context mismatch**. |
| **Policy and fields** | The policies that reach this device and the **Settings in force**, each with the policy and scope it came from. |
| **Alerting** | Maintenance state, **Depends on** (a parent device whose outage should silence this one), the alerting state of every check, and per-device **Thresholds**. The **Checks** card of the asset's RMM panel loads each check's 24-hour trend only when you scroll to it; until then the Trend column shows "Loading history...". |
| **Remote** | MeshCentral actions and the service, process and file tools (see [Remote access](54-remote-access-meshcentral-and-rivetpanel.md)). |
| **Logs** | Collected event-log and system-log entries (see [logs](53-patching-software-logs-and-hypervisors.md#logs)). |
| **Patches** | Patch status, policy and the updates this device is missing, with approve, decline, dry run and **Install now** (see [patching](53-patching-software-logs-and-hypervisors.md#patching)). |
| **Changes** | Registry, config-file, group and scheduled-task changes the agent noticed in the last 7 days, when change monitoring is on. |
| **Apps with agent** | Catalog apps planned to install with the agent. |

![The Software tab with the installed software list](images/endpoints/51-09-device-software.png)

*Figure 12 — Software.*

![The Jobs tab with the script picker and job history](images/endpoints/51-10-device-jobs.png)

*Figure 13 — Jobs.*

![The Jobs tab of a device that offers the Restricted and Current User contexts, with the explanation open](images/endpoints/51-17-device-run-as.png)

*Figure 14 — **Run as** appears on the Jobs tab only for a device whose agent announced more than System (here a demo device that does).*

![The Jobs tab of a device while script execution is suspended](images/endpoints/51-18-device-suspended.png)

*Figure 15 — The red banner shown while script execution is suspended for the device.*

![The Policy and fields tab with the effective policy](images/endpoints/51-11-device-policy-fields.png)

*Figure 16 — Policy and fields.*

![The Alerting tab with the state of every check](images/endpoints/51-12-device-alerting.png)

*Figure 17 — Alerting.*

## Common tasks

### Add a device

1. Open **Managed devices > Devices > Add device**.
2. Choose the **Department**, the **Update ring** and (if you want to force it) the **Device type**.
3. Choose the **Platform**. For Windows press **Download .exe installer** (or **Download .msi installer**, or **Show silent-install commands**). For Linux press **Create install command** and copy the command.
4. Run it on the machine: double-click the `.exe` and accept the administrator prompt, or paste the command as root on Linux.
5. The machine enrolls itself within moments. Open **Agent Fleet**: it shows as **Online** (or **Waiting for approval**, next task).

> **Note.** Software deployment, the MSI and the Linux command only appear when the matching parts are published or switched on. If a section says "not published", ask an administrator to publish it under **Administration > Endpoint agent > Agent updates**.

### Approve or reject a new device

A device enrolls with a token for one department. If its serial number or MAC address uniquely matches an asset of that department, it is linked automatically ("linked"). If nothing matches, or the match is ambiguous, it waits ("pending approval"); a hostname alone never links a device.

1. Open **Managed devices > Devices > Device approvals** (see [the page above](#device-approvals)). The same queue is shown read-only on **Agent Fleet** and, with the old buttons, under **Administration > Endpoint agent > Overview > Waiting for approval**.
2. Read the reason (for example "No asset has this serial number or MAC address").
3. On **Device approvals** choose **Link to asset** (pick the asset first), **New asset** (RivetIT proposes the asset type, for example Laptop) or **Reject**; or tick several and press **Approve selected**. In the administration card the buttons are **Link to the chosen asset**, **Create a new asset** and **Reject**.

![The Waiting for approval card with link, create and reject options](images/endpoints/51-06-approval-queue.png)

*Figure 18 — The same queue as a card in the administration area.*

An administrator can change the default so that unmatched devices create a new asset automatically (**A device that matches no asset** in the settings).

### Give a device a friendly name

A technician with **RMM devices** (Modify) can set a **custom name** for a device: press the pencil beside its name on the device page, on **RMM Assets** or on the asset's RMM panel, type up to 100 characters and save. It is only a display name: it never renames the computer, no sync overwrites it, and clearing it brings the hostname back. Lists and panels then show the custom name in bold with the hostname in small type, and search and sort use the name. The dashboard, the script picker and the ticket's asset card show it too. Each change is audited as **Device Custom Name**.

### Move a device to another department

On the device page (and on the asset page) the **Department** card has **Move to Department**, for people who may manage devices in both the old and the new department. The agent and its credential stay the same, so the computer keeps reporting without being reinstalled; its open alerts, queued jobs, and patch, software and history records move with it, and technicians of the old department stop seeing it. The bulk **Transfer to Department** of the assets list uses the same move for assets that have a device (the asset keeps its ID); see [Assets](32-assets.md).

### Fix a device that is acting up

On **Administration > Endpoint agent > Overview > Devices** each device has three actions (a fourth, **Clear failed updates**, appears only after a failed agent update, see below). The status legend above the list (Online, Offline, Stale, Never) uses compact badges that line up with their text.

| Action | Use it when |
|---|---|
| **Rotate** | You want to issue a new device credential. |
| **Revoke** | A device is lost, stolen or untrusted. It stops being accepted at once. |
| **Retire** | The machine is gone. It is marked **Retired** and no longer counted as a live device. |

#### A device whose agent update failed

![The Devices card with an Update to 1.4.0 failed note and the Clear failed updates button](images/endpoints/51-20-fleet-failed-update.png)

*Figure 19 — A failed update shows under the agent version (1) with the reason the agent reported, and **Clear failed updates** (2) appears among the row's actions.*

When a device could not install a new agent version, the **Agent** column of the **Devices** list shows **Update to X failed** in red, followed by the reason when the agent gave one (for example "checksum mismatch after download"). The device is not offered that version again until the failure is cleared. Press **Clear failed updates** and confirm: the device is offered the version again at its next check-in if its ring and the roll-out allow it. For a single machine you can instead use **Push X now** on its [device page](#the-agent-update-line-and-push-now), which offers the version straight away. The button is not shown for revoked or retired devices.

The asset page's **Manage** menu has the same two cuts as **Retire device** and **Revoke device** (with a reason). Archiving an asset no longer retires its agent at once: the agent keeps working, and a daily job retires it 30 days after the archive if the asset is still archived (unarchiving cancels that). Deleting an asset moves it to **Asset Trash**, and the agent is revoked when the asset is removed for good. See [Assets](32-assets.md).

### See and manage enrollment tokens

**Administration > Endpoint agent > Security and policy > Enrollment tokens** lists every token with its label, department, ring, device type, uses (for example `2 / 25`), expiry and state (**Active**, **Used up**, **Expired**, **Revoked**) and lets you **Revoke** or create one.

![The Enrollment tokens card](images/endpoints/51-13-enrollment-tokens.png)

*Figure 20 — Enrollment tokens.*

## Reference

### Device status

| Status | Meaning |
|---|---|
| **Online** | Checked in within the **Offline after** time (15 minutes by default) |
| **Offline** | Quiet longer than that, up to the **Stale after** time (7 days) |
| **Stale** | Quiet 7 days or more |
| **Never seen** | Enrolled but has not checked in yet |
| **Waiting for approval** / **Approval** badge | Needs a human decision |

### Link states

`linked` (matched to an asset), `pending_approval` (waiting), `rejected`, and revoked or retired devices.

### What an agent can do

The agent reports inventory, metrics and check results; it runs signed jobs (PowerShell on Windows; shell or Python on Linux; reboot; collect), applies signed policies, patches and software deployments, and updates itself from this server. It never removes or reconfigures another vendor's agent (RMM, antivirus, backup, remote access).

## Tips and good practice

- Always choose the right **Department** before you build an installer: it decides where the device and its alerts belong.
- Use a **Pilot** ring token for the first few machines when you roll out a new agent version.
- Prefer one token per department roll-out and revoke it afterwards.
- Check the **Clock** badge: a wrong clock can make a device look offline or its reports be refused.
- Retire a machine you decommission so it does not turn into a stale alert.
- Group devices (pilot users, shop floor, servers) once and aim policies, scripts and patch rules at the group instead of repeating tags.

## Related guides

- [Managed devices: overview and alerts](50-managed-devices-overview-and-alerts.md)
- [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md)
- [Patching, software, logs and hypervisors](53-patching-software-logs-and-hypervisors.md)
- [Remote access: MeshCentral and RivetPanel](54-remote-access-meshcentral-and-rivetpanel.md)
- [Assets and Asset Trash](32-assets.md)
- [Administration: Endpoint agent](56-administration-endpoint-agent.md)
- [Agent updates: how they work and how to roll one out](57-agent-updates-how-they-work.md)
