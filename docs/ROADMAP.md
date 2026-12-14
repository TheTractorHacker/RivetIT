# RivetIT + RivetMSP roadmap (DRAFT)

> Latest status: see **Status update, 2026-12-07** below the table.

Drafted 2026-10-04. **Draft status:** the port list (§2) comes from a directory diff of `agent/` and `api/v1/`
between the two trees. The competitor matrix (§3) comes from general product knowledge, not a fresh review of each
vendor, and the "have it?" column for RivetMSP is mostly inferred from file names. Treat every cell marked `?` as
needing a check before it becomes a ticket.

| | RivetIT | RivetMSP |
|---|---|---|
| Tree | `/var/www/mw-itflow.foleyit.com` (beta) | `/var/www/itflow.foleyit.com` (`Syncro-Beta` lineage) |
| Audience | One internal IT team, departments | MSPs billing real clients |
| DB version | 2.6.123 | 2.6.54 |
| `agent/` pages | 138 | 88 |
| Git lineage | Squashed import of upstream; no shared history | 7,000+ upstream commits |

Because there is no shared history, **every port is a patch, not a merge** (see `MSP_DESIGN_PORT_PLAN.md`). The
MSP is live and its cron sends client mail, so each port ships behind a settings toggle, default off.

---

## Status update, 2026-12-07

This section is newer than the rest of the document. The sections below were drafted 2026-10-04 and have not been fully
re-checked; where they disagree with this section, this section wins. Items marked **planned** have no code yet.

### Direction changes

1. **Native remote access (planned, assessment in progress).** Build a first-party remote desktop, terminal and file
   transfer inside the existing Go endpoint agent, signalled through RivetCore, so MeshCentral stops being a hard
   dependency. MeshCentral stays as a selectable provider (existing installs keep working, with a documented migration
   and rollback path). Nothing is production-ready until it passes lab tests on Windows, Linux and macOS; Windows
   secure-desktop, Wayland and macOS permission limits will be documented, not hidden. Phase 1 (architecture
   assessment, licence review, ADR, threat model) comes first and needs approval before any build.
2. **Mesh companion agent and edition "Connect" prompts are on hold** until the assessment decides whether native
   replaces them. The Rivet Console (Windows technician app) may be reused as the native viewer.
3. **Enterprise hardening of the credential vault and sign-in (planned).** Order of work:
   1. passkey-accepted vault step-up with a sliding re-check window;
   2. durable PHP session storage so staff are not signed out unexpectedly;
   3. finish the vault v3 migration and retire the legacy master key;
   4. external KMS wrapping of the vault data key (AWS KMS, Azure Key Vault or HashiCorp Vault);
   5. SSO gaps: group-to-role mapping, provisioning and deprovisioning, and how an SSO-only agent unlocks the vault.
   The vault stays in the main application; a separate credentials service is revisited only for multi-tenant hosting.
4. **Agent SSO exists.** OpenID Connect sign-in for staff is built (off by default, linked accounts only, administrators
   excluded, local two-factor still applies, vault stays locked after SSO). Tested against Authentik, Keycloak and Ory
   Hydra. Group mapping and automatic offboarding are not built.

### Recently done (details in CHANGELOG.md)

- RivetCore 1.0 release-candidate line through rc.81, including job-state hardening and an RMM job state table
  (`docs/rmm/JOB_STATES.md`) used as the authority for state transitions.
- Encrypted in-app backups, restore drill, and automatic UniFi and Google Workspace sync.
- RivetDocs integration removed (it was an optional add-on that was never completed).

### In review or prepared, not yet merged

- RivetCore Dec-6 red-team fixes (medium and high findings in the exec, agent and mesh areas): prepared on a branch,
  seven review rounds done, waiting on a release decision. Windows changes are unverified.
- Asset lifecycle and Trash work in both editions.
- Database index migration for the hottest tables (notifications, tickets); measured on a scratch database, not yet
  written as a migration.

### Known gaps carried forward

