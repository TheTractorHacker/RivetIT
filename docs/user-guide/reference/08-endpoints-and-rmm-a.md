# Endpoints and RMM: settings reference (part 1 of 2)

This chapter lists every setting on **Administration → Settings → Endpoint agent**, the control room of the built-in RivetIT agent and the whole **Managed devices** area, plus the small **Integration sync watch** card on the Backups page that watches RMM, Intune and UniFi syncs. The task-by-task story is in the guide pages [Managed devices: overview and alerts](../50-managed-devices-overview-and-alerts.md), [Installing the agent and the Agent Fleet](../51-endpoint-agent-installing-and-fleet.md), [Policies, scripts, schedules and checks](../52-rmm-policies-scripts-schedules-and-checks.md), [Patching, software, logs and hypervisors](../53-patching-software-logs-and-hypervisors.md), [Remote access](../54-remote-access-meshcentral-and-rivetpanel.md), [Intune, MDM, UniFi, backups and third-party RMM](../55-intune-mdm-unifi-backups-and-third-party-rmm.md) and above all [Administration: Endpoint agent](../56-administration-endpoint-agent.md).

**How to read this chapter.** The Endpoint agent page is a set of nine tabs, and this chapter follows them in order. Each tab starts with a table that has one row per setting: label, the real default (taken from the code, not from what the form shows on a demo), and what it does. Settings that touch security, rollouts, live changes on devices, history retention or alerts also have a **detailed block** under the table, linked from the row. The whole page is for **administrators only** (technicians cannot open Administration, whatever their RMM role). Several controls look like settings but are really actions (Rotate, Revoke, Publish, Download installer); they are listed where they matter.

> **Careful.** Several switches here change what runs on every enrolled computer: **live installs** (patching and software), **file transfer**, the **remote tools** (a terminal on the device), **log collection** and **signing-key rotation**. All of them are off, or need an explicit confirmation, by default. Try them on one pilot device first. The pictures come from a demo with sample devices; no real agent, MeshCentral server or GitHub feed is attached, so anything that needs the outside world is marked **not verified live**.

Hosts, addresses, keys and device names in the examples are made up.

## Overview tab: service, timing and limits

**Where:** Administration → Settings → **Endpoint agent** → **Overview**. **Permission:** administrators only. **Turn on:** the **RMM module** card at the top of the tab (**Switch the RMM module on**, with an optional **Features when switching on** preset). Nothing else on the page does anything until the module is on.

![The Overview tab of the Endpoint agent page](../images/reference/endpoints/01-overview.png)

