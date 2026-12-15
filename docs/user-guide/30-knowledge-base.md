# Knowledge Base

The Knowledge Base is where IT keeps how-to articles, runbooks and quick fixes. Agents use it to solve the same problem the same way every time. Employees use the articles you choose to share through the Department Portal, so they can help themselves before they open a ticket. Learners on a training kiosk can browse the articles you switch on for the training portal.

| | |
|---|---|
| **Where to find it** | Sidebar → **Knowledge** → **Knowledge Base**. Inside a department workspace it is **Knowledge Base** in that department's own sidebar. Administrators also have **Administration** → **Settings** → **Knowledge Base** for the on/off switch, a summary and the archive. |
| **Who can use it** | Role permission **Knowledge base**: **Read** to browse and read articles, attachments and version history. **Modify** to write, edit, import, manage categories, set review dates, upload attachments and restore old versions. **Full** to also delete (archive) articles, attachments and categories. On a new installation the built-in Technician role gets **Modify**; an existing installation is not changed, so check the role under **Administration** → **Roles** (see [Users, roles and department logins](80-users-roles-and-department-logins.md)). |
| **Turn it on** | **Administration** → **Settings** → **Knowledge Base** → **Enable the Knowledge Base** (or **Show Knowledge Base** under **Modules**). It is on in a new installation. Turning it off hides the Knowledge Base from agents, employees, kiosk learners and search; existing articles are kept. |

## What it's for

