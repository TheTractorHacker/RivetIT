# Webhooks, Chat and Notifications

A **webhook** sends a message to another system's web address when something happens in RivetIT. This page covers the **Webhooks** page (24 ready-made platforms, a four-step Add wizard, signed requests, delivery history and replay), the **Chat** page (Slack and Microsoft Teams: notifications, two-way ticket threads, buttons, the `/ticket` command and a virtual agent) and the in-app notifications that event rules can send.

| | |
|---|---|
| **Where to find it** | Click your name at the top right → **Administration** → **Settings**, then the **Webhooks** tile or the **Chat** tile. A **Notification webhooks** button on the Chat page jumps back to Webhooks. |
| **Who can use it** | Administrators only. |
| **Turn it on** | Webhooks work as soon as you add one. Everything on the **Chat** page is **off by default** and each part has its own switch. |

> **Example data, not a live connection.** The screenshots use made-up addresses ending in `.example` and example chat IDs. The chat features were tested against local mock servers only and are marked **UNVERIFIED LIVE** until you have worked through the maintainers' checklist (`docs/CHAT_LIVE_VERIFICATION.md`).

**New in 26.10.** Adding a webhook is a four-step wizard with 24 platforms, the Edit page has tabs and a **Deliveries** history with **Replay**, requests are signed with a timestamp (`X-Rivet-Signature-V2`), webhooks to your own network need an **allowed internal network**, and Slack and Teams have their own **Chat** page.

## What it's for

- Post new and escalated tickets into a team channel (Slack, Microsoft Teams, Discord, Mattermost, Rocket.Chat, Matrix, Telegram).
- Start a workflow in an automation tool (n8n, Node-RED, Zapier, Make, Pipedream and others) when a person is hired or an asset goes offline.
- Send a push message to a phone (ntfy, Gotify, Apprise) or switch on a light (Home Assistant).
- Let technicians act on a ticket from Slack or Teams, and let employees ask the virtual agent a question in chat.

## A quick tour

### The Webhooks page

![The Webhooks list with five webhooks and their delivery results](images/integrations/01-webhooks-list.png)

*Figure 1 — Administration → Settings → Webhooks. (1) **Add Webhook**. (2) **Guides**. (3) Search by name, platform or host. (4) The events a webhook listens for. (5) Delivery counts for the last seven days (green delivered, red failed). (6) The on/off switch. Example data.*

Each row shows the name, the platform badge and any minimum priority, the address (partly hidden), the events, the last delivery ("OK 200, 21 hours ago" or "No response") and the delivery counts of the last seven days. The three-dot menu has **Send test**, **Edit**, **Deliveries**, **Duplicate** and **Delete**. Under the list, the page has three more sections: **Slack interactive actions**, **Internal network access** and **Deliveries** (the last 100 attempts, with a "Last 24 hours" health line that names the most common failure).

![The Deliveries log at the bottom of the Webhooks page: one row per attempt with the HTTP code, duration and response](images/integrations/04-deliveries-log.png)

*Figure 2 — **Deliveries**: one row per attempt (including retries and tests) with the webhook, event, attempt number, HTTP code, duration and the start of the response. (1) The log, newest first.*

## Common tasks

### Add a webhook

Click **Add Webhook**. Nothing is saved until the last step.

![Step 1 of the wizard: search and choose a platform from groups such as Automation platforms and Team chat](images/integrations/05-wizard-platform.png)

*Figure 3 — Step 1, **Platform**. (1) The four steps. (2) Search the platforms. (3) Filter by kind. (4) The popular platforms (n8n, Slack, Discord, Microsoft Teams, ntfy, Home Assistant, Generic JSON).*

**Step 1, Platform.** The 24 platforms are grouped as Automation platforms (n8n, Node-RED, Activepieces, Windmill, Huginn, Zapier Catch Hook, Make, Pipedream, IFTTT Webhooks), Home automation (Home Assistant), Push and notification services (Apprise API, ntfy, Gotify), Team chat (Discord, Mattermost, Rocket.Chat, Slack, Microsoft Teams, Matrix hookshot, Matrix client API, Telegram) and Generic (**Generic JSON**, **Generic form-encoded**, **Custom template**). Choosing one sets the message format for you.

