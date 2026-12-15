# Assets

Assets are the devices your company owns: laptops, desktops, servers, switches, phones, printers and so on. Each asset records who has it, where it is, what state it is in, how it is connected to the network, who supports it, and which licenses, credentials, documents, files, tickets and services belong to it.

| | |
|---|---|
| **Where to find it** | Sidebar → Infrastructure → **Assets** (all departments together). Inside a department workspace: Documentation → **Assets**. The **People** → company-wide rail also lists **Assets**. |
| **Who can use it** | Either role permission **Assets** or **Tickets, assets & docs**. **Read** to view, **Modify** to add, edit, use the inline editors, bulk actions, archive and restore, **Full** to delete permanently. A role that holds only **Assets** sees **Assets** alone in the Infrastructure group. Some cards on the asset page need other permissions: credentials need **Credentials**, the department workspace needs **Departments** Read, device cards need **RMM** (see [Managed devices overview and alerts](50-managed-devices-overview-and-alerts.md)). |
| **Turn it on** | Nothing to enable. The **IT Documentation** module must be on, which it is by default. |

## What it's for

Use assets to answer four questions quickly: what do we own, who has it, is it healthy and supported, and what depends on it. Because an asset links to licenses, credentials, documents, tickets and services, the asset page becomes the single place to start when something breaks.

Assets belong to one department at a time. The app-level list shows every department together and has a **Department** column; a department workspace shows only that department's devices and has no such column.

## What is new in 26.10

- **Needs attention chips** above the list jump to the assets that usually need a person.
- **Filter row with chips.** Filter by type, status, assigned person, location, manufacturer, operating system, warranty and management, with a result count and **Clear all**.
- **Sortable columns** on the list headings.
- **Device status strip.** An asset that is linked to an endpoint device shows its health, alerts and tabs at the top of its page.
- **Relationships card** with several vendors per asset (each with a role), links to other records, and an impact view.
- **Warranty and age chips** on the page, and a **Create Tickets** bulk action.

## A quick tour

![The Assets list on the Workstations tab with numbered call-outs](images/infrastructure/01-assets-list.png)

*Figure 1 — The Assets list, Workstations tab. Wide screens show every column; on a 1440-pixel-wide screen the Name column can become very narrow, so widen the window or collapse the sidebar with the menu button.*

1. **Tabs.** All Assets, Workstations (laptops and desktops), Servers, Virtual, Network (switches and access points), Mobile (phones and tablets) and Other. Each tab shows a count, and a tab appears only when it has at least one asset.
2. **Needs attention.** Up to four chips with counts: **Warranty expired**, **Warranty ends in 90 days**, **Not assigned to anyone** and **Not managed by RMM or MDM**. Select one to filter the list; select it again to clear it.
3. **Search.** Matches name, description, type, IP, IPv6, MAC, make, model, serial, operating system, assigned person, location, department and tag.
4. **New** button (its name follows the tab, for example **New Workstation**). Its arrow menu holds **Import** and **Export**.
5. **Filter row.** See the next section.
6. **Click-to-change cells.** Status, Assigned To, Location and Department change in place. Assigned To is left out on the Servers, Network and Other tabs, and Department appears only in the app-level list.
7. **Archived** toggle. Switches between live and archived assets.

