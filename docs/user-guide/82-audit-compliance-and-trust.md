# Administration: Audit, Compliance and Trust

RivetIT keeps two records of what happened and offers tools to help you prepare for a security assessment. The **Audit log** is the plain activity log. The **Audit trail** is a tamper-evident record of the events that matter most for security. **Compliance** sets how long records are kept, **Compliance status** scores your installation against common security frameworks and keeps a checklist for the things software cannot see, **Compliance framework** lets you choose or write the requirements that are enforced, and **Security and trust** is the page that says, in careful words, what RivetIT does and does not claim.

| | |
|---|---|
| **Where to find it** | **Administration → Maintenance → Activity & diagnostics**: **Audit log** and **Audit trail**. **Administration → Settings → Access & communication**: **Compliance**, **Compliance status**, **Compliance framework** (`/admin/compliance_framework.php`) and **Security and trust** (`/admin/security_trust.php`); the last two got their own tiles in 26.10.84, and Ctrl+K still finds them. The public copy of the trust page is at `/trust.php`. |
| **Who can use it** | Administrators only. No Read / Modify / Full level applies. |
| **Turn it on** | Nothing to switch on. Audit recording is always on and cannot be switched off. Compliance status and frameworks need the database update to have run (**Administration → Update**). |

## What it's for

- **Find out who did what**: sign-ins (successful, failed, blocked), changes to users, roles, settings, credentials, training and more.
- **Prove the record was not altered**: the audit trail carries a hash chain, checked every night.
- **Keep records as long as a standard expects**: choose a preset such as ISO/IEC 27001 and RivetIT will not delete records sooner than it says.
- **Prepare for an assessment**: a live score per framework, a manual checklist with sign-offs, monthly snapshots and a printable report.
- **Say only what is true**: a published, self-assessed security statement with its known gaps.

New in this release (26.10): the whole **Audit trail**, **Compliance** presets, **Compliance status**, **Compliance framework**, the restore-test record and **Security and trust**. A log retention of 0 now means "keep forever".

None of these pages is a certification or an audit opinion. Compliance scores measure how many listed controls RivetIT can find evidence for, nothing more, and control references are indicative: confirm them against the current text of each standard.

## A quick tour

### The audit log

![The Audit Logs page searched for Failed with the search box, department filter, funnel button and a sortable heading marked 1 to 4](images/admin-accounts/21-audit-log.png)

*Figure 1 — **Audit Logs**, searched for "Failed". (1) Search. (2) The filters, starting with **All Departments**; **All Users**, **All Types** and **All Actions** follow. (3) The funnel opens the date range (default **All time**). (4) Select a heading to sort.*

### The audit trail

![The Audit trail page filtered to the user group, with Export CSV, the Integrity and copies panel, the event group chips, the Who filter and an event badge marked 1 to 5](images/admin-accounts/22-audit-trail.png)

*Figure 2 — The **Audit trail**. (1) **Export CSV**. (2) **Integrity and copies**. (3) Event group chips with counts. (4) **Who**. (5) The event name.*

### Compliance status

![The Compliance status page with Printable report, Save snapshot and two framework score cards marked 1 to 4](images/admin-accounts/25-compliance-status.png)

*Figure 3 — **Compliance status**. (1) **Printable report**. (2) **Save snapshot**. (3) The **All frameworks** score. (4) One score card per framework; select a card to filter the page to that framework.*

## Common tasks

### Search the audit log

The audit log records who did what: sign-ins, and changes to users, roles, API keys, settings, tickets, credentials, training and more. Each entry has a **Timestamp**, **User**, **Department**, **Type** (the area), **Action**, **Description**, **IP Address** and **User Agent** (system and browser).

1. Open **Administration → Maintenance → Audit log**.
2. Type a word in the search box and press Enter. It matches type, action, description, address, browser, user and department.
3. Narrow with **All Departments**, **All Users**, **All Types** and **All Actions**; select the funnel to pick a **Date range**; select a column heading to sort.

