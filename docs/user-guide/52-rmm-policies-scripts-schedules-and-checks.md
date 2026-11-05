# RMM policies, scripts, schedules and checks

Once agents are reporting in, four tools decide **what they do**: **checks** (what is watched), **policies** (which settings and checks reach which devices), the **script library** (signed, versioned scripts you can run) and **schedules** (scripts run again and again). A fifth, **custom fields**, feeds facts such as a department's cost centre into scripts. Everything here is new in 26.10; the earlier guide covered none of it.

| | |
|---|---|
| **Where to find it** | **Managed devices > Automation**: **Policies**, **Scripts**, **Starter pack**, **Schedules**, **Approvals**, **Custom fields**, **Check Policies**. The plain-language check schedule is under **Administration > Settings > Endpoint agent > Checks**. |
| **Who can use it** | **RMM devices** (Read) to view every page. **RMM scripts**: Read views the library, Modify runs saved scripts and reboots devices, **Full** adds, edits, imports and deletes scripts and runs free-form scripts (scripts run as SYSTEM). Policies, schedules, the starter packs and the check schedule are managed by administrators. A second person is always needed for approvals. |
| **Turn it on** | Administration > Endpoint agent > **Security and policy** > **Policies, scripts and alerting**: **Policies** and **Script library, schedules and approvals** (and **Alerting** for thresholds). Each is off until switched on; the menu entries only show when on. |

> **Example data, not a live connection.** Devices, scripts and runs are sample data. The scripts come from the product's own starter pack; nothing was run on a real machine.

## What it's for

- Decide per department, site, group, tag or single device how often agents check in, which checks they run and which update ring they follow, without touching machines.
- Run a vetted script on one device or a whole group, with parameters and an audit trail.
- Repeat a script on a timetable, and require a second person's approval for risky or large runs.

## A quick tour

### Checks: what is watched

The **Checks** tab of the administration page describes the global check schedule in plain words (figure 1). A **check** has a key (such as `disk_c` or `svc_wuauserv`), a type (disk, service, pending restart, CPU, memory, ping, port, certificate and more), settings and an interval. The agent runs it, reports `ok`, `warn`, `fail` or `unknown`, and after a number of failures in a row (3 by default) an alert opens; after successes in a row (2) it closes.

![The check options: presets, low disk space, waiting restart, important services, timing](images/endpoints/52-08-check-options.png)

*Figure 1 — Administration > Endpoint agent > Checks.*

1. **Recommended** (also **Light**, **Strict**, **Restore defaults**) fills the options. Recommended is low disk space below 15% free, a waiting restart and the Windows event log, every 15 minutes.
2. **Low disk space** with the **Warn me when less than this is free** choice (it turns critical at half that).
3. **Important services stopped**: tick Windows services (Event Log, Windows Update, Defender, Firewall, Time, Print Spooler, Remote Desktop, MeshCentral agent, Veeam) and Linux services (ssh, cron, time sync, rsyslog, fail2ban), or **Add another service**.
4. **How often to check**: every 5 minutes up to every hour.
5. **Save settings**. Read **What will be delivered (read-only)** first.

Every check is signed with the instance key, so a device runs only checks that come from you.

### Policies

![The Policies page](images/endpoints/52-01-policies.png)

*Figure 2 — Policies.*

A **policy** says how often devices check in, which features are on (software inventory, script checks, checks), which update ring to follow and which checks and alert thresholds to apply. You assign it to **everything (global)**, a **department**, a **site**, a **group**, a **tag** or **one device**. The most specific scope wins each setting; inside one scope the higher priority wins.

