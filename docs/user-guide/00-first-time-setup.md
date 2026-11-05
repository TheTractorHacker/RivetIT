# First-time setup

This page is for the administrator who installs RivetIT. It covers the three ways to put RivetIT on a server, the browser installer that creates your company and first administrator, and the short list of jobs to finish before anyone else signs in. Everyone else can skip to [Signing in and the app shell](01-signing-in-and-the-app-shell.md).

| | |
|---|---|
| **Where to find it** | Your RivetIT address followed by `/setup/`. A brand-new install sends you there on its own. |
| **Who can use it** | Whoever can reach the server before it is set up. There is no sign-in yet, and none is needed. |
| **Turn it on** | Nothing to turn on. The installer switches itself off when you finish. |

## What it's for

A new RivetIT server is an empty application and an empty database. Setup connects the two, creates the first administrator, records your company details and picks your language, currency and time zone. The browser installer takes about five minutes. The jobs after it (backups, the scheduler, mail) take longer and matter more.

Before you start you need:

- A running RivetIT web server, installed one of the ways described next.
- An **empty database** and a database user that can create tables in it. The installer does not create the database for you. (The `deploy/install.sh` script and Docker Compose both create it for you.)
- The address people will use to open RivetIT, ideally a proper host name with HTTPS. See [DNS, HTTPS and mail](#dns-https-and-mail-what-the-installer-cannot-do-for-you).

## Choose how to install

| Way | Best for | What it sets up |
|---|---|---|
| **Docker Compose** (`docker compose up -d --build`) | Trying RivetIT out, a small self-hosted install | A web container (nginx, PHP, a Redis instance and the scheduler loop) and a database container. No HTTPS and no server hardening: put a reverse proxy in front of anything real. You then finish in the browser installer. |
| **`deploy/install.sh`** (bare metal, Ubuntu or Debian) | A production server | Packages, database, HTTPS certificate, hardening, a cron entry, Redis, and the app's own first-run setup. |
| **`scripts/setup_cli.php`** | Scripted installs | Only the application setup, with no browser. You supply the database details and the first administrator as options. |

`deploy/install.sh` is the most complete. Run it as root with your host name:

```bash
sudo deploy/install.sh --domain=rivetit.example.com
```

Options worth knowing (run `sudo deploy/install.sh --help` for all of them):

| Option | What it does |
|---|---|
| `--email=<address>` | Contact address for the Let's Encrypt certificate. Required unless you use `--proxy-mode` or `--skip-tls`. |
| `--proxy-mode` | The server sits behind a reverse proxy that already provides HTTPS. Skips the certificate request and uses a self-signed certificate between the proxy and the server. |
| `--skip-tls` | No certificate at all (for a test box with no public DNS yet). You must add HTTPS yourself later. |
| `--local-proxies=<N>` and `--cloudflare=<yes\|no>` | What sits in front of the server, so RivetIT records each person's real address instead of the proxy's. Editable later under Administration → Settings → **Security**. |
| `--non-interactive` | Never ask questions. Requires the first administrator and company options (`--admin-name`, `--admin-email`, `--admin-password`, `--company-name`, `--country`, `--locale`, `--timezone`, `--currency`). The password appears in the process list while the script runs, so prefer answering the prompt. |
| `--install-backup-timers` | Also installs the server's encrypted nightly backup and its restore test, and creates a backup passphrase file you must copy somewhere safe. |
| `--with-build-host` or `--no-build-host` | Whether to install the optional **RMM Agent Builder**, which lets the server build the endpoint agent installer from the web interface. It installs Docker and gives one account (`rivetit-build`) membership of the `docker` group, which is powerful, so leave it off unless you will use it. It can be added later with `sudo deploy/setup-build-host.sh`. See [Administration: endpoint agent](56-administration-endpoint-agent.md). |
| `--restore-from=<file>` | Install the server and restore a backup in one run (see [Restore a backup instead](#restore-a-backup-instead)). |

`install.sh` also installs **Redis** on the local machine (a small service on port 6380, started by the script). Redis is optional: without it RivetIT still works, but live ticket and chat updates, API rate limits and some job locks are reduced. The Docker image runs its own Redis.

Passwords for staff accounts must be **at least 12 characters** wherever you create one (the browser installer, `setup_cli.php` and the Account page). An administrator can raise that minimum under Administration → Settings → **Security**, but not lower it.

If you prefer one guided run, `deploy/full-restore-deploy.sh` asks about restoring a backup, the database name, a certificate and an extra hardening pass, then calls `install.sh` for you. Every script is described in [Deployment](../DEPLOYMENT.md).

## A quick tour

If you used Docker Compose, or the first-run setup in `install.sh` did not finish, open `/setup/` in a browser. If `install.sh` finished the setup for you, skip to [After the installer](#after-the-installer).

![The installer welcome page with the step menu and the Begin Setup button highlighted](images/setup-wizard/01-welcome.png)

*Figure 1 — The welcome page. The left menu (1) lists the six steps. **Begin Setup** (2) starts them.*

The left menu shows where you are: **1 - Checks**, **2 - Database**, **3 - User**, **4 - Company**, **5 - Region and Language** and **6 - Privacy**. Under **Utilities**, **Restore Backup** moves an existing installation onto this server.

A step saves its answers when you press its **Next** button, and you can leave and come back. The database and first-user steps refuse to run a second time, so a finished install cannot be overwritten by mistake.

## Common tasks

### Install RivetIT step by step

**Step 1 - Check the server**

![The Setup Checks table with a green tick or red cross beside each check](images/setup-wizard/02-checks.png)

*Figure 2 — Step 1, Setup Checks. Green ticks are good. This test server was opened over plain `http://`, so the two SSL checks show red crosses. None of the crosses stops you from continuing.*

1. Click **Begin Setup**. The **Setup Checks** table lists what the installer looked at:

| Group | What it checks | Why it matters |
|---|---|---|
| **PHP Extensions** | `mysqli`, `intl`, `curl`, `mbstring`, `gd` and `xml` are installed. | RivetIT needs them. A missing one usually causes errors later. |
| **PHP Configuration** | `shell_exec` is enabled; `upload_max_filesize` and `post_max_size` are at least 500M; PHP is 8.2.0 or newer. | Large uploads and backups need the 500M limits. The PHP version is a hard requirement. |
| **Shell Commands** | `whois`, `dig` and `git` are available. | Domain look-ups use `whois` and `dig`. The update page uses `git`. |
| **SSL Checks** | You opened the installer over HTTPS and the certificate is valid. | Sign-in is HTTPS-only by default (see [If sign-in shows an HTTPS message](#if-sign-in-shows-an-https-message)). |
| **Domain Checks** | The address in your browser is a valid host name such as `it.example.com`. An address with a port number (`host:8081`) or a bare IP address fails. | Links in emails and portals are built from this address. |
| **File Permissions** | The web server can write to the RivetIT folder. | The installer has to write `config.php` there. |

2. Fix anything you care about, reload the page to check again, then click **Next (Database)**.

**Step 2 - Connect the database**

![The database form with Database Name, Host, User and Password filled in and numbered](images/setup-wizard/03-database.png)

*Figure 3 — Step 2, Connect your Database. Fields (1) to (4), then **Next (First User)** (5).*

3. Fill in **Database Name** (1), **Database Host** (2, usually `localhost`; with Docker Compose it is `db`), **Database User** (3) and **Database Password** (4). The eye button shows the password as you type.
4. Click **Next (First User)** (5).

The installer tests the connection first. If it fails you see the database's own error and can correct the details. If it works, the installer writes `config.php`, creates every table and generates this installation's encryption keys. That can take a few seconds. The details then live in `config.php`; to change them later, edit that file.

Once the database is connected, the welcome page changes: it now offers **Create First User** and **Restore from Backup** instead of **Begin Setup**.

![The welcome page after the database step, offering Create First User and Restore from Backup](images/setup-wizard/09-welcome-after-database.png)

*Figure 4 — The welcome page once a database is connected. Its text still says a database must be created; that sentence is left over and can be ignored.*

**Step 3 - Create the first administrator**

![The first-user form with Name, Email, Password and Avatar](images/setup-wizard/04-first-user.png)

*Figure 5 — Step 3, Create your first user.*

5. Enter your **Name** (1), **Email** (2) and **Password** (3). The password needs at least 12 characters and must not be the same as your name or email. **Avatar** is an optional picture.
6. Click **Next (Company details)** (4).

This person becomes the administrator and signs in with this email address and password. Your password also protects your personal copy of the key that locks the credential vault, so choose one you can keep and store it safely. The installer only creates a first user when the database has none.

**Step 4 - Describe your company**

![The company form with Company Name, Logo, address, Country, Phone, Email, Website and Tax ID](images/setup-wizard/05-company.png)

*Figure 6 — Step 4, Company Details.*

7. Enter the **Company Name** (1) and **Country** (2); both are required. Add a **Logo** (JPG or PNG, up to 2 MB), **Address**, **City**, **State / Province**, **Postal Code**, **Phone**, **Email** and **Website** if you want them. **Tax ID** is optional.
8. Click **Next (Localization)** (3).

These details appear on the company record and in emails. You can change all of them later in Administration → Settings → **Company details**. The installer also creates the starting data a new company needs: the ticket statuses (New, Open, On Hold, Resolved, Closed, Unresolved), the three built-in roles (Accountant, Technician, Administrator), asset statuses and category lists.

**Step 5 - Choose region and language**

![The region form with Language, Currency and Timezone drop-downs](images/setup-wizard/06-localization.png)

*Figure 7 — Step 5, Region and Language.*

9. Pick the **Language** (1), **Currency** (2) and **Timezone** (3). The time zone decides what time RivetIT shows on tickets, reminders and reports, so set it to where most of your staff work.
10. Click **Next (Privacy)**.

**Step 6 - Privacy and finish**

![The Privacy step stating that RivetIT collects and sends no telemetry, with the post-installation reminders](images/setup-wizard/07-telemetry.png)

*Figure 8 — Step 6, Privacy. The page confirms that nothing is sent anywhere, then lists the housekeeping still to do.*

11. Read the reminders, then click **Finish and Sign in**.

RivetIT collects and sends no telemetry. This step only reminds you what is left to do and turns the installer off. From now on `/setup/` sends anyone to the sign-in page.

### If sign-in shows an HTTPS message

![A plain page reading: Login is restricted as RivetIT defaults to HTTPS-only for enhanced security](images/setup-wizard/08-first-sign-in.png)

*Figure 9 — What you see when you open the sign-in page over plain `http://` on a default install.*

RivetIT refuses to sign anyone in over plain HTTP, because passwords would cross the network unprotected. The installer writes `$config_https_only = TRUE;` into `config.php`. There are two ways out:

- **Use HTTPS** (recommended). Put a certificate on the server (`deploy/install.sh` sets up Let's Encrypt for you) or a reverse proxy that provides HTTPS in front of it, then open the site with `https://`.
- **Allow HTTP on a private test server only.** Edit `config.php` and set `$config_https_only = FALSE;`. RivetIT's own message says this is strongly discouraged on networks you do not control. Never do it for a server reachable from the internet.

### After the installer

Sign in with the email and password from step 3 (see [Signing in](01-signing-in-and-the-app-shell.md#signing-in)). A new install opens on the Departments page. Then work through this list.

![The Dashboard of a brand-new install, with no tickets yet](images/setup-wizard/11-first-dashboard.png)

*Figure 10 — A new install has no data. The Dashboard is empty until you add departments, people and tickets.*

1. **Check the database version.** Open Administration → **Maintenance → Update**. The **Database** card should say it matches the code. A fresh install through the browser installer is already current. After you later pull newer code, an **Update Database** button appears here (showing the old and new version); take a backup, click it, and reload until it disappears.
2. **Turn on the scheduler.** Installing does not switch on scheduled work. `deploy/install.sh` and Docker Compose both run RivetIT's cron job every few minutes, but the job does nothing until you open Administration → Settings → **Notifications**, switch on **Enable Cron Job** under **Scheduler** and save. Email reminders, expiry alerts, recurring tickets, ticket automation and automatic backups all wait for this switch.

   ![The Notifications settings page with the Enable Cron Job switch highlighted](images/setup-wizard/13-enable-cron.png)

   *Figure 11 — Administration → Settings → Notifications. The switch (1) is off on a new install.*

3. **Set a backup passphrase, then back up.** Backups refuse to run until you set a **Backup encryption passphrase** of at least 16 characters under Administration → **Maintenance → Backups** → **Scheduled Backups**; the page says so in red. Every backup carries the key that unlocks your stored passwords, so it is written only in encrypted form. Keep the passphrase somewhere other than this server.

   ![The Backups page on a new install with the red warning that backups are off until a passphrase is set](images/setup-wizard/14-backups.png)

   *Figure 12 — Administration → Maintenance → Backups on a new install.*

4. **Choose a release channel.** On the same Update page, **Release channel** offers **Production** (tested, stable releases) and **Beta** (early access, for test servers). Switching never installs older code. Leave it on Production for a live system.
5. **Turn on the modules you will use.** Ticketing, IT Documentation, Knowledge Base, Training, Live Chat and the Department Portal are switched on under Administration → Settings → **Modules**.
6. **Set up outgoing email.** Nothing in the installer configures mail. Until you do, RivetIT cannot send ticket replies, reminders or password messages (see below).
7. **Add your team.** Create agent accounts under Administration → Users, then departments and people.

Later pages cover each of these: [Settings reference](90-settings-reference.md), [Mail intake and email templates](91-mail-intake-and-email-templates.md), [Backups, updates, jobs and the server](93-backup-update-jobs-and-server.md) and [Users, roles and department logins](80-users-roles-and-department-logins.md).

### DNS, HTTPS and mail: what the installer cannot do for you

- **Host name and HTTPS.** Point a DNS name at the server before you run the installer, and use that name in the browser. RivetIT stores it as its base address and builds every link in emails from it.
- **Outgoing mail.** The installer does not ask for SMTP details. After signing in, configure a mail provider under Administration → Settings → **Mail**. For mail to be accepted by other companies, the sending domain needs correct SPF and DKIM records in DNS; your mail provider supplies the values. The guide cannot confirm live delivery for your domain, so send a test message before relying on it.
- **Incoming mail.** Turning emails into tickets needs a mailbox the server can read (IMAP, Microsoft 365 or Google). That is set up under Administration → **Ticketing → Mailboxes**.
- **Single sign-on and integrations.** Microsoft Entra, Odoo, Slack and the rest are configured after install and need accounts at those services.

### Restore a backup instead

If you are moving RivetIT to a new server, you can restore a backup instead of creating a fresh company.

1. Do steps 1 and 2 above so the installer knows the (empty) database.
2. On the welcome page (it now offers **Restore from Backup**) or in the left menu under **Utilities**, choose **Restore Backup**. Before step 2 is done this page only says a database must be configured first.

   ![The Restore from Backup form with the file drop area, passphrase and original settings key fields](images/setup-wizard/10-restore.png)

   *Figure 13 — Restore from Backup.*

3. Choose the `.zip` made by Administration → **Maintenance → Backups** (**Download Backup** or **Save to Server**, or one pulled from your S3-compatible storage). Type the **Backup passphrase** you set when the backup was taken. The **Original settings key** box is only for old or hand-made backups whose manifest holds no key; leave it empty otherwise. Click **Restore Backup**.
4. Wait. Large backups take several minutes; do not close the page. When it finishes you land on the sign-in page. Sign in with an account from the old server.
5. Read the message shown after the restore. If it says the key could not be recovered, re-enter the stored mail, integration and webhook passwords under Administration → Settings.

The restore **replaces everything**. It drops every table in the database and empties the `uploads` folder before loading the backup, so only use it on an empty or disposable database. Files that look like scripts or executables are rejected while unpacking and the restore stops with a list of them. The encrypted `backup-*.tar.gz.enc` files made by the server's disaster-recovery timer are restored with `deploy/restore.sh` on the command line instead, and `deploy/restore_admin_zip.sh` restores the app's own `.zip` from a terminal (see [Deployment](../DEPLOYMENT.md#4-backup--disaster-recovery)).

> **Stored secrets.** Mail, integration and webhook passwords are encrypted with a key that lives in `config.php` on the old server, not in the database. Every in-app backup carries a copy of that key inside an encrypted manifest, and the restore puts it into the new `config.php`. If you leave **Backup passphrase** empty or type it wrongly, the restore still finishes but cannot recover the key; the page says so and you must re-enter those passwords.

## Reference

| Step | Page | Required fields | Button |
|---|---|---|---|
| Welcome | `/setup/` | None | **Begin Setup** (or **Create First User** and **Restore from Backup** once a database is connected) |
| 1 - Checks | `/setup/?checks` | None | **Next (Database)** |
| 2 - Database | `/setup/?database` | Database Name, Host, User, Password | **Next (First User)** |
| 3 - User | `/setup/?user` | Name, Email, Password (12+ characters) | **Next (Company details)** |
| 4 - Company | `/setup/?company` | Company Name, Country | **Next (Localization)** |
| 5 - Region and Language | `/setup/?localization` | Language, Currency, Timezone | **Next (Privacy)** |
| 6 - Privacy | `/setup/?telemetry` | None | **Finish and Sign in** |
| Restore | `/setup/?restore` | A backup `.zip` | **Restore Backup** |

## Tips and good practice

- Open the installer using the final address people will use. RivetIT stores that host name as its base address.
- Add a second administrator soon so you are not locked out if one account has a problem, and turn on two-step sign-in for both (see [Your account](02-your-account.md#security-password-two-step-sign-in-and-passkeys)).
- Keep `config.php` private and include it in your server backups. It holds the key that protects stored mail, integration and webhook passwords. The app's own `.zip` backup does not contain `config.php`, only an encrypted copy of that key.
- Test a restore before you need one. Administration → Maintenance → Backups has a restore drill that does this nightly once you give it a scratch database account.
- The installer stays reachable after you finish, but it only redirects to the sign-in page once `config.php` says setup is complete.

## Related guides

- [Signing in and the app shell](01-signing-in-and-the-app-shell.md): sign in and learn the layout.
- [Settings reference](90-settings-reference.md): company details, the scheduler, modules.
- [Backups, updates, jobs and the server](93-backup-update-jobs-and-server.md): backups, the Update page, cron and Redis.
- [Users, roles and department logins](80-users-roles-and-department-logins.md): add agents and set roles.
- [Deployment](../DEPLOYMENT.md): every install option, backups and restore from the command line.
