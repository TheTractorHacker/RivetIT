# Integrations, automation, webhooks, AI, MCP and chat: settings reference (part 1)

This chapter lists every setting on the pages that connect RivetIT to other systems or let it act by itself. Part 1 (this page) covers **Automation**, **Test rule**, **AI**, **Chat** (Slack and Teams), **Webhooks**, **Remote MCP** and **Reporting / Power BI**. [Part 2](09-integrations-automation-ai-b.md) covers the **Integrations** page (RMM, backups, firewalls, UniFi, Microsoft 365 / Entra, Google Workspace, Odoo, Device Sync).

**How to read this chapter.** Each page has a table with one row per setting: the label as it appears on screen, the real default (taken from the code, not from the form), and a one-line meaning. Settings that touch security, mail, money, sign-in or an external system also have a detailed block below the table, linked from the row with **Details**. The task-based guides are [Automation and event rules](../100-automation-and-event-rules.md), [Webhooks, chat and notifications](../101-webhooks-chat-and-notifications.md), [Directory, Entra, Intune and Odoo](../102-directory-entra-intune-and-odoo.md), [AI and Remote MCP](../103-ai-and-remote-mcp.md) and [Power BI and reporting views](../63-power-bi-and-reporting-views.md).

> **Not verified live.** Slack, Microsoft Teams, Entra, Google, Odoo, Comet, Sophos, UniFi and Power BI cannot run in the documentation sandbox. Their rows describe what the code does. The pages themselves were opened in the demo and nothing was saved. Every host, key and secret shown in examples is made-up example data.

**Permission for every page here:** the Administrator role. These pages are under `/admin/`, and anyone who is not an administrator sees "You don't have access to this page". The role editor's module levels (Read, Modify, Full) do not apply, with one exception noted on the Entra rows in part 2.

## Automation

**Where:** Administration → Settings → Automation (tile in *Access & communication*). **Permission:** Administrator. **Turn on:** the first switch on the page, **Enable automation rules**.

![The Automation page: the on/off switch and the Action switches card](../images/reference/integrations/01-automation-switches.png)

*Figure 1: Automation. (1) On/off switch, (2) RMM script switch, (3) Odoo user switch, (4) certificate warning days.*

The page has two small forms and four tabs (Event rules, Ticket rules, Lifecycle workflows, Run log). Rules themselves are built in [Event rules](../100-automation-and-event-rules.md). In the RivetMSP edition the main switch is part of the RivetMSP Core settings and is read-only here.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Enable automation rules** <!--f:automation.php#automation_enabled--> | On | Master switch for event rules. Off: no event rule runs, but events still reach webhooks, and ticket rules and lifecycle workflows are not affected. [Details](#enable-automation-rules) |
| **Allow rules to run RMM scripts** <!--f:automation.php#automation_run_script_enabled--> | Off | A rule's "Run an RMM script" action does nothing until this is on. Turn on only if you accept rules starting scripts on devices. [Details](#allow-rules-to-run-rmm-scripts) |
| **Allow rules to create Odoo users** <!--f:automation.php#automation_odoo_user_enabled--> | Off | Gate for the "Create an Odoo user" action. No Odoo write connection ships with this version, so even when on, the action stops with a message. Leave off. |
| **Certificate warning (days)** <!--f:automation.php#automation_cert_days--> | 30 | How many days before a certificate expires the first `certificate.expiring` event is raised; it is raised again at 7, 1 and 0 days. Range 1 to 365 (values outside are clamped). [Details](#certificate-warning-days) |
| **Import checkbox next to each ticket rule** <!--f:automation.php#legacy_ids[]--> | Unticked | On the Ticket rules tab: tick the older ticket rules you want copied as event rules, then press **Import selected as event rules (switched off)**. Copies are created off; the old rule keeps running. |
| **Any result** (Run log filter) <!--f:automation.php#status--> | Any result | Run log filter by result: ok, failed, throttled, loop_blocked and others. Shows the newest 200 runs only. |

