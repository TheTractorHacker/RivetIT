# Administration: Endpoint agent

The **Endpoint agent** settings page is the control room for the built-in RivetIT agent and the whole **Managed devices** area. It holds the master switch, the service address agents connect to, every sub-switch (policies, patching, logs, hypervisors and so on), the agent programs you publish, enrollment tokens, the signing key and the capacity settings for large fleets. Day-to-day work (installing devices, approving them, running scripts) is in the other guides of this section; this page is for the administrator who sets the module up and keeps it healthy.

| | |
|---|---|
| **Where to find it** | **Administration > Settings > Endpoint agent** (`/admin/settings_endpoint_agent.php`). A shortcut to the MeshCentral wizard sits in the page header. |
| **Who can use it** | Administrators only. The page lives in the Administration area, which technicians cannot open, whatever their RMM role. |
| **Turn it on** | Press **Switch the RMM module on** on the **Overview** tab. Until then every Managed devices menu entry, device page and agent service stays off. |

> **Example data, not a live connection.** The screenshots come from a demo with sample devices. No real agent, MeshCentral server or GitHub release feed is attached, so the demo agent programs are inert stand-ins, and anything that needs the outside world is marked **UNVERIFIED LIVE** below.

## What it's for

- Switch the module on and off, and choose which parts you want (monitoring, metrics, jobs, remote access, updates, software inventory, policies, scripts, patching, software deployment, logs, change monitoring, hypervisors, alerting).
- Publish the agent programs that new installers are built from and decide which version each update ring is offered.
- Control who may enroll: the service address, enrollment tokens, whether unknown machines wait for approval, whether Linux may enroll.
- Set the timing and limits of check-ins, jobs, history and logs.
- Keep the module safe at scale: signing key, read cache, load shedding, partitioning, an external metric store and the optional PostgreSQL data store.

*New in 26.10:* the page is now a set of tabs (it used to be one very long page), the check schedule is described in plain language instead of raw JSON, and the sub-switches, remote tools, file transfer, log collection, scale and data-store cards were added.

## A quick tour

![The Overview tab of Administration > Endpoint agent: the RMM module card, Service and defaults, waiting-for-approval queue and device list](images/endpoints/56-01-tab-overview.png)

*Figure 1 — The Overview tab. An orange dot on a tab title means that tab needs attention (for example a missing agent program).*

The page header shows an **On/Off** badge and a legend of four compact status badges with a counter each: **Online**, **Offline**, **Stale** (no contact for 7 days or more) and **Never** (enrolled but no check-in yet). Below it are nine tabs:

| Tab | What lives there |
|---|---|
| **Overview** | The **RMM module** master switch with a feature preset, **Service and defaults**, **Operating systems** (allow Linux), **Waiting for approval**, and the **Devices** table with **Rotate**, **Revoke**, **Retire** and, for a device whose last agent update failed, **Clear failed updates**. |
| **Agent updates** | Agent releases from GitHub, building a new version, **Agent binaries**, hosted Linux files, the MSI template and the per-department installer builder. |
| **Checks** | The plain-language check schedule delivered to every agent. |
| **Remote and Mesh** | Remote tools, the optional **Rivet Console**, file transfer and the MeshCentral connection (see [Remote access](54-remote-access-meshcentral-and-rivetpanel.md)). |
| **Inventory and logs** | Software inventory, change monitoring, log collection and the Windows security presets, plus the scale, metric-storage and data-store cards. |
| **Patching** | Patch management switch and limits (see [Patching, software, logs and hypervisors](53-patching-software-logs-and-hypervisors.md)). |
| **Software deployment** | Software deployment switch and limits. |
| **Hypervisors** | Hypervisor visibility switch, thresholds and alert choices. |
| **Security and policy** | CA certificate, coexistence policy, the **Policies, scripts and alerting** switches, the **Signing key** and **Enrollment tokens**. |

## Common tasks

### Switch the module on for the first time

