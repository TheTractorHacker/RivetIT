# Intune, MDM, UniFi, backups and third-party RMM

The built-in [endpoint agent](51-endpoint-agent-installing-and-fleet.md) is not the only source of device information. RivetIT can also **read** from tools you already run and show their answers beside your assets: an RMM product (Tactical RMM, Level, Action1, Sophos Central), Microsoft Intune, ManageEngine Mobile Device Manager Plus, UniFi network controllers and Comet Backup. These connections bring information in; they do not install anything on your machines. This page covers each one: what it shows, how to connect it and what to check.

| | |
|---|---|
| **Where to find it** | **Managed devices > Devices**: **Assets**, **Network**, **Mobile devices**, **Intune Devices**; **Backups** in the sidebar. Setup is under **Administration > Settings > Integrations** (tabs **RMM**, **Backups**, **Firewalls**, **UniFi**, **Directory Sync**, **Device Sync**). |
| **Who can use it** | **RMM devices** (Read) for RMM assets, Network and Backups; **RMM sync** to press a **Sync** button; **Departments** (Read) for Intune Devices and Mobile devices (Modify to link or create assets from the MDM review list). Setup is administrator-only. |
| **Turn it on** | Each integration has its own switch on its Integrations tab, and most need an account on the other system. |

> **Example data, not a live connection.** None of these services exists in the demo. The rows were seeded; the Tactical RMM and Comet screens are drawn from a small local mock the screenshot script starts; the Intune, ManageEngine, UniFi and Sophos rows are fixed sample data. **Intune and Microsoft 365 sync are UNVERIFIED LIVE** (only a mock Graph server exists for testing). Use the maintainers' setup checklists before relying on them.

## What it's for

- See third-party RMM health (status, CPU, RAM, disk, alerts, pending patches) on the asset page and in **RMM Assets**, and let those alerts join the same [Alerts centre](50-managed-devices-overview-and-alerts.md).
- See Intune compliance and ManageEngine MDM status for laptops, phones and tablets next to the asset.
- Keep switches, access points and firewalls in your asset list without typing them in.
- Show which devices have a good backup and which do not.

## A quick tour

### RMM Assets and settings

![RMM Assets: devices from every connected RMM](images/endpoints/55-01-rmm-assets.png)

*Figure 1 — Managed devices > Devices > Assets lists every device linked to an RMM, with its integration, status and an **Open** link.*

![Settings, Integrations, RMM tab](images/endpoints/55-02-settings-rmm.png)

*Figure 2 — Administration > Integrations > RMM.*

The **RMM** tab has:

- **Module Enabled**: shows RMM features on asset and department pages.
- **Connect/Remote Preference**: when a device is tracked by two RMMs, prefer Tactical RMM for the **Connect** button and status.
- **Automatic Ticket Creation**: tick the severities (**Critical**, **Error**, **Warning**, **Info**) that create a ticket by themselves.
- **Alert tickets**: a **Category for alert tickets**, plus optional routes (by kind of check, source or severity, with a priority).
- **Device Metrics** collection, **RMM Integrations** (add, edit, sync), **Client mapping** (which RMM customer belongs to which department), **Stale assets** and the **Recent Sync Log**.

The supported types in the route list are **Tactical RMM**, **Level**, **Action1**, **Sophos Central** and the **RivetIT endpoint agent**. An integration needs its API address and key (stored encrypted). Devices are matched to assets, and a sync records what it created, updated, matched or skipped.

> **Note.** The separate **Check Policies** page pushes checks only to Tactical RMM, and the **Synced from …** script list is for scripts that come from a third-party RMM. See [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md).

### Intune

![Intune Devices](images/endpoints/55-03-intune-devices.png)

*Figure 3 — Intune Devices: compliance counters, department and compliance filters, and one row per device with its primary user and last sync, and **Open asset**.*

Compliance states are **Compliant**, **Not Compliant** and **In Grace Period**. Intune sync reads managed devices through Microsoft Graph using the Microsoft 365 connection you set up under **Directory Sync**.

![Device Sync settings with the Intune and ManageEngine sections](images/endpoints/55-04-device-sync-settings.png)

*Figure 4 — Administration > Integrations > Device Sync.*

The **Device Sync** tab has **Intune Devices Module** (shows the menu entry, independent of sync), **Intune Sync** (**Sync devices from Intune**, **Save**, **Sync Now**, **Preview**, which changes nothing, and **Sync status**), an optional **Also read compliance policy states and detected apps per device** (one extra pair of Graph calls per device, 200 devices per run) and **Recent Intune Syncs** with created, updated, matched, skipped and errors. The app registration needs the `DeviceManagementManagedDevices.Read.All` application permission. **UNVERIFIED LIVE.**

