# How RivetIT works: concepts, flow charts and security

Plain explanations of how RivetIT works and how it keeps data safe, each with a flow chart and the same flow as text. Every page starts with a one-minute version and then goes into the details administrators need.

| Page | What it covers |
|---|---|
| [Architecture and the life of a request](01-architecture-and-request-lifecycle.md) | RivetIT is one PHP application that runs behind an nginx web server and keeps its records in one MariaDB or MySQL database. |
| [Permissions: who can do what](02-permissions-who-can-do-what.md) | Every staff person has exactly one role. |
| [Sign-in and sessions](03-sign-in-and-sessions.md) | You sign in with an email and password, a passkey, or your company's single sign-on. |
| [Employee portal and guest links](04-portal-and-guest-access.md) | The **employee portal** is for people at your company. |
| [Encryption keys and the credential vault](05-encryption-keys-and-the-vault.md) | RivetIT stores two kinds of secret. |
| [The audit log and the hash chain](06-audit-log-and-chain.md) | RivetIT keeps two records. |
| [API authentication: which credential to use](07-api-authentication.md) | An **API key** is for programs. |
| [Remote MCP: how an AI tool reads RivetIT](08-remote-mcp.md) | MCP (Model Context Protocol) is a standard way for an AI tool to call tools on another system. |
| [Webhooks and event rules: what happens when something happens](09-webhooks-and-event-rules.md) | An **event** is a named fact such as `ticket.created`. |
| [Mail in and out](10-mail-in-and-out.md) | RivetIT reads one or more support mailboxes on a timer. |
| [Ticket lifecycle](11-ticket-lifecycle.md) | A ticket always sits in one **status**. |
| [Scheduled jobs](12-scheduled-jobs.md) | RivetIT does a lot of work when nobody is clicking: it sends queued email, reads the support mailbox, creates recurring tickets, closes resolved tickets, builds backups, refreshes domain and certificate details and removes old log rows. |
| [Redis: what depends on it](13-redis-what-depends-on-it.md) | Redis is a small, fast memory store that runs next to RivetIT. |
| [Data retention: Archive, Trash and Delete](14-data-retention-archive-trash-delete.md) | The words on the buttons are not always what happens. |
| [Endpoint agent: from enrollment to check-ins and jobs](15-endpoint-agent-lifecycle.md) | The endpoint agent is a small program on a Windows or Linux computer. |
| [Agent updates and rollout](16-agent-updates-and-rollout.md) | A release is offered to devices in two steps that people often mix up. |
| [Training and the kiosk](17-training-and-the-kiosk.md) | A training kiosk is a browser on an iPad or PC that an administrator has set up once. |

## Flow charts

Every chart, in one place. Each links to the page that explains it step by step.

### Agent updates: who is offered a new version

![Agent updates: who is offered a new version](diagrams/agent-update-rollout.png)

Explained in [16-agent-updates-and-rollout.md](16-agent-updates-and-rollout.md).

### API authentication: from credential to answer

![API authentication: from credential to answer](diagrams/api-authentication.png)

Explained in [07-api-authentication.md](07-api-authentication.md).

### What runs where: one request from browser to database

![What runs where: one request from browser to database](diagrams/architecture-request-lifecycle.png)

Explained in [01-architecture-and-request-lifecycle.md](01-architecture-and-request-lifecycle.md).

### The audit trail: how entries are chained and checked

![The audit trail: how entries are chained and checked](diagrams/audit-log-and-chain.png)

Explained in [06-audit-log-and-chain.md](06-audit-log-and-chain.md).

### Encrypted backup and the nightly restore drill

![Encrypted backup and the nightly restore drill](diagrams/backup-and-restore-drill.png)

### Slack or Teams calls RivetIT: what is checked before anything changes

![Slack or Teams calls RivetIT: what is checked before anything changes](diagrams/chat-inbound-requests.png)

### Archive, Trash and Delete: what happens to a record

![Archive, Trash and Delete: what happens to a record](diagrams/data-retention-and-deletion.png)

Explained in [14-data-retention-archive-trash-delete.md](14-data-retention-archive-trash-delete.md).

### A sign-in through your reverse proxy: where the limits apply

![A sign-in through your reverse proxy: where the limits apply](diagrams/docker-proxy-signin.png)

### How a secret is stored, and how a credential is read back

![How a secret is stored, and how a credential is read back](diagrams/encryption-keys-and-vault.png)

