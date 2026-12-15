# Administration: Sign-in Security and Single Sign-On

This guide covers the rules that protect sign-in to RivetIT and the ways people can sign in without a local password. It starts with **Administration → Settings → Security** (the login page, sessions, passwords, two-factor policy and the keys that protect stored secrets) and then covers **Administration → Settings → Identity provider**: Microsoft Entra, a company OpenID Connect provider, and Odoo.

| | |
|---|---|
| **Where to find it** | **Administration → Settings** opens an overview. Under **Access & communication**: **Security** and **Identity provider**. The Odoo sign-in card is under **Integrations**. |
| **Who can use it** | Administrators only (role with **Admin access: Yes**). No Read / Modify / Full level applies. |
| **Turn it on** | Security settings are always available. **Identity provider** appears only while the Department Portal is on (**Settings → Modules**). Single sign-on for agents is off until you switch it on. |

## What it's for

- **Sign-in policy**: require two-factor sign-in for administrators or for all technicians, with a grace period; set the shortest staff password; end idle and long sessions; limit how often passwords can be revealed from the credential list.
- **Login page**: show a message, hide the technician sign-in behind a secret address, and tell RivetIT what sits in front of it so each sign-in is recorded with the right address.
- **Keys**: the credential vault key and the encryption keys that protect mail passwords, API keys, webhook secrets and two-factor seeds.
- **Single sign-on**: let Department Portal people (and, if you choose, technicians) sign in through Microsoft Entra, a company OpenID Connect provider or Odoo, instead of a local password.

New in this release (26.10): the **Sign-in policy** card (MFA policy with a grace period, the 12-character password floor, breached-password check, idle timeout, vault step-up), recovery codes for two-factor, an **Encryption keys** panel with a rewrap, the **Network path** settings, status chips on the identity provider page, and optional company SSO for technicians.

## A quick tour

**Administration → Settings → Security** is one long page with a jump bar at the top (**On this page**). It holds two forms, each with its own save button: the **Security** card (**Save**) and the **Sign-in policy** card (**Save sign-in policy**). The vault and key panels above them are actions, not forms.

![The Security card with the login message, login key, remember-me days, maximum session length, log retention, permanent deletes switch and proxy list marked 1 to 7](images/admin-accounts/15-security-settings.png)

*Figure 1 — The **Security** card. (1) **Login Message**. (2) The login key switch. (3) **2FA Remember Me Expire**. (4) **Maximum session length**. (5) **Log retention**. (6) **Allow permanent deletes of archived records**. (7) **Reverse proxies on your side**. Save with **Save** at the bottom.*

## Common tasks

### Change the sign-in page

1. Open **Settings → Security**.
2. Type text in **Login Message** to show it on the sign-in page. The page's colours follow **Settings → Theme**, and **Settings → Appearance → Logo Background** sets the backing behind your logo.
3. To hide the technician sign-in, switch on **Require a login key to access the technician login page?** and fill in **Login key secret value** (letters, digits and underscores, 3 to 99 characters). Technicians then open `/login.php?key=` followed by the secret. Without it the sign-in returns to the sign-in page. Turning the switch on with no secret leaves it off.
4. Select **Save**.

The login key hides the page from casual visitors; it is not a password. Company SSO for technicians is not offered while a login key is required, because the key hides the sign-in page.

### Require two-factor sign-in

Two-factor sign-in means a 6-digit code from an authenticator app (or a recovery code) after the password. You can require it per person (**Force MFA on next login** in **Users**) or for a whole group with the policy.

![The Sign-in policy card with the who-must-use-two-factor list, grace period, remember-me switch, minimum password length, breach check, idle timeout and vault step-up marked 1 to 7](images/admin-accounts/16-sign-in-policy.png)

*Figure 2 — The **Sign-in policy** card, here with **Administrators** chosen on screen (not saved). (1) **Who must use two-factor**. (2) **Grace period**. (3) Remember-me switch. (4) **Minimum length**. (5) **Breached-password check**. (6) **Idle timeout**. (7) **Ask for the password again after**.*