*Figure 1: The Overview tab: RMM module switch, Service and defaults, Operating systems, devices waiting for approval and the device list.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Features when switching on** <!--f:settings_endpoint_agent.php#feature_preset--> | Keep the current set | Shown only while the module is off. Picks which sub-features start on: Light (monitoring and updates), Standard (monitoring, metrics, jobs, remote, updates) or the legacy set (monitoring, metrics, jobs, updates; remote follows MeshCentral). Change the choice later with the individual switches on the other tabs. |
| **Turn on the endpoint agent service (off by default)** <!--f:settings_endpoint_agent.php#enabled--> | Off | The same master switch as the RMM module card, repeated in **Service and defaults**. The first time it is on, an instance signing key is created. [Details](#service-url-and-the-master-switch). |
| **Service URL agents connect to** <!--f:settings_endpoint_agent.php#service_url--> | Empty | The public https address printed into every installer and command. [Details](#service-url-and-the-master-switch). |
| **Check-in interval (s)** <!--f:settings_endpoint_agent.php#check_in_interval_s--> | 300 | How often an agent reports in. Valid 60 to 3600. [Details](#check-in-collect-offline-and-stale-timings). |
| **Collect interval (s)** <!--f:settings_endpoint_agent.php#collect_interval_s--> | 60 | How often an agent takes a measurement between check-ins. Valid 30 to 3600. [Details](#check-in-collect-offline-and-stale-timings). |
| **Offline after (s)** <!--f:settings_endpoint_agent.php#offline_after_s--> | 900 | Silence that turns a device **Offline**. Valid 60 to 86400. [Details](#check-in-collect-offline-and-stale-timings). |
| **Stale after (s)** <!--f:settings_endpoint_agent.php#stale_after_s--> | 604800 (7 days) | Silence that turns a device **Stale** (probably gone). Valid 3600 to 31536000. [Details](#check-in-collect-offline-and-stale-timings). |
| **Failures before an alert** <!--f:settings_endpoint_agent.php#failure_debounce--> | 3 | Bad results in a row before a check raises an alert, so one blip is not an alert. Valid 1 to 20. |
| **Successes before it recovers** <!--f:settings_endpoint_agent.php#recovery_debounce--> | 2 | Good results in a row before an open alert closes. Valid 1 to 20. |
| **Check-in retention (days)** <!--f:settings_endpoint_agent.php#retention_days--> | 30 | How long raw check-in and metric samples are kept. Valid 1 to 400. Raise it for longer trend charts; it grows the database. |
| **Job history retention (days)** <!--f:settings_endpoint_agent.php#job_retention_days--> | 180 | How long finished jobs and their output stay visible. Valid 1 to 3650. Raise it if auditors ask what was run on a device. |
| **Job output limit (bytes)** <!--f:settings_endpoint_agent.php#job_output_max_bytes--> | 65536 | Largest output kept per job; the rest is cut. Valid 1024 to 200000. |
| **Default job timeout (s)** <!--f:settings_endpoint_agent.php#job_default_timeout_s--> | 300 | How long a job may run when its author gave no time. Valid 5 to 3600. [Details](#job-timing-and-attempts). |
| **Maximum job timeout (s)** <!--f:settings_endpoint_agent.php#job_max_timeout_s--> | 3600 | The ceiling for any job, even when a script asks for more. Valid 30 to 86400. [Details](#job-timing-and-attempts). |
| **Job expires if not started (s)** <!--f:settings_endpoint_agent.php#job_expiry_s--> | 3600 | A job a device has not picked up in this time is dropped (a laptop that stays off). Valid 60 to 604800. [Details](#job-timing-and-attempts). |
| **Acknowledgement wait (s)** <!--f:settings_endpoint_agent.php#job_ack_timeout_s--> | 120 | How long the server waits for a device to confirm it received a job before offering it again. Valid 30 to 3600. |
| **Attempts (harmless jobs)** <!--f:settings_endpoint_agent.php#job_max_attempts--> | 3 | Delivery attempts for jobs that are safe to repeat. Risky jobs (stopping a service, file send) are never retried. Valid 1 to 10. |
| **Longest enrollment token life (h)** <!--f:settings_endpoint_agent.php#enroll_max_ttl_h--> | 72 | Cap on how long any enrollment token or stamped installer may live; the Hours boxes elsewhere cannot exceed it. Valid 1 to 720. [Details](#enrollment-tokens-and-how-unknown-machines-are-handled). |
| **A device that matches no asset** <!--f:settings_endpoint_agent.php#unmatched_policy--> | Wait for an administrator to approve it | Choose **Wait for an administrator to approve it (recommended)** or **Create a new asset automatically**. [Details](#enrollment-tokens-and-how-unknown-machines-are-handled). |
| **Allow Linux devices to enroll** <!--f:settings_endpoint_agent.php#allow_linux--> | On | Off stops only new Linux devices from enrolling (the server answers "device.os is invalid"); enrolled Linux devices keep working. Windows always may. Saved by its own **Save** button in **Operating systems**. (The file-transfer card on the Remote tab has a second box with the same field name, the Linux folder list.) |

The **Waiting for approval** and **Devices** cards below the settings hold actions only: **Link to the chosen asset**, **Create a new asset**, **Reject**, **Clear failed updates** (shown only for a device with a failed agent update), **Rotate**, **Revoke**, **Retire** and **Allow re-enroll** (the box **Link to asset** next to them is a search list, not a setting). They are explained in [Installing the agent and the Agent Fleet](../51-endpoint-agent-installing-and-fleet.md).

**Note.** The number boxes in this form allow some values the server then raises: the browser accepts a check-in interval down to 30 and a collect interval down to 10, but the server clamps them to 60 and 30. Typed values outside a range are saved as the nearest valid value, not refused (code: `RmmSettings::update()` in rivet-core).

#### Service URL and the master switch