Explained in [05-encryption-keys-and-the-vault.md](05-encryption-keys-and-the-vault.md).

### Endpoint agent: from enrollment to check-ins and jobs

![Endpoint agent: from enrollment to check-ins and jobs](diagrams/endpoint-agent-lifecycle.png)

Explained in [15-endpoint-agent-lifecycle.md](15-endpoint-agent-lifecycle.md).

### Guest links: how a link without sign-in is made and checked

![Guest links: how a link without sign-in is made and checked](diagrams/guest-links.png)

Explained in [04-portal-and-guest-access.md](04-portal-and-guest-access.md).

### Live updates: from an open ticket page to your screen, through a reverse proxy

![Live updates: from an open ticket page to your screen, through a reverse proxy](diagrams/live-updates-proxy.png)

### Mail in, part 1: what is checked before any ticket is considered

![Mail in, part 1: what is checked before any ticket is considered](diagrams/mail-in-checks.png)

Explained in [10-mail-in-and-out.md](10-mail-in-and-out.md).

### Mail in, part 2: where a checked message goes

![Mail in, part 2: where a checked message goes](diagrams/mail-in-routing.png)

Explained in [10-mail-in-and-out.md](10-mail-in-and-out.md).

### Mail out: how a message is queued, sent and retried

![Mail out: how a message is queued, sent and retried](diagrams/mail-out.png)

Explained in [10-mail-in-and-out.md](10-mail-in-and-out.md).

### Can this person open this page or press this button? (staff)

![Can this person open this page or press this button? (staff)](diagrams/permission-check.png)

Explained in [02-permissions-who-can-do-what.md](02-permissions-who-can-do-what.md).

### Employee portal: signing in and what you can see

![Employee portal: signing in and what you can see](diagrams/portal-access.png)

Explained in [04-portal-and-guest-access.md](04-portal-and-guest-access.md).

### Scanning a certificate QR code: what the public check does

![Scanning a certificate QR code: what the public check does](diagrams/public-certificate-check.png)

Explained in [17-training-and-the-kiosk.md](17-training-and-the-kiosk.md).

### Redis: what each feature does when Redis is down or switched off

![Redis: what each feature does when Redis is down or switched off](diagrams/redis-dependency-map.png)

Explained in [13-redis-what-depends-on-it.md](13-redis-what-depends-on-it.md).

### Remote MCP: connecting an AI tool and each call it makes

![Remote MCP: connecting an AI tool and each call it makes](diagrams/remote-mcp.png)

Explained in [08-remote-mcp.md](08-remote-mcp.md).

### Restoring an in-app zip: what is checked before your data is touched

![Restoring an in-app zip: what is checked before your data is touched](diagrams/restore-safety-checks.png)

### Scheduled jobs: what happens each time the main cron job fires

![Scheduled jobs: what happens each time the main cron job fires](diagrams/scheduled-jobs.png)

Explained in [12-scheduled-jobs.md](12-scheduled-jobs.md).

### Signing in with a password: what is checked, in order

![Signing in with a password: what is checked, in order](diagrams/sign-in.png)

Explained in [03-sign-in-and-sessions.md](03-sign-in-and-sessions.md).

### Load test with the agent swarm: from setup to clean-up

![Load test with the agent swarm: from setup to clean-up](diagrams/stress-swarm-test.png)

### A ticket's life: statuses, the SLA clock and closing

![A ticket's life: statuses, the SLA clock and closing](diagrams/ticket-lifecycle.png)

Explained in [11-ticket-lifecycle.md](11-ticket-lifecycle.md).

### Training on a kiosk: from device setup to a signed record

![Training on a kiosk: from device setup to a signed record](diagrams/training-and-kiosk.png)

Explained in [17-training-and-the-kiosk.md](17-training-and-the-kiosk.md).

### Updating a bare-metal server, and getting back

![Updating a bare-metal server, and getting back](diagrams/update-and-rollback.png)

### The web route check: how Server status decides the web server is set up correctly

![The web route check: how Server status decides the web server is set up correctly](diagrams/web-route-check.png)

### Webhooks and event rules: what happens to an event

![Webhooks and event rules: what happens to an event](diagrams/webhooks-and-event-rules.png)

Explained in [09-webhooks-and-event-rules.md](09-webhooks-and-event-rules.md).

---

This page is generated from the pages in this folder by `tools/build-section-indexes.py` (17 pages). Do not edit it by hand.