1. Open **Administration > Settings > Endpoint agent**, **Overview** tab.
2. In **RMM module**, pick a **Features when switching on** preset (the default keeps the legacy set: monitoring, metrics, jobs and updates, with remote access following MeshCentral; the presets are **Light** and **Standard**) and press **Switch the RMM module on**. The first time, an instance signing key is created.
3. Under **Service and defaults** type the **Service URL agents connect to**. It must start with `https://`; the Add device page warns "The service URL is not an https:// address" until it does. It is printed into every installer and command.
4. Press **Save settings**.
5. Publish an agent program (next task), then build an installer with [Add device](51-endpoint-agent-installing-and-fleet.md#add-a-device).

> **Note.** The module can be switched off again at any time. Nothing is deleted: enrolled agents keep their credential, back off to about one attempt an hour, and carry on when you switch it back on.

### Publish the agent programs

1. Open the **Agent updates** tab.
2. Under **Agent binaries > Publish the agent** drop the Windows `.exe` (the x64 and ARM64 files together if you have both). The architecture is read from the file; the version comes from the file name unless you type one.
3. Tick **Use for new installers (make current)** and choose **Also offer as an update**: **No**, **Pilot ring** or **Stable ring** (the drop-down is wider in 26.10.91).
4. Press **Publish**. The list shows one card per version, not one row per file. Each card has the version, a **Current**, **Available** or **Inactive** badge, and one chip per build ("Windows x64", "Windows arm64", "Linux amd64" and so on, each with its size and a check mark on the build that new installers use). **Make current**, **Offer as update** (with a ring and a rollout percentage, set once for the version), **Deactivate** and **Reactivate** act on every build of that version at once; the server still checks each build separately and reports any build it could not change. The SHA-256 and upload time of each build are behind **SHA-256 and upload time**. Only the current version, anything newer and the version before it are shown; the rest fold under **Older versions**. A line above the cards shows which agent version the enrolled devices run, for example "14 devices: 1.4.0 (14)". The old one-row-per-build table, with a **Platform** column, remains under **Advanced: per build** for acting on a single file, such as one bad arm64 build.

![Agent updates tab with the published agent binaries, hosted Linux files and the MSI template card](images/endpoints/56-02-tab-updates.png)

*Figure 2 — Agent updates (the Agent binaries cards are at the bottom of the tab). The demo shows small stand-in files; a real install shows the executables built from the rivet-core release.*

The server checks the file header, machine type and that it is not already an installer, then stores it outside the web-served area. Linux files (`install-linux.sh` and `rivetit-agent-linux-amd64`/`arm64`) are hosted in the card below; without them the Linux tab of Add device says "not published". An optional **MSI template** (for Intune and Group Policy) is uploaded in its own card.

**Releases from GitHub (UNVERIFIED LIVE).** The **Agent updates** card reads the public release list of the rivet-core repository only when you press **Check for updates**, and **Publish** downloads and verifies a release against its checksum file. **Build a new version** can start a build on GitHub or on your own build host. None of this can be exercised without internet access, so the screen above shows "Not checked yet".

### Choose how unknown machines are handled

On the **Overview** tab, **A device that matches no asset** is either **Wait for an administrator to approve it (recommended)** or **Create a new asset automatically**. A hostname match alone never links a device, and ambiguous matches always wait. Approving, linking and rejecting are covered in the [fleet guide](51-endpoint-agent-installing-and-fleet.md#approve-or-reject-a-new-device).

**Allow Linux devices to enroll** is on by default; turning it off only stops new Linux devices (the server answers "device.os is invalid").

### Set timing and limits

Under **Service and defaults**:

| Field | Meaning | Demo/default |
|---|---|---|
| **Check-in interval (s)** | How often an agent reports in | 300 |
| **Collect interval (s)** | How often it measures | 60 |
| **Offline after (s)** | Silence before **Offline** | 900 |
| **Stale after (s)** | Silence before **Stale** | 604800 (7 days) |
| **Failures before an alert** / **Successes before it recovers** | Debounce so one blip is not an alert | 3 / 2 |
| **Check-in retention (days)**, **Job history retention (days)** | How long history is kept | 30 / 180 |
| **Job output limit (bytes)**, **Default job timeout (s)**, **Maximum job timeout (s)** | Job limits | 65536 / 300 / 3600 |
| **Job expires if not started (s)**, **Acknowledgement wait (s)**, **Attempts (harmless jobs)** | Job delivery | 3600 / 120 / 3 |
| **Longest enrollment token life (h)** | Cap on any token | 72 |

### Set the check schedule

The **Checks** tab shows **Checks the agents run** in plain language. Start from **Recommended**, **Light** or **Strict**, or **Restore defaults**; then tick **Low disk space** (with **Warn me when less than this is free**), **Waiting for a restart** and **Important services stopped** (Windows and Linux lists, plus **Add another service**), choose **How often to check**, and read **What will be delivered (read-only)** before **Save settings**. Checks are signed with this instance's key, and a check ticked for one OS is sent only to that OS. **Clean up checks that no longer apply** removes leftovers and closes their alerts. How checks, thresholds and policies fit together is in [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md).

![The Checks tab with the plain-language options](images/endpoints/56-03-tab-checks.png)

*Figure 3 — The Checks tab.*

### Turn the optional parts on

Each optional part has its own switch and a short "Cost" note:

| Part | Where | Switch |
|---|---|---|
| Policies, script library with schedules and approvals, alerting | **Security and policy** tab, **Policies, scripts and alerting** | **Policies**, **Script library, schedules and approvals**, **Alerting** |
| Patch management | **Patching** tab | **Patch management (patching)** |
| Software deployment | **Software deployment** tab | **Software deployment (software_deploy)** |
| Hypervisor visibility | **Hypervisors** tab | **Hypervisor visibility (hypervisor)** |
| Software inventory, change monitoring, log collection | **Inventory and logs** tab | **Collect installed software**, **Monitor changes on devices**, **Collect logs from devices** |
| Remote tools, Rivet Console and file transfer | **Remote and Mesh** tab | **Allow the remote tools**, **Offer the Rivet Console on the Connect button**, **Allow file transfer** |

Patching and software deployment both have **Live installs by schedule** switches that are **off by default**: the scheduler only queues a daily dry run until you tick the box and confirm that you ran a dry run first and accept the risk. See [Patching and software](53-patching-software-logs-and-hypervisors.md).

![The Patching tab: scan interval, overdue days, install limits and the live-install confirmation](images/endpoints/56-06-tab-patching.png)

*Figure 4 — The Patching tab.*

The **Policies, scripts and alerting** card also holds **Technicians with RMM scripts level 3 may approve runs** (administrators always can), **Approval needed above (devices)**, **Approval request expires after (hours)** (48 by default), **Scheduled jobs per minute**, **Most devices in one run**, the **Escalation contact**, and the two **Storm control** limits (100 alerts per department and 500 in total per 10 minutes by default).

### Manage tokens and the signing key

On the **Security and policy** tab:

- **Enrollment tokens** lists each token (a prefix, **Label**, department, ring, device type, uses such as `2 / 25`, expiry and state **Active**, **Used up**, **Expired** or **Revoked**) with a **Revoke** button, and a form to **Create** one (department, optional location id, ring, hours, uses, label). The full token is shown once.
- **Signing key** shows the key id and public key. **Rotate signing key** creates a new key; because agents trust the key they received at enrollment, every device must re-enroll before it accepts jobs or updates again. Do not rotate casually.
- **CA certificate (PEM, optional)** is only for servers whose certificate comes from a private CA; installers embed it so the agent trusts the server.

![Security and policy tab: certificate, switches, signing key and enrollment tokens](images/endpoints/56-09-tab-security.png)

*Figure 5 — The Security and policy tab.*

![The Remote and Mesh tab](images/endpoints/56-04-tab-remote.png)

*Figure 7 — The Remote and Mesh tab: remote tools, the Rivet Console card, file transfer and the MeshCentral connection (see the [remote access guide](54-remote-access-meshcentral-and-rivetpanel.md)). Each card has its own Save button.*

*New in 26.10.91:* the **Rivet Console** card (an optional Windows app that opens **Connect** without a second MeshCentral sign-in; off by default) sits between **Remote tools** and **File transfer**. It has the switch, **Public address of this site**, **Download link** and **Save Rivet Console settings**; the [remote access guide](54-remote-access-meshcentral-and-rivetpanel.md#the-rivet-console-card) explains it. The default download link points at the `rivet-console` repository (renamed from `rivet-mesh`); a link saved before the rename still works. Not verified with a real Windows PC.

![The Software deployment tab](images/endpoints/56-07-tab-software.png)

*Figure 8 — The Software deployment tab.*

![The Hypervisors tab](images/endpoints/56-08-tab-hypervisor.png)

*Figure 9 — The Hypervisors tab: storage and snapshot thresholds and the alert choices.*

### Clear a failed agent update

When an update to a new agent version fails on a device (for example a checksum mismatch), the **Devices** table on the **Overview** tab shows a red line under its agent version, "Update to 1.4.1 failed" with the reason, and the device is not offered that version again. After you have dealt with the cause, press **Clear failed updates** in that row and confirm. The device is offered the version again on its next check-in if its ring and the rollout allow it. The button appears only on rows with a failure.

### Plan for a large fleet

The **Inventory and logs** tab ends with the scale cards. Their defaults suit a small team; change them only when the **Performance and capacity** panel on the Agent fleet page tells you to.

- **Read cache**: how long fleet counts are reused (15 s fresh, then stale for up to 300 s by default).
- **Ingest workers** and **Spreading the load after an outage**: a warm start and a per-department check-in limit so a returning fleet does not stampede the server.
- **Metric storage and partitioning** (time partitioning of the check history; on MariaDB it has a probe and convert step, on PostgreSQL the switch described below) and the **External metric store** (a separate VictoriaMetrics database, only for very large installs).
- **RMM data store**: MariaDB by default, with an optional **PostgreSQL** store (beta). The card offers **Save connection**, **Test connection**, **Switch**, **Migrate data** (with a dry run) and **Purge old store**. Once a connection is saved and its last test passed, the one-time PostgreSQL setup script folds away under a **Connected** line (one click opens it again). Switching does not move history unless you migrate first. PostgreSQL needs the PHP `pgsql` extension and a server, so it is UNVERIFIED LIVE in the demo.
- **Metric storage and partitioning (PostgreSQL).** While the data store is PostgreSQL the card has no probe or convert step. It has the switch **Split the check history by day** with its own **Save** button. Off (the default): all rows sit in one default partition and expired rows are removed by batched deletes, which suits most installs. On: removing an expired day drops one partition, which is much cheaper on a large install (tens of thousands of devices). Turning it on copies and locks nothing at once; the next housekeeping run creates the next days of partitions (or TimescaleDB chunks) and drops the ones past retention. Turning it off later keeps the partitions that already exist. The demo runs MariaDB, so this switch is not shown in the screenshot and is written from the code.

![The Inventory and logs tab: software inventory, change monitoring, log collection and scale cards](images/endpoints/56-05-tab-inventory.png)

*Figure 6 — The Inventory and logs tab (a long page: software inventory, change presets, log collection, then the scale and data-store cards).*

Several queue workers can run in parallel (add cron lines with `--worker=N` as described in the deployment notes); the capacity panel suggests how many.

## Reference

### Permissions

| Area | Permission |
|---|---|
| This page | Administrator |
| Everything under Managed devices | **RMM devices** (Read), plus the sub-roles **RMM alerts**, **Acknowledge RMM alerts**, **RMM scripts**, **RMM sync**, **RMM remote connect** |

### Behaviour while the module is off

The menus and device pages are hidden, the agent service answers `503 module_disabled` without touching the database, and housekeeping waits. The state is mirrored in a small file under `backups/rmm-state/` so the check costs no database query; a missing file never means "off".

## Tips and good practice

- Publish a new agent version to the **Pilot** ring first, then **Stable**.
- Keep **Wait for an administrator to approve it** on unless every enrollment comes from a token you issued.
- Turn on one optional part at a time and read its "Cost" note.
- Do not rotate the signing key without a plan to re-enroll every device.
- Leave **Live installs by schedule** off until you have read a few dry runs.
- When a device shows **Update to x failed** in the Devices table, fix the cause first, then press **Clear failed updates** so it is offered that version again on its next check-in (if its ring and the rollout allow it).

## Related guides

- [Managed devices: overview and alerts](50-managed-devices-overview-and-alerts.md)
- [Installing the agent and the Agent Fleet](51-endpoint-agent-installing-and-fleet.md)
- [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md)
- [Patching, software, logs and hypervisors](53-patching-software-logs-and-hypervisors.md)
- [Remote access: MeshCentral and RivetPanel](54-remote-access-meshcentral-and-rivetpanel.md)
- [Agent updates: how they work and how to roll one out](57-agent-updates-how-they-work.md)
