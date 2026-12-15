# Mail, notifications and templates: settings reference

This chapter lists every setting on the pages that control how RivetIT sends email, reads mailboxes, tells staff about events and words its ticket emails: **Settings → Mail**, **Settings → Notifications**, **Settings → Email Templates**, **Ticketing → Mailboxes** (with its Add and Edit pop-ups), **Maintenance → Email log** and **Maintenance → Mail queue**. It covers all of them in the same shape. The task-by-task walk-through is in [Mail intake and email templates](../91-mail-intake-and-email-templates.md); the wider Settings directory is in [Settings reference](../90-settings-reference.md); the scheduler and queue scripts are in [Backup, update, jobs and server](../93-backup-update-jobs-and-server.md).

**How to read this chapter.** Each page has a table: the setting as it is labelled on screen, its real default, and one line on what it does. Settings that touch mail delivery, secrets or sign-in, or whose wrong value is hard to spot, also have a detailed block under the table (marked **Details**). Every page here is for **administrators only** (the Administration area is closed to everyone else). Billing and CRM do not exist in RivetIT; the **Invoices** and **Quotes** sender rows are leftovers from the removed billing features.

> **Not verified live.** The demo has no mail server, no Microsoft 365, Google or Firebase account. Delivery, polling, OAuth and push behaviour below is read from the code (`admin/post/settings_mail.php`, `admin/post/mailbox.php`, `src/Mail/`, `cron/mail_queue.php`, `cron/ticket_email_parser.php`, `includes/mail_templates.php`) and the runbook `docs/MAIL_INTAKE.md`. Host names and addresses in examples are made-up `.example` data. Test with your own mail service before relying on it.

## Settings → Mail

**Where:** Administration → Settings → **Mail**. **Permission:** administrators only. **Turn on:** nothing is sent until an SMTP provider is chosen; queued mail is only sent when **Enable Cron Job** (Notifications page) is on.

![Settings → Mail with the Send mail, Receive ticket mail, Sender details and test cards](../images/reference/mail/01-settings-mail.png)

*Figure 1: Settings → Mail (example data). Each card has its own Save button and a status badge.*

The page has separate cards, each with its own **Save**. A card saves only its own fields. Passwords, client secrets and tokens are stored encrypted and are never shown again; leaving such a field blank on a later save keeps the stored value.

### Send mail (SMTP)

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **SMTP Provider** <!--f:settings_mail.php#config_smtp_provider--> | None (Disabled) | Chooses how outgoing mail is sent: Standard SMTP, Google Workspace (OAuth) or Microsoft 365 (OAuth). None turns sending off. [Details](#smtp-provider) |
| **SMTP Host** <!--f:settings_mail.php#config_smtp_host--> | blank | Address of your outgoing mail server. Shown (and required) only for Standard SMTP. |
| **SMTP Port** <!--f:settings_mail.php#config_smtp_port--> | blank (0) | Port of that server, a whole number of 0 or more. Typically 587 with TLS or 465 with SSL. |
| **Encryption** <!--f:settings_mail.php#config_smtp_encryption--> | None | None, TLS or SSL. Use what your provider documents; mismatched port and encryption is the usual cause of "connection failed". |
| **SMTP Username** <!--f:settings_mail.php#config_smtp_username--> | blank | Login for the mail server. Leave blank when the server needs no login. |
| **SMTP Password** <!--f:settings_mail.php#config_smtp_password--> | blank | Login password (an app password where the provider requires one). Stored encrypted; blank on save keeps the stored one. Ignored by the OAuth providers. |

