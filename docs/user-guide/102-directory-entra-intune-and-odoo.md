# Directory, Entra, Intune and Odoo

This page covers the Administration pages that bring **people, departments and devices** into RivetIT from the systems that already know them: Microsoft 365 / Entra ID (people and departments), Google Workspace (people), Intune (managed devices) and Odoo (employees and departments, and employee sign-in). It also covers the **Entra / Intune sync status** page, which shows the last run of every sync in one place.

| | |
|---|---|
| **Where to find it** | Click your name at the top right → **Administration** → **Settings**, then the **Integrations** tile. The tabs **Directory Sync**, **Device Sync** and **Odoo** are the ones on this page. The status page is **Settings → Entra / Intune sync status** (or the **Sync status** link on those tabs). |
| **Who can use it** | Administrators only. |
| **Turn it on** | Each sync is off until you connect the outside service, tick **Enabled** and save. Scheduled and incremental syncs are separate switches, also off by default. |

> **Example data, not a live connection.** The screenshots show made-up values: the all-zero tenant ID, an Odoo server at `odoo.summitridge.example` and invented people. **Everything on this page that talks to Microsoft is UNVERIFIED LIVE:** it was built and tested against a local mock of Microsoft Graph, never against a real tenant. Treat the first live sync as a test and use the maintainers' checklist in `docs/ENTRA_INTUNE_SETUP.md`. The Odoo connection was likewise tested against test doubles; the Odoo password-free sign-in addon needs a real Odoo 19 or 20 to prove.

**New in 26.10.** Directory Sync can run on a schedule and read only what changed (delta); it can also read Entra groups and license counts. There is a status page with **Preview** (a dry run) and **Full resync**, the client-secret expiry is tracked and alerted, Intune can read compliance policies and detected apps, and Odoo has employee **link checks**, a nightly sync and a Department Portal sign-in.

## What it's for

- Create and update employees (contacts) and departments from Entra ID or Google Workspace, so you do not type them twice.
- See Intune-managed devices next to your assets.
- Use Odoo as the source of truth for employees and departments, and let employees sign in to the portal through Odoo.
- Know when a sync stopped or when the Microsoft client secret is about to expire.

By default RivetIT **only reads** from Microsoft. It never writes to Entra or Intune unless you also switch on **Allow RivetIT to change Entra accounts** (off by default), which lets lifecycle workflow tasks and event rules disable an account or change group membership.

## A quick tour

### The Directory Sync tab

![The Microsoft 365 / Entra ID card with tenant, client ID, client secret, expiry date and the sync buttons](images/integrations/20-directory-microsoft-card.png)

*Figure 1 — **Settings → Integrations → Directory Sync**, the **Microsoft 365 / Entra ID** card. The tenant and client ID are the made-up all-zero values of the demo.*

The card is the one Microsoft connection RivetIT uses for both people and Intune devices. From the top:

| Field | What it is |
|---|---|
| **Tenant ID**, **Application (Client) ID** | From the app registration's Overview page in the Entra admin center. |
| **Client Secret** | Stored encrypted; the box shows "Stored - leave blank to keep current". |
| **Client secret expires on** | Optional but recommended. Administrators get an alert 30 days and 7 days before it expires, and when it has. **Look up expiry in Entra** reads it for you if the app has the optional `Application.Read.All` permission; a date you typed is never overwritten by a lookup. |
| **Enabled** | The connection switch. |
| **Sync users from Entra ID** | Turns the directory sync on. |
| **Save**, **Test Connection**, **Sync Now**, **Preview**, **Sync status** | **Test Connection** checks the sign-in and lists the permissions Microsoft granted. **Sync Now** runs it straight away. **Preview** does the whole run inside a transaction that is rolled back, so you see the real counts and nothing changes. **Sync status** opens the status page. |
| **Allow RivetIT to change Entra accounts** | Off by default. Needs two more application permissions (`User.ReadWrite.All`, `Group.ReadWrite.All`) that let the app change any user and any group in your tenant, so protect the secret. Every change is audited and RivetIT never deletes an account. |

![The Entra scheduled and incremental sync card](images/integrations/21-directory-scheduled.png)

*Figure 2 — **Entra scheduled and incremental sync**. Everything is off by default; nothing runs from cron until you switch it on and press **Save schedule**.*

- **Run the directory sync automatically** runs it every 1 hour up to once a day (never more often than every 15 minutes). It needs **Sync users from Entra ID** on.
- **Incremental sync (Graph delta query)** reads every user on the first run and then only what changed. A user deleted in Entra is archived (never deleted) and marked terminated, as for a disabled user. If Microsoft says the saved position is no longer valid, the run starts over with a full read by itself and says so in the log.
- **Sync Entra groups and their members** and **Sync license SKUs and who holds them** are separate switches with their own permissions (`Group.Read.All`, `Organization.Read.All`) and share the **Groups, licenses and Intune details run** interval (6 hours to a week, default once a day). **Sync groups**, **Preview groups**, **Sync licenses** and **Preview licenses** run them by hand.

