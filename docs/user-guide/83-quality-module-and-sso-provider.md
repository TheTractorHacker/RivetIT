# Administration: Quality Module and Single Sign-On Provider

RivetIT is not a quality management system. If your company runs a separate quality management system (QMS, for example Datum), RivetIT can show each person their own items from it in the Department Portal, send it training, completion and people changes, and sign people in to it so they do not need a second password. This guide covers the two administrator pages that set this up: **Quality**, which connects RivetIT to the QMS, and **Single sign-on provider**, which makes RivetIT the place people prove who they are to the QMS.

| | |
|---|---|
| **Where to find it** | **Administration → Quality** and **Administration → Single sign-on provider**, both under **ACCESS** in the left menu. The Quality switch is also in **Settings → Modules** (**Show Quality (quality system integration)**). Both entries appear in the side menu only while the Quality switch is on; with it off they are hidden, so switch it on first to reach them. |
| **Who can use it** | Administrators only. No Read / Modify / Full level applies. People who use Quality are Department Portal logins in the departments you enable. |
| **Turn it on** | Everything is **off until you turn it on**: the module, the sending and receiving of events, and single sign-on. The Department Portal must be on, people need portal logins, and the Training module should be on if training assignments and completions are to flow. |

**Example data, not a live connection.** The screens in this guide show invented values: the quality system is `quality.example.com`, the secrets are random, and the sync history was typed in. Nothing here was tested against a real QMS. The steps are from the product's code and its integration notes, and anything that needs the real QMS to prove is marked **UNVERIFIED LIVE**.

## What it's for

- **People see their own quality items** in the Department Portal: tasks, documents waiting for acknowledgement, required training, corrective actions, notifications, history, and, for managers, a department view. Items are read from the QMS for that person on every page view.
- **RivetIT feeds the QMS**: training assignments and completions, people and departments, as signed events.
- **One sign-in**: a person who is signed in to the portal presses **Open the quality system** and lands in the QMS already signed in. Passwords, sessions and cookies are never shared. The QMS receives a signed statement of who the person is, once.

New in this release (26.10): the whole Quality module and the single sign-on provider. Since 26.10.84 the **Quality** and **Single sign-on provider** menu entries are hidden while **Show Quality** is off.

## A quick tour

![The top of the Quality page: Sync health with its badge and counts, Run sync now, and the Module and schedule form with the switches marked 1 to 6](images/admin-accounts/31-quality-health-and-module.png)

*Figure 1 — **Quality**: health and module. (1) **Sync health**. (2) The state badge. (3) **Run sync now**. (4) **Quality is on**. (5) **Send events to the QMS**. (6) **Sync every (minutes)**.*

The page is one long form-by-form page: **Sync health**, **Module and schedule**, **Connection to the QMS**, **Signing secrets**, **Departments** and **Features**, **Events** and the **Integration error log**. Each part has its own save button; nothing saves until you press it.

## Common tasks

### Connect RivetIT to the quality system

Ask the QMS team for its address, a client id and secret for RivetIT (the QMS token endpoint), and where to enter RivetIT's two signing secrets.

1. Open **Administration → Quality**.
2. Under **Connection to the QMS** enter **QMS address** (https only, for example `https://quality.example.com`). A QMS on a private network must be inside an allowed internal network (**Administration → Webhooks → Allowed internal networks**). Loopback, link-local and cloud-metadata addresses are never allowed.
3. Optionally enter a **Token address** (it must be on the same host as the QMS; the default is the address plus `/api/v1/oauth/token`).
4. Enter **Client id**, **Client secret** and **Scope** (default `quality:read quality:write`). A saved secret is never shown again: its box says **saved (leave blank to keep)**, and **Remove the saved secret** clears it.
5. Select **Save connection**, then **Test connection**. The result (**passed** or **failed**), the time it took and a message are kept under the buttons.

![The Connection to the QMS form with the address, client secret, Test connection and the Signing secrets box marked 1 to 4](images/admin-accounts/32-quality-connection.png)

*Figure 2 — The connection. (1) **QMS address**. (2) **Client secret**. (3) **Test connection**. (4) **Signing secrets**.*

6. Under **Signing secrets**, select **Create** for each direction: **RivetIT to QMS** (the QMS uses it to verify what RivetIT sends) and **QMS to RivetIT** (RivetIT uses it to verify what the QMS sends). Each secret is shown **once**, in a yellow box, straight after you create it: copy it into the QMS at once. Creating a new one (**Replace**) replaces the old one immediately. Events are signed with HMAC-SHA256 in an `X-Rivet-Signature-V2` header.

**UNVERIFIED LIVE.** The test fetches a token and calls the QMS health address; it cannot be proven without a real QMS.

### Choose who may use Quality, and what they see

![The Departments and Features panels with the department tick list, the feature switches and Save departments marked 1 to 3](images/admin-accounts/33-quality-access.png)

*Figure 3 — Access. (1) **Departments**: people in a ticked department may use Quality. (2) **Features**: each part separately switched. (3) **Save departments**.*

