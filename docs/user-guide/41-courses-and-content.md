# Training: Courses and Content

This guide covers the authoring side of Training: creating a course or a required document, adding lessons, setting the rules, previewing, publishing and keeping the version history. Quizzes, the Question Library, learning paths, badges and cover pictures are in [Training: Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md). If you have not met Training yet, start with [Training: Overview and Permissions](40-training-overview-and-permissions.md).

| | |
|---|---|
| **Where to find it** | Sidebar → **Training** → **Courses**. |
| **Who can use it** | Permission **Training**. **Read** lists published courses and previews them. **Modify** creates and edits courses, quizzes and question banks and sees drafts. **Full** also publishes, archives, restores, deletes drafts and manages categories, for every department. |
| **Turn it on** | An administrator switches on **Show Training (LMS)** under **Administration → Settings → Modules**. |

## What it's for

- **Training courses**: sections of lessons, with quizzes and an optional final exam. Employees take them on a kiosk tablet or a PC.
- **Required documents**: a policy or procedure that people read and sign, such as an Acceptable Use Policy.
- **Versions**: every time you publish, the course becomes a new, permanent version, so you can always show what an employee was taught and when.

Your work is a private draft until someone with **Training Full** publishes it. Employees never see a draft.

## A quick tour

### The Courses list

![The Courses list with call-outs on the New course button, the template strip, the statistics, the filters and a course card](images/training-authoring/07-courses-list.png)

*Figure 1 — Training → Courses. Cards use the course colour and an icon when a course has no cover picture.*

1. **New course** creates a course. The arrow beside it offers **Training course**, **Required document** and **From template…**.
2. **Start from a template** shows four common templates (**Required document**, **Toolbox talk**, **Safety course + quiz**, **Equipment certification**). **Hide templates** collapses the strip; the same choices stay under **New course ▾ → From template…**.
3. Statistics: **Published**, **Drafts & unpublished changes**, **Required documents** and **Question Library: questions** (a link to the library). People with **Read** see fewer tiles.
4. Search and filters: **All / Training / Documents**, **Status**, **Sort** (**Recently edited**, **Name**, **Most lessons**), the course count, and the grid and list icons. Under them are category chips with counts, **Manage categories…** (Full), **Filter by tag** and the **Mine** switch (courses where you are the Responsible person).
5. A course card. It shows the kind (**Training** or **Document**), the code, the status, the version, the number of lessons, the estimated time, **Exam** when there is a final exam, and the tags. Once training is assigned it also shows how many people are required, current and overdue. The **...** menu has **Edit**, **Preview**, **Duplicate**, **Archive** or **Restore**, and **Delete draft**.

![The course list view with call-outs on the Status filter and the list icon, showing an archived course, a published document and a draft](images/training-authoring/08-courses-list-view.png)

*Figure 2 — List view (2) with **Status: All** (1). The Archived course is hidden under the default **Active** filter.*

The **Status** filter has **Active** (everything not archived), **Published**, **Never published**, **Unpublished changes**, **Archived** and **All**. The amber number beside **Courses** in the sidebar counts drafts and courses with unpublished changes.

### The course builder

Select a card, or **Edit** in its menu, to open the builder.

![The course builder for Cybersecurity Awareness with call-outs on Preview, Publish, the tabs, a section and the side panel](images/training-authoring/11-course-builder.png)

*Figure 3 — The builder, Content tab.*