![The Google Workspace card](images/integrations/22-directory-google.png)

*Figure 3 — **Google Workspace**: the service-account JSON key (stored encrypted and never shown again), a **Delegated Admin Email** (a real, non-suspended Workspace super admin) and an optional **Workspace Domain**. It needs a Google Cloud project with domain-wide delegation, which only your Google administrator can set up.*

![The field mapping tables for Microsoft 365 / Entra ID and Google Workspace](images/integrations/23-directory-field-mapping.png)

*Figure 4 — **Field Mapping** decides which provider fields are also written into contact fields (job title, phones). A field left "Not mapped" is never written. The email (and Google's org unit path) is always used to match people and to link departments, whatever the mapping says.*

![Recent Microsoft Directory Syncs showing a preview, a failed throttled run and two successful runs](images/integrations/24-directory-sync-log.png)

*Figure 5 — **Recent Microsoft Directory Syncs**. Each row shows the mode (full or delta and how many users were seen), the department and employee counts (created / updated / matched / skipped) and any error. A **preview** badge marks a dry run.*

### The Entra / Intune sync status page

![The status page with the client secret, the five syncs and their Sync now and Preview buttons](images/integrations/25-entra-status.png)

*Figure 6 — **Entra / Intune sync status**. (1) The client secret state (**Expires soon** here, 23 days left). (2) One row per sync: **Entra directory (people)**, **Intune devices**, **Entra groups**, **License SKUs** and **Intune compliance and apps**. (3) **Sync now** runs a sync. (4) **Preview** is the dry run.*

For each sync the page shows whether it is on, its schedule, the last real run (when, cron or manual, mode and counts), the classified error with the last success beside it, and when the next run is due. **Full resync** (under the directory row when incremental sync is on) throws away the saved delta position and reads everyone again. Previews are listed separately and never count as a healthy run for the stalled-sync alerts, so a preview cannot make a dead sync look alive. The license, Intune compliance and group tables below fill in only after those syncs have really run against a tenant, so they are empty in the demo.

Failures are named in words: **Sign-in failed** (wrong tenant, client ID or secret, or an expired secret), **Admin consent missing** (it names the permission), **Throttled by Microsoft**, **Could not reach Microsoft**, **Not available for this tenant** (no Intune), **Unexpected response** and **Time limit reached** (a run is limited to 2 minutes).

### The Device Sync tab (Intune)

![The Intune Sync card with the sync switch and the compliance and apps switch](images/integrations/26-device-sync-intune.png)

*Figure 7 — **Settings → Integrations → Device Sync**, **Intune Sync**. It uses the Microsoft connection from Directory Sync, so tenant, client ID and secret are entered only once. **Sync devices from Intune** turns the sync on (it needs `DeviceManagementManagedDevices.Read.All` and a tenant that has Intune). **Also read compliance policy states and detected apps per device** is a second switch, off by default, that reads up to 200 devices per run.*

![Recent Intune Syncs](images/integrations/27-device-sync-log.png)

*Figure 8 — **Recent Intune Syncs** (created / updated / matched / skipped devices and errors). The **Intune Devices module** card above it controls whether the "Intune Devices" menu item shows for technicians; that is independent of the connection.*

The tab also holds the **ManageEngine Mobile Device Manager Plus** connection for phones and tablets; see [Managed Devices Overview and Alerts](50-managed-devices-overview-and-alerts.md).

### The Odoo tab

![The Odoo tab: summary tiles, the connection form and the sync log](images/integrations/28-odoo-tab.png)

*Figure 9 — **Settings → Integrations → Odoo**. (1) The tab. (2) The **Odoo** connection card, below the summary tiles for employees linked, departments linked, Odoo sign-in logins and the last sync.*

The connection takes the **Base URL**, **Database Name**, **Username** and an **API Key**, and **API Protocol**: **Automatic** switches to the newer JSON-2 interface once **Test Connection** succeeds over it (Odoo 19 or later, an `https://` address) and otherwise stays on JSON-RPC; you can also pin JSON-RPC. Tick **Enabled**, **Save**, **Test Connection**, then **Sync Now**. **Field Mapping** (below the sign-in card) chooses which Odoo fields (job title, work and mobile phone, work email) are also written into the contact.

![Odoo employee links: connected to, accepted target, last check and link counts](images/integrations/29-odoo-employee-links.png)

*Figure 10 — **Odoo employee links** show which Odoo employee each person is. **Check now** compares every link with Odoo and flags names that changed, links that were re-pointed and employees missing in Odoo.*

Links start as "not checked yet". After **Check now** you **Confirm**, **Relink**, **Unlink** or mark **No Odoo record**, one at a time or in bulk. If the connection points at a different Odoo database from the one the links were made against, directory sync stays blocked until the links check out or you type **ACCEPT** with a reason. The training chapters use these links for Odoo PIN sign-in at the kiosk (see [Training Overview and Permissions](40-training-overview-and-permissions.md)).

![The Odoo Department Portal sign-in card, off by default](images/integrations/30-odoo-sso.png)

*Figure 11 — **Odoo Department Portal sign-in**, off by default. It needs the `rivetit_sso` addon installed in Odoo 19 or 20 (ready-made zips are in `odoo_addons/`, see `docs/ODOO_PORTAL_SSO.md`), an **Integration ID**, an **Odoo company ID** and a dedicated secret of 32 or more characters. The directory-sync API key is never used for sign-in. Without it employees can still sign in with the methods set on the Identity provider page.*

![Recent Odoo Syncs with one failed and two successful runs](images/integrations/31-odoo-nightly-and-log.png)

*Figure 12 — **Recent Odoo Syncs**. Above it, **Nightly Odoo directory sync** runs the same sync every night at 4:30, followed by the link check, and tells administrators when it fails. It is refused while the connection points at an unaccepted database.*

## Common tasks

### Connect Microsoft 365 / Entra ID (first time)

1. In the Entra admin center create an **App registration** (single tenant is fine; no redirect address is needed), and copy the **Directory (tenant) ID** and **Application (client) ID**.
2. Under **Certificates & secrets** create a client secret and copy its **Value** at once. Note the expiry date.
3. Under **API permissions** add **Application permissions** for Microsoft Graph (not Delegated): `User.Read.All` for the directory, `DeviceManagementManagedDevices.Read.All` for Intune, and only if you will switch them on `Organization.Read.All` (licenses), `Group.Read.All` (groups) and `Application.Read.All` (expiry lookup). Press **Grant admin consent**; every row must show "Granted".
4. In RivetIT open **Settings → Integrations → Directory Sync**, enter the tenant ID, client ID and secret and the expiry date, tick **Enabled** and **Save**, then **Test Connection**.
5. Tick **Sync users from Entra ID**, **Save**, then press **Preview** and read the counts before pressing **Sync Now**.
6. To keep it current, switch on **Run the directory sync automatically** (and **Incremental sync**) in the scheduled card and **Save schedule**.

### Run a sync and read the result

1. On the status page press **Preview** next to the sync you care about. The counts are real, nothing is changed.
2. Press **Sync now** to apply it.
3. If a row says **failed**, the message names the cause (see the list above). Fix it and run again. The administrators also get an alert when a sync stalls or fails, and when the secret is close to expiring.

### Connect Odoo

1. In Odoo create an API key for an integration user.
2. Open **Settings → Integrations → Odoo**, enter the **Base URL**, **Database Name**, **Username** and **API Key**, tick **Enabled** and **Save**.
3. Press **Test Connection**, then **Sync Now**. Employees and departments appear as contacts and departments, with links.
4. Open **Odoo employee links**, press **Check now** and settle anything flagged. Switch on **Run the Odoo directory sync every night at 4:30** if you want it automatic.

## Reference

| Setting | Default |
|---|---|
| Directory sync interval | 6 hours when automatic is on (1 hour to once a day; never faster than 15 minutes) |
| Groups, licenses, Intune details interval | Once a day (6 hours to a week) |
| Intune compliance and apps | Up to 200 devices per run |
| Group member lists | Up to 300 groups per run |
| Odoo nightly sync | 4:30 when switched on; off by default |
| Odoo API protocol | Automatic |
| Sync run time limit | 2 minutes |

Permissions summary for the Microsoft app registration (Application permissions, with admin consent):

| Permission | Needed for |
|---|---|
| `User.Read.All` | Directory sync |
| `DeviceManagementManagedDevices.Read.All` | Intune devices (and compliance and apps) |
| `Organization.Read.All` | License sync |
| `Group.Read.All` | Group sync |
| `Application.Read.All` | **Look up expiry in Entra** (optional) |
| `User.ReadWrite.All`, `Group.ReadWrite.All` | Only for **Allow RivetIT to change Entra accounts** |

## Tips and good practice

- Always **Preview** a new kind of sync first.
- Put the client secret's expiry in your own calendar as well; an expired secret shows up as **Sign-in failed**.
- Grant only the permissions for the switches you turn on.
- **Note.** A mailbox rename in Microsoft updates the person they belong to instead of creating a second contact, because the sync remembers which Entra user each contact came from.
- **Note.** The demo has no real tenant, so the group, license and Intune compliance tables on the status page are empty.
- **Per-client tenants are not available.** RivetIT uses one Microsoft connection for the whole installation.

## Related guides

- [Automation and Event Rules](100-automation-and-event-rules.md)
- [Webhooks, Chat and Notifications](101-webhooks-chat-and-notifications.md)
- [People Import and Employee Workflows](23-people-import-lifecycle-workflows-and-org-chart.md)
- [Managed Devices Overview and Alerts](50-managed-devices-overview-and-alerts.md)
- [Sign-in Security and Single Sign-on](81-sign-in-security-and-single-sign-on.md)
