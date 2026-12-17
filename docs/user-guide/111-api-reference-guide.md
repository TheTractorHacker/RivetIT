# API Reference Guide

This page is the map of the RivetIT API: where to read the full reference (a built-in viewer and a downloadable OpenAPI file), what the endpoint families are, which key access each one needs, and notes on the parts used by the mobile app, the employee portal, the training platform and a quality system. To get a key and make a first call, start with [API Getting Started](110-api-getting-started.md).

| | |
|---|---|
| **Where to find it** | Click your name at the top right → **Administration** → **API Docs** (inside RivetIT), or open `https://<your host>/api/v1/docs` (public, no sign-in). The specification file is at `https://<your host>/api/v1/openapi`. |
| **Who can use it** | **API Docs** in Administration: administrators. The public viewer and the OpenAPI file need no sign-in. Calling the API needs a credential (see the getting-started page). |
| **Turn it on** | Nothing to switch on. |

**New in 26.10.** The viewer is now **Scalar** (earlier versions used Redoc), a key's access is a grid of scopes, and the old `X-Api-Key` header is gone. The reference is version 1 of the API (`/api/v1`): there is **no usable version 2**; see [The version 2 stub](110-api-getting-started.md#the-version-2-stub).

## What it's for

- Find the right endpoint and see its parameters, an example request in your language and an example answer.
- Download the specification and generate a client library or import it into Postman or a similar tool.
- Check which key access a call needs before you create or edit a key.

## A quick tour

### API Docs in Administration

![The API Documentation page with the OpenAPI spec and Open full reference buttons and the reference in a frame](images/api/08-api-docs-admin.png)

*Figure 1 — Administration → API Docs. (1) **OpenAPI spec** downloads the specification. (2) **Open full reference** opens the same viewer full-size in a new tab. (3) The viewer, in a frame. A link takes you to **API Keys** to manage credentials.*

### The viewer

![The public Scalar viewer: contents on the left, introduction in the middle, server and client libraries on the right](images/api/09-scalar-public.png)

*Figure 2 — The reference at `/api/v1/docs`. The left column lists every group of endpoints; the middle is the text; the right shows the server address and the language picker.*

The introduction explains the two kinds of credential and the response conventions. Click a group (for example **Tickets**) to expand it, then an endpoint.

![An endpoint page: List tickets with its query parameters, a Python example and an example response](images/api/10-scalar-endpoint.png)

*Figure 3 — An endpoint (**List tickets (paged, filterable)**). The middle column describes the query parameters; the right column has a ready-to-run request (choose **Shell**, **Python**, **PHP**, **C** / libcurl or another client from the picker) and an example answer, **200** and **401**.*

Scalar's examples use `YOUR_SECRET_TOKEN` as a placeholder: replace it with an access token from `/oauth/token`.

