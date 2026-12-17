# Intune, MDM, UniFi, backups and third-party RMM

The built-in [endpoint agent](51-endpoint-agent-installing-and-fleet.md) is not the only source of device information. RivetIT can also **read** from tools you already run and show their answers beside your assets: an RMM product (Tactical RMM, Level, Action1, Sophos Central), Microsoft Intune, ManageEngine Mobile Device Manager Plus, UniFi network controllers and Comet Backup. These connections bring information in; they do not install anything on your machines. This page covers each one: what it shows, how to connect it and what to check.

| | |
|---|---|
| **Where to find it** | **Managed devices > Devices**: **Assets**, **Network**, **Mobile devices**, **Intune Devices**; **Backups** in the sidebar. Setup is under **Administration > Settings > Integrations** (tabs **RMM**, **Backups**, **Firewalls**, **UniFi**, **Directory Sync**, **Device Sync**). |
| **Who can use it** | **RMM devices** (Read) for RMM assets, Network and Backups; **RMM sync** to press a **Sync** button; **Departments** (Read) for Intune Devices and Mobile devices (Modify to link or create assets from the MDM review list). Setup is administrator-only. |
| **Turn it on** | Each integration has its own switch on its Integrations tab, and most need an account on the other system. Comet Backup has its own on/off card with its own **Save** button. |

> **Example data, not a live connection.** None of these services exists in the demo. The rows were seeded; the Tactical RMM and Comet screens are drawn from a small local mock the screenshot script starts; the Intune, ManageEngine, UniFi and Sophos rows are fixed sample data. **Intune and Microsoft 365 sync are UNVERIFIED LIVE** (only a mock Graph server exists for testing). Use the maintainers' setup checklists before relying on them.

## What it's for

- See third-party RMM health (status, CPU, RAM, disk, alerts, pending patches) on the asset page and in **RMM Assets**, and let those alerts join the same [Alerts centre](50-managed-devices-overview-and-alerts.md).
- See Intune compliance and ManageEngine MDM status for laptops, phones and tablets next to the asset.
- Keep switches, access points and firewalls in your asset list without typing them in.
- Show which devices have a good backup and which do not, and read backup jobs, storage and verification from one **Backups** page.

## A quick tour

### RMM Assets and settings

![RMM Assets: devices from every connected RMM](images/endpoints/55-01-rmm-assets.png)

*Figure 1 — Managed devices > Devices > Assets lists every device linked to an RMM, with its integration, status and an **Open** link.*

The page opens with six tiles (**Online**, **Offline**, **Unknown**, **Need a reboot**, **Patches pending**, **Total managed**); a tile filters the list. Above the table are **Search** (name, hostname, user, OS, model or department), **Integration**, **Status**, **Department** and **Last seen**, and an **Advanced** button that adds **Operating system**, **Manufacturer contains**, **Model contains**, **Remote access** (Tactical agent, MeshCentral node or none), **Asset record** (active, not archived or archived only), **Rows per page** and a **Health** group (needs a reboot, patches pending, in maintenance mode, disk, CPU or memory at 85 percent or more). Each active filter shows as a chip under the bar, with **Clear all**. Each row ends in a "..." button with the row actions.

For a device you may rename, a **pencil** beside the name sets a **custom name** (up to 100 characters). The list then shows your name in bold with the real hostname small underneath, and search and sort use it. The change is written to the audit log; clear the box to go back to the hostname.

**Bulk Action.** Tick devices and the **Bulk Action** bar appears (Figure 2). Its menu lists, depending on your rights: **Assign department...** and **Set location...** (**RMM sync**), **Add to group...** and **Remove from group...** (name an existing device group, or type a new name to create one), **Assign policy...** (administrators, when policies are on), and **Mark as managed by another RMM** / **Clear managed by another RMM** (needs the right to manage devices). Group and policy actions take at most 200 devices and **managed by another RMM** at most 500 per press; the answer lists every device, and a refusal for one device never undoes the others. The group and policy actions only work on devices behind the RivetIT endpoint agent; a device without one is reported and left alone.

![RMM Assets with two devices ticked and the Bulk Action menu open](images/endpoints/55-15-rmm-assets-bulk.png)

*Figure 2 — RMM Assets with devices ticked and the Bulk Action menu open.*

