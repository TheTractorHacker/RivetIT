# Your account

Your account pages hold everything that belongs to you and nobody else: your name and email signature, your password, two-step sign-in and passkeys, the browsers and phones signed in as you, your display preferences, your recent activity and your calendar colour. This page walks through each one.

| | |
|---|---|
| **Where to find it** | User menu (your name, top right) → **Account**. Address: `/agent/user/user_details.php`. |
| **Who can use it** | Every agent (technician or administrator). No permission level is needed. Employees who sign in to the Department Portal have their own **Profile** page instead (see [Employee portal for employees](70-employee-portal-for-employees.md)). |
| **Turn it on** | Nothing to turn on. Administrators decide some of what you can choose here: password length and two-step sign-in rules (Administration → Settings → **Security**), and which notification categories exist (Administration → Settings → **Notifications**). |

## What it's for

Use these pages to keep your own sign-in safe and to make RivetIT behave the way you like. You can change all of it without asking an administrator, except your **Role**, which only an administrator can change.

New in 26.10.84 to 26.10.91: the user menu you open to reach **Account** is more compact (a small photo beside your name, a solid panel that sits clear of the top bar), and your **calendar subscription link** is now a secret you can regenerate (see [Calendar and appointments](21-calendar-and-appointments.md#sync-your-schedule-to-another-calendar-app); re-copy it once after the update).

New in 26.10: **recovery codes** for two-step sign-in, the **Active sessions** list with **Sign out everywhere**, the **Connected AI tools** list, turning notification categories off in your bell, and a code check before two-step sign-in can be turned off.

## A quick tour

Opening **Account** replaces the main sidebar with a small one.

![The Account details page with the account sidebar, avatar, fields and the email signature editor](images/getting-started/20-account-details.png)

*Figure 1 — Account → Details. The signature shown was made with **Use Template** and not saved.*

The sidebar offers five pages: **Details**, **Security**, **Preferences**, **Activity** and **Integrations** (2). The arrow at the top, **Account** (1), returns you to your start page. **Integrations** is hidden from module-only logins (see [Roles and what you see](01-signing-in-and-the-app-shell.md#roles-and-what-you-see)).

## Common tasks

### Update your details and email signature

1. Open **Account → Details**.
2. Change your **Name**, **Email**, **Job Title** or **Direct Phone**. **Role** is read-only. Your email address is also your sign-in name.
3. To add a photo, click **Upload (3)** and choose a JPG, PNG, GIF or WebP picture. **Remove** clears it.
4. In **Email Signature**, write your own or click **Use Template (4)**. The template builds a signature from your photo (or the company logo), name, job title, direct phone, the company's phone and website, and your email. **Shrink** and **Grow** resize the whole signature at once. **Use Template** replaces whatever is in the box.
5. Click **Save Changes (5)**.

The signature is added to ticket replies and emails you send from RivetIT. If you change your email address and outgoing email is set up, RivetIT sends a notice to your **old** address. Changing it does not sign you out.

### Security: password, two-step sign-in and passkeys

Open **Account → Security**. The page is a stack of cards.

![The Security page: password, two-factor authentication with recovery codes, active sessions, passkeys and mobile app tokens](images/getting-started/21-account-security.png)

*Figure 2 — Account → Security for a user who has two-step sign-in on. (1) **Update Password**, (2) **Disable**, (3) the **Recovery codes** area, (4) **Make new recovery codes**.*

#### Change your password

1. Enter your **Current Password** and a **New Password**. The page tells you the minimum length (12 characters unless an administrator raised it) and that it must not be the same as your name or email address.
2. Click **Update Password (1)**.

You are signed out of every browser straight away, including this one, and any "Stay signed in" memory is cleared. Sign in again with the new password. If outgoing email is set up, RivetIT emails you a confirmation. An administrator can also switch on a breached-password check; if your new password appears in a public breach list, you are asked to choose another.

#### Turn on two-step sign-in

Two-step sign-in (also called MFA, multi-factor authentication) asks for a 6-digit code from an authenticator app each time you sign in, on top of your password. Any standard authenticator app works.

![The multi-factor authentication pop-up with a QR code, a code box and the Enable button](images/getting-started/26-mfa-enable.png)

*Figure 3 — The pop-up behind **Enable MFA**. The QR code and secret in this picture are examples.*

1. Click **Enable MFA** on the **Two-Factor Authentication** card.
2. Scan the QR code **(1)** with your authenticator app, or copy the secret shown under it.
3. Type the 6-digit code from the app into the box **(2)**.
4. Click **Enable (3)**.

The card then shows **Enabled**, and RivetIT shows you **ten recovery codes**, once. Copy them somewhere safe, away from this device (a password manager or a printout in a drawer). Turning MFA on also ends every other browser's "Remember Me" trust, so each browser asks for a code once more.

#### Recovery codes

A recovery code lets you sign in if you lose your phone. Each code works **one time**, in place of the authenticator code, at the sign-in step **Lost your authenticator? Use a recovery code**.

![The recovery codes area showing ten newly made codes in a warning box and a 10 left badge](images/getting-started/25-recovery-codes.png)

*Figure 4 — Right after **Make new recovery codes**. (1) The codes, shown once. (2) How many are left.*

- The badge shows how many are left. It turns amber at three or fewer.
- To make a fresh set, type your **Current password** and click **Make new recovery codes**. The old codes stop working at once.
- RivetIT keeps only a scrambled form of each code, so it can never show you an old set again.
- When someone signs in with a recovery code, RivetIT tells them so (with the number left once three or fewer remain) and, if outgoing email is set up, emails you that one was used. If it was not you, change your password.

#### Turn two-step sign-in off

Click **Disable** and type a current 6-digit code or one of your recovery codes. This check is new: being signed in is no longer enough to turn MFA off.

![The Disable Multi-Factor Authentication pop-up asking for a 6 digit code or a recovery code](images/getting-started/24-mfa-disable.png)

*Figure 5 — The code check before MFA can be turned off.*

Turning it off also deletes your recovery codes and your remembered browsers, and emails you a notice if mail is set up. You cannot disable MFA if an administrator has switched on **Force MFA** for your account. If your administrator requires MFA for everyone or for administrators, you see the page **Multi-Factor Authentication Enforced** after signing in until you enrol. When a new rule has a grace period (7 days by default), a notice says "Two-factor authentication is required on your account. Set it up under Account > Security before" the date, and you can keep working until then. Accounts that sign in through a company identity provider are exempt, because the provider asks for the second step.

#### Active sessions and Sign out everywhere

![The Active sessions list with This browser marked, a Passkeys card and Mobile App Tokens](images/getting-started/22-sessions-passkeys.png)

*Figure 6 — Further down the Security page. (1) **Sign out everywhere**, (2) the current browser, (3) a **Sign out** button for another browser, (4) **Add Passkey**.*

**Active sessions** lists every browser that is signed in as you: its browser signature, IP address, when it signed in and when it was last active. Your current one is marked **This browser (2)**. Click **Sign out (3)** beside another to sign out only that browser. **Sign out everywhere (1)** ends them all, including this one, and clears your remembered browsers. Use it if you left yourself signed in on a shared computer or lost a laptop.

A session also ends by itself after sitting idle (eight hours by default) or after the maximum session length an administrator sets (14 days by default, at most 90). A page left open in the background does not keep a session alive.

#### Connected AI tools

If your administrator has turned on Remote MCP with built-in sign-in, a **Connected AI tools** card lists the AI apps you allowed to read RivetIT as you, read-only and limited to what your role can see. Click **Remove** beside one to cut it off immediately. See [AI and Remote MCP](103-ai-and-remote-mcp.md).

#### Add a passkey

A passkey lets you sign in with your fingerprint, face or device PIN instead of a password.

1. Click **Add Passkey (4)**.
2. Give it a name that tells you which device it is, for example "MacBook Touch ID".
3. Click **Register Passkey** and confirm on your device.

The list shows each passkey with when it was added and last used. The trash button removes one after you confirm. Passkeys need a device that supports them and a secure (HTTPS) connection. If credentials show as locked after a passkey sign-in, sign in once with your password. If the card warns that passkeys cannot open the credential vault yet, an administrator still has to set up the vault key under Administration → Settings → **Security**; until then, a passkey on a new browser shows the vault as locked.

#### Mobile app tokens and Trainer PIN

![The Mobile App Tokens card listing two phones with Revoke buttons](images/getting-started/23-mobile-tokens.png)

*Figure 7 — Mobile App Tokens. (1) **Revoke** signs that device out of the RivetIT mobile app.*

**Mobile App Tokens** lists phones and tablets signed in to the RivetIT mobile app, with a bell icon where push notifications work. **Revoke** signs one out after you confirm.

**Trainer PIN** appears only if you are a trainer on the Training module. It is the 6-digit PIN you use at the training kiosk as a trainer, separate from your own learner PIN. Type it twice and choose **Set Trainer PIN** (or **Change Trainer PIN**). It cannot be a straight run (such as 123456), a repeated pattern or your previous PIN. Setting a new one also clears a lock caused by wrong entries. See [Kiosks, devices, PINs and fleet links](45-kiosks-devices-pins-and-fleet-links.md).

### Choose your preferences

Open **Account → Preferences**.

![The Preferences card with Theme, Calendar starts on and Records per page](images/getting-started/27-preferences.png)

*Figure 8 — Account → Preferences.*

| Setting | What it does |
|---|---|
| **Theme (1)** | **Company default** follows what your administrator chose. **Light** and **Dark** override it for you alone. |
| **Calendar starts on (2)** | **Sunday** or **Monday**, on the Calendar page only. |
| **Records per page (3)** | 5, 10, 20, 50, 100 or 500 rows in lists. A list's own footer changes the same setting. |

Click **Save Preferences (4)** for changes to take effect. The dark theme is pictured in [Themes](01-signing-in-and-the-app-shell.md#themes).

#### Choose what reaches your phone and your bell

Below the preferences, the **Push Notifications** card has three parts.

![The Push Notifications card with My Devices and two lists of category switches](images/getting-started/28-push-and-bell-categories.png)

*Figure 9 — Notification choices. (1) Save the phone list, (2) the **Backups** category switched off for the bell, (3) save the bell list.*

- **My Devices** lists your signed-in phones, whether push works on each (bell icon), and whether it was **Active** in the last seven days, **Idle** or **Never used**. **Revoke** signs one out. **Send Test Notification** appears once a phone can receive push.
- **What gets pushed to your phone** has a switch for each category that an administrator allowed.
- **What shows in your notification bell** works the same way for the bell in the top bar. Turning a category off stops those notifications from being created for you at all.

The categories are **Tickets**, **Expirations**, **Backups**, **Training** and **System & Admin**. A category an administrator turned off does not appear here. Some kinds of notification belong to no category and always show. Push needs the RivetIT mobile app and an administrator to have configured push.

### Review your sign-in history and activity

Open **Account → Activity**.

![Recent Sign-ins and Recent Activity tables](images/getting-started/30-account-activity.png)

*Figure 10 — Account → Activity. (1) Your last sign-ins, (2) your last actions.*

**Recent Sign-ins** shows your last ten successful sign-ins: when, device, browser and IP address. **Recent Activity** shows your last fifteen actions (type and description, such as "changed the status of a ticket"). Check these if you suspect someone else used your account. Administrators also see a **Full audit log** link.

### Set your calendar colour

Open **Account → Integrations**.

![My Calendar Color with a colour box and Save Color, and the Outlook Calendar Sync card](images/getting-started/31-account-integrations.png)

*Figure 11 — Account → Integrations. (1) Colour box, (2) **Save Color**, (3) the Outlook status message.*

**My Calendar Color** colours your appointments on the calendar, so a dispatcher can tell technicians apart. Pick a colour (1) and click **Save Color (2)**.

The personal address you paste into Outlook, Apple Calendar or Google Calendar is not on this page. It is on **Work → Calendar**, in the **Calendar Sync** card, with a **Regenerate calendar link** button ([details](21-calendar-and-appointments.md#sync-your-schedule-to-another-calendar-app)).

**Outlook Calendar Sync** copies your scheduled ticket appointments to your Outlook calendar. It only works after an administrator completes the Microsoft setup under Administration → Settings → **Calendar sync**; until then the card says so (3). Once it is set up, click **Connect Outlook Calendar** and sign in to Microsoft. **Disconnect Outlook Calendar** removes the link. This depends on a Microsoft 365 tenant and could not be verified live for this guide.

## Reference

| Card or page | Field | Notes |
|---|---|---|
| Details | Name, Email, Job Title, Direct Phone | Name and Email are required. Role is read-only. |
| Details | Photo | JPG, PNG, GIF or WebP. |
| Security → Password | Current Password, New Password | At least 12 characters (administrator may raise it). Signs you out everywhere. |
| Security → Two-Factor Authentication | Enable MFA, Disable, Recovery codes | Ten single-use codes. Disable needs a code. |
| Security → Active sessions | Sign out, Sign out everywhere | Default idle limit 8 hours, maximum 14 days (administrator can change). |
| Security → Passkeys | Add Passkey, delete | Needs HTTPS and a supporting device. |
| Security → Mobile App Tokens | Revoke | Signs the device out of the mobile app. |
| Preferences | Theme, Calendar starts on, Records per page | Per user. |
| Preferences | Push and bell categories | Only categories an administrator allowed. |
| Activity | Recent Sign-ins (10), Recent Activity (15) | Read-only. |
| Integrations | My Calendar Color, Outlook Calendar Sync | Not shown to module-only logins. |

## Tips and good practice

- Turn on MFA or add a passkey, and keep your recovery codes offline. Both protect the credential vault behind your account.
- Check **Active sessions** now and then, and after travelling, and sign out browsers you do not recognise.
- Make a new set of recovery codes as soon as the badge shows three or fewer left.
- Mute notification categories you never act on, so the bell stays useful.
- If you forget your password, an administrator sets a new one for you (Administration → Users → edit the user). The **Forgot password?** link on the sign-in page is for Department Portal accounts only.

## Related guides

- [Signing in and the app shell](01-signing-in-and-the-app-shell.md): the sign-in page, the sidebar, search and notifications.
- [Users, roles and department logins](80-users-roles-and-department-logins.md): roles, passwords reset by an administrator and Force MFA.
- [Sign-in security and single sign-on](81-sign-in-security-and-single-sign-on.md): the MFA policy, grace period and session limits.
- [Notifications settings](90-settings-reference.md): the administrator side of push and bell categories.