#### SMTP Provider
- **What it affects:** Every email RivetIT sends: ticket emails, reminders, alerts, share links, password resets. Also the "Configured / Disabled" badge and whether the Test Email card appears.
- **Default:** None (Disabled). Nothing is sent until you choose one.
- **Example:** Standard SMTP, host `smtp.summitridge.example`, port 587, TLS, username `it-support@summitridge.example`.
- **If set badly:** Mail is accepted into the queue but sits in Failed in **Maintenance → Mail queue**; after five failed tries it raises an "Outbound email gave up" alert. Choosing an OAuth provider without filling the shared OAuth block (see below) fails the same way.
- **See also:** [Set up outgoing email](../91-mail-intake-and-email-templates.md#set-up-outgoing-email), [Mail queue](#maintenance--mail-queue).

SMTP and IMAP are chosen independently. If either one uses Google or Microsoft OAuth, both share one set of Client ID, Client Secret, Tenant ID and tokens, entered in the OAuth block of the IMAP card. The standard SMTP form never writes those values, so saving SMTP cannot erase them.

### Receive ticket mail (IMAP), legacy

This single-mailbox card has been replaced by **Ticketing → Mailboxes**; existing values were migrated automatically. Its OAuth block is still the only place to enter the shared Microsoft or Google app registration, so it matters for both mailboxes and sending.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **IMAP Provider** <!--f:settings_mail.php#config_imap_provider--> | None (Disabled) | Legacy single mailbox type (Standard IMAP, Google or Microsoft OAuth). Leave None and use Mailboxes instead. Choosing an OAuth type here reveals the shared OAuth block. |
| **Incoming Mail Server Address** (IMAP Host) <!--f:settings_mail.php#config_imap_host--> | blank | Legacy mailbox host. Standard IMAP only. |
| **Incoming Mail Server Port Number** (IMAP Port) <!--f:settings_mail.php#config_imap_port--> | blank (993 is typical) | Legacy mailbox port. |
| **IMAP Encryption** <!--f:settings_mail.php#config_imap_encryption--> | None | None, TLS or SSL for the legacy mailbox. |
| **Username (email address)** (IMAP Username) <!--f:settings_mail.php#config_imap_username--> | blank | Legacy mailbox login; required when this card is saved. Also the test target for Test IMAP Connection. |
| **IMAP Password** <!--f:settings_mail.php#config_imap_password--> | blank | Legacy mailbox password, stored encrypted; blank keeps the stored one. Not used for OAuth. |
| **OAuth Client ID** <!--f:settings_mail.php#config_mail_oauth_client_id--> | blank | Application (client) ID of your Entra or Google app registration. Shared by all mailboxes and by SMTP. [Details](#shared-oauth-settings) |
| **OAuth Client Secret** <!--f:settings_mail.php#config_mail_oauth_client_secret--> | blank | Secret of that app. Paste the secret value, not its id. Stored encrypted. [Details](#shared-oauth-settings) |
| **Tenant ID (Microsoft 365 only)** <!--f:settings_mail.php#config_mail_oauth_tenant_id--> | blank | Directory (tenant) ID of the Microsoft tenant. Required for every Microsoft 365 connection. |
| **Refresh Token** <!--f:settings_mail.php#config_mail_oauth_refresh_token--> | blank | Long-lived token for the legacy mailbox or for SMTP sending. Normally filled by the **Connect Microsoft 365** button; paste it only when you obtained one yourself. |
| **Access Token (optional – will refresh if expired)** <!--f:settings_mail.php#config_mail_oauth_access_token--> | blank | Short-lived token. Leave blank: the system refreshes it from the refresh token and shows "Expires at". |

#### Shared OAuth settings
- **What it affects:** Microsoft 365 or Google sign-in for outgoing mail and for every OAuth mailbox on the Mailboxes page. One app registration serves them all.
- **Default:** All blank.
- **Example:** Client ID and Tenant ID from an Entra app with redirect URI `https://helpdesk.example/admin/oauth_microsoft_mail_callback.php` (the exact address is shown on the page), then **Connect Microsoft 365**.
- **If set badly:** Mailboxes show **Needs reconnect** or **Failing**, and a "Mailbox sign-in failed" alert names the provider's error (`invalid_grant` for a revoked token, `AADSTS7000215` for a wrong or expired client secret). Client secrets expire (often 6 to 24 months): put the date in a calendar.
- **See also:** [Add a mailbox](../91-mail-intake-and-email-templates.md#add-a-mailbox-for-email-to-ticket), [Settings → Mail reference](../90-settings-reference.md).

The **Connect Microsoft 365** button and the **Setup Guide** pop-up (permissions to grant, redirect address) are on this card. Google Workspace mailboxes cannot be connected from the Add Mailbox pop-up in this release (see the note under [Mailbox pop-ups](#ticketing--mailboxes-add-and-edit-pop-ups)).

### Sender details

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Email Address (ex noreply@yourcompany.com)** (System Default From Email) <!--f:settings_mail.php#config_mail_from_email--> | blank | From address for system mail such as share links. Must be allowed to send as the SMTP user. [Details](#from-addresses-and-names) |
| **Name (ex YourCompany)** (System Default From Name) <!--f:settings_mail.php#config_mail_from_name--> | blank | Display name for that address. |
| **Email (ex billing@yourcompany.com)** (Invoices From Email) <!--f:settings_mail.php#config_invoice_from_email--> | blank | Leftover from billing. Only appears as an extra From choice in the test box and bulk email. |
| **Name (ex CompanyName Billing)** (Invoices From Name) <!--f:settings_mail.php#config_invoice_from_name--> | blank | Display name for the Invoices address. |
| **Email (ex sales@yourcompany.com)** (Quotes From Email) <!--f:settings_mail.php#config_quote_from_email--> | blank | Leftover from the removed quote emailing. Same role as Invoices. |
| **Name (ex YourCompany Sales)** (Quotes From Name) <!--f:settings_mail.php#config_quote_from_name--> | blank | Display name for the Quotes address. |
| **Email (ex support@yourcompany.com)** (Tickets From Email) <!--f:settings_mail.php#config_ticket_from_email--> | blank | From address for ticket emails to departments and people. Used when a ticket is created and when a template email goes out. [Details](#from-addresses-and-names) |
| **Name (ex YourCompany Support)** (Tickets From Name) <!--f:settings_mail.php#config_ticket_from_name--> | blank | Display name for the Tickets address. |

#### From addresses and names
- **What it affects:** The "From" that customers see, and whether their mail system accepts the message (SPF, DKIM, DMARC check the domain of this address).
- **Default:** Blank. The page badge reads "Not set" until the System Default address is filled.
- **Example:** `it-support@summitridge.example` with the name `Summit Ridge IT Support`.
- **If set badly:** An address your SMTP account may not send for is refused by the server (Failed rows in the queue) or lands in junk. On save an address that is not a valid email is silently stored as empty, and **names keep only letters, digits and spaces**: `Acme, Inc.` becomes `Acme Inc`.
- **See also:** [Make outgoing mail trusted: SPF, DKIM and DMARC](../91-mail-intake-and-email-templates.md#make-outgoing-mail-trusted-spf-dkim-and-dmarc).

### Test cards

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Select an Email Address to send from** <!--f:settings_mail.php#test_email--> | none | Chooses which saved From address the test uses (System Default, Invoices, Quotes or Tickets; only filled ones are listed). |
| **Email address to send to** <!--f:settings_mail.php#email_to--> | blank | Where to send the test. The test is placed in the mail queue; the page links to **Maintenance → Mail queue** to watch it go out. |

The **Test Email Sending** card appears only once host, port and a System Default From address are filled (or the OAuth values are complete). **Test IMAP Connection** and **Test OAuth Token Refresh** appear when their settings exist. A test that is queued is not proof of delivery; read its row in the queue.

## Settings → Notifications

**Where:** Administration → Settings → **Notifications**. **Permission:** administrators only. **Turn on:** the scheduler switch on this page gates most scheduled alerts.

![Settings → Notifications](../images/reference/mail/02-notifications.png)

*Figure 2: Notification Settings, the Mobile App Push card (not configured) and the In-App Notifications card.*

The first form (Scheduler, Ticket Notifications, Expiration Alerts) has one **Save Settings** button. The push and in-app category cards have their own buttons.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Enable Cron Job** <!--f:settings_notification.php#config_enable_cron--> | Off | Master switch for scheduled work: queued email sending, reminders, expiry alerts, recurring tickets, automation, automatic backups. Turn on once the server cron entries exist. [Details](#enable-cron-job) |
| **New Ticket Alert Email** <!--f:settings_notification.php#config_ticket_new_ticket_notification_email--> | blank | One address emailed whenever a new ticket is created. Blank means none. An invalid address is stored as blank. Same value as the field on Settings → Ticketing. |
| **Department Portal Notifications** <!--f:settings_notification.php#config_ticket_client_general_notifications--> | On | Emails departments when their tickets are opened or closed, and gates the CSAT survey email. Needs an SMTP provider. [Details](#department-portal-notifications) |
| **Domain & Certificate Expiry** <!--f:settings_notification.php#config_enable_alert_domain_expire--> | On | In-app alerts 45, 7 and 1 days before a domain or SSL certificate expires. In-app only; no email. |
| **Paste service account JSON** (Firebase) <!--f:settings_notification.php#firebase_service_account_json--> | none | Key for mobile push. Must be valid JSON of type `service_account` with `project_id`, `private_key` and `client_email`. [Details](#mobile-app-push-notifications-firebase) |

The push and in-app category switches (no field names in the form scanner) are listed here: five categories (**Tickets**, **Expirations**, **Backups**, **Training**, **System & Admin**). Under **Notification categories allowed to push** a switched-off category is blocked for every staff member's phone. Under **In-App Notifications** a switched-off category is not created at all for anyone, so the bell never shows it. Both save as a whole list; both default to everything on. Staff can then narrow their own choices but never widen them. System & Admin carries the mail intake alerts ("Mailbox unreachable", "Outbound email gave up"), so switching it off hides those from the bell.

#### Enable Cron Job
- **What it affects:** `cron/cron.php`, `cron/mail_queue.php`, the domain and certificate refreshers, metrics and automatic backups all exit straight away when it is off.
- **Default:** Off (database default 0).
- **Example:** On, with the cron entries from the install guide running every minute for the mail queue and every five minutes for the mailbox poller.
- **If set badly:** Left off, nothing queued is ever sent: tickets still work, but no customer email, reminder or backup runs, and the Mail queue fills with Queued rows. Turned on without server cron entries has the same effect.
- **See also:** [Scheduled jobs](../93-backup-update-jobs-and-server.md#scheduled-jobs-cron).

#### Department Portal Notifications
- **What it affects:** Automatic emails to a department's contact when its ticket is opened or closed, from recurring tickets and the scheduler, and the satisfaction (CSAT) email after a ticket closes. Also required before a technician's reply is mailed to the contact.
- **Default:** On.
- **If set badly:** Off: departments stop hearing about their tickets by email and CSAT surveys are not sent. People can still use the portal.
- **See also:** [Problems, changes and CSAT](../13-problems-changes-and-csat.md).

#### Mobile App Push Notifications (Firebase)
- **What it affects:** Real-time push to the RivetIT mobile app through your own Firebase project. The key is written to `config/firebase_service_account.json` on the server, not to the database.
- **Default:** Not configured. After saving, the card shows the project, a **Send Test Push (mine)** button (needs a device registered to your own account), a device list with **Revoke**, and a **remove** button.
- **Example:** Paste the JSON downloaded from Firebase Console → Project Settings → Service accounts → Generate new private key. Do not paste a real key into documentation or tickets.
- **If set badly:** Empty, invalid JSON, a missing required field or a type other than `service_account` is rejected with a message. A **write error** means the `config/` folder is not writable by the web user. **Revoke** logs that device out of the mobile app.
- **Not verified:** nothing was sent in the demo.

## Settings → Email Templates

**Where:** Administration → Settings → **Email Templates**. **Permission:** administrators only. **Turn on:** each template has its own **Send this email** switch.

![Email Templates: seven templates and the shared header and footer](../images/reference/mail/03-email-templates.png)

*Figure 3: The seven email templates (collapsed) and the Shared header and footer card.*

![One template opened: switch, subject, block builder and live preview](../images/reference/mail/03b-email-template-open.png)

*Figure 4: Ticket created opened. Left: subject with placeholder buttons and the body blocks. Right: live preview with sample data. Buttons: Save, Send test email to me, Reset to default.*

The seven emails are **Ticket created**, **Ticket reply**, **Ticket resolved**, **Ticket closed**, **Ticket assigned** (to the technician), **Portal password reset** and **Portal password reset confirmation**. Each card repeats the same four settings; the card opens with the arrow. Until you save one, the built-in default text is used. Each template saves on its own.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Send this email** <!--f:settings_mail_templates.php#enabled--> | On, per template | Switch. Off means that email is never queued for that event. [Details](#send-this-email) |
| **Subject** <!--f:settings_mail_templates.php#subject--> | Built-in text, e.g. "Ticket Created - [{ticket_number}] - {subject}" | Subject line, up to 500 characters; must not be empty. Placeholders such as `{ticket_number}` are replaced when sent. |
| **Body** (block builder) <!--f:settings_mail_templates.php#body--> | Built-in blocks | The email text, built from Text, Quote box, Button, Divider, Spacer, Reply marker and Advanced HTML blocks. Must not be empty. [Details](#body-and-placeholders) |
| **Header HTML** <!--f:settings_mail_templates.php#header_html--> | blank (company logo, or company name) | Optional block placed above every email, for a logo or banner. Visual or HTML source tab. |
| **Footer HTML** <!--f:settings_mail_templates.php#footer_html--> | blank | Optional block placed under every email, e.g. a disclaimer. No placeholders. |

**Send test email to me** queues one real copy, marked `[TEST]`, to your own account's address through the normal mail queue, using the text on screen even if unsaved. **Reset to default** restores the built-in subject and body and turns the template back on.

#### Send this email
- **What it affects:** One event only. When off, the sender code gets nothing to send and queues nothing; the card shows a grey **Disabled** badge.
- **Default:** On for all seven.
- **If set badly:** Switching off **Portal password reset** or its confirmation stops people from receiving reset links, so the portal's "forgot password" appears to do nothing. Switching off **Ticket created** or **Ticket reply** removes the customer's only email trail.
- **See also:** [Edit the emails RivetIT sends](../91-mail-intake-and-email-templates.md#edit-the-emails-rivetit-sends).

#### Body and placeholders
- **What it affects:** What customers and technicians read, and how their replies are matched back to tickets.
- **Placeholders:** Written `{name}`. Ticket emails (created, reply, resolved, closed): `contact_name`, `ticket_number`, `subject`, `status`, `portal_link`, `company_name`, `company_phone`, `from_email`. Ticket assigned: `technician_name`, `ticket_number`, `subject`, `client_name`, `agent_link`, `company_name`, `assigned_by_name`. Password emails: `contact_name`, `company_name`, `company_phone`, `from_email`, `portal_link`. An unknown placeholder is dropped, never shown raw. Values are HTML-escaped, except the ticket's own details, the reply text and CSAT links, which are inserted as already-trusted HTML.
- **Example:** Subject `Ticket {ticket_number} received: {subject}`.
- **If set badly:** Deleting the **Reply marker** block from Ticket created, Ticket reply or Ticket resolved shows a warning: an emailed reply can no longer be split from the quoted original, so the whole thread is added to the ticket. Deleting `{portal_link}` from Ticket created, reply, resolved, closed or Password reset shows a warning: the recipient has no way into the portal.
- **Note:** The editor writes a hidden `<!--RIVETIT_BLOCKS:...-->` comment at the start of the stored body so blocks reopen as blocks; it is stripped before sending. A body edited as Advanced HTML that cannot round-trip reopens as one HTML block.

## Ticketing → Mailboxes

**Where:** Administration → Ticketing → **Mailboxes** (the tile shows a "needs attention" count). **Permission:** administrators only. **Turn on:** reading mail also needs **Email-to-ticket parsing** on Settings → Ticketing and the mail poller scheduled.

![Mailboxes page: list, quarantined mail and intake settings](../images/reference/mail/04-mailboxes.png)

*Figure 5: Mailboxes (example data). The three rows show Healthy, Failing and Inactive mailboxes.*

The list shows Name, Email, Type, **Connected?** (Configured, Needs setup, Connected, Needs reconnect), **Health** (Healthy, Retrying, Failing, Not polled, Inactive, with last polled, last success and last error) and the default department. **Check Shared Mailbox Access** tests whether a connected Microsoft identity can open given shared-mailbox addresses (up to 25). Deleting a mailbox archives it; it is not erased.

### Mail intake settings

One form with a **Save** button, below the **Quarantined mail** list. Values are whole numbers clamped to the range shown; the alert addresses are validated. Settings are stored apart from the main settings table, and defaults apply until you save.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Messages per sender per hour** | 20 (1 to 100000) | Over this, a sender's mail is held as a mail request, not turned into tickets. Loop and flood guard. [Details](#intake-limits) |
| **Failures before quarantine** | 3 (1 to 50) | A message that makes processing fail this many times is set aside in Quarantined mail. |
| **Max attachment size (MB)** | 25 (1 to 1024) | Per file. Larger files are not imported and the ticket says so. |
| **Max attachments per message (MB)** | 50 (1 to 4096) | Total of one message's files. |
| **Inline image cap (KB)** | 1024 (0 to 102400) | Larger inline images become attachments instead of being embedded; 0 means no cap. |
| **Outbound emails per minute** | 120 (1 to 100000) | The mail queue sends at most this many per run; the rest wait. [Details](#intake-limits) |
| **Failed polls before alert** | 3 (1 to 1000) | Consecutive failed polls before "Mailbox unreachable" and the **Failing** badge. |
| **Poller silent after (minutes)** | 15 (5 to 10080) | An active mailbox not polled for this long shows **Not polled** and raises "Mail poller silent". |
| **Repeat an alert at most every (hours)** | 6 (1 to 720) | The same problem alerts at most once in this window. |
| **Alert email address(es)** <!--f:mailbox.php#alert_email--> | blank (all active administrators) | Comma-separated addresses for intake alerts. Alerts also always appear as in-app notifications. Invalid addresses are refused. |
| **Use ClamAV (virus scan attachments)** <!--f:mailbox.php#clamav_enabled--> | Off | Scans incoming attachments with `clamdscan`. The label says "clamdscan not installed" when it is missing. [Details](#virus-scan) |
| **Trusted Authentication-Results server name(s)** <!--f:mailbox.php#mail_auth_authserv_ids--> | blank | Comma-separated names (up to 250 characters, for example `mx.example.com, mail.protection.outlook.com`) of the servers whose `Authentication-Results` header is believed. Only that header, written by your own mail server or provider, can vouch for a sender. Blank relies on the built-in DKIM check. [Details](#sender-authentication) |
| **The first Received header is written by our own MX** (SPF check) <!--f:mailbox.php#mail_auth_mx_trusted--> | Off | Turn on only when true. RivetIT reads the sending IP from that header for its own SPF check. [Details](#sender-authentication) |
| **Hold the mail under Mail requests when its DKIM or SPF check failed** <!--f:mailbox.php#mail_auth_hold_unenforced_failures--> | Off (recommended) | Also holds mail whose check failed on a domain with no enforcing DMARC policy. Off: such mail is processed and gets an internal note "Sender not verified". [Details](#sender-authentication) |

#### Intake limits
- **What it affects:** How readily mail becomes tickets, and how much storage one email can use.
- **Example:** A print-server alert mailing 60 times an hour: with the default 20, from the 21st message on the sender is held as **Rate limited** and one alert is raised; the other 20 are normal.
- **If set badly:** Too low and real customers during an outage are held back; too high and a mail loop can create hundreds of tickets before anyone notices. Setting **Outbound emails per minute** lower than your mail provider's own limit avoids provider throttling; setting it above it only produces Failed rows.
- **See also:** [Tune the intake limits](../91-mail-intake-and-email-templates.md#tune-the-intake-limits), `docs/MAIL_INTAKE.md` section 6.

#### Sender authentication
- **What it affects:** Whether an inbound message's From address is trusted. The three settings are stored apart from the main settings (no migration), apply to every mailbox and are saved with the intake form's **Save**.
- **Order of evidence:** (1) the `Authentication-Results` header, only when its server name is one you listed; (2) RivetIT's own DKIM check of the raw message; (3) its own SPF check, only when the Received-header switch is on. An aligned pass from any of them means the sender is authentic. Otherwise the From domain's **DMARC** policy decides: with `quarantine` or `reject` and no pass, the mail is **held under Mail requests** (badge **Failed authentication** when a check failed, **Unauthenticated** when nothing vouched for it), is not matched to a contact and is not added to a ticket. With no DMARC record or `p=none`, a failed check processes the mail and adds the internal note "Sender not verified", unless the hold switch is on. A DMARC lookup that errors holds the mail (badge **DNS error**), raises a "Sender verification DNS errors" alert at most once an hour, and the cron re-checks it when DNS recovers (**DNS error (gave up)** after 7 days). Held mail is never dropped.
- **Default:** No trusted names, SPF check off, hold switch off.
- **Example:** A Microsoft 365 tenant adds `mail.protection.outlook.com`; mail Microsoft marked as passing is trusted and a forged mail claiming your own domain, which fails DMARC, is held.
- **If set badly:** Listing a name your own server does not write lets a sender forge that header and be trusted. Turning on the SPF switch when another gateway sits in front of your MX makes every sender fail SPF. Turning on the hold switch holds real customers whose signatures a list footer or gateway broke.
- **Not verified:** the demo has no mail server or sender DNS.
- **See also:** [Check who really sent a message](../91-mail-intake-and-email-templates.md#check-who-really-sent-a-message-dkim-spf-and-dmarc).

#### Virus scan
- **What it affects:** Attachments in incoming mail only (not uploads in the app).
- **Default:** Off. Database default is "0"; the form's switch reflects the stored value.
- **If set badly:** Infected files are dropped and listed in the ticket note. If the scanner is unreachable the file is **let through** (fail open) so a stopped antivirus daemon never stops intake. Do not treat it as a guarantee.

## Ticketing → Mailboxes: Add and Edit pop-ups

**Where:** Mailboxes → **Add Mailbox**, or the pencil on a row. Both pop-ups have the same fields; Edit adds the Connect buttons for Microsoft 365. **Permission:** administrators only.

![The Add Mailbox pop-up](../images/reference/mail/05-mailbox-add.png)

*Figure 6: Add Mailbox. Host, port, encryption and password disappear when Microsoft 365 is chosen.*

| Setting (Add / Edit) | Default | What it does, and when to change it |
|---|---|---|
| **Mailbox Name** <!--f:modals/mailbox/mailbox_add.php#mailbox_name--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_name--> | blank (required) | Name shown in lists and filters, e.g. "Support Inbox". Up to 200 characters. |
| **Email Address** <!--f:modals/mailbox/mailbox_add.php#mailbox_email--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_email--> | blank (required) | The address customers write to. Must be a valid email; an invalid one is refused. |
| **From Name** <!--f:modals/mailbox/mailbox_add.php#mailbox_from_name--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_from_name--> | blank | Display name for mail answered for this mailbox. Blank is stored as empty. |
| **Mailbox Type** <!--f:modals/mailbox/mailbox_add.php#mailbox_type--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_type--> | Standard IMAP | Standard IMAP (password), or Microsoft 365 (OAuth, read through Microsoft Graph, not IMAP). [Details](#mailbox-type) |
| **IMAP Username** <!--f:modals/mailbox/mailbox_add.php#mailbox_imap_username--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_imap_username--> | blank (required) | Login of the mailbox, usually its full address. For Microsoft 365 it is the mailbox that Graph opens. |
| **IMAP Host** <!--f:modals/mailbox/mailbox_add.php#mailbox_imap_host--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_imap_host--> | blank | Incoming mail server. Standard IMAP only. |
| **IMAP Port** <!--f:modals/mailbox/mailbox_add.php#mailbox_imap_port--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_imap_port--> | blank (placeholder 993) | Incoming port, 0 or more; blank stores none. Use 993 with SSL, 143 with TLS. |
| **IMAP Encryption** <!--f:modals/mailbox/mailbox_add.php#mailbox_imap_encryption--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_imap_encryption--> | SSL on Add | None, TLS or SSL. The server certificate is validated, so a self-signed server fails; fix the certificate rather than lowering encryption. |
| **IMAP Password** <!--f:modals/mailbox/mailbox_add.php#mailbox_imap_password--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_imap_password--> | blank | Mailbox password or app password, stored encrypted. On Edit, blank keeps the stored one. |
| **Queue unknown senders as Requests** <!--f:modals/mailbox/mailbox_add.php#mailbox_parse_unknown_senders--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_parse_unknown_senders--> | Off on Add | When on, mail from senders matching no contact or routed domain appears under Ticketing → Mail requests. When off it is left flagged in the mailbox. [Details](#unknown-senders) |
| **Default Department (for unmatched senders)** <!--f:modals/mailbox/mailbox_add.php#mailbox_default_client_id--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_default_client_id--> | None (guest / unassigned) | Department that owns tickets from senders who match no contact. Archived departments are ignored. |
| **Active** <!--f:modals/mailbox/mailbox_add.php#mailbox_active--> <!--f:modals/mailbox/mailbox_edit.php#mailbox_active--> | On | Off stops polling and shows **Inactive**; the mailbox is kept. |

#### Mailbox type
- **What it affects:** How RivetIT signs in and reads mail. A Microsoft 365 mailbox needs the shared app registration (Settings → Mail) and then, after saving, **Edit → Connect Microsoft 365**. **Connect as a shared mailbox** asks Microsoft for the extra `Mail.ReadWrite.Shared` permission, needed when you reach a shared mailbox through a person's account.
- **Default:** Standard IMAP.
- **If set badly:** An unconnected OAuth mailbox shows **Needs reconnect** and is never polled. Without the shared permission a shared mailbox can be read but not marked read or moved, so the poller fails at its folder step.
- **Note:** Google Workspace appears in the code and runbook but is **hidden from the type list** in this release because there is no connect flow in the pop-up; an existing Google mailbox keeps its type. Treat Google mailbox setup in `docs/MAIL_INTAKE.md` as not available from the UI.
- **See also:** [Add a mailbox for email-to-ticket](../91-mail-intake-and-email-templates.md#add-a-mailbox-for-email-to-ticket).

#### Unknown senders
- **What it affects:** Whether strangers' mail reaches a human reviewer.
- **Default:** Off for a new mailbox (database default 0).
- **If set badly:** Off: a customer with a new address writes in and nothing visible happens; the message stays flagged in the mailbox and the Email log says "Ignored". On: spam shows up under Mail requests, so review it regularly.

## Ticketing → Mail domain routing

**Where:** Administration → Ticketing → **Mail domain routing** (tile in the Email intake group). **Permission:** administrators only.

![Mail domain routing: the allow form and the list of pairs](../images/reference/mail/08-mail-domain-routing.png)

*Figure 7: Mail domain routing with two example pairs.*

The list shows Department, Domain, Added, By and a **Remove** button per row. With no rows it reads "No domains allowed. All unknown senders go to the review queue."

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Department** <!--f:mail_domain_routing.php#routing_client_id--> | none (required) | The department that mail from the domain is filed into. Archived departments are not offered. |
| **Domain** <!--f:mail_domain_routing.php#routing_domain--> | blank (required) | A domain such as `northwind.example`, up to 190 characters. A pasted `name@domain` is cut to the domain. Public mail providers (gmail.com, outlook.com, yahoo.com, icloud.com and similar) are refused. **Allow** adds the pair; a pair already listed is refused. [Details](#mail-domain-routing) |

#### Mail domain routing
- **What it affects:** Whether mail from an **unknown** sender (no contact with that exact address) is filed straight into a department. It needs the sender's domain to be recorded as a Domain of the department **and** the pair to be on this list; then a contact (note "Added automatically via email parsing.") and a ticket are created. Anything else goes to Mail requests (or stays in the mailbox when the mailbox does not queue unknown senders). Known contacts are unaffected. Adding and removing are audit-logged ("Mail Routing").
- **Default:** Empty: every unknown sender goes to review. The older platform setting `mail_domain_routing_allow` is copied into the list once, by database update 2.6.245; the setting is only read while the table is missing.
- **If set badly:** A domain on the list lets anyone who can send mail from it, or forge it when authentication is off, open tickets and become a contact of that department. Do not list a domain you do not control or trust.
- **See also:** [Choose which domains may file mail into a department](../91-mail-intake-and-email-templates.md#choose-which-domains-may-file-mail-into-a-department).

## Maintenance → Email log

**Where:** Administration → Maintenance → **Email log**. **Permission:** administrators only. Read-only.

![Email Log with outcome and mailbox filters](../images/reference/mail/06-email-log.png)

*Figure 8: Email Log with example rows.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Search from, subject, or detail** <!--f:email_log.php#q--> | blank | Finds messages by sender, subject or the detail text (which names the rule that fired or the matched ticket). |
| **Outcome** filter <!--f:email_log.php#outcome--> | All Outcomes | Shows one result only: Ticket Created, Reply Added, Queued as Request, Bounce (NDR), Ignored, Suppressed (auto-reply), Duplicate (skipped), Rate limited or Quarantined. |
| **Mailbox** filter <!--f:email_log.php#mailbox_id--> | All Mailboxes | Limits the log to one mailbox. |

The funnel button opens a date range (default all time). Mailbox connection failures are in **Maintenance → App log**, not here. Use the filter **Suppressed** first when a customer says their mail never arrived.

## Maintenance → Mail queue

**Where:** Administration → Maintenance → **Mail queue**. **Permission:** administrators only.

![Email Queue](../images/reference/mail/07-mail-queue.png)

*Figure 9: Email Queue (example rows): Queued, Sending, Failed with the green resend button, Sent.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Search mail queue** <!--f:mail_queue.php#q--> | blank | Finds queued mail by id, From, To (address or name) or subject. The funnel adds a date range. |
| **Row checkbox** (select messages) <!--f:mail_queue.php#email_ids[]--> | none | Select unsent rows, then **Bulk Action**: **Cancel** (marks Failed, never sent) or **Delete**. Sent rows have no checkbox. [Details](#queue-actions) |

#### Queue actions
- **What it affects:** Outgoing mail already queued. Per row: eye (view message), green plane (**force send**, shown only after all five attempts failed, gives a fresh set of attempts), red bin (cancel).
- **Retry timing:** After failed attempts 1 to 4 the next try waits 5, 15, 60 and 240 minutes. After the fifth the message is exhausted and raises "Outbound email gave up". Invalid or undeliverable addresses fail at once with no retry. A row stuck in Sending for 10 minutes returns to Queued. Queue rows older than 90 days are removed by the scheduler.
- **If set badly:** Cancelling in bulk discards mail that customers expected (cancelled rows are not recoverable). Force-sending before fixing the cause (credentials, From address, DNS) only burns the new attempts.
- **See also:** [Review the outgoing mail queue](../91-mail-intake-and-email-templates.md#review-the-outgoing-mail-queue).

## Findings in this area

- **Note:** the Mailboxes intake form fields (the nine numeric limits) are generated by the page, so they are listed above without a scan marker. The sender-authentication fields on the same form do have markers.
- **Note:** the Email Templates page breadcrumb reads "Ticketing / Email templates" although the tile is in the Settings directory.
- **Note:** `docs/MAIL_INTAKE.md` describes adding a Google Workspace mailbox; the Add and Edit pop-ups hide that type.