![Step 2: the Name, address and the open Advanced options with the signing secret](images/integrations/06-wizard-connect.png)

*Figure 4 — Step 2, **Connect** (n8n shown). (1) **Name**, only for you. (2) The address. (3) The signing secret in **Advanced options**. (4) **Need help?** opens that platform's setup guide beside the form.*

**Step 2, Connect.** Enter a **Name** and the address the other system gave you. The form checks the address as you leave the field: it must be a public address, or an address inside an [allowed internal network](#let-a-webhook-reach-your-own-network). Plain `http://` is only accepted after you tick **Allow plain http:// for this destination**, because the event data and signature then travel unencrypted. **Advanced options** holds the method, authentication the receiver expects, a **Signing secret** (RivetIT generates one for you; copy it into the receiver now, because it is stored encrypted and not shown again), the payload format, a minimum ticket priority and a list of departments (none ticked means all).

![Step 3: quick picks such as Recommended and Tickets, and the event groups](images/integrations/07-wizard-events.png)

*Figure 5 — Step 3, **Events**. (1) **Quick picks**: a recommended set for the platform, All events, Tickets, Critical only, SLA problems, Security & sign-in, Approvals, Workflows & lifecycle, Backups & system.*

**Step 3, Events.** Nothing is chosen by default. Pick a quick selection and fine-tune it, search for an event, or tick a whole group (`ticket.*`). **All events** also covers events added in later versions. The event groups are the same ones the event rules use (see [Automation and Event Rules](100-automation-and-event-rules.md)).

![Step 4: summary, payload preview with signed headers, and the Send test button](images/integrations/08-wizard-review.png)

*Figure 6 — Step 4, **Review & test**. (1) What will be created. (2) A sample event for the preview. (3) **Send test**. (4) **Create webhook**.*

**Step 4, Review & test.** The summary lists what will be created. **Payload preview** shows the exact request RivetIT will send for a sample event, with the headers (secrets masked). **Send test** sends one clearly labelled test event through the real delivery path without saving anything; **Create and send test** saves and tests in one go. Keep **Enabled** on to start sending at once.

### Check what was delivered, and replay

Open the three-dot menu → **Deliveries**, or the **Deliveries** tab of the Edit page.

![The Edit page of a failing webhook, Deliveries tab, listing three attempts](images/integrations/09-webhook-edit-deliveries.png)

*Figure 7 — Edit webhook. The four tabs: (1) **Connection**, (2) **Events**, (3) **Payload & advanced**, (4) **Deliveries**. (5) The delivery attempts: two **503** answers and a final **no response** (timed out).*

The three form tabs share one **Save changes** button; the header has **Enabled**, **Send test**, **Duplicate** and **Delete**. On **Deliveries**, the eye button shows the exact payload that was sent, and the redo button (**Replay**) sends that event again now. Use it after you have fixed the receiver.

![The Payload & advanced tab with priority, tags, authentication, the minimum ticket priority and a live payload preview](images/integrations/10-webhook-edit-advanced.png)

*Figure 8 — **Payload & advanced** (ntfy shown): priority and tags specific to the platform, authentication, **Minimum ticket priority**, **Only these clients** and a live preview of the request.*

A delivery counts as successful on any answer from 200 to 299. A failed delivery is tried again after 1, 5, 30 and 120 minutes, then set aside as failed (the **Job queue** page shows the queue). Retries send the same body with a fresh timestamp and signature, so a receiver must accept the same event twice.

### Verify the signature in the receiver

Every request carries `X-Rivet-Timestamp` and `X-Rivet-Signature-V2: t=<timestamp>,v1=<hex>`, an HMAC-SHA256 of `<timestamp>.<raw body>` keyed with the webhook's signing secret. Compare in constant time over the raw bytes you received, and reject a timestamp more than 5 minutes from your clock. The older `X-RivetIT-Signature` and `X-ITFlow-Signature` (`sha256=<hex>` over the body alone) are still sent for receivers that predate the new header; they give no replay protection. Chat services such as Slack and Discord cannot check signatures, so for them the address is the secret. The **Guides** page (next) shows code snippets for each platform.

![The Webhook guides page with one guide per platform and a section on how signing works](images/integrations/11-webhook-guides.png)

*Figure 9 — **Guides**: setup steps for every platform, how signing works and the allowed-network rules.*

### Let a webhook reach your own network

By default a webhook may only call public addresses. To send events to a server on your own network (an n8n on `192.168.50.20`, for example), list its network under **Internal network access**.

![The Internal network access card with one allowed range](images/integrations/03-internal-network.png)

*Figure 10 — **Internal network access**. (1) One network per line in CIDR form. (2) **Save networks**. **Use this server's network** next to it fills in the range the server itself sits in.*

Only private ranges can be listed: the 10.x.x.x, 172.16 to 172.31, 192.168.x.x and 100.64 to 100.127 ranges, and the IPv6 range fc00::/7. Loopback addresses (127.x.x.x), link-local addresses (169.254.x.x) and cloud-metadata addresses are never allowed, and an address is checked again when it is called. A webhook to an address that is not allowed is refused with "Endpoint URL rejected (allowed: public addresses only …)".

**Note.** The wizard looks the host name up as you continue. On a server with no internet access a public host name cannot be looked up and the step shows "We could not look that address up".

### Slack buttons and the Slack actions card

A Slack destination that has a **Signing secret** gets **Acknowledge** and **Assign to me** buttons on ticket messages.

![The Slack interactive actions card with the request URLs and the match-by-email switch](images/integrations/02-slack-actions-and-networks.png)

*Figure 11 — **Slack interactive actions**. (1) **Match Slack users to agents by their confirmed Slack email address**, off by default. Fields for the bot token and the workspace (team) ID follow.*

While the switch is off, a click is answered privately "your Slack account isn't linked" and nothing changes. When on, RivetIT asks Slack for the person's email (a bot token with the `users:read` and `users:read.email` scopes) and acts only if Slack marks the email confirmed, the person is not a bot or guest, and exactly one active agent has that email, with the same role and department rights as in the web app. Turn this on only for a workspace you control: anyone who can change their Slack email to an agent's address in a workspace that does not confirm emails could otherwise pose as that agent.

### Chat: Slack and Microsoft Teams

The **Chat** page adds two-way conversations on top of notifications. Webhooks still send the channel notifications; the Chat page adds the `/ticket` command, actions from chat, ticket threads and the virtual agent.

![The top of the Chat page with the addresses to give Slack and Azure](images/integrations/12-chat-top-and-slack.png)

*Figure 12 — Administration → Settings → Chat. The page is **off by default** and carries the note **Not yet verified against a real Slack workspace or Teams tenant**. It lists the addresses to give Slack and Azure: Interactivity, Event subscriptions, the Slash command `/ticket` and the Teams bot messaging endpoint.*

![The Slack app card with signing secret, bot token, workspace ID and channel](images/integrations/13-chat-slack-app.png)

*Figure 13 — **Slack app**: **Signing secret**, **Bot token** (`xoxb-…`), **Workspace (team) ID**, **Channel for ticket threads**, and the switch **Also match Slack users with no explicit link by their confirmed Slack email**.*

![The What chat may do card with seven switches](images/integrations/14-chat-what-chat-may-do.png)

*Figure 14 — **What chat may do**.*

| Setting | What it does |
|---|---|
| **Two-way ticket threads** | New tickets are posted into the channel as a thread; replies follow both ways, and a linked agent's reply in the thread becomes a reply on the ticket. Needs the Events API. |
| **Also post internal notes into the thread** | Off by default: only public and customer replies are mirrored. |
| **A reply typed in the thread becomes** | An internal note (the safe default) or a public reply. |
| **Slash command, ticket form and shortcuts** | `/ticket new`, `/ticket status`, the "New ticket" form and "Create ticket from message". Each person acts with their own rights. |
| **Actions from chat** | Status, priority and Reply on ticket messages; **Approve** and **Deny** messages for catalog and workflow approvals sent to approvers who linked their chat account. Closing a ticket is never offered. |
| **Virtual agent** | Direct messages and mentions are answered from the knowledge base and service catalog, and can open a ticket or a catalog request. Portal contacts only see client-visible articles. |
| **Client for tickets an agent creates from chat without naming one** | A default department, or none (the agent must say `client=<id>` or pick one in the form). |

![The Microsoft Teams bot card marked Unverified live](images/integrations/15-chat-teams-bot.png)

*Figure 15 — **Microsoft Teams bot**, marked **Unverified live**. It needs an Azure Bot registration (single tenant): **Microsoft App ID**, **Directory (tenant) ID** and the **Client secret value** (used only to send replies). Incoming requests are accepted only with a valid Bot Framework token for that App ID.*

Press **Save** under the cards to store the page. Teams buttons on webhook messages need a relay flow you own; see `docs/SLACK_TEAMS_SETUP.md`.

### Link people to chat accounts

Chat acts as the person who is linked. A link always wins over the email match, and a link to a disabled agent means that person can do nothing in chat.

![Identity links: a Slack member linked to Priya Nair and a Teams user linked to Marcus Lee, plus the add-link form](images/integrations/16-chat-identity-links.png)

*Figure 16 — **Identity links**. The two demo links are made up. To add one choose the **Platform**, enter the **Member ID** (Slack) or **Entra object ID** (Teams), the optional **Workspace / tenant**, and either an **Agent** or a **contact email**, then **Add link**.*

### Generate the app files

![The App files card with the Slack manifest options and the Teams package](images/integrations/17-chat-app-files.png)

*Figure 17 — **App files**, generated from this installation's address so you do not type URLs into Slack or Teams. Choose what the Slack manifest includes (the `/ticket` command and shortcuts, event subscriptions) and **Download manifest (JSON)**; the Teams package (`.zip`) needs the App ID saved first.*

In Slack, create an app **From an app manifest** and paste the JSON, install it, then copy the signing secret and bot token into the Slack app card.

## Reference

### Webhook permissions and limits

| Item | Value |
|---|---|
| Who may manage webhooks and chat | Administrators |
| Success | Any 2xx answer |
| Retries | After 1, 5, 30 and 120 minutes, then failed |
| Signature | HMAC-SHA256, `X-Rivet-Signature-V2: t=…,v1=…`; legacy `sha256=…` headers also sent |
| Timestamp tolerance for receivers | 5 minutes |
| Event names | Dotted, such as `ticket.created`, `ticket.sla_breached`, `asset.offline`, `employee.created`; the Chat and Add wizard pickers list them by group |

### Where notifications to people are set

Event rules can **Notify a user** (an in-app notification to all technicians) and **Send an email**; see [Automation and Event Rules](100-automation-and-event-rules.md). Each person chooses which notifications they want in their own account, and company-wide notification and mail settings are in [Settings Reference](90-settings-reference.md).

## Tips and good practice

- **Use the platform card rather than Generic JSON** when there is one: it sets the format the receiver expects.
- **Send test first.** It shows the HTTP result without waiting for a real event.
- **Keep the signing secret.** Put it in the receiver when you create the webhook; if it is lost, edit the webhook and generate a new one.
- **Narrow chat channels** with a minimum priority or a department list so a team channel is not flooded.
- Never paste a Slack webhook URL, bot token or signing secret into a ticket; they are stored encrypted for a reason.
- **UNVERIFIED LIVE:** Slack buttons, the Events API threads, `/ticket`, the Teams bot and the virtual agent have only been tested against mock servers. Work through the live checklist in a test workspace before you rely on them.

## Related guides

- [Automation and Event Rules](100-automation-and-event-rules.md)
- [Directory, Entra, Intune and Odoo](102-directory-entra-intune-and-odoo.md)
- [AI and Remote MCP](103-ai-and-remote-mcp.md)
- [Settings Reference](90-settings-reference.md)
- [Recurring Requests, Catalog and Approvals](12-recurring-requests-catalog-and-approvals.md)
