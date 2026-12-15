# Mail in and out

How email becomes tickets and replies, and how RivetIT's own email is sent. Read this when someone asks "why did my email not become a ticket?" or "why did the customer not get our message?".

## In one minute

RivetIT reads one or more support mailboxes on a timer. Every new message goes through the same checks: has it been seen before, is it an automatic reply, is the sender flooding us, and is the sender who they claim to be. Only then does RivetIT decide whether the message is a reply to an existing ticket, a new ticket, or something a person should look at first.

Mail that RivetIT is not sure about is never thrown away. It is **held** on the **Mail requests** page, where an administrator can turn it into a ticket or dismiss it. Mail that RivetIT sends goes into a queue first and a separate timer sends it, so a mail server that is down for an hour only delays the mail. Failed sends are retried a few times and then reported.

Both timers must be running. If they are not, nothing comes in and nothing goes out, and the page **Maintenance, Scheduled jobs** (the Cron Manager) shows it.

Two words are used in this chapter. **Held** (the code calls it quarantined) means a message waits on Mail requests for a person. **Set aside** means a message that failed to process several times and is parked in its own mailbox folder so it stops repeating.

## How it works

### Reading a mailbox

A mailbox of type Microsoft 365 is read through the Microsoft Graph web service. Google Workspace and standard mailboxes are read through IMAP. Only unread messages are fetched. Handled messages are marked read and moved to a folder named `ITFlow` (a name kept from an older version).

### Part 1: the checks every message passes

