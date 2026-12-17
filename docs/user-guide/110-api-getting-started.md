# API Getting Started

RivetIT has a REST API for scripts, reports, other business systems and the mobile app. This page is for the person who connects something to it: it explains the two kinds of credential, how to create an API key, how to get an access token, how to make your first call, what the limits are and what the error messages mean. The [API Reference Guide](111-api-reference-guide.md) lists what you can call.

| | |
|---|---|
| **Where to find it** | Click your name at the top right → **Administration** → **API Keys** (create and manage keys) and **API Docs** (the interactive reference). The API itself is at `https://<your host>/api/v1`. |
| **Who can use it** | Creating and editing keys: administrators only. Using a key: whatever you give it to. |
| **Turn it on** | Nothing to switch on. The API answers as soon as a key exists. Rate limits need Redis (see [Rate limits](#rate-limits)). |

> **About the examples.** Every command below was run against the guide's demo company (Summit Ridge Manufacturing) with a throw-away key that was deleted afterwards, and the responses are the real ones, shortened where marked with `…`. The host name `helpdesk.example.com` stands for your own address. The demo only answers over plain HTTP on a local address; always use `https://` for real.

## What it's for

- Pull tickets, assets, departments or reports into a spreadsheet, a BI tool or a dashboard.
- Let a script create or update tickets, for example from a monitoring tool.
- Feed people and training data to another system (a quality system, a learning platform) with a read-only key.
- Build or understand the mobile app, which signs in as a person.

## Two kinds of credential

The API has **two ways in** and they are not interchangeable.

| | **API key** (a machine) | **User session token** (a person) |
|---|---|---|
| Made in | **Administration → API Keys** | `POST /api/v1/auth` with a person's email and password |
| What you hold | A **Client ID** (`ic_…`) and a **secret**, exchanged for a 10-minute access token | A long-lived token tied to one person and device |
| Acts as | Nobody: a disabled, role-less "API integration service" account. It never acts as a person or an administrator. | That person, with their own role and department limits |
| Limited by | The **scopes** you tick and the **departments** you choose | The person's permissions |
| Used for | Scripts, BI, other systems | The mobile app, and person-bound routes (`/me`, approvals, credentials, notifications) |
| Listed in | **API Keys** | **Account → Security → Mobile App Tokens** (for that person) |

The old `X-Api-Key` header, the `?api_key=` query parameter and a body `api_key` field **no longer work**; a request that sends one is answered `401` with a message pointing at the token endpoint. Keys converted from the old kind show **No secret yet** until an administrator presses **Create secret**.

## A quick tour

### The API Keys page

![The API Keys list with four keys, their access, departments and status](images/api/01-api-keys-list.png)

*Figure 1 — Administration → API Keys, with three example keys and one seeded one. (1) **Add API key**. (2) **Access**: what the key may do ("Read only: 20 areas", "Read & write: 20 areas", or "No general API access" with the training and directory access listed under it). (3) **Departments**. (4) **Last used**. (5) **Status**. (6) **Actions**: **Edit** and the three-dot menu.*

Click the arrow at the start of a row to open its details.

![A key opened to show its Client ID, access marks, secrets and the Rotate secret control](images/api/02-key-details.png)

*Figure 2 — A key's details. (1) The access marks: **R** read, **W** write, **D** delete for each area. (2) **Revoke** ends one secret. (3) **Keep the current secret working for** (the overlap while you switch systems over). (4) **Rotate secret** (**Create secret** for a key with none). The panel also shows the Client ID with a **Copy** button, when the key was created and last used, its expiry, its departments and its IP addresses.*

A key can hold at most **two active secrets**, so you can rotate without a gap: create the new secret, change the other system over, then **Revoke** the old one (or let the overlap run out). The secret is stored only as a hash.

## Common tasks

### Create an API key

1. Open **Administration → API Keys** and press **Add API key**.

![The Add API key pop-up: name, expiry, description, departments and the access presets](images/api/03-add-key-top.png)

*Figure 3 — **Add API key**. (1) **Name**. (2) **Expires (optional)**. (3) **Departments**: **All departments (including people with no department)** or **Only these departments**; there is no default, and a key with no department sees nothing. (4) **Presets**: **Read only**, **Read & write**, **Clear**.*

2. Enter a **Name** such as "BI dashboard (read only)" and, if you want, an expiry date and a description.
3. Choose the **Departments** the key may see. Anything outside them behaves as if it does not exist.
4. Choose the **Access**.

![The access table with one row per area and Read, Write and Delete columns](images/api/04-add-key-access.png)

*Figure 4 — **Access**. (1) The columns **Read**, **Write**, **Delete**. (2) One row per area. A preset ticks a whole column.*

Access is **deny by default** and there is no wildcard: ticking Write does not also grant Read. The method of the request decides which one it needs (`GET` and `HEAD` read; `POST`, `PUT` and `PATCH` write; `DELETE` delete).

![Other access options for training, directory, quality events and single sign-on, and the IP address box](images/api/05-add-key-other-access.png)

*Figure 5 — Below the table: **Other access** (the training catalog, assignments, completions and evidence files; the directory of employees and departments; quality events; single sign-on) and **Allowed IP addresses / CIDR (optional)**.*

5. Optionally enter **Allowed IP addresses / CIDR**, one per line. Blank means any address.
6. Press **Create key and show secret**.

![The one-time pop-up showing the Client ID and the client secret with Copy buttons](images/api/06-secret-popup.png)

*Figure 6 — The secret is shown **once**. (1) **Client ID**. (2) **Client secret**. (3) The warning: RivetIT keeps only a hash, so a lost secret cannot be shown again and you must create a new one. (4) **I have copied the secret**. The key in this picture was a throw-away and was deleted.*

7. Copy both values into the other system's settings or a secrets store, then press **I have copied the secret**.

To stop a key, open the three-dot menu on its row.

![The key's three-dot menu with Revoke key and Delete key](images/api/07-key-menu.png)

*Figure 7 — The row menu: **Revoke key** (the key stops working but stays in the list) and **Delete key** (removes it).*

### Get an access token

The Client ID and secret are the username and password for a short-lived token. Send them form-encoded to `/oauth/token`:

```sh
curl -s -X POST https://helpdesk.example.com/api/v1/oauth/token \
  -d grant_type=client_credentials \
  -d client_id=ic_e9492f546d8740366251 \
  -d client_secret="$RIVET_SECRET"
```

The real response (the `access_token` is a long signed value, shortened here):

```json
{"access_token":"eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.…","token_type":"Bearer","expires_in":600,
 "scope":"api:alerts:read api:appointments:read api:assets:read api:clients:read … api:worksheets:read"}
```

The token lasts **600 seconds (10 minutes)**. It is checked on every request: its signature, issuer, audience and expiry, that the key and its secret are still active, the IP address and the scope. Ask for a new one before it runs out. You may add `-d "scope=directory:read lms:read"` to receive a token with only some of the scopes the key holds; asking for one the key does not hold is refused with `400` and the code `invalid_scope` (from the code; not run against the demo).

### Make your first call

Send the token in an `Authorization` header:

```sh
curl -s "https://helpdesk.example.com/api/v1/tickets?limit=2" \
  -H "Authorization: Bearer $TOKEN"
```

Real response from the demo (one ticket shown):

```json
{"data":[{"id":327,"number":255,"subject":"Request access to the shared onboarding folder",
  "priority":"Low","status":"New","status_color":"#dc3545","client":"Human Resources",
  "assigned_to":null,"created_at":"2026-11-04 19:57:11","due_at":null,
  "resolved_at":null,"updated_at":null}, …],
 "total":58,"page":1,"limit":2}
```

`data` holds the page, `total` is the number of matches, and `page` and `limit` (default 20) page through them. Filters go in the query string, for example `?status=Open&priority=High&limit=1`; with that filter the demo answered `"total":36`. A single record is `GET /tickets/{id}`:

```sh
curl -s https://helpdesk.example.com/api/v1/tickets/1 -H "Authorization: Bearer $TOKEN"
```

```json
{"id":1,"number":1,"subject":"Wireless mouse replacement request","details":"<p>My wireless mouse stopped working …</p>",
 "priority":"Low","status":"Open","client":"Sales & Marketing","assigned_to":"Priya Nair",
 "contact_name":"Ben Carter","contact_email":"ben.carter@summitridge.example","billable":false,
 "created_at":"2026-10-26 20:27:46","attachments":[],"attachments_count":0,"replies":[{"id":396,"type":"Client", …}]}
```

Note that `id` (the database id) and `number` (the ticket number people see) can differ: use `id` in paths. Departments are called **clients** in paths and field names; that is deliberate.

Search across tickets, departments and assets with `GET /search?q=printer`.

### See what a key can and cannot see

A key limited to one department only ever sees that department. The same call with a key limited to **Production**:

```sh
curl -s https://helpdesk.example.com/api/v1/clients -H "Authorization: Bearer $PRODUCTION_TOKEN"
```

```json
{"data":[{"id":20,"name":"Production","phone":"608-555-0140","city":"Sun Prairie","state":"WI","website":null}],"total":1}
```

while the all-departments key received all seven departments (`"total":7`). A ticket of another department, or one that does not exist, gets the **same** answer, so ids cannot be probed:

```json
{"error":"Access denied"}
```

### Sign in as a person (user session token)

This is what the mobile app does.

```sh
curl -s -X POST https://helpdesk.example.com/api/v1/auth \
  -H "Content-Type: application/json" \
  -d '{"username":"alex.morgan@summitridge.example","password":"…","device_name":"My script"}'
```

```json
{"token":"b0145adc867b…","user":{"id":9,"name":"Alex Morgan","email":"alex.morgan@summitridge.example","type":1}}
```

If the person uses two-step sign-in, the first call asks for a `totp_code`; a passkey is a challenge and response (`GET /auth`, then `POST /auth` with `passkey_response` and `challenge_token`). Use the token the same way (`Authorization: Bearer …`). `GET /me` then returns the person's profile and permission levels; `DELETE /auth` signs the token out (`{"ok":true}`). Treat a user token like a password. A person sees and removes their own tokens under **Account → Security → Mobile App Tokens**.

![The Mobile App Tokens card on the Account Security page](images/api/12-mobile-app-tokens.png)

*Figure 8 — **Account → Security → Mobile App Tokens**. (1) The count of active tokens. (2) The list of devices, created and last used, each with a remove button; the demo user has none.*

## Reference

### Rate limits

Each credential has its own allowance per minute, counted by the key (`int:`), the user token (`tok:`) or the person (`usr:`).

| Route | Limit |
|---|---|
| Most routes | **300 requests per minute** per credential by default. An administrator can change it on **Administration → Maintenance → Redis** (10 to 100,000 requests per minute, "per token"). |
| `/lms`, `/employees`, `/departments`, `/integrations` (training, directory and quality routes for keys) | **600 requests per minute** per key, fixed |
| `/auth` (sign-in) | 30 per minute per IP address; refuses when the counter cannot be read |
| Public `/branding`, `/openapi`, `/docs` | 60 per minute per IP address |
| Rejected tokens | 60 per minute per IP address, then `429` |

Over the limit the API answers **`429`** with a **`Retry-After`** header (seconds to wait). The live-update streams are exempt. The counters live in Redis: **if Redis is not running the limits are not enforced** and the API keeps serving, except sign-in. **UNVERIFIED LIVE:** the demo has no Redis, so a `429` could not be provoked; 700 requests in a minute were all answered.

### Errors

| Status | Body (real examples) | Meaning and what to do |
|---|---|---|
| `401` | `{"error":"Unauthorized"}` | No `Authorization` header, a bad or expired token. Get a new token. |
| `401` | `{"error":{"code":"invalid_client","message":"Client authentication failed.","correlation_id":"…"}}` | Wrong Client ID or secret at `/oauth/token`, a revoked key or secret, or an address outside the allowed IPs. The answer is the same for all of them. Repeated tries are throttled. |
| `401` | `{"error":"The X-Api-Key header is no longer accepted. Authenticate with an API key (Client ID + secret): POST /api/v1/oauth/token …"}` | You used the removed header. Switch to the token. |
| `403` | `{"error":"This integration client does not hold the scope api:tickets:write"}` | The key lacks the access this call needs. Edit the key. |
| `403` | `{"error":{"code":"insufficient_scope","message":"The access token does not carry the scope lms:read.","correlation_id":"…"}}` | The same, on the training, directory or quality routes. |
| `403` | `{"error":"No scope grants access to this route."}` | The route is unknown, or no scope covers it. |
| `403` | `{"error":"This endpoint is only available to a signed-in user (user API token), not to an integration client."}` | A person-only route such as `/me`. Machine keys can never use `/credentials`, `/me`, `/notifications`, `/approvals`, `/endpoint_devices`, `/service_catalog`, `/workflow_tasks`, `/hr_requests` or `/automation_rules`. |
| `403` | `{"error":"Access denied"}` | The record is outside the key's departments, or does not exist. |
| `404` | `{"error":"Task not found"}` | The task does not exist, or it is another person's personal to-do (administrators get the same answer). |
| `422` | `{"error":"…"}` | Validation failed; the message says which field. |
| `429` | `{"error":"Rate limit exceeded"}` and `Retry-After` | Too many requests. Wait. |

The training, directory and quality routes use the longer envelope `{"error":{"code","message","correlation_id"}}`; the correlation id is also sent back in an `X-Correlation-Id` header. Quote it when you ask for help. The older routes use `{"error":"message"}`. Successful creates return `{"id":n}` and other changes `{"ok":true}`.

### Other conventions

| Item | Value |
|---|---|
| Format | JSON over HTTPS; `Content-Type: application/json` on `POST` and `PUT` |
| Dates | `YYYY-MM-DD HH:MM:SS` as stored by RivetIT on the older routes; RFC 3339 (`2026-11-05T02:42:22.000Z`) on the training and directory routes |
| Paging, older routes | `page` and `limit` (default 20); lists are `{"data":[…],"total":n}` |
| Paging, training and directory | `limit` (default 50, maximum 200), `cursor` and `next_cursor`, `updated_since` |
| `Idempotency-Key` | Required on `POST` to the training routes (8 to 128 characters); the same key and body within 24 hours replays the first answer |
| Cross-origin calls | Allowed (`Access-Control-Allow-Origin: *`); tokens, not cookies, are the protection |

### Permissions

| Action | Needs |
|---|---|
| Create, edit, rotate, revoke and delete API keys | Administrator |
| See the interactive reference in Administration | Administrator |
| Download the specification (`/api/v1/openapi.yaml`) and view `/api/v1/docs` | Nobody: both are public and need no key |

### The version 2 stub

There is a `/api/v2` folder, but it is **not a product API**. It contains **one endpoint**, `GET /api/v2/workflow-runs`, a proof of pattern. It accepts only a person's session token (a key gets `401 Unauthorized`), is not in the specification, has no rate limit and no permission module of its own, and is not meant for new work. Use `/api/v1` for everything. For the curious: with a session token it returned a list such as `{"data":[{"run_id":5,"template_name":"Plant Floor Onboarding","type":"onboarding","status":"in_progress", …}]}`.

## Tips and good practice

- **Give each system its own key**, named after the system, with only the access and departments it needs. A key that can only read is much safer than one that can write.
- **Set an expiry and an IP list** for keys used from a fixed server.
- **Keep secrets out of scripts and tickets.** Use your secrets store. Never paste a secret or a token into a chat or screenshot; a leaked secret is revoked from the key's details and replaced with **Rotate secret**.
- **Reuse the token** for its ten minutes instead of asking for a new one on every call; the token endpoint is also rate limited.
- **Handle `429`** by waiting `Retry-After` seconds, and retry idempotently.
- **Note.** Billing, invoices, payments and expenses are not part of this edition, so the API has no endpoints for them. A few leftovers (`/tickets/{id}/charges`, `/reports/unbilled-tickets`) still exist in the specification and are hidden or return nothing; do not build on them.
- **Note.** A key of the old kind converted by the update shows **No secret yet** and cannot sign in until you press **Create secret**.

## Related guides

- [API Reference Guide](111-api-reference-guide.md)
- [Users, Roles and Department Logins](80-users-roles-and-department-logins.md)
- [Sign-in Security and Single Sign-on](81-sign-in-security-and-single-sign-on.md)
- [AI and Remote MCP](103-ai-and-remote-mcp.md)
