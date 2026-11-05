# Training: Administration and Odoo

Training has one settings page for everything an administrator decides: which languages courses may use, how big uploads can be, when training counts as due, how kiosks time out and lock, who signs certificates, whether reminders go out, and whether finished training is copied to Odoo. This guide walks through the seven named sections of **Administration → Training**, the smaller read-mostly copy that Training managers get, the Odoo employee links and write-back, and where to find the LMS API that other systems (such as a quality system) use.

| | |
|---|---|
| **Where to find it** | **Administration → Settings → Training** (one page, seven sections; the **Admin › Training** button on **Training → Training settings** opens it). Training managers who are not administrators open **Training → Training settings**. The Odoo connection and employee links live in **Administration → Settings → Integrations → Odoo**. |
| **Who can use it** | Administrators change everything. Someone with **Training** at **Full** who is not an administrator opens **Training → Training settings** and can change the course defaults, the compliance defaults (due-soon window, target percentage, evidence scan size), **Recalculate assignments**, **Capture today's snapshot**, the certificate signatory and the reminder digests. Everything else there is read-only and says to ask an administrator. |
| **Turn it on** | **Administration → Settings → Modules → Show Training (LMS)**. The first card on the page shows **Module status** and links to **Change in Modules**. |

## What it's for

- Set the defaults that new courses and the compliance numbers use.
- Keep kiosks safe: sign-out timers, PIN lockouts and setup-code lifetimes.
- Decide who signs certificates and whether the public check is on.
- Turn on reminders, and the worker that runs them.
- Connect training to Odoo for employee links, PIN sign-in and write-back.

## A quick tour

![The top of Administration, Training with the section navigation bar and the Training module card](images/training-delivery/73-admin-training-top.png)

*Figure 1 — Administration → Settings → Training. (1) The section bar: **General & media**, **Compliance & assignments**, **Employee links (Odoo)**, **Kiosk & sign-in**, **Certificates**, **Reminders & automation**, **Records ledger**.*

**Each section saves on its own.** The section bar is plain links, and a section with unsaved edits is marked. **Open Training** takes you back to the Training menu.

For people who are not administrators, **Training → Training settings** shows the same sections with **Read only** badges on the cards they cannot change:

![The Training settings page that a Training manager sees, with the same sections and an Admin › Training button](images/training-delivery/84-agent-training-settings.png)

*Figure 2 — Training → Training settings. Items marked **Read only** are changed by an administrator.*

## The seven sections

### General & media

![The General and media section with the module status, the course defaults and the media limits](images/training-delivery/74-admin-general-media.png)

*Figure 3 — General & media.*

- **Training module** shows the status and links to **Change in Modules**, and reminds you that Training is visible only to roles granted the Training permission (1 Read, 2 Modify, 3 Full). A suggested role for course authors is Training at Full only.
- **Defaults** (Full may change these): **Languages offered to course authors** (English is always offered; a course publishes Spanish only when its Spanish content is complete), **Default pass mark (%)**, **Default attempts** (0 = unlimited) and **Default attestation text**. They prefill new courses; each course can change them. Save with **Save course defaults**.
- **Media limits** (administrators): **Video upload (MB)** (at most 95 MB; longer videos go on the company YouTube channel as Unlisted), **PDF upload (MB)**, **PDF pages (max)**, **Image upload (MB)**, **Resource file (MB)** (at most 95 MB) and **Media budget (MB)** (total stored training media; uploads beyond it are refused).
- **YouTube Data API key** is optional. With a key, a YouTube video's length and live or embeddable status are read when the link is added. The key is stored encrypted and never shown again.
- **Media storage** shows how much of the budget is used, the projected backup size, and **Unreferenced media**: files older than 7 days that no draft or published version uses can be purged, with a reason written to the training ledger.

### Compliance & assignments

![The Compliance and assignments section with the due-soon window, redo and reopen windows, target, evidence upload size and the maintenance buttons](images/training-delivery/75-admin-compliance.png)

*Figure 4 — Compliance & assignments.*

