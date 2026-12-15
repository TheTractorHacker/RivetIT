# Users, roles, sign-in security, compliance and audit: settings reference (part A)

This chapter lists every setting on the pages that decide who can sign in to RivetIT, what they can do, how long they stay signed in and what is recorded about it: **Users**, **Roles**, **API Keys**, **Security**, **Identity provider**, **Single sign-on provider**, **Quality**, **Compliance**, **Compliance status**, **Compliance framework**, **Audit log**, **Audit trail** and **Credential restore**. The task-by-task guides are [Users, roles and department logins](../80-users-roles-and-department-logins.md), [Sign-in security and single sign-on](../81-sign-in-security-and-single-sign-on.md), [Audit, compliance and trust](../82-audit-compliance-and-trust.md), [Quality module and single sign-on provider](../83-quality-module-and-sso-provider.md) and [API getting started](../110-api-getting-started.md). This chapter does not repeat their steps.

**How to read this chapter.** Every page has a table with one row per setting: what it does and when to change it. A few settings have a **detailed block** below the table (what it affects, the real default, an example, what goes wrong if it is set badly). Follow the **Details** link in the row. Defaults come from the code, not from what a form shows before you save.

All pages here are for administrators only (a role with **Admin access: Yes**). No Read, Modify or Full level applies to them. Where a setting is only in RivetMSP, it says so; this chapter has none, because every page here exists in both products.

The settings that bite are the sign-in ones: **Maximum session length**, **Idle timeout**, **Who must use two-factor**, **Minimum length**, the login key, and the IP rules (**Reverse proxies on your side** and the API key address list). Those have full blocks.

## Security

**Where:** Administration → Settings → Access & communication → Security. **Permission:** Administrator. **Turn on:** always available.

The page is one long form with a jump bar ("On this page"). It holds the vault and encryption-key panels (actions, not settings), the **Security** form (**Save**) and the **Sign-in policy** form (**Save sign-in policy**). Each form saves on its own: changing a field in one and pressing the other button loses the change.

![The Security card of the Security page](../images/admin-accounts/15-security-settings.png)

*Figure 1: The Security form. Its fields are in the first table below.*

### Security form

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Login Message** <!--f:settings_security.php#config_login_message--> | empty | Text shown on the sign-in page. Use it for a legal notice or "authorised use only" line. Shown as typed (HTML is not interpreted); line breaks are kept. |
| **Require a login key to access the technician login page?** <!--f:settings_security.php#config_login_key_required--> | Off | Hides technician sign-in unless the address carries `?key=...`. [Details](#login-key). |
| **Login key secret value** <!--f:settings_security.php#config_login_key_secret--> | empty | The word that must follow `?key=` in the sign-in address. [Details](#login-key). |
| **2FA Remember Me Expire** <!--f:settings_security.php#config_login_remember_me_expire--> | 30 days | How long a "remember this device" cookie works. [Details](#2fa-remember-me-expire). |
| **Maximum session length** <!--f:settings_security.php#config_login_session_lifetime--> | 20160 min (14 days) | Hard limit on a sign-in, however busy the person is. [Details](#maximum-session-length). |
| **Log retention** <!--f:settings_security.php#config_log_retention--> | 90 days | Days to keep the activity, app and sign-in logs; 0 keeps them for ever. [Details](#log-retention). |
| **Allow permanent deletes of archived records** <!--f:settings_security.php#config_destructive_deletes_enable--> | Off | Shows a **Delete** button on archived people, locations, printers, network drives, licenses and products. [Details](#allow-permanent-deletes-of-archived-records). |
| **Reverse proxies on your side** <!--f:settings_security.php#config_proxy_hops--> | Not set | How many proxies sit in front of RivetIT, so the right client address is recorded. [Details](#reverse-proxies-on-your-side). |
| **Traffic comes through Cloudflare** <!--f:settings_security.php#config_behind_cloudflare--> | Off | Tick when Cloudflare is the outermost layer; RivetIT then trusts its client-address header. [Details](#reverse-proxies-on-your-side). |

![The Network path card with its self-check table](../images/reference/security/01-network-path.png)

