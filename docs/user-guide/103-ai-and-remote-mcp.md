# AI and Remote MCP

RivetIT has two separate AI features. **AI features** let technicians use an AI model you connect (for ticket summaries, reply drafts, rewording and drafting document templates). **Remote MCP** goes the other way: it lets an AI tool such as Claude read RivetIT, as one of your agents, with that agent's own permissions and nothing more. This page covers both, and how to keep them safe.

| | |
|---|---|
| **Where to find it** | Click your name at the top right → **Administration** → **Settings**, then the **AI** tile (providers and models) and the **Remote MCP** tile. **AI** is also reached from **Tags & Categories → AI settings**. |
| **Who can use it** | Setting up either feature: administrators only. Using the AI buttons on tickets: technicians with the **Tickets, assets & docs** permission at **Read** level or higher (the summary and the draft). Connecting an AI tool to Remote MCP: any agent who can sign in. |
| **Turn it on** | **AI Features** is a company-wide switch on the AI page. **Remote MCP** is **off by default** and **Experimental**. It needs **Turn on Remote MCP**, and then either the built-in sign-in or your own identity provider. |

> **Example data, not a live connection.** No AI model and no AI tool was contacted for this guide. The provider is a made-up address on a private network, the summary is hand-written, and the Remote MCP connections are example rows.

**New in 26.10.** Remote MCP now has its own **built-in sign-in** (RivetIT acts as an OAuth 2.1 server, so no outside identity provider or API key is needed), **Client ID Metadata Documents** so Claude can identify itself by its published address, ten read-only tools, and a page for ending connections. People also see and remove their own connections under **Account → Security → Connected AI tools**.

## What it's for

- Summarise a long ticket, or draft a reply for a technician to review and send.
- Reword a message in the ticket editor and draft a document template from a one-line description.
- Let an AI assistant answer "what are the open tickets for Production?" or "find the VPN article" from RivetIT, with the asking person's own permissions.

## A quick tour

### AI settings

![The AI page with the company switch, input and timeout limits and the AI Providers list](images/integrations/40-ai-settings.png)

*Figure 1 — **Settings → AI**. (1) **AI Features**, the company-wide switch. (2) **Max Input Characters**: text sent to the provider is cut off at this length (default 12000). (3) **Manage Models**. (4) **Add Provider**. (5) Whether an API key is stored (**Not set** on the demo provider). **Request Timeout (seconds)** (default 25) sits below the character limit. Press **Save AI settings** after changing the top card.*

The **AI Providers** card holds the connections. The demo has one provider, "Local LLM Gateway", at a made-up private address, with two models.

![The Add Provider pop-up with the provider name, URL and API key fields](images/integrations/41-ai-add-provider.png)

*Figure 2 — **Add Provider**. Nothing is saved until you press the button at the bottom.*

![The list of models with their use case and provider](images/integrations/42-ai-models.png)

*Figure 3 — **Manage Models** opens this page: each model with its name, provider, **Use Case** and prompt. **Add Model** adds one.*

### On a ticket