![A flow chart of the first checks on incoming mail: duplicate, automatic mail, hourly sender cap, and sender authentication](diagrams/mail-in-checks.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1 | cron/ticket_email_parser.php, functions pollMailbox, pollMailboxImap, pollMailboxMicrosoftGraph |
| 3 | src/Mail/InboundRouter.php, preRoute; src/Mail/IntakeStore.php, isImported |
| 5 | src/Mail/InboundRouter.php; src/Mail/AutoReplyDetector.php |
| 7 | src/Mail/InboundRouter.php (rate_cap); src/Mail/MailSettings.php (rate_cap_per_hour) |
| 8 | cron/ticket_email_parser.php, function processInboundMessage; functions.php, createMailRequestFromInbound |
| 9, 10 | src/Mail/SenderAuth.php, evaluate; cron/ticket_email_parser.php, processInboundMessage |

</details>

### The same flow as text

1. **Cron:** The mail reader runs (every 5 minutes as installed) and visits each active mailbox → go to step 2.
2. **Mail server:** Microsoft 365 is read through Graph; Google and standard IMAP through IMAP; unread mail only (outside service) → go to step 3.
3. **RivetIT:** Was this Message-ID imported before? (security check) → yes: go to step 4; no: go to step 5.
4. **RivetIT:** Logged as duplicate; marked read and moved to the ITFlow folder
5. **RivetIT:** Auto-reply, out of office, bounce or RivetIT's own mail looping back? (security check) → yes: go to step 6; no: go to step 7.
6. **RivetIT:** Auto-reply or looped mail: logged as suppressed. Bounce: logged as Bounce (NDR), admins get an in-app notice, a system note goes on the ticket whose mail bounced. Never a ticket
7. **RivetIT:** Has this sender passed the hourly message cap (20 by default)? (security check) → yes: go to step 8; no: go to step 9.
8. **Database:** Held as a mail request, reason Rate limited (stored up to 50 per sender per hour); one alert per sender per alert window (stored data)
9. **RivetIT:** Does the sender's domain enforce DMARC, with no aligned DKIM or SPF pass, or is a DMARC or DKIM key lookup failing? (security check) → yes: go to step 10; no: go to step 11.
10. **Database:** Held as a mail request: Failed authentication, Unauthenticated or DNS error (stored data)
11. **RivetIT:** Passed the checks; goes on to routing (part 2)

### Part 2: where a checked message goes

![A flow chart of mail routing: ticket match, closed ticket, sender is the ticket contact, known contact, routed domain, unknown sender](diagrams/mail-in-routing.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2 | cron/ticket_email_parser.php, processInboundMessage (thread, subject tag, fuzzy subject); src/Mail/IntakeStore.php, resolveThread |
| 3, 4 | functions.php, addReply (closed-ticket branch) |
| 5, 6, 7 | functions.php, addReply (sender check, reason sender_mismatch) |
| 8, 9 | cron/ticket_email_parser.php, processInboundMessage; includes/mail_routing_guard.php, mailPickExactContact; functions.php, addTicket |
| 10, 11 | includes/mail_routing_guard.php, mailDomainRoutingAllowed, MAIL_FREE_PROVIDER_DOMAINS; cron/ticket_email_parser.php |
| 12, 13, 14 | cron/ticket_email_parser.php (unknown senders, intakeRecordFailure); functions.php, createMailRequestFromInbound |

</details>

### The same flow as text

1. **RivetIT:** A message that passed the checks in part 1 → go to step 2.
2. **RivetIT:** Does it match a ticket: answers our mail, has a [PREFIX-123] tag, or subject 95% like a recent ticket? → yes: go to step 3; no: go to step 8.
3. **RivetIT:** Is that ticket in the status named Closed? → yes: go to step 4; no: go to step 5.
4. **RivetIT:** Not added. Agents are told; a known sender is asked to raise a new ticket
5. **RivetIT:** Is the sender the ticket's contact, or another contact of its department? (security check) → no: go to step 6; yes: go to step 7.
6. **Database:** Held as a mail request, reason Not the ticket contact (stored data)
7. **RivetIT:** Reply added to the ticket; ticket moves to Open
8. **RivetIT:** Does the sender's address exactly equal a contact of a department? (security check) → yes: go to step 9; no: go to step 10.
9. **RivetIT:** New ticket for that contact
10. **RivetIT:** Is the domain on the Mail domain routing list for a department (and not a public mail provider)? (security check) → yes: go to step 11; no: go to step 12.
11. **RivetIT:** New contact created and new ticket filed in that department
12. **RivetIT:** Does this mailbox queue unknown senders as Requests? → yes: go to step 13; no: go to step 14.
13. **Database:** Held as a mail request, reason Unknown sender (or Sender not verified) (stored data)
14. **RivetIT:** Left flagged and unread in the inbox; after 3 failed polls it is marked read and listed under Quarantined mail

### Sending mail

![A flow chart of outgoing mail: queue, timer, send limit, address checks, send, retry and give up](diagrams/mail-out.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2 | functions.php, addToMailQueue |
| 3 | cron/mail_queue.php; src/Mail/MailQueuePolicy.php, reapStuck; deploy/install.sh (cron schedule) |
| 4 | src/Mail/MailQueuePolicy.php, sendBudget |
| 5, 6 | cron/mail_queue.php, deliverQueueRow |
| 7 | cron/mail_queue.php (Auto-Submitted, X-Auto-Response-Suppress, X-RivetIT-Auto headers) |
| 10, 11, 12 | src/Mail/MailQueuePolicy.php (BACKOFF_MINUTES, MAX_ATTEMPTS); src/Mail/MailHealth.php |

</details>

### The same flow as text

1. **RivetIT:** Something needs to send mail: a ticket update, an approval, a report → go to step 2.
2. **Database:** The message waits in the mail queue with its own Message-ID and ticket id (stored data) → go to step 3.
3. **Cron:** The mail queue job runs (every 5 minutes as installed); rows stuck in sending over 10 minutes return to the queue → go to step 4.
4. **RivetIT:** Is the send limit (120 a minute by default) still open? → yes: go to step 5.
5. **RivetIT:** Are the sender and recipient addresses valid, and does the recipient domain have a mail server (MX)? (security check) → no: go to step 6; yes: go to step 7.
6. **RivetIT:** Failed for good: never retried
7. **Email server:** Send through your SMTP server or Google or Microsoft account, marked as automatic mail (outside service) → go to step 8.
8. **RivetIT:** Did the server accept it? → yes: go to step 9; no: go to step 10.
9. **RivetIT:** Marked sent
10. **RivetIT:** Has it failed 5 times? → yes: go to step 12; no: go to step 11.
11. **RivetIT:** Try again after 5, 15, 60 then 240 minutes → go to step 3.
12. **RivetIT:** Gave up: one alert; an admin fixes the cause and uses Resend this email

*Note: No: the rest wait for the next run*

## Details

### Order of the checks

The order matters. Duplicates and automatic mail are dropped before anything is looked up. Sender authentication runs before RivetIT matches the message to a contact or a ticket, so a forged "From" address cannot reach a ticket by looking like a customer. Matching on the Message-ID of a mail RivetIT sent comes before the subject tag, so a customer who edits the subject still lands on the right ticket.

### What counts as automatic mail

A message is treated as machine generated when it has an `Auto-Submitted` header other than `no`, a `Precedence` of bulk, junk, list or auto_reply, an out-of-office style `X-Auto-Response-Suppress`, `X-Autoreply` style headers, an empty return path, RivetIT's own `X-RivetIT-Auto` header, or a subject that starts like an auto-responder ("Automatic reply", "Out of office", and the same in several languages). Delivery failure reports are recognised separately: they are logged as **Bounce (NDR)**, admins get an in-app notice, and if the bounced Message-ID belongs to one of our outgoing mails a system note goes on that ticket. Auto-reply and looped mail is logged as **Suppressed (auto-reply)**. Neither ever becomes a ticket or reply. Suppression is only a log entry: the message is marked read and moved to the `ITFlow` folder, so it is still in the mailbox but no longer in the inbox. RivetIT's own mail carries `Auto-Submitted` and `X-RivetIT-Auto`, so two RivetIT systems cannot answer each other for ever.

### Sender verification

RivetIT asks whether the "From" domain really sent the message. It looks, in order, at the `Authentication-Results` header of a server you listed as yours, at its own DKIM check of the original message, and, only if you declared your mail server trusted, at its own SPF check. What happens when nothing aligned passed depends on the DMARC policy the sender's domain publishes:

- **The domain enforces DMARC (quarantine or reject):** a failed check holds the message (**Failed authentication**); a message nobody vouched for is held too (**Unauthenticated**).
- **No DMARC policy, or policy none:** the message is processed. If a DKIM or SPF check failed, the ticket gets an internal note "Sender not verified" and an unknown-sender request shows the same badge. A setting can hold these as well (off by default).
- **The DMARC lookup, or the DKIM key lookup of an otherwise aligned signature on an enforcing domain, failed (DNS error):** the message is held as **DNS error**, administrators are alerted (at most once an hour), and the mail job re-checks held messages when DNS works again. It gives up after 7 days (**DNS error (gave up)**).

SPF is used only if you declared your mail server trusted (off by default). On a default install with no trusted `Authentication-Results` server listed, only RivetIT's own DKIM check can give a pass, so mail from an enforcing-DMARC domain that is not DKIM-signed with an aligned domain is held as **Unauthenticated**. The checks run after the duplicate, auto-reply and hourly-cap checks, so a forged "From" can use up a real customer's hourly cap (see Held mail limits). Held messages are never dropped, and a held message can be converted at any time. Settings: **Trusted Authentication-Results server name(s)**, the Received-header setting and **Hold the mail under Mail requests when its DKIM or SPF check failed** in [Ticketing, Mailboxes](../reference/02-mail-and-notifications.md#sender-authentication). Task page: [Check who really sent a message](../91-mail-intake-and-email-templates.md#check-who-really-sent-a-message-dkim-spf-and-dmarc).

### Who may start a ticket

- **A known contact** is matched on the exact address (case ignored, accents not folded). Archived contacts do not match.
- **An unknown sender at a routed domain** gets a new contact and a ticket only when an administrator listed that department and domain under **Mail domain routing**, the domain is also recorded on that department, and it is not a public provider such as gmail.com. A domain a technician merely typed into a department is not consent.
- **Any other unknown sender** is held as a request when the mailbox has **Queue unknown senders as Requests** switched on. Exception: an unknown sender address containing `daemon`, `postmaster`, `bounce` or `mta` is treated as a bounce notice, logged as Bounce (NDR) and not held. Otherwise the message stays in the inbox, flagged.

Settings and steps: [Mail domain routing](../reference/02-mail-and-notifications.md#ticketing--mail-domain-routing), [Choose which domains may file mail into a department](../91-mail-intake-and-email-templates.md#choose-which-domains-may-file-mail-into-a-department), [Unknown senders](../reference/02-mail-and-notifications.md#unknown-senders).

### Replies to existing tickets

- A reply is matched by the Message-ID chain, then by a `[PREFIX-123]` tag using your ticket prefix, then by a subject at least 95% like an unresolved ticket of the same department created in the last 7 days (only for a known contact or a routed domain, and only for subjects longer than 10 characters).
- For a reply, the sender must equal the ticket contact's address (exact compare) or match, case and accent insensitive and archived contacts included, a contact of the same department. The exact-match rule above applies only to opening new tickets. Otherwise the message is held (**Not the ticket contact**) once, not on every poll. Ticket numbers are sequential and appear in subjects, so this stops a stranger writing into another department's ticket.
- A reply to a ticket in the status named **Closed** is not added. Agents get a notification. Only the ticket's own contact or a contact of the same department is told to open a new ticket; anyone else gets nothing, which avoids bouncing mail to forged addresses.
- A reply to any other ticket is added, the ticket moves to the status with id 2 (**Open** on a standard install) and its resolved stamp is cleared. This also takes a parked or paused ticket out of that status.
- Quoted history is cut from replies (the text above "On ... wrote:", an Original Message line, or the line `##- Please type your reply above this line -##`); new tickets are never cut.

### Attachments

25 MB per file and 50 MB per message by default; larger files are not imported and the message says what was left out. Inline images up to 1 MB are embedded; larger ones become attachments. Optional virus scan with `clamdscan`; if the scanner is down the file is let through. The extension allow-list still applies when a file is saved to a ticket. Settings: [Intake limits](../reference/02-mail-and-notifications.md#intake-limits), [Virus scan](../reference/02-mail-and-notifications.md#virus-scan).

### Messages that keep failing (set aside)

A message that makes processing throw, or that cannot be placed on a mailbox that does not queue unknown senders, is counted by its Message-ID. After 3 failures (setting **Failures before quarantine**) it is set aside: an error moves it to the mailbox folder `ITFlow-Quarantine`; a message that only could not be placed stays in the inbox, flagged and unread until the last failure, when it is marked read. The count goes up on every poll, so with the 5 minute schedule a message is set aside after about 10 to 15 minutes. Both appear under **Admin, Mailboxes, Quarantined mail** with one alert. **Reset** gives a fresh set of tries; **Dismiss** removes the entry. A message the mail library cannot even fetch is outside this protection and shows as the mailbox failing to poll.

### Held mail limits

At most 50 **Rate limited** requests per sender per hour are stored; beyond that the message is only logged. Other hold reasons have no per-sender storage cap. The flood alert is raised once per sender per alert window (6 hours by default). The hourly cap is counted per "From" address before authentication, so a forged "From" can get a real customer's genuine mail held as Rate limited.

Rate limited and authentication holds store only the first 20000 characters of the body and no attachments; attachments of those messages are recovered from the stored original (.eml) when the request is converted.

### Outgoing mail

- Every queued message gets its own `Message-ID` and, when known, a ticket id, so a customer's reply threads back even if the subject changes.
- Messages are sent as automatic mail unless the caller says otherwise.
- Rows stuck in *sending* for more than 10 minutes return to the queue.
- A failed send waits 5, 15, 60 and 240 minutes before attempts 2 to 5. After the fifth failure the row is exhausted and one **Outbound email gave up** alert is raised. The **Resend this email** button (paper-plane icon) on the Mail Queue page resets attempts to 0 and re-queues the message, including rows that failed permanently or were cancelled.
- An invalid sender or recipient address, or a recipient domain with no MX record, fails at once and is never retried. The MX check uses a DNS lookup, so a DNS outage can also fail a message permanently. The mail queue command accepts `--no-mx-validation` to skip the MX check.
- With only an SMTP host set (no provider), messages that waited unsent for more than 48 hours are cancelled instead of being delivered late.
- At most 120 messages a minute by default; the rest wait for the next run.

### Timers

The bare-metal installer schedules both the mail reader and the mail queue job every 5 minutes. A mailbox not polled for 15 minutes (setting) while email-to-ticket parsing is on raises **Mail poller silent**. The reader needs **Email-to-ticket parsing** switched on; the queue sender needs **Enable Cron Job** and a configured SMTP provider or host. Only one copy of each job runs at a time: a lock file always applies, and a Redis lock is added when Redis is available.

### What goes wrong

| Symptom | Likely cause | Where to look |
|---|---|---|
| "Customer says their email never became a ticket" | Suppressed, duplicate, rate limited, held, or no contact and the mailbox does not queue unknown senders | Maintenance, Email log: search the sender; the detail names the rule |
| Every reply makes a new ticket | A gateway rewrote the Message-ID chain and the subject lost its tag | Check the outbound `Message-ID` and the reply's `In-Reply-To` |
| Nothing arrives at all | Reader not scheduled, parsing switched off, mailbox sign-in failed | Admin, Mailboxes health columns; [Scheduled jobs and cron](../93-backup-update-jobs-and-server.md) |
| Nothing is sent | Queue job not running, no SMTP settings, rows exhausted | Maintenance, Mail Queue |
| Real mail held as Unauthenticated | The sender's domain enforces DMARC and your server is not in the trusted list | Mail requests; sender authentication settings |

### Who can change it

Mailboxes, intake settings, mail domain routing, Mail requests and the Mail Queue are administrator pages. Related settings: [Mail, notifications and templates reference](../reference/02-mail-and-notifications.md) and [Ticket Settings](../reference/03-tickets-and-service-desk.md#ticket-settings).

## Related guides

- [Mail intake and email templates](../91-mail-intake-and-email-templates.md) (set up mailboxes, review requests, edit templates)
- [Mail, notifications and templates: settings reference](../reference/02-mail-and-notifications.md)
- [Ticket lifecycle](11-ticket-lifecycle.md)
- [Webhooks and event rules](09-webhooks-and-event-rules.md)
- [Scheduled jobs, backup and server](../93-backup-update-jobs-and-server.md)
