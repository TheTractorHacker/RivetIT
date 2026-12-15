# Patching, software, logs and hypervisors

These parts of **Managed devices** answer the questions an administrator is asked most: *Are our machines up to date? Is the right software installed? What happened on that machine? Are the virtual machines on our hosts healthy?* Each is an optional part of the endpoint agent, switched on separately, and each is careful by default: patching and software deployment only **detect and report** until you deliberately allow real installs.

| | |
|---|---|
| **Where to find it** | **Managed devices > Patching & software** (**Patch compliance**, **Patch approvals**, **Linux fleet**, **Patch policies**, catalog, assignments, report), **Settings & logs** (**Logs**, **Log rules**) and **Devices > Hypervisors**. Each device page also has **Patches**, **Software**, **Logs** and **Changes** tabs. |
| **Who can use it** | **RMM devices** (Read) to view all of it. **RMM devices** (Modify) with **RMM scripts** (Modify) to scan, approve and dry-run patches and to edit the software catalog; **RMM scripts** (Full) for real installs and software assignments. Rings, patch policies, the catalog's allowed hosts and log rules are fleet-wide, so they need access to every department. Administrators can do all of it. A device in a department you cannot access is invisible to you. |
| **Turn it on** | Administration > Endpoint agent: **Patching** tab (**Patch management**), **Software deployment** tab, **Inventory and logs** tab (**Collect logs from devices**, **Collect installed software**) and **Hypervisors** tab ([administration guide](56-administration-endpoint-agent.md)). |

> **Example data, not a live connection.** Every update, package, log line and virtual machine in the screenshots was created by a seed script that plays the agent's part. Real scans, installs and hypervisor reports depend on real agents and are **UNVERIFIED LIVE** here. The starter software templates are marked unverified by the product itself.

## What it's for

- **Patching:** each device reports which updates it is missing (about once a day, a short read-only check, nothing downloaded). A person, or a rule you write, approves them; an install happens only for approved updates, where a policy allows it and inside an install window.
- **Linux fleet:** see your Linux servers by group (cluster) with their update, restart and check state in one read-only table.
- **Software:** keep a catalog of packages (each version pinned by hash or package name), assign them to departments, groups or devices, and see where the fleet differs from what you expect.
- **Logs:** search event-log and system-log entries from devices without logging on to them, and raise an alert on a phrase such as "disk failure".
- **Hypervisors:** see the Proxmox VE and Hyper-V hosts an agent reports on: their VMs, storage, snapshots and backups, read-only.

## Patching

### A quick tour

![Patch compliance with filters and counters](images/endpoints/53-01-patch-compliance.png)

*Figure 1 — Patch compliance.*

1. **Department**, **System** (Windows or Linux) and **Group by** (**Department**, **Site**, **Group**) filters.
2. **Overdue after (days)**: a critical or security update missing longer than this makes a device **not compliant** (14 by default).
3. Counters: percentage **Compliant**, **Not compliant**, **Missing critical updates**, **Never scanned**, **Scan out of date**.
4. A declined update is a decision and does not count against a device.

![Patch approvals](images/endpoints/53-02-patch-approvals.png)

*Figure 2 — Patch approvals: one row per update across all devices you can see. **Show updates that are** Waiting for a decision, Approved, Declined or Failed. Approving or declining acts on every device that lists the update (inside the department filter). Nothing is installed by approving.*

![Patch policies and rings](images/endpoints/53-03-patch-policies.png)

*Figure 3 — Patch policies and **Rings**.*

1. **New policy**: how updates are approved, when they may install and whether a device restarts. A policy decides **Ring**, automatic approval by severity and delay, **installs approved updates** or not, the install **window** (days, start time, minutes, UTC), restart behaviour (**never restarts**, **reports a needed restart**, or restarts) and a time limit per install.
2. **Rings** are only a delay: a ring's days are added to every automatic approval of devices whose policy names it (for example pilot 0 days, broad 7, last 14).

The Starter policies are **Pack patch: Critical only**, **Pilot (about 10% of devices, next day)**, **Standard (Tuesday + 7 days)** and **Servers (monthly, manual approval; a second person must agree)**.

### Linux fleet

![The Linux fleet page with counters and a group of servers](images/endpoints/53-11-linux-fleet.png)