![The ticket's three-dot menu with the Summarize entry](images/integrations/43-ticket-summarize-menu.png)

*Figure 4 — A ticket's three-dot menu. (1) The menu. (2) **Summarize**, shown only when AI is enabled for the ticket's department.*

![The Summarize pop-up showing an example summary with main issue, actions taken and next steps](images/integrations/44-ticket-summary.png)

*Figure 5 — **Summarize**. The summary covers the main issue, actions taken and the resolution or next steps. This text is hand-written for the guide.*

A summary is remembered with the ticket. It is shown again, without calling the AI, until a new reply arrives; then it is made again the next time you press **Summarize**.

![The reply box of a ticket with the Draft with AI button](images/integrations/45-draft-with-ai.png)

*Figure 6 — The reply area. (1) **Draft with AI** fills the editor with a draft written from the ticket and its most recent public and client replies. Always read and edit the draft before you send it.*

The editor also has a **Reword Text** button (the AI icon in its toolbar) that rewrites what you typed, and **Templates → Document templates → Add** has **Generate with AI** to draft a template from a one-line prompt.

## Common tasks

### Connect an AI provider

1. Open **Settings → AI** and press **Add Provider**.
2. Enter a **Provider Name**, the **URL** of an OpenAI-compatible API (RivetIT adds `/chat/completions`; for example `https://api.openai.com/v1`) and the **API Key**. The key is stored encrypted and never shown again.
3. Press **Manage Models** and add a model: the provider, the **Model Name**, a **Use Case** (**General**, **Tickets**, **Documentation** or **Reply Draft**) and an optional prompt.
4. Set **AI Features** to **Enabled** and press **Save AI settings**.

RivetIT picks the model by use case and falls back to **General**, so one General model is enough. The **Draft with AI** button appears when AI is enabled.

### Keep ticket text safe

AI features send ticket and document text to the provider you configured. Choose a provider you are allowed to send that data to, keep **Max Input Characters** low enough for your comfort, or leave **AI Features** off. A per-department opt-out exists in the database (it makes the AI buttons disappear for that department's tickets) but has no switch on any page in this release.

### Turn on Remote MCP with the built-in sign-in (recommended)

![The top of the Remote MCP page: the on/off switch, the address to give an MCP client and the status badge](images/integrations/46-mcp-top.png)

*Figure 7 — **Settings → Remote MCP**. (1) **Turn on Remote MCP**. (2) **Address to give your MCP client** (`https://<your host>/mcp`, with a **Copy** button). (3) **Save**. (4) **Save and run checks**, which contacts your identity provider (if you use one) and this server's own address and reports each check.*

1. Tick **Turn on Remote MCP** and press **Save**. You do not need an issuer or audience when the built-in sign-in is on.
2. In **Built-in sign-in**, tick **Use built-in sign-in** and press **Save**.

![The Built-in sign-in card with the sign-in switch, self-registration switch and the sign-in server details address](images/integrations/47-mcp-builtin.png)

*Figure 8 — **Built-in sign-in**. (1) **Use built-in sign-in**. (2) **Let MCP apps register themselves**. (3) **Sign-in server details**, the address some apps ask for.*

3. Leave **Let MCP apps register themselves** **off** (the recommended setting). With it on, any program that can reach your server can create an app entry with any name and return address and then ask a person to approve it; the person sees only a name the program chose. Switching it off stops new registrations only; apps already registered keep working.
4. Press **Trust Claude (claude.ai)** (see below) so Claude can connect as itself, or add each other app by hand.
5. In Claude open **Settings → Connectors → Add custom connector**, enter the address from the page and leave the client ID and secret empty. Claude opens a RivetIT sign-in window; the person signs in as usual (password, two-factor, passkey) and sees a consent screen.

The consent screen names the app, says whether an administrator added it or it registered itself, shows the host the browser will return to, who is signed in, and what the connection can and cannot do. **Allow** creates the connection; **Deny** does not. A connection lasts until removed or 180 days.

**UNVERIFIED LIVE.** The sign-in flow was tested against a local OAuth test client and several mock identity providers. No real Claude connector or ToolHive session was run against this server for the guide.

### Trust Claude by its published identity

![The Client ID Metadata Documents card in Listed hosts mode with claude.ai trusted](images/integrations/49-mcp-client-metadata.png)

*Figure 9 — **Client ID Metadata Documents**. (1) **Trust Claude (claude.ai)** switches to **Only the hosts listed below** and adds `claude.ai`. (2) The chosen mode. Trusted hosts are listed underneath, each with a remove button, and **Add host** adds another.*

An app can identify itself by the address of a document it publishes, instead of registering first. RivetIT fetches the document itself (https only, public addresses only, no redirects, 64 KB, 5 seconds) and the approval screen shows the document's **host**, which a program cannot fake, not the name it chose. The three modes are **Off**, **Only the hosts listed below** (recommended) and **Any https website**. **Never use "Any https website"**: anyone on the internet could make an entry appear by pointing a sign-in link at a page they control. Removing a host, or switching the mode off, cuts live connections on their next request.

### See and end connections

![Active connections listing two people, their apps, when approved, last used and end date, with a Revoke button](images/integrations/48-mcp-connections.png)

*Figure 10 — **Active connections**. (1) One row per connection: person, app, approved, last used, ends. (2) **Revoke** ends one at once; the app loses access on its next call.*

![Registered apps listing a hand-added app and Claude's metadata-document app with Disable and Delete](images/integrations/50-mcp-registered-apps.png)

*Figure 11 — **Registered apps**. (1) Each app with its return addresses, when it was added and last used, and how many connections and people it has. (2) **Disable** blocks an app and all its connections and keeps the entry so it cannot come back. **Delete** removes the app and ends its connections (you must tick a box naming how many connections and people will stop). (3) **Add an app yourself**: a name, the exact return addresses (https, or http on localhost) and an optional client ID.*

![Recent activity: the last MCP tool calls](images/integrations/51-mcp-recent-activity.png)

*Figure 12 — **Recent activity** lists the last 15 tool calls (time, agent number and the call). Every registration, approval, token issue and tool call is also in the Audit trail as `mcp.oauth_*` and `mcp.tool_call` events.*

Each person can also see and remove their own connections under **Account → Security → Connected AI tools**.

![The Connected AI tools card on a person's own Security page](images/integrations/52-account-connected-ai-tools.png)

*Figure 13 — **Account → Security → Connected AI tools**: the apps a person has allowed to read RivetIT as them, with approved, last used and end dates, each with a **Remove** button. This person (the demo administrator) has none.*

### Use your own identity provider instead

If you prefer an existing identity provider (for example Authentik), leave the built-in sign-in off and fill in **Issuer URL** and **Audience** on the top card: copy the issuer exactly from your provider, including any trailing slash, and use its client ID as the audience. The provider must issue RS256 JWT access tokens that carry the scope `mcp:read`. People who sign in but are not linked to an agent appear under **People who tried to connect**; you link them to an agent in one click under **Linked agents**. While the built-in sign-in is on, tokens from an external provider are not accepted, and the two modes are exclusive. The **Setup help** section on the page explains the Authentik settings that matter and the web server (nginx) rules the `/mcp` address needs.

## Reference

### The ten tools

A connection can only **read**, and only what the person who approved it may read. At most 25 rows come back from a search, and a connection may make 60 calls a minute.

| Tool | What it returns |
|---|---|
| `rivetit_my_profile` | The signed-in person's own profile. |
| `rivetit_recent_tickets` | Recent tickets. |
| `rivetit_search_tickets` | Tickets matching a search. |
| `rivetit_get_ticket` | One ticket with its replies. |
| `rivetit_search_assets` | Assets (name, type, make, model, serial; never PINs, URIs or credentials). |
| `rivetit_get_asset` | One asset. |
| `rivetit_list_clients` | Departments. |
| `rivetit_search_contacts` | People (never contact PINs). |
| `rivetit_search_kb` | Knowledge base articles. |
| `rivetit_get_kb_article` | One article. |

It never creates, changes or deletes anything, and never sees vault entries, passwords or API keys. The only scope is `mcp:read`.

### Never more than the person

On every request RivetIT re-reads the person's account, role and department restrictions. Downgrade a role, add a department limit, disable the account or turn the person into a non-agent and the very next call changes or stops. Nothing about roles is stored in a token.

### Limits and lifetimes

| Item | Value |
|---|---|
| Sign-in code | single use, 60 seconds |
| Access token | opaque, 15 minutes |
| Refresh token | single use and rotated, 30 days; using one twice revokes the connection |
| Connection | 180 days, then the person approves again |
| Search results | 25 rows at most |
| Calls | 60 a minute per connection |

### Permissions

| What | Needs |
|---|---|
| AI and Remote MCP settings | Administrator |
| **Summarize**, **Draft with AI** | Tickets, assets & docs: Read or higher, and AI enabled for the ticket's department |
| Connecting an AI tool | An active agent login (people who can only use Training or Knowledge Base are not offered the screen) |

## Tips and good practice

- **Prompt injection.** Ticket replies, contact notes and article bodies are written by customers and other people, and an AI tool that reads them can be tricked by instructions hidden in them. The connection is read-only, so the damage is limited to what the AI tool does with what it read. **Do not give an AI tool that reads RivetIT a second connector that can send data out** (mail, chat) unless you are comfortable with that path.
- **Start with a dedicated low-privilege agent.** A connection is exactly the person who approved it, so an agent whose role can read little is the safest way to try it.
- **Revoke when you offboard someone**, rather than only disabling the account: a disabled person's connections revive if the account is re-enabled.
- Run RivetIT behind your TLS reverse proxy with the real client address configured, and keep Redis running: the rate limits live in Redis and are skipped when it is down.
- **Note.** The Remote MCP page shows the agent in Recent activity as a number (such as #11) rather than a name.
- Watch the Audit trail for `mcp.oauth_client_registered` (with self-registration off you should only see your own apps and claude.ai), `mcp.oauth_reuse_detected` (a code or refresh token was used twice) and `mcp.tool_call` (reads far above normal).

## Related guides

- [Webhooks, Chat and Notifications](101-webhooks-chat-and-notifications.md)
- [API Getting Started](110-api-getting-started.md)
- [Users, Roles and Department Logins](80-users-roles-and-department-logins.md)
- [Audit, Compliance and Trust](82-audit-compliance-and-trust.md)
- [Working a Ticket](11-working-a-ticket.md)
