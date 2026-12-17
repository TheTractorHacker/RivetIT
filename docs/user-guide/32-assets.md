# Assets

Assets are the devices your company owns: laptops, desktops, servers, switches, phones, printers and so on. Each asset records who has it, where it is, what state it is in, how it is connected to the network, who supports it, and which licenses, credentials, documents, files, tickets and services belong to it.

| | |
|---|---|
| **Where to find it** | Sidebar → Infrastructure → **Assets** (all departments together). Inside a department workspace: Documentation → **Assets**. The **People** → company-wide rail also lists **Assets**. |
| **Who can use it** | Either role permission **Assets** or **Tickets, assets & docs**. **Read** to view, **Modify** to add, edit, use the inline editors, bulk actions, archive and unarchive, **Full** to move an asset to the Trash, restore it from the Trash and delete it permanently (see [the permission table](#reference)). A role that holds only **Assets** sees **Assets** alone in the Infrastructure group. Some cards on the asset page need other permissions: credentials need **Credentials**, the department workspace needs **Departments** Read, device cards need **RMM** (see [Managed devices overview and alerts](50-managed-devices-overview-and-alerts.md)). |
| **Turn it on** | Nothing to enable. The **IT Documentation** module must be on, which it is by default. |

## What it's for

Use assets to answer four questions quickly: what do we own, who has it, is it healthy and supported, and what depends on it. Because an asset links to licenses, credentials, documents, tickets and services, the asset page becomes the single place to start when something breaks.

Assets belong to one department at a time. The app-level list shows every department together and has a **Department** column; a department workspace shows only that department's devices and has no such column.

## What is new in 26.10

- **Needs attention chips** above the list jump to the assets that usually need a person.
- **Filter row with chips.** Filter by type, status, assigned person, location, manufacturer, operating system, warranty and management, with a result count and **Clear all**.
- **Sortable columns** on the list headings.
- **Device status strip.** An asset that is linked to an endpoint device shows its health, alerts and tabs at the top of its page.
- **Relationships** (a button in the Edit pop-up since 26.10.84) with several vendors per asset (each with a role), links to other records, and an impact view.
- **Warranty and age chips** on the page, and a **Create Tickets** bulk action.

### New in 26.10.84 to 26.10.91

- **Asset Trash.** **Delete** no longer removes an asset at once. It moves it to the Trash for 30 days (see [Asset Trash](#asset-trash)).
- **Archive keeps the agent working.** An archived asset's endpoint agent is retired automatically 30 days later, not at once.
- **Manage menu** on the asset page: **Archive**, **Unarchive**, **Move to Trash**, **Retire device** and **Revoke device** in one place (see [The Manage menu](#the-manage-menu)).
- **Network card** on the asset page with the public (WAN) address and the LAN address.
- **Relationships** is now a button in the **Edit** pop-up, not a card at the foot of the page.
- **Subnet mask, default gateway and DNS servers** on network interfaces.
- **New asset types:** Server Room, Rack, UPS/Power and Storage/NAS.
- **Move to Department** for an asset that has an endpoint agent, and a **Custom name** for RMM devices.

## A quick tour

![The Assets list on the Workstations tab with numbered call-outs](images/infrastructure/01-assets-list.png)

*Figure 1 — The Assets list, Workstations tab. Wide screens show every column; on a 1440-pixel-wide screen the Name column can become very narrow, so widen the window or collapse the sidebar with the menu button.*

1. **Tabs.** All Assets, Workstations (laptops and desktops), Servers, Virtual, Network (switches and access points), Mobile (phones and tablets) and Other. Each tab shows a count, and a tab appears only when it has at least one asset.
2. **Needs attention.** Up to four chips with counts: **Warranty expired**, **Warranty ends in 90 days**, **Not assigned to anyone** and **Not managed by RMM or MDM**. Select one to filter the list; select it again to clear it.
3. **Search.** Matches name, description, type, IP, IPv6, MAC, make, model, serial, operating system, assigned person, location, department and tag.
4. **New** button (its name follows the tab, for example **New Workstation**). Its arrow menu holds **Import** and **Export**.
5. **Filter row.** See the next section.
6. **Click-to-change cells.** Status, Assigned To, Location and Department change in place. Assigned To is left out on the Servers, Network and Other tabs, and Department appears only in the app-level list.
7. **Archived** toggle. Switches between live and archived assets. Assets in the Trash are not listed here; they have their own page (see [Asset Trash](#asset-trash)).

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
| **Transfer to Department** | Moves the assets to another department. An asset that has an endpoint agent is moved itself, with the same asset ID and its agent credential. An asset without an agent is copied and the original is archived; the copy gets a new asset ID. |
| **Restore**, **Move to Trash** | Shown in place of Archive on the **Archived** view. **Restore** unarchives (Modify). **Move to Trash** needs Full and asks for confirmation; the assets stay in the Trash for 30 days. |
| **Archive** | Archives the selection (Modify). |

Bulk actions that need a person, a location or a status use searchable pick lists, and the asset lists offer only the chosen department's records.

**Transfer to Department** moves an asset that has an endpoint agent with the same asset ID, so history, links, tickets and the agent stay attached. You need the RMM device-management permission in both departments for these assets. For an asset without an agent it is not a move. The copy keeps type, name, description, make, model, serial, operating system, status, dates, notes and the interface names and MAC addresses. It does not keep the assigned person, location, tags, IP addresses, linked licenses, credentials, documents, files or tickets, which stay with the archived original along with the history. To move such a device and keep everything attached, use the **Department** cell instead.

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
6. **Manage.** The menu at the top right with **Archive**, **Move to Trash** and the device actions (see [The Manage menu](#the-manage-menu)). Next to it a grey **Archived**, a red **In the Trash** or, for a device, a **Retired** or **Revoked** badge shows the state.

The left column also holds a **Remote Access** card (a **Connect via AnyDesk** button, when an AnyDesk ID is set), a **Links** card for the asset's URIs, a **Network** card, **Assignment** and **Assignment History**, and **Additional Notes**, a text box that saves what you type.

The **Network** card appears when the asset has a public address or a valid LAN address. **Public (WAN) IP** is the address the device reaches the internet from, with a copy button and its source (**the RivetIT agent** or **the RMM**). When the asset's location has WAN addresses recorded, the card adds a green **Matches the location's WAN IP** or a yellow **Not the location's WAN IP** warning; use it to spot a laptop that is on a different connection than its site. **LAN IP** is the asset's own address. A private address never counts as public, and an agent that has not checked in for 30 days no longer reports one.

Below, cards appear only when they have content: **Interfaces** (one row per port, with network, IP, MAC and **Connected To** cabling links; **Mask**, **GW** and **DNS** show in small text under the IP when they are filled in), **Credentials**, **Licenses**, **Documents**, **Files**, **Recurring Tickets**, **Tickets** and **Linked Services**. Each has its own link button (for example **Link Software**, **Link Document**, **Link File**, **Link Service**) and an unlink button on every row. The Files card has a list and a grid view.

![Interfaces, credentials, licenses, documents, files, tickets and linked services](images/infrastructure/13-asset-linked-items.png)

*Figure 13 — Linked items on a file server. The credential's password is a masked field with its own copy button. Under the IP address of each interface, **Mask**, **GW** and **DNS** show when they are filled in.*

![The Network card with a public IP address](images/infrastructure/23-asset-network-card.png)

*Figure 14 — The Network card. (1) The public (WAN) address with its copy button and source. (2) The LAN address.*

To add or change a port, use the interface's **...** menu or the **Interfaces** card's add button. Besides name, type, network, MAC, IPv4, IPv6 and NAT address, the form has **Subnet Mask** (for example 255.255.255.0 or /24), **Default Gateway** and **DNS Servers** (a comma-separated list).

![The interface form with subnet mask, default gateway and DNS servers](images/infrastructure/24-interface-form.png)

*Figure 15 — Add interface. The three Layer-3 fields are new in 26.10.*

### Endpoint-managed assets

When the asset is linked to a device managed by the built-in endpoint agent, a third-party RMM or Intune, a strip at the top shows its status (**Online** or **Offline**), the number of open alerts, the operating system, the last-seen time, CPU, RAM and disk gauges, and flags such as **Reboot required**, **Maintenance** and **Updates pending**. With the right permissions it also has **Connect**, **Reboot** and **Run Command** buttons. Tabs below the strip show the device's own pages. The device panel loads after the rest of the page, so the asset opens faster and the check trends fill in a moment later. An asset moves department together with its device. These come from the integrations, not from this page; see [Managed devices overview and alerts](50-managed-devices-overview-and-alerts.md). Inventory sync fills make, model, operating system, CPU, RAM, IP and MAC addresses from the agent and the RMMs, so you rarely type them for managed devices.

Under the device's facts an **Agent update** line says whether the device is offered the newest endpoint agent and, when it is not, why: it is on a different update ring, outside the rollout percent, marked failed, below the minimum version, has no build for its operating system or architecture, has no https service URL, or agent updates are switched off. When the cause is the ring, the rollout percent, a failed mark or a minimum version, a **Push X now** button (X is the version) offers that version on the device's next check-in whatever the ring and rollout percent say, and clears the failed mark. The push is written to the audit log as **Agent Update Pushed**. The line needs a RivetCore version that supports it (rc.83 or later); on an older one it stays hidden and nothing else on the page changes.

A technician with RMM **Modify** can give a device a **Custom name** with the pencil beside it in the **Overview** tab. The hostname stays in its own row; the custom name is a display name only, up to 100 characters, and no sync overwrites it. Clearing it brings the hostname back. The RMM lists, the dashboard, the script picker and a ticket's asset card show the custom name in bold with the hostname small beside it. See [Managed devices overview and alerts](50-managed-devices-overview-and-alerts.md).

![The device strip and tabs at the top of an endpoint-managed asset](images/infrastructure/15-asset-device-strip.png)

*Figure 16 — The strip and tabs. Example data: the demo has no live agent.*

### Relationships

New in 26.10. **Relationships** answers "what does this device have to do with the rest of our documentation?". Since 26.10.84 it is no longer a card at the foot of the asset page: open the **Edit** pop-up (the pencil in the left column) and click **Relationships** at the bottom left. A **Relationships: asset name** pop-up opens with the same content as before.

![The Relationships pop-up of a file server, opened from the Edit pop-up](images/infrastructure/14-asset-relationships.png)

*Figure 17 — Relationships, opened from the Edit pop-up. Vendors with roles, links, referenced-by and the impact list.*

- **Vendors.** An asset can have several vendors, each with a role: **Support**, **Reseller** or **Manufacturer**. The one chosen in the Purchase tab is the primary (shown as "support (primary)"). Pick a vendor and a role, then **Add vendor**; a small x removes a role.
- **Links.** What this asset is linked to. Rows with a grey "from ..." tag are read-only: they come from fields you already filled in elsewhere (documents, location, interface network, vendor). Rows without the tag are links you made, with an unlink icon.
- **Referenced by.** The reverse: software licenses, services, tickets and credentials that point at this asset.
- **Impact: what depends on this.** Everything that depends on, runs on or is supported by the asset, up to three levels deep. Red **1** means a direct dependency, **2** one step removed, **3** two steps removed. Use it before you reboot or retire something.

To add your own link, use the **Link item** form at the foot of the Relationships pop-up.

![The Link item form in the Relationships pop-up](images/infrastructure/16-link-item.png)

*Figure 18 — The Link item form at the foot of the Relationships pop-up. (1) Relationship. (2) Type of record. (3) Search box. (4) Results. A note is optional.*

1. Choose the **Relationship**: **Depends on**, **Runs on**, **Supported by**, **Documented by** or **Related**.
2. Choose the **Type** (asset, software, vendor, document, KB article, service, network, domain, certificate, credential, contact, location or ticket) and type a few letters to search.
3. Pick a record, add an optional **Note**, and select **Link**.

Rules: both records must belong to the same department, unless one of them belongs to no department (for example a company-wide vendor or Knowledge Base article). You need Modify on the record you are linking from and Read on the target. You only see links to records your role may open. Every link and unlink is written to the audit log. The same **Relationships** button is in the **Edit** pop-up of documents, KB articles, domains, certificates, contacts and vendors, and a **Relationships** entry is in the row menu of licenses, services, networks, credentials and locations.

### Link an existing item

1. Click **Link** and choose License, Credential, Service, Document or File.
2. Pick the item and confirm.

![The Link menu](images/infrastructure/17-asset-link-menu.png)

*Figure 19 — Link menu.*

**License** lists only Device-type licenses of the asset's department. **Credential** lists only that department's credentials that are not linked to another asset.

### See who had a device

The **Assignment History** card lists each person with the dates they held it, newest first.

![Assignment and Assignment History cards](images/infrastructure/18-asset-assignment-history.png)

*Figure 20 — A laptop that changed hands.*

The **History** tab of the Edit pop-up lists every change made to the asset.

![Edit asset, History tab](images/infrastructure/19-edit-asset-history.png)

*Figure 21 — Asset history. The Relationships button is at the bottom left of every tab.*

### Archive, unarchive and delete

An asset passes through up to three states: active, **archived** and **in the Trash**. Nothing is lost until the Trash is emptied.

1. Click the **...** button on the row and choose **Archive** (Modify). Archive keeps everything and hides the asset from normal lists. You can also use the bulk **Archive** action or **Archive asset** in the [Manage menu](#the-manage-menu) of the asset page.
2. Click **Archived** to see archived assets. The row menu then offers **Edit**, **Copy**, **Restore** (Modify) and **Move to Trash** (Full).
3. **Restore** (or **Unarchive asset** on the asset page) puts the asset back in the list.

![Archived assets with the row menu open](images/infrastructure/20-archived-assets.png)

*Figure 22 — The archived view.*

The **...** menu follows the same permission levels as the rest of the page: **Archive** and **Restore** show for anyone with Modify on Assets, and **Move to Trash** shows for Full. Technicians with Modify therefore see **Archive** and **Restore** in the row menu; the bulk actions and the Manage menu on the asset page offer the same entries.

**An archived asset's endpoint agent keeps working.** Archive no longer retires the agent at once. If the asset is still archived 30 days later, the daily job retires the agent (its credential is revoked, queued jobs are cancelled, monitoring stops). Unarchiving before then cancels that. To cut the agent now, use **Retire device** in the Manage menu. **Unarchive never brings a retired or revoked agent back**; the computer must be enrolled again.

**Move to Trash** (the old **Delete**) needs Full. The asset leaves every list and waits in the Trash for 30 days. The 30 days are fixed, not a setting. Tickets that mention the asset stay.

### Asset Trash

![The Asset Trash page with three deleted assets](images/infrastructure/21-asset-trash.png)

*Figure 23 — Asset Trash. (1) The note about the 30 days. (2) The selection bar. (3) One row per deleted asset. (4) Days left before the permanent delete. (5) **Waiting** shows why the daily job could not finish an asset. (6) Row buttons.*

**Where to find it.** Sidebar → Infrastructure → **Asset Trash**, or **Managed devices → Devices → Asset Trash**. Only people with Full on **Assets** (or **Tickets, assets & docs**) see it, and only for the departments they may open.

Each row shows the name, type, department, who deleted it and when, the **Days left**, the **Agent** state (**No agent**, **Working**, **Retired** or **Revoked**) and a **Status** column.

- **Restore** (row button) returns the asset to the assets list as a normal, active asset. If its endpoint agent was retired or revoked in the meantime it stays that way.
- **Delete** (row button) deletes the asset permanently now. You type the asset name to confirm. If the asset has a working agent, the agent is **revoked first**; if that fails, the asset is not deleted.
- **Restore selected** and **Delete selected permanently** act on the ticked rows, up to 200 at a time. The delete button stays off until you type **DELETE** in the box beside it.

Permanent deletion removes the asset with its interfaces, links, notes and history.

**After 30 days** the daily job revokes the agent and deletes the asset for good. The job fails safe: if remote management is off or the agent cannot be revoked, nothing is deleted. The row then shows a yellow **waiting: reason** in **Status**, and the job tries that asset again the next calendar day. A row that is due but not yet processed shows **due, next daily run**. A warning appears under the table when remote management is off and a trashed asset still has a working agent.

### The Manage menu

The **Manage** button at the top right of an asset page replaces separate archive and delete buttons. It appears when you have Modify on assets, and shows only what you may do:

| Entry | What it does | Needs |
|---|---|---|
| **Archive asset** / **Unarchive asset** | Hides or shows the asset. Archiving keeps the agent working for 30 days (see above). | Modify |
| **Move to Trash** | Moves the asset to the Trash. A pop-up asks you to type the asset name. | Full |
| **Retire device** | For a decommissioned computer whose asset record you keep. The agent's credential is revoked, queued jobs are cancelled and monitoring stops. The asset stays. | RMM device management in the department |
| **Revoke device** | For a lost or compromised computer. It can no longer check in or fetch jobs, and queued jobs are cancelled. You enter a **Reason** (up to 100 characters). | RMM device management in the department |
| **Restore from Trash**, **Delete permanently** | Shown instead of the entries above when the asset is in the Trash. | Full |

The device entries appear only when the asset has an endpoint agent. An entry that no longer applies is greyed out with the reason, for example "(already retired)". A device asset is never archived or deleted behind the agent's back: the agent state is shown by the **Retired** and **Revoked** badges beside the menu. Retire and revoke ask Core, so with remote management turned off they refuse and tell you to turn it on first.

![The Manage menu on an asset page](images/infrastructure/22-asset-manage-menu.png)

*Figure 24 — The Manage menu of a laptop that has an endpoint agent.*

**Move to Trash** from this menu opens a pop-up that explains the 30 days and asks you to type the asset name.

![The Move to Trash pop-up](images/infrastructure/25-trash-confirm.png)

*Figure 25 — Move asset to the Trash. The button stays usable only when the name you type matches.*

### Find a firewall or router

Assets of type Firewall/Router are left out of every Assets tab, counts and chips. Reach them from the asset's link elsewhere (a rack, a service's linked assets, a switch's **Connected To** link), the search box at the top, or **Managed devices** when a remote-management integration is on. Their asset pages work like any other.

## Reference

**Types:** Laptop, Desktop, Server, Phone, Mobile Phone, Tablet, Firewall/Router, Switch, Access Point, Printer, Display, Camera, Virtual Machine, Server Room, Rack, UPS/Power, Storage/NAS, Other. Server Room, Rack, UPS/Power and Storage/NAS are new in 26.10.84. They are counted in the **Other** tab.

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
| Add, edit, inline edits, bulk actions, link and unlink, archive, unarchive | Modify |
| Move to Trash, restore from the Trash, delete permanently, see **Asset Trash** | Full |
| Retire device, Revoke device, Move to Department of a device | Modify, plus RMM device management in the department |

## Employee portal

People who are primary or technical contacts of a department see a **Technical** menu in the portal with Assets, Contracts & Docs, Domains and Certificates. Everyone sees their assigned devices on the portal home page. See [Employee portal](70-employee-portal-for-employees.md).

## Tips and good practice

- Use one naming pattern, for example type-department-number (LT-FIN-02).
- Set **Assigned To** for every laptop so assignment history stays useful.
- Enter warranty dates, then use the **Warranty ends in 90 days** chip before renewals.
- Use tags such as "Refresh 2026" to plan replacements.
- Record the supporting vendor on the asset, with the right role, so the person on call finds the phone number.
- Before changing a server, open **Relationships** and read **Impact**.
- Retire a record with **Archive** and keep the agent running until the 30 days are over; retire the agent itself with **Retire device**. Use **Move to Trash** only for records made by mistake.
- Look at **Asset Trash** now and then. Anything older than 30 days is deleted for good by the daily job.

## Related guides

- [Locations, vendors, licenses, domains and certificates](33-locations-vendors-licenses-domains-certificates.md)
- [Networks, racks, services, contracts and files](34-networks-racks-services-contracts-files.md)
- [Credentials, printers and network drives](31-credentials-printers-and-network-drives.md)
- [Knowledge Base](30-knowledge-base.md)
- [Managed devices overview and alerts](50-managed-devices-overview-and-alerts.md)
- [Employee portal](70-employee-portal-for-employees.md)