1. Scroll to **Sign-in policy → Two-factor authentication**.
2. Choose **Who must use two-factor**: **Nobody (each user can still be required in Users)**, **Administrators**, or **All agents**.
3. Set **Grace period** in days (0 to 90, default 7). A person who is required but has not set it up can still sign in for that many days after the policy is switched on, or after their account was created if that is later. They see a notice naming the deadline.
4. Select **Save sign-in policy**.

After the grace period a person without an authenticator app can open only the account pages needed to set one up; every other page sends them to a "Multi-Factor Authentication Enforced" page where they scan a QR code and enter a code. Accounts that sign in through a company identity provider are not affected, because the provider does the second factor.

**Allow remember-me to skip two-factor for administrators and users with vault access** is off by default: a remember-me cookie ("trusted device") then never replaces the second factor for those people. For everyone else, **2FA Remember Me Expire** (on the Security card, minimum 30 days) sets how long a trusted device skips the code.

Each person sets up two-factor, passkeys and **recovery codes** under **Account → Security** (see the [Your account guide](02-your-account.md)). Recovery codes are ten single-use codes that can be typed instead of an authenticator code; making a new set cancels the old ones. If someone loses their phone, reset their two-factor from **Users → Edit → Security** (see the [users guide](80-users-roles-and-department-logins.md#require-mfa-and-reset-it)).

### Staff passwords and sessions

| Setting | What it does |
|---|---|
| **Minimum length** | Shortest password a technician may set: 12 to 128, default 12. It can never be lower than 12, even if an old value is stored. A password may not equal the person's name, username or email. There are no composition rules, and long passphrases are accepted. |
| **Breached-password check** | Off by default. When on, passwords found in public breaches are refused. Only the first 5 characters of the password's SHA-1 hash leave the server (Have I Been Pwned range service); if the service cannot be reached the password is accepted. |
| **Idle timeout** | Minutes without activity before a sign-in ends: 5 to 129600, default 480 (8 hours). Pages that only poll in the background do not count as activity. |
| **Maximum session length** (Security card) | Minutes after which a sign-in always ends, however active: 60 to 129600 (90 days), default 20160 (14 days). The shorter of the two limits wins. |
| **Ask for the password again after** | Showing or copying a username or password from the credential list needs the account password if it was last entered longer ago than this many minutes (0 = never ask, default 15). |
| **Reveal limit** | Reveals and copies per person per 10 minutes before they are blocked and administrators are notified (1 to 1000, default 30). Every reveal and copy is in the audit log. |

Department Portal passwords have their own, shorter rule (8 characters minimum, set in the department login pop-up).

Other protections work without settings:

- **Address block.** Fifteen failed sign-ins from one address (an IPv4 address or an exact IPv6 address) in 10 minutes block that address, and the block is written to the audit log. A whole IPv6 /64 network is blocked only after 60 failures, so one noisy host does not shut out a shared network at once. Opening the sign-in page alone is never blocked.
- **Per-account budgets.** Each account also has its own limit on failed passwords and on failed second-factor codes within a few minutes. Web and mobile-app sign-ins are counted separately.
- **Known addresses.** An address that has signed in to an account before (within 30 days) is let through to that account's own limits. RivetIT keeps this "signed in from here before" list in its database (the `login_recognition` table: account, address and last-seen time, kept 31 days), so it works even when Redis is off. A password change by the account owner keeps only the address it was made from; an administrator reset, a disable, "sign out everywhere" and an MFA or passkey change clear them all.
- **Shared networks.** The per-address limit (30 password steps per 5 minutes) still applies to names nobody has signed in to from that address before. Behind one office address or a shared /64, a noisy machine can make its neighbours' sign-ins to unrecognised accounts wait up to 5 minutes.

### Log retention and permanent deletes

**Log retention** is the number of days the activity, app and sign-in logs are kept; a nightly job deletes older entries. **0 keeps them forever** (in earlier releases 0 deleted everything older than today). A compliance preset under **Settings → Compliance** is a minimum: a shorter number is raised to it, and the page tells you. See the [audit and compliance guide](82-audit-compliance-and-trust.md#choose-how-long-records-are-kept).

**Allow permanent deletes of archived records** is off by default. When on, an archived person, location, printer, network drive, software license or product shows a **Delete** button that removes it for good. Leave it off unless you need it; turning it on or off is written to the audit log.

### Tell RivetIT what is in front of it (network path)

Every sign-in is recorded with an address. Behind a proxy or load balancer the app would record the proxy's address unless told otherwise.

1. Under **Network path**, choose **Reverse proxies on your side** (nginx, a load balancer and so on, not counting Cloudflare): **0** to **5**, or **Not set** to keep the older detection from the configuration file.
2. Switch on **Traffic comes through Cloudflare** if it does.
3. **Save**, then read the **Self-check (this request)** box: **Client address the app records** should be your own public address. A forwarded address is believed only when the direct connection comes from an address you would expect.

### Vault key and encryption keys

![The Vault Encryption and Encryption keys panels with the establish button, key facts and rewrap buttons marked 1 to 3](images/admin-accounts/17-vault-and-keys.png)

*Figure 3 — Keys. (1) The vault button. (2) What format new values are written in and where the key file is. (3) **Rewrap: dry run** and the other rewrap buttons.*

**Vault Encryption** concerns the Credentials page. Stored credentials are encrypted with one shared key, and each person holds a personal copy locked with their password. RivetIT also keeps a "canonical" copy so a person who loses their copy (for example an archived and restored user) gets the right key back at their next password sign-in.

- If the card says **Canonical vault key established**, nothing is needed; the button then reads **Re-establish from my session**.
- If it warns that no key has been established, passkey sign-ins cannot open the vault. Sign in with your password and select **Establish from my session**, then confirm. It copies the key from your current session, so it fails if your vault is locked.
- The card counts active users with no key of their own; they fix themselves at their next sign-in.

**Encryption keys** protect other stored secrets: mail passwords, API keys, webhook secrets and two-factor seeds. The panel shows where the key file is, each key's id, fingerprint, creation date, age and how many values are sealed with it, and a rewrap status. Key material is never shown. To rotate a key: add a key, run the rewrap until nothing is left on the old one, keep the old key for one backup cycle, then retire it. **Rewrap: dry run** counts what would move; **Rewrap to the active key** moves values (it works for 20 seconds per click, so click again until it reports 0). Adding, activating and retiring keys is done on the server with `scripts/keys_cli.php`; the panel says so. Keep an offline copy of the key file, separate from the database backup and the backup passphrase.

## Single sign-on

**Administration → Settings → Identity provider** lets people sign in without a local password. The page opens with a status line showing **Microsoft Entra** (**Configured** or **Not set up**) and **OpenID Connect** (**On**, **Off**, or **On, but issuer or client ID missing**), and has two forms, each with its own save button.

![The Identity providers page with nothing configured yet](images/admin-accounts/18-identity-provider-empty.png)

*Figure 4 — The Identity providers page as it ships: both providers show as not set up.*

![The Identity providers page with example values: status chips, Microsoft client ID and secret, the OpenID Connect switches and the issuer and the internal-hosts box marked 1 to 8](images/admin-accounts/19-identity-provider.png)

*Figure 5 — The same page with example values (not a live connection). (1) Status chips. (2) **MS Entra OAuth App (Client) ID**. (3) **MS Entra OAuth Secret**; a saved secret is never shown again and its box says **Saved — leave blank to keep**. (4) **Enable company SSO sign-in**. (5) **Link logins on first sign-in by email**. (6) **Let agents sign in with company SSO**. (7) **Issuer URL**. (8) **Internal identity provider hosts (optional)**.*

**UNVERIFIED LIVE.** The demo has no Microsoft tenant or identity provider, so these steps are written from the code and the product's own setup notes, not from a live sign-in.

### Microsoft Entra (Department Portal)

1. In the Microsoft Entra admin center, register an application. Add the web redirect address `https://` followed by your RivetIT address and `/client/login_microsoft.php`, and create a client secret.
2. Enter the **MS Entra OAuth App (Client) ID** and the **MS Entra OAuth Secret**, then select **Save**.
3. For each person, open **Administration → Users → Department logins → Edit** and set **Sign-in method** to **Microsoft Entra**. Their RivetIT email must match their Microsoft sign-in name.

The sign-in page then shows **Login with Microsoft Entra**. Emptying the client ID turns the feature off. The Entra directory sync and device sync are a separate setup; see the [directory, Entra, Intune and Odoo guide](102-directory-entra-intune-and-odoo.md).

### OpenID Connect (Department Portal)

Use this for Authentik, Keycloak, Ory Hydra or another provider that supports the authorization-code flow with PKCE. One provider is accepted at a time.

1. In your provider, create a confidential client with the authorization-code flow, PKCE S256 and the `openid` scope. Register the exact redirect address shown on the page (your address followed by `/client/login_oidc.php`); wildcards are not allowed.
2. In RivetIT, tick **Enable company SSO sign-in**. Enter the **Issuer URL** (HTTPS, exactly as in the provider's discovery document), **Client ID** and **Client secret**, and select **Save OpenID Connect**. Saving with the switch on checks the provider's discovery document and refuses to enable if it cannot be read.
   If your provider runs on an internal address (a private network, not the public internet), RivetIT refuses to contact it by default. Type its exact host name, for example `sso.corp.example`, in **Internal identity provider hosts (optional)** (comma separated, up to 10) before you save. Anything not listed that resolves to a private, loopback, link-local or cloud-metadata address stays refused.
3. Link each person. Either edit their department login, set **Sign-in method** to **OpenID Connect** and paste their **OpenID Connect subject (sub)** from the provider; or tick **Link logins on first sign-in by email**, leave the subject blank, and the first sign-in links the matching email. After linking, only the subject is used, so later email changes never matter.
4. Keep **Require the provider to confirm the email is verified** on unless your provider cannot send that flag (Authentik sends false by default); with it off, anyone who can set their provider email to a blank login's email can claim that login.

The sign-in page then shows **Login with company SSO**.

![The sign-in page with Login with Microsoft Entra and Login with company SSO marked 1 and 2](images/admin-accounts/38-sign-in-page.png)

*Figure 6 — The sign-in page once providers are on. (1) **Login with Microsoft Entra**. (2) **Login with company SSO**. With agent SSO on, the technician button **Sign in with company SSO** also appears above the password boxes. A **Login with Odoo** button appears the same way when Odoo sign-in is on.*

To stop OpenID Connect at once, clear **Enable company SSO sign-in**. Existing sessions continue until they expire or the person signs out.

### Agents and company single sign-on

Technicians can use the same provider, off by default.

1. Tick **Let agents sign in with company SSO** (and save the OpenID Connect form). The technician sign-in page then shows **Sign in with company SSO**.
2. Open **Administration → Users → Edit** on the technician. Under **Company SSO sign-in** enter the provider's immutable **Provider subject (sub)**, not an email address, and save. Leave it blank to turn SSO off for that person.

![The Edit user pop-up showing the Company SSO sign-in section with the provider subject box marked 1](images/admin-accounts/20-agent-company-sso.png)

*Figure 7 — The Company SSO sign-in section of the Edit user pop-up (shown only while agent SSO is on). (1) **Provider subject (sub)**.*

- Email is never used to match a technician, and there is no first-sign-in email link for technicians.
- **Administrators cannot use it.** An administrator role cannot be linked, so an outage or mistake at the provider can never lock everyone out.
- **Two-factor stays local**: a technician who has two-factor still enters their code after the provider sign-in.
- **The credential vault stays locked** after SSO. Signing in with a password or passkey unlocks it.
- Logging out ends the RivetIT session only; if the provider session is still active the person can sign in again at once.

### Odoo sign-in

If you use Odoo, employees can click **Department Portal** in Odoo and arrive in RivetIT without another password, through the `rivetit_sso` Odoo addon (Odoo 19 and 20). The RivetIT side is the **Odoo Department Portal sign-in** card under **Settings → Integrations**: **Integration ID**, **Odoo company ID**, **Dedicated integration secret**, **Enable Odoo sign-in**, **Save Odoo sign-in** and **Test connection**. People still need a department login whose **Sign-in method** is **Odoo employee** and a linked Odoo employee; RivetIT never creates a login from an Odoo sign-in. The addon steps are in the [directory, Entra, Intune and Odoo guide](102-directory-entra-intune-and-odoo.md). **UNVERIFIED LIVE.**

## Reference

### Security page fields

| Field | Card | Default | Limits |
|---|---|---|---|
| **Login Message** | Security | empty | Text shown on the sign-in page. |
| **Require a login key…** / **Login key secret value** | Security | off | Secret: letters, digits, underscore, 3 to 99 characters. |
| **2FA Remember Me Expire** | Security | 30 days | Minimum 30. |
| **Maximum session length** | Security | 20160 minutes | 60 to 129600. |
| **Log retention** | Security | 90 days in the demo; 0 keeps forever | Raised to a compliance preset's minimum. |
| **Allow permanent deletes of archived records** | Security | off | |
| **Reverse proxies on your side** / **Traffic comes through Cloudflare** | Security | Not set / off | 0 to 5 proxies, or Not set. |
| **Who must use two-factor** | Sign-in policy | Nobody | Nobody, Administrators, All agents. |
| **Grace period** | Sign-in policy | 7 days | 0 to 90. |
| **Allow remember-me to skip two-factor…** | Sign-in policy | off | |
| **Minimum length** | Sign-in policy | 12 | 12 to 128. |
| **Breached-password check** | Sign-in policy | off | |
| **Idle timeout** | Sign-in policy | 480 minutes | 5 to 129600. |
| **Ask for the password again after** | Sign-in policy | 15 minutes | 0 to 1440. |
| **Reveal limit** | Sign-in policy | 30 per 10 minutes | 1 to 1000. |

All changes to the sign-in policy are written to the audit trail with the old and new values (see the [audit guide](82-audit-compliance-and-trust.md)).

### Sign-in methods

| Method | Applies to | Where it is set | Needs |
|---|---|---|---|
| Local password | Everyone | Users / Department logins | The password policy above (technicians) or 8 characters (department logins). |
| Passkey | Technicians | Account → Security | A device with Touch ID, Face ID or a security key. Passkeys cannot open the credential vault. |
| **Microsoft Entra** | Department logins | Identity provider; login's **Sign-in method** | Entra app registration. |
| **OpenID Connect** | Department logins; technicians if enabled | Identity provider; login's **Sign-in method** or **Provider subject (sub)** | A provider with PKCE. |
| **Odoo employee** | Department logins | Integrations; login's **Sign-in method** | The `rivetit_sso` addon and a linked employee. |

## Tips and good practice

- Turn on the two-factor policy for **Administrators** first, then **All agents**, with a grace period long enough for everyone to enrol. Check the **No MFA** chip in **Users** afterwards.
- Make sure at least one administrator signs in with a local password or passkey, so a provider outage cannot lock you out.
- Establish the canonical vault key (**Establish from my session**) before anyone starts using passkeys.
- After a proxy or load-balancer change, open the **Self-check** box and confirm the recorded address is a real client address; otherwise failed-sign-in blocks and the audit trail show the proxy instead of the person.
- Keep an offline copy of the encryption key file, separate from database backups.
- Test a single-sign-on setup with one test login before switching everybody over, and keep that person's local password until it works.

## Related guides

- [Users, roles and department logins](80-users-roles-and-department-logins.md)
- [Audit, compliance and trust](82-audit-compliance-and-trust.md)
- [Quality module and single sign-on provider](83-quality-module-and-sso-provider.md), where RivetIT itself is the provider.
- [Your account](02-your-account.md), for passkeys, recovery codes and trusted devices from the person's side.
- [Directory, Entra, Intune and Odoo](102-directory-entra-intune-and-odoo.md)
- [Portal administration](72-portal-administration.md)