- **"Due soon" window (days)**: assignments due within this many days show as due soon, and certificates expiring within it show as expiring (30 in the demo).
- **Redo after a voided record (days)**: when a record is voided and nothing else covers the course, the person is due again this many days later (14).
- **Reopen window (days)**: someone who moves back into a rule within this many days gets their old assignment back with its original due date (90).
- **Compliance target (%)**: the target line on the Overview trend and the matrix's top band (95).
- **Evidence scan upload (MB)**: per file, at most 95 MB (20). Scans do not count toward the media budget.
- **Fill hire dates from Odoo for employees created on or after**: leave empty so long-serving staff are not marked as new hires. Only empty hire dates are filled, on the next directory sync.
- **Maintenance**: **Recalculate assignments now** and **Capture today's snapshot**. Recalculation also runs nightly and after every rule, roster or record change. The dashboard trend reads one snapshot per day, and capturing again on the same day replaces that day's numbers.

### Employee links (Odoo)

This section is now a pointer. The Odoo connection, employee links and the nightly directory sync moved to **Integrations → Odoo** because they are about Odoo rather than training. See [Odoo links and write-back](#odoo-links-and-write-back).

![The Employee links (Odoo) section, which now points to Integrations, Odoo](images/training-delivery/80-admin-odoo-links.png)

*Figure 5 — Employee links (Odoo) points to Integrations › Odoo.*

### Kiosk & sign-in

![The Kiosk and sign-in section with session timers, PIN lockouts, device and system caps, setup slips and codes, and the Odoo PIN switch](images/training-delivery/76-admin-kiosk-signin.png)

*Figure 6 — Kiosk & sign-in.*

The same values and defaults are listed in [Kiosks, Devices, PINs and Fleet Links](45-kiosks-devices-pins-and-fleet-links.md#reference). The cards are:

- **Training kiosk**: how many devices are enrolled, and a **Devices & PINs** button. Device cooldowns and the system pause are cleared from Devices & PINs.
- **Sessions**: **Learner idle sign-out** (180 s, allowed 30–3600; a "Still there?" warning shows 30 seconds before), **Trainer idle sign-out** (300 s), **Group check-in idle sign-out** (1200 s), **Learner session limit** (60 min) and **Trainer session limit** (240 min).
- **PIN lockouts**: **Wrong PINs before a soft lock** (5), **First soft lock** (15 minutes, doubling each time) and **Wrong PINs before a hard lock** (10, which needs an agent to unlock).
- **Device and system caps**: wrong-PIN limits across everyone, so one device cannot guess its way through the crew (per device and across all devices in 10 minutes and in 24 hours, different people per device, and name searches per device per minute). Trainer PIN checks are exempt from the device cooldown and the system pause.
- **Setup slips & codes**: **A PIN setup code works for** (7 days) and **A device setup code works for** (3 days).
- **Odoo PIN sign-in**: **Employees sign in with their Odoo (time clock) PIN**, off by default. Turn it on only after Odoo points at production, the employee-link check is clean and PIN sources are refreshed. While it is off, everyone uses a training PIN from a printed slip, and trainers always use a training PIN.

Save with **Save kiosk settings**.

### Certificates

![The Certificates section with the signatory, the signature image, a sample certificate preview and the public check switch](images/training-delivery/77-admin-certificates.png)

*Figure 7 — Certificates.*

- **Certificate signatory**: **Signatory name** and **Signatory title** are printed under the signature line of certificate PDFs. Leave both empty for a blank "Authorized signature" line. Save with **Save signatory**.
- **Signature image**: upload a PNG or JPEG, at most 2 MB and 2400 × 1200 pixels. A transparent PNG looks best; it is resized to fit 1200 × 400.
- **Preview**: **Download sample certificate** (and **Muestra en español**) makes a certificate marked SAMPLE and without a QR code.
- **Public certificate check**: **Answer certificate checks (the QR code on certificates)**. Anyone who scans the QR code sees the name, course, dates, number and whether the certificate is current, nothing else. When the check is off, every printed QR code shows "Not available". Checks are limited to 240 a minute overall and 20 a minute per visitor.

### Reminders & automation

![The Reminders and automation section with reminder digests, external video checks, the Odoo write-back status and the automation worker](images/training-delivery/78-admin-reminders-automation.png)

*Figure 8 — Reminders & automation.*

- **Reminder digests**: one in-app notification a day for people with Training access (the bell, and the phone app if they allow it). **Send daily Training digests**, **Send on** (days of the week) and **Tell Training managers about people overdue more than (days)**. **Preview today's digests** shows what would go out. No email is sent. See [Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md#reminders).
- **External video checks**: every day the YouTube and Vimeo videos in published courses are checked. When a video is private, deleted, has embedding turned off or (Vimeo) changed length on two checks at least an hour apart, the course's responsible person and Training managers get one notification. The check never changes a course or blocks publishing. On from the start.
- **Odoo write-back**: see below.
- **Automation worker**: a scheduled script sends the reminders, runs the video checks and copies records to Odoo, every 10 minutes for Odoo and once a day at 5:40 for the rest. It never sends email. If it has never run, the page says so and shows the schedule line to install on the server (**Schedule for the server (ops)**). Until it runs, no reminders are sent and nothing is copied to Odoo. See [Backup, Update, Jobs and Server](93-backup-update-jobs-and-server.md).

### Records ledger

![The Records ledger section with the chain head, the last check and the Verify now button](images/training-delivery/79-admin-records-ledger.png)

*Figure 9 — Records ledger.*

Every stored file, published version, archive action, record and certificate is written to a hash-chained ledger. **Verify now** re-computes the hashes (a shallow check that stops after 60 seconds); a deep check with file hashing runs nightly, on Sundays. The head is also written into every backup's `version.txt`. A problem alerts every administrator. Separately, the kiosk cron job (`cron/training_kiosk_cron.php`) expires temporary devices within 10 minutes.

## Odoo links and write-back

Training can use Odoo, the open-source business suite, in four ways. All of them are optional, and none of them was tested against a live Odoo for this guide. **UNVERIFIED LIVE**: the screens below show example data for a fictional Odoo address, not a live connection.

| What | Where | What it does |
|---|---|---|
| **Employee links** | **Integrations → Odoo** and **Training → People → Odoo links** | Links each person on the roster to an Odoo employee, checks the links, and fills job position, work location and optionally hire date. |
| **Odoo PIN sign-in** | **Kiosk & sign-in** | Lets people sign in at a kiosk with their Odoo time-clock PIN, only while their link is healthy. Off by default. |
| **Write-back** | **Reminders & automation → Odoo write-back** | Copies each finished record to the employee in Odoo as a résumé line, a certification skill, an internal HR note or a badge. |
| **Rule conditions** | **Rules → Add condition** | **Job position** and **Work location** conditions come from Odoo. |

### The Odoo connection and employee links

The connection itself (base URL, database, user, API key, protocol) is set on **Integrations → Odoo** and described in [Directory, Entra, Intune and Odoo](102-directory-entra-intune-and-odoo.md). Its **Employee links** card shows the Odoo employee links, the checks that keep them right and the **Nightly Odoo directory sync**.

![The Odoo tab of Integrations with the connection form, sign-in settings, field mapping and employee links](images/training-delivery/83-integrations-odoo.png)

*Figure 10 — Administration → Settings → Integrations → Odoo. Example data, not a live connection.*

Training's own side is **Training → People → Odoo links**. It lists people whose link needs review and why:

![The Odoo links tab on Training People, with a legend of the link states](images/training-delivery/85-people-odoo-links.png)

*Figure 11 — Training → People → Odoo links. **Manage links** opens the admin card.*

| State | Meaning |
|---|---|
| **Linked** | The Odoo employee still matches this person. |
| **Name differs** | The name in Odoo no longer matches the name that was linked. The employee may have been reused for someone else. |
| **Not found in Odoo** | The linked employee was not in the last directory sync. It may have been deleted in Odoo. |
| **Points at another employee** | The link now points at a different Odoo employee than before. |
| **Not checked yet** | The link has not been checked since it was created. |

The kiosk will only let someone sign in with their Odoo PIN while their link is healthy. On **Devices & PINs → People & PINs**, a person with a blocked link shows **Blocked**, and **Unblock Odoo link** (Training kiosk Modify) confirms a link is correct again, with a reason. **Refresh PIN sources** (shown when Odoo PIN sign-in is on) re-reads which PIN source each person uses.

### Write-back to Odoo

![The Odoo write-back card with status, sent-as targets, the outbox and the Send to Odoo table of courses and achievements](images/training-delivery/81-admin-odoo-writeback.png)

*Figure 12 — Odoo write-back. Off until you switch it on.*

The card shows the **Odoo** target (host, database, protocol, **Production** or **STAGING**), **Status** (**Off**, **Sending** or **Paused**), **Sent as**, **Last run** and the **Outbox** counts: pending, held, done, failed, dead, skipped. **Check Odoo (read-only)** reads what that Odoo offers (résumé line types, certification skills, HR notes, badges) and writes nothing. After a check, you choose **Send each training record to Odoo as** any combination of:

- **Résumé line** (with the **Résumé line type for training records** and, optionally, for achievements),
- **Certification skill** (choose the certification type and level once, then map each course to an Odoo skill),
- **HR note (internal)**,
- **Badge**, for achievements only, never courses.

Each target is sent, retried and revoked on its own, and a record is never sent twice to the same place. **Send records recorded on or after** limits the first run, **Send achievements** switches achievements on, and **Odoo key expires on** warns administrators 14 days before. Nothing is ever deleted in Odoo: a voided record's résumé line gets an end date and "(revoked)", its certification an end date, and its HR note a short follow-up note. RivetIT stays the record of truth. Employee links must have been checked before write-back can be turned on against a production Odoo.

The **Send to Odoo** table lists every course and achievement. Every training course is sent unless you turn it off; achievements are sent only when you turn them on. Acknowledgment documents are never sent. A course's own **Certification** card (Training Full) has the per-course switch "Send this course to Odoo as a certification"; see [Courses and Content](41-courses-and-content.md).

![The Send to Odoo table opened to show the courses and their toggles](images/training-delivery/82-admin-odoo-send.png)

*Figure 13 — **Send to Odoo**: one row per course and achievement.*

## LMS API for other systems

Another system, such as a quality management system, can read courses, assignments, completions and evidence, and create assignments, through the LMS part of the REST API. Access is by an **API key** created under **Administration → API Keys** (a client id and a secret shown once, with scopes ticked for it), exchanged for a short-lived token at `/api/v1/oauth/token`. The LMS scopes are `lms:read`, `lms:assign`, `lms:completions:read` and `lms:evidence:read`. A user token is not accepted on the LMS routes. The endpoints (`/lms/courses`, `/lms/assignments`, `/lms/completions` and more) are described in the API reference at **Administration → API Docs** and in [API Getting Started](110-api-getting-started.md) and [API Reference Guide](111-api-reference-guide.md). **UNVERIFIED LIVE**: no quality system was connected for this guide.

## Reference

| Section | Anchor | Who may change it |
|---|---|---|
| General & media | `#general` | Defaults: Training Full. Media limits and YouTube key: administrators. |
| Compliance & assignments | `#compliance` | Defaults and maintenance buttons: Training Full. |
| Employee links (Odoo) | `#odoo` | Pointer to Integrations › Odoo. |
| Kiosk & sign-in | `#kiosk` | Administrators. |
| Certificates | `#certificates` | Signatory and signature: Training Full. Public check switch: administrators. |
| Reminders & automation | `#automation` | Digests: Training Full. Video checks and Odoo write-back: administrators. |
| Records ledger | `#ledger` | Administrators (verify). |

## Tips and good practice

- Leave the kiosk defaults alone for a pilot. They are tuned for shop floors.
- Install the worker schedule before relying on reminders or Odoo write-back. The page tells you when it has never run.
- Set the certificate signatory and upload a signature before issuing certificates people will print.
- Do not change the server's settings key: every training PIN, setup code and slip is derived from it, and old QR codes would stop verifying.
- Check Odoo links with **Check now** before turning on Odoo PIN sign-in or write-back on a production Odoo.

## Related guides

- [Training: Kiosks, Devices, PINs and Fleet Links](45-kiosks-devices-pins-and-fleet-links.md)
- [Training: Records, Sessions, Certificates and Reports](44-records-sessions-certificates-and-reports.md)
- [Training: Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md)
- [Directory, Entra, Intune and Odoo](102-directory-entra-intune-and-odoo.md)
- [API Getting Started](110-api-getting-started.md)