#### Enable automation rules
- **What it affects:** every event rule. It is read by the event bus on each event.
- **Default:** On (database column default 1).
- **Example:** you are editing a rule that sends email and want to be sure nothing fires: switch off, edit, test with **Test rule**, switch on.
- **If set badly:** left off by mistake, rules show "no runs" and nobody is notified; the warning banner on the page and on Event rules says rules are off. Webhooks keep working, which can hide the problem.
- **See also:** [Event rules](../100-automation-and-event-rules.md).

#### Allow rules to run RMM scripts
- **What it affects:** the rule action "Run an RMM script". Jobs run as the technician the rule names and follow the RMM approval rules.
- **Default:** Off. This is a safety switch.
- **Example:** a rule on a disk-space alert runs a cleanup script. It stays inert until you tick this box and save.
- **If set badly:** On, a badly written rule can start a script on many devices at once. Off, the action reports that it did nothing.
- **See also:** [RMM policies and scripts](../52-rmm-policies-scripts-schedules-and-checks.md).

#### Certificate warning (days)
- **What it affects:** the lead time of the `certificate.expiring` event that rules and webhooks can use.
- **Default:** 30 days, then 7, 1 and 0.
- **Example:** 45 gives you six weeks to renew certificates that need paperwork.
- **If set badly:** too small leaves no time to renew; a very large value raises the event for many certificates at once.
- **See also:** [Certificates](../33-locations-vendors-licenses-domains-certificates.md).

## Test rule

**Where:** Administration → Settings → Automation → Event rules tab → the flask icon on a rule (or `automation_test.php?rule_id=`). **Permission:** Administrator.

![The Test rule page with the sample event choice and the event data box](../images/reference/integrations/02-test-rule.png)

*Figure 2: Test rule. (1) Sample event, (2) event data.*

A dry run: the rule's conditions are checked against a sample event and each action reports what it would do. Nothing is written, queued or sent.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Sample event** <!--f:automation_test.php#source--> | A recent ticket if the event has a ticket and one exists, else a recent audit event, else synthetic | Where the test data comes from: a recent ticket, a recent matching event from the audit log, or a made-up JSON event. |
| **Ticket** <!--f:automation_test.php#sample_ticket--> | Newest ticket | Which of the 25 newest open tickets to use. Event-specific extras such as SLA clock values come from the built-in sample. |
| **Audit event** <!--f:automation_test.php#sample_audit--> | Newest | Which of the 25 newest audit events of this rule's event type to replay. |
| **Event data (JSON)** <!--f:automation_test.php#synthetic_json--> | Sample for the event | Edit the JSON to try a case that has not happened yet. Must be a JSON object under 20,000 characters. |

## AI

**Where:** Administration → Settings → AI (tile in *Connections & data*), also reached from Tags & Categories → AI settings. **Permission:** Administrator. **Turn on:** **AI Features** on this page.

![The AI page with the company switch, limits and the provider list](../images/integrations/40-ai-settings.png)

*Figure 3: AI settings (from the AI guide). Example data.*

