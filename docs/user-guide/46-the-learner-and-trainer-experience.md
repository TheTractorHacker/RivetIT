# Training: The Learner and Trainer Experience

This guide shows training from the employee's side of the screen and from the trainer's. An employee finds their name on a kiosk (or opens training from the Department Portal), works through the lessons, passes the quiz and signs. The result is a record and a certificate. A **trainer** can run classroom sessions, check people in, run hands-on evaluations and give badges, all from a kiosk. Use this page to know what your people will see, to answer their questions and to write simple instructions for them.

| | |
|---|---|
| **Where to find it** | Employees: the address `/kiosk/` on a set-up device, or **Start training** on the **Training** tab of the Department Portal. Trainers: **Trainer sign-in** at the bottom right of the kiosk's name search. Office side: **Training → Awarded badges** and **Training → People → Trainers**. |
| **Who can use it** | Employees need no RivetIT login at a kiosk, only a training PIN. From the portal they use their ordinary portal login and still need the training PIN to sign. Trainers need a trainer PIN. **Awarded badges** needs **Training** Modify; **Trainers** needs Training Read to view and Full to change. |
| **Turn it on** | **Administration → Settings → Modules → Show Training (LMS)**, and for kiosks the **Training kiosk** permission for whoever sets devices up ([Kiosks, Devices, PINs and Fleet Links](45-kiosks-devices-pins-and-fleet-links.md)). |

## What it's for

- Let people do required training on a shared screen without a computer account.
- Make the proof strong: server-counted reading time, quiz answers, a finger signature and a PIN, all stored with the record ([Records](44-records-sessions-certificates-and-reports.md)).
- Let trainers record classes and practical checks without paperwork.

## Two ways to reach training

| Way in | What the employee does |
|---|---|
| **Training kiosk** | Opens `/kiosk/` on a set-up iPad or PC, finds their name and enters their training PIN. On a **personal** device they go straight to their PIN. |
| **Department Portal** | Signs in to the portal, opens the **Training** tab and clicks **Start training**, or the name of one of their required courses. |

![The portal Training tab for an employee with Start training and a list of required courses with their status and due date](images/training-delivery/69-portal-training-tab.png)

*Figure 1 — The Department Portal's **Training** tab. (1) **Start training** opens the same learning app, already signed in.*

On the portal, **My training** lists each required course with a status (**Overdue**, **Due soon** and so on) and its due date, and **Report a training problem** and **Request something** are beside **Start training**. People with direct reports, and a department's primary and technical contacts, also see their team, and **Manage training** opens a department view. The portal tab is covered in [Employee portal](70-employee-portal-for-employees.md); what matters here:

- The person is signed in as a learner for that visit. Nobody can pick another name from that session.
- The training PIN is still asked wherever it counts, when they sign a course or acknowledge a document. Someone with no training PIN yet cannot sign from the portal until a supervisor gives them a setup slip.
- Only people on the training roster can start. Anyone else sees "Training is not set up for your login. Ask your supervisor."

## A quick tour

### Sign in

![The kiosk name search with the letters sul typed, one matching name and the Trainer sign-in link](images/training-delivery/55-kiosk-name-search.png)

*Figure 2 — **Who's training today?** Names show only after two letters, so the crew list stays private. (1) Type the first or last name. (2) Tap your name. (3) **Trainer sign-in** is for trainers.*

1. Type the first or last name and tap your name.
2. Enter your 6-digit training PIN and press **OK**. The link **I have a setup code** on the PIN screen is for a first PIN. **Forgot your PIN? Ask your supervisor.**

![The PIN keypad with Hi Jake and dots for the digits entered](images/training-delivery/56-kiosk-pin.png)

*Figure 3 — The PIN keypad. **Back to names** and **I have a setup code** are below the dots. "5 wrong tries locks your PIN for 15 minutes."*

The **EN** and **ES** buttons switch the whole kiosk between English and Spanish. A kiosk signs the person out after a few minutes of inactivity (three by default) and shows a **Still there?** warning 30 seconds before. Progress made so far is saved.

### My training

![My training for an employee with two overdue courses, one in progress, the Knowledge base and Quality tiles, and achievements](images/training-delivery/57-kiosk-my-training-jake.png)

*Figure 4 — My training. (1) **Continue** on the course in progress. (2) The **Knowledge base** tile. (3) The **Quality** tile.*

The top tiles count **Completed**, **In progress**, **Overdue** and **Documents to sign**. **Required now** lists assigned courses, oldest overdue first, with progress and due date, and **Start** or **Continue**. Below are **My courses** (finished), **My certificates**, **Achievements** (badges, earned and still to earn) and, if there are any, **Available courses** that nobody has required.

