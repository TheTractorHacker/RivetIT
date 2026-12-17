# Endpoints and RMM: settings reference (part 2 of 2)

This is the second half of the Endpoint agent settings reference. Part 1 ([Overview, Agent updates, Checks and Remote and Mesh](08-endpoints-and-rmm-a.md)) explains how to read the tables, the permission model and the safety warning that applies to every live-change switch on this page. Here: **Inventory and logs**, **Patching**, **Software deployment**, **Hypervisors**, **Security and policy** and the **Integration sync watch** card. Hosts, addresses and device names in the examples are made up.

## Inventory and logs tab: software, changes, logs and scale

**Where:** Administration → Settings → **Endpoint agent** → **Inventory and logs**. **Permission:** administrators only. **Turn on:** each card has its own switch; software inventory, change monitoring and log collection are all off by default and take effect only while the module is on.

![The Inventory and logs tab, first part](../images/reference/endpoints/06-inventory-and-logs.png)

*Figure 6: The Inventory and logs tab (a very long page; the picture shows the top, the log collection and scale cards continue below).*

Only the two marked fields are in the scan; the other cards (change monitoring presets, log sources, scale, metric storage and partitioning, external store, data store) are built by their own include files and are listed here without markers.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Collect installed software (inventory_software)** <!--f:settings_endpoint_agent.php#inventory_software--> | Off | Agents report installed programs (Windows uninstall entries; dpkg, rpm, snap, flatpak on Linux). Feeds each asset's Software tab and the outdated-software report. Switching off stops agents within one check-in. |
| **Check history retention (days)** <!--f:settings_endpoint_agent.php#check_history_days--> | 7 | How long each check keeps its status trend (the sparkline on the device page). 0 records none; maximum 365. |
| **Software change history retention (days)** <!--f:settings_endpoint_agent.php#software_history_days--> | 365 | How long installs, upgrades and removals are kept (1 to 3650). Raise it if you must prove when software appeared. |
| **Monitor changes on devices (change_monitor)** | Off | Records what changed on a machine and when: startup entries, services, firewall and Defender policy, local administrators, scheduled tasks and similar. Needs the storage acknowledgement; listed presets show what it covers. |
| **Collect logs from devices** and **I understand how much this stores** | Off | Stores event-log and system-log entries in this server's database. The heaviest optional part. [Details](#log-collection-limits). |
| **Log presets** (Account changes, Group membership changes, Repeated failed logons, Event log cleared, Scheduled task created or changed, New service installed, Audit policy changed, New device detected) | All ticked except New device detected | Ready-made security sources, each with the audit policy it needs. A preset collects nothing if Windows audit policy is off for that category; RivetIT cannot read the audit policy of a device. |
| **What to collect** (Windows channels, Linux units, severities, event ids, containing text) | System and Application at Warning/Error, Linux warning and worse | Narrow sources. Up to 20 Windows channels. An empty list collects nothing, even with the switch on. |
| **Keep entries for (days)**, **Most entries per device**, **Most entries for the whole fleet**, **Entries one device may send per minute**, **How often a device sends (seconds)** | 7, 20,000, 2,000,000, 600, 60 | Retention and volume limits (1 to 90 days; 100 to 1,000,000; 1,000 to 200,000,000; 10 to 6,000; 30 to 3,600 seconds). [Details](#log-collection-limits). |
| **Keep fleet figures fresh for (seconds)**, **Then serve the old figure for up to (seconds)** | 15, 300 | Read cache for fleet counts (0 to 3,600; 0 to 86,400). 0 turns it off. Leave alone unless the capacity panel says otherwise. |
| **Most ingest jobs running at once**, **Ingest jobs one worker takes per pass** | 0 (no limit), 50 | Queue worker limits for large fleets, used only when ingest mode is "queued". |
| **Warm start after an outage**, **Ramp length**, **Start with this share of check-ins**, **A quiet gap of this long counts as an outage** | Off; 600 s, 10 percent, 120 s | Spreads the load when a fleet returns after an outage so devices do not stampede the server. Turned-away devices retry. |
| **Limit check-ins per department**, **Burst**, **Refill** | Off; suggested from your largest department | A token bucket per department. Both numbers must be above 0 for the limit to apply. |
| **Do not refresh an unchanged check more often than (seconds)** | 0 (every check-in) | Saves one database write per check per check-in on a big fleet when above 0 (maximum 3,600). |
| **Send extra health details (memory, disks, per-core, battery)** | On | Fills the Metrics tab charts. Turn off on very large fleets to reduce volume. |
| **Days per partition**, **Partitions created in advance** | 1, 7 | Time partitioning of the check history on the MariaDB store, which is switched on with its own **Enable partitioning** button after **Check this server**. Set the span before enabling (1 to 7; the box turns read-only once a table is partitioned) and the advance count is 1 to 60. |
| **Split the check history by day** (`pg_partitioning`, **Metric storage and partitioning** card, PostgreSQL store only) | Off | A switch with its own **Save**. Off: all rows sit in one default partition and expired rows are removed by batched deletes. On: removing an expired day drops one partition, which is cheaper on a very large install. Nothing is copied or locked when you turn it on; the next housekeeping run does the work, and turning it off later keeps the partitions that exist. The card replaces the probe and convert steps while the PostgreSQL store is active, and shows each table with its partition count and retention. Needs the PostgreSQL store, so it is not verified live. |
| **Copy metric history to an external store** and its **Write address**, **Read address**, **Bearer token** | Off | A separate VictoriaMetrics-style database for very large installs. https only, public address, no credentials in the URL; the token is stored encrypted. Not verified live. |
| **RMM data store** (Host, Port, Database, Role, Password, SSL mode, Schema, SSL root CA file, acknowledgements, **Purge the inactive store**) | MariaDB | Optional PostgreSQL store (beta). Save, test, switch and migrate are separate buttons; switching does not move history unless you migrate first. Needs PHP `pgsql` and a server, so it is not verified live. |

#### Log collection limits

- **What it affects:** database size and write load. Log text can also hold customer data.
- **Default:** off; when on, 7 days, 20,000 entries per device, 2,000,000 for the fleet, 600 entries per device per minute.
- **Example:** 100 devices at the default per-device limit can hold up to 2,000,000 entries, so the fleet limit is reached first.
- **If set badly:** a long retention with Info-level sources multiplies the database by the number of devices. A device that overshoots its limit is refused and counted. The switch needs the acknowledgement box before it turns on.
- **See also:** [Logs](../53-patching-software-logs-and-hypervisors.md).

## Patching tab

**Where:** Administration → Settings → **Endpoint agent** → **Patching**. **Permission:** administrators only (patch approvals and policies need RMM patch roles). **Turn on:** **Patch management (patching)** on this tab.

![The Patching tab](../images/reference/endpoints/07-patching.png)

*Figure 7: The Patching tab.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Patch management (patching)** <!--f:settings_endpoint_agent.php#feature_patching--> | Off | Asks every device about once a day which updates are missing (a short read-only check). It installs nothing until a patch policy allows it, updates are approved and live installs are on. |
| **Scan each device every (seconds)** <!--f:settings_endpoint_agent.php#patch_scan_interval_s--> | 86400 | Valid 3,600 to 604,800, spread so the fleet never scans at once. |
| **Overdue after (days)** <!--f:settings_endpoint_agent.php#patch_overdue_days--> | 14 | A critical or security update missing longer than this makes a device non-compliant (warning, then failing at twice that). Valid 1 to 365. |
| **Most installs at once (whole fleet)** <!--f:settings_endpoint_agent.php#patch_max_installs--> | 25 | Cap on devices installing at the same moment. Valid 1 to 10,000. |
| **Most installs at once (one department)** <!--f:settings_endpoint_agent.php#patch_max_installs_per_client--> | 5 | Same cap per department. Valid 1 to 1,000. |
| **Keep install history (days)** <!--f:settings_endpoint_agent.php#patch_history_days--> | 365 | Valid 30 to 3,650. |
| **Devices per scheduler step** <!--f:settings_endpoint_agent.php#patch_batch--> | 100 | Devices one scheduler pass handles (10 to 5,000); halved or quartered when the server is busy. |
| **Let the scheduler install approved updates for real (patch_live_install)** <!--f:settings_endpoint_agent.php#patch_live_install--> | Off | Off: the scheduler queues one dry run a day per device that lists what it would install. On: approved updates are installed inside the install window. [Details](#live-installs-patching-and-software). |
| **I understand that live installs change software on devices...** <!--f:settings_endpoint_agent.php#accept_patch_live--> | Unticked | Required, once, to switch live installs on. Without it the save is refused ("Tick the acknowledgement... Nothing was saved."). |

## Software deployment tab

**Where:** Administration → Settings → **Endpoint agent** → **Software deployment**. **Permission:** administrators only. **Turn on:** **Software deployment (software_deploy)**.

![The Software deployment tab](../images/reference/endpoints/08-software-deployment.png)

*Figure 8: The Software deployment tab.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Software deployment (software_deploy)** <!--f:settings_endpoint_agent.php#feature_software_deploy--> | Off | Keeps a catalog of packages; once you assign one, every device in that scope is asked about once a day what it has. Nothing is installed until live installs are on. |
| **Ask each device what it has every (seconds)** <!--f:settings_endpoint_agent.php#software_detect_interval_s--> | 86400 | Valid 3,600 to 604,800, spread over time. |
| **Most installs at once (whole fleet)** <!--f:settings_endpoint_agent.php#software_max_installs--> | 25 | Valid 1 to 10,000. |
| **Most installs at once (one department)** <!--f:settings_endpoint_agent.php#software_max_installs_per_client--> | 5 | Valid 1 to 1,000. |
| **Keep install history (days)** <!--f:settings_endpoint_agent.php#software_deploy_history_days--> | 365 | Valid 30 to 3,650. |
| **Devices per scheduler step** <!--f:settings_endpoint_agent.php#software_batch--> | 100 | Valid 10 to 5,000. |
| **Let the scheduler install and remove for real (software_live_install)** <!--f:settings_endpoint_agent.php#software_live_install--> | Off | On: devices missing an assigned package get a real install or removal, one rollout ring after another. Needs software deployment itself switched on first. [Details](#live-installs-patching-and-software). |
| **I understand that live installs change software on devices...** <!--f:settings_endpoint_agent.php#accept_software_live--> | Unticked | Required to switch live installs on; the change is written to the audit log with your name. |

#### Live installs patching and software

- **What it affects:** whether the scheduler really installs, upgrades and removes software on managed computers, unattended.
- **Default:** off for both. The scheduler only queues a dry run (one a day per device) and changes nothing.
- **Example:** run the dry runs for a week, read what they would do, then switch live installs on for the pilot ring first. A technician with the grant can always use **Install now** on one device; the scheduler switch does not affect that.
- **If set badly:** the page itself warns that the Windows install paths (patch install, MSI, EXE and hash-pinned downloads) have never been run on a real machine, while Linux is proven end to end. A wrong package or patch rolled out by schedule changes many computers inside the install window.
- **See also:** [Patching, software, logs and hypervisors](../53-patching-software-logs-and-hypervisors.md).

## Hypervisors tab

**Where:** Administration → Settings → **Endpoint agent** → **Hypervisors**. **Permission:** administrators only. **Turn on:** **Hypervisor visibility (hypervisor)**.

![The Hypervisors tab](../images/reference/endpoints/09-hypervisors.png)

*Figure 9: The Hypervisors tab.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Hypervisor visibility (hypervisor)** <!--f:settings_endpoint_agent.php#feature_hypervisor--> | Off | Shows Proxmox VE and Hyper-V hosts that an agent reports: VMs, state, storage, snapshots, backups. Read only: nothing is installed, stopped or changed on a host or VM. |
| **Storage warn (% used)** <!--f:settings_endpoint_agent.php#hypervisor_storage_warn_pct--> | 85 | Percent used that raises a warning. |
| **Storage critical (% used)** <!--f:settings_endpoint_agent.php#hypervisor_storage_crit_pct--> | 95 | Percent used that raises a critical alert. Keep it above the warn value. |
| **Snapshot too old (days)** <!--f:settings_endpoint_agent.php#hypervisor_snapshot_days--> | 7 | A snapshot older than this raises an alert (1 to 365). |
| **Backup too old (days)** <!--f:settings_endpoint_agent.php#hypervisor_backup_days--> | 2 | A last backup older than this raises an alert (1 to 365). |
| **VM-down auto-resolve (hours)** <!--f:settings_endpoint_agent.php#hypervisor_vm_down_resolve_h--> | 24 | A VM stopped longer than this is taken as switched off on purpose and its alert resolves (1 to 720). |
| **Max VMs per host** <!--f:settings_endpoint_agent.php#hypervisor_max_vms--> | 1000 | Cap per host; the server accepts 1 to 1,000 although the box allows typing up to 5,000 (out of range is refused with a message). |
| **Keep missing VMs (days)** <!--f:settings_endpoint_agent.php#hypervisor_retention_days--> | 30 | A VM absent from a complete report is "missing" and purged after this many days (1 to 365). |

The six **Alerts** ticks (**VM stopped**, **Backup failed or stale**, **Snapshot too old**, **Storage low**, **Pool degraded**, **Cluster quorum lost**) default to all on. Unticking one keeps recording the condition but stops it raising alerts. They are built outside the field scan.

## Security and policy tab

**Where:** Administration → Settings → **Endpoint agent** → **Security and policy**. **Permission:** administrators only. **Turn on:** each of **Policies**, **Script library** and **Alerting** has its own switch.

![The Security and policy tab](../images/reference/endpoints/10-security-and-policy.png)

*Figure 10: The Security and policy tab: certificate and policy text, feature switches, approvals, signing key and enrollment tokens.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **CA certificate (PEM, optional)** <!--f:settings_endpoint_agent.php#ca_pem--> | Empty | Only for a server whose certificate comes from a private CA. Per-department installers embed it so the agent trusts the server. Public information, not a secret. [Details](#signing-key-and-ca-certificate). |
| **Coexistence and ownership policy (shown to technicians)** <!--f:settings_endpoint_agent.php#coexistence_policy--> | Empty | Free text (4,000 characters) technicians read: the agent never removes or reconfigures another RMM, antivirus, backup or remote agent. Put your own rules here. |
| **Policies (policies)** <!--f:settings_endpoint_agent.php#feature_policies--> | Off | Settings and check templates assigned to everything, a department, a site, a group, a tag or one device; the most specific wins. Cost: one extra database query per check-in. |
| **Script library, schedules and approvals (scripts)** <!--f:settings_endpoint_agent.php#feature_scripts--> | Off | Signed, versioned scripts, runs, schedules, second-person approval and custom fields. Scripts run by default as System (SYSTEM on Windows, root on Linux), or in the Restricted or Current User context where a device offers it, so give edit rights carefully. Also adds **Execution control** and **Execution audit** to the menu (see below). |
| **Alerting (alerting)** <!--f:settings_endpoint_agent.php#feature_alerting--> | Off | Warning and critical thresholds, flap detection, maintenance windows, dependencies, storm control and escalation. |
| **Technicians with RMM scripts level 3 may approve runs** <!--f:settings_endpoint_agent.php#approve_scripts_lvl3--> | Off | Lets level 3 script users approve runs. Administrators always can, and nobody approves their own request. |
| **Approval needed above (devices)** <!--f:settings_endpoint_agent.php#approval_bulk_threshold--> | 0 (never) | A run or schedule on more devices than this needs a second person (0 to 100,000). A script marked "requires approval" always does. [Details](#approvals-and-bulk-limits). |
| **Approval request expires after (hours)** <!--f:settings_endpoint_agent.php#approval_expiry_h--> | 48 | Valid 1 to 720. A lapsed request has to be made again. |
| **Scheduled jobs per minute** <!--f:settings_endpoint_agent.php#schedule_batch--> | 200 | Most jobs one scheduler pass queues (10 to 5,000); halved or paused when the server is busy. 200 reaches 5,000 devices in about 25 minutes. |
| **Most devices in one run** <!--f:settings_endpoint_agent.php#bulk_run_max--> | 1000 | A larger run is refused (1 to 100,000). |
| **Escalation contact** <!--f:settings_endpoint_agent.php#escalation_contact--> | Empty | Up to 10 email addresses or active user ids, told when an escalation step reaches nobody and copied on every critical alert. Anything else is refused. |
| **Storm control: alerts per department** <!--f:settings_endpoint_agent.php#storm_client_max--> | 100 per 10 minutes | Most alerts one department may open in 10 minutes; the rest wait and one summary alert says so. 0 turns the limit off. [Details](#storm-control). |
| **Storm control: alerts in total** <!--f:settings_endpoint_agent.php#storm_global_max--> | 500 per 10 minutes | The same limit across all departments. |

The tab also holds the **Signing key** card (**Rotate signing key**) and the **Enrollment tokens** card (**Create**, **Revoke**, with Department, Location id, Update ring, Hours, Uses and Label, the same fields as in the Agent updates installer, plus the tick box **Managed by another RMM**, off by default; see [Overview and Agent updates](08-endpoints-and-rmm-a.md#agent-updates-tab-programs-installers-and-rollouts) and [Managed by another RMM](08-endpoints-and-rmm-a.md#managed-by-another-rmm)). The department chooser in these forms is a selection list, not a setting.

#### Execution policy (Execution control page)

The approval policy for scripts is not on the Endpoint agent page: it is on **Managed devices > Automation > Execution control**, card **Execution policy (instance default)**, and only administrators see it. The same page holds the emergency stop (**Suspend script execution**). The fields are built outside the field scan, so they carry `x` markers.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Enforce the approval chain for System scripts** <!--x:rmm_exec_control.php#exec_approval_enforcement--> | Off | While on, every System script run by a technician needs a second technician and then a final approval, and an administrator's run needs one other final approver. Runs through Tactical RMM and by automations cannot follow the chain and are refused. Turning it off is immediate and audited; requests already asked keep their chain. Nothing changes for existing runs until you turn it on. [Details](#approval-chain-and-suspension). |
| **Restricted context** <!--x:rmm_exec_control.php#restricted_approval--> | One person: the requester needs the run permission | How a run in the Restricted context is approved: **One person: the requester needs the run permission**, **A second person must approve** or **The full chain: a second person, then a final approver**. |
| **Current User context** <!--x:rmm_exec_control.php#current_user_approval--> | One person: the requester needs the run permission | The same three choices for the Current User context. |
| **An administrator may approve his own request** <!--x:rmm_exec_control.php#allow_admin_self_approval--> | Off | Only for automation that runs as an administrator identity; self-approvals are recorded in the audit as **Self-approved (administrator)**. |
| **Suspend script execution for** and **Reason** <!--x:rmm_exec_control.php#suspend--> | Nothing suspended | Stops new script jobs for a device, department, site, group or the whole instance and cancels queued ones; the reason (required) goes to the audit trail. Needs the role module **RMM execution control** at Modify; a group or the instance needs access to every department, and the instance also an administrator. **Resume** also needs a reason. |

Two role modules belong to this: **RMM final approval** (the last approver of a System run; administrators always may) and **RMM execution control** (Read: the execution audit; Modify: also suspend and resume), described in [Users, roles and security (part B)](04-users-roles-and-security-b.md). Without the chain switch the approval flow is exactly as before.

#### Approval chain and suspension

- **What it affects:** who must agree before a script runs on devices, and whether any script may run at all.
- **Default:** chain off; Restricted and Current User need one person; nothing suspended.
- **Example:** turn the chain on after emptying the Approvals queue and giving **RMM final approval** to two senior technicians: a technician's System run then waits for a second technician and one of them.
- **If set badly:** with the chain on and nobody holding **RMM final approval**, only administrators can finish a run. A suspension with a vague reason is hard to review later, and a suspension of the whole instance stops every script, schedule and automation action until someone resumes it.
- **See also:** [Policies, scripts, schedules and checks](../52-rmm-policies-scripts-schedules-and-checks.md#execution-control-and-execution-audit).

#### Signing key and CA certificate

- **What it affects:** every job and update is signed with this instance's key, and agents trust the public key they received at enrollment.
- **Default:** a key is created the first time the module is switched on; the private half is stored encrypted.
- **Example:** after **Rotate signing key**, every enrolled device must re-enroll before it accepts jobs or updates again.
- **If set badly:** rotating casually stops all remote actions and updates fleet-wide. A wrong CA certificate in installers means agents cannot trust the server.
- **See also:** [Manage tokens and the signing key](../56-administration-endpoint-agent.md#manage-tokens-and-the-signing-key).

#### Approvals and bulk limits

- **What it affects:** how many devices one person can hit with a script, and when a second person must agree.
- **Default:** no bulk threshold; 1,000 devices in one run; requests expire after 48 hours.
- **Example:** with a threshold of 50, a script run on 60 devices waits for another administrator (or a level 3 technician, if allowed) to approve it.
- **If set badly:** threshold 0 means a single person can run any script on up to 1,000 devices without a second pair of eyes.
- **See also:** [Policies, scripts, schedules and checks](../52-rmm-policies-scripts-schedules-and-checks.md).

#### Storm control

- **What it affects:** how many alerts, and so tickets and emails, a bad hour can create.
- **Default:** 100 per department and 500 in total per 10 minutes.
- **Example:** a network outage at one site makes 300 devices fail checks; with 100 allowed, the first 100 alert, the rest wait and one summary alert says so.
- **If set badly:** 0 removes the safety net and an outage can flood the service desk. Too low a value hides real, separate problems behind the summary alert.
- **See also:** [Managed devices: overview and alerts](../50-managed-devices-overview-and-alerts.md).

## Integration sync watch (Backups page)

**Where:** Administration → Maintenance → **Backups**, card **Integration sync watch** (also reachable from the Entra status page by **Sync watch**). **Permission:** administrators only. **Turn on:** nothing; it watches every enabled RMM, Intune, UniFi and ManageEngine MDM integration and the scheduled Entra syncs.

![The Integration sync watch card](../images/reference/endpoints/11-sync-watch.png)

*Figure 11: Integration sync watch. Each row shows its state (healthy, failing, stale, dormant or muted), last run, expected interval and the **Mute**, **Forget history** and **Expected interval** controls.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Expected interval** number box <!--f:sync_watch_panel.php#sw_interval--> | Blank: inferred from its runs or the integration's own schedule | How often this integration should run (1 to 9999). Declare it for syncs run by an external script. A run later than three times this is **stale**. Blank removes the override. |
| **Unit** <!--f:sync_watch_panel.php#sw_unit--> | Minutes | **min**, **hours** or **days** for the interval box. |
| **Note** <!--f:sync_watch_panel.php#sw_note--> | Empty | Up to 255 characters shown next to the row, such as "external script". |

**Mute** silences a noisy integration and **Forget history** ignores every run so far; nothing is deleted. A problem is mailed at most once every 24 hours and a recovery once. A run of preview (dry run) never counts. The thresholds (runs in error before it counts as failing, days before it counts as dormant) come from the recovery alert settings on the same page, see [Backups, updates, jobs and server maintenance: settings reference](10-operations-and-maintenance.md).

## Not verified, and links for other chapters

- Release publishing from GitHub, build hosts, MeshCentral sessions, PostgreSQL data store and external metric store need outside services and are not verified live in the demo.
- No on-screen button for clearing a device's skipped (failed) update versions was found; the server action `clear_update_failures` and the re-publish behaviour are confirmed in code.
- Other chapters could link here for: the rollout rules ([Agent updates and rings](08-endpoints-and-rmm-a.md#agent-updates-and-rings-the-rollout-percentage)), live installs and the timing settings.
