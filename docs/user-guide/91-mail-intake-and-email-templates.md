# Administration: Mail Intake and Email Templates

Email is how people reach IT and how RivetIT answers them. This guide covers the whole path: the outgoing mail server (SMTP), the sender addresses, the mailboxes RivetIT reads to create tickets, what happens to each incoming message, the queue of outgoing messages, the review list for unknown senders, the log of everything the mail poller touched, and the **Email Templates** page where you edit the emails RivetIT sends. Mail intake was rewritten in 26.10: it now protects itself against mail loops, bad messages and dead mailboxes, and it shows the health of every mailbox.

| | |
|---|---|
| **Where to find it** | Administration → **Settings → Mail** and **Settings → Email Templates**; **Ticketing → Mailboxes**, **Ticketing → Mail requests** and **Ticketing → Mail domain routing**; **Maintenance → Mail queue** and **Maintenance → Email log**. |
| **Who can use it** | Administrators only. Agents with the Tickets, assets & docs permission can also review unknown senders under **Service Desk → Requests** (see [Problems, Changes, Requests and CSAT](13-problems-changes-and-csat.md)). |
| **Turn it on** | Sending needs an SMTP provider on **Settings → Mail**. Receiving needs a mailbox, the **Email-to-ticket parsing** switch on **Settings → Ticketing**, and the scheduler (**Settings → Notifications → Enable Cron Job**) with the mail scripts running. |

