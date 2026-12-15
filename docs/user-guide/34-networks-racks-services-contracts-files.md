# Networks, racks, services, contracts and files

These records describe how a department's network is laid out, where its equipment sits, which services depend on that equipment, what support agreements apply, and where its documents are kept.

| | |
|---|---|
| **Where to find it** | Open a department (Organization → Departments, or the department picker), then use the **Documentation** group in its sidebar (below **Overview**, **Contacts**, **Locations** and the Support group; it also holds Assets, Licenses, Credentials, Printers, Network Drives, Certificates and Domains): **Networks**, **Racks**, **Services**, **Contracts**, **Files**. **Networks** and **Services** also have a company-wide view in the **People** → company-wide rail. |
| **Who can use it** | **Tickets, assets & docs**: **Read** to view, **Modify** to add and edit, **Full** to delete. You also need access to the department workspace (**Departments** Read). |
| **Turn it on** | Nothing to enable. |

![The Documentation group of a department sidebar](images/infrastructure/61-department-sidebar.png)

*Figure 1 — Networks (1), Racks (2), Services (3), Contracts (4) and Files (5) in the Executive Office workspace.*

Racks and Files only work inside a department. Networks and Services also have a company-wide list with a **Department** filter and column. Contracts are listed per department only; there is no company-wide contracts menu item.

## What it's for

- **Networks** record subnets, VLANs, gateways and DNS, so an IP address in an asset record means something.
- **Racks** show what is mounted in which unit.
- **Services** group the assets, vendors, documents and credentials behind something people rely on, such as email or file shares.
- **Contracts** record support agreements, their dates and their response targets.
- **Files** keep uploaded files and documents in folders.

## What is new in 26.10