Useful searches: a person's name, an address with repeated failed sign-ins, `Failed` or `Blocked`, `Credential` for who viewed or exported credentials, `API` for integration problems. A **Failed login attempt using …** entry has no user, because nobody was signed in. Entries older than **Log retention** disappear. The audit log is read-only.

New in 26.10.84 to 26.10.91: an address blocked after repeated failed sign-ins is written to the log, and so is every refused sign-off step: a client approval answered by someone other than its recipient, or by the person who asked, or after the recipient's e-mail or flags changed; and an attempt to ask a client approval, edit approver contacts or set a portal login without level 3 (the entry ends with "(refused)"). Search for `refused`. Script execution (requests, approvals, refusals, suspensions and outcomes) has its own **Execution audit** page under Managed devices, described in the [RMM guide](52-rmm-policies-scripts-schedules-and-checks.md).

### Review the audit trail

The trail records the same kinds of events in a structured form: sign-ins (`auth.…`), settings and user changes, credential reveals, encryption key changes, automation runs and compliance actions. Entries are only ever added; old ones are removed by the retention period (see "Choose how long records are kept").

1. Open **Administration → Maintenance → Audit trail**.
2. Select a group chip (**auth**, **settings**, **user**, **training** and so on; the number is how many events it holds) or use **Search**, **Event**, **Who**, **From** and **To**, then **Filter**. **Reset** clears them.
3. Select **details** on a row to see the structured data behind it, such as which role a person moved from and to.
4. Select **Export CSV** to download the filtered events (the export itself is recorded in the trail). Cells that could be read as spreadsheet formulas are neutralised.

Events are shown 50 to a page, newest first, with **Newer** and **Older** buttons. Failed and blocked events are red, deletions and credential reveals amber.

### Check that the trail has not been altered

**Integrity and copies** shows a badge: **Intact**, **BROKEN**, **Nothing sealed yet**, **Key changed**, **Key missing** or **Not checked yet**.

![The Integrity and copies panel with the badge, Verify now, the JSON-lines file box and the syslog switch marked 1 to 4](images/admin-accounts/23-audit-integrity.png)

*Figure 4 — **Integrity and copies**. (1) The result of the last check. (2) **Verify now**. (3) **JSON-lines file**. (4) The syslog switch.*

Every entry carries a hash of itself and of the entry before it, keyed from the settings key when there is one. A nightly check raises an alert when an entry was edited, removed or reordered; **Verify now** runs it on demand and reports how many entries were checked. The panel opens by itself when something is wrong.

To keep a second copy outside the database, enter an absolute path in **JSON-lines file (empty = off)** and/or switch on **Also send each entry to syslog (facility auth, tag rivetit-audit)**, then **Save**. Both are off by default. The directory must exist, be writable by the web server user and sit outside the application folder; the page tells you if it does not qualify.

### Choose how long records are kept

1. Open **Administration → Settings → Compliance**.
2. Choose a **Preset**: **No preset** or one of **ISO/IEC 27001**, **SOC 2**, **PCI DSS** (each a minimum of 365 days), **HIPAA** (2190 days) and **NIST 800-171 / CMMC** (365 days). A preset is a minimum: nothing is deleted sooner than it says.
3. Set **Audit trail retention** (days) and **Activity log retention** (days). **0 keeps records forever**. For the audit trail, 1 to 89 is raised to 90, the security baseline's floor. Activity log retention is the same setting as **Security → Log retention**; it covers the activity, app and sign-in logs, the webhook delivery log and finished background jobs.
4. Select **Save**.

![The Compliance page with the preset, the two retention fields and the In effect now table marked 1 to 4](images/admin-accounts/24-compliance-retention.png)

*Figure 5 — **Compliance**. (1) **Preset**. (2) **Audit trail retention**. (3) **Activity log retention**. (4) **In effect now**: the retention that is really enforced, with a yellow note when the preset raised your number.*

