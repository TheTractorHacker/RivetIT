# Credentials, Printers and Network Drives

These three lists are IT's shared reference for things people ask about every day. **Credentials** is an encrypted vault for logins, API keys and one-time-code secrets. **Printers** records each printer's address, model and location. **Network Drives** records which shared folder is mapped to which drive letter.

| | |
|---|---|
| **Where to find it** | Sidebar → **Knowledge** → **Credentials**, **Printers** or **Network Drives** (the company view). Inside a department workspace, the same three lists are under **Documentation** in that department's sidebar. |
| **Who can use it** | **Credentials**: role permission **Credentials**. **Read** lists credentials and lets you show or copy a username or password and read one-time codes. **Modify** adds, edits, moves, archives and restores. **Full** deletes archived credentials and exports a CSV. The menu item also needs **Tickets, assets & docs** at Read or higher. **Printers** and **Network Drives**: role permission **Tickets, assets & docs**. **Read** views, **Modify** adds, edits, archives and restores, **Full** deletes. |
| **Turn it on** | The **IT Documentation** module must be on (**Administration** → **Settings** → **Modules** → **Show IT Documentation**). It is on in a new installation. |

## What it's for

- Find a password, a device's management address or a printer's IP in seconds, without asking a colleague.
- Keep passwords out of spreadsheets and chat.
- Answer "which drive letter is the finance share?" from a list instead of from memory.

## What is new in 26.10

- **Nothing secret is in the page any more.** The Credentials list draws usernames and passwords as dots. The eye and copy buttons fetch one value at a time, and every one is recorded.
- **Password check and limit.** After a few minutes without typing your password, showing or copying asks for it again. Each person can reveal or copy only so many values every ten minutes.
- **Strength meter and quick rotation dates** in the New Credential form.
- **Relationships** in each row's menu, to tie a credential to assets, services, documents and more.
- **CSV export needs Full.** Read-only users no longer get the Export command.
- **Permanent delete of printers and drives is off by default** and controlled by one security setting.

## A quick tour

![The company Credentials list with numbered call-outs](images/knowledge/16-cred-list.png)

*Figure 1 — Credentials. The company view lists every department's credentials, with a Department column. Numbers 3 to 9 point at the first row.*

1. **New Credential** opens the form. The small arrow beside it holds **Export** (Full access only). The department workspace adds **New Folder** and **Import**.
2. **Search Credentials** looks in the name, description, address, tag and department name. Beside it are filters for tags, department and type (**Login** or **API Key**).
3. The **Name** cell holds a key icon, the name, a star for a favourite, an **API Key** badge for that type, the description and the tags. Select the name to open the credential dialog.
4. The username is drawn as dots. Its eye button shows it in place; the copy button beside it copies it without showing it.
5. The eye button in the **Password / Key** column does the same for the password.
6. The copy button beside the eye copies the password to the clipboard without showing it.
7. **Hover..** in the OTP column shows the current six-digit code while the pointer rests on it.
8. The department name opens that department's own list.
9. The **...** menu holds **Edit**, **Relationships**, **Move**, **Archive** and, in a department workspace, **Share**. The arrow-out button beside it opens the address links.

Starred credentials sort to the top. Select a tag under the name to filter the list by it. The small circle icons after the address link to the related contact or asset. Select the **Name**, **URI** or **Department** heading to sort.

## Show, copy and the password check

![A password revealed in place, and a live one-time code](images/knowledge/17-cred-reveal.png)

*Figure 2 — (1) The eye button. (2) The revealed password, in place. (3) The copy button. (4) The one-time code shown while hovering.*

1. Select the eye. The dots change to the real value and the eye is crossed out. Select it again to hide the value at once; otherwise it hides itself after 20 seconds.
2. Or select the copy button to put the value on the clipboard. A tick confirms the copy. The value is never shown on screen.
3. If your password was last typed more than **15 minutes** ago (the default), a **Confirm your password** box appears first. Enter your sign-in password and the action carries on. Five wrong tries lock the check for five minutes. People who sign in with company single sign-on and have no local password are not asked.
4. If you reveal or copy too often, the app stops you ("You have revealed or copied too many credentials in a short time"), records it, and tells the administrators. The default limit is **30 per ten minutes**.

An administrator sets both numbers under **Administration** → **Settings** → **Security**, in the **Credential vault list** block: **Ask for the password again after** (minutes, 0 means never) and **Reveal limit**. Every reveal and copy is written to the audit log and the Credential log with who, what and when, but never the value.

## The vault, in plain words

Every username, password and one-time-code secret is encrypted before it is saved. The whole vault is locked with **one master key**. Nobody types that key day to day. Instead:

- Each person has a **personal copy** of the master key, locked with a key made from their own password.
- When you sign in **with your password**, the app unlocks your copy and keeps it for your session. While it is unlocked you can view, copy and add credentials. The unlock lasts as long as your sign-in session, which an administrator controls with the session settings under **Administration** → **Settings** → **Security**.
- If the unlock is missing, the page says **Credential vault is locked for this session - sign in with your password to view, copy, or add credentials.** and **New Credential** is disabled. Sign out and back in with your password.

![The Credentials page when the vault is locked](images/knowledge/23-cred-vault-locked.png)

*Figure 3 — A locked vault. (1) The warning. (2) New Credential is greyed out.*

**Changing your password** is safe. When you change it from your profile, the app re-locks your personal copy with the new password, and then signs you out. Nothing is re-encrypted and no credential is lost. When an administrator resets someone else's password, the administrator's own vault must be unlocked, because it is the administrator's unlocked copy that is handed to the other person.

**No personal copy?** A person who has none (for example a new or restored user) gets one automatically at their next password sign-in, as long as the administrators have stored the company copy of the key described below. If you still see **Credential encryption is not set up for your account. Ask an administrator to reset your password under Admin > Users to enable this.**, ask an administrator to reset your password.

**Signing in with a passkey or single sign-on** cannot unlock the vault by itself, because there is no password to unlock the copy with. It works when an administrator has established the company copy of the key, or when that browser still holds the unlock from an earlier password sign-in. Sign in with your password when in doubt.

**Vault v3.** A newer storage format for the vault exists in the code, with the same screens. It is off by default and is switched on from the server by an administrator with a command-line tool, after the stored values have been re-wrapped. **Administration** → **Settings** → **Security** shows whether it is on. Nothing in the daily use of Credentials changes.

### The master key and who can retrieve it

Administrators keep an encrypted company copy of the master key under **Administration** → **Settings** → **Security** → **Vault Encryption**. It is what lets the app give a returning user a fresh personal copy. **Re-establish from my session** replaces it with the key from your own unlocked session; you rarely need it.

![The Vault Encryption card in Administration, Settings, Security](images/knowledge/24-vault-encryption.png)

*Figure 4 — Vault Encryption. It says when the company copy was set and how many active users have no personal copy yet.*

Only an administrator can read the master key itself: **Administration** → **Maintenance** → **Backups**, card **Encryption Key Backup**. Enter **your own** account password and select **Reveal**. The key is shown once on screen, and the app records who revealed it and tells administrators.

![The Encryption Key Backup card](images/knowledge/25-vault-key-backup.png)

*Figure 5 — Encryption Key Backup.*

Copy the key and keep it offline in a safe place. You need it to read credentials from a backup after moving to a new server, and anyone who has the key plus a copy of the database can read every credential. If you lose a live credential, **Credential Restore** can bring it back from a backup:

![The Credential Restore page](images/knowledge/26-credential-restore.png)

*Figure 6 — Credential Restore (**Administration** → **Maintenance** → **Credential restore**).*

1. Select **Choose File**, pick a manual backup `.zip` made by the Backup tool, and select **Load Backup**.
2. Enter the master key that was in use when the backup was made and select **Decrypt**.
3. Search the list and select **Restore** on the row you need. The username and password are re-encrypted under your current vault and written back to the live credential.

## Common tasks

### Add a credential

1. Select **New Credential**. In a department workspace the department is already set; in the company view choose a **Department**.
2. Choose the **Type**: **Login** or **API Key**.
3. Enter a **Name**. Select the star to mark it as a favourite.
4. Fill in the fields you have, then select **Create**.

![The New Credential form for a Login, with numbered call-outs](images/knowledge/19-cred-new.png)

*Figure 7 — New Credential, Details tab. (1) Type. (2) Favourite star. (3) Password. (4) Generate. (5) Rotation Due. (6) TOTP Seed. (7) Strength meter. (8) Quick rotation dates.*

