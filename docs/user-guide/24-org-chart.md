# Org chart

The org chart draws who reports to whom, using the **Manager** set on each person. It opens as a searchable list; the picture is one click away and loads only when you ask for it.

| | |
|---|---|
| **Where to find it** | Sidebar → **Organization** → **Org Chart**. |
| **Who can use it** | Permission module **Departments**, **Read** level or higher. The chart only reads existing manager links; it never edits people. You see only departments you may access; a manager outside your access shows as **Manager unavailable**. Employee portal users do not see this page. |
| **Turn it on** | Nothing to turn on. |

> **New in 26.10.** The page opens as a list instead of a picture, the chart loads on demand from files bundled with the app (no internet needed), and Location and Employment status filters keep the managers of matching people on the page as **Context**. Locations shared by several departments now appear in the Location column.

## What it's for

- Check at a glance who reports to whom and how many direct reports each manager has.
- Find a person by name, title, department, location or manager.
- Spot reporting loops and missing managers before they confuse approvals (workflow approvals use the person's manager; see [lifecycle workflows](23-people-import-lifecycle-workflows-and-org-chart.md#workflow-templates)).

## A quick tour

It draws who reports to whom, using the **Manager** set on each person. It shows people who are not archived, in departments that are not archived. The page opens as a **List**; the picture is one click away and loads only when you ask for it.

![The org chart page in List view with call-outs on the List and Chart buttons, the three filters and the list search box](images/organization/10-org-chart-list.png)

*Figure 1 — The List view. List (1) and Chart (2) switch views. Department (3), Location (4) and Employment status (5) narrow both views. The search box (6) filters the list.*

- **Department (3)** narrows the page to one department. It offers departments that have at least one active person. Anyone whose manager is in another department then appears at the top of the chart and carries a **Manager unavailable** note.
- **Location (4)** and **Employment status (5)** keep the people who match. Their managers stay on the page, marked **Context**, so you can still see the reporting line. The line under the filters counts the matching people and the context managers, and offers **Clear location and status filters**. The filters apply as soon as you pick a value.
- The list shows **Name**, **Title**, **Department**, **Location**, **Reports to** (**Top level** when there is no manager) and **Direct reports**. Click a name to open the person's page. **Find a person in the list (6)** matches any of those columns as you type.

Click **Chart (2)** to open the picture. The first time, RivetIT shows "Opening chart..." while it loads the chart library; if it cannot load, the page says so and the list stays available. Click **List** to go back.

![The org chart in Chart view for Production with call-outs on the view buttons, the chart controls, the search box, the match counter and a highlighted person](images/organization/11-org-chart.png)

*Figure 2 — The Chart view, expanded and searched. View buttons (1), chart controls (2), search (3), match counter (4) and the highlighted person (5).*

- The top card is **Organization**. Below it, each reporting tree sits in a department card named after the department of the person at the top of that tree, with the number of people in it. A company with one top person therefore shows a single department card. Only the first levels are open at first; click the **+** or **−** button under a card to open or close its branch.
- **Controls (2).** The two arrow buttons are **Expand all branches** and **Collapse all branches**. **−**, **100%** and **+** zoom out, reset the zoom and zoom in, and **Fit** fits the whole chart in the frame. You can also drag the chart to move it and scroll to zoom.
- **Search (3)** appears only in the Chart view. It matches name, title, team (**Department / Group**), department, employment status and manager. The counter **(4)** shows how many people match. Press **Enter**, or use the arrows beside the counter, to step through the matches; **Shift+Enter** goes back. Each step centres the chart on that person and highlights the chain of managers from that person up to **Organization**. Typing a new search clears the highlight.
- A person card **(5)** shows a photo or initials, the name, and the title (or the team or department when there is no title). Click the name to open the person's page. A small number in the corner is the count of direct reports. The cards do not show the employment status; use the **Employment status** filter or the search to find, for example, pre-hire people.

If manager lines loop (A reports to B who reports to A), a red **Reporting Cycle Detected** card appears under the chart and a red line under the filters says how many people could not be placed. Each person in the loop is still drawn once. Fix the **Manager** on one of them. The card is part of the Chart view and does not show in the List.

## Common tasks

### Fix a wrong reporting line

1. Find the person in the **List** and click their name.
2. Click **Edit** on their page and choose the right **Manager** (the list offers the other active people in the same department).
3. Save, then reopen the org chart. Setting a manager in another department is not possible from the form; move the person first (see [Move a person to another department](22-departments-and-people.md#move-a-person-to-another-department)).

### Find everyone on leave or pre-hire

Choose the status in **Employment status**. The matching people appear with their managers marked **Context**, so you still see where they sit.

## Reference

| Control | Where | What it does |
|---|---|---|
| **List** / **Chart** | Top right | Switch views. **Chart** appears once the page has loaded. |
| **Department** | Filters | Narrows to one department (only departments with an active person are offered). |
| **Location** | Filters | Keeps people at that site; their managers stay as **Context**. |
| **Employment status** | Filters | Same, by status. |
| **Find a person in the list** | List view | Matches name, title, department, location or manager. |
| Chart **search** | Chart view | Matches name, title, team, department, status and manager; **Enter** and **Shift+Enter** step through matches. |
| **Fit**, **−**, **100%**, **+** | Chart view | Zoom controls. |

## Tips and good practice

- Keep **Manager** current; the chart is only as good as those links.
- For a very large company, filter by department before you press **Expand all branches**.
- Use the list for keyboard navigation or if the chart cannot load.

## Related guides

- [Departments and people](22-departments-and-people.md)
- [People import, lifecycle workflows and the org chart](23-people-import-lifecycle-workflows-and-org-chart.md): managers can be imported with `manager_email`