The **In effect now** table also shows how many audit records exist and the oldest and newest. Older records are removed by the scheduled cleanup. A preset helps you meet a retention requirement; it does not make an organisation compliant on its own, and the figures are common starting points, not legal advice.

### Read the compliance status

Each framework card shows a score and how many checks pass, need attention or fail, and how many manual reviews are current. The score is the share of listed controls with evidence (a pass counts 1, "needs attention" 0.5). Select a card to filter the page to that framework; the page covers **ISO/IEC 27001:2022**, **SOC 2**, **PCI DSS v4.0**, the **HIPAA Security Rule** and **NIST SP 800-171 Rev 2 / CMMC Level 2**.

![The Automatic checks table with the result badge, the finding and the controls column marked 1 to 3](images/admin-accounts/26-compliance-checks.png)

*Figure 6 — **Automatic checks**. (1) The result: **Pass**, **Needs attention**, **Fail** or **Not applicable**. (2) The finding, with detail and a **Fix this →** link to the page where the problem is solved. (3) The framework controls the check supports.*

- **Automatic checks** look at the installation: audit recording, retention against the chosen standard, MFA coverage, administrator count, session limits, HTTPS, the vault key, backups (recent, encrypted, off-site), restore tests, credential rotation, dormant accounts, schema version, required training and audit retention.
- **Who is responsible**: if a managed service provider looks after a section, choose them (from **Vendors**) for that section or for a single item. Everything unassigned is **Internal IT**. The choice shows next to each item and in exports and snapshots.
- **Manual checklist**: things a person must do and sign off, for example a user access review, a risk assessment, a backup restore test, a supplier review and security awareness training. Each item has a review interval (for example every 90 or 365 days) and a state: **Current**, **Due soon**, **Overdue** or **Never reviewed**.

To record a review: select **Record review** on the item, then fill in **Reviewed by**, **Reviewed on**, optionally **Next due** and a **Note / evidence** (a link or where the document lives), and select **Save**.

![The Record review form open under a checklist item with Reviewed by, Reviewed on, Next due and Note marked 1 to 4](images/admin-accounts/27-compliance-review.png)

*Figure 7 — Recording a review. (1) **Reviewed by**. (2) **Reviewed on** (not in the future). (3) **Next due** (optional). (4) **Note / evidence**.*

**Snapshots** freeze the results so you can show how your position changed. One is saved automatically each month; **Save snapshot** adds one, and each has **Report** (printable) and **CSV**. Snapshots are kept and never deleted by retention. **Download CSV** at the top exports the live results.

**Shared on the portal**: choose **Share** on a snapshot, optionally add a message, and **Publish this snapshot**. Portal users then see a reduced view under **Security** in the portal menu: framework scores, the title and result of each check, and the status and last-review date of each checklist item. Details, counts, account names, reviewer names and notes are never shared. The published snapshot does not update on its own; **Stop sharing** withdraws it.

### Choose or write a compliance framework

A framework is a list of requirements: retention minimums per kind of data, backup age, off-site copy, encryption and restore tests. Nothing changes until you select one. Open **Compliance framework** from its tile on the Settings hub (or with Ctrl+K, or at `/admin/compliance_framework.php`); the page has a **Compliance status** button to go back.

![The Compliance framework page with the Selected framework list, Select, and the retention minimums panel marked 1 to 3](images/admin-accounts/28-compliance-framework.png)

*Figure 8 — **Compliance framework**. (1) **Selected framework**. (2) **Select**. (3) **Retention minimums enforced now**.*

1. Choose a framework in **Selected framework** (five are built in) and select **Select**. **None** clears the choice.
2. Its **Requirements and results** appear, with the checks it asks for. Its retention minimums are enforced in the audit-trail cleanup and in the endpoint agent's log settings: a setting below the minimum is refused or raised to it.
3. To adapt one, use **Copy a framework** (a new key of 3 to 48 lower-case letters, digits and underscores, and a name), then **Edit** the copy: add requirement rows (type, data class, days or hours, note) and **Save as new version**. **Version history** lets you **Restore this version**. Built-in frameworks cannot be edited. **Archive** hides a custom framework; **Delete** works only for one that was never selected.
4. **Export** downloads a framework as JSON; **Import a framework** accepts such a file (64 KiB at most), optionally under another key or as a new version.
5. **Restore tests**: restoring a backup and checking it is the evidence behind "restore tested within N days". The scheduled restore drill records itself; use the form to record one you ran by hand: when, who, which stores, result, duration and a note.