![Settings, Integrations, RMM tab](images/endpoints/55-02-settings-rmm.png)

*Figure 3 — Administration > Integrations > RMM.*

The **RMM** tab has:

- **Module Enabled**: shows RMM features on asset and department pages.
- **Connect/Remote Preference**: when a device is tracked by two RMMs, prefer Tactical RMM for the **Connect** button and status.
- **Automatic Ticket Creation**: tick the severities (**Critical**, **Error**, **Warning**, **Info**) that create a ticket by themselves.
- **Alert tickets**: a **Category for alert tickets**, plus optional routes (by kind of check, source or severity, with a priority).
- **Device Metrics** collection, **RMM Integrations** (add, edit, sync), **Client mapping** (which RMM customer belongs to which department), **Stale assets** and the **Recent Sync Log**.

The supported types in the route list are **Tactical RMM**, **Level**, **Action1**, **Sophos Central** and the **RivetIT endpoint agent**. An integration needs its API address and key (stored encrypted). Devices are matched to assets, and a sync records what it created, updated, matched or skipped. The recent-sync logs on the Integrations tabs have a **Run** column: **Manual** (with the user's name on hover) or **Auto**.

> **Note.** Running a script through Tactical RMM (**Scripts > Run**, a device's **Run command**, and the automation action "run script") now passes the same execution gate as agent runs: an active device suspension stops it and the decision is written to the execution audit. While the approval chain is enforced these runs are refused, because they cannot follow it; run the script through the RivetIT agent instead (see [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md)). The setting is read from the code and **not verified** against a live Tactical RMM.

> **Note.** The separate **Check Policies** page pushes checks only to Tactical RMM, and the **Synced from …** script list is for scripts that come from a third-party RMM. See [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md).

### Intune

![Intune Devices](images/endpoints/55-03-intune-devices.png)

*Figure 4 — Intune Devices: compliance counters, department and compliance filters, and one row per device with its primary user and last sync, and **Open asset**.*

Compliance states are **Compliant**, **Not Compliant** and **In Grace Period**. Intune sync reads managed devices through Microsoft Graph using the Microsoft 365 connection you set up under **Directory Sync**.

![Device Sync settings with the Intune and ManageEngine sections](images/endpoints/55-04-device-sync-settings.png)

*Figure 5 — Administration > Integrations > Device Sync.*

The **Device Sync** tab has **Intune Devices Module** (shows the menu entry, independent of sync), **Intune Sync** (**Sync devices from Intune**, **Save**, **Sync Now**, **Preview**, which changes nothing, and **Sync status**), an optional **Also read compliance policy states and detected apps per device** (one extra pair of Graph calls per device, 200 devices per run) and **Recent Intune Syncs** with created, updated, matched, skipped and errors. The app registration needs the `DeviceManagementManagedDevices.Read.All` application permission. **UNVERIFIED LIVE.**

### ManageEngine MDM (mobile devices)

![Mobile devices from ManageEngine MDM](images/endpoints/55-05-mdm-devices.png)

*Figure 6 — Mobile devices.*

ManageEngine Mobile Device Manager Plus is read-only: RivetIT lists your managed phones and tablets and links each to an asset (by serial number, then IMEI or UDID, then name), optionally creating a Phone or Tablet asset when there is none. It never locks or wipes a device. The page shows counters (**Linked devices**, **Not compliant or lost**, **Not seen in 7+ days**, **Unmatched (need review)**), a platform breakdown, the tabs **Linked devices**, **Needs review**, **Mapping** and **Users to contacts**, filters, and per-device battery and last contact. In the review list you choose **Link**, **Create asset** or **Ignore** (and **Restore to review**).

![The Needs review tab with Link, Create asset and Ignore on each device](images/endpoints/55-05b-mdm-needs-review.png)

*Figure 7 — Mobile devices > Needs review: **Link** and **Create asset** share one width, and **Ignore** sits on its own line under them.*

Each row shows the device, why it matched no asset, its user and last contact. In the **Action** column, the first line picks an existing asset (**Link to existing asset...**) and **Link** attaches the device to it. The second line picks a department (or **No department**) and **Create asset** adds a new asset. **Ignore** hides the device; **Show ignored** lists the hidden ones, where **Restore to review** brings a device back.

![The Users to contacts tab with search, status and Filter on one line](images/endpoints/55-05c-mdm-users-to-contacts.png)

*Figure 8 — Mobile devices > Users to contacts: search box, status list and **Filter** on one line, **Rescan users** at the right.*

**Users to contacts** matches each MDM user to a contact by e-mail address: a user matches when exactly one live contact has that e-mail (exact, ignoring case). Search by user name or e-mail, pick a status (for example **Needs mapping**) and press **Filter**. **Rescan users** re-reads the MDM users. Mappings are only recorded; no asset is changed.

Setup is the **ManageEngine Mobile Device Manager Plus** card of the Device Sync tab: **Edition** (on-premises with an API key, cloud with a Zoho sign-in, or an MSP edition that maps each customer to a department), data centre, sync interval, stale days and automatic asset creation. **UNVERIFIED LIVE.**

### Network and UniFi

![The Network page](images/endpoints/55-06-network.png)

*Figure 9 — Network: firewalls, switches and access points with online or offline status and alerts, and **Sync Firewalls** for Sophos Central.*

![UniFi settings with controllers, sync log and site mappings](images/endpoints/55-07-settings-unifi.png)

*Figure 10 — Administration > Integrations > UniFi.*

The UniFi integration syncs access points and switches to **Assets**, Wi-Fi SSIDs to **Credentials** and networks (VLANs and subnets) to **Networks**. UniFi sites are matched to departments by name, ignoring case. Add each **controller** (name, host and port, API key), then **Test**, **Sync Now** and **Sites**. The **Recent Sync Log** shows created, updated and removed counts for devices, Wi-Fi and networks, and any error (a controller that was unreachable). The **Site → Department Mappings** card fixes a site that does not match by name.

### Backups (Comet)

The **Backups** page (sidebar) is titled **Backup Dashboard** and has five read-only tabs. Nothing on them starts, cancels or deletes a backup. Each tab loads, and fails, on its own; answers are cached for about a minute and a table shows at most 500 rows (it says so when it is shortened).

![The Backup Dashboard, Overview tab](images/endpoints/55-08-backup-dashboard.png)

*Figure 11 — Backups > Overview: counts of **Healthy**, **Warnings**, **Failed** and **Unknown** devices and one row per device with its last backup, size and error.*

| Tab | What it shows |
|---|---|
| **Overview** | The original device table above, with a link to the open backup alerts. |
| **Jobs** | Backup jobs for the **Last 24 hours**, **Last 7 days** or **Last 30 days**, filtered by **Department**, **Status**, **Type** and **Device**. Cards give the success rate, **Succeeded**, **Warnings**, **Failed**, **Running** and **Uploaded**. **Details** on a row opens the job: size, files, duration and, for a failed or warning job, the log (warnings and errors first, at most 200 lines). |
| **Storage** | Server free space (amber from 85 percent used, red from 95), storage buckets, shared quotas and usage per backup user, sortable. |
| **Devices** | Live online status and agent version from the Comet server, devices with **Nothing protected**, devices with **No recent backup** (none in 7 days) and the policy. |
| **Verification** | Comet's Constellation check for unused storage: status and last report, or "Constellation is not enabled". |

The success rate is succeeded divided by succeeded, warnings and failed; running jobs are not counted and a warning is not a success. A technician limited to some departments sees only the backup users mapped to those departments on every tab, and server-wide figures (free space, buckets, quotas, Constellation) only appear for technicians with access to every department.

![The Jobs tab with filters, success-rate cards and a job table](images/endpoints/55-10-backups-jobs.png)

*Figure 12 — Backups > Jobs.*

![A single backup job with its log](images/endpoints/55-11-backup-job-detail.png)

*Figure 13 — A job's page: details, the job log (warnings and errors first) and a **Close** button back to the list.*

![The Storage tab](images/endpoints/55-12-backups-storage.png)

*Figure 14 — Backups > Storage.*

![The Devices tab](images/endpoints/55-13-backups-devices.png)

*Figure 15 — Backups > Devices.*

![The Verification tab](images/endpoints/55-14-backups-verification.png)

*Figure 16 — Backups > Verification.*

The four new tabs use the Comet admin API calls listed in `docs/COMET_BACKUPS.md`; field shapes follow Comet's SDK and an unexpected shape shows an empty state, not an error page. The demo answers them from a small mock server, so the numbers are sample data. **Not verified against a live Comet server.**

![Comet Backup settings](images/endpoints/55-09-settings-comet.png)

*Figure 17 — Administration > Integrations > Backups.*

The **Backups** tab of Integrations has two cards:

1. **Comet Backup Module**: **Enable Comet Backup integration** with its own **Save Module Settings** button. When off, the Backups page, the backup alerts, the cron poll and the webhook are all inactive, the credentials card below is dimmed and a note says "Turn the integration on to configure it". Saved credentials and mappings are kept.
2. **Comet Backup Integration**: **Server URL**, **Admin Username**, **Admin Password**, an optional **TOTP Secret** for two-factor admin accounts, **Webhook Secret** (Comet sends it in the `X-Comet-Secret` header), **Verify the Comet server's TLS certificate (recommended)**, **CA bundle path (optional)**, **Auto-create tickets on a failed or missed backup** (one ticket per device, closed when a backup succeeds), the **Webhook URL** to add in Comet Server (event **Job Completed (4201)**) and the **Department -> Comet User Mapping**. Press **Save & Test Connection**. A badge shows **Connected** or **Cannot reach server**.

**TLS verification** applies to `https://` server URLs and is on by default. If your Comet server uses a private or self-signed certificate, put the PEM file of that CA (or the certificate itself) in **CA bundle path** (for example `/etc/ssl/certs/comet-ca.pem`); leave it empty to use the system trust store. While verification is off, a warning at the top of the card says the admin password, TOTP code and session key can be read by anyone on the network path, and a warning is logged on every cron run. Failed and missed backups also appear in the [Alerts centre](50-managed-devices-overview-and-alerts.md) under **Backup**.

## Common tasks

### Connect a third-party RMM

1. **Administration > Integrations > RMM**, add the integration (name, type, API address, key, optional web address).
2. Map each RMM customer to a department under **Client mapping**.
3. Press **Sync**. Check the **Recent Sync Log**; unmatched devices wait in the mapping list.
4. Open **Managed devices > Devices > Assets** and an asset to see the RMM card.

### Review mobile devices that matched no asset

1. **Mobile devices > Needs review**.
2. For each device pick the asset and press **Link**, or pick a department and press **Create asset**, or press **Ignore**.
3. Use **Mapping** and **Users to contacts** to tie MDM groups to departments and MDM users to contacts.

### Check why a backup failed

1. **Backups**: on **Overview** filter to **Failed** and read the **Error** column, or open **Jobs**, set **Status** to failed and press **Details** for the job log.
2. Fix the cause in Comet, or acknowledge the alert. Once a backup succeeds, an auto-created ticket closes by itself.

## Reference

### Sources and what they bring

| Source | Brings in | Needs |
|---|---|---|
| Tactical RMM, Level, Action1 | Device status, hardware, health, alerts | API address and key |
| Sophos Central | Firewall inventory and events | Client id and secret |
| Intune | Compliance, primary user, detected apps | Microsoft 365 connection with Graph permission |
| ManageEngine MDM | Phones and tablets: platform, compliance, battery | Server and API key |
| UniFi | APs, switches, SSIDs, networks | Controller address and API key |
| Comet Backup | Backup status, jobs, storage, devices and verification | Server URL and admin account |

### Permissions

| Action | Needs |
|---|---|
| View RMM assets, Network, Backups | **RMM devices** Read |
| Start a sync | **RMM sync** |
| View Intune and mobile devices | **Departments** Read |
| Link MDM devices | **Departments** Modify |
| Setup | Administrator |

## Tips and good practice

- Run the endpoint agent and a third-party RMM side by side only on purpose; the agent never removes another vendor's agent.
- Map departments before the first sync so devices land in the right place.
- Keep the Comet webhook secret set so only your server can post events.
- Leave **Verify the Comet server's TLS certificate** on; give a private CA's file in **CA bundle path** instead of switching it off.
- Treat Intune and MDM as read-only sources of truth about compliance.

## Related guides

- [Managed devices: overview and alerts](50-managed-devices-overview-and-alerts.md)
- [Installing the agent and the Agent Fleet](51-endpoint-agent-installing-and-fleet.md)
- [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md)
- [Administration: Endpoint agent](56-administration-endpoint-agent.md)