*Figure 4 — Linux fleet.*

**Managed devices > Patching & software > Linux fleet** is a read-only health view of Linux servers, one card per **device group** (the groups are the clusters; see [Device groups](51-endpoint-agent-installing-and-fleet.md#device-groups)). Servers that are in no group are shown in an **Ungrouped** card. It needs the **Patching** switch (the same one as patch compliance) and **RMM devices** (Read); it changes nothing on a server.

1. The **Group** list narrows the page to one group; **Needs attention only** hides healthy servers. Press **Apply**.
2. The counters: **Servers**, **Healthy**, **Need attention**, **Down** and **Security updates pending**.
3. A card per group, headed by how many servers are healthy ("1 of 2 healthy"); a group with no Linux server says so. A yellow line warns when several nodes need a restart or the group runs different operating system versions.
4. The table (the **PostgreSQL** column is marked): **Server** (with its operating system; a link to the asset), **Status** (**Healthy**, **Attention** or **Down**), **Updates** (security and other updates missing), **Restart** (**Pending** or **No**), **Last scan**, **Checks** (the failing checks, or **OK**), **PostgreSQL** and **Why** (the reasons in words).

A server is **Down** when it is offline. An online server needs **Attention** when it was never scanned, has critical or security updates missing past the overdue limit, waits for a restart, has a failing check, or its PostgreSQL check fails. The **PostgreSQL** column reads any check whose key contains `postgres` or `pg_` (it shows **OK**, **Failing: ...** or a dash when there is no such check); a read-only PostgreSQL check script is described in `docs/rmm/POSTGRES_CHECK.md`. The page reads at most 60 servers per view, servers that are not online first; the rest are marked "not loaded", so choose a group to see them. Only `apt` scanning is proven; dnf, yum and zypper servers are reported from the same data but are not verified. Windows and macOS devices never appear here.

### Common tasks

#### Scan a device and approve updates

1. Open the device, **Patches** tab. The top shows status, last scan, missing updates (with how many are critical and security), a **Restart** note and the patch policy in force.
2. Press **Scan now** to ask the device again.
3. Tick updates and **Approve ticked**, **Decline ticked** (a decline keeps any rule from approving it) or **Dry run ticked** (shows what would happen, changes nothing).
4. **Install now** installs the ticked approved updates immediately and needs **RMM scripts** (Full); a restart after patching needs the permission to reboot devices.

#### Turn on a patch policy

1. **Patch policies**: find **Pack patch: Standard**, press **Edit** to review it, make sure it is **On**, and assign it to a scope.
2. The scheduler then approves updates by its rules and queues a **dry run** (one per device per day). Real installs stay off until an administrator ticks **Let the scheduler install approved updates for real** on the **Patching** tab and confirms the risk.

> Plan a [maintenance window](50-managed-devices-overview-and-alerts.md#plan-a-maintenance-window) around install windows so restarts do not raise alerts.

## Software deployment

![The software catalog](images/endpoints/53-04-software-catalog.png)

*Figure 5 — Software catalog.*

1. **New package**: name, publisher, description, switched on, and **two-person** (a second person must agree to every deployment).
2. **Allowed installer hosts**: a Windows installer is downloaded only from a host listed here, over https, and run only if its SHA-256 equals the pin. Taking a host off stops deployments that use it. Linux packages (apt, dnf) need no host.
3. **Hosted installer files**: upload a `.exe` or `.msi` (up to 512 MB) when a vendor's address is account-specific. The server checks the header and size.

A **version** is immutable: its address, hash, size, silent arguments and detection rule can never be edited; add a new version instead. Windows versions are `msi` (needs the product code) or `exe` (needs a silent-install argument and a way to detect it); Linux versions name an apt or dnf package, optionally pinned.

![Software assignments](images/endpoints/53-05-software-assignments.png)

*Figure 6 — Assignments: which package should be on which devices (everything, department, site, group, tag or device), to install or uninstall.*

![The software report](images/endpoints/53-06-software-report.png)

*Figure 7 — Software report: what is deployed against what an assignment expects, grouped by package, department, ring or device, with **Export CSV**.*

Each device is asked what it has about once a day (a read-only check). Like patching, the scheduler only queues a daily **dry run** until an administrator turns on live installs. Starter templates in the catalog are **UNVERIFIED**: never run on a real PC; they carry no binary, address or hash.

### Add a package and assign it

1. **Software catalog > New package**; save it.
2. Add a version (for Windows an https address on an allowed host, the SHA-256, the exact size and, for an `.msi`, the product code; for Linux the package name).
3. **Software assignments**: choose the package, the scope and **install** or **uninstall**.
4. Watch **Software report** and the device's **Software** tab (**Detect now**).

## Logs

![Logs page](images/endpoints/53-07-logs.png)

*Figure 8 — Logs: entries collected from devices set up to send them.*

1. **Device** and **Department** filters (and **Time range**, **Level**, source, event id, message text). Searches are plain substring matches, not regular expressions; one device can be searched up to 90 days back.
2. The top counters show stored entries (cap 2,000,000), the oldest entry, retention (7 days by default) and the worst-case storage.

Which sources are collected is chosen by an administrator on the **Inventory and logs** tab: Windows event-log channels (for example System and Application, with severities, optional event ids and phrases), Linux journal units, and ready-made **Windows security event presets** (account changes, group changes, failed logons, log cleared, scheduled task changes) that note which Windows audit policy they depend on. Line text can contain personal data.

![Log rules](images/endpoints/53-08-log-rules.png)

*Figure 9 — Log rules.*

A **log rule** raises an alert when matching lines appear often enough: a minimum level, source and text filter, a threshold count in a window of minutes, a severity and how long it must stay quiet to resolve. There can be at most 50 rules. The demo has **Disk errors** (two "bad block" errors in an hour) and **Repeated SSH sign-in failures**.

## Hypervisors

![Hypervisors list](images/endpoints/53-09-hypervisors.png)

*Figure 10 — Hypervisors: a Proxmox VE host in a cluster and a standalone Hyper-V host.*

Counters show **Hosts**, **Virtual machines**, **Running**, **Hosts with problems** (stale report, error or unhealthy storage) and **Ignored** (hidden from alerts). Filter by **Platform** and **Status**. The table lists status, platform and version, cluster, VMs running, storage health and the last report.

![A hypervisor host with its VMs and storage](images/endpoints/53-10-hypervisor-host.png)

*Figure 11 — A host: the cluster nodes, storage with its health, and the virtual machines (type, state, CPU, memory, last backup, node).*

A host appears here after an agent on it announces `hypervisor` and sends a report. The feature only reads: nothing is ever started, stopped or changed on a host or VM. Alerts (each switchable on the **Hypervisors** tab) cover a VM that stopped, a failed or stale backup, a snapshot that is too old, storage that is nearly full, a degraded pool and lost cluster quorum. In the demo the failed backup of the VM `erp-db` raised a critical alert.

## Reference

### Patch update kinds and severities

Kinds: critical, security, important, optional, driver, other. Severities: critical, important, moderate, low, unspecified.

### Patch update status

Waiting for a decision, approved, declined, installed, failed.

### Defaults

| Setting | Default |
|---|---|
| Scan each device every | 86,400 s (a day) |
| Overdue after | 14 days |
| Installs at once, fleet / department | 25 / 5 |
| Install history | 365 days |
| Log retention | 7 days |
| Log entries per device / fleet | 20,000 / 2,000,000 |
| Live installs | off |

### Permissions

| Action | Needs |
|---|---|
| View | **RMM devices** Read |
| Scan, approve, decline, dry run, edit rules, edit catalog | **RMM scripts** Modify |
| Real install, assignments, deployments | **RMM scripts** Full |
| Second approver | Another person with approval rights |
| Log rules | An alert-management role (**RMM devices** Modify) |

## Tips and good practice

- Do a few dry runs and read their output before allowing live installs.
- Use rings: pilot machines first, the machines that matter most last.
- Keep **two-person** on packages that change many machines.
- Start log collection with one or two sources; logs are the heaviest optional part.
- Treat the hypervisor view as a window, not a console: manage VMs in your hypervisor.

## Related guides

- [Managed devices: overview and alerts](50-managed-devices-overview-and-alerts.md)
- [Installing the agent and the Agent Fleet](51-endpoint-agent-installing-and-fleet.md)
- [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md)
- [Administration: Endpoint agent](56-administration-endpoint-agent.md)
