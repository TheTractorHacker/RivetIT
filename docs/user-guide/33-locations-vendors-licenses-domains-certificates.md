# Locations, vendors, licenses, domains and certificates

These five lists record the things around your devices: the sites you work from, the companies you buy from, the software you license, and the domain names and security certificates that expire if nobody is watching.

| | |
|---|---|
| **Where to find it** | Sidebar → Infrastructure → **Locations**, **Vendors**, **Licenses**, **Domains**, **Certificates**. In a department workspace: Locations near the top; Vendors under Support; Licenses, Domains and Certificates under Documentation. |
| **Who can use it** | **Tickets, assets & docs**: **Read** to view all five lists; **Modify** to add, edit, archive and restore licenses, domains, certificates and company-wide vendors; **Full** to delete licenses, domains and certificates. **Locations**: Tickets, assets & docs **Read** to view, **Departments** **Modify** to add, edit and archive, **Departments** **Full** to delete. **Department vendors** (shown inside one department): **Departments** Modify to add or edit, Full to delete. **Company-wide vendors**: Tickets, assets & docs Modify to add, edit, archive and restore; deleting, the account number and the CSV export need the legacy **Finance** permission. |
| **Turn it on** | Nothing to enable. The Infrastructure group shows when the IT documentation module is on. A login that has only the Assets permission sees the group with **Assets** alone. |

![The Infrastructure group in the sidebar](images/infrastructure/31-sidebar-infrastructure.png)

*Figure 1 — The Infrastructure group, including **Price Quotes** (see [Price Quotes](35-price-quotes.md)). Counts show how many records each list holds.*

## What it's for

- **Locations** are your sites. Assets, networks and racks point at them.
- **Vendors** are suppliers and service providers, with account numbers and support contacts, so anyone can find who to call.
- **Licenses** track software, seats and renewal dates.
- **Domains** and **Certificates** track expiry so a website or mail domain does not lapse unnoticed.

In all five lists, rows can be archived instead of deleted, and the **Archived** button shows what you archived. Every list has a search box; licenses, domains and certificates have an **All Departments** filter, and the Locations list adds **Select Tags**. Archiving always works; **permanent Delete** of an archived location, vendor or license appears only when an administrator has switched on **Allow permanent deletes of archived records** (**Administration** → **Settings** → **Security**, off by default).

## What is new in 26.10

- **Expiry chips** next to the dates in Licenses, Domains and Certificates: a green **OK**, a yellow **d left**, a red **d left** or a solid red **Expired d ago**, with a tinted row.
- **Relationships** in each row's menu (and, since 26.10.84, in the Edit pop-up of a vendor, domain or certificate) to link the record to assets, services, documents and more.
- **Company-wide vendors can be managed** by the Tickets, assets & docs role; only the account number, delete and CSV stay with Finance.
- The vendor page no longer fails because of a leftover contacts table, and shows the vendor's own phone and email.

### New in 26.10.84-91