1. **Preview** shows what learners will see (see [Preview a course](#preview-a-course)).
2. **Publish** (Full only) turns the draft into a new version. It stays grey while there is nothing new to publish (its tooltip says "No changes since Version N").
3. The three tabs: **Content**, **Settings** and **Versions**.
4. A **section** groups lessons. Each lesson row shows its type, length and, for example, **Quick check · 2 Qs**. Drag the grip to reorder.
5. The side panel (below).

The course name at the top is an input: click it to rename. The header also shows the status, **Unpublished changes** when the draft is ahead of the live version, and a line such as "Learners still see Version 2 until you publish."

![The side panel of a draft course showing the To do card, Languages, Versions and Quick add](images/training-authoring/12-builder-side-panel.png)

*Figure 4 — The builder for a draft course: To do, Languages, Versions and Quick add.*

1. **To do** lists what still blocks publishing and has a progress bar ("4 of 5 lessons ready"). **Check again** refreshes it. A line such as "1 lesson has nothing in it yet" offers **Remove empty lessons**, useful after starting from a template.
2. **Languages** shows which languages the course offers and whether each is complete.
3. **Versions** shows the draft and the latest published versions. **See all** opens the Versions tab.
4. **Quick add** adds a lesson of a given type at the end of the last section.

The ... menu in the header has **Duplicate**, **Archive…** and **Delete draft…** (Full), **Copy course UID** and, when more than one language is enabled, **Change default language…**. The **Course** card at the top of the side panel holds the cover, kind, category, validity, time, order, sign-off and tags; **Edit details** jumps to the Settings tab.

If a lesson was copied from the Knowledge Base, or a quiz draws from a shared bank, small pills appear in the header when the original changes: **KB changed**, **Question bank changed**. **Video needs a check** appears when a video could not be verified.

## Common tasks

### Create a course

1. Go to **Training → Courses** and select **New course**.
2. Pick a starting point on the left: **Start from scratch** (a blank training course or a required document), **Templates** or **Safety starters**. The middle shows the outline you will get.
3. Type the **Name**, choose a **Category**, and turn on **Add Spanish** if you will translate it. **Change cover** opens the picture gallery (see [the cover picker](42-quizzes-question-library-paths-badges-and-covers.md#choosing-a-cover-in-a-course-or-path)).
4. Select **Create course**. The builder opens with your draft.

![The New course window on the Safety starters tab with call-outs on the rail, the outline cards, the name, the cover and Create course](images/training-authoring/09-new-course.png)

*Figure 5 — New course. Nothing is created until you select **Create course**.*

1. The left rail: **Start from scratch**, **Templates** and **Safety starters**.
2. Outline cards. Selecting a card shows its sections and lessons; the selected card has a tick.
3. **Name** (required).
4. **Change cover** (the gallery picture the course will use).
5. **Create course**.

Templates give you titles and short hints, not finished content: you write every word. The safety starters (Hazard Communication, Lockout/Tagout, PPE, portable fire extinguishers, forklift operator, overhead crane) also suggest a regulation reference and how long the training stays valid, shown under the name. Confirm that these apply to your site.

Categories group courses in the list. A **Full** user manages them from **Manage categories…** on the Courses page: each has a colour and an icon, and **Archive** retires one without touching the courses in it.

![The Categories panel listing Safety, Equipment, Quality, HR & Policy, IT and Other with a New category form](images/training-authoring/10-category-manager.png)

*Figure 6 — Manage categories… (Full).*

### Build the content

1. In the builder, select **Add content** inside a section, or a tile under **Quick add**. **Add section** below the list adds another section.
2. Choose a **Content type**, type a **Title**, and fill in the content.
3. Select **Done**, or **Done & add another**.

Nothing is saved until you give the content a title ("Type a title to start. Nothing is saved before that."), and everything after that saves automatically. If you close a window with nothing in it, no lesson is left behind. **Upload files…** (on a section, or at the top of the list) turns files into lessons in one go: a PDF becomes a **Document**, an MP4 or MOV a **Video**, a picture an **Image** and a Word file an **Article**. Progress shows in an Uploads tray.

![The Add content window on the Video type with call-outs on the title, the type tiles, the source switch, Check link and Must watch](images/training-authoring/13-add-video.png)

*Figure 7 — Add content, Video type.*

1. The title. Required before anything saves.
2. The **Content type** tiles. You can change the type until you save.
3. The source: **Upload MP4**, **YouTube** or **Vimeo**.
4. **Check link** looks the video up. Press play once to confirm it works.
5. **Must watch**: how much counts as watched (50% to 100%, default 90%). The next lesson stays locked until then, and skipping ahead does not count.

![The Add content window on the Document type with call-outs on the type tile, the drop zone and the Needs lessons above switch](images/training-authoring/14-add-document.png)

*Figure 8 — Add content, Document type.*

1. The **Document** tile.
2. The drop zone. It states the limits that apply (in the demo, "Up to 50 MB · 150 pages").
3. **Needs lessons above** in the side panel (documents only).

The six content types:

| Type | What you provide |
|---|---|
| **Article** | Text written in the editor (headings, lists, tables, pictures). You can **Import from KB** (shown only when the Knowledge Base is on and you can read it; it makes a copy, and the lesson shows **KB changed** when the article is edited later) or **Import Word (.docx)**. |
| **Document** | A PDF, shown to learners page by page. The size and page limits come from the Training settings (General & media; the demo allows 50 MB and 150 pages). RivetIT turns each page into a picture with the poppler PDF tools on the server; if they are missing, PDF uploads fail. For PowerPoint or Excel, save as PDF first. |
| **Video** | An uploaded MP4 or MOV (H.264 or HEVC), or a YouTube or Vimeo link. Live streams and Premieres cannot be used. Uploaded videos can have a caption file (.vtt or .srt). |
| **Image** | A photo or diagram (JPG, PNG, WebP or GIF) with a **Caption**. Learners can pinch to zoom. |
| **Quiz** | Graded questions. Turn on **Final exam (must pass to finish)** to make it the course exam (one per course). See the quiz section of the [next guide](42-quizzes-question-library-paths-badges-and-covers.md#quizzes-and-final-exams). |
| **Acknowledgment** | A short statement that people sign during the course. Options: **Require finger signature** and **Require PIN**. |

The content window has five tabs.

![The Edit content window for the article Spotting phishing emails with call-outs on the title, the tabs, Import from KB, Preview as learner and Done](images/training-authoring/15-content-article.png)

*Figure 9 — The content window for an Article lesson.*

1. The title and, once saved, the section it sits in.
2. The tabs.
3. **Import from KB** and **Import Word (.docx)**.
4. **Preview as learner** shows this lesson the way it appears on the tablet.
5. **Done** closes the window. **Delete** removes the lesson from the draft; an **Undo** appears for a few seconds.

- **Content**: the material itself.
- **Description**: text shown above the lesson.
- **Resources**: checklists, safety data sheets, forms and links people can open from the lesson (**Upload file…**, **Add link**).
- **Quick check**: a few questions right after the lesson.
- **Settings**: see below.

![The Quick check tab showing the switch and two questions](images/training-authoring/16-quick-check.png)

*Figure 10 — Quick check. It does not count toward completion; people see the explanation for anything they miss.*

![The lesson Settings tab showing Responsible, Duration, Required, Open without starting the course and Section](images/training-authoring/17-lesson-settings.png)

*Figure 11 — The lesson's Settings tab.*

Lesson settings: **Responsible** (who keeps it up to date), **Duration** (automatic, from the word count or video length, unless you type your own; **Reset** returns to automatic), **Required**, **Open without starting the course**, and **Section**. Documents also have **Needs the lessons above finished** and **Allow download**; videos have **Minimum watch**.

A lesson marked **Required** must be finished to complete the course. **Open without starting the course** lets a learner open the lesson from the course page before starting, and it is never locked by **Take lessons in order**. **Needs the lessons above finished** is on by default for documents: in an in-order course the document stays locked until every required lesson above it is done. Turn it off for a reference sheet people may open at any time.

To reorder, drag a lesson or section by its grip. A lesson's menu also has **Duplicate**, **Move up**, **Move down** and **Move to section**. A section's menu has **Add content**, **Upload files…**, **Rename**, **Move up**, **Move down** and **Delete**; deleting a section that has lessons asks whether to keep the lessons (they move to the section above) or delete them too, and offers **Undo**.

### Change course settings

Open the **Settings** tab. Every field saves on its own, and each card shows its own save indicator.

![The Settings tab showing Basics and the start of Languages](images/training-authoring/18-course-settings.png)

*Figure 12 — The Settings tab, Basics.*

| Card | Fields |
|---|---|
| **Basics** | **Name**, **Code** (must be unique), **Summary** (shown on the card), **Description** (shown on the course page before someone starts), **Category**, **Tags**, **Cover** (**Choose from gallery**, **Upload…**, **Remove**, and the **Tint** colours), **Responsible** (the person the **Mine** filter uses). |
| **Languages** | Shown when more than one language is enabled. **Offer Spanish** and **Spanish required for this course**. If Spanish is required, publishing is blocked until every lesson and quiz is translated. If not, an unfinished translation is left out and the course publishes in English only. |
| **Learning flow** | **Take lessons in order** (each lesson opens when the one before is done) and **Estimated time** (automatic, or type your own). |
| **Prerequisites** | Courses people must complete first. Up to 10; a loop (A needs B, B needs A) is refused. The same list is on **Training → Learning Paths**. |
| **Certification** | **Full** only. **Send this course to Odoo as a certification** maps the course to a skill in Odoo. An administrator must already have set up an Odoo certification type. This needs an Odoo server: **UNVERIFIED LIVE**. |
| **Completion rules** | Collapsed by default; see below. |
| **Danger zone** | **Archive…** and, for a course that was never published, **Delete draft…** (Full). |

![The lower Settings cards with call-outs on Learning flow, Prerequisites, Certification and Completion rules](images/training-authoring/19-course-settings-flow.png)

*Figure 13 — Learning flow (1), Prerequisites (2), Certification (3), Completion rules (4) and the Danger zone below them.*

Completion rules are used when assignments are made and when records are kept. They decide what "done" means:

![The Completion rules card for the Forklift Safety Refresher, with qualification, practical evaluation and checklist](images/training-authoring/20-completion-rules.png)

*Figure 14 — Completion rules for a qualification with a hands-on evaluation.*

- **Sign to finish the course** and a **Completion statement** (left empty, people sign the default statement shown in grey). This is one signature at the very end and is separate from an Acknowledgment lesson; most courses need only one of the two.
- **Valid for (months)** (empty means it never expires), **Remind before expiry (days)** and **Regulation reference**.
- **Qualification**: completing it qualifies someone for a job or a machine.
- **Parts of the course**: **Online lessons**, **Classroom session**, **Practical evaluation** and **External only (card from an outside trainer)**; **Finish all parts within (days)**; **Trainer can sign off parts**.
- **Practical evaluation checklist**: one item per line. Start a line with `*` when missing it fails the evaluation. A course with a practical evaluation cannot be published without a checklist.

Pass marks, attempts and time limits are set on each quiz, not on the course.

### Create a required document

Use **New course ▾ → Required document**. A required document is always one document plus its acknowledgment, with an optional knowledge check.

![The required document builder with call-outs on the Document, Acknowledgment and Knowledge check steps](images/training-authoring/21-required-document.png)

*Figure 15 — A required document in three steps.*

1. **Document**: upload a PDF, or write or import the text as an article.
2. **Acknowledgment**: edit the statement people sign and choose **Require finger signature** and **Require PIN**.
3. **Knowledge check (optional)**: switch on **Add 3–5 questions** for a short quiz with no pass mark to fail.

Need sections, videos or an exam? Open the ... menu and choose **Duplicate as training course**.

### Preview a course

Select **Preview**. For a course that was never published it opens the draft. For a published course you choose **Preview the draft** or **Preview Version N**. People with only **Read** always see the published version.

![The learner preview of Cybersecurity Awareness inside an iPad frame, with call-outs on the Preview pill, Language, Device and Reset progress](images/training-authoring/22-preview-learner.png)

*Figure 16 — Preview as learner.*

1. The pill says **PREVIEW**, whether you are looking at the **Draft** or a **Version**, and "nothing is recorded".
2. **Language**.
3. **Device**: **iPad landscape**, **iPad portrait** or **Fit to window**.
4. **Reset progress** starts again.

Quizzes are graded in the preview only for **Modify** and above; with **Read** they are shown but not graded.

### Publish a course

Only **Full** users can publish. For an author, **Publish** is greyed out and its tooltip names who can publish.

1. Open the course and select **Publish** (or **Review & publish** on the Versions tab).
2. Wait a moment while the course is checked. The window shows **1 Readiness**, **2 What's changing**, **3 Change note** and, for a course that already has a version, **4 Retrain**.
3. Fix anything shown in red. Errors block publishing (for example an article with no text, a quiz with no questions, or a required language that is not finished). Warnings (**The final exam is not the last lesson**, an empty section, a language left out, a video that could not be re-checked) need you to tick that you reviewed them.
4. Write a **Change note** of 5 to 1,000 characters. The first version is pre-filled with "First version".
5. Optionally turn on **People who finished an earlier version must take it again** and set **Due within** days. When you publish with this on, new assignments are opened straight away.
6. Select **Publish Version N**.

![The Publish window with call-outs on Readiness, What's changing, the change note and Retrain](images/training-authoring/24-publish-ready.png)

*Figure 17 — A course that is ready to publish as Version 3. Call-outs 1 to 4 are the four sections of the window described in steps 2 to 5.*

![The Publish window for the Code of Conduct draft, blocked by one problem](images/training-authoring/26-publish-blocked.png)

*Figure 18 — One problem blocks this draft: the lesson "How to raise a concern" has no text. Select the message to jump to the lesson.*

Publishing makes the new version the one employees take. It cannot be edited or deleted afterwards; later edits stay in your draft until you publish again. Each publish is also written to Training's tamper-evident ledger.

### Read the version history

The **Versions** tab shows the **Draft** card and the **Published versions** timeline.

![The Versions tab with call-outs on the Draft card, Review and publish, and the timeline](images/training-authoring/23-versions.png)

*Figure 19 — Versions: the draft lists what changed since the live version.*

1. The **Draft** card lists the unpublished changes.
2. **Review & publish** (Full) opens the publish window.
3. **Published versions**: the timeline, newest first.

Each version lists its change note, languages, lesson count and question count (3). **Preview** opens that version, **Details** shows its fingerprint and integrity check, and **Compare to draft** lists what would change.

![The Compare to draft panel listing a changed course summary and a changed lesson](images/training-authoring/25-compare-draft.png)

*Figure 20 — Compare to draft.*

People who finished an earlier version stay current when you publish. You decide, with the retrain switch, whether anyone has to retake the course.

### Duplicate, archive, restore or delete

- **Duplicate** makes a private copy as a new draft, a good start for the next edition.
- **Archive…** (Full) hides the course from the list and makes it read-only. Published versions, media and records are kept, and open assignments for it are cancelled. Use the **Archived** status filter and **Restore** to bring it back.
- **Delete draft…** (Full) is only for a course that was never published. It removes every section, lesson and question in it and cannot be undone. A published course can only be archived.

![An archived course with a call-out on the Archived banner and the Restore button](images/training-authoring/27-archived-course.png)

*Figure 21 — An archived course is read-only until you select **Restore**. Call-out 1 is the banner and 2 is the **Restore** button (Full only).*

### Let learners read Knowledge Base articles

Learners on a kiosk can browse a **Knowledge base** page of how-to articles next to their courses. That list is not built in the course builder. It comes from the Knowledge Base: an article appears there only when its **Show on Training Portal** switch is **Yes** (it starts at **No**, and the field exists only while Training is on) and it is company-wide or belongs to the learner's department. This is independent of **Visible to Department Portal**. See [Knowledge Base](30-knowledge-base.md). **Import from KB** in an Article lesson is different: it copies the article text into the course.

## Reference

### What stops a publish

| Problem | Kind |
|---|---|
| A lesson with no content (an article with no text, a document, video or image with no file, an acknowledgment with no statement); a video link that has not been confirmed or is too short; a quiz with no questions, a question with no correct answer, two quiz sources that share questions or invalid quiz settings; a required document that is not exactly one document plus one acknowledgment; more than one final exam; a missing practical evaluation checklist; a required language that is not finished | Error: blocks publishing |
| The final exam is not the last lesson; a section with no lessons; a language left out because it is not required and not finished; a video that could not be re-checked online | Warning: tick **I've reviewed these warnings** |

### Limits

| Item | Limit |
|---|---|
| Prerequisites per course | 10 |
| Change note | 5 to 1,000 characters |
| Video "Must watch" | 50% to 100% |
| Upload sizes and PDF pages | Set in Training settings (each at most 95 MB); see [Training: Administration and Odoo](47-training-administration-and-odoo.md) |

## Tips and good practice

- Keep lessons short. Five short articles are easier to finish than one long one.
- Put the final exam last. Otherwise publishing warns you.
- Write a specific change note. It is what you and an auditor will read later.
- Give every course a **Responsible** person; the **Mine** filter uses it.
- Editing a shared Question Library bank marks every course that draws from it as having unpublished changes (see the next guide).
- Test with **Preview the draft** before you publish, including the quiz.

## Related guides

- [Training: Overview and Permissions](40-training-overview-and-permissions.md)
- [Training: Quizzes, Question Library, Paths, Badges and Covers](42-quizzes-question-library-paths-badges-and-covers.md)
- [Training: Assignments, Rules and Reminders](43-assignments-rules-and-reminders.md)
- [Knowledge Base](30-knowledge-base.md)