- The RivetIT Update App does not run Composer or Core migrations when the Core version changes.
- Several RMM wishlist items: patch compliance buckets, CVE view, bulk update deployment, per-endpoint tabs, RMM
  dashboard, storage tab (RivetCore #149).
- RivetMSP still pins an older RivetCore and lacks the patch UI.

---

## 1. Strategy

1. **Port what is edition-neutral** (ITSM, docs, platform plumbing). Skip what only makes sense for one internal
   company (LMS, org chart, department portal).
2. **Close competitor gaps in the MSP first**, since the MSP is where buyers compare you to Syncro, Halo and
   ConnectWise. RivetIT's competitors are ITSM tools and need a separate, shorter list.
3. **Gate by revenue risk.** Anything that touches invoicing or client email goes through a scratch-DB test
   before it reaches the MSP.
4. Migration numbers are per-tree. A ported feature gets a *new* MSP migration (2.6.55+), never RivetIT's number.

---

## 2. Port candidates: RivetIT to RivetMSP

Found in RivetIT `agent/`, absent from RivetMSP `agent/`.

### Port (high value for an MSP)

| Feature | RivetIT files | Why it matters to an MSP | Effort | Notes |
|---|---|---|---|---|
| Problem management | `problems`, `problem_details` | Link recurring tickets to one root cause; standard in Halo/ConnectWise | M | Needs ticket-link table; MSP tickets differ (billing fields) |
| Change management | `changes`, `change_details` | Approval trail for client changes, a selling point for managed contracts | M | Add client-facing approval via the portal |
| Service catalog | `service_catalog` | Maps to billable MSP service offerings and ticket templates | M | Connect to `products`/`services` so a catalog item can price. Done in the Internal IT tree (issue #30): categories, risk routing, parallel approvals, delegation and timeouts, catalog report |
| KB v2 | `kb_article_versions`, `kb_media`, `kb_embed`, `kb_progress`, attachments | Version history and review dates; client-visible articles | M | Mostly self-contained |
| Certificate and domain detail pages | `certificate_details`, `domain_details` | Expiry monitoring is core documentation (Hudu/IT Glue parity) | S | |
| Intune devices | `intune_devices` | Microsoft-shop MSPs; pairs with RMM | M | Per-client tenants, not one tenant: needs a new credential model. **Plan** (not built; issue #35): nullable `microsoft_integrations.client_id` (NULL = global), every reader takes an integration id (the Entra services already do), schedulers loop per row, created contacts/assets get that client instead of a department, one status row per client; see docs/ENTRA_INTUNE_SETUP.md |
| Workflow runs (lifecycle checklists) | `workflow_run`, workflow templates | Client onboarding/offboarding runbooks per client | M | Reframe "employee" as "client user" |
| Remote MCP + audit pipeline | `mcp_server/`, `src/Redis` | AI/agent access with audit and rate limits; differentiator | M | Off by default; read-only first |
| Redis cache, health endpoints, Cron Manager, Server status | `health/`, admin pages | Operability for a live multi-client box | S | `health/live.php` and `ready.php` are trivial wins |
| OpenID Connect portal SSO | `OPENID_CONNECT_PORTAL.md` | Client portal sign-in without passwords | M | MSP already has per-client portal logins; map to contacts |
| IT dashboard | `it_dashboard` | Needs a rework into an MSP ops dashboard (SLA, queue, utilization) | M | Check against MSP `dashboard` first. **Done in RivetIT for reporting (issue #34, 2026-11):** headline KPI row on the reports hub, SLA Breach and Aging, Ticket Backlog and Asset Lifecycle reports, universal filters, PDF export and PDF / quarterly / per-group schedules (`docs/REPORTING.md`); porting these to the MSP tree is still open |
| Design system (Tabler shell) | see `MSP_DESIGN_PORT_PLAN.md` | UI parity; MSP still on AdminLTE 4 | L | Already planned; blocked on clearing the 31 uncommitted MSP files |

### Port later or adapt heavily

| Feature | Reason to wait |
|---|---|
| Odoo integration and addon | Only if MSP customers use Odoo; QuickBooks/Xero is the more common MSP need |
| Mobile app features | Two Android repos already exist (`rivetmsp-android` is current). Ports follow the API, so API gaps come first |

### Do not port

| Feature | Reason |
|---|---|
| Training / LMS (`training_*`, about 35 pages) | **Decided: internal only.** No MSP billing tie-in |
| Org chart | Internal org structure; low MSP value |
| Department model, `department_sites` | RivetIT's rename of "client"; the MSP keeps clients |
| Module-only logins | Specific to RivetIT's portal model |

### Port in the other direction (MSP to RivetIT)

The MSP has `custom` (agent page and API) that RivetIT lacks, and a few API resources (`expenses.php`,
`invoices.php`, `quotes.php`, `products.php` flat files). Decide whether RivetIT wants them; billing is off by
default there, so probably not.

### API parity gap

RivetIT's `api/v1` has `contracts`, `metrics`, `metrics_ingest`, `milestones`, `projects`, `tasks`, `ticket_views`,
`outtakes` and more that the MSP's API lacks. Anything ported to the web UI that the Android app needs also needs
the endpoint (see memory note on Android API gaps).

---

## 3. Competitor feature matrix (verified 2026-10-04)

Researched from vendor pages for **Syncro**, **HaloPSA/HaloITSM** and **Hudu / IT Glue**. ConnectWise, Autotask,
NinjaOne and SuperOps were dropped by decision. **C** = confirmed on a vendor page, **U** = unverified (no page found,
or only a third-party summary). The agents read marketing pages through a summarizing fetch tool and mostly did not
open support docs, so detail-level cells are thin. Syncro's roadmap page mixes shipped and planned items; re-check
dates there. RivetMSP column: Y have, P partial, N missing, **?** not yet inspected in code.

### 3.1 PSA: RivetMSP vs Syncro and Halo

| Capability | RivetMSP | Syncro | Halo | Priority |
|---|---|---|---|---|
| Ticketing, kanban, live updates, recurring tickets | Y | C | C | n/a |
| Ticket automations (routing, escalation) | ? | C "real-time ticket automations" | C workflows, parallel approvals, execution order | **High** |
| Formal SLA objects, business-hours clocks | P | U (only "SLA enforcement" via automations) | U for clocks; C for OLA breach notifications | **High**, a gap for both competitors too, so a chance to lead |
| Recurring invoices, auto-charge saved card | Y/P (`client_autopay`) | C, linked to contracts so they pause on contract end | C recurring and usage-based billing | Med: link recurring invoices to contracts |
| Draft invoice review before publishing | ? | C | U | Med |
| QuickBooks Online sync | ? | C, **one-way** Syncro to QBO; payments optionally back | C named, depth U | **High** |
| Xero sync | ? | C, one-way; customers, inventory, invoices, payments, POs | C named, depth U | **High** (you chose both; QBO first) |
| Pax8 / license billing | P (M365 license counts and who holds which SKU are synced read-only, issue #35, mock-verified; no billing, no Pax8) | C Pax8; M365 license billing on Team plan | C Pax8 subscriptions, usage, daily sync | Med |
| Purchase orders, inventory | P | C POs and restocking | U | Med |
| Client portal, white-label | P | C; custom domain, SSO, chatbot listed on roadmap (U if shipped) | C branded portal, child tickets, log ticket from asset | **High** |
| Agent / portal SSO | ? | roadmap U | C Entra, SAML, Okta, ADFS | **High** |
| Dispatch: auto triage and tech matching | N | C but **beta** | C AI triage/routing | Med |
| Calendar, appointment booking widget | P | C | U | Med |
| Teams / Slack | ? | U | C both | Med |
| SMS | N | U | U | Low until verified |
| Mobile app | Y (Android) | C | C (limited; links out to web) | n/a |
| Technician utilization reports, Power BI | P (utilization report, filters, PDF and scheduled delivery done in #34; Power BI views exist; Power BI live connection unverified) | C | U | Med |
| Zapier / public API | Y API | C both | U | Low |

### 3.2 AI

| Capability | RivetMSP / RivetIT | Syncro | Halo |
|---|---|---|---|
| Natural-language ticket search | N | C, all plans | U |
| Sentiment analysis | N | C, Team plan | C |
| Triage, suggested replies | N | Guided resolution (Team) | C, included in base price |
| **MCP server** | Y (read-only, RivetIT, off by default) | C, **GA, creates/updates/escalates tickets**, in Claude Connector Directory | C: AI agents call MCP servers from workflows |
| Ticket summarization | N | U (roadmap) | U |

Both rivals have shipped AI. Syncro's MCP server is *write-capable*; RivetIT's is read-only. This is the
fastest-moving gap: port the MCP server and add write tools with approvals.

### 3.3 RMM-adjacent

RivetMSP integrates with external RMMs; neither Syncro's native RMM nor Halo's is the comparison. What Syncro
bundles that RivetMSP lacks: patch dashboard, M365 security baselines (Team), warranty tracking (Team), session
recording (Team). **Recommendation:** keep integrating, add patch/compliance and warranty *display* from the RMM,
do not build patching.

### 3.4 Documentation: RivetMSP vs Hudu and IT Glue

| Capability | RivetMSP | Hudu | IT Glue | Priority |
|---|---|---|---|---|
| Structured asset layouts | P (custom_fields is a stub) | C; builder rebuilt 2026-08-31 as drag-and-drop with live preview | C "flexible assets" | **High** |
| Relationships / linking | P | C linked relationships (assets, creds, KB, processes) | C; AI creates relationships | **High** |
| Password vault, audit, OTP | Y; reveal audit is RivetIT | C, personal vault, passkeys | C | Med: port reveal audit |
| Password auto-rotation | N | U | C (AD and M365) | Med |
| KB version history | P | C | C with rollback | **High**: port KB v2 |
| KB review/expiry dates | RivetIT Y | U | U | Low-risk differentiator: port it |
| Internal + external KB, client portal | P | C; portal users free | C MyGlue | **High** |
| Domain/SSL expiry | Y | C | C | n/a |
| Warranty tracking | ? | U | U | Low |
| IPAM, racks | P | C | U | Med |
| Network diagrams | ? | U | U | Low |
| Auto-documentation/integrations | P | C 60+ | C 60-80+ | Med |
| Browser extension | N | C | C | Low |
| AI | N | C assistant in base plan | C AI-generated SOPs | Med |
| Pricing | n/a | $27/user/mo annual, portal users free | not published | Context for positioning |

### 3.5 Pricing context (for positioning, re-check before citing)

- Syncro: Core $129, Team $179 per tech per month annual (a search summary said $139/$189, conflicting).
- Halo: per agent only, all modules; only a UK price (GBP 66 per agent per month) was confirmed. USD sources conflict.
- Hudu: $27 per user per month annual; unlimited portal users.
- IT Glue: quote only.
- RivetMSP is self-hosted, so the pitch is ownership and no per-seat fee, not feature-for-feature parity.

### 3.6 RivetIT vs ITSM tools (Freshservice and Jira Service Management verified 2026-10-05)

Freshservice and Jira Service Management claims below come from the vendors' own product pages (listed at the end of
this section); anything not on those pages is not claimed. HaloITSM items are from the 2026-10-04 pass: parallel
approval steps, Risk Score routing, OLA breach alerts, service catalogue with recent/trending, AI agents with MCP
access. CAB, change calendar and release management are U even at Halo.

| Capability | Freshservice | Jira Service Management | RivetIT now |
|---|---|---|---|
| Searchable service catalog and self-service portal | Yes; catalog also reachable from Slack or Teams | Yes: Help Center, configurable portals, request types | Yes. Recent/trending and per-item request forms and approvals added in 26.10 (migration 2.6.133); **category tiles on the agent and portal pages (DB 2.6.211, issue #30)**. Catalog from Slack/Teams: the request entry point is a service method (`ServiceCatalogService::createRequest()`), the chat bridge is issue #36 |
| Request forms | Forms per catalog item | Dynamic forms with conditional show/hide, validation, tables | Per-item fields (text, textarea, select, checkbox, date, number, **repeating table**); **conditional show/hide with up to three conditions (all/any)**; validation on the server (issue #30, DB 2.6.211) |
| Approvals | Automated approvals; onboarding sends forms to managers | Approval workflows by change type, risk and CAB; group authority; auto-approve low-risk changes | Ordered steps (any/all), **parallel step groups**, **computed risk score (rules over the answers) with auto-approve threshold and risk-band routing to different chains**, manager approver, inbox, **out-of-office delegation, reminders, escalation to administrators and timeouts** (worker off by default; DB 2.6.211-2.6.212, issue #30). **No CAB or change calendar** |
| Onboarding and lifecycle | HR + IT onboarding: requests from the portal, forms to managers and employees, progress tracking, reminders, bulk onboarding | Via automation and request types (not verified in detail) | Dependencies, due dates, reminders, approval and action tasks, dry-run, hire/termination triggers (26.10, migration 2.6.134). Issue #31 (migrations 2.6.213 and 2.6.214) adds: role-change and department-transfer workflows with `employee.role_changed` / `employee.transferred` events, hire/leave events from the Microsoft and Google directory syncs, an onboarding form (variables) and conditional tasks (by department, title, type or answer), delayed tasks ("archive the account 30 days after the end date"), device assign/collect actions, bulk start (CSV, email list, People import), and built-in presets (notify manager, phone extension, building access). **No HR-initiated portal request yet; Slack/Teams approvals for workflow tasks are not built (needs the interactive-endpoint work of issue #36)**. Issue #33 (migrations 2.6.219-2.6.222) adds `employee.created` / `employee.disabled` / `employee.offboarded` events. |
| Employee portal home (announcements, help articles, device facts, notification feed, employee API) | Employee portal home | Help Center portal | **Done (issue #32, migrations 2.6.215-2.6.218, `docs/EMPLOYEE_PORTAL.md`)**; live check and mobile app screens remain (Android/iOS use the `/portal_*` endpoints) |
| Automation | Workflow Automator, Supervisor Rules, Orchestration Center (Okta, Azure AD, AWS, Slack) | Rules with out-of-the-box templates | Event rules + lifecycle actions: ticket, mail, notify, webhook, disable portal login, Entra (create / disable / groups / Microsoft 365 licences / mailbox automatic reply, verified against a Graph mock only), devices, Odoo create/archive (off by default, mock-verified only), and a connector interface for Active Directory, VPN, Okta and Google Workspace. **The four identity connectors are stubs that refuse safely: no live write code yet. Nothing here has been run against a real tenant or a live Odoo**. Issue #33 (migrations 2.6.219-2.6.222) adds rule actions Run Script, create Odoo user, notify chat and Entra disable / add-to-groups (Run Script and Odoo are off by default), employee/asset/certificate/credential/schedule triggers, a REST API for rules and runs, run-log retries with manual re-run, and legacy ticket-rule import; the chat, Run Script and Odoo actions are UNVERIFIED LIVE. **No Okta actions; ticket "schedule" rules stay a separate engine** |
| Chat | Virtual agent in Slack and Teams | Two-way sync of Slack/Teams conversations with tickets | Slack and Teams notifications with routing filters (2.6.135); Slack buttons (2.6.140); and, all OFF by default (DB 2.6.227-229, issue #36): Slack Events API two-way ticket threads, `/ticket` command, ticket modal and message shortcut, status / priority / reply and approve / deny actions, identity links, KB + catalog virtual agent, Slack manifest and Teams app package generators, and a Teams Bot Framework endpoint. **Proven against local mocks only; Teams bot and all Slack parts unverified live** (`docs/CHAT_LIVE_VERIFICATION.md`) |
| Assets and CMDB | CMDB and asset management | Assets (Premium/Enterprise): link assets and CIs to requests, incidents, problems, changes | Assets + Intune + typed entity links (depends_on, runs_on, supported_by) with impact traversal. **No discovery-based CMDB** |

Full 2026-11-01 comparison with sources and a prioritized list: `docs/COMPETITOR_RESEARCH_FRESHSERVICE_JSM.md`. Gaps worth scheduling, in order
of value: CAB and a change calendar; in-app AI (summary, reply, triage); HR-initiated onboarding request plus bulk upload; major incident flow;
OLA objects and on-call rota; two-way chat; change impact from entity links. RivetIT priorities remain the
Master Plan phases 5, 13, 14, 15.

Sources: [Freshservice service catalog](https://www.freshworks.com/freshservice/it-service-desk/it-service-catalog-management/),
[Freshservice employee onboarding](https://www.freshworks.com/freshservice/features/employee-onboarding/),
[Freshservice ITSM](https://www.freshworks.com/freshservice/it-service-management/),
[Jira Service Management ITSM features](https://www.atlassian.com/software/jira/service-management/features/itsm),
[Jira Service Management main features](https://support.atlassian.com/jira-service-management-cloud/docs/get-to-know-the-main-jira-service-management-features/),
[Jira Service Management chat](https://support.atlassian.com/jira-service-management-cloud/docs/receive-and-manage-requests-in-chat/).

---

## 4. Proposed phases

Sequenced so each phase is shippable alone. Effort: S under 1 week, M 1-3 weeks, L over 3 weeks, solo developer.

### Phase 0: Preconditions (both trees)
- Clear the 31 uncommitted MSP files and take a DB dump plus git tag (per `MSP_DESIGN_PORT_PLAN.md` §2).
- Run the pending MSP migration (code declares 2.6.54; confirm live DB matches).
- **Decided: shared core library.** Extract edition-neutral code (Audit, Redis, MCP pipeline, ITSM services, Knowledge) into a shared PSR-4 package both trees consume. Edition-specific UI and billing stay in each tree. First step: inventory `src/` for code with no MSP/internal assumptions and agree how both trees load it (Composer path repo vs vendored copy).

### Phase 1: Quick MSP wins (S-M)
- `health/` endpoints, Cron Manager, Server status.
- Certificate and domain detail pages.
- Audit service + credential reveal audit.
- Redis cache/lock layer (off by default).

### Phase 2: ITSM core into MSP (M each)
- Problem management, then change management, then service catalog.
- KB v2 (versions, review dates, media).
- Each behind a `config_module_enable_*` toggle.

### Phase 3: Competitive must-haves (M-L)
1. SLA engine (clocks, business hours, breach notifications).
2. Automation rules engine (shared with RivetIT Phase 15).
3. Accounting sync, **QuickBooks Online first, then Xero**. Competitors sync one-way (app to accounting, payments optionally back), so that is an acceptable v1.
4. Client portal refresh + OIDC SSO.
5. Structured documentation layouts (Hudu/IT Glue parity).

### Phase 4: UI parity (L)
- Tabler shell and design system into MSP (existing plan).

### Phase 5: AI and integrations (M-L)
(AI moved up in urgency: Syncro ships a write-capable MCP server and Halo ships AI triage in the base price.)
- In-app ticket summarize/reply/triage using the Claude API.
- Remote MCP port with the read-only tool set; write tools later, with approvals.
- [x] Teams/Slack notifications; two-way chat, commands, actions and virtual agent built behind switches (issue #36, unverified live); [ ] SMS.
- M365 license sync: **done in code 2026-11-01** (issue #35: license SKUs, consumed/purchased, per-user assignments, `entra_licenses`; read-only, UNVERIFIED LIVE). Pax8 sync and license billing are still open.

### Phase 6: RivetIT-specific roadmap (continues in parallel)
- RMM module in RivetCore: the built-in endpoint agent's server side runs on `rivet/rivet-core` 1.0.0-rc.5 since DB 2.6.150 (module switch, thin REST bridges, adapters in `src/Core/Adapter/Endpoint/`); the asset page RMM panel and the Agent Fleet page (rivet-core `docs/rmm/ASSET_PAGE_REDESIGN.md`, task T10a, Phase 0 scope) are built on it; next are T10b (the same panel in RivetMSP, after its adoption of the module) and the Phase 1 follow-ups the redesign needs data for (live polling document, check state history, software inventory, per-device thresholds, Activity tab). See `docs/ENDPOINT_AGENT.md` section 7.
- Master Plan phases 5, 13, 14, 15 (portal, lifecycle, reporting, automation).
- Live Entra/Intune and Odoo sync once credentials exist. **Entra/Intune: code complete 2026-11-01 (issue #35), awaiting the live verification checklist in `docs/ENTRA_INTUNE_SETUP.md`**: scheduled directory sync (opt-in), delta (incremental) sync with full fallback, previews (dry run), Entra groups, license SKUs, Intune compliance policy states and detected apps, client-secret expiry alerts, stalled-sync watch, health lines on Update/Server checks, sync status page. Tested only against `tests/mock/graph_mock.php`. Per-client tenants for the MSP edition remain open (plan in the Intune devices row above). Odoo is separate.

---

## 5. Decisions and open questions

Decided 2026-10-04: shared core library; benchmark Syncro, Halo, Hudu/IT Glue; QuickBooks Online and Xero (QBO first); LMS stays internal.

Still open:
1. Confirm the RivetMSP target is `/var/www/itflow.foleyit.com` (live) and that `itflow_msp` / `itflow-msp` are stale copies.
2. Inspect the `?` cells in §3 against the RivetMSP code (automation rules, accounting sync, SSO).
3. Where does the shared core live (Composer path repo, separate git repo, or vendored)?
4. ~~Research Freshservice and JSM~~ Done 2026-11-01: `docs/COMPETITOR_RESEARCH_FRESHSERVICE_JSM.md`. Decide whether to schedule its gap list.
