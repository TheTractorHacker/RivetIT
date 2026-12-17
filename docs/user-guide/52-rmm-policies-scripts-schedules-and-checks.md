# RMM policies, scripts, schedules and checks

Once agents are reporting in, four tools decide **what they do**: **checks** (what is watched), **policies** (which settings and checks reach which devices), the **script library** (signed, versioned scripts you can run) and **schedules** (scripts run again and again). A fifth, **custom fields**, feeds facts such as a department's cost centre into scripts. Everything here is new in 26.10; the earlier guide covered none of it. In the latest beta, scripts can also run in an **execution context** (System, Restricted or Current User), approvals can follow a longer chain, and an emergency stop and an audit trail were added.

| | |
|---|---|
| **Where to find it** | **Managed devices > Automation**: **Policies**, **Scripts**, **Starter pack**, **Schedules**, **Execution control**, **Execution audit** and **Check Policies**. **Approvals** is under **Managed devices > Devices** (it moved there from **Automation**) and **Custom fields** under **Settings & logs**. The plain-language check schedule is under **Administration > Settings > Endpoint agent > Checks**. |
| **Who can use it** | **RMM devices** (Read) to view every page. **RMM scripts**: Read views the library, Modify runs saved scripts (as System or Restricted) and reboots devices, **Full** adds, edits, imports and deletes scripts, runs free-form scripts and may use the Current User context. Policies, schedules, the starter packs and the check schedule are managed by administrators. The role modules **RMM final approval** and **RMM execution control** (Read: the audit; Modify: suspend and resume) are new, see [Execution control and Execution audit](#execution-control-and-execution-audit). A second person is always needed for approvals. |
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

A **policy** says how often devices check in, which features are on (software inventory, script checks, check execution), which update ring to follow and which checks and alert thresholds to apply. You assign it to **everything (global)**, a **department**, a **site**, a **group**, a **tag** or **one device**. The most specific scope wins each setting; inside one scope the higher priority wins.

1. **New policy** creates your own.
2. **Reaches** shows what it applies to ("Everything (global)", "Department Production", "Tag Domain controller" or "nothing").
3. **Edit** (or the policy name) opens the policy page, **Turn on**/**Turn off** switches it, **Delete** removes it.
4. Columns: **Version** (it increases when settings change), **Status**, **Assigned** (number of assignments), **Updated**.

The demo has a department policy of its own (Production floor: quiet hours: slower check-in for shop-floor PCs) and starter policies switched on for everything and for the domain controllers. Under the list, **Starter policies** offers a pack of ready-made policies with filters **All**, **Not installed**, **Installed**, **Update available** and **Edited**, install-time parameters (for example the Linux service names) and **Plan** / **Install selected**.

> Installing starter policies is safe: they are created **switched off and assigned to nothing**. Nothing changes on a device until you turn one on and assign it. Alerting presets (for example **Pack alerting: Workstation thresholds**) add warning and critical limits for CPU and memory.

#### One policy

![A policy page: summary, grouped settings, assignments, versions and Explain a device](images/endpoints/52-02-policy-detail.png)

*Figure 3 — A policy page: summary card (1), **Reporting schedule** (2), a **Set by this policy** badge (3), an **Inherited** badge (4), **Assign this policy** (5), **Explain a device** (6).*

Open a policy to see five cards:

1. **What this policy does** sums the policy up in plain sentences: which intervals, features, update ring and checks it sets (with the global value it would otherwise use), whether it is on, and where it applies. A policy that sets nothing says so; one that is off or not assigned says it reaches no device.
2. **Settings**, in four groups. **Reporting schedule** holds the **Check-in interval** and **Reading interval** (check-in 60 to 3600 seconds, reading 30 to 3600). **Features** holds **Software inventory**, **Script checks** and **Check execution**. **Update ring** chooses **Stable** or **Pilot**. **Checks** adds checks to the devices the policy reaches; a check with the same key as one in the global list replaces it. Each setting has a help line and a badge: **Inherited** (the policy says nothing, the device uses the next less specific policy or the global value), **Set by this policy**, or **Not used by this policy** (a schedule value switched to **Do not use**). The badge changes as you change the choice, before you save. A policy can only narrow a feature an administrator allowed under Endpoint agent settings: **On** does not switch on a feature that is off there. Only administrators edit; others see a read-only table.
3. **Assignments** lists where the policy applies (see [Assign a policy](#assign-a-policy)).
4. **Versions** lists every version with who changed it, when, and which settings changed since the previous one. A new version is made by changing settings; renaming or switching off does not make one.
5. **Explain a device** shows what one device ends up with (see [Explain a device](#explain-a-device)).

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

*Figure 5 — A script's own page. **About this script** (language, runs on, current version and its signature hash, tags, flags such as **Needs approval**, default timeout), **Run this script** (version, **Run as**, **Timeout, seconds**, **Run on** one device, a department or all devices, and the parameters; a run on many devices asks you to confirm and a larger one may need a second person), **Edit script** (text, version note, **Default context of this version**, tags, **Needs approval**, **Destructive**, parameters), **Versions**, **Recent runs** and **Signature** with **Re-sign all versions**, needed after the signing key is rotated.*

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

A run on many devices, or of a script marked "requires approval", waits here until a second person approves it. Nobody can approve their own request, and an undecided request expires on its own (after 48 hours by default). The **State** filter offers **Waiting**, **Approved**, **Rejected**, **Cancelled**, **Expired**, **All**; **Kind** is **A run**, **A schedule**, **Patch updates** or **Software**. In the latest beta the page moved to **Managed devices > Devices**.

Open **Details and decision** on a waiting row to see the script, version, hash, parameters (secrets hidden), where it runs and its text, plus the **context**, the approval **chain** and **who approved which stage**. The chain is one of **One approval**, **A second person**, **A final approver** or **A second person, then a final approver**; a request waiting for the last step says **Waiting for: Final approval**. The final approval needs an administrator or a role with the module **RMM final approval**, and nobody approves their own request. For a one-off run typed by hand, the page shows the frozen text that was asked for, which is exactly what will run.

### Execution contexts

![The new schedule form with the Run as selector](images/endpoints/52-13-new-schedule.png)

*Figure 9 — A new schedule: **Run as** appears because a device has announced the Restricted and Current User contexts.*

A script normally runs as the agent itself (**System**: root on Linux, Local SYSTEM on Windows). In the latest beta a run, a schedule or a script version can ask for another context:

| Context | Runs as | Who may ask |
|---|---|---|
| **System** | The agent itself, as before | **RMM scripts** Modify or more |
| **Restricted** | One fixed, non-administrative account the agent creates on the device; it cannot change the system | **RMM scripts** Modify or more |
| **Current User** | Inside the session of the person logged on, with that person's rights | **RMM scripts** Full |

Administrators may use all three. The context choice appears as **Run as** in the script's **Run this script** card, on the device's **Jobs** tab (the **Run a library script** card and the **Run script** dialog) and in the schedule form, and as **Default context of this version** in the script editor (a change publishes a new version). The list starts on **The version's default**. It is shown only when it is worth choosing: **Restricted** and **Current User** are offered only if some device (or, on a device page, that device) has announced it can do them, and only to people allowed to use them. For **Current User** an optional **Session** box names an account or session id; leave it empty when one person is signed in at the console. **What the contexts mean** opens a short explanation.

In the job list the context shows under the state, for example "Context: Restricted (confirmed by the agent)". A job the agent declined shows **Refused** (nothing ran), with a reason such as "No matching user session on the device" or "The device does not announce this context". A result the agent reported in another context than the one requested is not trusted and reads **Context mismatch**.

> Not verified: the demo has no real agents, so Restricted and Current User were checked in code and on the pages only, not by running a script. The product notes say the Windows contexts stay off until they are verified on real machines, so expect the selector to offer only System on many Windows devices.

### Execution control and Execution audit

![The Execution control page](images/endpoints/52-11-execution-control.png)

*Figure 10 — Execution control.*

**Managed devices > Automation > Execution control** holds the emergency stop and the approval policy for scripts that run on devices.

1. **Suspensions** lists every suspension in force, with its scope, reason, who set it and how many queued jobs were cancelled. Each has a **Resume** box that needs a reason; a lifted suspension stays in the list as **Lifted**, with who lifted it and the reason, and in the audit. A lifted suspension has no **Resume** box.
2. **Suspend script execution**: choose the scope (a device, a department, a site, a group or the whole instance), give a **Reason** (required, kept in the audit trail) and press **Suspend execution**. Queued script jobs on that scope are cancelled and nothing new runs until it is resumed. Check-ins, monitoring and inventory carry on. A group or the whole instance needs access to every department, and the whole instance also needs an administrator. While a suspension reaches a device, its page shows a red banner, and a script run on it is refused. A whole-instance suspension that has been lifted no longer shows the red banner; it is history in the list.
3. **Execution policy (instance default)** (administrators; the demo changes nothing here): the switch **Enforce the approval chain for System scripts**, the approval mode of the **Restricted context** and of the **Current User context** (**One person: the requester needs the run permission**, **A second person must approve**, **The full chain: a second person, then a final approver**), and **An administrator may approve his own request** (only for automation that runs as an administrator identity). With the chain on, every System script run by a technician needs a second technician and then a final approval, and an administrator's run needs one other final approver. Runs through Tactical RMM and by automations cannot follow the chain and are refused, so empty the approval queue and grant **RMM final approval** to the right roles before turning it on. Turning it off is immediate and audited; requests already asked keep their chain.

Who may do what: suspending and resuming needs the role module **RMM execution control** at Modify (administrators always may); reading the audit needs it at Read; the final approval needs **RMM final approval** (administrators always may).

![The Execution audit page](images/endpoints/52-12-execution-audit.png)

*Figure 11 — Execution audit.*

**Execution audit** (button on Execution control) is a read-only trail of who asked to run which script where, in which context and with what result, who approved it, and every denial, refusal, context failure and suspension. Filter by **Event** (for example **Approval requested**, **Approved**, **Rejected**, **Self-approved (administrator)**, **Run queued**, **Run refused**, **Job finished**, **Context failure**, **Execution suspended**), **Context requested**, **Context it ran as**, **Result**, device, department, user, approver, job and dates. Script text, parameters and output are never kept in it.

### Custom fields

![The Custom fields page](images/endpoints/52-09-custom-fields.png)

*Figure 12 — Custom fields.*

Fields hold facts you want scripts to use, per department, site or device. Put `{{field.name}}` in a script parameter and it is filled in with the value that applies to the device. Types: text, number, yes/no, date, list and **secret** (write-only, never shown again).

## Common tasks

### Run a script on one device

1. Open the device page and the **Jobs** tab (or press **Run script**).
2. Choose the script (the list starts on **Choose a script...**, only scripts for this device's operating system are listed, and the button stays off until you pick one). Fill in its parameters. Choose **Run as** if you need a context other than the version's default, and set **Timeout, seconds** if needed.
3. Press **Run on this device**. The job waits until the device checks in.
4. Read the result under **Jobs and scripts** (the last 15 jobs; output is capped and secrets are redacted).

Needs RMM scripts Modify for saved scripts. Free-form code needs Full. Every run is signed and audited. While script execution is suspended for the device the run is refused.

### Write a script

1. **Scripts > New script**.
2. Give it a **Name**, description, **Language** and body. Add parameters, tags, a timeout, and tick **requires approval** or **destructive** when appropriate.
3. Save. The first version is signed. To change it later, edit it and add a **note** describing the change.

### Schedule a script

1. **Schedules > New schedule**. Choose the script and version.
2. Choose the **target** (device, tag, group, department, site, policy or all devices) and the timing: an interval or a cron expression (UTC).
3. Optional: **Run as** (the execution context, see Figure 9), jitter, what to do if the last run is still going (skip or queue), expiry and timeout.
4. Save. If the script needs approval, or the target is larger than the approval threshold, a request appears under **Approvals** and the schedule stays inactive until a second person approves.

> A secret parameter in a schedule must be a `{{field.name}}` placeholder pointing at a secret custom field: a literal secret would have to be stored in clear text, so it is refused.

### Approve a request

1. **Approvals**, state **Waiting**.
2. Open the request, read what will run and where, and decide.
3. Administrators can always approve; technicians with RMM scripts Full can only if an administrator ticked **Technicians with RMM scripts level 3 may approve runs**. When the request shows **Waiting for: Final approval**, only an administrator or a role with **RMM final approval** can decide it.

### Assign a policy

![The Assignments card with the two-step Assign panel](images/endpoints/52-14-policy-assign.png)

*Figure 13 — Assign this policy: type (1), search and list (2), **Priority** (3), **Enforce** (4), **Assign** (5).*

1. **Policies**: **Turn on** the policy, then open it with **Edit**.
2. In the **Assignments** card, under **Assign this policy**, choose **1. Choose what it applies to**: **Everything**, **Department**, **Site**, **Group**, **Tag** or **Device**. **Everything** needs no second step.
3. In **2. Choose which one**, type part of a name in the search box; the list below fills as you type (only the departments you may see are offered, and a long list shows the first matches with a note to type more). Select one entry. The lists load when you use them, so the page opens quickly even with many devices, tags and groups.
4. Set the **Priority** (0 to 1000000; a higher number wins inside the same place, default 100) and tick **Enforce** if nothing more specific may change these settings.
5. Press **Assign**. **Remove** on an assignment row takes it away again; devices fall back to their next policy or the global configuration.
6. Open any affected device, **Policy and fields**, to confirm it arrived.

### Explain a device

![Explain a device with the result for one workstation](images/endpoints/52-15-policy-explain.png)

*Figure 14 — Explain a device (shortened): the result opens with the policies and values that reach the device.*

At the bottom of a policy page, type part of a device name in **Device**, select it and press **Show its effective policy** (1). The result lists the policies that reach the device, the interval, features and update ring it ends up with, **Settings in force** with the policy and scope that set each one and why it won over others, and **Checks this device receives** with where each comes from. It is the same view as the device page's **Policy and fields** tab, reached from the policy side.

## Reference

### Permissions

| Action | Needs |
|---|---|
| View policies, schedules, approvals, fields, library | **RMM devices** Read (library: **RMM scripts** Read) |
| Run a saved script (System or Restricted), reboot | **RMM scripts** Modify |
| Write scripts, run free-form code, run as Current User | **RMM scripts** Full |
| Final approval of a System run | Administrator, or role module **RMM final approval** |
| Read the execution audit | Administrator, or **RMM execution control** Read |
| Suspend or resume script execution | Administrator, or **RMM execution control** Modify (the whole instance: administrator) |
| Create policies, schedules, fields; install starter packs | Administrator |
| Approve | Administrator, or Full when enabled; never the requester |

### Script languages

PowerShell (Windows), Bash/shell (Linux) and Python 3 (Linux, when `python3` is installed). A PowerShell script is limited to the length that fits in an encoded command line.

### Check types

Disk, service, pending restart, script, CPU, memory, process, port, ping, HTTP, certificate expiry, time sync, SMART, antivirus (Windows) and, on Linux, failed systemd units and inodes. A check type is only sent to devices that announce they can run it.

### Check Policies (third-party RMM)

**Managed devices > Automation > Check Policies** is the older page for check policies that are pushed to a connected **Tactical RMM**; "Check push is only executed for Tactical RMM integrations". It does not apply to the built-in agent; see the [third-party RMM guide](55-intune-mdm-unifi-backups-and-third-party-rmm.md).

![The legacy Check Policies page](images/endpoints/52-10-check-policies-legacy.png)

*Figure 15 — Check Policies (Tactical RMM).*

## Tips and good practice

- Start with the starter pack's **Workstation baseline** and **Workstation thresholds** on everything, then add narrower policies.
- Prefer read-only scripts for troubleshooting; reserve "destructive" for scripts that change or restart.
- Always give a script version a note; it becomes the history.
- Test a schedule on a small tag before a whole department.
- Put secrets in custom fields, never in script text.
- Use **Restricted** for troubleshooting scripts that only read; keep System for the ones that change the machine.
- Know where the emergency stop is before you need it: **Execution control**.

## Related guides

- [Managed devices: overview and alerts](50-managed-devices-overview-and-alerts.md)
- [Installing the agent and the Agent Fleet](51-endpoint-agent-installing-and-fleet.md)
- [Patching, software, logs and hypervisors](53-patching-software-logs-and-hypervisors.md)
- [Users and roles](80-users-roles-and-department-logins.md)
- [Administration: Endpoint agent](56-administration-endpoint-agent.md)
- [Agent updates: how they work and how to roll one out](57-agent-updates-how-they-work.md) (the **Update ring** setting of a policy)
