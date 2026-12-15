# Users, roles, sign-in security, compliance and audit: settings reference (part B)

Part B of the chapter that starts in [part A](04-users-roles-and-security-a.md) (Security, Users, Roles, API Keys, Identity provider). Same layout: a table per page, detailed blocks for the settings that matter. All pages are for administrators only.

## Single sign-on provider

**Where:** Administration → Single sign-on provider (the menu entry is shown only while **Show Quality** is on in Settings → Modules). **Permission:** Administrator. **Turn on:** the switch on the page; the server's base URL must be set (it forms the issuer address).

Here RivetIT is the sign-in provider for your separate quality system (Datum). The page also lists addresses to give that system, the signing key and recent sign-in activity.

![The Single sign-on provider page](../images/admin-accounts/35-sso-provider.png)

*Figure 11: Single sign-on provider settings.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Single sign-on is on** <!--f:sso_provider.php#enabled--> | Off | Kill switch: off ends sign-ins and token exchanges at once and hides the portal button. [Details](#single-sign-on-is-on). |
| **Let administrators open Quality** <!--f:sso_provider.php#allow_admins--> | On | Adds **Open Quality** to the administrator account menu; administrators sign in as themselves with no department. |
| **Longest portal sign-in age (minutes)** <!--f:sso_provider.php#max_auth_age--> | 480 | Older portal sessions must sign in again before Quality opens. 5 to 1440. |
| **ID token lifetime (seconds)** <!--f:sso_provider.php#id_token_ttl--> | 300 | How long the identity token the quality system receives is valid. 60 to 600. |
| **Access token lifetime (seconds)** <!--f:sso_provider.php#access_token_ttl--> | 300 | How long the access token is valid. 60 to 600. No refresh tokens are issued; codes last 60 seconds and cannot be changed. |
| **Redirect URIs (one per line)** <!--f:sso_provider.php#redirect_uris--> | empty | Exact return addresses of the quality system, per API key: no wildcards, HTTPS (http only for localhost), at most 10. |
| **Login address for the portal button** <!--f:sso_provider.php#login_url--> | empty | Where **Open Quality** sends the browser. HTTPS. Blank hides the button; needs at least one redirect URI first. |
| **Also share the person's display name** <!--f:sso_provider.php#allow_profile--> | Off | Shares the `profile` scope (display name). E-mail, phone and PIN are never shared. |

#### Single sign-on is on