### ManageEngine MDM (mobile devices)

![Mobile devices from ManageEngine MDM](images/endpoints/55-05-mdm-devices.png)

*Figure 5 — Mobile devices.*

ManageEngine Mobile Device Manager Plus is read-only: RivetIT lists your managed phones and tablets and links each to an asset (by serial number, then IMEI or UDID, then name), optionally creating a Phone or Tablet asset when there is none. It never locks or wipes a device. The page shows counters (**Linked devices**, **Not compliant or lost**, **Not seen in 7+ days**, **Unmatched (need review)**), a platform breakdown, the tabs **Linked devices**, **Needs review**, **Mapping** and **Users to contacts**, filters, and per-device battery and last contact. In the review list you choose **Link**, **Create asset** or **Ignore** (and **Restore to review**).

Setup is the **ManageEngine Mobile Device Manager Plus** card of the Device Sync tab: **Edition** (on-premises with an API key, cloud with a Zoho sign-in, or an MSP edition that maps each customer to a department), data centre, sync interval, stale days and automatic asset creation. **UNVERIFIED LIVE.**

### Network and UniFi

![The Network page](images/endpoints/55-06-network.png)

*Figure 6 — Network: firewalls, switches and access points with online or offline status and alerts, and **Sync Firewalls** for Sophos Central.*

![UniFi settings with controllers, sync log and site mappings](images/endpoints/55-07-settings-unifi.png)

*Figure 7 — Administration > Integrations > UniFi.*

The UniFi integration syncs access points and switches to **Assets**, Wi-Fi SSIDs to **Credentials** and networks (VLANs and subnets) to **Networks**. UniFi sites are matched to departments by name, ignoring case. Add each **controller** (name, host and port, API key), then **Test**, **Sync Now** and **Sites**. The **Recent Sync Log** shows created, updated and removed counts for devices, Wi-Fi and networks, and any error (a controller that was unreachable). The **Site → Department Mappings** card fixes a site that does not match by name.

### Backups (Comet)

![The Backup Dashboard](images/endpoints/55-08-backup-dashboard.png)

*Figure 8 — Backup Dashboard: counts of **Healthy**, **Warnings**, **Failed** and **Unknown** devices and one row per device with its last backup, size and error.*

![Comet Backup settings](images/endpoints/55-09-settings-comet.png)

*Figure 9 — Administration > Integrations > Backups.*

Settings: **Enable Comet Backup integration**, **Server URL**, **Admin Username**, **Admin Password**, an optional **TOTP Secret** for two-factor admin accounts, **Webhook Secret** (Comet sends it in the `X-Comet-Secret` header), **Auto-create tickets on a failed or missed backup** (one ticket per device, closed when a backup succeeds), the **Webhook URL** to add in Comet Server (event **Job Completed (4201)**) and the **Department → Comet User Mapping**. Press **Save & Test Connection**. Failed and missed backups also appear in the [Alerts centre](50-managed-devices-overview-and-alerts.md) under **Backup**.

## Common tasks

### Connect a third-party RMM

1. **Administration > Integrations > RMM**, add the integration (name, type, API address, key, optional web address).
2. Map each RMM customer to a department under **Client mapping**.
3. Press **Sync**. Check the **Recent Sync Log**; unmatched devices wait in the mapping list.
4. Open **Managed devices > Devices > Assets** and an asset to see the RMM card.

### Review mobile devices that matched no asset

1. **Mobile devices > Needs review**.
2. For each device pick the asset and **Link**, or **Create asset**, or **Ignore**.
3. Use **Mapping** and **Users to contacts** to tie MDM groups to departments and MDM users to contacts.

### Check why a backup failed

1. **Backups**: filter to **Failed**; read the **Error** column.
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
| Comet Backup | Backup status per device | Server URL and admin account |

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
- Treat Intune and MDM as read-only sources of truth about compliance.

## Related guides

- [Managed devices: overview and alerts](50-managed-devices-overview-and-alerts.md)
- [Installing the agent and the Agent Fleet](51-endpoint-agent-installing-and-fleet.md)
- [Policies, scripts, schedules and checks](52-rmm-policies-scripts-schedules-and-checks.md)
- [Administration: Endpoint agent](56-administration-endpoint-agent.md)