*Figure 2: The Network path settings with the self-check. The last row, "Client address the app records", should be your own public address.*

#### Login key

- **What it affects:** the technician (agent) sign-in only. With the switch on, `login.php` without the right `?key=` redirects away before any password is asked. Department Portal sign-in is not affected.
- **Default:** off, with no secret. If you tick the switch but leave the secret empty, RivetIT saves it as off.
- **Example:** secret `HARBOR22`. Technicians use `https://support.example.com/login.php?key=HARBOR22`. The secret is 3 to 99 letters, digits or underscores and is stored encrypted.
- **If set badly:** the key is only an obstacle, not a second factor; anyone with the address can use it. Changing the secret breaks every saved bookmark. Note that the welcome e-mail from **New User** always builds its sign-in link with the current secret, so the key travels in that e-mail.
- **See also:** [Change the sign-in page](../81-sign-in-security-and-single-sign-on.md#change-the-sign-in-page).

#### 2FA Remember Me Expire

- **What it affects:** how many days a remember-me cookie lasts on a device. The cookie can skip the two-factor prompt, but only for people who are not administrators and have no vault access, unless you allow it in **Allow remember-me to skip two-factor** below.
- **Default:** 30 days. Anything lower is raised to 30 when read and saved (the database column still holds the old default 3, which is why the form never shows it).
- **Example:** 30 means a technician on a trusted laptop enters a code once a month.
- **If set badly:** a very long value leaves a lost laptop trusted for months. Revoke a person's cookies from Users → Edit → Security.
- **See also:** [Require two-factor sign-in](../81-sign-in-security-and-single-sign-on.md#require-two-factor-sign-in).

#### Maximum session length

- **What it affects:** every agent sign-in. After this many minutes the session ends however active the person is, and they sign in again. It also sets the lifetime of the session cookie.
- **Default:** 20160 minutes (14 days). Allowed range 60 to 129600 (90 days); values outside are clamped on save. The idle timeout below ends a session sooner.
- **Example:** 600 (10 hours) for a service desk that works in shifts; people sign in once per shift.
- **If set badly:** 60 signs everyone out every hour mid-ticket. 129600 keeps a stolen session usable for three months. A compliance reviewer will see the number: the Compliance status check "Sign-in sessions are limited" reads it.
- **See also:** [Staff passwords and sessions](../81-sign-in-security-and-single-sign-on.md#staff-passwords-and-sessions).

#### Log retention

- **What it affects:** the nightly cleanup of the activity, app and sign-in logs (also the webhook delivery log and finished jobs). It is the same number as **Activity log retention** on the Compliance page.
- **Default:** 90 days. 0 keeps everything for ever.
- **Example:** 400 keeps 13 months, enough for a yearly audit.
- **If set badly:** too low and an incident older than the limit cannot be investigated. When a compliance preset is chosen, a positive value below the preset minimum is raised to it on save and the page says so.
- **See also:** [Choose how long records are kept](../82-audit-compliance-and-trust.md#choose-how-long-records-are-kept).

#### Allow permanent deletes of archived records

- **What it affects:** whether archived people, locations, printers, network drives, software licenses and products show a **Delete** button that removes them for good.
- **Default:** off (column default 0). Turning it on or off is written to the audit log.
- **Example:** leave off; archive instead. Turn on for one clean-up session, then turn off.
- **If set badly:** left on, one mis-click destroys a record with no restore from inside the app.
- **See also:** [Log retention and permanent deletes](../81-sign-in-security-and-single-sign-on.md#log-retention-and-permanent-deletes).

#### Reverse proxies on your side

- **What it affects:** which address RivetIT records for each sign-in, audit entry and API call. Two security features depend on it: the audit trail's **From** column and the **Allowed IP addresses / CIDR** list on API keys (checked against this address).
- **Default:** Not set. The app then uses the legacy detection from `config.php` and the direct connection. "0" means users reach the server directly; 1 to 5 are shown in the list (the saved value may go to 10). Do not count Cloudflare.
- **Example:** nginx in front of RivetIT: choose 1. With **Traffic comes through Cloudflare** also on, the address comes from Cloudflare's `CF-Connecting-IP` header. The forwarded header is trusted only when the direct connection is a private or loopback address (or a Cloudflare address).
- **If set badly:** too few and every sign-in is logged with the proxy's address, so an API key address list blocks everyone or nobody. Too many and a caller can forge an address in `X-Forwarded-For`. Use the **Self-check** table: "Client address the app records" must be your own public IP.
- **See also:** [Tell RivetIT what is in front of it](../81-sign-in-security-and-single-sign-on.md#tell-rivetit-what-is-in-front-of-it-network-path).

### Vault and encryption-key panels (actions, no fields)

The **Vault Encryption** panel (button **Establish from my session**) and the **Encryption keys** panel (**Rewrap: dry run**, **Rewrap to the active key**, **Add a new key and make it active**, **Make active**, **Retire**) are buttons, not saved settings, so they have no rows. They are explained in [Vault key and encryption keys](../81-sign-in-security-and-single-sign-on.md#vault-key-and-encryption-keys). Key rule: keep an offline copy of the key file, separate from the database backup.

### Sign-in policy form

![The Sign-in policy card](../images/admin-accounts/16-sign-in-policy.png)

*Figure 3: The Sign-in policy form (two-factor, passwords, sessions, vault list).*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Who must use two-factor** <!--f:settings_security.php#mfa_policy--> | Nobody | Nobody, Administrators or All agents must have an authenticator app or passkey. [Details](#who-must-use-two-factor). |
| **Grace period (days)** <!--f:settings_security.php#mfa_grace_days--> | 7 | Days an unenrolled person may still sign in after the policy starts. 0 to 90. [Details](#who-must-use-two-factor). |
| **Allow remember-me to skip two-factor for administrators and users with vault access** <!--f:settings_security.php#remember_me_skips_mfa--> | Off | Lets the remember-me cookie replace the code for the most powerful accounts. [Details](#allow-remember-me-to-skip-two-factor). |
| **Minimum length** <!--f:settings_security.php#password_min_length--> | 12 | Shortest staff password. 12 to 128. [Details](#minimum-length). |
| **Reject passwords found in public breaches** <!--f:settings_security.php#password_hibp_check--> | Off | Checks new passwords against Have I Been Pwned (only a 5-character hash prefix leaves the server). [Details](#reject-passwords-found-in-public-breaches). |
| **Idle timeout (minutes)** <!--f:settings_security.php#session_idle_minutes--> | 480 (8 hours) | Minutes without activity before a sign-in ends. 5 to 129600. [Details](#idle-timeout). |
| **Ask for the password again after (minutes)** <!--f:settings_security.php#vault_stepup_minutes--> | 15 | Showing or copying a credential needs the password if it was last typed longer ago. 0 = never ask. 0 to 1440. [Details](#credential-vault-list-limits). |
| **Reveal limit (per user, per 10 minutes)** <!--f:settings_security.php#vault_reveal_limit--> | 30 | Most reveals and copies per person in 10 minutes; past it they are blocked and administrators are told. 1 to 1000. [Details](#credential-vault-list-limits). |

#### Who must use two-factor

- **What it affects:** local-password agents. People who sign in through a company identity provider are exempt (the provider does the second factor). The per-user **Force MFA on next login** switch on Users still applies when this is "Nobody".
- **Default:** Nobody; grace 7 days. The grace clock starts when the policy is switched on or widened (Nobody to Administrators to All agents), or at account creation if later. A person forced through the per-user switch gets no grace.
- **Example:** set Administrators with grace 14. For 14 days an unenrolled administrator sees a notice with the deadline. After that, every page redirects to the page that sets up two-factor.
- **If set badly:** grace 0 with All agents locks out anyone not yet enrolled at the next request. Nobody leaves passwords alone protecting administrator accounts; the Compliance status checks "Administrators use MFA" and "Multi-factor authentication for every agent" will fail.
- **See also:** [Require two-factor sign-in](../81-sign-in-security-and-single-sign-on.md#require-two-factor-sign-in), [Require MFA and reset it](../80-users-roles-and-department-logins.md#require-mfa-and-reset-it).

#### Allow remember-me to skip two-factor

- **What it affects:** administrators and anyone whose role has any access to the credential vault. With the setting off, the cookie never replaces the code for them and never signs them in without it.
- **Default:** off.
- **Example:** leave off. A technician with no vault access still skips the code on a remembered device.
- **If set badly:** on means a stolen cookie from an administrator's browser is a full sign-in.
- **See also:** [Require two-factor sign-in](../81-sign-in-security-and-single-sign-on.md#require-two-factor-sign-in).

#### Minimum length

- **What it affects:** every new staff password (New User, Edit user, password changes). A password may not equal the person's name, username or e-mail address, and may not pass 1024 characters.
- **Default:** 12, which is also the floor: a stored lower number is raised to 12. Maximum 128.
- **Example:** 16 for administrators-heavy teams.
- **If set badly:** a high value surprises people during resets. **Note:** the New User and Edit user forms still say "Minimum 8 characters" / "Use at least 8 characters". The server applies this setting (12 or more), so an 8-character password is refused with "The password must be at least 12 characters long." The restore (**Restore** on an archived user) did not show the policy check in the code read for this chapter: not verified.
- **See also:** [Staff passwords and sessions](../81-sign-in-security-and-single-sign-on.md#staff-passwords-and-sessions).

#### Reject passwords found in public breaches

- **What it affects:** new and changed staff passwords. RivetIT sends the first 5 characters of the SHA-1 hash to the Have I Been Pwned range service and refuses a password found in the list.
- **Default:** off.
- **Example:** on, then try `Password123456`: refused with "That password appears in a public data breach."
- **If set badly:** the check **fails open**. If the service cannot be reached (an air-gapped server, a blocked host), the password is accepted. The server needs outbound HTTPS to `api.pwnedpasswords.com`.
- **See also:** [Staff passwords and sessions](../81-sign-in-security-and-single-sign-on.md#staff-passwords-and-sessions).

#### Idle timeout

- **What it affects:** how long a person can be away before the sign-in ends. Pages that only poll in the background (live counters, event streams) do not count as activity.
- **Default:** 480 minutes (8 hours). Range 5 to 129600. **Maximum session length** still applies on top.
- **Example:** 30 for a shared service-desk screen.
- **If set badly:** below about 10 interrupts people writing long replies. Above the maximum session length it has no effect. PCI DSS expects idle sessions to end within 15 minutes; the Compliance status page says this is a separate control.
- **See also:** [Staff passwords and sessions](../81-sign-in-security-and-single-sign-on.md#staff-passwords-and-sessions).

#### Credential vault list limits

- **What they affect:** **Ask for the password again after** (default 15 minutes; 0 never asks) and **Reveal limit** (default 30 per 10 minutes). Each reveal or copy of a username or password from the credential list is written to the audit log.
- **Default:** 15 and 30.
- **Example:** step-up 5 and limit 10 for a vault that holds domain-admin passwords.
- **If set badly:** 0 for the step-up removes the second check on a left-open screen. A limit of 1 blocks normal work and floods administrators with alerts.
- **See also:** [Vault key and encryption keys](../81-sign-in-security-and-single-sign-on.md#vault-key-and-encryption-keys).

## Users

**Where:** Administration → Users (Technicians tab). **Permission:** Administrator. **Turn on:** always available.

![The Users list](../images/admin-accounts/03-users-list.png)

*Figure 4: The Users list.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Search Users** <!--f:users.php#q--> | empty | Filters the list by name or e-mail. Not saved. |

### New User, Edit user, Archive, Restore, Export and IR pop-ups

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Name** <!--f:modals/user/user_add.php#name--> | empty | The person's full name, up to 200 characters. Required. |
| **Email** <!--f:modals/user/user_add.php#email--> | empty | Also the sign-in username; must be unique. Required. |
| **Role** <!--f:modals/user/user_add.php#role--> <!--f:modals/user/user_restore.php#role--> | none | Decides what the person can do; required on New User and on Restore. Department limits are on the Access tab. |
| **Password** <!--f:modals/user/user_add.php#password--> | empty | First password. Must pass the policy above (12 characters or more). [Details](#new-user-password). |
| **Force MFA on next login** <!--f:modals/user/user_add.php#force_mfa--> | Off | Requires this person to set up two-factor now, with no grace. Same switch on Edit. |
| **E-mail the user a welcome message with their sign-in link** <!--f:modals/user/user_add.php#send_email--> | On (shown only when e-mail is set up) | Queues a welcome e-mail with the username and sign-in link, never the password. [Details](#new-user-password). |
| **Avatar (optional)** <!--f:modals/user/user_add.php#file--> | none | A picture shown beside the person's name. Any image file. |
| **New Password** (Edit) <!--f:modals/user/user_edit.php#new_password--> | blank = unchanged | Sets a new password and signs the person out everywhere. [Details](#new-password-on-edit-and-restore). |
| **Set a New Password** (Restore) <!--f:modals/user/user_restore.php#new_password--> | empty | New password for a restored archived user; re-keys their vault. [Details](#new-password-on-edit-and-restore). |
| **Reassign Open Tickets and Recurring Tickets To** <!--f:modals/user/user_archive.php#ticket_assign--> | none (required choice) | Who takes the archived person's open tickets and all recurring tickets. "No one" leaves them unassigned. |
| **Include archived users** <!--f:modals/user/user_export.php#include_archived--> | Off | Adds archived users (status Archived) to the CSV export. |
| **Enter your account password to continue** <!--f:modals/user/user_all_reset_password.php#admin_password--> | empty | Confirms an administrator before the incident-response reset. [Details](#ir-reset-all-agent-passwords). |

![The IR pop-up that resets every agent password](../images/reference/security/04-reset-all-passwords.png)

*Figure 5: The incident-response (IR) pop-up. It prints new passwords on a plain page.*

![The Export pop-up](../images/reference/security/05-export-users.png)

*Figure 6: The Export pop-up. The CSV holds what the list shows.*

#### New User password

- **What it affects:** the first sign-in. The password must meet **Minimum length** and may not equal the name or e-mail. The field's own hint says 8; the server requires the policy length.
- **Default:** none. The welcome e-mail option is ticked and only appears when SMTP is configured; it never contains the password, so pass it on separately (phone, not chat).
- **Example:** `Quarter-Maple-7391!` for a new technician, with **Force MFA** ticked.
- **If set badly:** a shared or emailed password defeats the policy. The e-mail's sign-in link includes the login key when one is set.
- **See also:** [Add a user](../80-users-roles-and-department-logins.md#add-a-user).

#### New password on Edit and Restore

- **What it affects:** the person's password and their credential-vault key. The vault key is re-wrapped with the new password. On Edit, all their sessions and remember-me cookies end (your own session is kept if you changed your own password).
- **Default:** blank on Edit keeps the current password. Restore requires a value.
- **Example:** leave Edit blank when changing a role only.
- **If set badly:** **Note:** in the code read for this chapter the Restore handler sets the password without calling the password policy check that Add and Edit use. Treat a restore password as needing the same rules; not verified in the demo.
- **See also:** [Reset a password](../80-users-roles-and-department-logins.md#reset-a-password), [Restore an archived user](../80-users-roles-and-department-logins.md#restore-an-archived-user).

#### IR: reset all agent passwords

- **What it affects:** every active technician account except yours. New random passwords are set, vault keys re-wrapped, sessions ended, and the list `email -- password` is printed on a plain page. Department Portal logins are never touched.
- **Default:** only appears in the menu when there is more than one user.
- **Example:** after a suspected breach, run it, then give each person their new password by phone.
- **If set badly:** the page is the only record of the new passwords; closing it before copying them leaves you resetting one by one. Change your own password first. It is audited as "reset ALL user passwords".
- **See also:** [Export users, and IR](../80-users-roles-and-department-logins.md#export-users-and-ir).

### Invite User (not available)

The **Invite User** pop-up (e-mail and role) exists in the code but its menu entry is commented out and no handler saves it. It cannot be used and is not documented as a setting.

## Roles

**Where:** Administration → Roles. **Permission:** Administrator. **Turn on:** always available.

![The Roles list](../images/admin-accounts/12-roles-list.png)

*Figure 7: The Roles list.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Search Roles** <!--f:roles.php#q--> | empty | Filters roles by name or description. Not saved. |

Role names, the admin switch and per-module levels are on the role pop-ups and are explained in [Roles and permissions](../80-users-roles-and-department-logins.md#roles-and-permissions).

## API Keys

**Where:** Administration → API Keys → Add API key / Edit. **Permission:** Administrator. **Turn on:** always available (the page needs the database update that adds integration clients).

![Add API key, top of the pop-up](../images/api/03-add-key-top.png)

*Figure 8: The Add API key pop-up.*

![The Edit API key pop-up](../images/reference/security/08-api-key-edit.png)

*Figure 9: The Edit API key pop-up. Name, Client ID and secrets cannot be changed here.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Name** <!--f:modals/api/api_key_add.php#name--> | empty | Label for the key, up to 150 characters. Required. Not editable later. |
| **Expires (optional)** <!--f:modals/api/api_key_add.php#expires--> <!--f:modals/api/api_key_edit.php#expires--> | none | Last day the key works (to 23:59:59). Must be tomorrow or later. [Details](#expires-and-access). |
| **Description (optional)** <!--f:modals/api/api_key_add.php#description--> | empty | Up to 500 characters; say which system uses the key. |
| **Allowed IP addresses / CIDR (optional)** <!--f:modals/api/api_key_add.php#allowed_ips--> <!--f:modals/api/api_key_edit.php#allowed_ips--> | blank = any | Only these addresses may use the key. [Details](#allowed-ip-addresses--cidr). |
| **All departments** / **Only these departments** <!--f:modals/api/api_key_form_lib.php#dept_mode--> | none, you must choose | Whether the key sees every department or only chosen ones. [Details](#expires-and-access). |
| **Only these departments** (list) <!--f:modals/api/api_key_form_lib.php#departments[]--> | none | The departments a limited key may see. At least one when "Only these" is chosen. |
| **Access** (checkbox table and other access) <!--f:modals/api/api_key_form_lib.php#scopes[]--> | none | What the key may do: Read, Write, Delete per area, plus training, directory, quality events and sign-in options. [Details](#expires-and-access). |

#### Allowed IP addresses / CIDR

- **What it affects:** who may use the key. It is checked when a token is issued and on every call, against the client address RivetIT records (see [Reverse proxies on your side](#reverse-proxies-on-your-side)).
- **Default:** blank means any address.
- **Example:** `203.0.113.10, 198.51.100.0/24` (example addresses). One per line or separated by commas or spaces; IPv4 and IPv6; up to 100 entries and 8192 characters.
- **If set badly:** a bad entry is refused on save. A correct list with the wrong **Reverse proxies** setting blocks your own server (RivetIT sees the proxy's address) or lets in a forged header.
- **See also:** [Create an API key](../110-api-getting-started.md#create-an-api-key).

#### Expires and Access

- **What they affect:** **Expires** ends the key on that date. **Access** is deny-by-default: nothing is allowed unless ticked, there is no wildcard, and person-bound areas (credentials, profile, notifications, approvals) are never available to a key. At least one access box is required. **Departments** must be chosen explicitly; a key with no department sees nothing.
- **Default:** no expiry; no access; no departments.
- **Example:** a reporting tool: **Read only** preset, **Only these departments**: Finance. Expires in 12 months.
- **If set badly:** no expiry plus Write and Delete on Tickets, with All departments, leaves a long-lived key that can change everything. Changes on Edit apply to tokens already issued at their next request. The `sso` option only lets the key sign people in; it cannot call the API (see [Single sign-on provider](04-users-roles-and-security-b.md#single-sign-on-provider)).
- **See also:** [See what a key can and cannot see](../110-api-getting-started.md#see-what-a-key-can-and-cannot-see).

## Identity provider

**Where:** Administration → Settings → Access & communication → Identity provider. **Permission:** Administrator. **Turn on:** the Department Portal must be on (Settings → Modules); otherwise the tile is hidden.

![The Identity provider page](../images/admin-accounts/19-identity-provider.png)

*Figure 10: The Identity provider page: Microsoft Entra on top, OpenID Connect below, including the optional **Internal identity provider hosts** box (8).*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **MS Entra OAuth App (Client) ID** <!--f:identity_provider.php#azure_client_id--> | empty | The application (client) ID from your Entra app registration, for Department Portal sign-in. |
| **MS Entra OAuth Secret** <!--f:identity_provider.php#azure_client_secret--> | empty | The app's client secret, stored encrypted. Leave blank to keep the saved one. |
| **Enable company SSO sign-in** <!--f:identity_provider.php#oidc_enabled--> | Off | Turns on OpenID Connect sign-in for Department Portal logins. [Details](#openid-connect-switches). |
| **Link logins on first sign-in by email** <!--f:identity_provider.php#oidc_link_by_email--> | Off | Links a blank-subject login to the provider account by exact e-mail on first sign-in. [Details](#openid-connect-switches). |
| **Require the provider to confirm the email is verified** <!--f:identity_provider.php#oidc_require_verified_email--> | On | Refuses first-sign-in linking unless the provider says the e-mail is verified. [Details](#openid-connect-switches). |
| **Let agents sign in with company SSO** <!--f:identity_provider.php#oidc_agent_enabled--> | Off | Adds a company SSO button to the technician sign-in page. [Details](#openid-connect-switches). |
| **Issuer URL** <!--f:identity_provider.php#oidc_issuer--> | empty | The exact issuer from the provider's discovery document. HTTPS only, up to 255 characters. |
| **Internal identity provider hosts (optional)** <!--f:identity_provider.php#oidc_private_hosts_allow--> | empty | Exact host names (comma separated, up to 10, up to 500 characters) of an identity provider that runs on an internal address. By default RivetIT only contacts a provider on a public internet address; a listed host is allowed to resolve to a private address. [Details](#openid-connect-switches). |
| **Client ID** <!--f:identity_provider.php#oidc_client_id--> | empty | The client ID your provider issued for RivetIT. Up to 255 characters. |
| **Client secret** <!--f:identity_provider.php#oidc_client_secret--> | empty | The client secret, stored encrypted. Leave blank to keep the saved one. |

#### OpenID Connect switches

- **What they affect:** **Enable** needs a valid issuer, client ID and secret, and RivetIT fetches the provider's discovery document before saving; if it cannot, it refuses and nothing is enabled. Register `https://<your address>/client/login_oidc.php` as the redirect address at the provider (shown on the page).
- **Default:** enable off, link-by-email off, require-verified on, agent sign-in off, internal hosts empty.
- **Internal identity provider hosts:** every request RivetIT makes to the provider (discovery, keys, token, user info) goes to a vetted address, and redirects are never followed. A host that resolves to a private, loopback, link-local, carrier-grade NAT or cloud-metadata address is refused unless you list its exact host name here (for example `sso.corp.example`); a listed host is still pinned to the address RivetIT resolved. Leave it empty for a provider on the public internet. List only hosts you control.
- **Example:** Keycloak at an example issuer: tick **Enable**, leave **Require verified** on. Link each Department login to the provider subject on Users, or tick **Link by email** for a first sign-in link.
- **If set badly:** with **Require verified** off, anyone who can set their e-mail at the provider to a blank login's address can claim that login. Turn it off only when your provider sends no verified flag (Authentik sends false by default) and only administrators edit e-mails there. **Agent sign-in:** administrators always keep local sign-in and cannot use it; an agent's two-factor code is still asked after SSO; the vault stays locked until they use their password or a passkey.
- **See also:** [OpenID Connect (Department Portal)](../81-sign-in-security-and-single-sign-on.md#openid-connect-department-portal), [Agents and company single sign-on](../81-sign-in-security-and-single-sign-on.md#agents-and-company-single-sign-on).

Continued in [part B](04-users-roles-and-security-b.md): Single sign-on provider, Quality, Compliance, Compliance status, Compliance framework, Audit log, Audit trail and Credential restore.