![My training for an employee with a finished course and its certificate](images/training-delivery/58-kiosk-my-training-tara.png)

*Figure 5 — A finished course appears under **My courses** with the score, and under **My certificates** with its number and **Valid** status. (1) Tap a certificate to open it.*

### Browse the knowledge base

The **Knowledge base** tile lists guides and how-tos, grouped by category, with a search box that looks in titles and text. A learner sees only articles that are switched on for the training kiosk and that belong to the company-wide set or to the learner's own department. Archived articles never show. The tile appears only when the Knowledge Base module is on and the learner belongs to a department.

![The kiosk Knowledge base page with two categories of articles and a search box](images/training-delivery/59-kiosk-knowledge-base.png)

*Figure 6 — The learner's Knowledge base.*

An article is hidden here until someone opens it in **Knowledge → Knowledge Base**, edits it and sets **Show on Training Portal** to **Yes** (the field is offered when the Training module is on; the default is **No**, and it is separate from **Visible to Department Portal**). See [Knowledge Base](30-knowledge-base.md).

### Quality on the kiosk

When the Quality module and its kiosk feature are on and the learner's department is enabled for it, a **Quality** tile appears, showing counts, required training and document acknowledgments, which are confirmed with the PIN. Corrective actions never appear on a shared screen. **UNVERIFIED LIVE**: in this guide's demo the tile appears but there is no real quality system behind it. See [Quality module and single sign-on provider](83-quality-module-and-sso-provider.md).

## Common tasks

### Take a course

![The course overview with progress, due date, pass mark, tries and the list of lessons](images/training-delivery/60-kiosk-course.png)

*Figure 7 — The course page: time needed, due date, how long the certificate is good for, number of lessons, **Lessons in order**, the final exam, pass mark and tries, and every lesson with **Done** marks.*

Courses marked **Lessons in order** unlock one lesson at a time. A lesson whose **Needs the lessons above finished** switch is off (a course author can turn it off, for example for a document) can be opened at any time. The learner reads each lesson and taps **Next lesson**. The server counts reading time, so a lesson cannot be finished in two seconds: a short article needs at least 15 seconds, a video needs the minimum share of its length, and a PDF needs time per page. Progress stays on the course until finished, even if the person signs out.

![A lesson page with progress dots and Next lesson](images/training-delivery/61-kiosk-lesson.png)

*Figure 8 — A lesson. The dots at the top right show lesson progress.*

### Quizzes and the exam

![A multiple choice exam question with Previous, Flag for review and Next question](images/training-delivery/62-kiosk-exam-question.png)

*Figure 9 — The exam: one question at a time, answers saved as you go, **Flag for review**, **Leave exam**.*

