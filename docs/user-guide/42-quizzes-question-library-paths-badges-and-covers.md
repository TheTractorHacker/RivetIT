# Training: Quizzes, Question Library, Paths, Badges and Covers

This guide continues [Training: Courses and Content](41-courses-and-content.md). It covers quizzes and final exams, the Question Library (reusable question banks), learning paths and the prerequisites table, achievements (badges) and awarded badges, and the cover pictures that make course and path cards recognisable, including the **Cover Library** page that is new in 26.10.

| | |
|---|---|
| **Where to find it** | Sidebar → **Training** → **Question Library**, **Learning Paths**, **Achievements**, **Awarded badges** and **Cover Library**. Quizzes are built inside a course: open a lesson, or select a quiz lesson in the course builder. |
| **Who can use it** | Permission **Training**. Quizzes, **Question Library**, **Achievements**, **Awarded badges** and **Cover Library**: **Modify** or higher. **Learning Paths**: **Read** can view, **Modify** can edit. Exporting a bank to CSV needs **Full**, because the file contains the answer key. |
| **Turn it on** | The Training module must be on (**Administration → Settings → Modules → Show Training (LMS)**). |

## What it's for

- **Quizzes** check that people understood a course. A final exam decides whether the course is complete.
- **The Question Library** keeps questions in one place so several quizzes can draw from them at random.
- **Learning paths** group courses into a curriculum, such as new-hire onboarding.
- **Achievements** recognise progress with a badge that shows on the kiosk and on each person's transcript.
- **Covers** are the pictures on course and path cards.

## Quizzes and final exams

A quiz is a set of questions. It comes in three forms:

- A **Quiz** lesson in the course outline.
- The course's **Final exam**: a quiz lesson with **Final exam (must pass to finish)** switched on. There is one per course.
- A **Quick check** attached to an Article, Document, Video or Image lesson. It does not count toward completion, allows unlimited tries and shows the explanation for missed questions.

### Build a quiz

1. In the course builder, add content of type **Quiz** and give it a title (or open a lesson and use its **Quick check** tab).
2. Select **Open full quiz builder** for the wide layout shown here.
3. Add questions with **+ Question**: **Single choice**, **Multiple choice** or **True / False**. Type the question, add answers (up to 8) and click the circle or box beside the correct one(s).
4. For each question set the points (1 to 10) and, if it is essential, turn on **Critical**. Add an optional topic, an **Explanation shown when missed** and, if you like, **Feedback if chosen** on any answer.
5. Set the quiz options on the left (table below).
6. Open **Preview as learner** at the top to try it. Fix anything under **Before you publish**, then publish the course.

![The quiz builder for the Cybersecurity Awareness exam with call-outs on the settings, the question pool, the questions, the checklist and the learner preview](images/training-authoring/28-quiz-builder.png)

*Figure 1 — The quiz builder.*

1. The settings card. Its title says **Final exam settings**, **Quiz settings** or **Quick check settings**.
2. **Question pool**: where the questions come from.
3. The questions. Each card has its type, its points, a **Critical** switch and its answers.
4. **Before you publish**: a checklist ("Pool can fill every attempt", "Every question has a right answer", "1 critical question, always drawn").
5. **Learner preview**: the question as people see it on the iPad. Answers are never sent to the tablet; grading happens on the server.

| Setting | What it does |
|---|---|
| **Pass mark** | 50 to 100%. A learner passes with at least this score and no critical question missed. The default for new quizzes comes from the Training settings (80% in the demo). |
| **Attempts** | How many tries a person gets (unlimited, or up to 10). After that, a supervisor resets it. The default is also a Training setting. |
| **Time limit** | Off by default. When on, 1 minute to 4 hours. "Recommended for safety exams." |
| **Shuffle questions** / **Shuffle answers** | New order every attempt. True / False and answers pinned with **Keep position when shuffled** stay where they are. |
| **Feedback after submit** | **Show missed questions** (which ones and why; the correct answers stay hidden), **Show answers after a pass**, or **Score only**. |
| **Review screen** | A grid of every answer before submitting. |
| **Must pass to finish** | Always on for a final exam; for an ordinary quiz, people must pass before the course counts as complete. A quick check never blocks finishing. |
| **Final exam** | Makes this quiz the course exam. If another lesson is already the exam, the builder offers to make this one the exam instead. |
| **Intro** | Text shown before the first question. |

How scoring works: each question is all or nothing (a multiple-choice question is correct only when exactly the right answers are selected), and the points you give a question weight the score. A **Critical** question is always included in every attempt, and missing one fails the attempt whatever the score.

### Choose where the questions come from