| Field | What to enter |
|---|---|
| **Type** | **Login** for a user name and password. **API Key** for a key or token (see below). |
| **Name** (required) | What you would search for. Include the device or system. |
| **Description** | One line about what it is for. |
| **Username / ID** | The sign-in name. Stored encrypted. |
| **Password / Key** (required) | The secret. The eye shows or hides it. The **?** button (4) fills in a generated password: a readable phrase with a number and a swapped symbol. A bar under the field (7) rates it **Weak**, **Fair** or **Strong** as you type, with the length. It is advice only; it never blocks saving. |
| **Rotation Due** | The date the password should be changed. The buttons **+90 days**, **+180 days**, **+1 year** (8) fill it in from today; **Clear** empties it. Feeds the **Credential rotation due** report (see [Report reference](62-report-reference.md)). |
| **TOTP Seed** | The secret key behind a two-factor code, only for **Login**. When the service shows a QR code, choose its "enter the key manually" option and paste that key here. Stored encrypted. |
| **URI** and **URI 2** | Web addresses or management URLs. They become links and copy buttons. |
| **Relation** tab | **Contact** and **Asset** links. Only offered in a department workspace, and only lists that department's people and assets. |
| **Notes** tab | Free-text notes and **Tags**. The **+** button beside **Tags** creates a credential tag. |

Choosing **API Key** relabels the form and hides the one-time-code field, because a key is not used with a code:

![The New Credential form with Type set to API Key](images/knowledge/20-cred-new-apikey.png)

*Figure 8 — With **API Key** selected the fields become **Key ID**, **API Key / Secret**, **Base URL** and **Docs / Console URL**.*

An **API Key** credential shows an **API Key** badge beside its name in the list and in the credential dialog, and the type filter above the list picks them out.

Never put a real password into an example, ticket or screenshot. Everything in this guide is made up.

### Look up a one-time code

For a login that uses a code, rest the pointer on **Hover..** in the OTP column of the list. The six-digit code replaces it and changes every 30 seconds. In the credential dialog the TOTP row reads **Hover to reveal...**, but the code itself appears in the list row behind the dialog, not in the dialog; read it from the list.

To see everything about a credential, select its **name**.

![The credential dialog with the password revealed](images/knowledge/18-cred-view.png)

*Figure 9 — The credential dialog: username, password, TOTP, address, notes and recent history. Username, password and address each have a copy button.*

Opening a credential and showing a one-time code are recorded, so administrators can see who looked at what. Look things up when you need them.

### Edit, move or archive a credential

![The row menu of a credential](images/knowledge/34-cred-row-menu.png)

*Figure 10 — The **...** menu. (1) **Relationships**. (2) **Edit**.*

1. Select **...** on the row, then **Edit**. The **Details**, **Relation**, **Notes** and **History** tabs match the add form. **History** lists who changed which field and when. It never shows old or new passwords, only that the password changed.
2. Select **Save**. Changing the password also updates the **password changed** date. The app keeps no screen to undo a wrong password, so copy the old one first if unsure.
3. **Move** puts the credential in another folder of the same department (workspace only).
4. **Archive** hides it from the list. Select the **Archived** button above the list to see archived credentials, then **Restore** to bring one back.
5. **Delete** appears only for archived credentials, needs Full access, and is permanent.

![The History tab of the Edit Credential dialog](images/knowledge/35-cred-edit-history.png)

*Figure 11 — The History tab: when, who, which field. Password values are never shown.*

Tick several rows to get **Bulk Action** with **Favorite**, **Unfavorite**, **Assign Tags**, **Archive** and, in a department workspace, **Move**. In the **Archived** view the bulk actions are **Restore** and **Delete**; **Delete** there asks you to confirm.

### Relate a credential to other records