Firewall/Router assets do not appear in any tab (see [Find a firewall or router](#find-a-firewall-or-router)). Next to the search box are **All Departments** (a department drop-down in the app-level list; **All Locations** in a department workspace), **Select Tags** and **Show Columns**. **Show Columns** adds optional columns: MAC address, purchase date, install date and warranty expiry.

In the Name cell, a yellow star marks a favorite asset, an **Online** or **Offline** badge appears when an endpoint or remote-management integration is linked to the asset, and tags show as coloured labels. For assets with a remote-management agent, a green **Connect** button appears in the Action column.

### Filters

![Active filters shown as chips with a count and Clear all](images/infrastructure/02-assets-filters.png)

*Figure 2 — Filtering to deployed laptops that are not managed. (1) The filter row. (2) The result count and one chip per active filter. (3) **Clear all**.*

The filter row has: **Type**, **Status** (including **(No status)**), **Anyone assigned** (or **Unassigned**), **All locations** (app-level list), **Manufacturer**, **Operating system**, **Any warranty** (**Warranty expired**, **Expires in 90 days**, **No warranty date**) and **Managed or not** (**In MDM**, **In RMM**, **Not managed**). Type, Status, Manufacturer and Operating system accept several values at once. On a narrow screen the row folds behind a **More filters** button. Each chip has an **x** to remove only that filter; the count says "N assets" or "N assets match".

![Purchase Date and Warranty Expire columns turned on](images/infrastructure/03-assets-columns.png)

*Figure 3 — Optional columns in an Engineering workspace list. Select a column heading to sort by it; blanks sort last.*

## Common tasks

### Change a status or assignee without opening the asset

1. Click the status pill (for example **Deployed**). A drop-down lists the statuses.
2. Pick one. The change saves immediately.

![The inline status drop-down](images/infrastructure/04-inline-status.png)

*Figure 4 — Changing status in place.*

For **Assigned To**, click the name and type a few letters. The search covers people in every department.

![Searching people in the Assigned To editor](images/infrastructure/05-inline-assign.png)

*Figure 5 — Choosing a person. Each result shows the person's department.*

Choosing someone from another department moves the asset into that department. Both edits need **Modify**.

### Work on several assets at once

1. Tick the boxes at the start of the rows.
2. Click **Bulk Action**.
3. Choose an action.

![The Bulk Action menu with two rows ticked](images/infrastructure/06-bulk-actions.png)

*Figure 6 — Bulk actions in a department workspace.*

| Action | What it does |
|---|---|
| **Favorite** / **Unfavorite** | Adds or removes the yellow star. Favorites are listed on the department overview. |
| **Assign Contact** | Assigns the selected assets to one person (department workspace only). |
| **Assign Location** | Sets the location (department workspace only). |
| **Assign Tags** | Adds tags. |
| **Set Physical Location** | Sets the free-text spot, such as "Server room, rack A". |
| **Set Status**, **Set Type** | Changes the status or type. |
| **Create Tickets** | Creates one ticket per asset, with the asset name at the start of the subject. Needs **Tickets, assets & docs** Modify. |
| **Transfer to Department** | Copies each asset to another department and archives the original. The copy gets a new asset ID. |
| **Restore**, **Delete** | Shown in place of Archive on the **Archived** view. **Delete** needs Full and is permanent. |
| **Archive** | Archives the selection. |

**Transfer to Department** is not a move. The copy keeps type, name, description, make, model, serial, operating system, status, dates, notes and the interface names and MAC addresses. It does not keep the assigned person, location, tags, IP addresses, linked licenses, credentials, documents, files or tickets, which stay with the archived original along with the history. To move a device and keep everything attached, use the **Department** cell instead.

### Add an asset

1. Click **New Asset** (or **New Workstation**, and so on, on a tab).
2. Fill in **Details**: **Type** and **Name** are required. Add asset tag, make, model, serial, PIN, operating system and description. The star beside **Name** marks the asset as a favorite. In the app-level list the tab also starts with an optional **Department** drop-down; leave it on **- No Department -** to create an unassigned asset.
3. Open **Assignment** to set location, physical location, **Assign To** and **Status**. Location and **Assign To** appear only in a department workspace.
4. Open **Network** for network, IPv4 (or tick DHCP), MAC, IPv6, NAT address, **URI**, **URI 2**, **Department URI** (shown in the department portal) and an **AnyDesk ID** (adds a **Connect** button to the asset page).
5. Open **Purchase** for vendor, purchase reference, purchase date, install date and warranty expiry.
6. Click **Create**.

![New Asset, Details tab](images/infrastructure/07-new-asset-details.png)

*Figure 7 — Details tab. The fields sit in two columns.*

![New Asset, Assignment tab](images/infrastructure/08-new-asset-assignment.png)

*Figure 8 — Assignment tab.*

![New Asset, Network tab](images/infrastructure/09-new-asset-network.png)

*Figure 9 — Network tab.*

![New Asset, Purchase tab](images/infrastructure/10-new-asset-purchase.png)

*Figure 10 — Purchase tab.*

Two more tabs exist. **Login** appears when you can edit credentials and creates a credential record from a username and password. **Notes** holds free text, a photo upload and the **Tags**. Creating an asset also creates a primary network interface and a history entry. If a tab has a missing required field, the pop-up opens that tab and marks the field.

The **Location** list in this pop-up only offers locations created for that one department in the older style, so it is often empty. Create the asset, then pick the location from the **Location** cell in the list, which offers the company-wide sites plus any site that belongs to the asset's department.

### Import and export

1. Open the **New** menu's drop-down arrow and choose **Import**.
2. Download the sample CSV template and fill it in. Columns: Name, Description, Type, Make, Model, Serial, Asset Tag, PIN, OS, Purchase Date, Assigned To, Location, Physical Location, Notes.
3. Write dates as YYYY-MM-DD, because spreadsheet programs often reformat them.
4. Choose the file and click **Import**.

![Import Assets pop-up](images/infrastructure/11-import-assets.png)

*Figure 11 — Import Assets.*

**Export** in the same menu downloads the current list as CSV (it needs Read only).

### Read an asset page

Click an asset name to open its page.

![An asset page with numbered call-outs. The management strip shows example data, not a live connection](images/infrastructure/12-asset-page.png)

*Figure 12 — A file server's asset page. The endpoint strip and its numbers are seeded example data, not a live connection.*

1. **New.** Creates a ticket, recurring ticket, credential, document or uploaded files already linked to this asset.
2. **Link.** Links an existing license, credential, service, document or file.
3. **Device strip.** Shown only when the asset is linked to an endpoint device or a remote-management integration (see below).
4. **Left column.** Name, favorite star, description, tags, then labelled facts: type, model, operating system, serial, asset tag, and the purchase, install and warranty dates with chips such as **23 months old** and **covered, 3 years left**. The pencil opens **Edit**; the **+ Tag** button opens the tags.
5. **Device tabs.** Appear with the strip: overview, hardware, software, services, monitoring, performance, patches, tickets, alerts and scripts.

The left column also holds a **Remote Access** card (a **Connect via AnyDesk** button, when an AnyDesk ID is set), a **Links** card for the asset's URIs, **Assignment** and **Assignment History**, and **Additional Notes**, a text box that saves what you type.

Below, cards appear only when they have content: **Interfaces** (one row per port, with network, IP, MAC and **Connected To** cabling links), **Credentials**, **Licenses**, **Documents**, **Files**, **Recurring Tickets**, **Tickets** and **Linked Services**. Each has its own link button (for example **Link Software**, **Link Document**, **Link File**, **Link Service**) and an unlink button on every row. The Files card has a list and a grid view.

![Interfaces, credentials, licenses, documents, files, tickets and linked services](images/infrastructure/13-asset-linked-items.png)

*Figure 13 — Linked items on a file server. The credential's password is a masked field with its own copy button.*

### Endpoint-managed assets

When the asset is linked to a device managed by the built-in endpoint agent, a third-party RMM or Intune, a strip at the top shows its status (**Online** or **Offline**), the number of open alerts, the operating system, the last-seen time, CPU, RAM and disk gauges, and flags such as **Reboot required**, **Maintenance** and **Updates pending**. With the right permissions it also has **Connect**, **Reboot** and **Run Command** buttons. Tabs below the strip show the device's own pages. An asset moves department together with its device. These come from the integrations, not from this page; see [Managed devices overview and alerts](50-managed-devices-overview-and-alerts.md). Inventory sync fills make, model, operating system, CPU, RAM, IP and MAC addresses from the agent and the RMMs, so you rarely type them for managed devices.

![The device strip and tabs at the top of an endpoint-managed asset](images/infrastructure/15-asset-device-strip.png)

*Figure 14 — The strip and tabs. Example data: the demo has no live agent.*

### Relationships

New in 26.10. The **Relationships** card is the foot of the asset page. It answers "what does this device have to do with the rest of our documentation?".

![The Relationships card of a file server](images/infrastructure/14-asset-relationships.png)

*Figure 15 — Relationships. Vendors with roles, links, referenced-by and the impact list.*

- **Vendors.** An asset can have several vendors, each with a role: **Support**, **Reseller** or **Manufacturer**. The one chosen in the Purchase tab is the primary (shown as "support (primary)"). Pick a vendor and a role, then **Add vendor**; a small x removes a role.
- **Links.** What this asset is linked to. Rows with a grey "from ..." tag are read-only: they come from fields you already filled in elsewhere (documents, location, interface network, vendor). Rows without the tag are links you made, with an unlink icon.
- **Referenced by.** The reverse: software licenses, services, tickets and credentials that point at this asset.
- **Impact: what depends on this.** Everything that depends on, runs on or is supported by the asset, up to three levels deep. Red **1** means a direct dependency, **2** one step removed, **3** two steps removed. Use it before you reboot or retire something.

To add your own link, select **Link item**.

![The Link item pop-up](images/infrastructure/16-link-item.png)

*Figure 16 — Link item. (1) Relationship. (2) Type of record. (3) Search box. (4) Results. A note is optional.*

1. Choose the **Relationship**: **Depends on**, **Runs on**, **Supported by**, **Documented by** or **Related**.
2. Choose the **Type** (asset, software, vendor, document, KB article, service, network, domain, certificate, credential, contact, location or ticket) and type a few letters to search.
3. Pick a record, add an optional **Note**, and select **Link**.

Rules: both records must belong to the same department, unless one of them belongs to no department (for example a company-wide vendor or Knowledge Base article). You need Modify on the record you are linking from and Read on the target. You only see links to records your role may open. Every link and unlink is written to the audit log. The same card appears on documents, KB articles, domains, certificates and contacts, and as a **Relationships** pop-up in the row menu of licenses, services, networks, credentials, locations and vendors.

### Link an existing item

1. Click **Link** and choose License, Credential, Service, Document or File.
2. Pick the item and confirm.

![The Link menu](images/infrastructure/17-asset-link-menu.png)

*Figure 17 — Link menu.*

**License** lists only Device-type licenses of the asset's department. **Credential** lists only that department's credentials that are not linked to another asset.

### See who had a device

The **Assignment History** card lists each person with the dates they held it, newest first.

![Assignment and Assignment History cards](images/infrastructure/18-asset-assignment-history.png)

*Figure 18 — A laptop that changed hands.*

The **History** tab of the Edit pop-up lists every change made to the asset.

![Edit asset, History tab](images/infrastructure/19-edit-asset-history.png)

*Figure 19 — Asset history.*

### Archive, restore or delete

1. Click the **...** button on the row and choose **Archive**. Archive keeps everything and hides the asset from normal lists (Modify).
2. Click **Archived** to see archived assets. The row menu then offers **Edit**, **Copy**, **Restore** and **Delete**.

![Archived assets with the row menu open](images/infrastructure/20-archived-assets.png)

*Figure 20 — The archived view.*

**Delete** is permanent and needs Full. Prefer **Archive**, for example when a device is **Retired**.

### Find a firewall or router

Assets of type Firewall/Router are left out of every Assets tab, counts and chips. Reach them from the asset's link elsewhere (a rack, a service's linked assets, a switch's **Connected To** link), the search box at the top, or **Managed devices** when a remote-management integration is on. Their asset pages work like any other.

## Reference

**Types:** Laptop, Desktop, Server, Phone, Mobile Phone, Tablet, Firewall/Router, Switch, Access Point, Printer, Display, Camera, Virtual Machine, Other.

**Statuses** are set in Administration → Tags & Categories → Categories, on the **Asset Status** button. The demo uses Ready to Deploy, Deployed, Out for Repair, Spare, Lost, Stolen and Retired. See [Settings reference](90-settings-reference.md).

| Tab | Shows |
|---|---|
| All Assets | Everything except Firewall/Router |
| Workstations | Laptop, Desktop |
| Servers | Server |
| Virtual | Virtual Machine |
| Network | Switch, Access Point |
| Mobile | Phone, Mobile Phone, Tablet |
| Other | Printer, Display, Camera, Other and similar |

| Action | Permission level |
|---|---|
| View lists and pages, export | Read |
| Add, edit, inline edits, bulk actions, link and unlink, archive, restore | Modify |
| Delete permanently | Full |

## Employee portal

People who are primary or technical contacts of a department see a **Technical** menu in the portal with Assets, Contracts & Docs, Domains and Certificates. Everyone sees their assigned devices on the portal home page. See [Employee portal](70-employee-portal-for-employees.md).

## Tips and good practice

- Use one naming pattern, for example type-department-number (LT-FIN-02).
- Set **Assigned To** for every laptop so assignment history stays useful.
- Enter warranty dates, then use the **Warranty ends in 90 days** chip before renewals.
- Use tags such as "Refresh 2026" to plan replacements.
- Record the supporting vendor on the asset, with the right role, so the person on call finds the phone number.
- Before changing a server, open **Relationships** and read **Impact**.
- Retire with **Archive**, not **Delete**.

## Related guides

- [Locations, vendors, licenses, domains and certificates](33-locations-vendors-licenses-domains-certificates.md)
- [Networks, racks, services, contracts and files](34-networks-racks-services-contracts-files.md)
- [Credentials, printers and network drives](31-credentials-printers-and-network-drives.md)
- [Knowledge Base](30-knowledge-base.md)
- [Managed devices overview and alerts](50-managed-devices-overview-and-alerts.md)
- [Employee portal](70-employee-portal-for-employees.md)