Selecting a framework, creating, editing and importing are written to the audit trail.

### Read the Security and trust page

**Security and trust** is the administrator copy of the public page at `/trust.php`, with the per-control detail and notes added. The public page needs no sign-in and no database.

![The Security and trust page with the Public page button marked 1](images/admin-accounts/29-security-and-trust.png)

*Figure 9 — **Security and trust** in Administration. (1) **Public page** opens the copy anyone can read.*

![The public Security and trust page](images/admin-accounts/30-trust-public.png)

*Figure 10 — The public page (`/trust.php`): the same statements without the administrator detail.*

The page has fixed sections: **What we say**, **Controls and status**, **Known gaps**, **Independent review** and **Reporting a vulnerability**. Its claims are copied from an approved list; the counts of controls that are enforced, partial or a gap are read from the product's baseline file when the page is shown, not typed by hand. In this release the edition baseline reads 3 enforced, 15 partial and 2 gap. It says plainly that it is a self-assessment, not a certificate, and that no independent review has been done yet. Link to it when a customer asks about security, and do not describe RivetIT as "SOC 2 compliant", "ISO 27001 certified" or "HIPAA compliant": the page itself forbids those phrases.

## Reference

### Audit log and audit trail compared

| | Audit log | Audit trail |
|---|---|---|
| Where | **Maintenance → Audit log** | **Maintenance → Audit trail** |
| Holds | Plain activity log: who did what, with address and browser | Structured events with a hash chain: sign-ins, settings and user changes, credential reveals, key changes, automation runs, compliance actions |
| Search | Text, department, user, type, action, date range, sort | Text, event group, person, from and to dates |
| Export | No | **Export CSV** |
| Tamper check | No | Nightly hash chain and **Verify now** |
| Retention | **Security → Log retention** (0 = forever) | **Compliance → Audit trail retention** (0 = forever, minimum 90 when set) |

### Retention presets

| Preset | Minimum |
|---|---|
| **No preset** | None |
| **ISO/IEC 27001**, **SOC 2**, **PCI DSS**, **NIST 800-171 / CMMC** | 365 days |
| **HIPAA** | 2190 days (6 years) |

### Compliance result words

| Word | Meaning |
|---|---|
| **Pass** | Evidence found. |
| **Needs attention** | Partly met; counts half in the score. |
| **Fail** | Not met. |
| **Not applicable** | The check does not apply (for example no API keys exist). |
| **Current** / **Due soon** / **Overdue** / **Never reviewed** | State of a manual checklist item against its interval. |

## Tips and good practice

- Choose a preset that matches the longest retention your customers or insurer expect, then raise (never lower) the numbers.
- Look at **Integrity and copies** after any restore or database move; a **Key changed** or **Key missing** badge means the settings key is not the one that sealed the chain.
- Record manual reviews as you do them, with a link to the evidence, so the checklist is an honest list rather than a wish list.
- Take a snapshot before and after you fix a batch of **Fail** results, and keep the printable report for your auditor.
- Share on the portal only after reading the snapshot: it does not update itself.
- Export the audit trail before shortening any retention setting.

## Related guides

- [Users, roles and department logins](80-users-roles-and-department-logins.md)
- [Sign-in security and single sign-on](81-sign-in-security-and-single-sign-on.md), for log retention under **Security**, the sign-in policy and the encryption keys.
- [Backups, updates, jobs and server](93-backup-update-jobs-and-server.md), for the backup and restore-drill facts the compliance checks read.
- [Training overview](40-training-overview-and-permissions.md), for the required-training check.
