# Training (LMS): settings reference

Every setting for the Training module lives on one page, **Administration → Settings → Training**. The page has seven sections, and each section saves on its own: **General & media**, **Compliance & assignments**, **Employee links (Odoo)**, **Kiosk & sign-in**, **Certificates**, **Reminders & automation** and **Records ledger**. Two older addresses, `settings_training_compliance.php` and `settings_training_kiosk.php`, still work: they only redirect to the sections `#compliance` and `#kiosk` of this page, so there are no separate pages to look for. This chapter lists every setting in the order of the page. Task-by-task help is in [Training: Administration and Odoo](../47-training-administration-and-odoo.md), [Assignments, Rules and Reminders](../43-assignments-rules-and-reminders.md), [Kiosks, Devices, PINs and Fleet Links](../45-kiosks-devices-pins-and-fleet-links.md) and [Training: Overview and Permissions](../40-training-overview-and-permissions.md).

**How to read this chapter.** Each section has a table with one row per setting: its default, and one line on what it does. Settings that can lock people out, delete files, change what an auditor sees, or write to Odoo also have a detailed block below the table (linked from the row as "Details"). The **Default** column is the value the app uses when nothing has been saved; it comes from the code, not from what the form shows on a changed install. Values in examples are example data.

**Who sees this page.** Only administrators can open **Administration → Training**. A person with **Training** at **Full** who is not an administrator opens **Training → Training settings** instead, where the same sections are shown with a subset editable (see [the permissions note](#who-can-change-what-outside-administration)).

**How saving behaves.** The form for each section posts on its own. If you edit one section and press Save in another, the page asks before it drops the unsaved edits, and the section bar marks sections with unsaved changes. Numbers on **General & media** are quietly adjusted into their allowed range when you save (a pass mark of 10 becomes 50). **Compliance & assignments** instead refuses the whole save and names the field that is out of range. **Kiosk & sign-in** adjusts numbers into range, but refuses the save when the hard-lock count is not above the soft-lock count.

## General & media

**Where:** Administration → Settings → Training → *General & media*. **Permission:** Administrator (Training managers can change the first four defaults on Training → Training settings; everything else here is administrator only). **Turn on:** Administration → Settings → Modules → *Show Training (LMS)*. The first card on the page shows the module status and a **Change in Modules** link; it is not a setting on this page.

![The General and media section](../images/reference/training/01-general-media.png)

*Figure 1: General & media, with the course defaults, media limits, YouTube key and media storage.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Languages offered to course authors** <!--f:settings_training.php#training_languages[]--> | English and Español | English is always on and cannot be unticked. Untick Español if you do not train in Spanish; a course publishes Spanish only when its Spanish content is complete. |
| **Default pass mark (%)** <!--f:settings_training.php#config_training_default_pass_pct--> | 80 | Pass mark that new quizzes start with. Allowed 50 to 100. Each quiz can change it. [Details](#default-pass-mark-and-default-attempts) |
| **Default attempts** <!--f:settings_training.php#config_training_default_max_attempts--> | 3 | How many tries a learner gets on a new quiz. 0 means unlimited. Allowed 0 to 10. [Details](#default-pass-mark-and-default-attempts) |
| **Default attestation text** <!--f:settings_training.php#config_training_attestation_text--> | Empty (the field shows "I completed this training and understand it." as a hint only) | Sentence a learner confirms at the end of a course that asks for an attestation. It prefills new courses; each course can change it. Up to 5,000 characters. |
| **Video upload (MB)** <!--f:settings_training.php#config_training_video_max_mb--> | 95 | Largest video file an author can upload. Allowed 1 to 95; longer videos go on the company YouTube channel as Unlisted and are added by link. [Details](#media-limits-and-the-media-budget) |
| **PDF upload (MB)** <!--f:settings_training.php#config_training_pdf_max_mb--> | 50 | Largest PDF an author can upload. Allowed 1 to 95. |
| **PDF pages (max)** <!--f:settings_training.php#config_training_pdf_max_pages--> | 150 | Most pages a PDF may have; each page becomes an image. Allowed 1 to 1000. |
| **Image upload (MB)** <!--f:settings_training.php#config_training_image_max_mb--> | 15 | Largest image an author can upload. Allowed 1 to 95. |
| **Resource file (MB)** <!--f:settings_training.php#config_training_file_max_mb--> | 50 | Largest downloadable resource file (a worksheet or a form) on a lesson. Allowed 1 to 95. |
| **Media budget (MB)** <!--f:settings_training.php#config_training_media_budget_mb--> | 1024 (1 GB) | Total training media the server keeps. Uploads beyond it are refused. Allowed 100 to 1,048,576. [Details](#media-limits-and-the-media-budget) |
| **API key** (shown as **Replace key** once a key is saved) <!--f:settings_training.php#config_training_youtube_api_key--> | Not set | Optional YouTube Data API key. With it, a linked YouTube video's length and embeddable status are read when the link is added. [Details](#youtube-data-api-key) |
| **Remove the saved key** <!--f:settings_training.php#training_youtube_key_clear--> | Unticked (shown only when a key is saved) | Tick and save to delete the stored key. |
| **Select media** (checkbox beside each file in *Review & purge*) <!--f:settings_training.php#media_ids[]--> | All ticked | Choose which unreferenced files to delete. Appears only when there are unreferenced files. [Details](#review-and-purge-unreferenced-media) |
| **Reason (required, recorded in the ledger)** <!--f:settings_training.php#purge_reason--> | Empty | Why you are purging, 5 to 500 characters. Written to the records ledger with the purge. [Details](#review-and-purge-unreferenced-media) |

The same card also has a **Test key** button (it asks YouTube to read a public sample video with the saved key) and shows read-only numbers: media used by kind, evidence scans (not counted in the budget), and the projected backup size.

#### Default pass mark and default attempts

- **What it affects:** the starting values on every new quiz. Existing quizzes keep their own values.
- **Default:** 80 percent and 3 attempts (column defaults in `TrainingSettings`).
- **Example:** set the pass mark to 70 and attempts to 0 for a short refresher program; new quizzes begin there and an author can still raise one quiz to 90.
- **If set badly:** a pass mark of 50 lets people pass a safety quiz by guessing half of it; unlimited attempts lets a learner retry until they pass without reading.
- **See also:** [Courses and content](../41-courses-and-content.md), [Quizzes and the question library](../42-quizzes-question-library-paths-badges-and-covers.md).

#### Media limits and the media budget

- **What it affects:** every upload in the course editor. The browser checks the limit first and the server checks it again, so a limit cannot be got around by an old tab.
- **Default:** video 95 MB, PDF 50 MB and 150 pages, image 15 MB, resource file 50 MB, budget 1 GB. Each file limit tops out at 95 MB because one upload request cannot go past 100 MB (the Cloudflare request-body ceiling, also capped by the server's `post_max_size`).
- **Example:** after a large safety-video project the bar under **Media storage** shows 900 MB of 1 GB used. Raise the budget to 4096 MB before the next upload batch.
- **If set badly:** a budget set below what is already stored does not delete anything, but every new upload is refused until space is freed or the budget is raised. Raising the budget also raises the size of in-app backups; the page warns when a backup would pass 1 GB (use **Save to Server**, not a download, in that case).
- **See also:** [Courses and content](../41-courses-and-content.md), [Backup, update jobs and server](../93-backup-update-jobs-and-server.md).

#### YouTube Data API key

- **What it affects:** whether a YouTube lesson's length and live or embeddable status are read from YouTube when the link is added. Without a key, the length comes from the verified play. The daily video check works without it.
- **Default:** not set. The key is stored encrypted and is never shown again; a blank field on save keeps the saved key.
- **Example:** a key looks like 39 letters and digits (`AIza...`, example only). The field accepts letters, digits, `-` and `_`, 20 to 200 characters; anything else is refused with "does not look like a YouTube Data API key".
- **If set badly:** an expired key makes **Test key** fail and new links fall back to the verified-play length. If the server's settings encryption key is missing from `config.php`, the key cannot be stored and nothing on the form is saved.
- **See also:** [Training administration](../47-training-administration-and-odoo.md).

#### Review and purge unreferenced media

- **What it affects:** files older than 7 days that no draft and no published version uses. Purging deletes the file only: its record and hash stay, and the purge is written to the ledger.
- **Default:** nothing is purged on its own. All unreferenced files are ticked when you open the list.
- **Example:** reason "Old drafts replaced by new uploads", then **Purge selected**.
- **If set badly:** a purge cannot be undone, and a purged file can no longer be shown or re-downloaded. Untick anything you are unsure about.
- **See also:** [Records, sessions, certificates and reports](../44-records-sessions-certificates-and-reports.md).

## Compliance & assignments

**Where:** Administration → Settings → Training → *Compliance & assignments* (the old `settings_training_compliance.php` redirects here). **Permission:** Administrator. Training managers (Training Full) can change the first five numbers and press the two buttons on Training → Training settings; the hire-date fill is administrator only. **Turn on:** the module switch under General & media.

![The Compliance and assignments section](../images/reference/training/02-compliance.png)

*Figure 2: Compliance defaults and the two maintenance buttons.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **"Due soon" window (days)** <!--f:settings_training.php#config_training_due_soon_days--> | 30 | Assignments due within this many days show as due soon, and certificates expiring within it show as expiring. Allowed 0 to 365. [Details](#due-soon-redo-and-reopen-windows) |
| **Redo after a voided record (days)** <!--f:settings_training.php#config_training_reissue_days--> | 14 | When a record is voided and nothing else covers the course, the person is due again this many days later. Allowed 1 to 365. [Details](#due-soon-redo-and-reopen-windows) |
| **Reopen window (days)** <!--f:settings_training.php#config_training_reopen_window_days--> | 90 | Someone who moves back into a rule within this many days gets the old assignment back with its original due date. Allowed 0 to 365. [Details](#due-soon-redo-and-reopen-windows) |
| **Compliance target (%)** <!--f:settings_training.php#config_training_compliance_target_pct--> | 95 | The target line on the dashboard trend and the heatmap's top band. Allowed 1 to 100. It changes colours only; nothing is blocked below the target. |
| **Evidence scan upload (MB)** <!--f:settings_training.php#config_training_evidence_max_mb--> | 20 | Largest scan or photo attached to a record as evidence. Allowed 1 to 95. Evidence does not count toward the media budget. |
| **Fill hire dates from Odoo for employees created on or after** <!--f:settings_training.php#config_training_hire_fill_since--> | Empty (off) | Opt-in date. Only empty hire dates are filled, on the next directory sync. [Details](#fill-hire-dates-from-odoo) |

Under **Maintenance** two buttons are actions, not settings. **Recalculate assignments now** redoes every assignment from the rules, roster and records (it also runs nightly and after every change). **Capture today's snapshot** stores the day's compliance numbers for the dashboard trend; capturing again on the same day replaces that day's numbers.

**Note:** the nightly Odoo directory-sync switch (`config_training_odoo_sync_enabled`) used to sit on this page. It now lives with the Odoo employee links under Administration → Settings → Integrations → Odoo.

#### Due soon, redo and reopen windows

- **What it affects:** when assignments move from open to due soon, when a voided record puts someone back on the hook, and whether someone who leaves and re-enters a rule starts over. These also drive the reminder digests and the overdue report.
- **Default:** 30, 14 and 90 days (code defaults in `RecordsSettings`).
- **Example:** with due soon at 45, a course due 1 March shows as "due soon" from 15 January. A record voided on 10 June with redo at 14 sends the person a new assignment due 24 June.
- **If set badly:** a due-soon window of 0 shows nothing as due soon, so digests only report overdue people. A reopen window of 0 gives a returning person a fresh assignment with a new due date every time. Out-of-range values are refused and nothing is saved.
- **See also:** [Assignments, rules and reminders](../43-assignments-rules-and-reminders.md), [Records, sessions, certificates and reports](../44-records-sessions-certificates-and-reports.md).

#### Fill hire dates from Odoo

- **What it affects:** the hire date on people (used for "new hire" rules). With a date set, employees created in Odoo on or after that date get a hire date filled in, when the date is empty.
- **Default:** empty, so nothing is filled. The date must be a real date between 2000-01-01 and a year from today.
- **Example:** 2026-09-01 (example data) fills hire dates only for people added to Odoo since September, so long-serving staff are not treated as new hires.
- **If set badly:** an early date marks long-serving staff as new hires and assigns them every new-hire course. Clear the field to stop filling.
- **See also:** [People, imports and lifecycle](../23-people-import-lifecycle-workflows-and-org-chart.md), [Training administration and Odoo](../47-training-administration-and-odoo.md).

## Employee links (Odoo)

**Where:** Administration → Settings → Training → *Employee links (Odoo)*. **Permission:** Administrator. This section has no fields. It is one card with a button, **Open Integrations › Odoo**: the Odoo connection, the link check, **Check now** and **Accept new target** moved to Administration → Settings → Integrations → Odoo. They are covered in [Training: Administration and Odoo](../47-training-administration-and-odoo.md#odoo-links-and-write-back) and [Directory, Entra, Intune and Odoo](../102-directory-entra-intune-and-odoo.md).

## Kiosk & sign-in

**Where:** Administration → Settings → Training → *Kiosk & sign-in* (the old `settings_training_kiosk.php` redirects here). **Permission:** Administrator only. Training → Training settings shows this section read-only. **Turn on:** the module switch under General & media, and at least one enrolled device under Training → Devices & PINs.

![The Kiosk and sign-in section](../images/reference/training/03-kiosk-signin.png)

*Figure 3: Kiosk & sign-in. Every number shows its default and allowed range under the box.*

The page builds these fields from one table in code (`$tk_groups` in `admin/settings_training.php`, ranges in `src/Training/Kiosk/Core/KioskSettings.php`). Each value is clamped into its range on save and again on every read.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Learner idle sign-out** (seconds) <!--f:settings_training.php#config_training_kiosk_idle_s--> | 180 (30 to 3600) | A learner who touches nothing for this long is signed out; a "Still there?" warning shows 30 seconds before. [Details](#session-timers) |
| **Trainer idle sign-out** (seconds) <!--f:settings_training.php#config_training_trainer_idle_s--> | 300 (60 to 3600) | Same for a trainer; also used for the evaluation hand-off. |
| **Group check-in idle sign-out** (seconds) <!--f:settings_training.php#config_training_checkin_idle_s--> | 1200 (60 to 7200) | Idle limit while one device is passed around a session. Longer than the others because people queue. |
| **Learner session limit** (minutes) <!--f:settings_training.php#config_training_learner_max_minutes--> | 60 (2 to 480) | Longest a single learner sign-in can last. Progress is saved; the learner signs in again to continue. [Details](#session-timers) |
| **Trainer session limit** (minutes) <!--f:settings_training.php#config_training_trainer_max_minutes--> | 240 (5 to 720) | Same for a trainer; also caps a group check-in. |
| **Wrong PINs before a soft lock** (tries) <!--f:settings_training.php#config_training_pin_soft_failures--> | 5 (3 to 20) | After this many wrong PINs one person is locked out for a while. [Details](#pin-lockouts) |
| **First soft lock** (minutes) <!--f:settings_training.php#config_training_pin_lock_minutes--> | 15 (1 to 1440) | Length of the first soft lock; it doubles each time it repeats. [Details](#pin-lockouts) |
| **Wrong PINs before a hard lock** (tries) <!--f:settings_training.php#config_training_pin_hard_failures--> | 10 (4 to 100) | After this many the person stays locked until an agent unlocks the PIN in Devices & PINs. Must be above the soft-lock count. [Details](#pin-lockouts) |
| **Wrong PINs per device in 10 minutes** (tries) <!--f:settings_training.php#config_training_kiosk_fail_cap--> | 15 (5 to 1000) | Past this, that one device pauses sign-in (a cooldown). [Details](#device-and-system-caps) |
| **Wrong PINs on all devices in 10 minutes** (tries) <!--f:settings_training.php#config_training_global_fail_cap--> | 40 (10 to 5000) | Past this, sign-in pauses on every device and admins are alerted. [Details](#device-and-system-caps) |
| **Wrong PINs per device in 24 hours** (tries) <!--f:settings_training.php#config_training_kiosk_fail_cap_24h--> | 60 (10 to 10000) | The slow-guessing version of the device cap. |
| **Wrong PINs on all devices in 24 hours** (tries) <!--f:settings_training.php#config_training_global_fail_cap_24h--> | 200 (20 to 50000) | The slow-guessing version of the system pause. |
| **Different people with wrong PINs per device in 24 hours** (people) <!--f:settings_training.php#config_training_kiosk_distinct_cap_24h--> | 20 (5 to 1000) | Catches one device being used to try many people's PINs. People who later sign in correctly do not count. |
| **Name searches per device per minute** (searches) <!--f:settings_training.php#config_training_kiosk_search_per_min--> | 60 (10 to 600) | Limits name lookups on the sign-in screen, so a device cannot list the whole crew by typing letters. |
| **A PIN setup code works for** (days) <!--f:settings_training.php#config_training_setup_code_days--> | 7 (1 to 30) | How long a printed PIN setup slip or code can be used before it expires. |
| **A device setup code works for** (days) <!--f:settings_training.php#config_training_device_code_days--> | 3 (1 to 30) | How long a code typed into a device's "Enter a setup code" screen stays valid. Shorter by default because an unused code sits on the hardware. |
| **Employees sign in with their Odoo (time clock) PIN** <!--f:settings_training.php#config_training_odoo_pin_enabled--> | Off | When on, employees use their Odoo time-clock PIN at the kiosk instead of a training PIN. [Details](#odoo-pin-sign-in) |

Trainer PIN checks are exempt from the device cooldown and the system pause, so a pause cannot lock the trainer out of a session. Device cooldowns and the system pause are cleared from Training → Devices & PINs, not from here.

#### Session timers

- **What it affects:** how long a kiosk screen stays signed in. The idle timers sign out an untouched screen; the session limits end even a busy sign-in.
- **Default:** learner 180 seconds idle, 60 minutes total; trainer 300 seconds and 240 minutes; group check-in 1200 seconds.
- **Example:** on a noisy shop floor where people read slowly, raise the learner idle sign-out to 300 seconds so a lesson is not interrupted. Shorten it to 60 in a public area so the next person does not find a signed-in screen.
- **If set badly:** too long and a signed-in kiosk can be used by the next person; too short and learners are signed out mid-video (their progress is saved, but they must re-enter their PIN).
- **See also:** [Kiosks, devices, PINs and fleet links](../45-kiosks-devices-pins-and-fleet-links.md), [The learner and trainer experience](../46-the-learner-and-trainer-experience.md).

#### PIN lockouts

- **What it affects:** how many wrong PINs one person may type before being locked. A soft lock lasts the first-lock minutes and doubles on each repeat; a hard lock lasts until an agent unlocks it.
- **Default:** 5 wrong PINs, then 15 minutes; hard lock at 10.
- **Example:** soft at 3 and hard at 6 with a 5-minute first lock is strict: the third wrong try locks for 5 minutes, the second lock for 10, and after six wrong PINs an agent must unlock.
- **If set badly:** a hard count at or below the soft count would skip the soft lock, so the page refuses the save ("The hard-lock count must be more than the soft-lock count. Nothing was saved"). A very high soft count lets someone guess a four-digit PIN.
- **See also:** [Kiosks, devices, PINs and fleet links](../45-kiosks-devices-pins-and-fleet-links.md#unlock-a-pin-or-clear-a-cooldown).

#### Device and system caps

- **What it affects:** wrong PINs counted across everyone. The per-device caps pause one device; the all-devices caps pause every device and alert admins.
- **Default:** 15 per device and 40 in total per 10 minutes; 60 and 200 per 24 hours; 20 different people per device per 24 hours.
- **Example:** a site with 60 employees signing in together at shift start can see many honest typos; raise the all-devices 10-minute cap to 100 so a busy start does not pause sign-in everywhere.
- **If set badly:** caps set too low let normal mistakes pause the whole fleet and send admin alerts; caps set too high stop protecting against a device being used to guess PINs.
- **See also:** [Kiosks, devices, PINs and fleet links](../45-kiosks-devices-pins-and-fleet-links.md).

#### Odoo PIN sign-in

- **What it affects:** which PIN an employee types at the kiosk. Off means everyone uses a training PIN from a printed setup slip. On means employees use the PIN from their Odoo time clock. Trainers always use a training PIN.
- **Default:** off. The card shows when the PIN sources were last refreshed, or that they have not been.
- **Example:** turn it on only after Odoo points at production, the employee-link check shows no problems and PIN sources are refreshed (the warning on the card says the same).
- **If set badly:** switched on while Odoo points at a staging copy, employees would need PINs that do not exist on production, and a clean link check does not make PINs usable on its own. Not verified in the demo: Odoo cannot run in the sandbox, so the sign-in itself was not exercised.
- **See also:** [Kiosks, devices, PINs and fleet links](../45-kiosks-devices-pins-and-fleet-links.md), [Training administration and Odoo](../47-training-administration-and-odoo.md).

## Certificates

**Where:** Administration → Settings → Training → *Certificates*. **Permission:** Administrator for everything; a Training manager (Training Full) can change the signatory and signature image on Training → Training settings, but the public check switch is administrator only. **Turn on:** the module switch. The fields here sit in the shared partial `admin/includes/training_automation/certificates.php`.

![The Certificates section](../images/reference/training/04-certificates.png)

*Figure 4: Certificates, with the signatory, signature image, sample preview and the public check.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Signatory name** <!--f:includes/training_automation/certificates.php#signer_name--> | Empty | Name printed under the signature line on certificate PDFs, up to 200 characters. |
| **Signatory title** <!--f:includes/training_automation/certificates.php#signer_title--> | Empty | Job title printed with the name, up to 200 characters. Leave both empty for a blank "Authorized signature" line. |
| **Signature image** (file) <!--f:includes/training_automation/certificates.php#cert_signature--> | None | PNG or JPEG, at most 2 MB and 2400 × 1200 pixels; a transparent PNG looks best and is resized to fit 1200 × 400. **Remove signature** deletes it. |
| **Answer certificate checks (the QR code on certificates)** <!--f:includes/training_automation/certificates.php#verify_enabled--> | On | Controls whether the QR code on every certificate answers at `/verify/`. [Details](#public-certificate-check) |

A **Download sample certificate** button and a Spanish sample show the saved signatory on a made-up certificate marked SAMPLE, without a QR code. Use them after changing the signatory.

#### Public certificate check

- **What it affects:** the `/verify/` page that anyone with a certificate's QR code can open without signing in. It shows the name, course, dates, certificate number and whether the certificate is current, and nothing else. Checks are limited to 240 a minute overall and 20 a minute per visitor.
- **Default:** on (`tauto_verify_enabled` = 1).
- **Example:** an auditor scans a printed certificate and sees "valid" with the course and expiry. Switch it off and every printed QR code shows "Not available".
- **If set badly:** off, and customers or auditors cannot confirm certificates you already handed out; on, and a certificate number and name become checkable by anyone holding the code, which is why only those fields are shown.
- **See also:** [Records, sessions, certificates and reports](../44-records-sessions-certificates-and-reports.md).

## Reminders & automation

**Where:** Administration → Settings → Training → *Reminders & automation*. **Permission:** Administrator (Training managers can change the reminder digests on Training → Training settings; video checks and Odoo write-back are administrator only). **Turn on:** the module switch; reminders and write-back start off, video checks start on.

![The Reminders and automation section](../images/reference/training/05-reminders-automation.png)

*Figure 5: Reminder digests, external video checks, Odoo write-back, the outbox, Send to Odoo and the automation worker.*

The fields are in the shared partials under `admin/includes/training_automation/`. Reminders, video checks and write-back each post to `admin/post/settings_training_automation.php` and carry a version number, so two people saving the same card at once cannot overwrite each other (the second save is refused and asks to reload).

### Reminder digests

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Send daily Training digests** <!--f:includes/training_automation/reminders.php#enabled--> | Off | Once a day each person with Training access gets one in-app notification (the bell, and the phone app) listing overdue, due-soon and renewal-due training they can see. No email is sent. [Details](#reminder-digests-details) |
| **Send on** (Mon to Sun) <!--f:includes/training_automation/reminders.php#weekdays[]--> | Mon to Fri | Days the digest goes out. At least one day is required while digests are on. |
| **Tell Training managers about people overdue more than (days)** <!--f:includes/training_automation/reminders.php#escalate_after_days--> | 14 | Training managers and admins get a separate note about people overdue longer than this. Allowed 1 to 180; goes to Training Full and admins only. |

#### Reminder digests: details

- **What it affects:** who gets a notification and when. Digests follow the due-soon and renewal windows from Compliance & assignments. Only people with accounts and department access receive them: someone with no department rows gets none.
- **Default:** off. Weekdays Monday to Friday, escalation after 14 days. Digests go out after the daily Training worker runs (early morning).
- **Example:** turn digests on, leave Mon to Fri, set the escalation to 21 so managers hear about people who are three weeks late.
- **If set badly:** turned on but the worker never runs, no digest is sent (the Automation worker card warns about this). With no weekday ticked and digests on, the save is refused. **Preview today's digests** shows what would go out without sending.
- **See also:** [Assignments, rules and reminders](../43-assignments-rules-and-reminders.md#reminders).

### External video checks

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Check published videos every day** <!--f:includes/training_automation/video.php#enabled--> | On | Each day the YouTube and Vimeo videos in published courses are checked. A private, deleted, non-embeddable (or, for Vimeo, changed-length) video notifies the course's responsible person and Training managers once. It never changes a course or blocks publishing. |

**Check now** (shown when videos are watched) looks at up to 20 videos, oldest check first, and takes up to 20 seconds.

### Odoo write-back

The Odoo write-back form appears only after **Check Odoo** (a read-only call) has run against the connected Odoo. The Odoo integration, the staging or production flag and the employee-link check come from Administration → Settings → Integrations → Odoo. The demo's Odoo cannot be reached from the sandbox, so these fields were documented from `admin/includes/training_automation/odoo.php` and `src/Training/OdooSync/OdooAdmin.php`; they were not exercised.

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Résumé line** (send each training record as) <!--f:includes/training_automation/odoo.php#send_resume--> | On | Copies each record onto the employee's Odoo résumé as a line. |
| **Certification skill** <!--f:includes/training_automation/odoo.php#send_skill--> | Off | Also sends a certification skill with valid-from and valid-to dates. Needs a certification type in Odoo and courses mapped under *Send to Odoo*. |
| **HR note (internal)** <!--f:includes/training_automation/odoo.php#send_note--> | Off | Posts an internal note on the employee that notifies nobody. A void adds a short follow-up note. |
| **Badge** <!--f:includes/training_automation/odoo.php#send_badge--> | Off | Sends achievements (not courses) as badges on the employee's Badges tab. Never revoked on a void. |
| **Résumé line type for training records** <!--f:includes/training_automation/odoo.php#resume_type_id--> | Choose… | The Odoo résumé line type used for course records. Required before write-back can be switched on while *Résumé line* is ticked. |
| **Résumé line type for achievements** <!--f:includes/training_automation/odoo.php#award_type_id--> | Same as training records | Optional separate line type for achievements. |
| **Send records recorded on or after** <!--f:includes/training_automation/odoo.php#push_since--> | Today (the date you first save) | Records older than this date are never sent. Cannot be later than today. [Details](#odoo-write-back-details) |
| **Odoo key expires on** (optional) <!--f:includes/training_automation/odoo.php#key_expires_on--> | Empty | Date the Odoo API key expires; admins are warned 14 days before. RivetIT cannot read this from Odoo, so you type it. |
| **Send achievements** <!--f:includes/training_automation/odoo.php#push_awards--> | Off | Also sends achievements, only the ones switched on in the *Send to Odoo* table. |
| **Certification type name** / **Level name** (create form) <!--f:includes/training_automation/odoo.php#skill_type_name--> <!--f:includes/training_automation/odoo.php#skill_level_name--> | Empty (hints "Certifications" and "Certified") | Shown only when Odoo has no certification type: **Create in Odoo** makes the type and one 100% level. Up to 100 characters each. |
| **Certification type and level** <!--f:includes/training_automation/odoo.php#skill_type_level--> | Choose… | Which Odoo certification type and level to use. If the saved pair disappears from Odoo the field turns red and asks you to choose again. |
| **Enable write-back** <!--f:includes/training_automation/odoo.php#enabled--> | Off | The master switch. Off means nothing is sent. [Details](#odoo-write-back-details) |
| **I understand this writes to the STAGING Odoo** <!--f:includes/training_automation/odoo.php#staging_ack--> | Unticked (shown only for a staging Odoo) | Must be ticked to switch write-back on while Odoo looks like staging. |
| **Reason** (skip a queued item) <!--f:includes/training_automation/odoo.php#reason--> | Empty | In the outbox, why a stuck item is skipped for good, 3 characters or more. |

Other buttons in this area are actions: **Check Odoo**, **Retry all failed**, per-row **Retry** and **Skip for good**, and the course and achievement toggles in **Send to Odoo** (with **Save** and **Create skill in Odoo** per row). The Automation worker card shows when the schedule last ran and a copy-and-paste schedule for the server.

#### Odoo write-back: details

- **What it affects:** the training records and employee data in your Odoo. RivetIT stays the record of truth; Odoo gets a copy. Nothing is ever deleted in Odoo: a voided record's résumé line gets an end date and "(revoked)", its certification an end date, and its HR note a follow-up note.
- **Default:** off, sending as résumé lines only, from today onward.
- **Example:** point the integration at production, click **Check Odoo**, run **Check now** under Employee links in Integrations, then tick **Enable write-back** and save. To go live from a given day, set **Send records recorded on or after** to that day (example data).
- **If set badly:** switched on against the wrong Odoo (production versus staging) writes real records to it. The page refuses to enable write-back without an https address, at least one send method, a chosen résumé line type, a staging acknowledgement for a staging Odoo, and, for production, a fresh employee-link check made after the last **Check Odoo**. Because Odoo is a copy and employees with Odoo logins can edit their own résumé lines, never use the Odoo copy as evidence.
- **See also:** [Training administration and Odoo](../47-training-administration-and-odoo.md#write-back-to-odoo), [Directory, Entra, Intune and Odoo](../102-directory-entra-intune-and-odoo.md).

## Records ledger

**Where:** Administration → Settings → Training → *Records ledger*. **Permission:** Administrator. This section has one action and no fields.

![The Records ledger section](../images/reference/training/06-records-ledger.png)

*Figure 6: Records ledger, with the chain head, last verification and Verify now.*

The ledger is a hash chain: every stored file, published version and archive action adds an entry. **Verify now** recomputes the chain (a shallow check without re-hashing files, stopping after 60 seconds). The nightly job verifies too, and does a deep check with file re-hashing on Sundays. The head is written into every backup's `version.txt`. A result starting "BREAK" means an entry no longer matches its hash, so treat that as a data-integrity incident and compare against the last backup before changing anything else.

## Who can change what outside Administration

Training managers (the **Training** module at **Full**, not administrators) use **Training → Training settings**. There they can change: the four course defaults (languages, pass mark, attempts, attestation text); the five compliance numbers (due soon, redo, reopen, target, evidence size); the certificate signatory and signature image; and the reminder digests. They can also press **Recalculate assignments now** and **Capture today's snapshot**. Everything else in this chapter is administrator only: media limits and budget, the YouTube key, purge, the hire-date fill, kiosk timers and setup-code lifetimes, PIN lockouts and caps, the Odoo PIN switch, the public certificate check, video checks, Odoo write-back and Verify now. The rule is in `src/Training/Settings/SettingsPolicy.php`; the page shows those items read-only to non-administrators.

## Notes from the demo and the code

- **Note:** the page's own header comment says the kiosk timers and setup-code lifetimes can also be edited by Training managers (`SettingsService::saveKiosk` has an agent path), while `SettingsPolicy` marks them administrator only; this chapter follows `SettingsPolicy`.
- **Note:** the pass mark field accepts 50 to 100 on the form and on save, while the part of the code that reads it back allows 1 to 100. Values below 50 cannot be saved through the page.
- **Note:** the **Default attempts** help says "0 = unlimited", and the field allows 0 to 10, so there is no way to set a higher finite number.
- **Note:** the demo has Español ticked and English greyed out and ticked, as expected. Spanish can be switched off, but existing Spanish content stays in the course.