RivetIT talks to any provider that offers an OpenAI-compatible `chat/completions` endpoint. You add a provider (address and key), then models, and assign each model a use case. See [AI and Remote MCP](../103-ai-and-remote-mcp.md).

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **AI Features** <!--f:settings_ai.php#config_ai_enable--> | Enabled | Company-wide switch for summaries, reply drafts, reword and template drafting. A client can also opt out on its own record. [Details](#ai-features) |
| **Max Input Characters** <!--f:settings_ai.php#config_ai_max_input_chars--> | 12000 | Each message sent to the provider is cut to this many characters. Range 1000 to 100000. [Details](#max-input-characters) |
| **Request Timeout (seconds)** <!--f:settings_ai.php#config_ai_timeout_seconds--> | 25 | How long RivetIT waits for the provider before giving up. Range 5 to 300. Raise for slow local models. |
| **Provider** (Add or Edit Provider) <!--f:modals/ai/ai_provider_add.php#provider--> <!--f:modals/ai/ai_provider_edit.php#provider--> | none | A display name such as "Local LLM Gateway". Required. |
| **URL** <!--f:modals/ai/ai_provider_add.php#url--> <!--f:modals/ai/ai_provider_edit.php#url--> | none | The provider's base API address, for example `https://api.example.test/v1`. RivetIT adds `/chat/completions` itself. Required. [Details](#provider-url-and-api-key) |
| **API Key** <!--f:modals/ai/ai_provider_add.php#api_key--> <!--f:modals/ai/ai_provider_edit.php#api_key--> | empty | Sent as a Bearer token. Stored encrypted and never shown again; on Edit, leave blank to keep the stored key. |
| **Provider \*** (Add or Edit Model) <!--f:modals/ai/ai_model_add.php#provider--> <!--f:modals/ai/ai_model_edit.php#provider--> | none | Which provider serves this model. Required. |
| **Model Name** <!--f:modals/ai/ai_model_add.php#model--> <!--f:modals/ai/ai_model_edit.php#model--> | none | The model's id as the provider names it, for example `gpt-4o-mini`. Required. |
| **Use Case** <!--f:modals/ai/ai_model_add.php#use_case--> <!--f:modals/ai/ai_model_edit.php#use_case--> | General | One of General, Tickets, Documentation, Reply Draft. Each use case can have only one model. [Details](#use-case) |
| **Enter a model prompt** <!--f:modals/ai/ai_model_add.php#prompt--> <!--f:modals/ai/ai_model_edit.php#prompt--> | empty | The system prompt for the model. In the code only the General model's prompt is read, by the Reword feature. |

#### AI features
- **What it affects:** every AI button. When off, calls return "AI is disabled" and the buttons are hidden.
- **Default:** Enabled for new installs (column default 1). It does nothing until a provider and a General model exist.
- **If set badly:** Enabled with a provider you do not trust sends ticket text to an outside company. Turn it off, or set the client opt-out, for sensitive departments.
- **See also:** [AI and Remote MCP](../103-ai-and-remote-mcp.md).

#### Max Input Characters
- **What it affects:** the size of each message sent to the provider and therefore cost and what the model can see.
- **Default:** 12000; saved values are clamped to 1000 to 100000.
- **Example:** a ticket with a 40,000 character thread is cut at 12,000, so a summary may miss the end of the thread.
- **If set badly:** too low gives summaries of half a ticket; too high can exceed the model's own limit and fail.

#### Provider URL and API key
- **What it affects:** where ticket text is sent and with which credential.
- **Default:** empty. Use an address you trust; the key is encrypted at rest.
- **Example (made up):** `https://llm.example.test/v1` with a key `sk-example`.
- **If set badly:** a wrong URL gives "AI provider/model not fully configured" or a timeout. Deleting a provider does not delete its models, so a model can be left pointing at nothing.

#### Use Case
- **What it affects:** which model answers which feature. Features that call the General use case are Summarize, Reword and template drafting; Reply Draft is used by "Draft with AI" and falls back to General when it has no model of its own.
- **Default:** General.
- **Note:** Tickets and Documentation can be saved but no feature in this release calls them (not verified beyond the code: `includes/ai_functions.php` and `agent/ajax.php`). Create a General model first.
- **If set badly:** adding a second model for a use case is refused with "each use case can only have one model".

## Chat (Slack and Microsoft Teams)

**Where:** Administration → Settings → Chat (tile in *Connections & data*). **Permission:** Administrator. **Turn on:** every switch here is off until you turn it on. **Status:** not yet verified against a real Slack workspace or Teams tenant (the page says so).

![The top of the Chat page with the addresses to give Slack and Azure](../images/integrations/12-chat-top-and-slack.png)

*Figure 4: Chat (from the webhooks and chat guide).*

