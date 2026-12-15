# Integrations page: settings reference (part 2)

This part covers **Administration → Settings → Integrations**, the page where RivetIT connects to outside systems it reads from: third-party RMM tools, Comet backup, Sophos Central firewalls, UniFi, Microsoft 365 / Entra ID, Google Workspace, Odoo and Intune device sync. [Part 1](09-integrations-automation-ai-a.md) covers Automation, AI, Chat, Webhooks, Remote MCP and Reporting.

**How to read this chapter.** One table per tab section: label as on screen, the real default from the code, and what it does. Settings that can cost you data, expose a secret or change an outside system have a detailed block, linked with **Details**. Task guides: [Intune, MDM, UniFi, backups and third-party RMM](../55-intune-mdm-unifi-backups-and-third-party-rmm.md), [Directory, Entra, Intune and Odoo](../102-directory-entra-intune-and-odoo.md) and [Administration: the endpoint agent](../56-administration-endpoint-agent.md).

> **Not verified live.** No external system was contacted. The tabs were opened in the demo and nothing was saved. The demo's RMM, Comet, UniFi and Sophos rows point at made-up or local addresses, so their status badges (for example "Cannot reach server" for Comet) are expected. Examples are example data.

**Where:** Administration → Settings → Integrations (tile in *Connections & data*). The tabs are RMM, Backups, Firewalls, UniFi, Directory Sync, Odoo and Device Sync; the address `settings_integrations.php?tab=rmm` (or `backups`, `firewalls`, `unifi`, `directorysync`, `odoo`, `devicesync`) opens one directly. **Permission:** Administrator for the page. The Microsoft, Google, Odoo and Intune forms additionally require the `module_client` permission module at Full level (level 3), which administrators have. **Secrets:** every key, secret and password field is stored encrypted and never shown again; leave the field blank when editing to keep the stored value.

## RMM tab

**Turn on:** **Enable RMM module**. The next four cards appear only when the module is on. Third-party RMM connections feed the Assets list; the built-in endpoint agent has its own page.

![The RMM tab of Integrations](../images/reference/integrations/03-integrations-rmm.png)