- **What it affects:** the address every agent connects to, which is baked into installers, deployment commands and Intune or Group Policy packages. The master switch turns the whole module on or off: while it is off the menus and device pages are hidden and the agent service answers `503 module_disabled`.
- **Default:** switch off, URL empty. The placeholder shows this server's own address.
- **Example:** `https://rivetit.example.com` (example data). The URL must be `https://`, have a host name and no user name or password; at most 500 characters.
- **If set badly:** a wrong or unreachable URL means installed agents cannot reach the server, and changing it later does not fix agents that already hold the old address. Switching the module off loses nothing: agents keep their credential, back off to about one attempt an hour and resume when it is switched on again. The Add device page warns "The service URL is not an https:// address" until it is fixed.
- **See also:** [Switch the module on for the first time](../56-administration-endpoint-agent.md#switch-the-module-on-for-the-first-time).

#### Check-in, collect, offline and stale timings

- **What it affects:** how fast problems are noticed and how heavy the load is. Check-ins per second are roughly devices divided by the check-in interval, and each check-in carries the samples taken at the collect interval.
- **Default:** check-in 300 s, collect 60 s, offline 900 s (three missed check-ins), stale 7 days.
- **Example:** with 2,000 devices, moving the check-in interval from 300 to 600 s halves the check-in rate. Keep **Offline after** at least twice the check-in interval.
- **If set badly:** an offline limit shorter than the check-in interval makes healthy devices flap to Offline and raises false alerts. A very short check-in interval multiplies server load; the **Performance and capacity** panel on the Agent Fleet page suggests values. A policy can override the intervals for a group of devices.
- **See also:** [Set timing and limits](../56-administration-endpoint-agent.md#set-timing-and-limits), the scale settings on the [Inventory and logs tab](08-endpoints-and-rmm-b.md#inventory-and-logs-tab-software-changes-logs-and-scale).

#### Job timing and attempts

- **What it affects:** every script, remote action and maintenance job sent to a device.
- **Default:** timeout 300 s (ceiling 3600 s), expires if not started after 3600 s, acknowledgement 120 s, 3 attempts.
- **Example:** a long disk clean-up script needs a timeout above 300 s, and the ceiling must be at least as large.
- **If set badly:** a job that expires before a laptop wakes up is silently dropped; the history shows it as expired. Never raise the attempts expecting risky jobs to repeat: those are sent once.
- **See also:** [Policies, scripts, schedules and checks](../52-rmm-policies-scripts-schedules-and-checks.md).

#### Enrollment tokens and how unknown machines are handled

- **What it affects:** who can enroll and where a new computer lands. A token is tied to one department, and a hostname match alone never links a device to an existing asset; ambiguous matches always wait for a person.
- **Default:** devices wait for approval; tokens live at most 72 hours.
- **Example:** with **Create a new asset automatically**, a stamped installer for the Engineering department makes a laptop asset for each machine on first check-in, with no one approving it.
- **If set badly:** automatic creation lets anyone holding a token add assets, so use it only with short tokens and small use counts. A very long token life leaves a credential in scripts and tickets that works for weeks.
- **See also:** [Approve or reject a new device](../51-endpoint-agent-installing-and-fleet.md#approve-or-reject-a-new-device).

## Agent updates tab: programs, installers and rollouts

**Where:** Administration → Settings → **Endpoint agent** → **Agent updates**. **Permission:** administrators only. **Turn on:** the module switch on the Overview tab. Hosted downloads and installers also need an https **Service URL**.

![The Agent updates tab](../images/reference/endpoints/02-agent-updates.png)

*Figure 2: The Agent updates tab. From the top: GitHub releases and build, Agent binaries (drop zone, one card per version, Linux files), MSI template, the per-department installer and Agent updates and rings.*

The tab has seven cards. **Agent updates** (Check for updates, repository and trust box) and **Build a new version** (GitHub token, build hosts) read the public release list or start a build; neither can run in a sandbox, so they are **not verified live** here and are described in [Administration: Endpoint agent](../56-administration-endpoint-agent.md#publish-the-agent-programs). The rows below cover the forms that save settings.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Drag the .exe file(s) here, or choose files** <!--f:settings_endpoint_agent.php#agent_binaries[]--> | None | Publish the agent: drop the x64 and ARM64 `.exe` together (up to four files). The architecture is read from the file; the server checks the file header and that it is not already an installer. |
| **Version (blank: from the file name)** <!--f:settings_endpoint_agent.php#version--> | From the file name | Version of the published file, such as `1.2.0` (digits, optional `-rc` style suffix). The same field name is used in the single-file upload, the MSI template, Linux files and the manual release form; there it is required. |
| **Use for new installers (make current)** <!--f:settings_endpoint_agent.php#activate--> | Ticked | Makes this file the one new installers are built from. It does not update enrolled agents; that is the next row. Also used by the single upload, MSI and Linux forms. |
| **Also offer as an update** <!--f:settings_endpoint_agent.php#release_ring--> | No | **No**, **Pilot ring** or **Stable ring**. Choosing a ring publishes a release row for enrolled agents at **10 percent** (the drop zone has no percent box). [Details](#agent-updates-and-rings-the-rollout-percentage). The same field name is the ring list on each version card, in the per-build table and in the Linux files form. |
| **Version cards** (Agent binaries) | One per version | Below the drop zone, one card per version instead of one row per file. A fleet line above them counts enrolled devices per agent version (retired and revoked devices excluded). Each card shows a state badge (**Current**, **Available** or **Inactive**), one chip per build (Windows or Linux, x64 or arm64, with its size and a tick on the current build), and these whole-version buttons: **Make current** (only when not every active build is current), a ring drop-down with a rollout box, **Offer as update**, **Deactivate** (asks first; the files are kept) and **Reactivate** (for inactive builds). The SHA-256 and upload time of each build sit under **SHA-256 and upload time**. The newest versions up to the current one and the one before it are shown; the rest are folded under **Older versions**. |
| **Ring** and **Rollout %** on a version card (`release_ring`, `rollout_pct`) | pilot, 10 | The ring drop-down offers **pilot** and **stable** and has no empty choice, unlike **Also offer as an update** in the drop zone. **Offer as update** publishes every active build of that version to the chosen ring at the percentage in the box. |
| **Advanced: per build** | Closed | A table (Version, Platform, Size, SHA-256, Uploaded, State) with the same Make current, ring, rollout, Offer as update, Deactivate and Reactivate buttons for one file, for example one bad arm64 build. |
| **Agent executable (.exe)** <!--f:settings_endpoint_agent.php#agent_binary--> | None | The **Advanced** single-file upload: one `.exe` with an explicit architecture and rollout. |
| **Architecture** <!--f:settings_endpoint_agent.php#arch--> | Windows x64 (amd64) | Architecture of an upload (x64 or ARM64) and of the per-department installer. A device only gets releases built for its own architecture. |
| **Rollout %** <!--f:settings_endpoint_agent.php#rollout_pct--> | 10 | Share of the ring offered the release, 0 to 100. **This is a fixed per-device bucket, not a ring.** [Details](#agent-updates-and-rings-the-rollout-percentage). The same field is in the Offer-as-update row of each version card and per-build row (10), the manual release form (10), the Linux files form (100) and the release table (the stored value). |
| **MSI template (.msi)** <!--f:settings_endpoint_agent.php#msi_template--> | None | The Windows Installer package that MSI installers are stamped from, for Intune or Group Policy. Only x64 is built; the MSI is unsigned, so SmartScreen may warn. |
| **Format** <!--f:settings_endpoint_agent.php#format--> | Installer (.exe) | In the per-department installer: **Installer (.exe)** or **MSI (.msi)**. MSI is available only when a current MSI template exists for the chosen architecture. |
| **Location** <!--f:settings_endpoint_agent.php#location_id--> | 0 (none) | Numeric id of the location the installer or token puts new devices in. 0 means no location. Same field in the token form (**Location id**). |
| **Update ring** <!--f:settings_endpoint_agent.php#ring--> | stable | Ring for devices enrolled by this installer or token: **stable** or **pilot**. A pilot device is eligible for pilot and stable releases. [Details](#agent-updates-and-rings-the-rollout-percentage). The same field is in the token form and in the manual release form (**Ring**, default stable). |
| **Hours** <!--f:settings_endpoint_agent.php#ttl_hours--> | 72 in the installer card, 24 in the token form | Life of the token inside the installer or the token itself. Cannot exceed **Longest enrollment token life**. |
| **Max uses** <!--f:settings_endpoint_agent.php#max_uses--> | 25 in the installer card, 1 in the token form (**Uses**) | How many machines may enroll with the token, 1 to 5000. Use a small number when the installer sits on a share every user can read. |
| **Label** <!--f:settings_endpoint_agent.php#label--> | Empty | Free text (up to 100 characters) shown in the token list so you know what a token was for, such as "Plant 1 reception PCs". |
| **Also install the MeshCentral agent (after the device is approved)** <!--f:settings_endpoint_agent.php#install_mesh_agent--> | Off | Ticked: once the device is linked and approved, RivetIT pushes the MeshCentral agent from your own Mesh server. The installer itself carries nothing of Mesh, and a Mesh failure never breaks the RivetIT install. Shown only when the Mesh install settings are ready. |
| **Managed by another RMM** <!--x:settings_endpoint_agent.php#managed_externally--> | Off | In the per-department installer card (and, with the same label, in the **Add device** page and the **Enrollment tokens** form on the Security and policy tab): the computers this installer or token enrolls are already looked after by another RMM or patch tool. RivetIT still monitors them and collects inventory, but runs no scheduled scripts, installs no patches and deploys no software on them; devices start with automation off. You can change it per computer later (device page, **Automation** card) or for many with the bulk action on **RMM Assets**. Ticking the Mesh box still installs the Mesh agent. [Details](#managed-by-another-rmm). |
| **Package URL (https)** <!--f:settings_endpoint_agent.php#url--> | Empty | Manual release (legacy form): where enrolled agents download a package you host elsewhere. Must be https; the host is checked against the service URL. |
| **SHA-256 of the package** <!--f:settings_endpoint_agent.php#sha256--> | Empty | The checksum agents verify before installing a manually hosted package. A wrong value makes every update fail verification. |
| **Min version** <!--f:settings_endpoint_agent.php#min_version--> | 0.0.0 | The oldest agent version allowed to jump straight to this release; older ones need an intermediate release first. [Details](#agent-updates-and-rings-the-rollout-percentage). |

The release table under the form has, per release, a **Rollout** box, an **Active** tick and **Save**. Only these two values can be edited later; change the ring by publishing the same version again to the other ring (a release is unique by version, ring, architecture and operating system).

![The Agent updates and rings table](../images/reference/endpoints/03-releases-table.png)

*Figure 3: The release table. (1) the ring a release belongs to, (2) its rollout percentage. The demo shows two hosted 1.4.0 releases at 100 percent.*

#### Agent updates and rings: the rollout percentage

This is the setting administrators most often misread. A release has a ring (**1** in Figure 3) and a **Rollout %** (**2**). They do different jobs.

- **What it affects:** which enrolled devices are offered a new agent version at their next check-in. Code: `UpdateService::inRollout()` and `offeredRelease()` in rivet-core, `src/Rmm/Update/UpdateService.php`.
- **How the percentage works:** each device falls into a fixed bucket from 0 to 99, worked out from the device id and the release version: `crc32(device_id . '|' . version) % 100`. The device is inside the rollout when its bucket is **below** the percentage. 0 offers nobody and 100 offers everybody. The bucket never changes for a given device and version, so raising the percentage **only ever adds devices**, and lowering it removes the ones with the highest buckets.
- **What the ring does:** only eligibility. A device on the **pilot** ring can see pilot **and** stable releases; a device on the **stable** ring sees stable releases only. The ring does **not** move a device into the rollout, and the percentage is **not a share of the ring**.
- **Worked example (example data).** A test device with id 4 sits on the pilot ring. You publish version 0.9.7 to the **pilot** ring at the form default of **10 percent**. Device 4's bucket for `4|0.9.7` is 98, which is not below 10, so it gets **nothing** and keeps its old version. Roughly nine in ten pilot devices are in the same position. (Devices 3 and 5 have buckets 8 and 2 for this version and are offered it. Devices 1, 2, 6 and 7 have buckets 17, 28, 67 and 27.) To update device 4, set the release's **Rollout %** to **100** in the table and press **Save**, or raise it to 99 or more so that bucket 98 is covered. At its next check-in (the release list is cached for at most the 15-second read cache) device 4 is offered 0.9.7.
- **Other rules from the same function:**
  - A device is **never offered the same or an older version** than it runs.
  - A device below the release's **Min version** is skipped: an intermediate release must come first.
  - A version the device earlier reported as **failed** or **rolled_back** is skipped for that device until the skip list is cleared. Publishing or re-offering that version again clears it for devices of that operating system. For one device, use **Clear failed updates** in the **Devices** card on the Overview tab: a device with a failed version shows a red line under its agent version ("Update to 1.4.1 failed", with the reason when the agent reported one) and this button next to Rotate, Revoke and Retire. It asks for confirmation, and the device is offered the version again at its next check-in if its ring and the rollout allow it. The button is hidden for revoked and retired devices. The button is not exercised in the demo, which has no failed update (not verified live).
  - A release is for **one operating system and one architecture**; a Windows x64 release never reaches ARM64 or Linux devices.
  - Among all releases that pass, the **highest version** wins. A release with **Active** unticked is not offered at all.
  - The ring can also come from the device's policy, which then overrides the ring set at enrollment.
- **Defaults for new releases:** the drop-zone Publish, the Advanced single upload, the per-binary **Offer as update** row and the manual **Publish release** form all default to **10 percent**, which is why a first release to a pilot ring reaches only a few devices. The sliders in the GitHub release and Build cards default to **100** (the helper `rivetAgentFeedOptions()` in `includes/rmm_agent_feed.php`).
- **If set badly:** leaving a pilot release at 10 percent and then wondering why the test device never updates is the usual mistake. Going straight to 100 percent on the stable ring updates every device at once, including ones with the broken agent you meant to test.
- **See also:** [Publish the agent programs](../56-administration-endpoint-agent.md#publish-the-agent-programs), [Agent fleet](../51-endpoint-agent-installing-and-fleet.md), [Agent updates: how they work and how to roll one out](../57-agent-updates-how-they-work.md).

#### Managed by another RMM

- **What it affects:** whether RivetIT's own automation (scheduled scripts, scheduled patch installs and software deployment) may act on a device. Monitoring, inventory, patch scanning and compliance, and a script or patch install that a technician starts on purpose are not affected.
- **Default:** off, so a new device is fully managed by RivetIT.
- **Example:** a customer department already runs a third-party patch agent: build its installer with the box ticked, so RivetIT watches the computers without installing patches that the other tool also installs.
- **If set badly:** left off on a computer that another tool patches, two tools may install updates and restart the machine at different times. Ticked by mistake, patch installs and scheduled scripts silently stop on those machines; clear it per device or with the **Clear managed by another RMM** bulk action on **RMM Assets**.
- **See also:** [Add device](../51-endpoint-agent-installing-and-fleet.md#add-device).

## Checks tab: what every agent watches

**Where:** Administration → Settings → **Endpoint agent** → **Checks**. **Permission:** administrators only. **Turn on:** module switch. The checks are signed with this instance's key and sent to every agent (a policy can add or change checks per group).

![The Checks tab](../images/reference/endpoints/04-checks.png)

*Figure 4: The Checks tab with the plain-language options and **Clean up checks that no longer apply**.*

The tab is a form with one **Save settings** button. Its fields are named `cs[...]` and are built into the check list on the server (they are not part of the field scan). Start from **Recommended**, **Light**, **Strict** or **Restore defaults**, then adjust.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Low disk space** and **Warn me when less than this is free** | On, 15% free | Warns when a disk (C: only) runs low and turns critical at half that free space. Choices 5, 10, 15 or 20 percent. |
| **Waiting for a restart** | On | Warns when a device finished installing something and still needs a restart; stays a warning until it restarts. |
| **Important services stopped** | Event Log, Windows Update, Defender and Windows Time on (Windows); none on Linux | Raises an alert when a ticked service is not running. A check ticked for one operating system is only sent to devices of that system. |
| **Add another service** and **A new service runs on** | Empty, Windows | One short service name per line; sent only to the operating system you pick. |
| **How often to check** | Every 15 minutes | 5, 15, 30 or 60 minutes, or built-in timing. Shorter shows problems sooner; longer is lighter on devices and server. |
| **Run my own scripts** (name, **Give up after** 10, 30 or 60 s, commands) | Off | Advanced: your own PowerShell or shell check. It runs on every device, so test it on one. |
| **Clean up checks that no longer apply** | Action | Removes checks a device is no longer given (for example Linux services once given to a Windows PC) and closes their open alerts without creating tickets. Safe to press again. |

Colour and wording of alerts, thresholds and flap detection are in the policy and alert pages, see [Policies, scripts, schedules and checks](../52-rmm-policies-scripts-schedules-and-checks.md).

## Remote and Mesh tab: remote tools, file transfer and MeshCentral

**Where:** Administration → Settings → **Endpoint agent** → **Remote and Mesh**. **Permission:** administrators only to change anything here; technicians need **RMM remote connect** (and for the tools RMM scripts level 3) to use the result. **Turn on:** each card has its own switch; all are off until set. See [Remote access](../54-remote-access-meshcentral-and-rivetpanel.md).

![The Remote and Mesh tab](../images/reference/endpoints/05-remote-and-mesh.png)

*Figure 5: Remote tools, Rivet Console, File transfer and the MeshCentral card.*

The first three cards (remote tools, Rivet Console and file transfer) and the Mesh install settings are built outside the field scan; they are listed without markers or with `x` markers the checker ignores. The MeshCentral connection card has the marked rows.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Allow the remote tools (services, processes, terminal and files)** | Off | A technician can list and restart services, end processes and open a terminal or file view. A terminal is a shell on the device. Risky actions ask for confirmation, are never retried and are audited. [Details](#remote-tools-file-transfer-and-the-never-transferable-list). |
| **Level 3 script users with remote access may use the remote tools** | Off | Lets technicians with RMM scripts level 3 and RMM remote connect use the tools too. Administrators always can. Uploading a file to a device stays administrator-only. |
| **Offer the Rivet Console on the Connect button** <!--x:settings_endpoint_agent.php#remote_console--> | Off | The Rivet Console is an optional Windows app (opened by a `rivetconsole://` link) that starts a MeshCentral session from the **Connect** button without a second sign-in. On: **Connect** on **RMM Assets**, the asset page and the device page opens the Console with a single-use link (valid 60 seconds) and offers **Download Rivet Console**, **Open in browser instead** and **Try again**. Off: nothing about the Console is shown or sent and Connect opens the MeshCentral tab as before. It adds no permission: who may connect, the department limits and the audit log are the same as for the MeshCentral launch. [Details](#rivet-console). |
| **Public address of this site** <!--x:settings_endpoint_agent.php#console_public_url--> | Empty | The https address that technicians' PCs can reach this site at, with no path or user name (for example `https://rmm.example.com`). The Console redeems its single-use link there, so the address is never taken from the request. While the switch is on and this is empty, launches are refused and the card shows a warning. Validated, saved and audited by RivetCore. |
| **Download link** <!--x:settings_endpoint_agent.php#console_download_url--> | Empty (the project's releases page) | Where **Download Rivet Console** points. https only, at most 255 characters, no user name, query or fragment, and nothing shaped like a launch code. Leave it empty for the default releases page. Saved with **Save Rivet Console settings**; a refused form changes nothing. |
| **Allow file transfer**, **I understand, and my security policy permits file transfer** | Off | Copies one file from a device to the server, or from the server to a device. The risk box must be ticked to switch it on. [Details](#remote-tools-file-transfer-and-the-never-transferable-list). |
| **Folders that may be used** (**Windows devices**, **Linux devices**) | Empty: nothing allowed | One full path per line, at most 10 per platform, at least two levels deep (a whole drive, `/etc`, `/root` and `/home` are refused). |
| **Largest file**, **Keep a transfer for**, **Space for stored transfers** | 50 MB, 24 hours, 1 GB | Limits for a file (1 KB to 512 MB), how long the stored copy lives (10 minutes to 7 days) and the disk budget (1 MB to 100 GB). A transfer that would not fit is refused. |
| **Enable remote sessions through MeshCentral** <!--f:settings_endpoint_agent.php#mesh_enabled--> | Off | Lets technicians open a one-click remote session from the device or asset page. Also switches the `remote` feature on. [Details](#meshcentral-connection-and-login-key). |
| **MeshCentral address** <!--f:settings_endpoint_agent.php#mesh_url--> | Empty | The https address of your own MeshCentral server, such as `https://mesh.example.com` (example). |
| **Domain** <!--f:settings_endpoint_agent.php#mesh_domain--> | Empty (default domain) | MeshCentral domain name, only when you use a non-default domain. Maximum 100 characters. |
| **MeshCentral account** <!--f:settings_endpoint_agent.php#mesh_account_template--> | rivetit-support | Name of the limited MeshCentral account the login token is for. `{username}` or `{user_id}` gives one account per technician (the demo uses `rivetit-{user_id}`). |
| **Session policy** <!--f:settings_endpoint_agent.php#mesh_policy--> | Unattended | **Unattended**, **Attended (user consent)** or **Both**. The consent prompt itself is enforced by the MeshCentral device group, not by RivetIT. |
| **Login token key** <!--f:settings_endpoint_agent.php#mesh_login_key--> | Not set (write-only) | The key printed by `meshcentral --loginTokenKey`; stored encrypted and never shown again. Leave empty to keep the stored one. [Details](#meshcentral-connection-and-login-key). |
| **Token lifetime (s)** <!--f:settings_endpoint_agent.php#mesh_token_ttl_s--> | 300 | Valid 60 to 3600. Informational: MeshCentral applies its own login token timeout. |
| **Hide MeshCentral interface elements**, **Hide for Terminal and Files** | 31, same as desktop | MeshCentral's hide bitmask (0 to 255): 31 shows only the remote screen; 0 shows the full MeshCentral page. |
| **Device group id (meshid)**, **Server certificate pin** | Empty | For installing the Mesh agent with the RivetIT agent: the 64-character group id (hidden until you press the eye) and an optional SHA-256 or SHA-384 pin, needed only for a private CA or self-signed certificate. A public certificate such as Let's Encrypt must **not** be pinned. |
| **Let the agent's node replace a node I mapped by hand**, agent ids, install arguments | Off, empty, empty | Advanced Mesh install tuning. A node mapped to another live device is never moved. |

#### Remote tools, file transfer and the never-transferable list

- **What it affects:** these are the only parts of RivetIT that act inside a device or move files in and out of it.
- **Default:** all off, no folder allowed.
- **Example (example data):** allow `D:\Shared\Imports` on Windows and `/srv/shared` on Linux; leave everything else closed. Passwords databases (`*.kdbx`), private keys, `.ssh`, `/etc/shadow`, `ntds.dit`, page and hibernation files can never be transferred, even inside an allowed folder.
- **If set badly:** an allowed folder is a door: anything inside it can leave the device, including files with customer or personal data, and a file sent to a device can be a program. File transfer needs the risk acknowledgement for that reason. Stopping a service or ending a process can interrupt the person using the computer.
- **See also:** [Remote access](../54-remote-access-meshcentral-and-rivetpanel.md).

#### Rivet Console

- **What it affects:** how the **Connect** button starts a remote session for every technician. It needs the Console app installed on each technician's PC; the stock MeshCentral launch stays available and turning the switch off restores today's behaviour for everyone. MeshCentral accounts, device groups and rights are still made in MeshCentral by an operator; RivetIT does not create them.
- **Default:** off, no public address, default download link.
- **Example:** public address `https://rmm.example.com` (example), switch on; a technician without the app presses **Connect**, sees the **Download Rivet Console** link, installs it and presses **Try again**.
- **If set badly:** switched on without a public address, every launch is refused. A public address the technicians' PCs cannot reach makes the Console fail to redeem its link (use **Open in browser instead**). Not verified here: the demo has no Console client and no MeshCentral server, so this card was read from the code and its saved text only.
- **See also:** [Remote access: MeshCentral and RivetPanel](../54-remote-access-meshcentral-and-rivetpanel.md), `docs/CONSOLE_CONNECT.md`.

#### MeshCentral connection and login key

- **What it affects:** every remote session. RivetIT signs a one-click login token for one limited MeshCentral account at the moment of the click; no shared administrator credential is stored.
- **Default:** off, with an account name of `rivetit-support` and a 300 second lifetime.
- **Example:** address `https://mesh.example.com`, account `rivetit-{user_id}` gives each technician their own audit trail in MeshCentral.
- **If set badly:** a wrong key or address makes **Save and test connection** fail and every remote button error out. Treat the login key and the device group id like invitation keys.
- **See also:** [Remote access: MeshCentral and RivetPanel](../54-remote-access-meshcentral-and-rivetpanel.md).

The remaining tabs (Inventory and logs, Patching, Software deployment, Hypervisors, Security and policy) and the Integration sync watch card continue in [part 2](08-endpoints-and-rmm-b.md).