The **Question pool** card lists the quiz's sources. By default every question written for this quiz is asked, in a new order if shuffling is on. **Advanced: draw at random from the Question Library** adds more:

- **Written for this quiz**: the questions you type in the quiz itself. **Ask all** uses every one.
- **A Question Library bank**: **Draw from a bank**, then choose the bank and **Ask only** a number (for example 4 of 8). Each attempt gets a fresh random draw. **Include sub-banks** adds the bank's child banks.

![The Draw from a bank panel listing the shared banks and the course banks](images/training-authoring/42-quiz-draw-from-bank.png)

*Figure 2 — Draw from a bank. A bank that is already a source is marked "Already a source".*

The card totals "N questions per attempt from a pool of M" and warns when a source is short ("A source draws more than it has"). A quiz can have up to 20 sources. Two sources of one quiz cannot share the same questions: publishing is blocked, and the builder refuses a bank whose questions are already in the quiz. In the demo, the Cybersecurity exam always asks its 3 own questions and 4 drawn from "Cybersecurity core questions".

### Add many questions at once

**Import** offers **CSV file…**, **Paste questions…** and **Download CSV template**.

![The Import menu open next to + Question, with CSV file, Paste questions and Download CSV template](images/training-authoring/29-quiz-import-menu.png)

*Figure 3 — The Import menu.*

In **Paste questions…**, put one question in each block with a blank line between blocks. Mark a correct answer with `ANSWER:` (or `ANSWER: A,C` for several) or start the right answer with `*`. Answers that are exactly True and False make a true/false question.

```
Where must safety glasses be worn?
A) Only at machines
B) Everywhere on the plant floor
C) Only in the dock
ANSWER: B
```

Select **Check questions**. Nothing is saved yet: a preview lists each question with its type and correct answer, and errors are listed row by row. When it looks right, select **Import N questions**.

![The Paste questions panel with two questions typed in and the preview table showing 2 questions ready](images/training-authoring/30-quiz-paste-questions.png)

*Figure 4 — Paste questions, after Check questions.*

A CSV file must be UTF-8 or Excel CSV, up to 2 MB and 1,000 rows, with the columns from the template: `uid, lang, type, question, a … h, correct, points, critical, topic, explanation`. Leave `uid` empty to create a question. A `uid` taken from an export updates only that language's text and never changes the answer key.

## The Question Library

**Training → Question Library** holds reusable banks. Any quiz can draw from a bank, and the bank shows which quizzes use it.

![The Question Library with call-outs on New bank, the bank tree, the bank header and the questions](images/training-authoring/31-question-library.png)

*Figure 5 — The Question Library.*

