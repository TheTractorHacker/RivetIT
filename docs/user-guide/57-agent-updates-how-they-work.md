# Agent updates: how they work and how to roll one out

The endpoint agent updates itself. At each check-in the server may offer a device one newer build; the agent downloads it, checks it, swaps it in and restarts. This guide explains where a build comes from, which devices are offered it and why, how to roll it out in safe steps, what happens when an update fails, and how to find out why one device is not getting an update. It is written for administrators and for the technicians who read device pages.

| | |
|---|---|
| **Where to find it** | **Administration > Settings > Endpoint agent**, tab **Agent updates** (cards **Agent updates**, **Build a new version**, **Agent binaries** and **Agent updates and rings**). Policies are under **Managed devices > Automation > Policies**; a device's own page opens from the **Devices** table on the **Overview** tab. |
| **Who can use it** | Administrators only for the **Agent updates** tab, the signing key and enrollment tokens (the Administration area is closed to technicians). Offering, publishing, deactivating and saving releases and binaries reach every client, so an administrator whose access is limited to some departments gets a 403 "Agent binaries, releases and installer templates reach every client". Technicians with **RMM devices** (Read) can read a device's agent version, ring and last update result, and the **Agent update** line on the device page that says why the device is or is not offered the newest agent. **Push** from that line needs administrator rights. Policies and their assignments are managed by administrators. |
| **Turn it on** | **Switch the RMM module on** on the **Overview** tab (the Light and Standard presets include updates), and type an https **Service URL agents connect to** under **Service and defaults**. Without an https address a hosted build is never offered. |

> **Example data, not a live connection.** The screenshots come from a demo with sample devices. No real GitHub release feed or build host is attached, and the demo agent files are inert stand-ins.

## What it's for

- Get a new agent version onto Windows and Linux devices without visiting them.
- Try a version on a few pilot devices first, then widen it in steps.
- Stop a bad version quickly and understand why a device did or did not update.

## At a glance