*Figure 1: RMM tab. (1) The module switch. Below it: Connect/Remote Preference, Automatic Ticket Creation, Alert tickets, Device Metrics, the integrations list, Client mapping, Stale assets and the Recent Sync Log.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Enable RMM module (shows RMM features in asset and department pages)** <!--f:settings_integrations.php#config_module_enable_rmm--> | Off | Shows RMM data and the cards below. Turn on before adding a connection. |
| **Prefer Tactical RMM for Connect/Remote when a device is tracked by multiple RMMs** <!--f:settings_integrations.php#config_rmm_prefer_tactical--> | On | If a device is in both Tactical RMM and Level.io, Tactical wins for the Connect button and status. Off: whichever synced or was linked most recently is shown. |
| **Critical, Error, Warning, Info** (Automatic Ticket Creation; field `auto_ticket_severities[]`) | None ticked | New RMM alerts at a ticked severity create a ticket automatically. Nothing ticked: no automatic tickets, only the ones you make from an alert by hand. [Details](#automatic-ticket-creation) |
| **Category for alert tickets** <!--f:settings_integrations.php#alert_ticket_category_id--> | No category | Ticket category for tickets made from alerts, both automatic and manual. Must be an active Ticket category. [Details](#alert-ticket-category-and-routes) |
| **When the alert is** <!--f:settings_integrations.php#route_when[]--> | none | Route condition: a kind of check (disk, service, patch, pending reboot, agent update, log rule, change monitor), a source (RivetIT agent, Tactical, Level, Action1, Sophos Central) or a severity. |
| **Category** (route) <!--f:settings_integrations.php#route_category[]--> | none | Category used when the route matches. Must be an active Ticket category. |
| **Priority** (route) <!--f:settings_integrations.php#route_priority[]--> | Keep the usual | High, Medium or Low for tickets that match this route, or leave the usual priority. |
| **Collect device performance metrics** <!--f:settings_integrations.php#config_enable_device_metrics--> | Off | Records CPU, memory, disk and network history for RMM-linked assets (Performance tab). Needs the `cron/metrics_collect.php` cron entry. Off stops collecting but keeps what is recorded. |
| **Collection interval (seconds)** <!--f:settings_integrations.php#config_metrics_collect_interval_seconds--> | 300 | Wanted spacing between samples. Range 60 to 3600. The cron schedule is the real floor: 300 on a 15-minute cron still collects every 15 minutes. |
| **Keep full-resolution samples (days)** <!--f:settings_integrations.php#config_metrics_raw_retention_days--> | 14 | Range 1 to 365, and never more than the hourly value. Older samples are rolled up to hourly. [Details](#device-metrics-retention) |
| **Keep hourly rollups (days)** <!--f:settings_integrations.php#config_metrics_hour_retention_days--> | 90 | Range 1 to 3650. Daily rollups are kept indefinitely. |
| **Retire assets whose RMM agent has been silent for** (switch) <!--f:settings_integrations.php#stale_asset_retire_enabled--> | Off | Archives (never deletes) assets whose agent has not reported. Retired assets wait in a review list; a device that reports again is restored. [Details](#stale-assets) |
| **Retire assets whose RMM agent has been silent for** (days) <!--f:settings_integrations.php#stale_asset_retire_days--> | 90 | Days of silence before retiring. Range 7 to 3650. |

### Add or edit an RMM integration

The **Add Integration** pop-up connects Tactical RMM, Level.io or Action1. (Sophos Central uses the same save routine from the Firewalls tab.)

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Provider Type** <!--f:settings_integrations.php#integration_type--> | Tactical RMM | Choice of Tactical RMM, Level.io or Action1. The labels below change with it. Sophos Central is added on the Firewalls tab. |
| **Integration Name** <!--f:settings_integrations.php#integration_name--> | empty | A label such as "Primary Tactical RMM". Required. |
| **API URL** <!--f:settings_integrations.php#integration_api_url--> | empty | The vendor's API base address. Must be a valid https address, or the save is refused. [Details](#rmm-api-url-and-key) |
| **Dashboard / Web URL** <!--f:settings_integrations.php#integration_web_url--> | empty | The browser dashboard used by the Connect button. For Level.io this field holds the optional organization slug instead. |
| **API Key** (Client ID for Action1 and Sophos) <!--f:settings_integrations.php#integration_api_key--> | empty | Required for a new connection. Tactical: Settings → Global Settings → API Keys. Level.io: Settings → API Keys. Action1: Automation → API → Add API Credential. |
| **Client Secret** <!--f:settings_integrations.php#integration_client_secret--> | empty | Shown only for Action1 and Sophos Central. Required for a new one. |
| **Enabled** <!--f:settings_integrations.php#integration_enabled--> | On | Off keeps the connection but stops syncing and alerts from it. Shared by the RMM, Sophos and UniFi pop-ups. |
| **Default Department** (Sophos pop-up) <!--f:settings_integrations.php#integration_default_client_id--> | None | New firewalls from the connection are assigned to this department; override per device in the mapping table. |

#### Automatic Ticket Creation
- **What it affects:** how many tickets your RMM alerts create. Each ticked severity makes a ticket for every new alert.
- **Default:** none ticked (empty).
- **Example:** tick Critical and Error only; Warning and Info stay as alerts on the Managed devices page.
- **If set badly:** ticking Info or Warning on a noisy fleet floods the queue. The status line under the Alert tickets card restates the effect in words before you save.
- **See also:** [Managed devices overview and alerts](../50-managed-devices-overview-and-alerts.md).

#### Alert ticket category and routes
- **What it affects:** the category (and optionally priority) of tickets made from alerts. The most specific route wins: kind of check first, then source, then severity, then the default category.
- **Default:** No category and no routes.
- **Example (demo, Figure 2):** a route "Critical, High priority" with the category still "Choose...". A route with no category is rejected on save.
- **If set badly:** up to 50 routes; two routes with the same "When" choice, an unknown value or a deleted category reject the whole save and nothing is changed. The **Create a Maintenance category and use it** button adds a Ticket category called Maintenance and makes it the default.

![The Alert tickets card with a default category and one route](../images/reference/integrations/04-rmm-alert-tickets.png)

*Figure 2: Alert tickets. Example data.*

#### Device metrics retention
- **What it affects:** database size and how far back the Performance charts go.
- **Default:** 14 days full resolution, 90 days hourly, daily forever.
- **If set badly:** full-resolution days are forced down to the hourly value if you enter more, so raw samples never outlive their rollups. Long values on a large fleet grow the database.

#### Stale assets
- **What it affects:** asset records for machines whose RMM agent stopped reporting (retired laptops, rebuilt servers).
- **Default:** Off, 90 days.
- **Example:** 120 days: an asset last seen in August is archived in December and listed under Stale assets with **Restore** and **Confirm** buttons.
- **If set badly:** too short a period retires machines that are only on long leave; they come back automatically when the agent reports again. Nothing is deleted.

#### RMM API URL and key
- **What it affects:** where RivetIT sends the API key, and whether syncs work.
- **Default:** empty. Plain http is refused: "API URL must be a valid HTTPS URL".
- **Example (made up):** `https://api.rmm.example.test` (Tactical; newer versions use `/api/v3`), `https://api.level.io` for Level.io (the `/v2` prefix is added), `https://app.action1.com/api/3.0` for Action1.
- **If set badly:** a wrong URL shows as failed runs in the Recent Sync Log. **Note:** the demo's seeded Tactical row points at a local `http://` address, which the form would not accept today; it was loaded directly.
- **See also:** [Intune, MDM, UniFi, backups and third-party RMM](../55-intune-mdm-unifi-backups-and-third-party-rmm.md).

## Backups tab (Comet)

**Turn on:** **Enable Comet Backup integration**, in its own **Comet Backup Module** card with its own **Save Module Settings** button. **Permission:** Administrator.

![The Backups tab with the Comet settings](../images/reference/integrations/05-integrations-backups.png)

*Figure 3: Backups tab. The module card on top, then the credentials card (dimmed while the integration is off), then the department mapping. The error line and "Cannot reach server" badge are expected in the demo.*

The tab has two forms. The switch saves alone (it touches nothing else, so credentials and mappings are never wiped); everything below it is saved with **Save & Test Connection**. While the switch is off, the Backups page, backup alerts, the cron poll and the webhook are inactive and the second card is disabled.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Enable Comet Backup integration** <!--f:settings_integrations.php#config_comet_enabled--> | Off | Turns on reading backup jobs from Comet Server and the Backups page (tabs Overview, Jobs, Storage, Devices, Verification). Its own card and Save button. Off also switches off backup alerts, the cron poll and the webhook; saved credentials and mappings are kept. |
| **Server URL** <!--f:settings_integrations.php#config_comet_server_url--> | `http://10.1.0.35:8060` (database default; replace it) | Address of your Comet Server. |
| **Admin Username** <!--f:settings_integrations.php#config_comet_admin_user--> | empty | A Comet admin account for the API. |
| **Admin Password** <!--f:settings_integrations.php#config_comet_admin_pass--> | empty | Stored encrypted. Blank keeps the saved one. |
| **TOTP Secret** <!--f:settings_integrations.php#config_comet_totp_secret--> | empty | The base32 secret of the admin's authenticator, only if that account uses two-factor sign-in. RivetIT then generates the codes itself. |
| **Webhook Secret** <!--f:settings_integrations.php#config_comet_webhook_secret--> | empty | Comet sends it in the `X-Comet-Secret` header with each job event. Shown in clear so you can copy it into Comet. [Details](#comet-webhook-secret) |
| **Verify the Comet server's TLS certificate (recommended)** <!--f:settings_integrations.php#comet_verify_tls--> | On | Checks the certificate of an `https://` Comet URL. Off shows a warning on the card and logs one on every cron run. [Details](#comet-tls-verification) |
| **CA bundle path (optional)** <!--f:settings_integrations.php#comet_ca_bundle--> | empty (system trust store) | Full path of a PEM file with the CA, or the self-signed certificate, that signed the Comet server's certificate, for example `/etc/ssl/certs/comet-ca.pem`. Used only while verification is on, and only if the file exists and is readable. |
| **Auto-create tickets on a failed or missed backup** <!--f:settings_integrations.php#config_comet_auto_ticket--> | Off | One ticket per device, closed automatically when a backup succeeds. Off: the alert still shows on the Backups page. [Details](#comet-auto-tickets) |

The Department to Comet user mapping table below is saved with its own button; it has one drop-down per department (`comet_map[...]`) and is not a settings field.

#### Comet webhook secret
- **What it affects:** whether RivetIT accepts job events posted to `/comet_webhook.php`.
- **Default:** empty, which skips verification: anyone who can reach the address could post events.
- **Example (made up):** a 32-character random string, the same in Comet's webhook setup (event Job Completed 4201, custom header `X-Comet-Secret`).
- **If set badly:** a mismatch makes Comet's events be refused.

#### Comet TLS verification
- **What it affects:** whether the admin password, TOTP code and session key sent to Comet are protected against interception and impersonation.
- **Default:** On (a missing value counts as on).
- **Example (made up):** a private CA: set **CA bundle path** to `/etc/ssl/certs/comet-ca.pem` and keep the switch on.
- **If set badly:** Off lets anyone on the network path read or alter the traffic. On with a private certificate and no CA bundle makes every Comet call fail and the card shows "Cannot reach server".

#### Comet auto tickets
- **What it affects:** the ticket queue.
- **Default:** Off.
- **If set badly:** On with many devices that miss backups at night creates a ticket for each one; they close themselves when a backup works.

## Firewalls tab (Sophos Central)

The tab has a connection list, a Firewall to Department mapping table and a sync log. The **Add Connection** pop-up is the shared RMM pop-up fixed to type Sophos Central.

![The Firewalls tab](../images/reference/integrations/06-integrations-firewalls.png)

*Figure 4: Firewalls tab (example data).*

The pop-up fields are the same as the RMM pop-up and share its markers in the table above: **Connection Name** (`integration_name`), **API Entry Point** (fixed Sophos endpoint, leave as is), **Client ID** (`integration_api_key`, single-tenant credentials from Sophos Central → Global Settings → API Credentials), **Client Secret**, **Default Department** and **Enabled**. See [Intune, MDM, UniFi, backups and third-party RMM](../55-intune-mdm-unifi-backups-and-third-party-rmm.md).

## UniFi tab

**Turn on:** **Enable UniFi module**. UniFi sites are matched to departments by name (case-insensitive); mismatched sites can be mapped or skipped in the Site to Department table.

![The UniFi tab](../images/reference/integrations/07-integrations-unifi.png)

*Figure 5: UniFi tab (example data).*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Enable UniFi module** <!--f:settings_integrations.php#config_module_enable_unifi--> | Off | Syncs access points and switches to Assets, Wi-Fi SSIDs to Credentials and networks to Networks. |
| **Controller Host / IP** (pop-up) <!--f:settings_integrations.php#integration_host--> | empty | Hostname or IP of the UniFi OS device (UDM, Cloud Key). Local connection type only; cloud connections use `api.ui.com`. |
| **Port** (pop-up) <!--f:settings_integrations.php#integration_port--> | 443 | Range 1 to 65535. |
| **Verify SSL certificate** (pop-up) <!--f:settings_integrations.php#integration_verify_ssl--> | Ticked in the pop-up; stored 1 for cloud | Untick for a controller with a self-signed certificate. [Details](#unifi-verify-ssl) |

The pop-up also has **Name**, **API Key** (UniFi OS → Settings → Control Plane → Integrations → API Key) and **Enabled**, which use the same markers as the RMM pop-up.

#### UniFi verify SSL
- **What it affects:** whether RivetIT checks the controller's certificate before sending the API key.
- **Default:** On.
- **If set badly:** Off allows a man-in-the-middle on your network to capture the API key. Prefer installing a trusted certificate.

## Directory Sync tab

This tab holds the one Microsoft 365 connection used by both the Entra user sync and Intune (the Device Sync tab only has its own switch), the Entra schedule, Google Workspace and the field mapping.

### Microsoft 365 / Entra ID

![The Microsoft 365 / Entra ID card](../images/integrations/20-directory-microsoft-card.png)

*Figure 6: Microsoft 365 / Entra ID (from the directory guide). Example data.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Tenant ID** <!--f:settings_integrations.php#tenant_id--> | empty | Your directory (tenant) ID. Changing it clears the cached token and the saved delta token. |
| **Client Secret** <!--f:settings_integrations.php#client_secret--> | empty | The app registration's secret value. Stored encrypted; blank keeps it. Saving a new one clears the recorded expiry date. [Details](#entra-client-secret-and-expiry) |
| **Client secret expires on** <!--f:settings_integrations.php#secret_expires_at--> | empty | Optional but recommended date. Administrators are alerted 30 days and 7 days before it, and when it has passed. **Look up expiry in Entra** needs the optional `Application.Read.All` permission. |
| **Enabled** (Entra, Google and Odoo forms) <!--f:settings_integrations.php#enabled--> | Off | Turns that connection on. Also passed (hidden) by the Device Sync form so saving it does not change this switch. |
| **Sync users from Entra ID** <!--f:settings_integrations.php#directory_sync_enabled--> | Off | Reads users into People. Needs the `User.Read.All` application permission with admin consent. |
| **Allow RivetIT to change Entra accounts** <!--f:settings_integrations.php#config_entra_allow_writes--> | Off | Lets lifecycle workflow tasks create accounts, disable sign-ins, revoke sessions and add users to groups. Administrators only. [Details](#allow-rivetit-to-change-entra-accounts) |
| **Run the directory sync automatically** <!--f:settings_integrations.php#directory_cron_enabled--> | Off | Runs the user sync from cron. Needs Sync users on and a saved connection. |
| **How often** <!--f:settings_integrations.php#directory_cron_interval_min--> | Every 6 hours | Choices: every hour, 3, 6, 12 hours, once a day. |
| **Incremental sync (Graph delta query)** <!--f:settings_integrations.php#directory_delta_enabled--> | Off | First run reads everyone and saves a token; later runs read only changes. A user deleted in Entra is archived like a disabled one. Turning it off drops the token. |
| **Sync Entra groups and their members** <!--f:settings_integrations.php#groups_sync_enabled--> | Off | Needs `Group.Read.All` with admin consent. |
| **Sync license SKUs and who holds them** <!--f:settings_integrations.php#licenses_sync_enabled--> | Off | Needs `Organization.Read.All` and `User.Read.All`. |
| **Groups, licenses and Intune details run** <!--f:settings_integrations.php#extras_interval_min--> | Once a day | Choices: every 6 or 12 hours, once a day, once a week. |

The **Application (Client) ID** field and the buttons Save, Test Connection, Sync Now and Preview sit in the same card. Press **Preview** before the first real sync: it changes nothing. The page itself says live behaviour against Microsoft is unverified.

#### Entra client secret and expiry
- **What it affects:** every Microsoft sync (users, groups, licenses, Intune). Entra secrets expire (commonly after 6 to 24 months) and then every sync fails.
- **Default:** none. Stored encrypted with the app key.
- **Example:** secret created 1 March with 12-month life: enter 2027-03-01 so the 30 and 7-day alerts reach the administrators.
- **If set badly:** no date means no early warning; an expired secret shows as a failed Last test with an error label.
- **See also:** [Directory, Entra, Intune and Odoo](../102-directory-entra-intune-and-odoo.md).

#### Allow RivetIT to change Entra accounts
- **What it affects:** the write permissions you give the app registration (`User.ReadWrite.All`, `Group.ReadWrite.All`) and what workflows may do with them. RivetIT never deletes accounts; every change is audited.
- **Default:** Off. Everything else on the page only reads.
- **If set badly:** On widens the app registration to change or disable any user and group in your tenant, so protect its client secret like an administrator password.

![The Entra schedule card](../images/integrations/21-directory-scheduled.png)

*Figure 7: Entra scheduled and incremental sync (from the directory guide).*

### Google Workspace

![The Google Workspace card](../images/integrations/22-directory-google.png)

*Figure 8: Google Workspace (from the directory guide). Example data.*

Uses a service account with domain-wide delegation for the scopes `admin.directory.user.readonly` and `admin.directory.orgunit.readonly`. This must be arranged in the Google Cloud and Workspace consoles; RivetIT cannot do it for you.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Service Account JSON** <!--f:settings_integrations.php#service_account_json--> | empty | Paste the full downloaded key file. It must contain `client_email` and `private_key` or the save is refused. Stored encrypted, never shown again. |
| **Delegated Admin Email** <!--f:settings_integrations.php#delegated_admin_email--> | empty | A real, non-suspended Workspace super admin; Google requires it for delegation. |
| **Workspace Domain** <!--f:settings_integrations.php#workspace_domain--> | empty (all domains) | Limit the sync to one domain. Leave blank for every domain of the customer. |

Its **Enabled** switch uses the shared `enabled` marker above.

## Odoo tab

![The Odoo tab](../images/integrations/28-odoo-tab.png)

*Figure 9: Odoo tab (from the directory guide). Example data.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Base URL** <!--f:settings_integrations.php#base_url--> | empty | Your Odoo address, such as `https://yourcompany.example`. https is needed for JSON-2. |
| **Database Name** <!--f:settings_integrations.php#database_name--> | empty | The Odoo database. |
| **Username** <!--f:settings_integrations.php#username--> | empty | The Odoo user the sync signs in as. |
| **API Key** <!--f:settings_integrations.php#api_key--> | empty | An Odoo API key for that user. Stored encrypted; blank keeps it. |
| **API Protocol** <!--f:settings_integrations.php#api_protocol--> | Automatic (JSON-2 when available) | Automatic stays on JSON-RPC until Test Connection succeeds over JSON-2 (Odoo 19 or later, https). "JSON-RPC (legacy, pinned)" stops trying JSON-2. Needs the database update. |
| **Integration ID** <!--f:settings_integrations.php#sso_client_id--> | empty | Name of the sign-in integration, for example `rivetit-department-portal` (up to 200 characters). Part of Odoo Department Portal sign-in. |
| **Odoo company ID** <!--f:settings_integrations.php#sso_company_id--> | empty | Only active employees of this Odoo company can sign in. |
| **Dedicated integration secret** <!--f:settings_integrations.php#sso_secret--> | empty | A random 32 to 256 character secret shared with the `rivetit_sso` addon in Odoo. Enter a new one to rotate. [Details](#odoo-sign-in-secret) |
| **Enable Odoo sign-in** <!--f:settings_integrations.php#sso_enabled--> | Off | Lets employees sign in to the department portal through Odoo. Needs the `rivetit_sso` addon in Odoo 19 or 20 and an enabled https directory integration first. |

The Odoo **Enabled** switch uses the shared `enabled` marker above. The Odoo write action in automation is a stub: see Automation in part 1.

![The Odoo Department Portal sign-in card](../images/integrations/30-odoo-sso.png)

*Figure 10: Odoo Department Portal sign-in (from the directory guide). Example data.*

#### Odoo sign-in secret
- **What it affects:** the trust between Odoo and the portal sign-in handoff.
- **Default:** none; the field refuses fewer than 32 characters.
- **Example:** generate it in Odoo (Settings, RivetIT SSO, **Generate a secret**) and paste it here.
- **If set badly:** a mismatch makes sign-in fail; whoever has the secret can forge a sign-in for any employee of that company, so keep it out of chat and tickets.
- **See also:** [Directory, Entra, Intune and Odoo](../102-directory-entra-intune-and-odoo.md).

## Device Sync tab (Intune)

![The Device Sync tab with the Intune cards](../images/integrations/26-device-sync-intune.png)

*Figure 11: Device Sync (from the directory guide). Example data.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Enable Intune Devices module (shows the "Intune Devices" menu item for technicians)** <!--f:settings_integrations.php#config_module_enable_intune--> | Off | Shows the menu item. Independent of the connection and of the sync switch. |
| **Sync devices from Intune** <!--f:settings_integrations.php#intune_sync_enabled--> | Off | Reads managed devices into Assets through the Microsoft connection on Directory Sync. Needs `DeviceManagementManagedDevices.Read.All` and a tenant with Intune. |
| **Also read compliance policy states and detected apps per device** <!--f:settings_integrations.php#intune_details_enabled--> | Off | Extra Graph calls per device; each run reads up to 200 devices (never-read first, then oldest), on the schedule set on Directory Sync. |

Sync Now and Preview run with a two-minute limit; Preview changes nothing.