1. Under **Departments**, tick the departments whose people may use Quality (a person's department is the one on their contact record), then **Save departments**. Un-ticking removes access at the next request.
2. Under **Features**, switch on only what you need and **Save features**: **My tasks**, **Documents to acknowledge**, **Required training**, **Corrective actions**, **Notifications**, **History**, **Department reporting (managers)** and **Kiosk: counts, training and acknowledgments**. A feature that is off does not appear and is refused on the server. Corrective-action details never appear on a shared (kiosk) screen.
3. In **Module and schedule**, **All departments may use Quality** skips the department list.

### Switch the module on and set the schedule

1. In **Module and schedule**, switch **Quality is on**. Off means the portal pages, the event endpoint, the scheduled sync and sign-in to the QMS all stop at once; settings and history are kept, and Training is not affected. (The same switch is **Show Quality** under **Settings → Modules**.)
2. Optionally switch **Send events to the QMS** (needs the connection and the outbound secret) and **Accept events from the QMS** (needs the inbound secret and an API key with the `quality:events` scope; see the [API getting started guide](110-api-getting-started.md)). The page refuses to save with a message if a secret is missing.
3. Adjust the numbers if needed, then **Save**:

| Field | Default | Limits | What it does |
|---|---|---|---|
| **Sync every (minutes)** | 5 | 1 to 1440 | How often the scheduled sync runs. |
| **Reconcile every (hours)** | 24 | 1 to 720 | How often everything is compared again. |
| **Re-sign-in age (min)** | 15 | 1 to 120 | Acknowledging a document or answering a corrective action needs a sign-in younger than this, or the person's password again. |
| **Connect timeout (s)** | 3 | 1 to 15 | |
| **Total timeout (s)** | 10 | 2 to 60 | |

The sync is done by a background worker (`cron/quality_worker.php`, every 5 minutes), which is installed by the standard installer; while the module is off it exits at once.

### Read the sync health and fix a failed event

**Sync health** shows a badge (**ok**, **degraded**, **failing**, **off** or **not configured**), a headline and the reasons: last QMS check, events waiting (and how long the oldest has waited), dead-lettered events, errors in the last 24 hours, and, per stream (assignments, completions, employees, departments), its position and last problem. **Run sync now** does one pass immediately. **Queue full resync** queues one event for every assignment, completion, person and department: use it after connecting a new QMS; it can be a lot of events.

![The Events section with Replay all dead events, the outbound list and the integration error log marked 1 to 3](images/admin-accounts/34-quality-events.png)

*Figure 4 — Events. (1) **Replay all N dead event(s)**. (2) **Outbound (latest 25)** with status and tries, then the inbound list. The **Integration error log** is a separate section below.*

- **Outbound** events are **pending**, **delivered** or **dead** (given up after 8 attempts). Select **Replay** on a dead one, or **Replay all** to try them again. In the picture the badge reads **failing** because one example event is dead; replaying it clears the reason.
- **Inbound** events show what the QMS sent: received time, type, event id, status and detail.
- The **Integration error log** shows area, code, HTTP status, message and a correlation id (the same id the QMS logged). No secrets, tokens or personal data are written to it. Entries are kept 30 days; **Clear** empties it.

### Let people open the quality system (single sign-on provider)

RivetIT is an OpenID Connect provider for the QMS (the QMS is the "relying party"). It uses the authorization-code flow with PKCE (S256) and signs ID tokens with ES256. Only a stable person id (and, if you allow it, the display name) is shared. Email, phone and PIN are never shared. This is separate from signing *into* RivetIT with an outside provider, which is in the [sign-in security guide](81-sign-in-security-and-single-sign-on.md).

1. **Register the QMS.** Under **Administration → API Keys**, create a key for the QMS and tick the **sso** capability (add the training scopes only if the same system also calls the training API). Copy its client id and secret once; the secret goes to the QMS team. The [API getting started guide](110-api-getting-started.md) covers creating keys.
2. Open **Administration → Single sign-on provider**. Under **Quality system registration** the key appears (marked **Not registered yet** until you save). Enter **Redirect URIs (one per line)**: exact addresses only, no wildcards, https required (http only for localhost), at most 10; the return address in every sign-in request must match one character for character. Enter the **Login address for the portal button**: where **Open Quality** sends the browser (the QMS's own "start sign-in" address, https). Leave it blank to hide the button. Tick **Also share the person's display name (profile scope)** if the QMS needs it. Select **Save registration**.
3. Give the QMS the addresses under **Addresses to give the Quality system**: the **Issuer** and the **Discovery URL** (with a **Copy** button). The public keys are published at `/oidc/jwks`.
4. Switch **Single sign-on is on** (the kill switch) and **Save**.

![The Single sign-on provider page with Open Quality as administrator, the two switches, the sign-in age field and the discovery address marked 1 to 5](images/admin-accounts/35-sso-provider.png)

*Figure 5 — **Single sign-on provider**. (1) **Open Quality as administrator**. (2) **Single sign-on is on**. (3) **Let administrators open Quality**. (4) **Longest portal sign-in age (minutes)**. (5) **Discovery URL**.*

![The registration form with redirect URIs, login address, the profile tick, Rotate signing key and the recent sign-in activity table marked 1 to 5](images/admin-accounts/36-sso-registration-and-activity.png)

*Figure 6 — Registration, signing key and activity. (1) **Redirect URIs**. (2) **Login address for the portal button**. (3) The display-name tick. (4) **Rotate signing key**. (5) **Recent sign-in activity**.*

The settings on the page:

| Setting | Default | Limits | Meaning |
|---|---|---|---|
| **Single sign-on is on** | off | | The kill switch: off ends sign-ins and token exchanges at once and hides the portal button. |
| **Let administrators open Quality** | on | | Adds **Open Quality** to the administrator's name menu and to the department preview; an administrator signs in as themselves, with no department. |
| **Longest portal sign-in age (minutes)** | 480 | 5 to 1440 | A portal sign-in older than this is asked to sign in again before Quality opens. |
| **ID token lifetime (seconds)** | 300 | 60 to 600 | |
| **Access token lifetime (seconds)** | 300 | 60 to 600 | No refresh tokens are issued. Authorization codes last 60 seconds and cannot be changed. |

If the server address (the "base URL") is not set, the page shows **No issuer address** and single sign-on stays off until it is fixed. If the database update is missing, the page says so.

**Open Quality as administrator** signs you in to the QMS as yourself (an administrator, no department); each use is logged in the activity table. The same **Open Quality** item is in your name menu once Quality and single sign-on allow it.

![The name menu with Open Quality marked 1](images/admin-accounts/37-account-menu-open-quality.png)

*Figure 7 — The name menu with **Open Quality** (1).*

**Who may sign in.** The provider is on **and** the person is an eligible portal person: not archived, employment status active, with an enabled portal login, in an active department, with the portal on and not stuck at the portal's own "set up two-factor first" page. Quality must be on and the person's department enabled (or **All departments**). The check runs again at the authorization, the token exchange and the user-information call, so disabling a person, a department or the provider takes effect at the next call, not when a token expires. Agents (other than via the administrator button) and shared kiosk screens are refused.

**Rotate signing key** creates a new ES256 key, which signs every new token at once; the old one stays published for 15 minutes so tokens it signed can still be verified. The private key is stored encrypted and is never shown.

**Recent sign-in activity** lists the last 50 events: when, event, **ok** or **refused**, a reason code (for example `department_not_enabled`), the person, the client, the address and a note. Rows hold codes and ids only, never codes, tokens or secrets.

**UNVERIFIED LIVE.** The sign-in flow needs the real QMS to complete; the example registration here cannot reach one.

### What people see

- **Department Portal**: a **Quality** tab and home-page tiles with the sections you switched on, a department view for managers (primary or technical contact, or portal role Manager), and an **Open the quality system** button. Acknowledging a document or answering an action asks for the password again unless the person signed in within the **Re-sign-in age**. Described from the employee side in the [portal guide](70-employee-portal-for-employees.md).
- **Kiosk** (a shared screen): counts, the person's required training and the titles of documents waiting for acknowledgement, which need the PIN. Corrective actions are never shown on a kiosk.
- **Administrators** see **Open Quality** in the name menu (above).

## Reference

### Sync health states

| State | Meaning |
|---|---|
| **ok** | Connected and in sync. |
| **degraded** | Working, with problems worth a look. |
| **failing** | Not working, or events have been given up on and wait for a replay. |
| **off** | The module is switched off. |
| **not configured** | The module is on, but the connection is not set up. |

### Outbound event statuses

| Status | Meaning |
|---|---|
| **pending** | Waiting to be sent or retried. |
| **delivered** | The QMS accepted it. |
| **dead** | Given up after 8 attempts. **Replay** to try again. |

### Where the settings live

| What | Where |
|---|---|
| Module switch | **Quality → Quality is on**, or **Settings → Modules → Show Quality** |
| Connection, secrets, departments, features | **Quality** |
| Provider switch, token lifetimes, registration, signing key | **Single sign-on provider** |
| The QMS's own key (client id, scopes) | **API Keys** (see [API getting started](110-api-getting-started.md)) |

## Tips and good practice

- Go live with one department ticked and one test person. Confirm they see their own items and that someone in another department sees no Quality link.
- Use **Test connection** after every change to the address, client id or secret.
- Switch on only the features you will actually use.
- Check **Sync health** after a QMS outage: replay dead events instead of queueing a full resync.
- Keep **Longest portal sign-in age** short (the default is 8 hours) if shared computers are used.
- If something goes wrong, switch **Single sign-on is on** off first: it stops sign-ins and token exchanges at once without losing any settings.
- Run the checks on a test QMS before turning anything on for everyone.

## Related guides

- [Sign-in security and single sign-on](81-sign-in-security-and-single-sign-on.md), for signing in to RivetIT with an outside provider.
- [Audit, compliance and trust](82-audit-compliance-and-trust.md), where changes to these pages are recorded.
- [API getting started](110-api-getting-started.md), for creating the key the QMS uses.
- [Portal administration](72-portal-administration.md) and the [Department Portal for employees](70-employee-portal-for-employees.md).
- [Training overview](40-training-overview-and-permissions.md), for the assignments and completions that are sent to the QMS.
