# Training: Records, Sessions, Certificates and Reports

A training **record** is the permanent proof that someone finished a course: who, which course and version, when, how it was proven and, for training courses, a certificate anyone can check. This guide covers the **Overview**, the records log and the evidence behind each record, classroom **sessions**, a person's **transcript**, certificates and the public certificate check, and the **Reports** you hand to auditors and department heads.

| | |
|---|---|
| **Where to find it** | Sidebar → **Training** → **Overview**, **Records & sessions** (tabs **Records** and **Sessions**), **Reports**, and a person's transcript (from a record, **Training → People**, or a name link). Public certificate check: `/verify/` (no sign-in). |
| **Who can use it** | Permission **Training**. **Read** (1): see records, sessions, transcripts, reports and certificates. **Modify** (2): also record external cards and paper records, record practical evaluations, and create, finalize and cancel sessions. **Full** (3): also **Void…** a record and manage trainers. Read and Modify only see people in the departments ticked on the user's **Access** tab; Full and administrators see every department. |
| **Turn it on** | **Administration → Settings → Modules → Show Training (LMS)**. The certificate signatory and the public-check switch are under **Administration → Settings → Training → Certificates** (see [Training administration and Odoo](47-training-administration-and-odoo.md)). |

## What it's for

- **Keep records that cannot be edited afterwards.** Every completion has a record number such as `LMS-2026-000028`, a note of how it was proven, and a hash-checked ledger entry.
- **Show the evidence**: lesson times, quiz answers, signatures, the device used.
- **Record what happened off the kiosk**: an outside card, a paper acknowledgment, a classroom session, a hands-on evaluation.
- **Report** compliance by department and course, and print or export it for an audit.

Assigning the work in the first place is covered in [Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md); how learners take courses in [The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md).

## A quick tour

### The Overview

![The Training overview with filters, an overdue banner, five tiles, the compliance trend and the Overdue by age card](images/training-delivery/19-overview.png)

*Figure 1 — Training → Overview.*

1. **Compliance** is the share of required person-and-course pairs that are current (the Reports matrix header gives the counts, for example "26 of 55 current"), with a small trend line and the change against three months ago. Waived pairs are left out. The target is set under **Administration → Settings → Training → Compliance & assignments** (default 95%).
2. **Overdue** counts overdue assignments and the people behind them. The red banner above the tiles has a **Work the overdue list** button that opens the Assignments list on **Overdue**.
3. **Expiring in 30 days** counts records about to expire and says how many renewals are already assigned.
4. **Compliance trend** draws one point per month at month end against the target line. Below it: **Gap to target**, **Change in N months** (N follows the Period filter: 3, 6 or 12), **Strongest department** and **Needs the most help**.

The other tiles are **Completions this month** (against last month) and **Average score** (with the pass mark). **Overdue by age** groups overdue assignments into 1–7, 8–30, 31–60 and 60+ days, names the longest overdue and links to **Open overdue report**.

The filters at the top narrow everything by **Department**, **Course** and **Period** (last 3, 6 or 12 months). **Export CSV** and **Print** are at the top right. The line under the title says how many people are on the roster and when assignments were last recalculated.

![The lower half of the Overview with the department by course matrix, Expiring soon and Recent completions](images/training-delivery/20-overview-lower.png)

*Figure 2 — Lower on the Overview: the department by course matrix, **Expiring soon** (tabs for 30, 60 and 90 days) and **Recent completions**.*

The compliance trend fills in from nightly snapshots. A new install shows "The trend starts after the first nightly snapshot" until there is something to draw, and the page says when history starts. In the demo the older months are example data.

### The records log

![The records log with call-outs on search, method, evidence, Record external card and CSV](images/training-delivery/21-records-list.png)

*Figure 3 — Training → Records & sessions → Records.*