**Relationships** in the row menu opens a pop-up with the same card that appears on an asset page: what the credential is linked to, what refers to it, and **Link item** to add a link (**depends on**, **runs on**, **supported by**, **documented by** or **related**). Credentials that you attached to an asset or service in their own forms already show there as read-only "from ..." rows. See [Assets](32-assets.md#relationships).

### Work in a department workspace

Open a department (**Organization** → **Departments**) and select **Credentials** under **Documentation**.

![The Executive Office workspace credentials list with folder tabs](images/knowledge/21-cred-workspace.png)

*Figure 12 — A department workspace. (1) Folder tabs. (2) New Credential. (3) The department's own sidebar.*

The workspace shows only that department's credentials. Compared with the company view it adds:

- **Folders.** The **Root** tab and one tab per folder, each with a count. Use **New Folder** in the **New Credential** menu, and the **...** at the right of the tab row to rename a folder. An administrator can delete an empty folder.
- **Relation** tab in the form, to tie a credential to a contact or an asset from that department.
- **All Asset Locations** filter.
- **Import** and **Export** of CSV, and **Share** in the row menu.

![The Relation tab of the New Credential form](images/knowledge/22-cred-relation.png)

*Figure 13 — The Relation tab.*

Access limits apply everywhere. If an administrator has limited you to certain departments, you only see and open the credentials of those departments, in every view.

**Import** takes a CSV with the columns Name, Description, Username, Password, TOTP, URI (a sample file is linked in the dialog). A name that already exists in that department is skipped. **Export** downloads a CSV of the department's active credentials with the **usernames, passwords and one-time secrets in plain text**, so it is limited to **Full** access. Treat the file like a password and delete it after use.

**Share** creates a secure link, with an expiry of 1 hour, 1 day, 1 week or 1 month and an optional **Delete after view**. If you choose a person and mail is set up, the app emails them the link, so check the address first. Shared credentials show **Shared** in the list until the link expires.

### Link a credential from a Knowledge Base article

An internal article can show a **Reveal linked credential** button. See [Knowledge Base](30-knowledge-base.md#link-a-credential-from-an-article).

## Printers

![The Printers list with numbered call-outs](images/knowledge/27-printers-list.png)

*Figure 14 — Printers. (1) New Printer. (2) Search. (3) Archived. (4) A printer name opens its details. (5) The row menu.*

The company view lists the **company-wide** printers, the ones not tied to a department. A department's own printers appear only in that department's workspace, under **Documentation** → **Printers**. A printer you add from the company view is company-wide; one you add in a workspace belongs to that department.

### Add a printer

1. Select **New Printer**.
2. Enter a **Printer Name** (required), then whatever you know: **IP Address**, **Location**, **Physical Location** (for example "2nd floor copy room"), **Model**, **Serial Number**, **MAC Address** and **Notes**.
3. Select **Create**.

![The New Printer form](images/knowledge/28-printer-new.png)

*Figure 15 — New Printer.*

**Location** is the company site. In the company view it lists your sites. In a department workspace it only lists locations created for that one department alone, which is often none; type the place in **Physical Location** instead, or add the printer from the company view.

Select a printer's name to see its details:

![The printer details dialog](images/knowledge/29-printer-details.png)

*Figure 16 — Printer details: IP address, model, location, serial number, MAC address and notes.*

Search covers the name, IP address, location, model and serial number. The **...** menu has **Edit** and **Archive** (Modify) and, on the **Archived** view, **Restore**. **Delete** appears only when an administrator has switched on **Allow permanent deletes of archived records** (**Administration** → **Settings** → **Security**, off by default) and needs Full access.

## Network drives

![The Network Drives list](images/knowledge/30-drives-list.png)

*Figure 17 — Network Drives. (1) New Network Drive. (2) The drive name opens its details. (3) The drive letter. (4) The path.*

The list works like Printers: the company view shows company-wide drives; a department's drives are in its workspace. A department with no drives yet shows a short message with an **Add the first network drive** button.

### Add a network drive

1. Select **New Network Drive**.
2. Enter a **Name** (required), a **Drive Letter** (A: to Z:; C: is greyed out as the system drive), the **Path** such as `\\SRV-FILE-01\Company`, a **Purpose** and **Notes**.
3. Select **Create**.

![The New Network Drive form](images/knowledge/31-drive-new.png)

*Figure 18 — New Network Drive.*

This list is documentation only. It does not map drives on anyone's computer. Archive, restore and the permanent-delete switch work as they do for printers.

## Reference

| List | Columns | Search covers |
|---|---|---|
| Credentials | Name (with star, type badge, description and tags), Username / ID, Password / Key, OTP, URI, related contact or asset, Department (company view), Action | Name, description, URI, tag, department name |
| Printers | Printer (with location), IP Address, Model, Serial / MAC, Action | Name, IP, location, physical location, model, serial |
| Network Drives | Drive, Letter, Path, Purpose, Action | Name, letter, path, purpose |

| Action | Credentials | Printers and Network Drives |
|---|---|---|
| View, show in place, copy, hover for OTP | Read | Read |
| Add, edit, move, archive, restore, link | Modify | Modify |
| Delete (permanent), CSV export | Full | Full, and delete only if the installation allows it |

## Tips and good practice

- Name credentials after the thing they open, with the device tag: "Edge Firewall (FW-EDGE-01) - Admin".
- Set **Rotation Due** on shared or high-risk logins and check the rotation report each month.
- Store the one-time secret with the login so on-call staff need no separate authenticator.
- Prefer **Share** with a short expiry over pasting a password into a ticket or chat.
- Prefer the copy button to the eye: the value never appears on a screen that someone could photograph.
- Keep a copy of the master key offline, separate from your backups.
- Keep printers and drives current: a wrong IP is worse than none. Record changes as you make them.

## Related guides

- [Knowledge Base](30-knowledge-base.md)
- [Assets](32-assets.md)
- [Report reference](62-report-reference.md)
- [Users, roles and department logins](80-users-roles-and-department-logins.md)
- [Settings reference](90-settings-reference.md)
