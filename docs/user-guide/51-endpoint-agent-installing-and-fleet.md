# Endpoint agent: installing and the Agent Fleet

The **endpoint agent** is a small program that runs on a Windows or Linux machine, reports its health to RivetIT and carries out the controlled jobs you send it. This guide covers the whole life of a device: building an installer in **Add device**, the new machine appearing (and, if RivetIT is not sure which asset it is, waiting for your approval), watching the whole fleet in **Agent Fleet**, and everything on a single device's page. It replaces the old "Endpoints" page of the earlier guide, which did not describe the built-in agent at all.

| | |
|---|---|
| **Where to find it** | **Managed devices > Devices > Add device**, **Managed devices > Overview > Agent Fleet**, and each device's own page (open it from the fleet list, an alert or the asset). |
| **Who can use it** | **RMM devices** (Read) to see the fleet and device pages. **Add device**, approving devices and tokens are for administrators (and roles allowed to create enrollment tokens). On a device: **RMM scripts** (Modify) to run a saved script or reboot, **RMM scripts** (Full) for free-form scripts, **RMM remote connect** to open a remote session. Department limits apply: you only see devices of departments you may access. |
| **Turn it on** | An administrator switches the module on and publishes an agent program under **Administration > Settings > Endpoint agent** ([administration guide](56-administration-endpoint-agent.md)). |

> **Example data, not a live connection.** The demo has no real agent. The 14 devices you see were created by a seed script that plays the agent's part through the same server code, and the downloadable "agent" files are inert stand-ins. Installing on a real PC is described from the product's behaviour and is **UNVERIFIED LIVE** in this sandbox.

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

Further down the page:

- **Also install the MeshCentral agent (after the device is approved)**, for remote access (see [Remote access](54-remote-access-meshcentral-and-rivetpanel.md)).
- **Install with the agent**: tick catalog apps to install right after the agent (needs software deployment; see [Patching, software, logs and hypervisors](53-patching-software-logs-and-hypervisors.md)).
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
4. **Devices needing approval**: the queue, with the reason each device did not match an asset.

Below are **Offline and stale** (with how long ago each was seen), **Recent job failures**, **Agent versions and rings** (how many devices are on the pilot and stable rings, which versions they run, and whether any agent is outdated), **Outdated software** (search a product name and the oldest acceptable version to find the devices that fall short), and a **Performance and capacity** card for administrators.

![The full Agent Fleet page including the device list](images/endpoints/51-05-agent-fleet-devices.png)

*Figure 5 — The device list at the bottom: filter by hostname or serial, status, ring or installed software.*

### The device page

![A device page: status strip, tags, actions and the tabs](images/endpoints/51-07-device-page.png)

*Figure 6 — A device page. This is the RMM panel on the device's asset page.*

1. The status line: online or offline, operating system, last seen, agent version and ring, then **CPU**, **RAM**, **Disk C:**, uptime and a **Reboot pending** badge. A **Clock** badge appears when the device's own clock is noticeably wrong (the Agent Fleet page shows badges such as "Clock 4 min behind").
2. **Run script** runs a library script on this one device.
3. **Reboot** queues a restart as a signed job (the device must be reachable; a destructive job is offered only once).
4. **Map Mesh node** links the device to a MeshCentral node for remote access (see the remote access guide).
5. The tabs: **Overview**, **Inventory**, **Software**, **Jobs**, **Policy and fields**, **Alerting**, **Remote**, **Logs**, **Patches**, **Changes** and **Apps with agent**.

![The device Overview tab with live health and performance charts](images/endpoints/51-08-device-live-health.png)

*Figure 7 — Overview: **Live health** (CPU, Memory, Disk, Network, Uptime, **Agent contact** with "expected every 5 min; offline after 15 min") and **Performance** with ranges from 1 hour to 90 days. A reading the agent could not take shows as "no data", never as zero.*

| Tab | What it shows |
|---|---|
| **Inventory** | Make and model, serial, CPU, memory, operating system, logged-in user, pending reboot, disks and network adapters. |
| **Software** | The installed-software list (search, **Include removed**, **Ask for a full list**), change history, and deployment assignments with **Detect now**. |
| **Jobs** | Run a library script (parameters appear when it has any), and the last 15 jobs with output (secrets redacted, size-capped). |
| **Policy and fields** | The policies that reach this device and the **Settings in force**, each with the policy and scope it came from. |
| **Alerting** | Maintenance state, **Depends on** (a parent device whose outage should silence this one), the alerting state of every check, and per-device **Thresholds**. |
| **Remote** | MeshCentral actions and the service, process and file tools (see [Remote access](54-remote-access-meshcentral-and-rivetpanel.md)). |
| **Logs** | Collected event-log and system-log entries (see [logs](53-patching-software-logs-and-hypervisors.md#logs)). |
| **Patches** | Patch status, policy and the updates this device is missing, with approve, decline, dry run and **Install now** (see [patching](53-patching-software-logs-and-hypervisors.md#patching)). |
| **Changes** | Registry, config-file, group and scheduled-task changes the agent noticed in the last 7 days, when change monitoring is on. |
| **Apps with agent** | Catalog apps planned to install with the agent. |

![The Software tab with the installed software list](images/endpoints/51-09-device-software.png)

*Figure 8 — Software.*

![The Jobs tab with the script picker and job history](images/endpoints/51-10-device-jobs.png)

*Figure 9 — Jobs.*

![The Policy and fields tab with the effective policy](images/endpoints/51-11-device-policy-fields.png)

*Figure 10 — Policy and fields.*

![The Alerting tab with the state of every check](images/endpoints/51-12-device-alerting.png)

*Figure 11 — Alerting.*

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

1. Open **Agent Fleet** and look at **Devices needing approval**, or open **Administration > Endpoint agent > Overview > Waiting for approval**.
2. Read the reason (for example "No asset has this serial number or MAC address").
3. Choose **Link to asset** (pick the asset, then **Link to the chosen asset**), **Create a new asset** (RivetIT proposes the asset type, for example Laptop), or **Reject**.

![The Waiting for approval card with link, create and reject options](images/endpoints/51-06-approval-queue.png)

*Figure 12 — Waiting for approval (administrators).*

An administrator can change the default so that unmatched devices create a new asset automatically (**A device that matches no asset** in the settings).

### Fix a device that is acting up

On **Administration > Endpoint agent > Overview > Devices** each device has three actions:

| Action | Use it when |
|---|---|
| **Rotate** | You want to issue a new device credential. |
| **Revoke** | A device is lost, stolen or untrusted. It stops being accepted at once. |
| **Retire** | The machine is gone. It is marked **Retired** and no longer counted as a live device. |

### See and manage enrollment tokens

**Administration > Endpoint agent > Security and policy > Enrollment tokens** lists every token with its label, department, ring, device type, uses (for example `2 / 25`), expiry and state (**Active**, **Used up**, **Expired**, **Revoked**) and lets you **Revoke** or create one.

![The Enrollment tokens card](images/endpoints/51-13-enrollment-tokens.png)

*Figure 13 — Enrollment tokens.*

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

## Related guides

- [Managed devices: overview and alerts](50-managed-devices-overview-and-alerts.md)
- [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md)
- [Patching, software, logs and hypervisors](53-patching-software-logs-and-hypervisors.md)
- [Remote access: MeshCentral and RivetPanel](54-remote-access-meshcentral-and-rivetpanel.md)
- [Administration: Endpoint agent](56-administration-endpoint-agent.md)