1. **New bank** creates a shared bank.
2. The tree lists **Shared banks** (usable by any course) and **Course banks** (each course's own questions). The numbers show how many questions a bank holds and how many are translated (for example "8 · ES 0"). **Show quiz banks** reveals the hidden "Quiz: …" banks that hold each quiz's own questions. **Find a bank** filters the tree.
3. The header shows the bank's path, **Rename**, **Export CSV** (Full), a description that saves as you type, and **Used by**: the quizzes that draw from it.
4. The question list has **EN | ES** (when a second language is on) and **Translate to Español**, **+ Question**, **Import**, a search box, **Include sub-banks** and the filters **All**, **Critical** and **Needs attention**. **Needs attention** shows questions that are unfinished: no correct answer, an empty answer, or a missing translation. Tick several questions to move them to another bank, mark them critical or delete them.

![A bank's menu open, offering Add sub-bank, Rename, Move and Archive](images/training-authoring/32-bank-menu.png)

*Figure 6 — A bank's ... menu. Banks can also be dragged onto another bank.*

To organise a library, use a bank's menu: **Add sub-bank**, **Rename**, **Move…** or **Archive**. Banks nest up to five levels deep, and course banks stay in their course. A bank cannot be archived while a quiz still draws from it; the message lists the quizzes.

Important: editing a shared bank (adding, changing or removing a question) counts as a change to every course that draws from it. Each of those courses shows **Unpublished changes** and a **Question bank changed** pill until someone publishes it again. Learners keep taking the published version until then.

## Learning paths

A learning path is an ordered curriculum of courses, such as a new-hire onboarding set. Paths are catalog settings, not course content, so there is nothing to publish: **Save** applies at once.

![The Learning paths page with two path cards, a New learning path tile and the Prerequisites table](images/training-authoring/33-learning-paths.png)

*Figure 7 — Training → Learning Paths.*

1. **New path** (or the **New learning path** tile) starts a path.
2. Search, **Sort** (**Name**, **Recently updated**, **Most courses**) and **Show archived** (Modify).
3. A path card: its cover or colour, name, number of courses and total time, description, **In order** or **Any order**, and the badge awarded for finishing it. Select a card to edit it. With **Read** the card opens a read-only view.
4. The **Prerequisites** table (below).

### Create or edit a path

1. Select **New path**, or a path card.
2. Enter a **Name** and **Description**, pick a **Color**, and optionally a **Cover** (**Choose a cover…**, **Upload…**).
3. Turn on **Take the courses in order** if each course should open only when the one before it is complete.
4. Under **Courses**, click the box to search, select one or more courses, then **Add**. Drag them, or use the arrows, to set the order. Turn off **Required** on a course to make it optional. A path can hold up to 50 courses.
5. Choose a **Completion achievement** if finishing the path should earn a badge.
6. Select **Save**. If someone else changed the path meanwhile, **Load their version** shows theirs.

![The Edit learning path panel for Forklift Operator Qualification with call-outs on the name, the order switch, the course picker, the course list and the completion achievement](images/training-authoring/34-path-editor.png)

*Figure 8 — The path editor. The first two courses are required, the third is optional, and the courses can be taken in any order.*

1. **Name**.
2. **Take the courses in order**.
3. The course picker and **Add**.
4. The course list: drag to reorder, the **Required** switch, the arrows and the remove cross.
5. **Completion achievement**.

**Archive** hides a path (turn on **Show archived** to see it and **Restore** it). A path is complete when every required course in it is complete. People with **Read** only see the published courses in a path.

### Prerequisites

The **Prerequisites** table shows which courses require others first. It lists only courses that already have prerequisites until you turn on **All courses**. Select a course, or **Add a prerequisite**, to edit its list (up to 10, no loops). The same list is on each course's Settings tab. A learner who has not finished a prerequisite cannot start the course and is told which courses to finish first.

## Achievements (badges)

Achievements are badges people earn. They show on the kiosk and on each person's transcript.

![The Achievements page with six badge cards and filters for All, Automatic and Manual](images/training-authoring/35-achievements.png)

*Figure 9 — Training → Achievements.*

1. The filter: **All**, **Automatic** and **Manual**, with counts.
2. A badge card: its medal, name, description, the rule in plain words, whether it is **Automatic** or **Manual**, and an **Active** switch. An inactive badge is greyed out. The footer names the learning path that awards the badge; otherwise it reads "Not awarded yet" (or "Inactive"). **Note**: that footer is fixed wording, not a count, so it can read "Not awarded yet" for a badge people have earned. **Awarded badges** (below) is the reliable list.
3. **New achievement** opens the editor.

### Create an achievement

1. Select **New achievement**.
2. Enter a **Name** and **Description**, choose an **Icon** and a **Color** (a swatch or a hex code). The preview updates as you type.
3. Choose **Earned when**, and fill in the extra field it asks for.
4. Leave **Active** on. An inactive badge stays defined but is not awarded.
5. Select **Save**. **Archive** retires a badge.

![The Edit achievement panel with call-outs on the preview, the icon grid, the Earned when rule and the Active switch](images/training-authoring/36-achievement-editor.png)

*Figure 10 — Editing the Onboarding Complete badge.*

1. The live preview of the medal, name and rule.
2. The **Icon** grid (30 icons), followed by **Color**.
3. **Earned when** and the extra field it asks for.
4. **Active**.

| Earned when | Kind | Extra field |
|---|---|---|
| **Awarded by a trainer or admin** | Manual | None |
| **Completes a course** | Automatic | The course |
| **Completes every course in a category** | Automatic | The category (it needs at least one published course) |
| **Completes a learning path** | Automatic | The path |
| **Scores 100% on a final exam** | Automatic | Any exam, or one course |
| **Passes a final exam on the first try** | Automatic | Any exam, or one course |
| **All required training on time for a number of months** | Automatic (checked nightly) | 1 to 60 months |
| **Completes a number of courses** | Automatic | 1 to 500, optionally in one category |

Automatic badges are awarded by the app when a completion or an exam result is recorded, and a nightly check catches any that were missed. Each person earns each automatic badge once. A learning path with a **Completion achievement** also awards that badge when the path is finished, whatever the badge's own rule.

Optionally, an Odoo server can mirror earned achievements as badges on the employee in Odoo (Administration → Settings → Training, Odoo write-back; see [Training: Administration and Odoo](47-training-administration-and-odoo.md)). This needs Odoo and is **UNVERIFIED LIVE**.

### Awarded badges

**Training → Awarded badges** lists every badge earned, newest first (the latest 500), within the departments you can see. Filter by badge or search for a person; **Only this person** narrows the list to one person.

![The Awarded badges list with a call-out on the badge filter, the table and Award manually](images/training-authoring/37-awarded-badges.png)

*Figure 11 — Awarded badges. The Safety Champion row was given by hand and shows its reason.*

1. The badge filter and, beside it, the person search.
2. The list: badge, person (with department), **How** (automatic with the rule that fired, or manual with who gave it), **Reason** and the date.
3. **Award manually**.

To give a manual badge, select **Award manually**.

![The Award manually panel with call-outs on the badge, the person search and the reason](images/training-authoring/38-award-manually.png)

*Figure 12 — Award manually.*

1. **Badge**: only badges that are "Awarded by a trainer or admin" and active appear.
2. **Person**: type a name or department. Only people in your departments are listed.
3. **Reason**: 5 to 500 characters. It appears on the person's transcript and cannot be edited later.

The same badge can be given again. If no manual badge exists yet, the page says to create an achievement that is "Awarded by a trainer".

## Covers

A cover is the picture on a course or path card. Without one, a card uses the course colour and its icon, which is a normal look. You pick a cover from a gallery of 30 built-in illustrations plus every picture an author has shared, or upload your own.

### The Cover Library

**Training → Cover Library** (new in 26.10) shows the whole gallery on its own page, so you can browse it and add pictures without opening a course.

![The Cover Library with call-outs on the search box, the category chips, the upload area and a built-in cover](images/training-authoring/39-cover-library.png)

*Figure 13 — Training → Cover Library.*

1. **Search covers** by name or keyword (for example "forklift", "chemical" or "PPE").
2. Category chips: **Safety**, **PPE**, **Equipment**, **Shop Floor**, **Emergency**, **IT** and **HR & General**, plus any category you create.
3. **Add covers to the library**: drop one or many pictures (JPEG, PNG, WebP or GIF), or select **Choose images…**. Each one uploads and is shared with every author straight away, labelled from its file name.
4. The cards. Built-in covers are marked **Built-in** and cannot be changed. A cover someone shared shows "Shared by" and the person's name.

Right after an upload, each picture gets its own row with a form to rename it, choose its category (or **+ New category…**), pick its tint and **Save**. Later, **Edit** on a card does the same, and **Remove** takes it off the gallery. Only the person who shared a cover, or an administrator, can edit or remove it. Removing a cover only takes it off the picker's list: courses already using it keep it, and the picture itself is not deleted.

The demo server cannot display uploaded files, so this guide shows only built-in covers.

### Choosing a cover in a course or path

In the course builder open **Add a cover** (or **Change cover**) under the picture in the side panel and choose **Choose from the gallery…**, or select **Choose from gallery** on the Settings tab. In the path editor use **Choose a cover…**. The New course window has **Change cover** too.

![The cover picker on the Gallery tab with call-outs on the tabs, search, category chips, the preview and the tint colours](images/training-authoring/40-cover-picker.png)

*Figure 14 — The cover picker, Gallery tab.*

1. The two tabs, **Gallery** and **Upload your own**.
2. **Search covers**.
3. Category chips.
4. **Preview** of the card with the chosen picture. Choosing a tile only previews it.
5. **Tint**: the soft colour behind the picture. Picking a gallery cover also picks that cover's own tint; choose another swatch, or **Custom**, to override it.

Select **Use this cover** to apply it, **Cancel** to leave things as they were, or **Remove cover** to go back to the colour and icon.

![The cover picker on the Upload your own tab with the drop area](images/training-authoring/41-cover-picker-upload.png)

*Figure 15 — Upload your own.*

On **Upload your own**, drop or choose an image. A wide picture (16:9) fills a card best, and a PNG with a transparent background sits on the tint like the built-in art. After an upload you can give the picture a label and a category, and it joins the shared gallery for every other author as well.

## Tips and good practice

- Put shared questions in the Question Library and draw a few per attempt, so people rarely see the same exam twice.
- Mark only truly essential questions as **Critical**: a single miss fails the attempt.
- Give safety exams a time limit and fewer attempts; use unlimited quick checks for learning.
- Write an explanation for every question. It is what learners read when they miss one.
- Finish edits to shared banks before you publish the courses that use them.
- Use a path with **Take the courses in order** for onboarding, and attach an achievement so completion is recognised.
- Give uploaded covers a clear label and the right category; other authors search the gallery by those words.

## Related guides

- [Training: Overview and Permissions](40-training-overview-and-permissions.md)
- [Training: Courses and Content](41-courses-and-content.md)
- [Training: Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md)
- [Training: Administration and Odoo](47-training-administration-and-odoo.md)