- **Locations have a WAN IP address** (one or more public addresses, such as a main and a backup line), a **WAN IP** column, and a **Seen** chip with a **Use** button when the devices at the site report a public address you have not entered.
- **Shared central vendors.** A company-wide vendor can be marked **Available to all departments**. Departments then pick it in their forms and list it, read-only and marked **Central**; the central list shows a **Shared** badge and a **Shared** filter. The domain **Registrar**, **Webhost**, **DNS host** and **Mail host** lists now offer only shared central vendors (plus the department's own).
- **Relationships moved into the Edit pop-up.** The Relationships card is no longer at the foot of a vendor, domain or certificate page (or a document or asset page). Open **Edit** and use the **Relationships** button at the bottom left of the pop-up. The **Relationships** item in row menus (locations, licenses, networks and so on) is unchanged.

## Locations

### A quick tour

![The Locations list with numbered call-outs](images/infrastructure/32-locations-list.png)

*Figure 2 — The Locations list, with the WAN IP column (3).*

1. **New Location.**
2. **Name** with its address text, a **Primary** marker and a tag such as Owned Site or Leased Site.
3. **WAN IP**: the public address or addresses of the site's internet line, and any **Seen** chip (see below).
4. **Hours**, grouped into ranges such as Mon-Fri.
5. **Department** tags: the departments that use the site.

A map card appears under the list. It needs coordinates, which the app looks up when you save an address, and map tiles from the internet. On a server without internet access it says no locations have map coordinates yet.

### Create a location

1. Click **New Location**.
2. On **Details**, enter the name, address and hours for each day.
3. On **Contact**, enter the phone number and email, and the **WAN IP address** (optional).
4. On **Departments**, tick the departments that use the site. This is optional.
5. Add **Notes** if you want, then click **Create**.

![Departments tab of the New Location pop-up](images/infrastructure/33-location-departments.png)

*Figure 3 — Linking departments to a site.*

### WAN IP and the Seen chip

The **WAN IP address** field on the **Contact** tab holds the public address your site reaches the internet from. Enter several (for example a backup line) separated by commas; each must be a valid IP address or the location is not saved. The Locations list shows them in a **WAN IP** column, and the list is sortable on it.

![Edit Location pop-up, Contact tab, with the WAN IP address field](images/infrastructure/48-location-edit-wan-ip.png)

*Figure 4 — The **WAN IP address** field (1) on the Contact tab of a location.*

Devices tell the app their own public address (through the RMM sync, or the RivetIT agent's last check-in; only public addresses count). When devices assigned to the site report an address that is not in the field, a **Seen: address** chip appears under the entered ones. It is blue when nothing was entered yet and amber when the address differs from the entered ones. With the Departments **Modify** permission a **Use** button beside the chip adds that address to the location. The same comparison shows on the asset's **Network** card ("Matches the location's WAN IP" or "Not the location's WAN IP"; see [Assets](32-assets.md)). Only an address a device at the site really reports can be adopted.

A location is shared across departments. Its tags (Owned Site, Leased Site) come from Tags. The primary location cannot be archived or deleted. The row menu also has **Relationships**, to record, for example, which assets or networks sit at the site.

## Vendors

![The Vendors list with numbered call-outs](images/infrastructure/34-vendors-list.png)

*Figure 5 — Company-wide vendors. (1) New Vendor. (2) The vendor name and account number. (3) Contact details. (4) The Shared badge. (5) The Shared filter button.*

The app-level **Vendors** list holds company-wide vendors. A department workspace has its own **Vendors** list for suppliers that only that department uses. Without Finance access the account number is hidden and the CSV export is not offered.

Click a vendor name to read its details: account number, code, hours, website, SLA, contact and notes. To see or change what the vendor supports, open **Edit** and click **Relationships** (see below).

![Vendor details pop-up](images/infrastructure/35-vendor-page.png)

*Figure 6 — Vendor details.*

### Share a vendor with every department

A vendor added in the company-wide list (no department) can be marked **Available to all departments** with the switch at the bottom of its New or Edit pop-up. A department's own vendor does not have the switch.

![Edit Vendor pop-up of a central vendor](images/infrastructure/49-vendor-edit-shared.png)

*Figure 7 — Edit Vendor. (1) **Available to all departments**. (2) **Relationships**, which opens the vendor's links to assets, software and services.*

- Ticked: every department can pick the vendor on its tickets, assets, services, licenses, domains and documents. In the department's **Vendors** tab it shows read-only, marked **Central**, with only the vendor's own contact details (no account number, no internal notes). Edit it in the company-wide list.
- Unticked: it stays in the company-wide list. Unticking later does not remove the vendor from records that already use it; it only stops being offered for new use.
- The company-wide list shows a **Shared** badge beside shared vendors, and its **Shared** button filters to them. Every change of the switch is written to the audit log.

![A department's Vendors tab with shared central vendors](images/infrastructure/50-vendors-department-central.png)

*Figure 8 — The Executive Office Vendors tab: central shared vendors carry the **Central** badge and cannot be edited or archived there.*

### Add a vendor

1. Click **New Vendor** (or use its drop-down for **Create from Template**, which uses the vendor templates under Administration → Templates).
2. On **Details**: **Vendor Name** (required), **Description**, **Account Number**, **Account Manager**.
3. On **Support**: support phone and extension, hours, email, website, pin or code, SLA.
4. On **Notes**: anything else.
5. In the company-wide list only, switch on **Available to all departments** if every department should be able to use the vendor (see below). Click **Create**.

![New Vendor pop-up](images/infrastructure/36-new-vendor.png)

*Figure 9 — New Vendor.*

To attach a vendor to a device or a license, use the **Relationships** button in the asset's Edit pop-up, the vendor's own Edit pop-up, or the license's **Relationships** pop-up, where you also give the vendor a role: **Support**, **Reseller** or **Manufacturer** (see [Assets](32-assets.md#relationships)).

## Licenses

Licenses track purchased software. Each license belongs to one department.

![The Software & Licenses list with call-outs](images/infrastructure/37-licenses-list.png)

*Figure 10 — The Licenses list.*

1. **Seats** is shown as used / total. Used counts the assets and people linked to the license.
2. A yellow row and a yellow **d left** chip mean the license expires within 45 days.
3. A grey row with a solid red **Expired d ago** chip has already expired. A red **d left** chip means 7 days or fewer. A green **OK** means more than 45 days.

Search covers the software name, type and department (not the license key).

### Add a license

1. Click **New License** (its drop-down offers **Create from Template**, using the software templates under Administration → Templates).
2. On **Details**, choose the **Department** and **Type**, then enter **Software Name**, **Version**, **Vendor** and **Description**.
3. On **Licensing**, set **License Type** (Device, User, Site, Concurrent, Trial, Perpetual or Usage-based), **Seats**, **License Key**, **Purchase Reference**, **Purchase Date** and **Expire**.
4. In a department workspace, the **Devices** and **Users** tabs let you tick which assets and people use a seat.
5. Click **Create**.

![Licensing tab](images/infrastructure/38-new-license-licensing.png)

*Figure 11 — Licensing details.*

![Devices tab](images/infrastructure/39-new-license-devices.png)

*Figure 12 — Choosing the devices that use a Device license.*

The pop-up only lists devices and people of the department. If you edit a license that was linked across departments, links outside the department are removed when you save. Archiving a license also removes its seat links. Never paste a real license key into a demo or shared screen.

![The row menu of a license with Relationships](images/infrastructure/46-license-row-menu.png)

*Figure 13 — The **...** menu. (1) **Relationships**.*

![The Relationships pop-up of a license](images/infrastructure/47-license-relationships.png)

*Figure 14 — Relationships for a license. The assets it is installed on show under **Links** as "runs on" rows marked "from Software licences"; the vendor roles and the **Link item** form are the same as on an asset page.*

## Domains

![The Domains list with call-outs](images/infrastructure/40-domains-list.png)

*Figure 15 — The Domains list. (1) Registrar, web host, DNS host and mail host are vendors. (2) The Expires cell with its chip.*

The Expires cell and row tint follow these steps: **OK** (green) more than 90 days away, **d left** in yellow within 90 days, **d left** in red within 14 days, a solid red **Expired d ago** once past. On wide screens every column fits; on a 1440-pixel window the Domain column can wrap.

Click a domain for its page.

![A domain's detail page](images/infrastructure/41-domain-details.png)

*Figure 16 — Domain details, with example WHOIS and DNS data.*

The page shows a badge (**Active**; **Renews in N days** within 90 days; **Expiring soon** within 14; **Expired N days ago - renew now**), the department, expiry and registered dates and the vendors, an **Edit** button, **Who's Who** (registrar and DNS and email providers recognised from the records), **WHOIS & DNS Records**, **Notes**, **History**, and a **Certificates** card listing the certificates for the domain. The page no longer ends with a Relationships card: click **Edit**, then **Relationships**, to see for example which service depends on the domain, and which certificates were issued for it ("from Certificate domain").

To link the domain to services, certificates, documents and more, click **Edit** and then **Relationships**.

![Edit Domain pop-up with the Relationships button](images/infrastructure/51-domain-edit-relationships.png)

*Figure 17 — The **Relationships** button (1) in the Edit pop-up of a domain. Certificates, documents, assets and KB articles work the same way.*

### Add a domain

1. Click **New Domain**.
2. Enter **Domain Name** and optionally **Description**, the vendors and an **Expire Date**. The **Registrar**, **Webhost**, **DNS host** and **Mail host** lists offer the department's own vendors and the central vendors marked **Available to all departments**; a central vendor that is not shared is not offered (a domain that already uses one keeps it).
3. Click **Create**.

![New Domain pop-up](images/infrastructure/42-new-domain.png)

*Figure 18 — New Domain.*

When you add or edit a domain the app tries live WHOIS and DNS lookups, so the server needs internet access and the lookup tools. Without them the record fields stay blank. Editing also replaces an expiry date that is not in the future with the WHOIS answer, or clears it, so check the date after every edit.

## Certificates

![The Certificates list](images/infrastructure/43-certificates-list.png)

*Figure 19 — The Certificates list. (1) A certificate with days left, (2) one that has already expired.*

Chips turn yellow within 45 days of expiry, red within 14 days, and solid red once expired. A certificate's page badge reads **Active**, **Renews in N days** (within 30 days), **Expiring today** or **Expired N days ago - renew now**. A certificate's page also has a **Same Domain** card that links to its domain and lists the other certificates for it. Its **Relationships** are in the **Edit** pop-up, as for domains.

![A certificate's detail page](images/infrastructure/44-certificate-details.png)

*Figure 20 — Certificate details. The key shown is made-up example text.*

### Add a certificate

1. Click **New Certificate**.
2. On **Details**, enter the name and description. In a department workspace you can link a domain.
3. On **Certificate**, enter the **Domain**, **Issued By**, **Expire Date** and **Public Key**. The refresh button next to the domain tries to fetch the certificate from the live site.
4. Click **Create**.

![Certificate tab](images/infrastructure/45-new-certificate.png)

*Figure 21 — Certificate details.*

## Reference

| List | Chip colours |
|---|---|
| Licenses | Yellow within 45 days, red within 7, solid red expired |
| Domains | Yellow within 90 days, red within 14, solid red expired |
| Certificates | Yellow within 45 days, red within 14, solid red expired |

The dashboard counts domains and certificates expiring within 30 days. The department overview and the portal use 45 days. See [Dashboard and widgets](60-dashboard-and-widgets.md).

Primary and technical contacts see Domains and Certificates under **Technical** in the employee portal, with expiry alerts. See [Employee portal](70-employee-portal-for-employees.md).

## Tips and good practice

- Put the owner and renewal steps in **Notes** ("Renew manually; auto-renew is off").
- Add all three renewal lists to a monthly review.
- Create vendors first, so licenses and domains can pick them. Tick **Available to all departments** on a registrar or DNS provider that several departments use.
- Link the domain to the services and certificates that depend on it, so the impact of a lapse is visible.
- Archive rather than delete.

## Related guides

- [Assets](32-assets.md)
- [Networks, racks, services, contracts and files](34-networks-racks-services-contracts-files.md)
- [Price Quotes](35-price-quotes.md)
- [Dashboard and widgets](60-dashboard-and-widgets.md)
- [Employee portal](70-employee-portal-for-employees.md)
- [Settings reference](90-settings-reference.md)