The page shows four addresses (interactivity, event subscriptions, slash command, Teams bot) built from the base URL in Settings → General. If that is empty, the page tells you to set it first. Messages into a channel without two-way features are set up under [Webhooks](#webhooks). Details: [Webhooks, chat and notifications](../101-webhooks-chat-and-notifications.md).

### Slack app

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Signing secret** <!--f:settings_chat.php#config_slack_signing_secret--> | empty | From Slack: Basic Information > App Credentials. Lets RivetIT check that requests really come from Slack. 16 to 64 letters and digits. Stored encrypted; blank keeps it. [Details](#signing-secret-and-bot-token) |
| **Remove the stored secret** <!--f:settings_chat.php#slack_signing_secret_clear--> | Unticked | Tick and save to delete the stored signing secret. Shown only when one is stored. |
| **Bot token** <!--f:settings_chat.php#config_slack_bot_token--> | empty | The Bot User OAuth Token (starts `xoxb-`). Used to post and read in Slack. Stored encrypted; blank keeps it. |
| **Remove the stored token** <!--f:settings_chat.php#slack_bot_token_clear--> | Unticked | Tick and save to delete the stored bot token. |
| **Workspace (team) ID** <!--f:settings_chat.php#config_slack_team_id--> | empty | Starts with T. Recommended: requests from other workspaces are then refused. Letters and digits only, up to 32. |
| **Channel for ticket threads** <!--f:settings_chat.php#config_chat_slack_channel_id--> | empty | Channel ID (starts with C or G) where new tickets are posted as threads. A value that does not look like an ID is dropped with a warning. |
| **Also match Slack users with no explicit link by their confirmed Slack email** <!--f:settings_chat.php#config_slack_link_by_email--> | Off | Lets people act without an identity link if Slack says their email is confirmed. [Details](#match-chat-users-by-email) |

### What chat may do

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Two-way ticket threads** <!--f:settings_chat.php#config_chat_two_way_enabled--> | Off | New tickets are posted into the channel as a thread, replies follow both ways, and a linked agent's thread reply becomes a ticket reply. Needs the Events API address. |
| **Also post internal notes into the thread** <!--f:settings_chat.php#config_chat_mirror_internal--> | Off | Off: only public and customer replies appear in Slack. Turn on only if everyone in the channel may read internal notes. [Details](#also-post-internal-notes-into-the-thread) |
| **A reply typed in the thread becomes** <!--f:settings_chat.php#config_chat_thread_reply_type--> | An internal note | Choose internal note (safe) or public reply. A public reply is shown to the customer in the portal; no email is sent from chat. [Details](#a-reply-typed-in-the-thread-becomes) |
| **Slash command, ticket form and shortcuts** <!--f:settings_chat.php#config_chat_commands_enabled--> | Off | Enables `/ticket new`, `/ticket status`, the New ticket form and Create ticket from message. Each person acts with their own rights. |
| **Actions from chat** <!--f:settings_chat.php#config_chat_actions_enabled--> | Off | Status, priority and Reply buttons on ticket messages, and Approve / Deny for approvers who linked their chat account. Closing a ticket is never offered. [Details](#actions-from-chat) |
| **Virtual agent** <!--f:settings_chat.php#config_chat_virtual_agent_enabled--> | Off | Direct messages and mentions are answered from the knowledge base and service catalog and can open a ticket or catalog request. Portal contacts only see client-visible articles. |
| **Client for tickets an agent creates from chat without naming one** <!--f:settings_chat.php#config_chat_default_client_id--> | None | The department used when `/ticket new` has no `client=<id>` and the form is not used. None means the agent must name one. The setting is labelled "department" elsewhere in the product. |

### Microsoft Teams bot

Needs an Azure Bot registration (single tenant) whose messaging endpoint is the Teams address on the page. Incoming requests are accepted only with a valid Bot Framework token for the App ID. The Teams bot uses the same switches above for what it may do.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Teams bot enabled** <!--f:settings_chat.php#config_teams_bot_enabled--> | Off | Master switch for the Teams bot. |
| **Microsoft App ID** <!--f:settings_chat.php#config_teams_app_id--> | empty | The bot's application ID. Must be a GUID, otherwise it is dropped with a warning. Needed to build the Teams app package. |
| **Directory (tenant) ID** <!--f:settings_chat.php#config_teams_tenant_id--> | empty | Recommended: messages from other tenants are ignored. Must be a GUID. [Details](#match-chat-users-by-email) |
| **Client secret value** <!--f:settings_chat.php#config_teams_app_secret--> | empty | Used only to send replies. 8 to 200 printable characters; stored encrypted, blank keeps it. |
| **Remove the stored secret** <!--f:settings_chat.php#teams_app_secret_clear--> | Unticked | Tick and save to delete the Teams client secret. |
| **Also match Teams users with no explicit link by their directory email** <!--f:settings_chat.php#config_teams_link_by_email--> | Off | Like the Slack option; works only when a tenant ID is set. |

### Identity links

A link ties a Slack member ID or a Teams user (Microsoft Entra object ID) to an agent or a portal contact. A link always wins over the email match, and a link to a disabled agent means that person can do nothing in chat.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Platform** <!--f:settings_chat.php#identity_platform--> | Slack | Slack or Teams. |
| **Member ID / Entra object ID** <!--f:settings_chat.php#identity_external_id--> | empty | Slack member ID such as `U01ABCDE23` (example) or the Entra object ID. Required, up to 128 characters. |
| **Workspace / tenant (optional)** <!--f:settings_chat.php#identity_team_id--> | empty (shown as "any") | Restrict the link to one workspace or tenant. |
| **Agent** <!--f:settings_chat.php#identity_user_id--> | (none, use a contact) | The active agent this person is. |
| **or contact email** <!--f:settings_chat.php#identity_contact_email--> | empty | Used when no agent is chosen: links to the one active contact with that email. Refused if there is none or more than one. |

### App files

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Include the /ticket command and shortcuts** <!--f:settings_chat.php#manifest_commands--> | Ticked | Adds the command and shortcuts to the downloaded Slack app manifest. |
| **Include event subscriptions (two-way, virtual agent)** <!--f:settings_chat.php#manifest_events--> | Ticked | Adds event subscriptions to the manifest. Needed for two-way threads and the virtual agent. |

The manifest needs the public https base URL; the Teams package needs the App ID saved first.

#### Signing secret and bot token
- **What it affects:** whether Slack can talk to RivetIT at all, and whether RivetIT can post. The signing secret authenticates every Slack request (5 minute window, single use).
- **Default:** empty. Both are stored encrypted and never shown again.
- **Example (made up):** secret `0123456789abcdef0123456789abcdef`, token `xoxb-example-token-0000`.
- **If set badly:** a mistyped secret makes every button and command fail with a signature error; values that do not match the expected pattern are refused with "Nothing was changed for it".
- **See also:** [Webhooks, chat and notifications](../101-webhooks-chat-and-notifications.md).

#### Match chat users by email
- **What it affects:** who may act in chat without an explicit identity link. RivetIT asks Slack (or the directory) for the person's email and acts only if it is confirmed and belongs to exactly one active agent.
- **Default:** Off.
- **If set badly:** in a workspace where people can change their own email without confirmation, someone could take an agent's address and act as that agent. Turn on only for a workspace you control; on Teams, set the tenant ID too.

#### Also post internal notes into the thread
- **What it affects:** privacy of internal notes.
- **Default:** Off.
- **If set badly:** On, anyone in the channel, including guests, can read notes meant for staff only.

#### A reply typed in the thread becomes
- **What it affects:** whether thread replies are visible to the customer.
- **Default:** An internal note.
- **If set badly:** Public reply makes a casual remark in Slack visible to the customer in the portal.

#### Actions from chat
- **What it affects:** changes to tickets and approvals from a chat button.
- **Default:** Off.
- **If set badly:** On, an approver can approve a request from a phone with one tap, so make sure only the right people have linked accounts.

## Webhooks

**Where:** Administration → Settings → Webhooks (tile in *Connections & data*). **Permission:** Administrator. **Turn on:** a webhook sends only when its own **On** switch is on.

![The webhooks list with delivery counts and the On switch](../images/integrations/01-webhooks-list.png)

*Figure 5: Webhooks list (from the webhooks and chat guide).*

The list shows each webhook, its last delivery and seven-day counts; the **On** switch saves at once. The four-step Add webhook wizard and the Edit page hold the destination, address, signing secret, events and routing; they are explained in [Webhooks, chat and notifications](../101-webhooks-chat-and-notifications.md). This section lists the fields that exist as plain form settings.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Enabled: start sending as soon as it is created** (Add webhook, last step) <!--f:webhook_new.php#webhook_enabled--> | On | Create the webhook already active. Untick to build it first and switch it on later. |
| **Enabled** (Edit webhook header, and the On switch in the list) <!--f:webhook_edit.php#webhook_enabled--> | As saved | Turns sending on or off without losing the settings. Off webhooks send nothing and show greyed in the list. |
| **Match Slack users to agents by their confirmed Slack email address** <!--f:settings_webhooks.php#config_slack_link_by_email--> | Off | Same switch as the one on the Chat page: lets a Slack button click act as the agent whose email matches. [Details](#match-chat-users-by-email) |
| **Slack bot token** (needs users:read and users:read.email) <!--f:settings_webhooks.php#config_slack_bot_token--> | empty | Used to look up the clicker's email. Stored encrypted; blank keeps it. Same stored value as on Chat. |
| **Remove the stored token** <!--f:settings_webhooks.php#config_slack_bot_token_clear--> | Unticked | Tick and save to delete it. |
| **Slack workspace (team) ID** <!--f:settings_webhooks.php#config_slack_team_id--> | empty | Starts with T; recommended so other workspaces are refused. Same stored value as on Chat. |
| **Allowed internal networks (one per line, CIDR)** <!--f:settings_webhooks.php#webhook_allowed_networks--> | Empty list | Private networks webhooks may call. Public addresses are always allowed. [Details](#allowed-internal-networks) |

**Note.** The Slack bot token, team ID and email-match switch appear on two pages (Webhooks and Chat) and are one stored setting each. Saving either page changes both.

#### Allowed internal networks
- **What it affects:** where a webhook may send. By default webhooks can reach public addresses only.
- **Default:** empty. Loopback (127.0.0.0/8), link-local (169.254.0.0/16) and cloud-metadata addresses are never allowed. Only private ranges (10/8, 172.16/12, 192.168/16, 100.64/10, fc00::/7) can be listed. At most 500 characters in total.
- **Example:** to deliver to an n8n server at `192.168.50.20`, add `192.168.50.0/24`, or press **Use this server's network** and then **Add** next to the detected range.
- **If set badly:** too wide a range lets a webhook (and anyone who can create one) call internal devices; too narrow gives deliveries that fail with a blocked-address error. The change is written to the audit trail.
- **See also:** [Webhooks, chat and notifications](../101-webhooks-chat-and-notifications.md).

## Remote MCP

**Where:** Administration → Settings → Remote MCP (tile in *Access & communication*). **Permission:** Administrator. **Turn on:** **Turn on Remote MCP**. The page is marked **Experimental**; the server can also force it off with the environment setting `RIVETIT_MCP_ENABLED=0`.

![The top of the Remote MCP page](../images/integrations/46-mcp-top.png)

*Figure 6: Remote MCP (from the AI and MCP guide).*

Remote MCP lets an AI tool such as Claude read RivetIT as one agent, read-only, with that agent's own permissions. Sign-in is either RivetIT's **built-in sign-in** or your own identity provider (issuer and audience). See [AI and Remote MCP](../103-ai-and-remote-mcp.md).

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Turn on Remote MCP** <!--f:settings_mcp.php#mcp_enabled--> | Off | Starts answering at `https://<your host>/mcp`. Without built-in sign-in you must also give an issuer and audience. [Details](#turn-on-remote-mcp) |
| **Issuer URL** <!--f:settings_mcp.php#mcp_issuer--> | empty | Only for your own identity provider: the https issuer, copied exactly (including any trailing slash). Read-only when set by the server environment. Not used with built-in sign-in. |
| **Audience** <!--f:settings_mcp.php#mcp_audience--> | empty | Only for your own identity provider: the value tokens must be issued for (Authentik: the provider's Client ID). No spaces, up to 255 characters. |
| **Use built-in sign-in** <!--f:settings_mcp.php#mcp_oauth_builtin--> | Off | RivetIT acts as its own OAuth 2.1 server; people sign in as usual (password, 2FA) and approve a read-only connection. Also needs Turn on Remote MCP. [Details](#use-built-in-sign-in) |
| **Let MCP apps register themselves** <!--f:settings_mcp.php#mcp_oauth_registration--> | On once built-in is on (code default), recommended Off | Off stops new self-registrations; apps already registered keep working. Add apps by hand or trust Claude's metadata document instead. [Details](#let-mcp-apps-register-themselves) |
| **Off (default): applications must register themselves or be added by you** (Client ID Metadata Documents) <!--f:settings_mcp.php#cimd_mode--> | Off | Radio with three choices: Off, Only the hosts listed, Any https website. [Details](#client-id-metadata-documents) |
| **Host to trust** <!--f:settings_mcp.php#cimd_host--> | empty (the **Trust Claude (claude.ai)** button adds `claude.ai`) | A host name such as `example.com`, with an optional port. No `https://` and no path. Up to about 250 characters for the whole list. |
| **End active connection(s) confirmation** (checkbox when deleting an app) <!--f:settings_mcp.php#confirm_active_connections--> | Unticked | Required to delete an app that still has active connections; deleting ends all of them at once. |
| **Name** (Add an app yourself) <!--f:settings_mcp.php#client_name--> | empty | Display name people see on the approval screen, up to 100 characters. |
| **Return addresses (one per line)** <!--f:settings_mcp.php#redirect_uris--> | empty | 1 to 5 addresses; https, or http on localhost, 127.0.0.1 or [::1]; no fragment. Must match exactly what the app sends. |
| **Agent to link** (People who tried to connect, own identity provider only) <!--f:settings_mcp.php#user_id--> | Nothing preselected | Pick the agent a verified sign-in belongs to, then press Link. Check it is the right person: the email shown is only a hint. |

#### Turn on Remote MCP
- **What it affects:** whether the `/mcp` address answers at all, and so whether AI tools can read RivetIT data.
- **Default:** Off.
- **If set badly:** On with a wrongly configured provider gives "Needs setup" or failing health checks; with built-in sign-in on but a web server without the metadata route, a red banner says Claude cannot connect and shows the command to fix the web server.
- **See also:** [AI and Remote MCP](../103-ai-and-remote-mcp.md).

#### Use built-in sign-in
- **What it affects:** how people prove who they are to an AI tool connecting to RivetIT. Access tokens last 15 minutes, refresh tokens up to 30 days, and each approval ends after 180 days.
- **Default:** Off.
- **Example:** with this on, a person adds `https://rivetit.example.test/mcp` as a connector in Claude, signs in, approves, and appears under **Active connections** where you can **Revoke** them.
- **If set badly:** Off while people use it cuts them off at once. The access is read-only, but it covers everything that agent may read.

#### Let MCP apps register themselves
- **What it affects:** whether unknown apps can create an entry for themselves (limited to 10 per address per hour).
- **Default:** the code treats it as On once built-in sign-in is used; the page recommends Off.
- **If set badly:** On lets any app on the internet create an entry that looks like a real app name on the approval screen. People still must sign in and approve.

#### Client ID Metadata Documents
- **What it affects:** how apps such as Claude identify themselves, by the address of a document they publish.
- **Default:** Off. **Trust Claude (claude.ai)** sets "Only the hosts listed" and adds claude.ai.
- **If set badly:** **Any https website** lets anyone create an application entry by pointing a sign-in link at a page they control, with a name they choose (the approval screen shows an "unverified application" notice for unlisted hosts). Turning it off or removing a host takes effect at once: those apps' connections stop on the next request.

## Reporting / Power BI

**Where:** no tile on the Settings hub. Administration → Settings, press Ctrl+K and type "power bi" (or open `/admin/reporting.php`). **Permission:** Administrator only, because the views hold every department's data. **Turn on:** nothing to switch; the views come from the database update and you create the account here.

![The create or rotate account form with call-outs](../images/reports/62-create-account.png)

*Figure 7: Create or rotate the reporting account (from the Power BI guide).*

The page creates a database account that can run SELECT on the `rpt_` views only. It is explained step by step in [Power BI and reporting views](../63-power-bi-and-reporting-views.md); nothing was created in the demo.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Account name** (create) <!--f:reporting.php#account_user--> | `rivet_reporting` | Letters, digits and underscore, start with a letter, up to 32 characters. The same name is used in the Test, PostgreSQL and Drop forms. Running Create again for the same name rotates the password. |
| **Host part (who may connect)** <!--f:reporting.php#account_host--> | empty (required) | The address of the Power BI gateway or computer, for example `10.0.5.20` (example). `%` allows any address and is flagged as a warning. [Details](#host-part-who-may-connect) |
| **Host name Power BI will use** <!--f:reporting.php#public_host--> | empty | Public name of the database server, printed with the one-time password. The app's own host is often not reachable from Power BI. |
| **Require TLS (recommended)** <!--f:reporting.php#require_tls--> | Ticked | The account can only connect over TLS. The database server must have TLS set up or the account cannot connect. |
| **Also grant rpt_audit_events** <!--f:reporting.php#include_audit--> | Unticked | Adds the audit trail view, which is not limited to any department. [Details](#also-grant-rpt_audit_events) |
| **Database server** <!--f:reporting.php#db_host--> | The app's own database host | Where the account is created (and, in the Drop form, dropped). |
| **Port** <!--f:reporting.php#db_port--> | 3306 | Database port, 1 to 65535. |
| **Administrator login** <!--f:reporting.php#admin_user--> | empty (required) | A database login that may create users and grant rights. Used once, never stored, logged or shown. |
| **Administrator password** <!--f:reporting.php#admin_pass--> | empty | Password for that login. Same handling. [Details](#administrator-login-and-password) |
| **Type the role name to drop it** (PostgreSQL role) <!--f:reporting.php#confirm_name--> | empty | Must equal the role name exactly. Only appears when the RMM data store is PostgreSQL (beta). The MariaDB Drop form has its own confirmation box. |
| **Server** (Test the connection) <!--f:reporting.php#test_host--> | The app's own database host | Where to test from this server. |
| **Port** (Test the connection) <!--f:reporting.php#test_port--> | 3306 | Test port. |
| **Account password (not stored)** <!--f:reporting.php#test_pass--> | empty (required) | The reporting account's password, used for one test and forgotten. Passwords are removed from result messages. |
| **Connect with TLS** <!--f:reporting.php#test_tls--> | Ticked | Test over TLS. Untick only if you did not require TLS. |
| **View** (Power Query) <!--f:reporting.php#pq--> | rpt_devices | Which view to print a sample Power Query for. |
| **Server Power BI connects to (host:port)** <!--f:reporting.php#pq_server--> | empty | The server name Power BI will use, for example `db.example.com:3306` (example). Press Show. The text is structure-checked but not verified in Power BI Desktop. |

#### Host part (who may connect)
- **What it affects:** which machines the database will accept the reporting login from.
- **Default:** none; required.
- **Example:** `10.0.5.20` for one gateway; `10.0.5.%` for a small range.
- **If set badly:** `%` lets any address try the password. The page warns about it; use it only on a private network with TLS required.
- **See also:** [Power BI and reporting views](../63-power-bi-and-reporting-views.md).

#### Also grant rpt_audit_events
- **What it affects:** whether the report account can read the audit trail summary.
- **Default:** off in the code; leave it off unless a report needs it.
- **If set badly:** On exposes every user's actions across all departments to anyone with the Power BI file or password.
- **Note:** the page also states that row-level security in Power BI is not a tenant boundary: anyone who can open the dataset settings can read every department's rows.

#### Administrator login and password
- **What it affects:** the one-time creation or drop of the account.
- **Default:** empty. Neither value is stored, logged or put in the audit row; the generated reporting password is shown once, with caching turned off.
- **If set badly:** a login without CREATE USER rights fails with a database error and nothing is created.
