# Price Quotes

Price Quotes are a small tool for giving a department a price. Pick the department, give the quote a title, list what is included as free-text lines with a quantity and a unit price, then move the quote through **Draft**, **Sent**, **Accepted** or **Declined** as the conversation goes. A strip of four counters on the list shows how much is waiting at each stage.

New in 26.10: Price Quotes replace the quote, invoice and payment screens of earlier releases. This edition has no billing. A price quote is a record you keep and print; it does not create an invoice, take a payment, apply tax or talk to an accounting system.

| | |
|---|---|
| **Where to find it** | Sidebar → Infrastructure → **Price Quotes** (all departments). Inside a department workspace: **Price Quotes** under Support, which shows that department's quotes only. |
| **Who can use it** | Role permission **Departments**. **Read** to see the list and open a quote and print it. **Modify** to create, edit, change the status, add, edit and remove lines, archive and restore. There is no delete, so **Full** adds nothing. A login limited to some departments sees only those departments' quotes. |
| **Turn it on** | Nothing to enable. It is always available to roles that hold the Departments permission. |

## What it's for

- Give a manager a price for a laptop refresh, a new switch or a cabling job, in minutes.
- Keep a short history of what you quoted, to whom, and what happened to it.
- See at a glance how many quotes are still open (**Sent**) and what they add up to.
- Print or save a quote as a PDF to attach to an email.

It is deliberately light. There is no product catalogue, no tax, no discount, no expiry date, no approval, no email sending and no link for the department to accept or decline. If you need a customer-facing invoicing flow, use your accounting system; this tool is the internal "what will it cost?" sheet.

## A quick tour

![The Price Quotes list with numbered call-outs](images/quotes/01-quotes-list.png)

*Figure 1 — The Price Quotes list.*

1. **New Quote** opens the create form (needs Modify).
2. **Search Quotes** looks in the title, the description and the department name.
3. **Archived** switches between live and archived quotes.
4. **The pipeline strip.** Four counters: **Draft**, **Sent**, **Accepted** and **Declined**. Each shows the number of quotes and the total value ("quoted") of the live quotes in that status for the departments you can see. Select one to filter the list.
5. **The status badge.** Grey **Draft**, blue **Sent**, green **Accepted**, red **Declined**.
6. **Total** is the sum of quantity times unit price over all the lines, in the company currency.

Select **Title**, **Status** or **Created** in the table heading to sort. The default order is newest first. The app-level list has a **Department** column; the department workspace list does not.

### Filter with the strip

![The list filtered to Sent quotes](images/quotes/02-quotes-filtered.png)

*Figure 2 — Filtered to Sent. (1) The selected counter has a coloured outline. (2) **Show all** removes the filter.*

Select a counter to see only quotes with that status. A line under the strip says "Showing Sent quotes. Show all". Select the same counter again, or **Show all**, to clear it. When a filter or a search finds nothing, the page says "No quotes match this filter" with a **Clear filter** button. When there are no quotes at all, the page offers **Create the first quote**.

## Common tasks

### Create a quote

1. Select **New Quote**. In a department workspace the department is already chosen.
2. In the app-level list, choose the **Department** (required).
3. Enter a **Title** (required, up to 255 characters).
4. Optionally add a **Description**: what the quote covers.
5. Select **Create**. The new quote opens, with the status **Draft**.

![The New Price Quote dialog](images/quotes/04-new-quote.png)

*Figure 3 — New Price Quote. (1) Department. (2) Title. (3) Description.*

The row menu has **Open** and **Archive**. Departments that are archived are not offered.

![The row menu of a quote](images/quotes/03-quotes-row-menu.png)

*Figure 4 — The **...** menu. (1) **Open**. (2) **Archive**.*

### Add the lines

![A quote page with numbered call-outs](images/quotes/05-quote-page.png)

*Figure 5 — A quote that has been sent. (1) **Print / PDF**. (2) **Edit**. (3) The status buttons. (4) The line-item table. (5) Edit and remove for one line. (6) The total.*

The page has two parts. The top card shows the title, the status badge, the department, who created the quote and when, who last changed it and when, and the description. **Line Items** lists the lines.

1. Under the table, type a **Description** of the item (for example "Dell Latitude 5440 laptop"; up to 255 characters).
2. Enter the **Qty**. It must be more than zero, and decimals such as 0.5 are fine.
3. Enter the **Unit Price**. Zero is allowed; a negative number is not.
4. Select **Add Item**. The line appears and the total is recalculated.

![The add-item form at the foot of the quote](images/quotes/06-add-line-item.png)