![The viewer's search box open with the word tickets typed](images/api/11-scalar-search.png)

*Figure 4 — Search. Press **Ctrl+K** inside the reference (or click the **Search** box at the top of the left column) and type: endpoints, models and tags are listed. This search belongs to the viewer; RivetIT's own **Search everywhere** box, which also opens with Ctrl+K elsewhere in the app, is separate.*

## Common tasks

### Find an endpoint and try it from the command line

1. Open **API Docs** and search for what you want ("tickets", "assets").
2. Open the endpoint, read its parameters and note the scope it needs (shown on the endpoint and in the table below).
3. Make sure your key has that access (**API Keys → Edit**).
4. Get a token and call it, as shown on [API Getting Started](110-api-getting-started.md).

### Download the specification

Press **OpenAPI spec**, or fetch `https://<your host>/api/v1/openapi` (the address the button and the viewer use). It is OpenAPI 3.0.3, describes about 137 paths and 177 operations, and its server is the relative address `/api/v1`. It is public and rate limited (60 requests a minute per address; with Redis off a local counter takes over). `/api/v1/openapi.yaml` is the same file served directly by the web server, with no application rate limit. Import it into your tool of choice to generate a client.

### Find out what a key can reach

Open **API Keys**, expand the key and read the **Access** marks (**R**, **W**, **D**). Each mark is a scope named `api:<area>:<read|write|delete>`; the table below shows which areas cover which routes.

## Reference

### Key access by area

An integration key can only call routes that one of its scopes covers. The method decides the action: `GET` and `HEAD` need **read**; `POST`, `PUT` and `PATCH` need **write**; `DELETE` needs **delete**. Write does not include read.

| Area (as shown on API Keys) | Scope prefix | Main routes |
|---|---|---|
| Tickets (and statuses) | `api:tickets:` | `/tickets`, `/tickets/{id}`, `/tickets/{id}/reply`, `/time`, `/status`, `/attachments`, `/chat`; `/statuses` |
| Ticket attachments | `api:ticket_attachments:` | `/ticket_attachments?ticket_id=` and downloads |
| Ticket categories | `api:ticket_categories:` | `/ticket-categories` |
| Saved ticket views | `api:ticket_views:` | `/ticket-views` |
| Worksheets and charges | `api:worksheets:` | `/worksheets`, `/worksheets/{id}`, `/worksheet-templates` |
| Outtakes | `api:outtakes:` | `/outtakes`, `/outtakes/{id}` |
| Departments / clients (and their tabs) | `api:clients:` | `/clients`, `/clients/{id}` and its `/tickets`, `/assets`, `/locations`, `/contracts`, `/files`, `/allowance` (`/clients/{id}/credentials` is for people only; a key gets `403`) |
| Contacts | `api:contacts:` | `/contacts` |
| Assets | `api:assets:` | `/assets`, `/assets/{id}`, `/assets/types` |
| Relationships | `api:relationships:` | `/relationships` |
| Knowledge base | `api:kb:` | `/kb/categories`, `/kb/articles`, `/kb/articles/{id}` |
| Projects, Milestones, Tasks | `api:projects:`, `api:milestones:`, `api:tasks:` | `/projects`, `/milestones`, `/tasks` and a task's checklist, subtasks, comments and attachments |
| Contracts | `api:contracts:` | `/contracts` |
| Appointments | `api:appointments:` | `/appointments` |
| Alerts (RMM and backup) | `api:alerts:` | `/alerts` (list; **POST** acknowledges or resolves) |
| Dashboard summary | `api:dashboard:` | `/dashboard` |
| Reports | `api:reports:` | `/reports/time`, `/tickets`, `/tickets-by-client`, `/time-by-tech`, `/tech-performance`, `/service-desk`, `/csat`, `/rmm-health`, `/expiring` and others |
| Search | `api:search:` | `/search?q=` |
| Training | `lms:read`, `lms:assign`, `lms:completions:read`, `lms:evidence:read` | `/lms/...` |
| Directory | `directory:read` | `/employees`, `/departments` |
| Quality events | `quality:events` | `/integrations/qms/events` |
| Single sign-on | capability `sso` | Not an API scope; marks an OpenID Connect sign-in client |

Routes for **people**, never available to a key, whatever it holds: `/credentials`, `/me`, `/notifications`, `/approvals`, `/endpoint_devices`, `/service_catalog`, `/workflow_tasks`, `/hr_requests` and `/automation_rules`. An unknown route answers `403 No scope grants access to this route.`

**Task statuses and personal to-dos.** `PATCH /tasks/{id}` accepts a `status` of `To Do`, `In Progress`, `Blocked` or `Done` for a project task. A personal to-do (a private task on someone's My to-do list) uses `Back Burner` in place of `Blocked`, and `Blocked` is refused for it. `Back Burner` is refused for a project task. A status outside the lanes of that task answers `400` with `status must be one of:` followed by that task's lanes. A personal to-do belongs to its owner alone: every other caller, administrators included, gets `404 Task not found` on it and on its checklist, subtasks, comments and attachments, as if it did not exist. (Not verified against the running demo; taken from the application code.)

### Real examples from the demo

A few more calls and their real answers (shortened with `…`).

```sh
curl -s https://helpdesk.example.com/api/v1/dashboard -H "Authorization: Bearer $TOKEN"
```

```json
{"my_open":7,"all_open":62,"unread":11,"overdue":4,"due_today":0,"onsite_open":3,"queue":[{"id":25, … }]}
```

```sh
curl -s "https://helpdesk.example.com/api/v1/search?q=printer" -H "Authorization: Bearer $TOKEN"
```

```json
{"tickets":[{"id":21,"number":21,"subject":"Label printer prints blank labels","status":"Open","client":"Production","priority":"Medium"}, …]}
```

`GET /statuses` returns a plain list rather than `{"data":…}`: `[{"id":1,"name":"New","color":"#dc3545"},{"id":2,"name":"Open", …}]`. Lookups return bare lists; paged lists return `{"data":[…],"total":n}`.

Calls that **write** (not run against the demo; taken from the maintainers' reference):

```sh
curl -s -X POST https://helpdesk.example.com/api/v1/tickets \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"subject":"New laptop setup for onboarding","details":"New hire starts Monday.","client_id":7,"priority":"medium","category_id":3}'
# -> {"id":891,"number":1043}

curl -s -X POST https://helpdesk.example.com/api/v1/tickets/891/reply \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"reply":"Imaged and ready.","type":"reply","time_worked":"00:45:00"}'
```

`type` is `reply` (visible to the department), `note` (internal) or `client` (as if from the portal). To attach files at creation send `multipart/form-data` with the same fields; an `attachments` list appears in the answer only when files were uploaded.

### Training, directory and quality routes (for keys)

These are meant for another system such as a quality system and use their own scopes, the error envelope and a limit of 600 requests per minute per client, shared across these routes. The `limit` / `cursor` paging applies to the list routes only. A key's department limit applies to the training and directory routes (records outside it answer `404` or are absent from lists); it does not apply to `POST /integrations/qms/events`. While the Training module is off, the `/lms/` routes answer `503 module_disabled`.

| Method and path | Scope | Notes |
|---|---|---|
| `GET /lms/courses`, `/lms/courses/{id}` | `lms:read` | Published, non-archived courses (latest published revision). |
| `GET /lms/assignments`, `/lms/assignments/{id}` | `lms:read` | Filter by `employee`, `course`, `status`, `external_system`, `external_ref`, `updated_since`. |
| `POST /lms/assignments` | `lms:assign` | Body (JSON, at most 64 KB): `employee` (an object with `odoo_employee_id` and/or `rivetit_id`; other keys give `422`), `course_id` (the id from `GET /lms/courses`), `due_on` (required, YYYY-MM-DD, today or later), optional `source`, and `external_system` + `external_ref` sent together or not at all. Needs `Content-Type: application/json` and an `Idempotency-Key` of 8 to 128 characters (letters, digits or `. _ : ~ = -`); the same key with a different body gives `422`, and a request still running gives `409`. `201` for a new assignment, `200` when an open one (or the same external reference) already existed. |
| `GET /lms/completions`, `/lms/completions/{id}` | `lms:completions:read` | Completions are never deleted; `status` is `completed`, `voided` or `superseded`. |
| `GET /lms/completions/{id}/evidence` | `lms:evidence:read` | The certificate or evidence file (PDF, JPEG or PNG). |
| `GET /employees`, `/employees/{id}` | `directory:read` | Includes people who have left (`"active":false`). |
| `GET /departments`, `/departments/{id}` | `directory:read` | Includes archived departments with `"active":false`. |
| `POST /integrations/qms/events` | `quality:events` | A signed event: header `X-Rivet-Signature-V2: t=<unix>,v1=<hex hmac>`, at most 64 KiB. Works only while the Quality module and **Accept events from the QMS** are on (otherwise `503 module_disabled`). |

Real answers from the demo (a key with `directory:read` and `lms:read`):

```json
{"data":[{"id":"1","odoo_employee_id":"300","name":"Helen Brandt","work_email":"helen.brandt@summitridge.example",
  "job_title":"Chief Executive Officer","department_id":"16","odoo_department_id":"10","manager_id":null,
  "employment_status":"active","active":true,"updated_at":"2026-11-05T02:42:22.000Z"}, …],"next_cursor":"eyJhZnRlciI6Mn0"}
```

`GET /lms/courses` returned objects such as `{"id":"c0t7sf9wm92y","kind":"training","code":"SEC-101","title":"Cybersecurity Awareness","status":"published","revision":2,"validity_months":12,"category":"IT", …}`. Pass `next_cursor` back as `cursor` to read the next page. A token without the needed scope is refused:

```json
{"error":{"code":"insufficient_scope","message":"The access token does not carry the scope lms:assign.","correlation_id":"f6aa9822d3c860ddd877a223"}}
```

The training, directory and quality routes need an access token from a key; a person's session token gets `401`. The setup of the quality system's side is in [Quality Module and SSO Provider](83-quality-module-and-sso-provider.md).

### Routes for people and the mobile app (session token)

The mobile app signs in as a person (`POST /auth`) and uses person-bound routes. A machine key can never call them.

| Group | Main routes | Notes |
|---|---|---|
| Sign-in and profile | `POST/GET/DELETE /auth`, `GET /branding` (public), `GET/PUT /me` | `/me` also registers a push (FCM) token or a biometric key. |
| Notifications | `GET /notifications`, `POST /notifications/{id}/read`, `POST /notifications/read-all`, `GET /notifications/stream` | The stream is Server-Sent Events. |
| Approvals | `GET/POST /approvals` | Catalog and workflow approvals the person may decide now. |
| Service catalog | `GET/POST /service_catalog` | Items with their question forms; `POST` raises the request. |
| Workflow tasks | `GET/POST /workflow_tasks` | Complete or skip an onboarding or offboarding task. |
| HR requests | `GET/POST /hr_requests` | `?status=pending|approved|rejected|cancelled`. |
| Ticket attachments | `GET/POST /ticket_attachments` | List, download or upload. |
| Credentials | `GET /credentials`, `/credentials/{id}` | A person only; the detail also needs a biometric step-up. |
| Event rules | `/automation_rules` | Administrators only. |

Their rules: the person's own permissions and department limits apply on every call; module-only logins (training or knowledge base only) can use only `/me`, `/notifications` and their own modules; a person who lacks the module or department access gets `403` (`Insufficient permissions` or `Access denied`), a missing record gets `404`, and bad input gets `400` on most routes (`422` on a few newer ones such as workflow tasks and HR requests). Real answers from the demo with an administrator's session token:

```json
{"items":[{"id":15,"type":"offboarding","status":"pending","department":"Sales & Marketing","requested_by":"Nina Rossi","subject":"Zoe Hartman","effective_date":"2026-11-24", …}]}
```

(from `GET /hr_requests?status=pending`), and the approvals inbox returned `{"items":[{"kind":"catalog_request","id":7,"title":"Order a laptop or workstation","step":"Step 2","risk_score":35, …}]}`.

`GET /automation_rules?limit=1` (the same rules as **Administration → Event rules**) returned `{"rules":[{"rule_id":40,"name":"Laptop assigned to Finance: tell the team","trigger_event":"asset.assigned","conditions":{"mode":"all","conditions":[{"field":"asset_type","op":"eq","value":"Laptop"}, …]},"action_type":"notify_user","is_enabled":true, …}]}`. See [Automation and Event Rules](100-automation-and-event-rules.md). Its secret values are never returned.

### The employee portal on mobile

Employees have their own sign-in for the mobile view of the portal: `POST /portal_auth` with the portal login returns a token that works only on the portal routes, and staff tokens do not work there. All answers are limited to the person's own contact and department, and all are read-only except marking the feed read.

| Route | What it returns |
|---|---|
| `POST/DELETE /portal_auth` | Sign in or out; five failed attempts with the same typed login (or from the same address for that login) are refused with `429` for about 5 minutes; a wider account-level and address-level throttle also applies. |
| `GET /portal_home` | Announcements, open requests, devices, approvals waiting, the checklist, popular and recent help articles, the unread count. |
| `GET /portal_devices`, `/portal_devices/{id}` | My devices (system, warranty, last seen). Another person's device is `404`. |
| `GET /portal_checklist` | My onboarding or offboarding checklist (null when none). |
| `GET /portal_announcements` | Published announcements. |
| `GET/POST /portal_notifications` | My feed; `POST {"action":"mark_read"}`. |

**UNVERIFIED LIVE:** covered by the maintainers' tests on a scratch install, not exercised against the demo here. See [Employee Portal for Employees](70-employee-portal-for-employees.md).

### Routes you will see but should not use

The specification also lists routes with their own credentials, for software the product ships. They are not general API and are not meant to be written by hand. Each of them is answered before the normal API key check, because its credential is not an API key. The sections below say what each family is, how it signs in and what limits apply.

### Mobile app, panel and device routes in one minute

The mobile app, the employee portal view, the RivetPanel client and the agent build host each use their own kind of credential, and none of those credentials works on the general API. A person's session token cannot enrol a device, a device token cannot read tickets as a person, and an API key cannot sign in as a person. Every one of these routes has its own rate limit, so a stolen or guessed credential cannot be tried without limit. Crash reports from the mobile app are accepted even without a sign-in, with strict size and count limits.

### Mobile app and panel API: details

| Family | Credential | Limits (from the code) |
|---|---|---|
| `POST /auth` (staff sign-in for the app) | Password, plus a second factor when the account needs one | 30 sign-in requests per minute per address (an IPv6 address counts by its /64 block). Sign-out is not counted. A `429` carries `Retry-After`. |
| `POST /portal_auth` (employee sign-in) | Portal login (local password only; single sign-on accounts cannot use it) | 30 per minute per address. This limit refuses sign-in while Redis is off or down, so the throttle cannot be lifted by switching Redis off. |
| Employee routes (`portal_home`, `portal_devices`, `portal_checklist`, `portal_announcements`, `portal_notifications`) | Employee token | 120 requests per minute per token. A token is stored only as a hash, and `DELETE /portal_auth` removes it. |
| `GET /me` | Staff session token | Answers with `id`, `name`, `email`, `type`, `color`, `avatar`, `modules`, `is_admin`, `limited` and `permissions` (a number 0 to 3 per module: 0 none, 1 view, 2 edit, 3 full; administrators get 3 everywhere). The app uses it to hide screens the person cannot open. An API key gets `403`. |
| `PUT /me` | Staff session token | With `fcm_token` it stores the push token for that session. With `device_public_key_pem` it registers the phone's biometric key; this needs the current password in the body (and the one-time code or a recovery code when the account uses a second factor), because a stolen token alone must not be able to enrol its own key. A wrong password gives `401`, and every attempt is written to the audit trail. |
| `POST /crash-reports` | None needed (a valid token is only used to name the caller) | See below. |
| `panel_enroll`, `panel_me`, `panel_categories`, `panel_tickets`, `panel_ticket_chat` (RivetPanel) | A device token that starts with `rvpd_`, obtained from `panel_enroll` with an enrollment token in the body | `panel_enroll` answers `201` with `device_id`, `device_token`, `client`, `contact`, `can_create_tickets`, `limits` and `server_time`. Errors have the shape `{"error":"...","code":"...","server_time":"..."}`. The panel handler sets its own body size and rate limits. |
| `build_host/{poll|status|upload|complete}` | A build host token of the form `rbh_<16 hex>_<48 hex>`, created under agent updates | POST only (`405` otherwise). 600 requests per minute per address, 300 per minute per build host, and 20 failed sign-ins per minute per address before refusal. A wrong or revoked token gives `401 invalid_token`. A file chunk is at most 1 MiB, and a request body at most 1,500,000 bytes. `503` means the feature is not set up. |

Notes on the crash report route (`POST /crash-reports`):

- It needs a `stack_trace` (`400` without one). Only the first 64 KB of the body is read and the stack trace is cut to 4 KB.
- Without a sign-in, an address (counted by /64 block) may send 20 reports per 5 minutes and 100 per day, and all anonymous callers together 200 per 10 minutes and 2000 per day. A signed-in caller has a separate budget of 30 per 5 minutes and is never refused by the install-wide ceiling. A refusal is `429` with `Retry-After`.
- A repeat of the same crash is answered `201` with `{"logged":true}` but is not stored again.
- Reports are stored in the application log under the category `mobile_crash`, readable on the application log page in Administration. A person whose token is blocked for a missing second factor can still send crash reports and use the public CSAT route.

These limits are fixed in the code and have no setting. The general API limit (300 requests a minute per token by default) is a separate setting described in [API Getting Started](110-api-getting-started.md). Not verified: the full RivetPanel wire protocol (it is shipped with the panel library, which is not part of this checkout), and the roughly 14 MiB panel body ceiling that a code comment mentions.

### The device metrics endpoints are not available

The code contains a device-metrics push route (`POST /api/v1/metrics-ingest`, with a token enrollment step) and a read route (`/api/v1/metrics/...`). Neither is connected to the API front door in this release, so a request to either is answered like any unknown route. The push route also needs a token table that the shipped schema does not create. The maintainers decided to leave it unreleased until the built-in endpoint agent defines how it reports metrics. Device metric charts on an asset page are drawn by the application itself, not through the API. Do not build integrations on these paths.

- **Rivet Console** (`/api/v1/endpoint_console/redeem` and `/events`): public routes answered before sign-in, like the agent routes; the body is a credential.
- **Endpoint agent** (`agent_enroll`, `agent_checkin`, `agent_jobs`, `agent_changes`, `agent_logs`, `agent_transfer`, `agent_software`, `agent_installer`, `agent_update`, `agent_linux_file`): a per-device token issued when a device enrolls. See [Administration: Endpoint Agent](56-administration-endpoint-agent.md).
- **Build host**: the agent installer builder. See [Setting up an agent build host](operators/11-agent-build-host.md).
- **CSAT** (`GET /csat`, a public aggregate for a website badge, cached 5 minutes): unauthenticated by design, 60 requests per 5 minutes per address.

Anything about billing, invoices, payments or expenses is not part of this edition.

## Tips and good practice

- **Treat the OpenAPI file as the contract.** The maintainers run a check that every router route appears in the specification, but it does not compare individual fields. Treat the specification as the best map and confirm a field with a real call.
- **A search needs at least 2 characters** in `q` (`400` otherwise).
- **Use `limit` and the filters** rather than downloading everything: a ticket list defaults to 20 per page and is capped at 50.
- **Keep keys narrow**: read-only access for reports, write only where a script must change data.

## Related guides

- [API Getting Started](110-api-getting-started.md)
- [AI and Remote MCP](103-ai-and-remote-mcp.md)
- [Automation and Event Rules](100-automation-and-event-rules.md)
- [Quality Module and SSO Provider](83-quality-module-and-sso-provider.md)
- [Employee Portal for Employees](70-employee-portal-for-employees.md)