1. Search by name or record number.
2. Filter by **method**: online course, instructor-led, blended, practical evaluation, external card or paper record.
3. Filter by **evidence** strength, A to E (see the [reference](#evidence-strength)).
4. **Record external card or paper record** (Modify). The arrow beside it adds **Record practical evaluation** and **New session**.
5. **CSV** exports the filtered list.

Other filters: course, department, **Include voided**, and a date range (**From**, **to**). The table shows **Record #**, **Person**, **Course** (with version), **How it was proven** (the letter and bars, then the method), **Completed** (with score), **Expires** and the **Certificate** status. Voided rows are struck through but stay on file.

![The menu beside the Record external card button, offering Record practical evaluation and New session](images/training-delivery/25-record-menu.png)

*Figure 4 — The arrow beside the main button.*

## Common tasks

### Look at one record and its evidence

Click a record number to open the record page.

![A record page with who, course, version, method, evidence, score, a Details panel and the Kiosk evidence card](images/training-delivery/22-record-evidence.png)

*Figure 5 — One record. **Details** shows **Hash verified**, the verification link and the ledger events; **Kiosk evidence** is below.*

The top shows the person, the **Valid** badge, the evidence letter, **Open certificate**, **PDF (English)**, **PDF en español** and **Void…** (Full). The facts row lists **Record number**, **Course**, **Version**, **Method**, **Evidence**, **Completed on**, **Trained on**, **Expires**, **Score**, **Attempts**, **Time spent**, **Language**, **Recorded**, **Name on the record** and the closed **Assignment**.

Open **Details** for **Hash verified** (the stored record still matches its fingerprint), the verification link that is also printed as the QR code, and the **Ledger events** in order (record added, certificate issued, completed).

A record that came from a kiosk or portal run has the extra **Kiosk evidence (run #N)** card:

![The Kiosk evidence card with the lessons and time credited, one quiz attempt opened to its questions and answers, and the finger signature](images/training-delivery/23-kiosk-evidence.png)

*Figure 6 — Kiosk evidence for a record made at the kiosk.*

- When the run started, the language, when it was signed off and how (here "self pin signature, local PIN").
- The training device it ran on (a course started from the Department Portal shows **Portal:** and the person's name).
- One row per lesson with **Time credited** against the time required, and when it was completed. The server counts reading time, so a lesson cannot be finished in seconds.
- Each quiz or exam attempt opens to **Question**, **Choices shown**, **Chosen** and **Result** (Correct or Wrong). A critical question is flagged, and a quick check inside a lesson is labelled **Quick check**. An attempt answered suspiciously fast is marked "answered very fast", and one that ran out of time "timed out".
- The finger signature, with who signed and when.

Records entered by the office, such as external cards, have no run and no such card.

### Record something that happened outside the kiosk

Use **Record external card or paper record** (Modify) for outside training cards, records from before the system, and paper acknowledgments of a document.

1. Choose the **Person** and the **Course**.
2. Pick **Kind of record**: **External card** (an outside certificate; **Issued by** is required, **Card number** is optional) or **Paper record**.
3. Fill the dates. **Issue date** is required, **Trained on** is optional, and **Expires** is optional (otherwise the course's own validity applies).
4. Attach a **Scan of the card or record** (PDF, JPEG or PNG; the upload limit is set under **Administration → Training → Compliance & assignments**), or tick **No scan available** and say why.
5. Add **Notes** if you like, then click **Save record**.

![The Record external card or paper record side sheet](images/training-delivery/24-record-external-form.png)

*Figure 7 — Record external card or paper record. Records cannot be edited after saving; a wrong one is voided.*

This does not email anyone. If the person had an open assignment for the course, it closes as **Completed**. An external card prints as a "Training record" marked **External card recorded**, never "certifies".

### Record a practical evaluation

**Record practical evaluation** (Modify) is for a hands-on check done outside the kiosk, for example a forklift driving test. Choose the **Person evaluated**, a **Course** that has a practical, the **Evaluator**, the **Date** and the **Equipment** used, load the course's **Checklist**, mark the **Result** (**Pass** or **Fail**), attach the **Scan of the signed checklist** (required: the signed checklist is the evidence for this record), add **Notes** and click **Save evaluation**.

![The Record practical evaluation side sheet](images/training-delivery/27-practical-evaluation-form.png)

*Figure 8 — Record practical evaluation.*

Trainers can also run evaluations on a device; see [The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md#trainers-and-hands-on-evaluations).

### Void a record

On the record page, **Void…** (Full) asks for a reason. A voided record shows who voided it, when and why. It stays visible, its certificate stops verifying (the public page says **Revoked**), and the person gets a new assignment after the redo period set under **Compliance & assignments**. Voiding cannot be undone. Do not void a record to fix a typo in someone's name.

### Sessions

The **Sessions** tab records a classroom or hands-on class: date, trainer, who attended, whether each person signed the sheet, and, for courses with a practical, who passed it. Finalizing a session issues records for the people who have completed every part of the course. Anyone still missing the online part is shown as **No record yet: Needs the online part** and gets the record when they finish on the kiosk.

![The Sessions tab listing a finalized forklift practical session](images/training-delivery/28-sessions-list.png)

*Figure 9 — Records & sessions → Sessions, with the evidence-strength key underneath. Buttons: **All**, **Open**, **Finalized**, **Cancelled**.*

To record one, use **New session** from the arrow beside the main button.

![The New session page with course, date, trainer, attendance, signed sheet and Finish panel](images/training-delivery/26-new-session.png)

*Figure 10 — New session. Nothing is saved until you click **Save draft** or **Finalize**.*

1. Choose the **Course** (classroom or hands-on courses are listed first, **Other courses** after), the date **Held on**, an optional **Start time** and **Length (minutes)**.
2. Pick the **Trainer**, or **Outside instructor (type a name)…**, and the **Department**.
3. Add **Location**, **Topic** and **Notes** if useful.
4. Under **Attendance**, add people by name or **Add everyone in** a department, then mark each **Present**, **Left early** or **Did not attend**, whether they **Signed the sheet**, and the practical result where the course has one.
5. Attach the **Scan of the signed sign-in sheet**. It is recommended, and required when the session is entered more than a day late.
6. Tick **I witnessed this session, or transcribed it from the attached sheet.** and click **Finalize**. **Save draft** keeps it open.

![A finalized session with its details, a lock badge and per-person attendance and record status](images/training-delivery/29-session-detail.png)

*Figure 11 — A finalized session. It is locked; a wrong one is cancelled with a reason, and no records are issued from a cancelled session.*

### Look up one person

Open a person's **transcript** from a record, from **Training → People**, or from a name link.

![A transcript for one employee with qualifications, scores, expiry dates, record numbers and an evidence-strength key](images/training-delivery/30-transcript.png)

*Figure 12 — A transcript.*

The header shows the person, department, whether they are **compliant**, employee number and hire date. **Print transcript**, **Download PDF** and **Assign training** (Modify) are on the page. The summary tiles count **Valid qualifications**, **Expiring in 60 days**, **Open assignments**, **Training hours** for the year, **Last trained** and **Supervisor**. The tabs are **Qualifications**, **Assignments**, **History** and **Achievements**.

## Certificates

Every finished training course gets a certificate. Documents that people sign get an acknowledgment record with no certificate and no QR code. The **Open certificate** page is a US Letter landscape sheet. Use **Print**, **PDF (English)** or **PDF en español**.

![The printable certificate with a QR code and record number](images/training-delivery/31-certificate.png)

*Figure 13 — A certificate: name, course, score, version, issue date, expiry and a **Scan to verify** QR code.*

Its status can be **Valid**, **Expiring soon**, **Expired**, replaced by a newer version of the course, or **Revoked** if the record was voided. The signatory name, title and signature image are set under **Certificates** in **Administration → Settings → Training**; **Download sample certificate** there previews them.

Employees open their own certificates on the kiosk (**My certificates**), where the sheet opens in the same tab so nothing is left on a shared device. Agents open one from the record page, a transcript, or the **Open certificate** button after saving an external record.

### The public certificate check

The QR code opens `/verify/?t=<code>`. No sign-in is needed.

![The public check page answering Valid with the name, course, dates and certificate number](images/training-delivery/32-verify-valid.png)

*Figure 14 — A valid certificate. Only the name, course, issue and expiry dates and certificate number are shown.*

![The public check page answering Not found for an unknown code](images/training-delivery/33-verify-not-found.png)

*Figure 15 — An unknown or incomplete code answers **Not found**.*

The page answers **Valid**, **Expiring soon**, **Expired**, **Revoked**, **Not found**, **Try again shortly** (too many checks) or **Not available** (checks switched off). It has an **Español** link. Checks are limited to 240 a minute overall and 20 a minute per visitor. An administrator can switch the check off under **Certificates**; every printed QR code then shows "Not available". 

**What the page protects.** It is public on purpose, so it is built to give away as little as possible. It needs no sign-in, starts no session, sets no cookie and runs no JavaScript. It shows only the name, course, issue date, expiry date, certificate number, an "External card recorded" tag where it applies, and the status. A revoked certificate shows no expiry date. The code is 24 characters and cannot be guessed; only its hash is stored. An unknown or cut-off code answers **Not found** without looking anything up. If a stored record no longer matches its fingerprint, the page answers **Not available** and each administrator gets one notification a day.

**Limits.** 240 checks a minute for everyone together and 20 a minute per visitor (an IPv6 visitor is counted by its /64 network); over the limit the page answers **Try again shortly** with a wait time. The counters are files in the server's temporary folder, not Redis, and if the folder cannot be used the limit is skipped and an error log line is written. **Expiring soon** uses the **"Due soon" window (days)**, default 30. Only certificates for training courses have a code.

**The key.** The code is derived from the server's settings key. After that key is rotated, QR codes already printed still verify, but a reprint cannot rebuild the code, so it has no QR code. Do not change the key casually for that reason and others (see [Encryption keys and the vault](concepts/05-encryption-keys-and-the-vault.md)).

For the flow in detail, see [Training and the kiosk](concepts/17-training-and-the-kiosk.md#checking-a-certificate-from-its-qr-code). Settings: [Public certificate check](reference/07-training.md#public-certificate-check).

## Reports

**Training → Reports** has five tabs, all with **Export CSV** and **Print**, and filters that remember what you chose in the address.

| Tab | What it shows |
|---|---|
| **Compliance matrix** | Department by course, with the percentage of required people who are current. Click a cell to see who is missing. |
| **Overdue** | Overdue assignments grouped by department, most overdue first. Printing puts each department on its own page with a "Scheduled for" column. |
| **Expiring** | Records that expire within 30, 60 or 90 days, with the renewal state. |
| **Course analytics** | For one course: the completion funnel, pass rate, scores, time taken, a department table and the hardest questions. |
| **Document acknowledgments** | For each required document, who has signed the current version, an older version, or nothing. |

![The compliance matrix with a call-out on the department filter and on a cell](images/training-delivery/34-report-matrix.png)

*Figure 16 — Reports → Compliance matrix. (1) Filters. (2) A cell: the share of required people who are current, coloured red to green; the darkest green is at or above the target.*

The cell colours are bands (under 70%, 70–79%, 80–89%, 90–94%, 95–100% at target) with a legend under the grid, and "—" means the course is not required of that department. The number after each department is its headcount.

![The Overdue report grouped by department](images/training-delivery/35-report-overdue.png)

*Figure 17 — Reports → Overdue. Hand each department its page.*

![The Expiring report with 30, 60 and 90 day counts and the qualifications that expire soon](images/training-delivery/36-report-expiring.png)

*Figure 18 — Reports → Expiring.*

![Course analytics for Cybersecurity Awareness with a completion funnel, pass rate, scores and a department table](images/training-delivery/37-report-course.png)

*Figure 19 — Reports → Course analytics. **Full item analysis** opens the question-by-question view described in [Quizzes and the Question Library](42-quizzes-question-library-paths-badges-and-covers.md).*

![Document acknowledgments for the IT Acceptable Use Policy by department](images/training-delivery/38-report-documents.png)

*Figure 20 — Reports → Document acknowledgments.*

Reports only count people you may see, so two users can see different totals.

## Reference

### Evidence strength

| Letter | Meaning |
|---|---|
| **A** PIN + signature | The employee signed at the kiosk with their PIN. |
| **B** Trainer session | Trainer and employee both signed, or the employee confirmed with a PIN. |
| **C** Trainer attests | The trainer vouches; the employee did not sign. |
| **D** Scan on file | A scan of a card, certificate or signed sheet is attached. |
| **E** Recorded by office | Entered by the office with nothing signed. |

### Record methods

Online course, instructor-led, blended, practical evaluation, external card and paper record. A course that also needs a class or a practical shows **See your trainer** to the learner until the trainer records that part; the record is written when every part is done.

### The records ledger

Every record, certificate, voiding and stored file is also written to a hash-chained ledger. **Administration → Settings → Training → Records ledger** shows the head and runs **Verify now**; it also runs nightly. A problem alerts every administrator.

## Tips and good practice

- Check the **Overdue** report weekly and send each department its page.
- Attach a scan whenever you can. A record with a scan is evidence D, without one E.
- Do not void a record to fix a typo. Voiding revokes the certificate and creates a new assignment.
- Use the **Expiring** report to see renewals coming. Renewals are assigned automatically when the course's renewal window opens.
- Enter classroom sessions the same day, with the signed sheet, so no scan is demanded later.

## Related guides

- [Training: Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md)
- [Training: Kiosks, Devices, PINs and Fleet Links](45-kiosks-devices-pins-and-fleet-links.md)
- [Training: The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md)
- [Training: Administration and Odoo](47-training-administration-and-odoo.md)
- [Dashboard and Reports](60-dashboard-and-widgets.md)