The final exam starts with a card showing the number of questions, the pass mark and how many tries are allowed. Leaving an exam half way keeps the answers, and the same attempt resumes next time. A must-pass quiz that runs out of tries locks the course; an agent unlocks it on **Training → Locked courses** ([Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md#unlock-a-course-someone-cannot-continue)).

### Sign to finish

When every lesson and the exam are done, the course asks the learner to sign: the attestation text, a finger signature if the course needs one, and the PIN again.

![The course page of a learner who has finished every lesson and passed the exam, ready to sign](images/training-delivery/63-kiosk-course-ready-to-sign.png)

*Figure 10 — Every lesson and the exam are done; the course now offers **Sign to finish**.*

![The Sign to finish screen with the attestation text, the PIN keypad and a receipt preview](images/training-delivery/64-kiosk-sign-to-finish.png)

*Figure 11 — Sign to finish: the attestation statement and the learner's PIN, with a preview of the receipt. A course that needs a signature also shows a box to sign with a finger (or the mouse). Nothing is recorded until they confirm.*

The kiosk then shows a receipt. The record, and for training courses the certificate, exist from that moment, and the assignment closes. A course that also needs a class or a practical shows **See your trainer** until the trainer records that part. A document shows **Read & sign** instead.

### Open a certificate

Tap a certificate under **My certificates**. The sheet opens in the same tab (never a new one, so nothing is left behind on a shared device) with a **Print** button and a **← My learning** link back. A learner can open only their own records; any other number answers "This record does not exist, or you do not have access to it." The learner's sheet has no PDF buttons, but the print dialog can **Save as PDF**.

![The certificate as the learner sees it on the kiosk, with Print and a link back to My learning](images/training-delivery/65-kiosk-certificate.png)

*Figure 12 — The learner's certificate.*

## Trainers and hands-on evaluations

A **trainer** is a person with trainer rights. **Training → People → Trainers** lists them (Read to view, Full to add or change).

![The Trainers tab listing two trainers with what each may do, their courses and departments](images/training-delivery/71-trainers-tab.png)

*Figure 13 — Training → People → Trainers. (1) **Add trainer** (Full). (2) A trainer row: what they **May** do, which **Courses** and **Departments**, and **Qualifications**.*

Each trainer has switches: **Teach sessions** (can be picked as the trainer on a session), **Run practical evaluations**, **See their team** (sees the training status of the people they train), **Set up kiosk PINs** and **Unlock kiosk sign-ins**, plus a title, qualifications and whether they work on all courses and departments. At least one of **Teach sessions** and **Run practical evaluations** must be on. A trainer limited to a department and course (as the second trainer here) can only act there.

![The trainer sign-in name search on the kiosk](images/training-delivery/66-trainer-pick.png)

*Figure 14 — **Trainer sign-in** lists only active trainers.*

A trainer signs in with a **trainer PIN**, which is separate from their learner PIN: changing one never changes the other, and a trainer still signs in to their own training with the learner PIN. A trainer has no trainer PIN until one is set, and the kiosk says so ("You haven't set up a trainer PIN yet"). There are two ways:

- The trainer opens **Account → Security** in RivetIT, where a **Trainer PIN** card appears for active trainers, and sets it. Becoming a trainer never forces this straight away.
- An administrator edits the trainer under **Training → People → Trainers** and uses **Set PIN…** (**Reset PIN…** when one exists) in the **Trainer PIN** panel. It shows whether a PIN is set and who set it, and whether it is locked. Setting a new PIN clears a lock. This panel is for administrators only.

The trainer PIN is asked again to finish a session, to hand an evaluation back and to leave check-in mode.

![Trainer mode on the kiosk with the tiles Run a session, Evaluate and Give a badge, and Open sessions](images/training-delivery/67-trainer-home.png)

*Figure 15 — Trainer mode. The tiles shown depend on the trainer's switches.*

- **Run a session**: pick a course that has a group session, give the topic, location and department, and **Start session**. People then **check in** with their own PIN and signature on the passed-around device; a person with no PIN yet can be **marked present (no PIN)** with a reason. The trainer sees **Checked in** and **Expected** lists, then **Finish session**: they confirm they led it and sign with the trainer PIN. People still missing the online part show as waiting.
- **Evaluate**: a hands-on evaluation with a checklist. The trainer picks the course and the person, marks every item pass or fail (critical items are flagged), adds equipment and notes, hands the device to the person to sign, then takes it back and signs with the trainer PIN.
- **Give a badge**: thank someone for a job done right. Pick the badge, the person, and say why (at least five letters). The badge shows on the person's **My training** and on **Training → Awarded badges**.

![The Evaluate tile on the kiosk listing the courses with a hands-on evaluation](images/training-delivery/68-trainer-evaluate.png)

*Figure 16 — **Evaluate** lists the courses with a hands-on part. "Run a session" shows "No courses with a group session are assigned to you" when none of the trainer's courses has one.*

Group sessions end up in **Records & sessions → Sessions** and evaluations in the records log ([Records](44-records-sessions-certificates-and-reports.md#sessions)).

## Badges

Achievements appear on the learner's **My training** page. **Training → Awarded badges** (Modify) lists every badge that has been earned, who earned it and how (**Automatic**, with the rule that fired, or **Manual**, with who gave it and why), and **Award manually** gives a manual badge. Badges themselves are defined in [Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md).

![Awarded badges listing five badges, automatic and manual](images/training-delivery/70-awarded-badges.png)

*Figure 17 — Training → Awarded badges. (1) **Award manually**. (2) Filter by badge.*

## Reference

### What a learner can and cannot do

| Can | Cannot |
|---|---|
| See their own required and finished courses, certificates and badges | See anyone else's records |
| Resume a half-finished course or exam | Finish a lesson faster than the server's reading time |
| Switch the screen between English and Spanish | Sign with someone else's PIN (every PIN is personal and locks after wrong tries) |
| Open the Knowledge base articles shown on the kiosk | Open other articles |

## Tips and good practice

- Tell people to tap **Done** when they leave a shared screen, even though it signs out by itself.
- A learner who forgets their PIN asks a supervisor for a setup slip; do not read PINs out.
- Put the PIN keypad where nobody can watch over a shoulder, and tell people to cover it.
- Give each trainer a trainer PIN before their first session, so the kiosk does not stop them half way.
- Use **Give a badge** to thank real behaviour; the reason is kept on the badge.

## Related guides

- [Training: Kiosks, Devices, PINs and Fleet Links](45-kiosks-devices-pins-and-fleet-links.md)
- [Training: Records, Sessions, Certificates and Reports](44-records-sessions-certificates-and-reports.md)
- [Training: Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md)
- [Training: Courses and Content](41-courses-and-content.md)
- [Employee portal](70-employee-portal-for-employees.md)