New in 26.10.87: the **Mail domain routing** screen. Mail from an unknown sender is no longer filed into a department only because a technician recorded that domain on the department; an administrator must allow the pair. Mail authentication (DKIM, SPF and DMARC) settings are described under [Check who really sent a message](#check-who-really-sent-a-message-dkim-spf-and-dmarc).

**UNVERIFIED LIVE.** The demo used for the pictures has no mail server. Every host name is a made-up `.example` address, the mailbox health, queue and log rows are example data, and nothing in this guide sends or fetches a real message. The behaviour described below is read from the application code and the maintainers' mail runbook (`docs/MAIL_INTAKE.md`). Test with your own mail service before you rely on it.

## What it's for

- Send ticket emails, reminders and alerts from your own address.
- Turn email to a support address into tickets, and replies into ticket replies.
- Keep strangers' messages, auto-replies and loops out of the service desk.
- See at a glance when a mailbox cannot be read or outgoing mail is stuck.
- Match the wording and look of every ticket email to your company.

## A quick tour

| Page | Path | Use it to |
|---|---|---|
| Mail | Settings → Mail | Choose the outgoing provider, set sender addresses, send a test |
| Mailboxes | Ticketing → Mailboxes | Add the inboxes to read, see their health, review quarantined mail, tune the limits |
| Mail requests | Ticketing → Mail requests | Turn unknown senders' messages into tickets, or dismiss them |
| Mail domain routing | Ticketing → Mail domain routing | Choose which department and domain pairs may be filed automatically |
| Mail queue | Maintenance → Mail queue | See outgoing messages, retry or cancel them |
| Email log | Maintenance → Email log | See what happened to every message the poller touched |
| Email Templates | Settings → Email Templates | Edit the seven emails RivetIT sends |

## Common tasks

### Set up outgoing email

Nothing is emailed until a provider is chosen. Go to **Settings → Mail**. The page has an **ON THIS PAGE** bar with three cards: **Send mail (SMTP)**, **Receive ticket mail (IMAP)** and **Sender details**. Each card shows a badge: **Configured** or **Disabled**, and **From address set** or **Not set**.

![The Send mail (SMTP) card with numbered call-outs](images/admin-config/21-mail-smtp.png)

*Figure 1 — Send mail (SMTP) with example values. (1) **SMTP Provider**. (2) **SMTP Host**. (3) **Encryption**. (4) **Save**. The password field is empty because none is stored in the demo.*

1. In **SMTP Provider**, choose **Standard SMTP (Username/Password)**, **Google Workspace (OAuth)** or **Microsoft 365 (OAuth)**. **None (Disabled)** turns sending off.
2. For standard SMTP, fill in **SMTP Host**, **SMTP Port**, **Encryption** (None, TLS or SSL), **SMTP Username** and **SMTP Password**. Leave a saved password blank to keep it.
3. For Google or Microsoft OAuth, the Client ID, Client Secret, Tenant ID (Microsoft only) and refresh token are entered in the OAuth block of the **Receive ticket mail (IMAP)** card, which both cards share. For Microsoft 365 the **Setup Guide** button walks through the Entra app registration and shows the redirect address to paste into it.
4. Click **Save**.

SMTP and IMAP are independent. You can send with standard SMTP and read with Microsoft 365, or the other way round. The **Receive ticket mail (IMAP)** card is the older single-mailbox setup. It is superseded by Mailboxes (below); existing settings were migrated automatically, so manage mailboxes there.

![The Sender details card with numbered call-outs](images/admin-config/22-mail-sender-details.png)

*Figure 2 — Sender details. (1) The **System Default** From address and name. (2) The **Tickets** From address and name. (3) **Save**.*

Each From address must be allowed to send as the SMTP user, or the mail server will refuse it. **System Default** is used for system tasks such as share links. **Tickets** is used when tickets are created and emailed to a department. The **Invoices** and **Quotes** rows are leftovers from the removed billing features; they only appear as extra From choices in the bulk email box.

![The Test Email Sending card](images/admin-config/23-mail-test.png)

*Figure 3 — **Test Email Sending** appears once host, port and a From address are filled in. (1) **Send**, after choosing a From address and typing a recipient.*

After saving, use **Test Email Sending** straight away. Two more test cards, **Test IMAP Connection** and **Test OAuth Token Refresh**, appear when their settings exist.

### Make outgoing mail trusted: SPF, DKIM and DMARC

Replies and notifications go out from your own domain, so that domain must authorise the sending service or recipients' servers will junk or reject the mail. These are DNS records that your DNS or mail administrator sets, outside RivetIT.

- **SPF**: one TXT record at the domain root that lists every service allowed to send, for example `v=spf1 include:spf.protection.outlook.com ~all`. Only one SPF record per domain.
- **DKIM**: turn on signing at the sending provider and publish the key records it gives you.
- **DMARC**: start with `v=DMARC1; p=none; rua=mailto:dmarc@summitridge.example`, read the reports, and tighten the policy once SPF and DKIM line up for everything you send.
- Send from an address in a domain you control. A From address the SMTP account may not send for is the usual cause of messages that fail again and again.

### Add a mailbox for email-to-ticket

A mailbox is an inbox RivetIT reads. You can have several.

1. Go to **Ticketing → Mailboxes** and click **Add Mailbox**.
2. Enter a **Mailbox Name**, **Email Address** and an optional **From Name**.
3. Choose the **Mailbox Type**: **Standard IMAP (Username/Password)** (then **IMAP Username**, **Host**, **Port**, **Encryption** None, TLS or SSL, and **IMAP Password**) or **Microsoft 365 (OAuth)** (username should be the mailbox address). Google Workspace is not offered for new mailboxes; a Google mailbox created earlier keeps working.
4. Tick **Queue unknown senders as Requests** if strangers' messages should wait for review. Leave it off and they stay unread in the mailbox.
5. Optionally pick a **Default Department (for unmatched senders)**. Without one, tickets from unmatched senders become guest tickets. This applies when you convert a request; it does not file mail automatically (see [Mail domain routing](#choose-which-domains-may-file-mail-into-a-department)).
6. Leave **Active** ticked and click **Create**.
7. For Microsoft 365, open the mailbox again with **Edit** and click **Connect Microsoft 365** (or **Connect as a shared mailbox** if you open it with Full Access from your own account). Save any changes first.
8. On **Settings → Ticketing**, switch on **Email-to-ticket parsing**.

![The Mailboxes page with numbered call-outs](images/admin-config/24-mailboxes.png)

*Figure 4 — Mailboxes. (1) The attention banner counts unhealthy mailboxes, quarantined messages and outgoing mail out of retries. (2) **Add Mailbox**. (3) **Connected?** (4) **Health**. The red row is a mailbox whose sign-in was refused.*

![The Add Mailbox pop-up with numbered call-outs](images/admin-config/26-mailbox-add.png)

*Figure 5 — Add Mailbox. (1) The type. (2) **Queue unknown senders as Requests**. (3) The default department.*

![The Edit Mailbox pop-up for a Microsoft 365 mailbox](images/admin-config/27-mailbox-edit.png)

*Figure 6 — Editing a Microsoft 365 mailbox that is not connected yet: the yellow notice and the **Connect Microsoft 365** button.*

**Connected?** reads **Configured** or **Needs setup** for IMAP mailboxes, and **Connected** or **Needs reconnect** for OAuth mailboxes. **Check Shared Mailbox Access** on the Mailboxes page tests addresses you believe you have Full Access to through a connected Microsoft 365 mailbox.

For Microsoft 365, mailboxes are read through the Microsoft Graph interface rather than IMAP, so tenants that block basic IMAP sign-in still work. The app registration needs the delegated permissions `Mail.ReadWrite`, `offline_access`, `openid` and `profile` with admin consent, and a client secret (client secrets expire, usually after 6 to 24 months; put the date in a calendar). The exact steps and the redirect address are on the **Setup Guide** of **Settings → Mail**. For Google, the OAuth app must be published (not left in "Testing"), or refresh tokens expire after seven days.

### Read the mailbox health

The **Health** column shows one badge per mailbox, the time of the last poll and last success, and the last error.

| Badge | Meaning |
|---|---|
| **Healthy** | Polled recently, no failures in a row |
| **Retrying** | At least one failed poll, but fewer than the alert threshold |
| **Failing** | The number of failed polls in a row reached **Failed polls before alert** (default 3) |
| **Not polled** | An active mailbox has not been polled for longer than **Poller silent after (minutes)** (default 15). The mail script is not scheduled or not running. |
| **Inactive** | The mailbox is switched off |

The banner above the list counts what needs attention. The **Ticketing** directory repeats the count on its **Mailboxes** tile. Alerts arrive as an in-app notification plus an email, to the **Alert email address(es)** or, when that is blank, to every active administrator. The same problem is not repeated within the **Repeat an alert at most every (hours)** window (default 6).

| Alert | When it fires | What to do |
|---|---|---|
| Mailbox sign-in failed | A token refresh failed (the provider's own reason, such as `invalid_grant` or `AADSTS7000215`, is in the alert and in **Maintenance → App log**) | Reconnect the mailbox (**Edit → Connect**), or renew the client secret in the Entra or Google console and paste it into **Settings → Mail** |
| Mailbox unreachable | Failed polls in a row reached the threshold | Read the **Last error**: wrong password, IMAP disabled, firewall, DNS, expired app password |
| Mail poller silent | An active mailbox was not polled for the silent period while parsing is on | Check that the scheduled mail scripts exist and run, and that **Email-to-ticket parsing** is on |
| Outbound email gave up | Queued emails failed all attempts | Open the **Mail queue**, fix the cause, then use the force-send button |
| Sender rate limit reached | A sender exceeded the hourly cap | Usually a mail loop. Review it under **Mail requests**, fix the sender, dismiss the requests |
| Message set aside after repeated failures | A message hit the failure limit | See quarantined mail below |

### Tune the intake limits

Under the mailbox list are two cards: **Quarantined mail** and **Mail intake settings**.

![The quarantined mail and intake settings cards with numbered call-outs](images/admin-config/25-mail-intake-settings.png)

*Figure 7 — (1) **Quarantined mail**, with a red count. (2) **Messages per sender per hour**. Below are the other limits and the virus scan switch.*

| Setting | Default | Meaning |
|---|---|---|
| Messages per sender per hour | 20 | Over this, a sender's mail is held as a mail request (loop and flood protection) |
| Failures before quarantine | 3 | A message that fails this many polls is set aside |
| Max attachment size (MB) | 25 | Per file. A larger file is not imported, and the ticket says so |
| Max attachments per message (MB) | 50 | Total across all files of one message |
| Inline image cap (KB) | 1024 | Larger inline images become attachments instead of being embedded; 0 means no cap |
| Outbound emails per minute | 120 | The mail queue sends at most this many per minute |
| Failed polls before alert | 3 | Consecutive failures before "Mailbox unreachable" |
| Poller silent after (minutes) | 15 | Silence before "Mail poller silent" |
| Repeat an alert at most every (hours) | 6 | De-duplication window per problem |
| Alert email address(es) | blank | Comma separated; blank means every administrator. Alerts always appear as notifications too |
| Virus scan attachments | off | Uses ClamAV (`clamdscan`). The switch says when it is not installed. If the scanner is down, files are let through so intake never stops |

**Quarantined mail** lists messages that failed the set number of times so they are not fetched again on every run. A message that threw an error is moved to the mailbox folder `ITFlow-Quarantine`. A message that only matched no contact or domain stays in the inbox, flagged and marked read. **Reset** gives a message a fresh set of attempts (move it back to the inbox as unread to retry it). **Dismiss** removes the list entry.

### Check who really sent a message (DKIM, SPF and DMARC)

An email's From address can be forged. Before RivetIT trusts it, it asks whether the sender is authenticated. The three settings are at the foot of the **Mail intake settings** card on **Ticketing → Mailboxes**; they apply to every mailbox. Click **Save** below them.

| Setting | What it does |
|---|---|
| **Trusted Authentication-Results server name(s)** | The name at the start of the `Authentication-Results` header that **your own** mail server or provider adds (for example `mx.example.com` or `mail.protection.outlook.com`; comma separated). Only headers with one of these names can vouch for a sender. Leave it blank to rely on RivetIT's own DKIM check. |
| **SPF check: The first Received header is written by our own MX** | Switch on only when it is true. RivetIT then reads the sending address from that header and checks the sender's SPF record. Left off, no SPF check is made. |
| **Hold the mail under Mail requests when its DKIM or SPF check failed** | Off by default (recommended). See below. |

![The sender authentication settings at the foot of Mail intake settings](images/admin-config/34-mail-sender-authentication.png)

*Figure 8 — The authentication settings. (1) **Trusted Authentication-Results server name(s)**. (2) **The first Received header is written by our own MX**. (3) **Hold the mail under Mail requests when its DKIM or SPF check failed**. The example leaves all three at their defaults.*

The verdict follows the sender's published DMARC policy:

- A passing, aligned check from the trusted header, RivetIT's own DKIM check or (when switched on) the SPF check means the sender is authentic and mail is processed as before.
- If the sender's domain publishes a **quarantine** or **reject** policy and nothing passed, the mail is **held under Mail requests** and is not matched to any contact or ticket. The badge reads **Failed authentication** (a check failed) or **Unauthenticated** (nothing vouched for it). Nothing is deleted: a person reviews it.
- If the DMARC record cannot be looked up (a DNS error), the mail is held with the badge **DNS error** and RivetIT re-checks it when DNS recovers. After 7 days of failures it shows **DNS error (gave up)**; you can still convert or release it.
- If the domain has no DMARC policy, or publishes `p=none`, and a check failed, the mail is processed normally and an internal note **Sender not verified** is added to the ticket (a request shows the same badge). Valid signatures are often broken by list footers, link-rewriting gateways and Exchange or Graph re-encoding, so holding such mail would hold real customers. Switch on **Hold the mail under Mail requests when its DKIM or SPF check failed** only if you prefer to review those too.

Mail from a known contact is checked the same way. **UNVERIFIED LIVE:** the demo has no mail server and no DNS for the sender domains, so these paths are read from the code (`src/Mail/SenderAuth.php`, `cron/ticket_email_parser.php`).

### Choose which domains may file mail into a department

Mail from a sender RivetIT does not know yet is normally held for review. **Ticketing → Mail domain routing** lists the department and domain pairs for which RivetIT may skip the review: mail from an unknown sender at a listed domain is filed straight into that department, a contact is created and a ticket opened.

1. Go to **Ticketing → Mail domain routing** (a tile in the **Email intake** group).
2. Choose a **Department** and type the **Domain**, for example `northwind.example` (a pasted `name@northwind.example` is shortened to the domain).
3. Click **Allow**. The pair appears in the table with the date and who added it.
4. To stop, click **Remove** on its row and confirm. Mail from that domain then waits in **Mail requests** again.

![Mail domain routing with two allowed pairs](images/admin-config/35-mail-domain-routing.png)

*Figure 9 — Mail domain routing. (1) **Department**. (2) **Domain**. (3) **Allow**. (4) **Remove**. The demo allows two example pairs.*

Rules to know:

- A domain only matches when it is also recorded as a **Domain** of that department (the same domain name, not a similar one). A domain a technician merely recorded on a department is **not** enough on its own: it must be on this list.
- Public mail providers (gmail.com, outlook.com, yahoo.com, icloud.com and similar) are refused, because anyone can have an address there.
- Adding and removing a pair is written to the audit log. An existing pair cannot be added twice.
- A sender who is already a contact is not affected: their mail always goes to their own department.
- An installation that kept this list in the older `mail_domain_routing_allow` setting has it copied into the screen by database update 2.6.245.

### How incoming email becomes a ticket

The mail script polls each active mailbox, normally every five minutes. For each unread message it decides, in this order:

| Step | Check | Result |
|---|---|---|
| 1 | The Message-ID was imported before (ticket, reply or request, even a dismissed one) | **Duplicate (skipped)** in the Email log |
| 2 | The message is machine generated (see below) | **Suppressed (auto-reply)**, or **Bounce (NDR)** for delivery failures. Never a ticket or a reply |
| 3 | The sender is over the hourly cap | Held as a mail request with the badge **Rate limited**; one alert per sender |
| 3a | The sender's authentication fails under the DMARC rules above | Held as a mail request (**Failed authentication**, **Unauthenticated** or **DNS error**); nothing below runs |
| 4 | It answers a message RivetIT sent (matching `In-Reply-To` or `References`) | Reply added to that ticket |
| 5 | The subject carries a ticket tag such as `[TCK-123]` (your ticket prefix plus number) | Reply added to that ticket |
| 6 | The subject is at least 95% similar to an unresolved ticket the same department opened in the last 7 days | Reply added |
| 7 | The sender is a known contact, or is at a domain listed under **Mail domain routing** for a department that has that domain | New ticket (a new contact is created for a routed domain) |
| 8 | The sender is unknown and the mailbox queues unknown senders | Mail request |
| 9 | Nothing matched | Left flagged in the mailbox |

Matching on the Message-ID comes before the subject tag, so a customer who edits the subject still lands on the right ticket. If the sender of a reply is not the ticket's contact, the message becomes a mail request with the badge **Not the ticket contact** instead of being added to the ticket.

Mail counts as machine generated when it carries an `Auto-Submitted` header (other than `no`), a `Precedence` of bulk, junk, list or auto_reply, an out-of-office style `X-Auto-Response-Suppress`, an empty return path, RivetIT's own `X-RivetIT-Auto` header (its own mail coming back), or an auto-responder subject such as "Out of office". Suppression is a log entry only: the original stays in the mailbox. Every message RivetIT sends carries these headers too, so two RivetIT systems cannot answer each other forever.

On a reply, quoted history is removed (the text above "On ... wrote:" or an "Original Message" line is kept), and the line `##- Please type your reply above this line -##` always wins. New tickets are never trimmed. Handled messages are moved to a folder named `ITFlow`, a name kept from an earlier version.

### Review the outgoing mail queue

Outgoing email is queued first and sent by `cron/mail_queue.php`. Go to **Maintenance → Mail queue**.

![The Email Queue with numbered call-outs](images/admin-config/28-mail-queue.png)

*Figure 10 — Email Queue. (1) **Attempts**. (2) **Action**: view a message (eye), force a resend (green plane, shown only after all attempts failed) or cancel (red bin).*

| Status | Meaning |
|---|---|
| **Queued** | Waiting for the next run of the mail script |
| **Sending** | Being sent now. A row stuck here for more than 10 minutes goes back to Queued |
| **Failed** | Could not be sent. After a failed attempt 1, 2, 3 and 4 the next try waits 5, 15, 60 and 240 minutes. After the fifth failed attempt it is not retried and raises "Outbound email gave up" |
| **Sent** | Delivered to the mail server |

A permanent failure (an invalid address, no mail server for the domain) is marked Failed at once and not retried. The red bin cancels a message: it is marked Failed and never sent; it does not delete the row. Tick rows and use **Bulk Action** to cancel or delete several. The scheduler removes queue rows older than 90 days.

### Review emails from unknown senders

**Ticketing → Mail requests** lists messages from senders that matched no contact or routed domain (for mailboxes that queue unknown senders), plus messages held with a badge: **Rate limited**, **Not the ticket contact**, **Failed authentication**, **Unauthenticated**, **DNS error** or **DNS error (gave up)**. An unknown sender whose DKIM or SPF check failed softly is queued with the badge **Sender not verified**.

![The Requests list with numbered call-outs](images/admin-config/29-mail-requests.png)

*Figure 11 — Requests. (1) **View** shows the message and its attachments. (2) **Convert to Ticket**. (3) **Dismiss**.*

![The Convert to Ticket pop-up](images/admin-config/30-mail-request-convert.png)

*Figure 12 — Convert to Ticket: choose the department, or **None (Guest / unassigned)**.*

1. Click **View** to read the message.
2. To act on it, click **Convert to Ticket**, choose the **Department** and click **Create Ticket**. The sender is added as a person in that department if they are not there yet. **None** creates an unassigned guest ticket.
3. To discard it, click **Dismiss**. This deletes the stored copy of the message and its attachments and cannot be undone.

### Check what happened to a message

**Maintenance → Email log** records every message the poller touched.

![The Email log with numbered call-outs](images/admin-config/31-email-log.png)

*Figure 13 — Email Log. (1) The outcome filter. (2) **Outcome**. (3) **Detail**, which names the rule that fired or the ticket that was matched.*

The outcomes are **Ticket Created**, **Reply Added**, **Queued as Request**, **Bounce (NDR)**, **Ignored**, **Suppressed (auto-reply)**, **Duplicate (skipped)**, **Rate limited** and **Quarantined**. Filter by outcome or mailbox, or search the sender, subject or detail. Mailbox connection failures are in **Maintenance → App log**, not here.

### Edit the emails RivetIT sends

Go to **Settings → Email Templates**. There are seven emails: **Ticket created**, **Ticket reply**, **Ticket resolved**, **Ticket closed**, **Ticket assigned** (sent to the technician, not the client), **Portal password reset** and **Portal password reset confirmation**. The text you see is the default until you save a change.

![The Email Templates list with numbered call-outs](images/admin-config/32-email-templates.png)

*Figure 14 — Email Templates. (1) Click a name to open it. (2) The badge shows **Enabled** or **Disabled**.*

![A template opened with the block builder and live preview](images/admin-config/33-email-template-editor.png)

*Figure 15 — The **Ticket created** template. (1) **Send this email**. (2) **Subject**, with buttons that insert placeholders. (3) The body, built from blocks you can drag to reorder. (4) A live preview with sample data. The row of block buttons and the **Save**, **Send test email to me** and **Reset to default** buttons are below the blocks.*

1. Open a template and edit the **Subject**. Click a placeholder button such as `contact_name` to insert it. Placeholders are written in curly braces and filled in when the email is sent; an unknown one is left blank.
2. Edit the body. It is made of blocks: **Text**, **Quote box**, **Button**, **Divider**, **Spacer**, **Reply marker** and **Advanced HTML**. Add a block with its button, drag a block by its handle to reorder, and delete it with the red bin. Text blocks have their own **Insert** row of placeholders.
3. Watch the live preview on the right. Buttons and quote boxes pick up the company accent colour and the logo you set under **Appearance** and **Company details**.
4. Click **Save**. Click **Send test email to me** to queue one real copy to your own address through the normal mail queue. **Reset to default** restores the original text.

Keep two things when you edit. The **Reply marker** block (the line `##- Please type your reply above this line -##`) is how a reply to **Ticket created**, **Ticket reply** and **Ticket resolved** is told apart from the quoted original; if it is removed, an orange warning appears. A working `{portal_link}` is the recipient's way back to the ticket or reset page; the warning appears for the ticket and password-reset emails when it is missing. **Send this email** switched off stops that email being sent.

| Template | Placeholders offered |
|---|---|
| Ticket created, reply, resolved, closed | `contact_name`, `ticket_number`, `subject`, `status`, `portal_link`, `company_name`, `company_phone`, `from_email` |
| Ticket assigned | `technician_name`, `ticket_number`, `subject`, `client_name`, `agent_link`, `company_name`, `assigned_by_name` |
| Portal password reset and confirmation | `contact_name`, `company_name`, `company_phone`, `from_email`, `portal_link` |

At the bottom of the page, **Shared header and footer** takes optional HTML (a logo, a disclaimer) that is put before and after every email above. It has **Visual** and **HTML source** tabs, has no placeholders, and has its own **Save**.

## Reference

| Message kind | Where you configure it |
|---|---|
| Ticket emails to people | **Settings → Email Templates** |
| Who the mail is from | **Settings → Mail → Sender details** |
| Reminders, expiry alerts, CSAT, scheduled reports | The scheduler and their own pages; the wording is not editable here |
| Mail from a mailbox into tickets | **Ticketing → Mailboxes** |

| Script | Does | Runs only when |
|---|---|---|
| `cron/mail_queue.php` | Sends queued email | **Enable Cron Job** is on and an SMTP provider is set |
| `cron/ticket_email_parser.php` | Reads mailboxes | **Email-to-ticket parsing** is on |
| `cron/cron.php` | Housekeeping, standing health checks, queue cleanup | **Enable Cron Job** is on |

## Tips and good practice

- Send a test email as soon as SMTP is saved, and watch the Mail queue for failures.
- Publish SPF, DKIM and DMARC before you go live. Most "my mail never arrives" problems start there.
- Give each mailbox a default department only when every stranger really belongs there.
- Check **Ticketing → Mailboxes** after a password or secret change. A client secret that expires silently is the most common cause of a failing Microsoft mailbox.
- When someone says their email never became a ticket, search the sender in the **Email log** first.
- Never remove the reply marker from a template that customers answer.
- List a domain under **Mail domain routing** only for a company you trust to control its own mail; the pair lets any unknown sender at that domain open tickets in that department.
- Leave **Hold the mail under Mail requests when its DKIM or SPF check failed** off unless you can review the held mail every day.

## Related guides

- [Settings Reference](90-settings-reference.md)
- [Ticketing Set-up, Templates and Categories](92-ticketing-setup-templates-and-categories.md)
- [Backups, Updates, Jobs and Server Status](93-backup-update-jobs-and-server.md)
- [Tickets: List and Views](10-tickets-list-and-views.md)
