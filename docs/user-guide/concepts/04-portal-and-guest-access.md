# Employee portal and guest links

Two ways people outside the IT team use RivetIT: the employee portal (a signed-in web site for employees) and guest links (a private link that opens one thing without signing in). This chapter explains how each one proves who you are and how much it lets you see. Administrators and anyone answering "why can this person see that?" should read it.

## In one minute

The **employee portal** is for people at your company. They sign in with a password or company single sign-on, and RivetIT shows them their own tickets and devices. People marked as the primary or a technical contact of their department can also see that department's tickets, devices and contacts. Portal people do not see the IT staff screens, except contacts whose login was also given an agent role, who reach the modules that role allows.

A **guest link** is a long random address sent by email. It has no sign-in: whoever holds the link can use it. So each link opens exactly one thing (one ticket, one shared file, one approval, one form) and some links expire or stop working after use. Treat a guest link like a password and send it only to the person it is for.

## How it works

### Employee portal

![A flow chart of employee portal access: the sign-in method, the portal switch, the matching login, the two-factor step, the session, the checks on every page, and what a contact can see](diagrams/portal-access.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2 | client/login_microsoft.php, client/login_oidc.php, client/login_odoo.php |
| 3 | login.php (CLIENT FLOW), client/login_oidc.php, client/login_microsoft.php, client/login_odoo.php |
| 4 | login.php (query of users, contacts, clients), includes/portal_entra.php (portalEntraResolveLogin), includes/oidc_portal.php (portalOidcEligibleAccount), includes/odoo_portal.php (portalOdooEligibleAccount) |
| 6 | login.php (portal_mfa_login step, 300 seconds, 5 attempts) |
| 7 | login.php (portalCompleteLogin), client/login_microsoft.php |
| 8, 9 | client/includes/check_login.php (force MFA gate) |
| 10 | client/includes/check_login.php (live contact, live department, portal flag, secSessionEnforce) |
| 11, 12, 13 | client/tickets.php, client/ticket.php, client/contacts.php, client/assets.php, client/documents.php |

</details>

### The same flow as text

1. **You:** Choose password, Microsoft Entra, company SSO or Odoo on the sign-in page → SSO: go to step 2; password: go to step 3.
2. **Identity provider:** SSO only: the provider confirms who you are and returns to RivetIT (outside service) → go to step 3.
3. **RivetIT:** Is the Department Portal switched on? (security check) → no: go to step 5; yes: go to step 4.
4. **RivetIT:** Find an active login set to this sign-in method in a live department (the contact check is made on the first page; for Odoo the employee must also be active and the department status Active) (security check) → none found: go to step 5; password login: go to step 6; SSO login: go to step 7.
5. **RivetIT:** Refused with a general message; the failure is logged
6. **You:** Password logins with two-factor: 6-digit code, 5 tries within 5 minutes (security check) → code ok, or none set: go to step 7.
7. **RivetIT:** Start a portal session with its own idle and maximum-length clocks → go to step 8.
8. **RivetIT:** Two-factor required but not set up? (security check) → yes: go to step 9; no: go to step 10.
9. **RivetIT:** Only the profile page opens until you set it up → go to step 10.
10. **RivetIT:** Every page: login, contact and department still active, portal still on (security check) → no: go to step 14; yes: go to step 11.
11. **RivetIT:** Primary or technical contact of the department? → yes: go to step 12; no: go to step 13.
12. **RivetIT:** Your own requests and devices, plus the department's tickets, assets, contacts and documents
13. **RivetIT:** Your own requests and devices only
14. **RivetIT:** Session ended; you sign in again

### Guest links

![A flow chart of guest links: staff create a link with a random secret, it is e-mailed, the recipient opens it, RivetIT checks the secret and any expiry or view limit, and then allows one kind of action](diagrams/guest-links.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1, 2 | agent/post/ticket.php (ticket_url_key), agent/ajax.php (share_generate_link), agent/post/task.php and includes/task_approval_guard.php (approval keys), agent/post/outtake.php, agent/post/worksheet.php, src/Reports/ReportScheduler.php (storeExport) |
| 3 | agent/post/ticket.php (portal_link in ticket e-mails), src/Reports/ReportScheduler.php |
| 5 | guest/guest_view_ticket.php, guest/guest_view_item.php, guest/worksheet_sign.php, guest/outtake_sign.php, guest/report_download.php |
| 7 | guest/guest_view_item.php, guest/guest_download_file.php, includes/shared_item_views.php (sharedItemClaimView), src/Reports/ReportScheduler.php (fetchExport) |
| 8, 9 | guest/guest_view_ticket.php, guest/guest_post.php, guest/guest_rate.php |
| 10 | guest/guest_post.php (approve_ticket_task), includes/portal_approval_guard.php (guestApprovalKeyCondition, clientApprovalAnswerReason) |
| 11 | guest/guest_post.php (sign_outtake, sign_worksheet), guest/outtake_sign.php, guest/worksheet_sign.php |
| 12 | guest/guest_view_item.php, guest/guest_download_file.php, guest/report_download.php |
| 13 | guest/guest_post.php |

</details>

### The same flow as text

1. **Staff:** Send a ticket e-mail, share an item, ask for an approval, an equipment form or a CSV report → go to step 2.
2. **Database:** A random secret is stored with the record (shared items and reports can expire) (stored data) → go to step 3.
3. **Email server:** The link is e-mailed to the recipient (outside service) → go to step 4.
4. **Recipient:** Opens the link in a browser; no sign-in → go to step 5.
5. **RivetIT:** Does the secret match exactly one record? (security check) → no: go to step 6; yes: go to step 7.
6. **RivetIT:** A plain error page; nothing is shown
7. **RivetIT:** Shared items: active, not expired, under the view limit? Reports: not expired. (security check) → no: go to step 6; yes: go to step 8.
8. **RivetIT:** Which kind of link? → ticket: go to step 9; approval: go to step 10; form: go to step 11; shared item, report: go to step 12.
9. **Recipient:** Ticket link: read public replies; reopen, close or rate depending on ticket state
10. **RivetIT:** Approval link: must be that recipient's key and still pending; one answer only (security check) → accepted: go to step 13; refused: go to step 14.
11. **Recipient:** Equipment form or worksheet: sign once → go to step 13.
12. **Recipient:** Shared document, file or login, or a report file: view or download
13. **Database:** Answer recorded; an approval notes the guest link and address
14. **RivetIT:** The page says the approval cannot be answered from this link and offers no Approve button

## Details

### Portal sign-in

- **Switch.** Everything depends on **Enable Department Portal** (Settings → Modules). Turning it off blocks new sign-ins and ends sessions already open at their next page.
- **Login types.** A portal login is a department contact with a login. Its **Sign-in method** (set under **Administration → Users → Department logins**, see [Department logins](../reference/05-portal-and-templates.md#department-logins)) decides how it signs in: a local password, Microsoft Entra, OpenID Connect or Odoo. A login only works with its own method.
- **Same email as a staff account.** The sign-in page asks **Log in as Agent** or **Log in as Department**.
- **Two-factor.** A password login that has an authenticator app asks for the 6-digit code (5 tries, 5 minutes, and the same per-account limit as staff). If an administrator requires two-factor and the contact has not set it up, only the profile page opens. Single sign-on logins skip this step.
- **Passwords.** An administrator sets the first password (at least 8 characters). When the person changes it, or resets it from **Forgot password?**, the staff password policy applies, so the **Minimum length** in the sign-in policy (default 12) is the real minimum. See [Minimum length](../reference/04-users-roles-and-security-a.md#minimum-length).
- **Forgot password.** The reset link is valid for up to 1 hour and works once, but when the scheduled job (cron, every 5 minutes) is enabled it also clears every pending reset link on each run, so a link usually stops working within minutes. Ask the person to request a new link and use it straight away. Reset e-mails need outgoing mail to be set up. At most 3 reset emails per account in 15 minutes and 20 requests per address in 15 minutes, and a second email is not sent within 2 minutes. The page always says "If your account exists, a reset link is on its way", so it does not reveal which emails have accounts. A reset signs out the login's other sessions.
- **Sessions.** Portal sessions follow the same **Idle timeout** and **Maximum session length** as staff (see [Sign-in and sessions](03-sign-in-and-sessions.md)). There is no "Stay signed in" for portal logins.
- **Checked on every page.** The login must still be active and not archived, its contact and department must still be live, and the portal must still be on. Archiving a department or moving the contact to another department ends the session.

### What a portal person can see

| Who | Sees |
|---|---|
| Any department contact | Own tickets (the **Mine** list), own devices, notifications, knowledge base and catalog requests. A ticket page is checked again for ownership. |
| Primary contact or a contact marked technical | Also the department's tickets (the **Department** list), assets, contacts, documents, domains, certificates and contracts, and can edit the department's other contacts (not the primary contact and not their own entry; the primary contact is managed by IT). |
| Primary contact only | Can change a person's email or sign-in method. |
| Contacts with a **Portal role** of supervisor or manager | After a password sign-in (with Training on) they land on **Training**; after single sign-on they land on the portal home and open Training from there. Managers, primary and technical contacts see the whole department's training; supervisors see people below them in the manager chain. |
| Contacts whose login also holds an agent role | Reach the agent modules that role allows. |

An administrator can preview a department's portal read-only without signing in as anyone (**Portal preview**); the preview is read-only and does not sign in as any contact, so it shows no one's own tickets or PIN. It does show the department's shared data (contacts, tickets, assets, documents) because it renders the full administrator view. See [Portal administration](../72-portal-administration.md).

### Guest links: what each one opens

| Link | How it is made | What it opens | Limits |
|---|---|---|---|
| Ticket link, in ticket emails | A 32-character random key stored on the ticket | The ticket with its public replies only (internal notes never show). A resolved ticket offers **Reopen ticket** and **Close ticket**. A closed ticket offers a 1 to 5 rating and an optional comment of up to 1000 characters when satisfaction ratings are on. | No expiry: it works while the ticket exists. It cannot post a reply; the page asks the person to sign in or reply by email. The email star links rate with one click (the first rating wins). Closing is refused while equipment return paperwork is outstanding. |
| Shared document, file or login | **Share** pop-up on a record. Needs Support at Modify level; a login also needs vault access, a recent password confirmation and room under the reveal limit | A document is shown. A file shows a download link. A login shows its username, password and one-time code, shown after a key that is generated when the share is created and sits after the `#`, which browsers do not send when the link is opened. The key is still in the e-mailed link, so it sits in the outgoing mail queue until it is sent and cleaned up by the scheduled job, and in the recipient's mailbox. | **Expires** after 1 hour (the pop-up default), 1 day, 1 week or 1 month; a login always expires (1 week if none chosen). **Delete after view** allows one view; otherwise views are unlimited. Each document, login and file download uses a view. Expired or used-up shares are removed by the scheduled job (cron, normally every 5 minutes). They are refused at view time even before the job removes them. Opening a share creates a "Share Viewed" notification and a log row. An administrator or agent can delete a share. |
| Task approval | A 32-character key per approval, and a separate key per recipient for newer approvals | The task and its ticket while pending; after an answer only a note that it is no longer shown | Approved once; a second click does nothing. The key is replaced when the department or contact changes and the approval is withdrawn when the ticket closes. Only the recipient's own link can answer, and the person who asked cannot answer. The answer is recorded as "Guest link" with the address. |
| Equipment return form or worksheet | A 64-character random token | A form to fill in and sign with a name and drawn signature | One signature. After that the link shows the signed form only. No expiry. |
| Scheduled report (CSV) | A 64-character random token; only its hash is stored | A report file download, for schedules set to CSV only | Expires after 7 days; any number of downloads. PDF reports are attached to the e-mail, and the tables and summary formats put the content in the e-mail body, so they use no link. |

Guest pages send strict security headers and cannot be shown inside another site's frame.

### Another public page: the certificate check

The QR code on every training certificate opens `/verify/?t=<code>`. It is not a guest link: it opens no record, only a small status answer (name, course, dates, certificate number and whether the certificate is current). It starts no session, sets no cookie and runs no JavaScript, and it is rate limited (240 a minute overall, 20 a minute per visitor). An administrator can switch it off. See [Training and the kiosk](17-training-and-the-kiosk.md#checking-a-certificate-from-its-qr-code).

### What goes wrong

- "Oops, something went wrong" or "No item to view": the key is wrong, the share expired, the view limit was used, or the record was deleted. Send a new link.
- A credential link says the key is missing: the part of the address after `#` was cut off when the link was copied.
- A person forwarded their link: it works for whoever has it. Delete the share, or for an approval change the contact so the key is replaced.
- Mail scanners that open every link can use up a "view once" share, give a star rating or answer an approval (the approval link changes state when opened). A guest can only approve through the link; there is no decline. Prefer an expiry over "view once" for recipients behind a scanner.

### Who can change it

Support staff at Modify level create shares; administrators turn the portal on, manage department logins and choose the sign-in policy. The settings behind these pages are in [Employee portal](../reference/05-portal-and-templates.md#employee-portal) and [Department logins](../reference/05-portal-and-templates.md#department-logins).

## Related guides

- [Sign-in and sessions](03-sign-in-and-sessions.md)
- [The employee portal for employees](../70-employee-portal-for-employees.md)
- [Portal for leads, HR requests and approvals](../71-portal-for-leads-hr-requests-and-approvals.md)
- [Portal administration](../72-portal-administration.md)
- [Users, roles and department logins](../80-users-roles-and-department-logins.md)