1. **New policy** creates your own.
2. **Reaches** shows what it applies to ("Everything (global)", "Department Production", "Tag Domain controller" or "nothing").
3. **Edit** changes settings, **Turn on**/**Turn off** switches it, **Delete** removes it.
4. Columns: **Version** (it increases when settings change), **Status**, **Assigned** (number of assignments), **Updated**.

The demo has a department policy of its own (Production floor: quiet hours: slower check-in for shop-floor PCs) and starter policies switched on for everything and for the domain controllers. The device page's **Policy and fields** tab shows which policy decided every setting, and why.

![The Policies page in full, with the starter policies card below the list](images/endpoints/52-02-policy-detail.png)

*Figure 3 — The whole page. Under the list, **Starter policies** offers a pack of ready-made policies with filters **All**, **Not installed**, **Installed**, **Update available** and **Edited**, install-time parameters (for example the Linux service names) and **Plan** / **Install selected**.*

> Installing starter policies is safe: they are created **switched off and assigned to nothing**. Nothing changes on a device until you turn one on and assign it. Alerting presets (for example **Pack alerting: Workstation thresholds**) add warning and critical limits for CPU and memory.

### The script library

![The script library](images/endpoints/52-03-script-library.png)

*Figure 4 — Scripts.*

1. **Starter pack** opens the ready-made scripts.
2. **New script** writes one (needs RMM scripts Full).
3. The second tab, **Synced from …**, lists scripts pulled from a connected third-party RMM (the old list).
4. **Run** runs a script on a device.
5. **Filter**: **Search**, **Language** (PowerShell, Bash, Python), **Tag**, **Include retired**.

Each row shows **Language**, **Runs on** (Windows or Linux), **Version**, tags and flags such as **Starter** and **Read only**. **Every change to the text makes a new, signed version**; older versions stay readable, and a schedule or pending approval keeps the version it was set up with.

A script can have **parameters** (text, number, yes/no, choice or **secret**). A secret is never stored in the job, shown in a list or written to the audit log, and is removed from the output. Parameters reach the script as environment variables.

![The script editor with parameters](images/endpoints/52-04-script-detail.png)

*Figure 5 — A script's own page. **About this script** (language, runs on, current version and its signature hash, tags, flags such as **Needs approval**, default timeout), **Run this script** (version, **Timeout, seconds**, **Run on** one device, a department or all devices, and the parameters; a run on many devices asks you to confirm and a larger one may need a second person), **Edit script** (text, version note, tags, **Needs approval**, **Destructive**, parameters), **Versions**, **Recent runs** and **Signature** with **Re-sign all versions**, needed after the signing key is rotated.*

### The starter pack

![The Starter pack page](images/endpoints/52-05-starter-pack.png)

*Figure 6 — Starter pack.*

The pack holds 73 scripts (41 for Windows, 32 for Linux; 57 read-only, 10 change the system, 6 disruptive), three policy drafts and three check template sets. Tick what you want and press **Install selected**; **Plan** shows what would happen first (changes to the system have a dry run, on by default). A script you edit later is never overwritten by the pack.

### Schedules

![The Schedules page](images/endpoints/52-06-schedules.png)

*Figure 7 — Schedules.*

A schedule runs one version of a library script again and again on a target. Times are shown in the company time zone; a cron expression is always written in UTC.

1. **New schedule** (administrators).
2. **Waiting for approval**: this schedule does nothing until a second person approves it.
3. **Pause** stops a schedule without deleting it.

### Approvals

![The Approvals page](images/endpoints/52-07-approvals.png)

*Figure 8 — Approvals.*

A run on many devices, or of a script marked "requires approval", waits here until a second person approves it. Nobody can approve their own request, and an undecided request expires on its own (after 48 hours by default). The **State** filter offers **Waiting**, **Approved**, **Rejected**, **Cancelled**, **Expired**, **All**; **Kind** is **A run**, **A schedule**, **Patch updates** or **Software**.

### Custom fields

![The Custom fields page](images/endpoints/52-09-custom-fields.png)

*Figure 9 — Custom fields.*

Fields hold facts you want scripts to use, per department, site or device. Put `{{field.name}}` in a script parameter and it is filled in with the value that applies to the device. Types: text, number, yes/no, date, list and **secret** (write-only, never shown again).

## Common tasks

### Run a script on one device

1. Open the device page and the **Jobs** tab (or press **Run script**).
2. Choose the script (only scripts for this device's operating system are listed). Fill in its parameters. Set **Timeout, seconds** if needed.
3. Press **Run on this device**. The job waits until the device checks in.
4. Read the result under **Jobs and scripts** (the last 15 jobs; output is capped and secrets are redacted).

Needs RMM scripts Modify for saved scripts. Free-form code needs Full. Every run is signed and audited.

### Write a script

1. **Scripts > New script**.
2. Give it a **Name**, description, **Language** and body. Add parameters, tags, a timeout, and tick **requires approval** or **destructive** when appropriate.
3. Save. The first version is signed. To change it later, edit it and add a **note** describing the change.

### Schedule a script

1. **Schedules > New schedule**. Choose the script and version.
2. Choose the **target** (device, tag, group, department, site, policy or all devices) and the timing: an interval or a cron expression (UTC).
3. Optional: jitter, what to do if the last run is still going (skip or queue), expiry and timeout.
4. Save. If the script needs approval, or the target is larger than the approval threshold, a request appears under **Approvals** and the schedule stays inactive until a second person approves.

> A secret parameter in a schedule must be a `{{field.name}}` placeholder pointing at a secret custom field: a literal secret would have to be stored in clear text, so it is refused.

### Approve a request

1. **Approvals**, state **Waiting**.
2. Open the request, read what will run and where, and decide.
3. Administrators can always approve; technicians with RMM scripts Full can only if an administrator ticked **Technicians with RMM scripts level 3 may approve runs**.

### Assign a policy

1. **Policies**: **Turn on** the policy, then open it with **Edit** to set its settings and assign it to a scope (everything, department, site, group, tag or device) with a priority.
2. Open any affected device, **Policy and fields**, to confirm it arrived.

## Reference

### Permissions

| Action | Needs |
|---|---|
| View policies, schedules, approvals, fields, library | **RMM devices** Read (library: **RMM scripts** Read) |
| Run a saved script, reboot | **RMM scripts** Modify |
| Write scripts, run free-form code | **RMM scripts** Full |
| Create policies, schedules, fields; install starter packs | Administrator |
| Approve | Administrator, or Full when enabled; never the requester |

### Script languages

PowerShell (Windows), Bash/shell (Linux) and Python 3 (Linux, when `python3` is installed). A PowerShell script is limited to the length that fits in an encoded command line.

### Check types

Disk, service, pending restart, script, CPU, memory, process, port, ping, HTTP, certificate expiry, time sync, SMART, antivirus (Windows) and, on Linux, failed systemd units and inodes. A check type is only sent to devices that announce they can run it.

### Check Policies (third-party RMM)

**Managed devices > Automation > Check Policies** is the older page for check policies that are pushed to a connected **Tactical RMM**; "Check push is only executed for Tactical RMM integrations". It does not apply to the built-in agent; see the [third-party RMM guide](55-intune-mdm-unifi-backups-and-third-party-rmm.md).

![The legacy Check Policies page](images/endpoints/52-10-check-policies-legacy.png)

*Figure 10 — Check Policies (Tactical RMM).*

## Tips and good practice

- Start with the starter pack's **Workstation baseline** and **Workstation thresholds** on everything, then add narrower policies.
- Prefer read-only scripts for troubleshooting; reserve "destructive" for scripts that change or restart.
- Always give a script version a note; it becomes the history.
- Test a schedule on a small tag before a whole department.
- Put secrets in custom fields, never in script text.

## Related guides

- [Managed devices: overview and alerts](50-managed-devices-overview-and-alerts.md)
- [Installing the agent and the Agent Fleet](51-endpoint-agent-installing-and-fleet.md)
- [Patching, software, logs and hypervisors](53-patching-software-logs-and-hypervisors.md)
- [Administration: Endpoint agent](56-administration-endpoint-agent.md)