- **What it affects:** every Quality sign-in and token exchange, and the portal **Open Quality** button.
- **Default:** off. It will not switch on if the server's base URL is missing.
- **Example:** after registering Datum's redirect address, tick it and save; test **Open Quality**.
- **If set badly:** left off after an incident drill, Quality sign-in silently fails for everyone. The numbers fields are all-or-nothing: one value out of range and nothing is saved.
- **See also:** [Let people open the quality system](../83-quality-module-and-sso-provider.md#let-people-open-the-quality-system-single-sign-on-provider). Registration needs an API key with the `sso` option first.

## Quality

**Where:** Administration → Quality (the menu entry is shown only while **Show Quality** is on in Settings → Modules; switch it on there first). **Permission:** Administrator. **Turn on:** this page is the master switch (also in Settings → Modules); everything is off until you turn it on.

![The Quality module and schedule form](../images/admin-accounts/31-quality-health-and-module.png)

*Figure 12: Quality health, module and schedule.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Quality is on** <!--f:quality.php#module_enabled--> | Off | Master switch for portal pages, the event endpoint, the scheduled sync and sign-in to the quality system. [Details](#quality-is-on). |
| **Send events to the QMS** <!--f:quality.php#events_enabled--> | Off | Sends assignments, completions, people and departments, signed. Needs the outbound secret and a saved connection. |
| **Accept events from the QMS** <!--f:quality.php#inbound_enabled--> | Off | Lets the QMS post signed events. Needs the inbound secret and an API key with `quality:events`. |
| **Sync every (minutes)** <!--f:quality.php#sync_interval--> | 5 | How often the scheduled sync runs. 1 to 1440. |
| **Reconcile every (hours)** <!--f:quality.php#reconcile_interval--> | 24 | How often a full comparison runs. 1 to 720. |
| **Re-sign-in age (min)** <!--f:quality.php#reauth_minutes--> | 15 | A person needs a sign-in younger than this (or their password) to acknowledge a document or answer an action. 1 to 120. |
| **Connect timeout (s)** <!--f:quality.php#connect_timeout--> | 3 | Seconds to wait to connect to the QMS. 1 to 15. |
| **Total timeout (s)** <!--f:quality.php#total_timeout--> | 10 | Seconds for a whole call. 2 to 60. |
| **All departments may use Quality** <!--f:quality.php#all_departments--> | Off | Otherwise only the departments ticked in the Departments list may use it. |
| **QMS address** <!--f:quality.php#qms_url--> | empty | HTTPS address of the quality system. Checked on save and before each call; a private-network QMS must sit inside an allowed internal network (Webhooks settings). |
| **Token address (optional)** <!--f:quality.php#token_url--> | `<address>/api/v1/oauth/token` | Where RivetIT gets its access token; must be on the same host as the QMS address. |
| **Client secret** <!--f:quality.php#client_secret--> | empty | The secret RivetIT uses to sign in to the QMS, stored encrypted. Blank keeps the saved one. Up to 512 characters. [Details](#client-secret-and-signing-secrets). |
| **Remove the saved secret** <!--f:quality.php#clear_secret--> | Off | Tick and save to delete the saved client secret. |
| **Scope** <!--f:quality.php#scope--> | `quality:read quality:write` | Access words requested from the QMS. Letters, digits and `: _ . -`, up to 255 characters. |
| **Departments** (list) <!--f:quality.php#departments[]--> | none ticked | People in a ticked department may use Quality when the module is on. Unticked departments lose access at once. |
| **Features** (list) <!--f:quality.php#features[]--> | all off | Switch each part separately: My tasks, Documents to acknowledge, Required training, Corrective actions, Notifications, History, Department reporting, Kiosk. |

#### Quality is on

- **What it affects:** the portal Quality pages, the inbound event endpoint, the scheduled sync and Quality sign-in. Training is not affected. Settings and history are kept.
- **Default:** off. Turning events on is refused until the connection is saved and the matching signing secret exists.
- **Example:** save the connection, press **Test connection**, create both signing secrets, then switch the module and events on.
- **If set badly:** off stops people from reaching their quality tasks immediately. With **Accept events** on and a leaked inbound secret, an attacker can post forged events.
- **See also:** [Switch the module on and set the schedule](../83-quality-module-and-sso-provider.md#switch-the-module-on-and-set-the-schedule).

#### Client secret and signing secrets

- **What it affects:** the connection to the QMS and the two HMAC signing secrets (one per direction; each shown once when created or replaced). A new signing secret replaces the old at once; update the QMS immediately or events fail.
- **Default:** none set.
- **Example:** after **Replace**, copy the displayed value into the QMS. It will not be shown again.
- **If set badly:** saving a changed address or credential clears the cached token, so the next call signs in again.
- **See also:** [Connect RivetIT to the quality system](../83-quality-module-and-sso-provider.md#connect-rivetit-to-the-quality-system).

## Compliance

**Where:** Administration → Settings → Access & communication → Compliance. **Permission:** Administrator. **Turn on:** always available (needs the database update that adds the retention settings).

![The Compliance retention form](../images/admin-accounts/24-compliance-retention.png)

*Figure 13: The Compliance retention page.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Preset** <!--f:settings_compliance.php#compliance_profile--> | No preset | Picks a retention minimum: ISO/IEC 27001, SOC 2, PCI DSS and NIST 800-171 / CMMC 365 days, HIPAA 2190 days. [Details](#preset-and-retention). |
| **Audit trail retention (days)** <!--f:settings_compliance.php#audit_retention_days--> | 365 | Days to keep the audit trail. 0 keeps for ever; 1 to 89 becomes 90. [Details](#preset-and-retention). |
| **Activity log retention (days)** <!--f:settings_compliance.php#log_retention_days--> | 90 | Days to keep the activity, app and sign-in logs, webhook delivery log and finished jobs. Same setting as Log retention on Security. |

#### Preset and retention

- **What it affects:** how long audit records live. A preset is a **minimum**: nothing is deleted sooner, a positive number below it is raised to it on save, and the hourly cleanup respects it. 0 (keep for ever) is always allowed. Maximum 36500 days.
- **Default:** No preset; audit 365 days; logs 90 days.
- **Example:** choose ISO/IEC 27001 and type 90 for the audit trail: it saves as 365 and the page says it was raised.
- **If set badly:** records you needed are gone; deletion is permanent. A preset helps meet a retention requirement; it does not make you compliant. **Note:** in the demo the Compliance status check read the stored log number (90) and reported "Fail: retention is below the preset minimum" while this page showed 365 in effect. Saving this form once stores the raised value.
- **See also:** [Choose how long records are kept](../82-audit-compliance-and-trust.md#choose-how-long-records-are-kept), [Retention presets](../82-audit-compliance-and-trust.md#retention-presets).

## Compliance status

**Where:** Administration → Settings → Access & communication → Compliance status. **Permission:** Administrator. **Turn on:** always available.

![Compliance status overview](../images/admin-accounts/25-compliance-status.png)

*Figure 14: Compliance status scores, checks and checklist.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Who is responsible** (one list per section and per item) <!--f:compliance_status.php#r_party[]--> | Internal IT | Names who owns each section or item: your own staff, or a provider from Vendors. Shown in exports and snapshots. "Same as section" clears an item override. |
| **Reviewed by** <!--f:compliance_status.php#reviewer_name--> | signed-in person | Name recorded for a manual checklist review. Up to 200 characters. Required. |
| **Reviewed on** <!--f:compliance_status.php#reviewed_on--> | today | Date of the review; not in the future. |
| **Next due (optional)** <!--f:compliance_status.php#next_due_on--> | none | When the review is next needed; the checklist shows it due soon or overdue. |
| **Note / evidence** <!--f:compliance_status.php#note--> | empty | Where the evidence is (a ticket, a document). Up to 2000 characters. Also used for the message shown above a shared report (up to 1000). |

Actions on this page without fields: **Save snapshot**, **Printable report**, **Download CSV**, **Publish this snapshot** and **Stop sharing**. A snapshot is saved automatically each month and is never deleted by retention. See [Read the compliance status](../82-audit-compliance-and-trust.md#read-the-compliance-status).

## Compliance framework

**Where:** Administration → Settings → Access & communication → **Compliance framework** (a tile since 26.10.84); Ctrl+K (type "framework") or the address `/admin/compliance_framework.php` also work. **Permission:** Administrator. **Turn on:** none; needs the database update that adds the framework tables.

A framework is a list of requirements (retention minimums, backup age, off-site copy, encryption, restore tests). Nothing changes until you select one; then its requirements are checked on Compliance status and its retention minimums are enforced.

![Compliance framework page](../images/admin-accounts/28-compliance-framework.png)

*Figure 15: The Compliance framework page.*

![Create a framework form](../images/reference/security/06-framework-editor.png)

*Figure 16: The Create a framework editor. Six empty rows; Edit shows the saved rows plus three.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Selected framework** and the framework key <!--f:compliance_framework.php#profile_key--> | None | Chooses the framework in force; also the key for Copy, Create and Edit (3 to 48 characters: lower-case letters, digits, underscores, starting with a letter). [Details](#selected-framework). |
| **Copy from** <!--f:compliance_framework.php#source_key--> | first listed | The framework to copy into a new editable one. |
| **New name** / **Name** <!--f:compliance_framework.php#label--> | empty | Display name of the copy or new framework, up to 120 characters. Required. |
| **Description** <!--f:compliance_framework.php#description--> | empty | What the framework is for, up to 1000 characters. |
| **Requirement** (row) <!--f:compliance_framework.php#req_type[]--> | none (row skipped) | The kind of requirement: Minimum retention, Maximum time between backups (RPO), Backups cover every data store, A backup copy is stored off the server, Backups are encrypted, Restore tested within N days, Tamper evidence, Security event-log presets are collected. |
| **Data class** (row) <!--f:compliance_framework.php#req_class[]--> | none | For retention rows: Audit events, RMM logs, Change records, Check history, Software history, Patch history, Software deployment history, Metrics (hourly), Metrics (daily) or Backups. |
| **Days / hours** (row) <!--f:compliance_framework.php#req_value[]--> | empty | The number for the requirement (1 or more). Yes/no requirements ignore it. |
| **Note** (row) <!--f:compliance_framework.php#req_note[]--> | empty | Up to 300 characters shown with the requirement. |
| **What changed (optional)** <!--f:compliance_framework.php#change_note--> | empty | Version-history note, up to 300 characters. |
| **JSON file (64 KiB at most)** <!--f:compliance_framework.php#profile_file--> | none | A framework exported from another RivetIT. Parsed strictly. |
| **Use this key instead (optional, if the file's key is taken)** <!--f:compliance_framework.php#as_key--> | empty | Imports under a different key when the file's key is already in use. |
| **If the key exists, add it as a new version** <!--f:compliance_framework.php#as_new_version--> | Off | Imports onto an existing custom framework as a new version instead of failing. |
| **Tested at** <!--f:compliance_framework.php#tested_at--> | now | When a manual restore test ran (company time zone; stored in UTC). Required. |
| **Backup taken at (optional)** <!--f:compliance_framework.php#backup_taken_at--> | empty | Which backup you restored (example: 2026-10-30 03:00). |
| **Who ran it** <!--f:compliance_framework.php#who--> | signed-in person | Name of the person who ran the test, up to 200 characters. |
| **Result** <!--f:compliance_framework.php#result--> | Passed | Passed or Failed. |
| **Stores restored** <!--f:compliance_framework.php#stores[]--> | Control database | The data stores you restored: Control database, PostgreSQL RMM store. |
| **Duration (seconds)** <!--f:compliance_framework.php#duration_s--> | empty | How long the restore took. |
| **rmm-store-verify --json (optional)** <!--f:compliance_framework.php#verify_json--> | none | The verify tool's output; used to compare row counts (shown as match, DIFFER or not compared). |
| **Note (optional)** <!--f:compliance_framework.php#note--> | empty | Free text on the restore test, up to 2000 characters. |

![Restore tests form](../images/reference/security/07-restore-tests.png)

*Figure 17: Recording a restore test you ran by hand.*

#### Selected framework

- **What it affects:** which requirements are checked on Compliance status and which retention minimums apply: a setting below its minimum is refused (RMM settings) or raised (audit-trail cleanup).
- **Default:** None. Built-in frameworks cannot be edited, only copied, exported or selected; custom ones can be edited (each save is a new version), archived or deleted (only if never selected).
- **Example:** copy a built-in framework as `contract_x`, set audit events to a minimum of 730 days, select it.
- **If set badly:** a high minimum quietly stops shorter retention settings elsewhere from working. A stale edit (someone saved first) is refused rather than overwritten. Restore a past version from **Version history**; the restore is a new version.
- **See also:** [Choose or write a compliance framework](../82-audit-compliance-and-trust.md#choose-or-write-a-compliance-framework).

## Audit log

**Where:** Administration → Maintenance → Activity & diagnostics → Audit log. **Permission:** Administrator. **Turn on:** always on; recording cannot be switched off.

![The Audit log](../images/admin-accounts/21-audit-log.png)

*Figure 18: The Audit log with its filters.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Search audit logs** <!--f:audit_log.php#q--> | empty | Free-text search of the plain activity log. Not saved. |
| **Department** filter <!--f:audit_log.php#client--> | All Departments | Show only entries about one department. |
| **User** filter <!--f:audit_log.php#user--> | All Users | Show only one person's actions. |
| **Type** filter <!--f:audit_log.php#type--> | All Types | Show one kind of record (User, Settings, Credential, and so on). There are also an **Action** filter and a date range. |

This is the older plain activity log. The structured record is the audit trail below. How long entries last is **Log retention** (Security or Compliance).

## Audit trail

**Where:** Administration → Maintenance → Activity & diagnostics → Audit trail. **Permission:** Administrator. **Turn on:** always on; the page needs the database update that adds the audit table.

![The Audit trail](../images/admin-accounts/22-audit-trail.png)

*Figure 19: The Audit trail with its filters and the integrity panel.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **JSON-lines file (empty = off)** <!--f:audit_trail.php#audit_sink_path--> | empty (off) | Copies every new entry to a file for a log shipper or SIEM. [Details](#copy-to-a-file-or-syslog). |
| **Also send each entry to syslog (facility auth, tag rivetit-audit)** <!--f:audit_trail.php#audit_sink_syslog--> | Off | Also writes each entry to syslog. [Details](#copy-to-a-file-or-syslog). |
| **Search** <!--f:audit_trail.php#q--> | empty | Searches the summary, id or IP address. Not saved. |
| **Event** <!--f:audit_trail.php#type--> | All events | Filters by event group, with a count each. |
| **Who** <!--f:audit_trail.php#actor--> | Anyone | Filters by the person who did it. |
| **From** <!--f:audit_trail.php#from--> | empty | Earliest date to show. |
| **To** <!--f:audit_trail.php#to--> | empty | Latest date to show. |

The **Export CSV** button downloads the entries that match the filters (capped) and is itself recorded as an event. **Verify now** runs the hash-chain check that also runs nightly.

![The integrity and copies panel](../images/reference/security/03-audit-copy-to-file.png)

*Figure 20: Integrity and copies: the hash-chain check and the file or syslog copy.*

#### Copy to a file or syslog

- **What it affects:** a second copy of the audit trail outside the database, so an attacker who edits the database cannot erase the evidence. One JSON object per line with each entry's hashes.
- **Default:** both off. Nothing is written until you set one.
- **Example:** `/var/log/rivetit/audit.jsonl` (example path). The directory must exist, be writable by the web server user and be **outside** the application folder. The path may not be a symbolic link or a directory, and needs an absolute path without `..`.
- **If set badly:** an unusable path is refused on save with the reason. Later problems (a full disk) never stop the action being audited, so the copy can silently stop: watch the file. Syslog uses facility `auth`, tag `rivetit-audit`.
- **See also:** [Check that the trail has not been altered](../82-audit-compliance-and-trust.md#check-that-the-trail-has-not-been-altered).

## Credential restore

**Where:** Administration → Maintenance → Recovery & updates → Credential restore. **Permission:** Administrator. **Turn on:** always available.

A one-off recovery tool: load a manual backup, decrypt its saved credentials with the old master key, and restore chosen username and password pairs into the live vault.

![The Credential restore page](../images/reference/security/02-credential-restore.png)

*Figure 21: Credential restore before a backup is loaded.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Backup .zip file** <!--f:credential_restore.php#backup_zip--> | none | A manual backup made by the Backup tool (up to 500 MB) containing `db.sql`. [Details](#old-master-key). |
| **Old master key** <!--f:credential_restore.php#master_key--> | empty | The master key the backup was encrypted with; used only to decrypt on screen. [Details](#old-master-key). |
| **Search name / username / department** <!--f:credential_restore.php#q--> | empty | Filters the decrypted list after Decrypt. Not saved. |

#### Old master key

- **What it affects:** loading rebuilds temporary staging tables in the live database from the backup's `credentials` and `clients` tables, replacing any earlier staged backup. Only the administrator who loaded it can browse it. The key is not stored, but it is passed back by the page on each Restore.
- **Default:** none. The Decrypt button is disabled until a backup is loaded.
- **Example:** pick the backup, press **Load Backup**, type the old key, press **Decrypt**, then **Restore** the rows you need. The restored row is re-encrypted under your current vault key.
- **If set badly:** a wrong key shows "Decrypt failed - wrong key?" for every row; nothing is restored. The decrypted passwords are on screen in clear text: use a private screen. Each load and restore is audited.
- **See also:** [Vault key and encryption keys](../81-sign-in-security-and-single-sign-on.md#vault-key-and-encryption-keys).