- **Relationships** in the row menu of networks, and (since 26.10.84) in the **Edit** pop-up of a document, so a network, a document or a service can be tied to the records it concerns (see [Assets](32-assets.md#relationships)).
- **Rack Model is saved.** The earlier release lost the model you typed; it now stays.
- **Rack and network location lists** include shared sites that a department uses, not only sites created for that one department.
- **Contracts row menu.** Edit and Delete sit in a **...** menu, the renewal badge counts days ("Due in 38 days", "Expired 5d ago"), and contract documents follow the Tickets, assets & docs permission.
- **Documents have a review date** that notifies the team when it arrives.

### New in 26.10.84-91

- **A document's Relationships are in its Edit pop-up.** The Relationships card is no longer at the foot of the document page: open the document's **Edit** and click **Relationships** (bottom left of the pop-up). Network, service and contract row menus are unchanged.
- **Network interfaces carry a subnet mask, default gateway and DNS servers.** They are fields of the interface on an asset (see [Assets](32-assets.md)), not of the network record; the Networks list below still holds the subnet, gateway and DNS of the network itself.
- **Locations have a WAN IP.** The location drop-downs on networks and racks show the same sites; see [Locations](33-locations-vendors-licenses-domains-certificates.md#wan-ip-and-the-seen-chip).

## Networks

![The Networks list](images/infrastructure/62-networks-list.png)

*Figure 2 — Networks for the Executive Office.*

The list shows name, location, VLAN, network in CIDR form, gateway, IP range and DNS servers. A search box and a location filter sit above it. In the company-wide view a **Department** filter and column are added.

![Networks in the company-wide view](images/infrastructure/74-networks-company-wide.png)

*Figure 3 — The company-wide Networks list, with the company rail on the left.*

### Add a network

1. Click **New Network**.
2. On **Details**, enter the name, description and location (and the department, in the company-wide view).
3. On **Network**, enter **VLAN**, **Network (CIDR)** (required), **Assignable IP Range** and **Gateway**.
4. On **DNS**, enter primary and secondary DNS. Add **Notes** if needed.
5. Click **Create**.

![Network tab of New Network](images/infrastructure/63-new-network.png)

*Figure 4 — Network tab.*

An asset's **Network** drop-down on its **Network** tab lists the department's networks. Networks can be imported and exported as CSV from the New menu. The only bulk action is **Delete**, which needs the **Full** level and cannot be undone, so archive from the row menu instead. The row menu also holds **Relationships**.

## Racks

![A rack with devices in units](images/infrastructure/64-rack.png)

*Figure 5 — A 12U rack. Linked devices open their asset page.*

Each rack shows its description, type, model, depth, location, physical location and notes, and a unit-by-unit diagram.

### Create a rack and add devices

1. Click **New Rack** and fill in **Type**, **Name**, **Number of Units** (up to 70), **Model**, **Depth**, **Location**, **Physical Location**, **Description** and optionally a photo.
2. On the rack's **...** menu, choose **Add Device**.
3. Type a **Custom Device** name (for a patch panel, PDU or UPS) or choose **Or Select a Device** to pick an asset.
4. Enter **Unit Number Start - End** and click **Add to Rack**. The app refuses overlapping units.

![The New Rack form](images/infrastructure/66-new-rack.png)

*Figure 6 — New Rack.*

![Add Device to Rack](images/infrastructure/65-rack-add-device.png)

*Figure 7 — Adding a device to the rack.*

The **Location** drop-down lists the company-wide sites that the department uses and any site created for that department alone. If the list is empty, record the place in **Physical Location**.

## Services

![The Services list](images/infrastructure/67-services-list.png)

*Figure 8 — Services.*

Click a service name to see everything it depends on.

![Service details](images/infrastructure/68-service-details.png)

*Figure 9 — A service with its assets, networks, locations, vendors, contacts, credentials, URLs and documents.*

### Add a service

1. Click **New Service**.
2. Enter **Name** and **Description** (both required, and the form refuses an empty one), then **Category** (free text, up to 20 characters), **Importance** (Low, Medium or High), **Backup** details and **Notes**.
3. Link the contacts, vendors, documents, assets, credentials, domains and certificates it relies on.
4. Click **Create**.

Services cannot be archived. **Delete** needs the **Full** level and is permanent. Linked services also show on each asset page, under **Linked Services**, and in its **Relationships** card as "depended on by". The **Relationships** action in a service's row menu lets you add dependencies the form does not have, for example "depends on" a domain.

## Contracts

![The Contracts list for Production](images/infrastructure/69-contracts-list.png)

*Figure 10 — A contract due for renewal. (1) SLA and allowance badges. (2) The renewal date with its badge. (3) Documents and the row menu.*

The list shows type, status, value and frequency (leftover billing columns that no longer drive anything), SLA and Allowance badges, and the start, end and renewal dates. A yellow **Due in N days** badge appears within 45 days of the renewal date, and a red **Expired Nd ago** after it passes. Each row has a documents button and a **...** menu.

![The contract row menu](images/infrastructure/70-contract-row-menu.png)

*Figure 11 — The **...** menu: **Edit** and **Delete**.*

**Delete** archives the contract (it stays in the database), and the list then hides it. A **Contracts** badge in the department sidebar turns yellow when a contract is within 45 days of renewal. The documents button attaches PDF, Word, image or text files to the contract and needs Modify to upload or delete.

### Add a contract

1. Click **New Contract**.
2. Enter **Contract Name** and choose **Type** (Managed Services, Fully Managed, Partially Managed, Break/Fix, Block Hours, Project, SLA or Other) and **Status** (Active, Pending, Expired or Cancelled).
3. Set the start, end and renewal dates.
4. Under **SLA Response & Resolution Times**, enter hours for Low, Medium and High. Zero means no SLA.
5. Optionally enter **Included Support Hours** per month: remote hours and onsite hours.
6. Click **Create Contract**.

![New Contract pop-up](images/infrastructure/71-new-contract.png)

*Figure 12 — New Contract. Ignore the billing fields; this edition has no invoicing.*

An Active contract can be picked on a new ticket, and its SLA hours set the ticket's due date.

## Files

![The Files page with folders and a mixed list](images/infrastructure/72-files-page.png)

*Figure 13 — Folders on the left; files and documents together on the right.*

The folder tree is on the left, with a chevron beside **Folders** that expands or collapses every folder, and a count on each folder. The list shows uploaded files and documents together, with Name, Type, Size and Updated columns (Updated also shows who uploaded or wrote the item), a **Shared** column for items with an active share link, a List or Grid switch, a search box and an **Archived** toggle. The search covers all folders from the root and only the current folder inside one. Tick rows to move or archive them in bulk with **Bulk Action** (**Move Files** and **Archive Files**; on the archived view, **Restore Files** and **Delete Files**).

A file's row menu has **Download**, **Share**, **Rename**, **Move**, **Link Asset** and **Archive**. The Grid view shows image thumbnails of files only (documents are not listed there), and clicking a thumbnail opens a preview you can page through.

![The New menu](images/infrastructure/73-files-new-menu.png)

*Figure 14 — The New menu inside the Runbooks folder.*

1. Pick a folder first, so the new item lands in it.
2. Click **New**, then **Upload File**, **Document**, **Document from Template** or **Folder**.
3. To attach a file or document to an asset, open the asset and use **Link**.

Uploaded files keep their size and type. The demo files here have metadata only and no content on disk.

A **Document** is written text with an optional **Review date**. When the date arrives the team gets one notification (a nightly job, on by default) and a `document.review_due` event that Automation rules can use; changing the date arms it again. A document's **Edit** pop-up has a **Relationships** button, so you can tie a runbook to the assets and services it covers.

## Reference

- Networks and racks have an archive action in their row menus; deleting needs the **Full** level.
- Services cannot be archived; deleting needs **Full** and is permanent.
- Contracts: **Delete** archives.
- Files: use the row menu or the bulk menu to move or archive; the **Archived** toggle shows what was archived.

| Record | Read | Modify | Full |
|---|---|---|---|
| Networks, racks, services | View | Add, edit, archive (networks, racks), link | Delete |
| Contracts | View | Add, edit, delete (archives), upload documents | n/a |
| Files and documents | View, download | Upload, create, rename, move, share, archive | Delete permanently |

## Tips and good practice

- Name networks after the VLAN and place, such as "HQ Offices".
- Keep rack unit numbers current when you move gear. Link devices to assets rather than typing names.
- Mark critical services **High** importance and describe the backup in plain words.
- Put runbooks in a folder and link them to the services and assets they cover.
- Give long-lived documents a review date so they do not go stale.

## Related guides

- [Assets](32-assets.md)
- [Locations, vendors, licenses, domains and certificates](33-locations-vendors-licenses-domains-certificates.md)
- [Knowledge Base](30-knowledge-base.md)
- [Dashboard and widgets](60-dashboard-and-widgets.md)
- [Employee portal](70-employee-portal-for-employees.md)
- [Users, roles and department logins](80-users-roles-and-department-logins.md)
