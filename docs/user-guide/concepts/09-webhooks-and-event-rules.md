# Webhooks and event rules: what happens when something happens

When something happens in RivetIT (a ticket is created, a sign-in fails, a backup finishes), the event can do two things on its own: call another system (a **webhook**) and run your **event rules**. This chapter explains both paths, what keeps them safe, and the limits. Administrators who set up either should read it.

## In one minute

An **event** is a named fact such as `ticket.created`. RivetIT announces every event in one place, the event bus, and that place hands it to two groups: webhooks and event rules.

A **webhook** sends the event to an address you choose, as a signed message, so another system can react. If the other system does not answer with success, RivetIT tries again later. A **rule** says "when this event happens, and these conditions are true, do this action", for example notify a technician or create a ticket.

Both are safe by design: webhooks refuse to call addresses inside your network unless you allowed that network, and rules cannot trigger each other in a loop. Both are managed by administrators only.

## How it works

![A flow chart of an event: it goes to webhooks (queued, address re-checked, signed request, retries) and to event rules (match, queued job, loop guard, rate limit, action, run log)](diagrams/webhooks-and-event-rules.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1, 2 | includes/event_bus.php, function rivetEmitEvent |
| 3 | includes/event_bus.php (webhooks query); src/Webhooks/DestinationConfig.php (eventMatches); src/Webhooks/ChatFormatter.php (shouldDeliver) |
| 4 | includes/event_bus.php (job type webhook.deliver, 5 attempts) |
| 5, 6 | includes/event_bus.php (rivetWebhookUrlPolicy, rivetWebhookDispatcher); RivetCore WebhookDispatcher and UrlPolicy (see Details) |
| 7 | RivetCore WebhookDispatcher (timeout, signing, no redirects) |
| 8, 9, 10 | includes/event_bus.php (rivetRegisterJobHandlers); RivetCore JobQueue (backoff list 1, 5, 30, 120 minutes) |
| 11 | includes/event_bus.php (rivetCoreModuleOn, RuleEngine matching); src/Automation/RuleEngine.php (matching, listens, switchOn) |
| 12 | includes/event_bus.php (rivetEmitEvent; job type automation.action, 3 attempts) |
| 13 | src/Automation/RuleEngine.php (run, MAX_DEPTH, chainForEmit) |
| 14 | src/Automation/RuleEngine.php (run, recentRuns, DEFAULT_RATE) |
| 15 | includes/event_bus.php (rivetAutomationActionHandlers) |
| 16 | src/Automation/RuleEngine.php (finish; table automation_rule_runs) |

</details>

### The same flow as text

1. **RivetIT:** Something happens: a ticket is created, a sign-in fails, a backup ends → go to step 2.
2. **RivetIT:** The event bus names the event and sends it to webhooks and to event rules → webhooks: go to step 3; event rules: go to step 11.
3. **RivetIT:** Is a switched-on webhook subscribed, and does its filter pass? → yes: go to step 4.
4. **Database:** One delivery job is queued for each webhook (5 tries at most) (stored data) → go to step 5.
5. **RivetIT:** Address checked again: public or an allowed internal network, https unless allowed (security check) → no: go to step 6; yes: go to step 7.
6. **RivetIT:** Not sent; the attempt is logged as address not allowed, and the job is retried like any failed delivery → go to step 10.
7. **RivetIT:** Send the signed request: 10 second limit, no redirects → go to step 8.
8. **Receiver:** Did it answer 200 to 299? → yes: go to step 9; no: go to step 10.
9. **RivetIT:** Delivered; the attempt shows under Deliveries
10. **RivetIT:** Tried again after 1, 5, 30 and 120 minutes (5 tries in all), then set aside
11. **RivetIT:** Is automation on, and does a switched-on rule match the event and its conditions? → yes: go to step 12.
12. **Database:** A job is queued for each matching rule (3 tries at most) (stored data) → go to step 13.
13. **RivetIT:** When the job runs: loop guard. Rule not already run in this chain, and chain under 3 rules (security check) → allowed: go to step 14; blocked: go to step 16.
14. **RivetIT:** Under the rule's runs-per-minute limit (30 by default)? (security check) → yes: go to step 15; throttled: go to step 16.
15. **RivetIT:** The action runs; a failing action is tried up to 3 times (1 then 5 minutes) → go to step 16.
16. **Database:** Runs are written to the run log; a rule gone or off by then is skipped without a row, and throttled runs are logged once a minute (stored data)

## Details

### Webhooks

**Subscriptions.** A webhook lists the events it wants, as names or patterns such as `ticket.*` or `*`. It can also filter by a minimum ticket priority and by departments. An event that does not pass the filter is never queued. Event names are lower case letters, digits, dots and underscores, up to 150 characters.

**Queueing and retries.** Each delivery is a job in the job queue, tried up to 5 times. A failed try waits 1, 5, 30 and then 120 minutes before the next one, and after the fifth failure the job is set aside as a dead letter (visible on the Job queue page, where it can be retried by hand). Success is any answer from 200 to 299. Right after the page that caused the event has been answered, RivetIT runs up to 10 due jobs for about 8 seconds; the scheduled job runner (cron) picks up the rest and the retries. If the job queue is unavailable, the delivery is written to an older queue table instead so that nothing is lost during an update; how that older table is retried is not verified here.

**What is sent.** A JSON body `{"event", "timestamp", "data"}` (some destination types send a chat or platform format instead). Headers:

| Header | Value |
|---|---|
| `X-Rivet-Timestamp` | Unix seconds of this attempt |
| `X-Rivet-Signature-V2` | `t=<timestamp>,v1=<hex HMAC-SHA256 of "<timestamp>.<body>" with the webhook's secret>` |
| `X-ITFlow-Signature` and `X-RivetIT-Signature` | `sha256=<hex HMAC-SHA256 of the body>`; older form, kept for existing receivers |
| `X-ITFlow-Event` and `X-RivetIT-Event` | The event name |

A retry sends the same body. `X-Rivet-Timestamp` and `X-Rivet-Signature-V2` are new for each attempt; the older body-only signature stays the same. A receiver must accept the same event twice. Check the signature over the raw bytes, compare in constant time, and refuse a timestamp more than 5 minutes off. Each attempt is recorded under Deliveries with the HTTP status, time taken and the first 1,000 characters of the reply.

**Where a webhook may go.** The address is checked when it is saved and again on every attempt, and the connection is pinned to the addresses that were checked (so a DNS change in between cannot redirect it inward). Public addresses are allowed. Private ranges are allowed only inside a network listed under Allowed internal networks. Loopback, link-local (including cloud metadata) and similar ranges are never allowed, even if listed. Plain `http://` is refused unless that webhook is marked to allow it. Redirects are not followed, TLS is always verified, and an attempt is stopped after 10 seconds. The server setting `RIVETIT_WEBHOOK_ALLOW_PRIVATE=1` switches off the address-range test. It exists for test setups only; never set it on a real server.

### Event rules

**Matching.** Enabled rules for the event are sorted by their order number (lower first). A rule matches when its conditions are true (up to 20). A rule marked "stop on first match" ends the search. The event is first enriched with the department, location and asset details of what it is about, so conditions can use them.

**Safety.** The **loop guard** stops a rule that already ran earlier in the same chain of events and stops any chain longer than 3 rules. The **rate limit** is set per rule: 30 runs a minute by default, 1 to 1,000, counted from the run log in the database (so it does not need Redis). A run an administrator repeats by hand is not rate limited but keeps the loop guard. Blocked and throttled runs are not retried.

**Running.** A matching rule queues a job (3 tries at most). The loop guard and the rate limit are checked when the job runs, so a rule that will be blocked or throttled still creates a queued job. A failing action is tried up to 3 times, waiting 1 minute and then 5 minutes. If the job queue is unavailable, the rule runs once, immediately, with no retry. Every run that is executed, failed, or stopped by the loop guard is written to the run log with its status (ok, failed, throttled, loop blocked). Throttled runs are logged once a minute per rule. A rule that is disabled or deleted by the time its job runs is skipped without a log row.

**A rule that calls a webhook.** The "send a webhook" action applies the same address-range test at call time (public addresses plus allowed internal networks) but, unlike a webhook, does not refuse plain `http://`; use an https address. It waits at most 10 seconds and reads at most 1 MiB of the reply. It signs with the older `X-ITFlow-Signature` and `X-RivetIT-Signature` headers only when a secret is set; it does **not** send `X-Rivet-Timestamp` or `X-Rivet-Signature-V2`. A receiver that insists on the V2 signature must be a normal webhook, not a rule action.

**Two more consumers of the same event.** If two-way chat is on, new tickets and replies are synced to Slack or Teams threads through a queued job. Audit events also feed the bus, so any audit event name can be subscribed to or used in a rule.

### Switches and who can change them

| Switch | Effect |
|---|---|
| A webhook's On switch | Off: nothing is sent for it |
| Enable automation rules | Off: no event rule runs; webhooks still send; older ticket rules and lifecycle workflows are not affected |
| A rule's On switch | Off: that rule is skipped |
| Allow rules to run RMM scripts | Off by default |

Administrators only. Changes are written to the audit trail. See the settings reference: [Webhooks](../reference/09-integrations-automation-ai-a.md#webhooks), [Allowed internal networks](../reference/09-integrations-automation-ai-a.md#allowed-internal-networks), [Enable automation rules](../reference/09-integrations-automation-ai-a.md#enable-automation-rules).

### What can go wrong

| You see | Cause | Fix |
|---|---|---|
| Delivery says address not allowed | The address is inside your network and not listed, or it is loopback or link-local. The job is retried (5 tries), so a retry succeeds once the network is allowed | Add the network under Allowed internal networks, or use a public address |
| Delivery says plain http endpoint not allowed | The address starts with `http://` | Use https, or allow plain http on that webhook |
| Deliveries stop after five tries | The receiver kept failing | Fix it, then retry the job from the Job queue page |
| The same event arrives twice | A retry | Make the receiver ignore repeats |
| A rule shows loop blocked or throttled | It would trigger itself, or ran too often | Change the rule; raise its limit if the volume is real |
| A rule never runs | Automation off, rule off, event name or conditions do not match | Use Test on the rule |

## Related guides

- [Automation and event rules](../100-automation-and-event-rules.md) (build, test and read rules)
- [Webhooks, chat and notifications](../101-webhooks-chat-and-notifications.md) (add a webhook, replay, verify a signature)
- [API authentication](07-api-authentication.md)
- [Remote MCP](08-remote-mcp.md)