- Write a fix once, and let every agent find it later.
- Share the safe articles (printing, passwords, VPN) with employees, so fewer tickets arrive.
- Keep internal runbooks, such as firewall changes or laptop imaging, visible to agents only.
- Give trainees a short list of guides on the training kiosk.
- Bring in documents you already have by importing Word, PDF or HTML files.
- Connect an article to the assets, services and domains it documents, so the article turns up on those pages (see [Link an article to other records](#link-an-article-to-other-records)).

There is no draft or published status. An article is live for everyone who may see it as soon as you save it. To keep it away from employees, set **Visible to Department Portal** to **No**. Kiosk learners only see an article when **Show on Training Portal** is **Yes**; that field starts at **No**. To take an article out of use without losing it, archive it (see [Archive or delete an article](#archive-or-delete-an-article)).

## A quick tour

![The Knowledge Base list with numbered call-outs on the main controls](images/knowledge/01-kb-list.png)

*Figure 1 — The Knowledge Base list. Articles are grouped under their category.*

1. **Categories** manages the category list (needs Modify).
2. **New** opens a menu: **Article**, or **Import** from **Word Doc**, **PDF** or **HTML**.
3. **Search Knowledge Base** looks in article titles and in the article text.
4. The category filter narrows the list to one category, or to **Uncategorized**. Beside it, **All Articles** limits the list to **Central (Company-wide)** articles or to one department. Inside a department workspace this second filter is not shown, because the list already shows that department's articles plus the Central ones.
5. Each article is a card: title, a short preview, chips that say who can see it, the date it last changed, and a **...** menu with **View**, **Edit** and **Delete**.

Each card carries up to three kinds of chip:

| Chip | Meaning |
|---|---|
| **Central** (blue) or a department name (grey) | The scope. **Central** belongs to the whole company and appears in every department's list. A department name means only that department's workspace lists it. |
| **Portal** (green eye) or **Staff only** (crossed-out eye) | **Portal**: employees can read it in the Department Portal. **Staff only**: agents only. |
| **Training** (blue graduation cap) | Shown on the training kiosk. It appears only while the Training module is on. |

A yellow **Needs Review** badge beside the title means its review date has passed. Use **Needs Review Only** to list only those articles. The list shows as many articles as your **Records per page** preference allows (10 by default), ordered by category name and then title, so a category can continue on the next page.

![The list filtered to the Network & Wi-Fi category, showing the Portal, Training and Staff only chips](images/knowledge/02-kb-category-filter.png)

*Figure 2 — Filtered to one category. (1) **Portal**: visible in the Department Portal. (2) **Training**: shown on the training portal. (3) **Staff only**: hidden from employees.*

## Common tasks

### Find an article

1. Type words from the title or the text into **Search Knowledge Base** and press Enter.
2. Or pick a category in the category filter.
3. Select the title of the card to open the article.

The **Search everywhere** box at the top of every page, and the command palette (**Ctrl K**), also find articles, next to tickets, people and credentials.

### Read an article

![An article page with numbered call-outs on the Details panel](images/knowledge/03-kb-article.png)

*Figure 3 — An article. The Details panel on the right controls who sees it and when it is next checked.*

The article text is on the left, under a breadcrumb that leads back to the list. When an article has four or more headings, an **On this page** card (8) appears above the details with a jump link for each heading. In the **Details** panel:

1. **Scope** shows **Central (Company-wide)** or the department that owns the article.
2. **Department Portal** shows **Visible** or **Hidden**.
3. **Training Portal** shows **Shown** or **Hidden**. The row appears only while the Training module is on. Change it with **Edit**.
4. **Review Schedule** shows the date the article should next be checked and the reviewer. Select the pencil to change it. **Last Updated** above it shows when the article was last saved.
5. **Edit** opens the editor. Its footer has the **Relationships** button.
6. **Version History** lists earlier versions. **Delete** beneath it archives the article (only with Full access).
7. **Attachments** lists files attached to the article. Each has **View**, **Download** and **Delete** in its menu.

The article's links to other records are not shown on this page; they live behind the **Relationships** button in the **Edit** pop-up (see [Link an article to other records](#link-an-article-to-other-records)). Pictures, tables and the interactive blocks described below are part of the article text.

### Create an article

1. Select **New** → **Article**. Inside a department workspace the department is already chosen.
2. Enter a **Title**.
3. Choose the **Department**: **Central (Company-wide)** for everyone, or one department.
4. Choose a **Category**, or leave **Uncategorized**.
5. Set **Visible to Department Portal** to **Yes** to share with employees, or **No** to keep it internal. New articles default to **Yes**, so check this every time.
6. Set **Show on Training Portal** to **Yes** if kiosk learners should read it. It defaults to **No**, and the field is offered only while the Training module is on.
7. Write the content, then select **Create Article**.

![The New Knowledge Base Article dialog with numbered call-outs](images/knowledge/04-kb-new-article.png)

*Figure 4 — New article. (1) Title, (2) Department, (3) Category, (4) Department Portal visibility, (5) Show on Training Portal, (6) editor mode.*

The editor has three tabs above it (6). **Rich Text** is the normal editor with headings, bold, italic, colour, links, lists, alignment, tables, pictures by web address, source code and full-screen. **Markdown** and **HTML** let you type or paste source; the app converts between the tabs when you switch. The **Markdown** tab is refused for an article that contains interactive blocks, because Markdown cannot hold them and would silently remove them; use the **HTML** tab instead.

The toolbar also has a **Reword** button. It asks the AI provider your administrator set up to rephrase the text, and works only when AI is configured. **UNVERIFIED LIVE:** this guide could not test it without a provider.

**Adding pictures.** The picture button accepts the address of an image that already exists. Its upload option does not work in this release: the app's own code notes that the upload endpoint returns a full web page instead of the small answer the editor expects, so the picture is not added. To get pictures into an article, import a Word, PDF or HTML file that contains them, or attach the image file to the article.

### Add interactive blocks

The **Interactive** button in the toolbar turns plain text into something readers can work through.

![The Interactive menu open in the editor toolbar](images/knowledge/05-kb-interactive-menu.png)

*Figure 5 — The Interactive menu.*

- **Checklist, steps, tabs or accordion** turns a list, or a new block, into tick boxes that remember each reader's ticks, guided steps with **Next** and **Back**, tabs, or collapsible sections.
- **Decision tree** builds a question-and-answer flow that ends in an answer.
- **Add a Copy button to this code block** puts a **Copy** button on a code block, handy for commands. This entry appears only while the cursor is inside a code block that has no Copy button yet.

Ticks and step positions are saved per reader, for agents and for employees in the portal. The app also notices when a step's wording has changed since someone ticked it and marks that tick. While you edit, interactive blocks show a dashed outline with a label; the guard behind them stops a stray Backspace from destroying a block.

![An interactive checklist with some steps ticked](images/knowledge/10-kb-checklist.png)

*Figure 6 — A checklist. The progress bar shows how many steps this reader has ticked. The Copy button sits on the code block.*

### Import a Word, PDF or HTML file

Select **New** and pick an option under **Import**.

![The New menu with the Article and Import options](images/knowledge/06-kb-import-menu.png)

*Figure 7 — The New menu. (1) Article, (2) Word Doc, (3) PDF, (4) HTML.*

![The Import Word Document dialog](images/knowledge/07-kb-import-word.png)

*Figure 8 — Import Word Document. Title, department, category and portal visibility work as they do for a new article.*

1. Choose the file. Leave **Title** blank to use the file name.
2. Set **Department**, **Category** and **Visible to Department Portal**.
3. Select **Import Document** (or **Import PDF**, **Import**), and open the new article to check it.

What to expect:

| Import | Limits | What comes across |
|---|---|---|
| **Word Doc** | One `.docx` file (not the old `.doc`), up to 32 MB or your server's upload limit if that is lower; up to 100 pictures | Headings, lists, tables, links and pictures. Fonts, colours, columns, text boxes, footnotes and page headers and footers are dropped. |
| **PDF** | Up to 32 MB and 200 pages; longer files are cut off at page 200 | Text, bold, italic, headings, lists and pictures. Tables and columns become plain paragraphs. A scanned PDF with no text cannot be imported (there is no OCR); attach it instead. Needs the `poppler-utils` package on the server, and the dialog says so when it is missing. |
| **HTML** | One `.html` or `.htm` file, up to 50 MB; only the page itself (pictures saved in a folder beside it do not come across) | **Convert** makes editable article text and turns collapsible sections, tabs and task lists into interactive blocks. **Keep the whole page, running, in a sandboxed frame** keeps a calculator or form intact; it needs a name and a one-line description so people can find it. Scripts are removed when converting. |

The file itself is not kept, only the converted article. Always read the result: warnings from the importer appear in the message after the import. The PDF dialog's heading reads "Import Word Document" even though it is the PDF importer.

### Attach a file

1. Open the article and select **Upload Attachment** in the **Attachments** card.
2. Choose a file and select **Upload**.

Common types are accepted: images, PDF, text, Word, Excel, PowerPoint, OpenDocument, CSV, ZIP, audio and video, and `.ovpn`. The file is limited by your server's upload size. Employees see the attachments of a portal-visible article with **View** and **Download**. Deleting an attachment needs Full access.

### What readers need to know about pictures and attachments

Pictures inside an article and attachments are not public web addresses. They load through a protected address and the app checks, every time, that the reader is signed in, has Knowledge base access and may see the article's department. In practice:

- A picture or attachment link copied out of an article does not work for someone who is signed out or lacks access.
- Employees see pictures and attachments through the portal, and only for articles that are **Visible** to their department. Kiosk learners see them only for articles shown on the training portal.
- Do not save a picture's address somewhere else and expect it to keep working.

### Link a credential from an article

Type `[[credential:` followed by the credential's number and `]]` where the button should appear, for example `[[credential:132]]`. Agents then see a **Reveal linked credential** button that opens the credential (see [Credentials, printers and network drives](31-credentials-printers-and-network-drives.md)). The credential's own permissions still apply. The number is not shown on the Credentials page; administrators can read it from the API (**Administration** → **API Docs**).

![The Firewall Change Procedure article with the Reveal linked credential button and the Needs Review badge](images/knowledge/11-kb-credential-button.png)

*Figure 9 — (1) The **Reveal linked credential** button. (2) The **Needs Review** badge.*

Only use this in internal articles. The employee portal does not turn the token into a button, so employees would see the raw `[[credential:...]]` text.

### Link an article to other records

New in 26.10. A link ties the article to the records it explains. The links are managed from the **Relationships** button at the left of the footer of the article's **Edit** pop-up (since 26.10.84 there is no Relationships card under the article text).

![The Edit pop-up of an article with the Relationships button](images/knowledge/39-kb-edit-relationships-button.png)

*Figure 10 — The article **Edit** pop-up. (1) The **Relationships** button.*

![The Relationships pop-up of an article](images/knowledge/33-kb-relationships.png)

*Figure 11 — The Relationships pop-up. (1) **Referenced by** lists records that point at this article, here an asset that this article documents. (2) The link form starts with the **Relationship** choice. (3) **Link** saves the link.*

1. Select **Edit** on the article, then **Relationships**. A second pop-up opens on top of the editor; close it to carry on editing.
2. The pop-up lists what the article links to, what refers to it and what depends on it, with the link form underneath (adding a link needs Knowledge base **Modify**).
3. Choose a **Relationship** (**depends on**, **runs on**, **supported by**, **documented by** or **related**), the **Type** of record (asset, software, vendor, document, KB article, service, network, domain, certificate, credential, contact, location or ticket), search for it, pick it, add an optional **Note** and select **Link**.
4. To remove a link, select the unlink icon at the end of its row.

A central article (no department) can be linked to a record of any department. A department article can only be linked to records of the same department. Rows labelled "from ..." are read-only and come from the older link lists; you cannot unlink those here. Both sides of the link see it: the asset page shows this article as "documented by". See [Assets](32-assets.md#relationships).

### Edit an article

1. Open the article and select **Edit**, or use **...** → **Edit** on the card.
2. Change the fields or the text, then select **Save Changes**.

Every save first stores the previous text as a version (see below).

### Set a review date

![The Review Schedule dialog](images/knowledge/32-kb-review-schedule.png)

*Figure 12 — Review Schedule. (1) The date after which the article is flagged. (2) The reviewer.*

1. In the **Details** panel select the pencil next to **Review Schedule**.
2. Choose a **Review Due Date** (1) and a **Reviewer** (2), then **Save**.

After that date the card and the article show **Needs Review**. Use **Needs Review Only** on the list to find them. The flag clears when you set a review date in the future, so set a new date after you check the article. The reviewer is recorded for reference; the app does not send reminders for KB articles. Documents (not KB articles) notify the team on their review date (a nightly job, on by default); see [Networks, racks, services, contracts and files](34-networks-racks-services-contracts-files.md#files).

### Show an article on the training kiosk

Kiosk learners have their own read-only Knowledge base, opened from the **Knowledge base** tile on **My training** (see [The learner and trainer experience](46-the-learner-and-trainer-experience.md)). An article reaches it only when you switch it on.

1. Open the article and select **Edit**, or use **...** → **Edit** on the card.
2. Set **Show on Training Portal** to **Yes** and select **Save Changes**.

The field is offered only while the Training module is on, and it starts at **No** for every new article, imported or typed. Imports have no field for it; open the new article and edit it. The switch is separate from **Visible to Department Portal**: an article can be on the kiosk and hidden from the Department Portal, or the other way round.

A learner sees an article only if all of these are true: **Show on Training Portal** is **Yes**, it is **Central** or belongs to the learner's own department, and it is not archived. A learner who belongs to no department sees no Knowledge base tile. On the kiosk the articles are grouped by category, with a search box that looks in titles and text. Interactive blocks work but nothing is saved, because a kiosk learner has no portal session, and attachments are offered as downloads under **Files**. The **Reveal linked credential** button does not appear for learners.

### Use version history

![The version history of an article](images/knowledge/08-kb-version-history.png)

*Figure 13 — Version history. (1) The live article is marked **Current**. (2) **View** opens a read-only copy. (3) **Restore** brings it back.*

Each time someone saves an edit, the app stores the text the edit replaced as a numbered version. The list shows the version number, who saved the edit and when. The current article is the first row, marked **Current**, with a **Back to article** button; it is always newer than version 1.

1. Select **Version History** on the article.
2. Select **View** to read an old version.
3. Select **Restore** and confirm to bring the text back.

![A read-only view of version 1 of an article](images/knowledge/09-kb-version-view.png)

*Figure 14 — Viewing an old version.*

Restore only replaces the article text. The title, department, category and portal visibility stay as they are. The text you are replacing is saved as a new version first, so a restore can itself be undone.

### Manage categories

Select **Categories** on the list.

![The Manage Knowledge Base Categories dialog](images/knowledge/12-kb-categories.png)

*Figure 15 — Categories. Each row has a **...** menu with **Edit** and **Delete**.*

1. Select **New Category**.
2. Enter a **Name**. **Parent Category** and **Department** are optional; **Department** defaults to **Central (Company-wide)**.
3. Select **Create Category**.

The list still groups articles by the category they are in; the parent only organises the category dialog. Deleting a category needs Full access; its articles move to **Uncategorized**.

### Archive or delete an article

The **Delete** button on an article, and **Delete** in the card menu, do not erase anything. They archive the article: it disappears from the agent list, the portal, search and the API, and its text, attachments and versions stay on disk. Deleting needs Full access. The message says "deleted", but nothing is lost.

Administrators can bring an article back or remove it for good under **Administration** → **Settings** → **Knowledge Base**, where the **Archived** number opens the archive.

![Administration, Knowledge Base settings with the counts and the Archived number](images/knowledge/13-kb-settings.png)

*Figure 16 — Administration → Settings → Knowledge Base. It shows the on/off switch, where the Knowledge Base appears, and counts for articles, department-visible, internal only, central library, categories and archived. A warning links to the articles past their review date.*

![The archive page with Verify, Restore and Delete](images/knowledge/14-kb-archive.png)

*Figure 17 — Archived articles. **Verify** previews the text, **Restore** puts the article back exactly where it was, **Delete** removes it permanently with its attachments and versions.*

Permanent deletion cannot be undone.

## How employees find articles

Employees open **Knowledge Base** in the top bar of the Department Portal (see [Employee portal](70-employee-portal-for-employees.md)). It appears when the Knowledge Base module and the Department Portal are both on. They see an article only if all of these are true: **Visible to Department Portal** is **Yes**, it is **Central** or belongs to their own department, and it is not archived. The **Show on Training Portal** switch has no effect here. Internal articles do not appear, and opening their address sends the employee back to the list. Each card shows the title, a preview, the date it last changed and a **View** button; search looks in titles and article text. Each portal read of an article is counted for the "popular articles" list on the employee home page; the administrator preview does not count.

![The portal Knowledge Base as one department sees it](images/knowledge/15-kb-portal.png)

*Figure 18 — The portal, shown through **Administration** → **Settings** → **Portal Preview** (read-only). (1) The search box. (2) The **Central** badge marks company-wide articles; the department's own articles carry no badge. The portal shows no Portal or Staff only chips, because every listed article is visible to that department.*

## Reference

| Field | Meaning |
|---|---|
| **Title** | Up to 255 characters. |
| **Department** | **Central (Company-wide)** or one department. Agents restricted to some departments cannot open articles of other departments. |
| **Category** | One category, or **Uncategorized**. |
| **Visible to Department Portal** | **Yes** shows the article to employees of the department (or every department if Central). **No** keeps it for agents. Defaults to **Yes**. |
| **Show on Training Portal** | **Yes** shows the article to kiosk learners of the department (or every department if Central). Defaults to **No**. Offered only while the Training module is on. |
| **Review Due Date / Reviewer** | Optional. After the date the article is flagged **Needs Review**. |
| **Version** | Number and time of an earlier saved text. |
| **Archived** | Hidden from every list; restorable by an administrator. |

| Action | Permission level |
|---|---|
| Read articles, view versions, view or download attachments | Read |
| Create, edit (including both portal switches), import, set review, categories (create or edit), upload attachment, restore version, link records | Modify |
| Delete (archive) an article, delete an attachment, delete a category | Full |
| Archive page, Knowledge Base settings | Administrator |

## Tips and good practice

- Write for the reader. Start with what they want to do, then give numbered steps.
- Decide visibility when you create the article. A runbook with a firewall change plan belongs at **No** for both **Visible to Department Portal** and **Show on Training Portal**.
- Switch on **Show on Training Portal** only for short, general guides that suit a shared kiosk, such as Wi-Fi, VPN and password advice.
- Put a **Review Due Date** on anything that names a product, version or price, and follow up on **Needs Review**.
- Use **Central** unless only one department cares. Department articles keep other departments' lists short.
- Use headings: a long article with four or more gets the **On this page** jump list for free.
- Link the article to the asset or service it explains, so the person on that page finds the fix.
- Try an import on a copy first and read the result. Imports keep headings and lists reliably, other layout only sometimes.
- Prefer attaching large or scanned files over importing them.

## Related guides

- [Credentials, printers and network drives](31-credentials-printers-and-network-drives.md)
- [Assets](32-assets.md)
- [Employee portal](70-employee-portal-for-employees.md)
- [The learner and trainer experience](46-the-learner-and-trainer-experience.md)
- [Users, roles and department logins](80-users-roles-and-department-logins.md)
- [Settings reference](90-settings-reference.md)