- A build is a file for one operating system and one architecture. The server checks it and signs it. A device is only ever offered the build that fits it.
- Each device is on the **pilot** or the **stable** ring (stable is the default). The release has a ring and a **Rollout %**. The device must pass both, and a few more rules, to be offered the build.
- A reported failed update is remembered per device and that version is not offered to it again. Temporary problems are retried instead (see [Failed updates and recovery](#failed-updates-and-recovery)). Offering the same version again clears that memory for every device of the same operating system; **Clear failed updates** clears it for one device, and **Push** on the device page forces a version onto one device.
- Safe routine: one Windows and one Linux pilot device at 100 percent, then stable at 10 percent, then stable at 100 percent.
- Windows agent testing is thin and the files are not code-signed. Try a new Windows version on one machine you can reach first (see [Limits in this release](#limits-in-this-release)).

## Where builds come from

Windows and Linux builds are separate files, and each comes in two architectures: x64 (shown as `amd64`) and ARM64 (`arm64`). A device is offered only the file for its own operating system and architecture.

1. Open **Administration > Settings > Endpoint agent** and the **Agent updates** tab.
2. Choose one way to get a build:
   - **Build on my build host.** In **Build a new version** choose **Build on my build host**, pick the **Build host**, type the **New version** (three numbers such as `1.4.2`, optionally with a suffix such as `-rc1`) and the **Source (branch or tag)** (default `main`), then press **Build on this host**. The build host builds only the branches and tags its own `ALLOWED_REFS` setting allows. Setting up a build host is in [Setting up an agent build host](operators/11-agent-build-host.md).
   - **Build on GitHub.** The other choice in the same box builds the `main` branch of the release repository. There is no branch or tag field. It needs a saved GitHub token; without one the box shows three steps to start the build on GitHub by hand.
   - **A GitHub release.** In the **Agent updates** card press **Check for updates**, open the row of a release and press **Publish** (**Publish again** if it is already published). RivetIT checks every file against the release's `SHA256SUMS` before it stores anything.
   - **An upload.** In **Agent binaries**, drop the Windows `.exe` file or files under **Publish the agent**. The architecture is read from the file. The version comes from the file name unless you type it in **Version**.
3. Open the collapsed section **Publish automatically when it is built (optional)** and tick the first box ("Publish it automatically as soon as ...") to publish by itself. Without it the job stops at **Built, not published** and you press **Publish**. The GitHub build box (and the build host box where present) also has **Use for new installers (make current)**, **Offer to enrolled agents as an update**, **Ring** and a percent slider.
4. RivetIT checks each file (file type, architecture, size and SHA-256) before it can be offered. It then signs the SHA-256 of the package with the instance signing key. The agent verifies that signature and the file's hash with the public key it received at enrollment. The version, address and minimum version in the offer are not part of that server signature. An offline release signature, when a release has one, does bind version, operating system, architecture and minimum version.
5. A build host sends Windows and Linux files and registers both as update files. A Linux update release is created only that way (see [Limits in this release](#limits-in-this-release)).

> **Note.** **Rotate signing key** on the **Security and policy** tab makes every enrolled agent refuse updates and jobs until it enrolls again. Do not use it as part of a normal rollout.

## The Agent updates and Agent binaries cards

![The Agent updates tab: the Agent updates card with Build a new version, Agent binaries, Linux files hosted on this server, MSI template, the per-department installer and Agent updates and rings](images/endpoints/56-02-tab-updates.png)

*Figure 1 — The Agent updates tab in the demo. The GitHub list is empty because the demo never contacted GitHub. The Agent binaries card shows Windows stand-in files only, and the Agent updates and rings card is at the bottom.*

1. **Agent updates** lists the agent releases (tags `agent-v*`) found on GitHub when you last pressed **Check for updates**, newest version first. Up to 300 releases are read from GitHub. Each row has **Version**, **Released**, **Files** (one chip per file, for example "Windows x64 agent"), **On this server** (**Published**, **Partly published**, **Not published** or **No usable files**) and **Devices** (enrolled devices that report that version). In the **Publish** form the ring is preselected to **Pilot** only when a pilot device or a pilot release exists, otherwise **Stable (everyone)**. The percent slider in the form is labelled "Roll out to ...% of the ring". That label is misleading: the percent is a bucket threshold across devices, not a share of the ring (see [Rollout percent in plain words](#rollout-percent-in-plain-words)). The Linux files of a GitHub release are not copied: only their address and checksum are recorded so the Linux install command can use them.
2. **Agent binaries** shows the 40 newest stored files grouped as one card per version, newest first. A line above the cards gives the fleet: the number of enrolled devices (retired and revoked devices are left out) and how many run each agent version, for example "14 devices: 1.3.2 (1), 1.4.0 (13)". Each card shows:
   - the **version** and its state badge: **Current**, **Available** or **Inactive**;
   - one chip per build, such as "Windows x64 4 KiB" or "Linux arm64 3.5 MiB", Windows first, then Linux, amd64 before arm64. A tick marks a build that is current for new installers. A struck-through, faded chip is an inactive build;
   - the action buttons and boxes (table below), which act on every build of that version at once;
   - an arrow, **SHA-256 and upload time**, that opens one line per build with its operating system, architecture, upload time and SHA-256.

   The cards for the current version, everything newer than it and the version before it are open. Older versions fold under **Older versions (n)**. A version with no active build shows only **Reactivate**.

![The Agent binaries card with the fleet line, one card per version with build chips, the SHA-256 details open and Older versions and Advanced: per build folded](images/endpoints/57-01-agent-binaries-cards.png)

*Figure 2 — The Agent binaries card in the demo with a Linux build and two older versions added for the picture. Call-outs: (1) the fleet line, (2) a build chip, (3) the whole-version actions, (4) the SHA-256 and upload time arrow, (5) the folded older versions, (6) the per-build table.*

| Button | What it does |
|---|---|
| **Make current** (shown unless every active build is already current) | New installers are built from every active build of this version. Only Windows files go into installers. It does not offer anything as an update. |
| **Offer as update** (ring box, percent box starting at **10**) | Creates or refreshes the update release for every active build of the version, with the ring and percent you set once. |
| **Deactivate** | Every build of the version is no longer used for installers and no longer offered. The files stay on the server and their release rows are switched off. A confirmation asks first. |
| **Reactivate** (or **Reactivate the inactive builds** when some builds are still active) | Switches the inactive builds on again. They are not offered again until you press **Offer as update**. |

   After a button the page reports how many builds changed, for example "2 builds of 1.4.0 offered as an update (pilot, 10%)", and names the builds that could not take the action.

   To act on one file only, for example one bad arm64 build, open **Advanced: per build (act on one file only, e.g. one bad arm64 build)** at the foot of the card. It keeps the earlier table with one row per file: **Version**, **Platform** (operating system and architecture), **Size**, **SHA-256**, **Uploaded**, **State** and the same four buttons for that file alone.

![The Advanced: per build table, one row per file with Platform and the buttons for that file](images/endpoints/57-02-agent-binaries-per-build.png)

*Figure 3 — The per-build table. Call-outs: (1) the Platform column, (2) buttons that act on this file only.*

3. The drop zone **Publish the agent** has **Use for new installers (make current)** and **Also offer as an update** (**No**, **Pilot ring** or **Stable ring**). It has no percent box, so a release made there starts at 10 percent. Under **Advanced: upload one file with an explicit architecture and rollout** you can set **Architecture**, **Offer as update** and **Rollout %** (default 10).
4. **Linux files hosted on this server** (inside **Agent binaries**) hosts `install-linux.sh`, the Linux agent files and the optional `.tar.gz` that the Linux install command downloads from this server. Its **Ring** and **Rollout %** boxes only record a value; they do not create an update release.
5. **Agent updates and rings** lists the 30 newest release rows, one per version, ring, architecture and operating system, with **Version** (and "hosted" plus the architecture), **Ring**, **Min version**, **Rollout**, **Active** and **Package SHA-256**. You can change two things later: the **Rollout** box and the **Active** tick, then **Save**. **Rollout** 0 pauses a release; clearing **Active** withdraws it. To move a version to the other ring, press **Offer as update** again on its file with the other ring: that adds a second row and leaves the first.

## Rings and how a device gets one

There are two rings. A device on the **pilot** ring is offered pilot and stable releases. A device on the **stable** ring is offered stable releases only. A new device is on the stable ring unless you choose otherwise.

1. **At enrollment.** In **Managed devices > Devices > Add device** (and in the **Enrollment tokens** form) set **Update ring** to **Stable** or **Pilot**.
2. **By a policy.** The setting is called **Update ring** (`agent.ring`):
   1. Open **Managed devices > Automation > Policies** and press **New policy**.
   2. Under **Features and updates** set **Update ring** to **Pilot (gets new releases first)**. **Not set** leaves the decision to a less specific policy or to the device.
   3. Tick **Policy is on** and save.
   4. Under **Assign to** choose everything, a department, a site, a group, a tag or one device, set **Priority** and save the assignment.
3. To read the result, open the asset, its **Policy and fields** tab: the row **Update ring** shows the value in force and **Settings in force** names the policy that set it.

![A device's Policy and fields tab with the Effective policy card and the Update ring row](images/endpoints/51-11-device-policy-fields.png)

*Figure 4 — Policy and fields for a demo laptop. **Update ring** reads stable and comes from a starter policy assigned to everything. The page header also shows "Agent 1.4.0 stable ring".*

The most specific scope wins: everything, then department, site, group, tag, and device last. In one scope the higher **Priority** wins, then the newer assignment. An assignment with **Enforce** ticked cannot be overridden by a more specific one; among several enforced assignments the least specific one wins.

> **Caution.** Read this from the code, not tried on a running system. At check-in the offer is worked out with the ring from the policy, but the download re-checks the offer with the ring stored on the device. A device that is stable by enrollment and pilot by policy may be offered a pilot-only release and then be refused the download. Until you have confirmed this on your own system, give pilot devices the **Pilot** ring when you enroll them. The row **Update ring** on **Policy and fields** shows "the instance default" when no policy sets a ring, but the ring in use then is the device's own stored ring.

## When is a device offered a build

At each check-in the server tests every active release and offers the highest version that passes all of these (table in [Reference](#eligibility-conditions)). The **Agent updates** feature must also be on (it gates both the offer and the download); the presets Light and Standard include it.

1. The ring matches (pilot devices also match stable).
2. A build exists for the device's operating system and architecture.
3. The version is newer than the one the device runs. The same or an older version is never offered.
4. The device runs at least the release's **Min version**.
5. The version is not on that device's list of failed versions.
6. The device is inside the rollout percent.
7. The release is **Active**.
8. For a hosted build, the **Service URL** starts with `https://`. A manual **Publish release** row with an external https package address is offered whatever the Service URL is.
9. The device's agent accepts the download host: it only takes an update from a host on its allowed update hosts list, over https without credentials in the address.

## Rollout percent in plain words

Every device has a fixed bucket from 0 to 99 for each version. The bucket is the CRC32 checksum of the device number, a vertical bar and the version, divided by 100, keeping the remainder. A device is inside the rollout when its bucket is below the percent.

- 0 percent offers nobody. 100 percent offers everybody who passes the other rules.
- 10 percent reaches only devices in buckets 0 to 9. Which devices those are depends on the device number and the version, not on the ring.
- Raising the percent only adds devices. A device's bucket for a version never moves.
- The percent is not a share of the ring. A pilot ring of three devices at 10 percent will often offer nothing.
- The same device has a different bucket for the next version.

Example with sample data: for version `0.9.7`, device 4 has bucket 98, device 3 has bucket 8 and device 5 has bucket 2. At 10 percent devices 3 and 5 are offered the update and device 4 is not. At 99 or 100 percent all three are.

Defaults to remember: the forms in **Agent binaries**, **Offer as update** and **Publish release** start at 10. The sliders in **Build a new version** and in a GitHub **Publish** start at 100.

### Work out a device's bucket by hand

1. Find the device number: it is the `#number` under the hostname in the **Devices** table on the **Overview** tab, and the `device_id` in the address of the device's page.
2. On any computer with PHP run the line below, replacing `4` with the device number and `0.9.7` with the release version:

```
php -r 'echo crc32($argv[1] . "|" . $argv[2]) % 100, "\n";' 4 0.9.7
```

3. It prints `98` for this example. If the number is lower than the release's **Rollout**, the device is inside the rollout.

## Failed updates and recovery

1. The agent swaps in the new file and restarts. It confirms the new version after its first successful check-in. If the new version has not confirmed after three restarts (the fourth start rolls back), or has made no successful check-in within ten minutes, the agent restores the previous file and restarts.
2. The agent reports the result once at its next check-in as `ok`, `failed` or `rolled_back`.
3. For `failed` and `rolled_back` the server adds the version to that device's list of failed versions (the last 20 are kept) and writes the audit event **Agent Update Failed**. The device page shows **Last agent update** with version, state and detail.
4. That version is not offered to that device again. A newer version still is.
   Temporary problems are not reported as failed: network errors, HTTP 408, 429 and 5xx, and a self-test timeout. The agent retries the same version after a back-off that starts at 10 minutes and doubles up to 24 hours. Only 6 repeated self-test timeouts make it give the version up. While it retries, the device page shows no **Last agent update** and the audit log has no event.
5. A failure that says the file was for the wrong platform ("not a valid ELF", "wrong platform" and similar) is not added to the list, so the corrected file can still be offered. The audit event is still written.
6. To offer the version again to one device, press **Clear failed updates** in the **Devices** table on the **Overview** tab of **Administration > Settings > Endpoint agent**. The button and a red note such as "Update to 1.4.0 failed: checksum mismatch after download" under the agent version appear only for a device that has failed versions on its list. The button clears every failed version of that device, after a confirmation. The device is offered the version again at its next check-in if its ring and the rollout allow it.
7. To skip the ring and rollout rules for that device, press **Push** on its page (see [Push a version to one device](#push-a-version-to-one-device)). A push also removes the pushed version from the device's failed list.
8. To offer the version again to devices of one operating system, press **Offer as update** again on the same version in **Agent binaries**. The server clears that version from the lists of every device of that operating system. This also sets the ring and percent you give.

![The Devices table with a failed-update note under the agent version and the Clear failed updates button](images/endpoints/51-20-fleet-failed-update.png)

*Figure 5 — A demo device whose update to 1.4.0 failed. Call-outs: (1) the failure note, (2) Clear failed updates.*

## Push a version to one device

The device page shows an **Agent update** line under the device name once the device has checked in. It reads what the server would do for this device and says why in words, for example "Version 1.4.0 failed on this device before and is skipped until the failure is cleared or the update is pushed." When the newest version is not offered for one of these four reasons, the line also shows a button **Push 1.4.0 now**:

- the release is in another ring than the device (**wrong ring**);
- the device runs less than the release's **Min version**;
- the version is on the device's failed list;
- the device's bucket is outside the **Rollout** percent.

![A device page with the Agent update line and the Push button](images/endpoints/51-19-device-agent-update.png)

*Figure 6 — The Agent update line of a demo laptop that skipped 1.4.0 after a failure. Call-outs: (1) the reason, (2) the Push button.*

1. Open the device's page and read the **Agent update** line.
2. Press **Push 1.4.0 now**. The line changes to "Version 1.4.0 will be offered to this device at its next check-in." Pushing needs administrator rights; a technician with read access sees the line and is refused.
3. Wait one check-in interval and reload the page. **Agent version / ring** shows the new version and **Last agent update** shows `ok`.

A push offers the version to this one device whatever its ring, its rollout bucket or its failed list says, and removes that version from the failed list. The other rules still apply: the release must be active and hosted on this server, with a stored build for the device's operating system and architecture, newer than the running version, a **Min version** the device meets (a push does not skip it, so an intermediate release must come first) and an https **Service URL**. A release that is only a manual **Publish release** row with an external address cannot be pushed. The server writes the audit event **Agent Update Pushed**. The push is forgotten when the device reports that version as `ok` or `failed`.

Reasons that need something other than a push, such as an older or equal version, a missing build or a release that is switched off, show only the explanation.


## Why is a device not offered the update

Start with the **Agent update** line on the device's page: it names the first rule the newest version fails for this device, and shows **Push** when a push can fix it (see [Push a version to one device](#push-a-version-to-one-device)). If the line is missing, the device has never checked in, or the installed RivetCore is older than this feature. Work down this list on the device's page and the cards of the **Agent updates** tab to check the line's answer or to find a cause it does not name.

1. **Is the device's ring right?** Compare the **Agent version / ring** row on the device's page (or the **Agent** and **Ring** columns of the **Devices** table) with the **Ring** of the release in **Agent updates and rings**. A stable device never sees a pilot-only release.
2. **Is the build there?** The release must be for the device's operating system and architecture (**OS** and arch in the **Inventory** card of the device's page). The chips on each **Agent binaries** card name the operating system and architecture of every build. The event **Agent Release Published** also names version, architecture, operating system, ring and percent.
3. **Is the version newer?** The release must be higher than **Agent version / ring**.
4. **Is the minimum version met?** Compare the device version with **Min version** in **Agent updates and rings**.
5. **Did an earlier attempt fail?** Look at **Last agent update** on the device's page, the failure note in the **Devices** table of **Administration > Settings > Endpoint agent** and **Agent Update Failed** in the audit log. **Clear failed updates** or **Push** puts the version back on offer.
6. **Is the device inside the rollout?** Work out its bucket (section above) and compare it with **Rollout**.
7. **Is the release on?** **Active** ticked and **Rollout** above 0.
8. **Is the Service URL https?** Check **Service and defaults** on the **Overview** tab. This applies to hosted builds. A changed Service URL host can also stop updates, because the agent only downloads from hosts on its allowed update hosts list.
9. **Is the device checking in?** An offline device cannot be offered anything. The default check-in interval is 300 seconds.
10. **Is the device retrying?** After a network error or a self-test timeout the agent waits 10 minutes or more before it tries again and shows no failure.
11. **Is self-update off on the device?** An agent whose own configuration file has `disable_update` set never updates itself. That setting is only on the machine.

## Where the logs are

- **Linux agent:** `journalctl -u rivetit-agent`.
- **Windows agent:** `%ProgramData%\RivetIT\Agent\agent.log`, rotating in two files of 5 MiB (`agent.log` and `agent.log.1`). It holds no secrets and no job output.
- **Server:** **Administration > Maintenance > Audit log**, **Type** **Endpoint Agent** (see [the audit tables](#audit-events-and-log-locations)).

## A recommended rollout routine

1. Choose one Windows and one Linux device as pilots and enroll them on the **Pilot** ring (see [Rings](#rings-and-how-a-device-gets-one)). Check the **Ring** column of the **Devices** table.
2. Build or upload the new version. Offer it to the **pilot** ring at **100** percent. With two pilot devices a lower percent may skip both.
3. Wait one check-in interval, then reload each pilot's device page. **Agent version / ring** must show the new version and **Last agent update** must show it as `ok`. In the audit log look for **Agent Update Downloaded** and no **Agent Update Failed**.
4. If a pilot fails, set **Rollout** to 0 for that release and press **Save**, then read the agent log. After you fix the cause, **Clear failed updates** or **Push** on that pilot's page tries it again.
5. If both pilots are healthy, press **Offer as update** on the same file with ring **stable** and percent **10**.
6. Wait a day. Check the **Devices** count of the version on the **Agent updates** card and the audit log.
7. Raise **Rollout** of the stable row to **100** and press **Save**.

> **Warning.** The Windows agent is not code-signed, so SmartScreen or security software may warn. Run the Windows pilot on one machine you can reach.

Checklist before you start: Service URL is https; a build exists for each operating system and architecture you use; pilots are on the **Pilot** ring; old versions stay in **Agent binaries** (do not delete them) in case you need to go back.

## Limits in this release

These are things you cannot do from the screens in this release, and what to do instead.

- **The Agent update line is on the device page, not the asset page.** It needs a RivetCore that has it; an older Core hides the line and the **Push** button. The line explains the newest version only. For another version use [Why is a device not offered the update](#why-is-a-device-not-offered-the-update) and the bucket line above.
- **Push works for hosted releases only.** A release that only has an external package address follows the ring and rollout rules.
- **Clear failed updates clears all of a device's failed versions.** There is no way to clear one version of one device. **Push** clears only the version you push.
- **No button to change a device's ring after enrollment.** Set the ring in **Add device** or the token form when you enroll, or use a policy (see the caution under [Rings](#rings-and-how-a-device-gets-one)).
- **Linux updates need a build host.** The upload forms in **Agent binaries** take Windows `.exe` files. Publishing a GitHub release stores the Linux files for the install command only and creates no Linux update release. A Linux update release is created when a build host publishes the build.
- **Offline release keys.** An agent built to trust an offline release key refuses any update that has no release signature. This release has no field to enter one, so rely on agents built without that key.
- **Windows.** The Windows agent was first run on a real Windows 11 Pro (amd64) machine on 2026-10-14. Windows Server, Windows on ARM, the MSI and the exe installer on a clean machine have not been run. The Windows files are not code-signed.
- **Release table edits.** Only **Rollout** and **Active** can be changed on a saved release; the ring and **Min version** cannot. Only the manual **Publish release** form sets a minimum version; hosted releases always use `0.0.0`.

## Reference

### Eligibility conditions

| # | Condition | Where you control it |
|---|---|---|
| 1 | Release ring matches the device ring (pilot devices also match stable). | **Ring** of the release; **Update ring** at enrollment or in a policy. |
| 2 | A build exists for the device's operating system and architecture. | Which files you publish. |
| 3 | Release version is newer than the running version. | The version you publish. |
| 4 | Device version is not below **Min version**. | Only the manual **Publish release** form; hosted releases use `0.0.0`. |
| 5 | Version is not on the device's failed list. | **Clear failed updates** (one device), **Push** (one device, one version) or **Offer as update** again (per operating system). |
| 6 | Device bucket is below **Rollout**. | **Rollout** in **Agent updates and rings**. |
| 7 | Release is **Active**. | **Active** tick, **Deactivate**. |
| 8 | **Service URL** starts with `https://` (hosted builds only). | **Service and defaults**. |

### Audit events and log locations

| Audit event (type **Endpoint Agent**) | When it is written |
|---|---|
| **Agent Update Downloaded** | A device downloaded a hosted build. One row per device, version and architecture per hour. |
| **Agent Update Failed** | A device reported `failed` or `rolled_back` for a version. |
| **Agent Release Published** | A file was offered as an update (version, architecture, operating system, ring, percent). Also written by the manual **Publish release** form, which names version, operating system, ring and percent but not the architecture. |
| **Agent Feed Publish** | A GitHub release was published from the **Agent updates** card. Search for this or **Agent Build Host Published** to find who published a version. |
| **Agent Build Host Published** | A build made on a build host was published. |
| **Agent Build Started** / **Agent Build Refused** | A GitHub build was requested, or refused. |
| **Agent Build Host Job Requested** / **Refused** / **Cancelled** | A build host job was requested, refused or cancelled. |
| **Agent Feed Checked** / **Agent Feed Repository Changed** | **Check for updates** was pressed, or the release repository was changed. |
| **Agent Update Failures Cleared** | Failed versions were cleared by an administrator action that records it. The device-level **Clear failed updates** button was not checked for its own audit line. |
| **Agent Update Pushed** | **Push** was pressed on a device page (version, device, who pushed it). |
| **Linux File Made Current** / **Linux File Deleted** | A hosted Linux file was made current or deleted. |
| **Release Updated** | **Rollout** or **Active** of a release was changed and saved. |
| **Binary Changed** | **Make current**, **Deactivate**, **Reactivate** or **Offer as update** was pressed, once per build when a version card button acts on several builds. |
| **Binary Uploaded** | A file was uploaded to **Agent binaries**. |
| **Linux File Uploaded** | A file was uploaded under **Linux files hosted on this server**. |

| Log | Location |
|---|---|
| Linux agent | `journalctl -u rivetit-agent` |
| Windows agent | `%ProgramData%\RivetIT\Agent\agent.log` and `agent.log.1` |
| Server audit | **Administration > Maintenance > Audit log** |

## Tips and good practice

- Always pilot first, and offer the pilot release at 100 percent, because a small ring rarely falls into a low bucket.
- Keep the **Pilot** ring for a few real machines per operating system and architecture you run.
- Check **Last agent update** on a pilot before you widen the rollout.
- Pause with **Rollout** 0 rather than deleting a release.
- Do not rotate the signing key during a rollout.
- Keep older files in **Agent binaries** so you can offer them again. The cards fold them under **Older versions**.
- Use **Push** for one stuck device instead of widening the rollout for the whole ring.

## Related guides

- [Endpoint agent: installing devices and the fleet](51-endpoint-agent-installing-and-fleet.md)
- [RMM policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md)
- [Administration: Endpoint agent](56-administration-endpoint-agent.md)
- [Endpoints and RMM settings reference](reference/08-endpoints-and-rmm-a.md)
- [Agent updates and rollout (concept)](concepts/16-agent-updates-and-rollout.md)
- [Setting up an agent build host](operators/11-agent-build-host.md)
- [Audit, compliance and trust](82-audit-compliance-and-trust.md)