*Figure 6 — Adding a line. (1) Description. (2) Qty. (3) Unit Price. (4) **Add Item**.*

To change a line, select the pencil on its row. **Edit Line Item** opens with the three fields.

![The Edit Line Item dialog](images/quotes/07-edit-line-item.png)

*Figure 7 — Edit Line Item.*

To remove a line, select the red bin on its row and confirm. Lines appear in the order you added them; you cannot reorder them. If you need a different order, remove and re-add the lines.

A line total is quantity times unit price. The quote total adds every line. There is no tax, discount or rounding rule beyond two decimals, so put anything extra, such as shipping, on a line of its own.

### Change the title or description

Select **Edit** on the quote page, change the **Title** or **Description** and select **Save**.

![The Edit Price Quote dialog](images/quotes/08-edit-quote.png)

*Figure 8 — Edit Price Quote.*

The department of a quote cannot be changed after it is created. Create a new quote for another department.

### Move a quote through its status

The question "**Where is this quote?**" has four buttons: **Draft**, **Sent**, **Accepted** and **Declined**. The current one is filled in and shows a tick; select another to change it.

![A quote in Draft](images/quotes/09-draft-quote.png)

*Figure 9 — A Draft quote. The hint under the buttons reads: Draft, then Sent once the department has it, then Accepted or Declined.*

The suggested path is Draft → Sent → Accepted or Declined, but the app does not enforce it; you can jump to any status, including back to **Draft** if the department asks for changes. The status is a note for your team. Changing it does not send anything to anyone and does not lock the quote, so lines and the description stay editable in every status.

### Print or save a quote as a PDF

1. Open the quote and select **Print / PDF**. A new tab opens and the browser's print window appears.
2. Choose a printer, or choose "Save as PDF" as the destination, and print.

![The printed view of a quote](images/quotes/12-print-view.png)

*Figure 10 — What the print view contains.*

**Note.** In this release the printed copy contains only the line-item table with its total. The title, department, description and status are on the screen version but are not printed. If the department needs them, put them in the email that carries the PDF, or add them as lines. Maintainers may change this.

### Work in a department workspace

Open a department and select **Price Quotes** in its sidebar.

![A department's own list of quotes](images/quotes/10-department-quotes.png)

*Figure 11 — The Production workspace. (1) **Price Quotes** in the sidebar. (2) The strip counts only this department's quotes.*

The list and the strip show that department's quotes only. **New Quote** already has the department. Quote pages opened from here keep the department sidebar.

### Archive and restore

1. In the row menu, choose **Archive** and confirm. The quote leaves the list and the strip.
2. Select **Archived** above the list to see archived quotes.
3. In the row menu of an archived quote, choose **Restore**.

![The archived view](images/quotes/11-archived-quotes.png)

*Figure 12 — Archived quotes. They are read-only: the **Edit** button, the status buttons and the line forms are hidden on an archived quote, which carries an **Archived** badge.*

An archived quote can still be opened and printed. Quotes cannot be deleted, so the history stays.

## Reference

| Field | Rules |
|---|---|
| **Department** | Required when creating. Fixed afterwards. |
| **Title** | Required, up to 255 characters. |
| **Description** | Optional free text. |
| **Status** | **Draft** (new quotes start here), **Sent**, **Accepted**, **Declined**. |
| Line **Description** | Required, up to 255 characters. |
| Line **Qty** | Required, more than zero, decimals allowed. |
| Line **Unit Price** | Required, zero or more. |
| **Total** | Sum of quantity times unit price, shown in the company currency (set under **Administration** → **Settings** → **Localization**). |

| Action | Permission |
|---|---|
| See the list, open and print a quote | Departments **Read** |
| Create, edit, change status, add, edit and remove lines, archive, restore | Departments **Modify** |

Every create, edit, status change, archive and restore is recorded in the activity log with the quote and the person.

## Tips and good practice

- Put the supplier quote reference and its validity date in the **Description**, since there is no separate field.
- Use one line per thing you would buy, so the department can see what each part costs.
- Mark a quote **Sent** as soon as it goes out, so the **Sent** counter shows what is waiting for an answer.
- Archive declined and old quotes to keep the strip about live work.
- Do not enter prices you are not allowed to share; the list is visible to everyone with Departments Read for that department.

## Related guides

- [Assets](32-assets.md)
- [Locations, vendors, licenses, domains and certificates](33-locations-vendors-licenses-domains-certificates.md)
- [Departments and people](22-departments-and-people.md)
- [Settings reference](90-settings-reference.md)
