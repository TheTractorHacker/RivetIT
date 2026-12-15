# General, appearance, modules and custom fields: settings reference

This chapter lists every setting on the general pages of **Administration → Settings**: company details, IT department details, language and region, theme, appearance, defaults, modules, RivetDocs, calendar sync, custom fields and custom links. It also covers the read-only **Access Modules** list. The task-based walk-through is in [Administration: Settings Reference](../90-settings-reference.md); this chapter is the complete list behind it.

**How to read this chapter.** Each page has a table with one row per setting: the name as it appears on screen, the real default, and a one-line explanation. A few settings can lose data, change who can sign in, or are hard to get right without noticing a problem. Those carry a **Details** link to a longer block below the table.

**Defaults** come from the code and the database schema, not from the blank value you see in a form. "None" means the setting is empty until you fill it in. Every page here is for administrators only: a role needs the Administrator flag (see [Roles and what you see](../01-signing-in-and-the-app-shell.md#roles-and-what-you-see)). The role editor's permission modules do not apply, so no Read, Modify or Full level is listed below.

Billing, accounting and CRM are not part of RivetIT. Pages and switches for them are not shown here.

## Company details

**Where:** Administration → Settings → General → **Company details**. **Permission:** Administrator. **Turn on:** nothing to enable.

![The Company Details page](../images/reference/general/01-company-details.png)

*Figure 1: Company Details. The IT & Directory block at the bottom holds the four directory-related values.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Upload company logo** <!--f:settings_company.php#file--> | None | JPG, JPEG or PNG logo. Shown on the sign-in page and in the agent sidebar. [Details](#company-logo) |
| **Name** <!--f:settings_company.php#name--> | Set in the setup wizard | The only required field. Shown in the page header, on the sign-in page and in outgoing documents. |
| **Address** <!--f:settings_company.php#address--> | None | Street address of the company. Free text. |
| **City** <!--f:settings_company.php#city--> | None | City of the company. |
| **State / Province** <!--f:settings_company.php#state--> | None | State or province, as free text (for example WI). |
| **Postal Code** <!--f:settings_company.php#zip--> | None | ZIP or postal code, free text. |
| **Country** <!--f:settings_company.php#country--> | None | Pick from the country list. Also pre-selects the country when you load public holidays for SLA calendars. |
| **Phone** country code <!--f:settings_company.php#phone_country_code--> | None | Up to 4 digits, without the plus sign. Anything that is not a digit is dropped on save. |
| **Phone** number <!--f:settings_company.php#phone--> | None | Digits only are stored; the page formats them for display. Together with address and email it decides the **Complete** badge on the settings directory. |
| **Email** <!--f:settings_company.php#email--> | None | General company email address. The browser checks the format; the server does not. |
| **Website** <!--f:settings_company.php#website--> | None | Company web address, free text. Include `https://`. |
| **Tax ID** <!--f:settings_company.php#tax_id--> | None | VAT, EIN or similar. Stored only: no other page in this release reads it. |
| **Microsoft/Entra Tenant ID** <!--f:settings_company.php#ms_tenant_id--> | None | Your Microsoft tenant GUID. [Details](#microsoftentra-tenant-id-and-the-it--directory-block) |
| **Default Email Domain** <!--f:settings_company.php#default_email_domain--> | None | Your main mail domain, for example `summitridge.example`. [Details](#microsoftentra-tenant-id-and-the-it--directory-block) |
| **Security Contact Email** <!--f:settings_company.php#security_contact_email--> | None | Mailbox for security notices, for example `security@summitridge.example`. [Details](#microsoftentra-tenant-id-and-the-it--directory-block) |
| **HR Contact Email** <!--f:settings_company.php#hr_contact_email--> | None | Mailbox for people-lifecycle notices, for example `hr@summitridge.example`. [Details](#microsoftentra-tenant-id-and-the-it--directory-block) |

Click **Save company details** to apply. Saving writes one audit-log line ("edited company details").

#### Company logo
- **What it affects:** The sign-in page, the agent sidebar, the employee portal, the training kiosk, training certificates and the department PDF export. A white or light logo is also used as-is on the dark sidebar unless you change **Logo Background** (see [Appearance](#appearance)).
- **Default:** No logo; the sign-in page and sidebar show the product name.
- **Example:** Upload `summit-ridge-logo.png`, a wide PNG with a transparent background. The old file is deleted from the server when the new one is saved.
- **If set badly:** Other file types are refused. A dark logo on a dark backdrop vanishes: set a **Logo Background** colour or tick **No backing**. Use **Remove Logo** (shown once a logo exists) to delete the file and fall back to the product name; there is no undo.
- **See also:** [Update company details](../90-settings-reference.md#update-company-details).

#### Microsoft/Entra Tenant ID and the IT & Directory block
- **What it affects:** The page says these four values are "used by Microsoft/Entra sync and employee-lifecycle notifications once those are configured". In this release a code search finds no page that reads them back: they are stored on the company record and shown on this form. The directory sync and lifecycle pages keep their own tenant and contact settings.
- **Default:** All four are empty.
- **Example:** Tenant ID `00000000-0000-0000-0000-000000000000` (example data), default domain `summitridge.example`.
- **If set badly:** Nothing visible happens, so a wrong value goes unnoticed until a later release starts using it. Fill them in with correct values anyway, and configure sync under [Directory, Entra, Intune and Odoo](../102-directory-entra-intune-and-odoo.md).
- **See also:** [Directory, Entra, Intune and Odoo](../102-directory-entra-intune-and-odoo.md). Not verified: whether a future update reads these fields (code search of `admin/`, `src/`, `agent/`, `includes/`, `cron/`).

## IT department details

**Where:** Administration → Settings → General → **IT department details**. **Permission:** Administrator. **Turn on:** nothing to enable; run the database update (Administration → Update) before the first save, otherwise the page shows a warning and **Save** is disabled. New in 26.10.84 to 26.10.91.

![The IT department details page](../images/reference/general/13-it-department.png)

*Figure 13: IT department details. Four optional fields: name, phone, email and hours.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Name** <!--f:settings_it_department.php#name--> | Empty | Who people should contact for IT help, for example "IT Help Desk". Up to 100 characters. |
| **Phone** <!--f:settings_it_department.php#phone--> | Empty | Phone number or extension, free text, up to 40 characters. |
| **Email** <!--f:settings_it_department.php#email--> | Empty | Help desk address. Must be a valid email address when filled in. Up to 200 characters. |
| **Hours** <!--f:settings_it_department.php#hours--> | Empty | Optional opening hours, for example "Mon-Fri 7am-5pm". Up to 200 characters. |

#### IT department details
- **What it affects:** the "Need help?" box of the Onboarding Packet PDF. When any of the four fields is filled in, the box shows these values instead of the company details. Company details stay as they are everywhere else.
- **Default:** all four empty, so the packet falls back to the company details.
- **Example:** Name "IT Help Desk", phone "ext. 4357", email `it@summitridge.example`, hours "Mon-Fri 7am-5pm".
- **If set badly:** a wrong phone or email is printed on every packet handed to new hires. Tags and line breaks are stripped and runs of spaces become one space on save. A value over its limit or an invalid email is refused with a message and nothing is saved.
- **See also:** [Onboarding and offboarding workflows](../23-people-import-lifecycle-workflows-and-org-chart.md).

## Language & region

**Where:** Administration → Settings → General → **Language & region**. **Permission:** Administrator. **Turn on:** nothing to enable.

![The Language and region page](../images/reference/general/02-language-region.png)

*Figure 2: Language & region. The upper card and the Phone Numbers card each have their own Save button.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Language** <!--f:settings_localization.php#locale--> | None until chosen (the setup wizard asks) | The locale for number and currency formatting, for example English (United States). It does not translate the screens. [Details](#language-and-currency) |
| **Currency** <!--f:settings_localization.php#currency_code--> | USD | Currency code used where amounts are shown or exported. [Details](#language-and-currency) |
| **Timezone** <!--f:settings_localization.php#timezone--> | America/New_York (schema default) | The company time zone for every date and time shown. [Details](#timezone) |
| **Default Country Code** <!--f:settings_localization.php#phone_default_country_code--> | +1 USA / Canada | Pre-fills the country-code box of new phone and mobile fields and picks the live number format. Eighteen codes are offered. |
| **Enable WhatsApp click-to-chat links** <!--f:settings_localization.php#whatsapp_enabled--> | Off | Shows a WhatsApp icon beside mobile numbers on contact pages. It opens `wa.me` with the number. Turn it on only if your people use WhatsApp for work. |

The **Save** under the first card writes language, currency and timezone. The **Save** under **Phone Numbers** writes the other two. Saving one card does not save the other.

#### Language and currency
- **What it affects:** The currency format (symbol, decimals, grouping) in reports, scheduled reports and the cron-built summaries. Language is the locale code that drives it. The setting does not change the language of menus or labels.
- **Default:** Currency starts as USD. Language is empty until the setup wizard or this page sets it; an empty value falls back to `en_US`.
- **Example:** Choose **English (United Kingdom)** and **GBP - British Pound Sterling** to see amounts as `£1,234.50`.
- **If set badly:** A mismatch (for example a euro currency with a US locale) gives amounts such as `€1,234.50` that your finance team may not expect. Both fields are required; the page will not save with either empty.
- **See also:** [Set language, currency and time zone](../90-settings-reference.md#set-language-currency-and-time-zone).

#### Timezone
- **What it affects:** Every date and time the app displays, including the calendar, scheduled reports and the training kiosk. The app sets PHP's time zone and the database session offset from this value on every page load.
- **Default:** America/New_York on a new install.
- **Example:** A site in Madison, Wisconsin chooses `America/Chicago` so its clocks match the people using the app.
- **If set badly:** Times display shifted by the offset for everyone at once, and appointments look an hour or more off. Existing records are not converted, so change it once, early, and check a known appointment afterwards. Not verified: how already-stored times behave after a later change.
- **See also:** [Dashboard and widgets](../60-dashboard-and-widgets.md).

## Theme

**Where:** Administration → Settings → General → **Theme**. **Permission:** Administrator. **Turn on:** nothing to enable.

![The Theme page](../images/reference/general/04-theme.png)

*Figure 3: Theme. Colour swatches on top, the favicon card below.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Select a Theme** (colour swatches) | Blue | Seventeen colour names. Choosing one saves at once and writes the same accent setting as Appearance. [Details](#theme-and-accent-colour-two-pages-one-setting) |
| **Replace icon** <!--f:settings_theme.php#file--> | The product icon | Upload a square `.ico` file for the browser tab and bookmarks, then click **Upload Icon**. **Reset Favicon** removes your file and brings back the product icon. |

The favicon file is always stored as `uploads/favicon.ico`, replacing the previous one. Only `.ico` is accepted. Browsers cache favicons hard, so a new icon can take a reload to appear.

#### Theme and accent colour: two pages, one setting
- **What it affects:** Both **Theme** and **Appearance** write the preset colour name (`config_theme`). The accent recolours buttons, links, badges, the sidebar, the employee portal, the training kiosk and the HTML emails.
- **Default:** Blue on a new install.
- **Example:** Pick **Navy** on Theme and the app turns navy immediately. Open Appearance afterwards and Navy is selected there too.
- **If set badly:** Three of the seventeen Theme names (**Lightblue**, **Olive**, **Black**) have no colour in the accent table the shell uses, so they change only a style class and no accent colour. Not verified: how much of the older style sheet still reacts to those three names. A **Custom Accent Color** on the Appearance page overrides whatever you pick here, so a Theme pick can look as if it did nothing.
- **See also:** [Change the look and the start page](../90-settings-reference.md#change-the-look-and-the-start-page).

## Appearance

**Where:** Administration → Settings → General → **Appearance**. **Permission:** Administrator. **Turn on:** nothing to enable.

![The Appearance page with numbered call-outs](../images/reference/general/03-appearance.png)

*Figure 4: Appearance. (1) The fifteen preset accent colours. (2) The custom accent hex. (3) The card corner radius. (4) The logo backing colour and the **No backing** switch. (5) The company dark-mode default.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Accent Color** (preset swatches, call-out 1) | Blue | Fifteen presets. Shared with the Theme page. Use this page for everyday colour changes. |
| **Custom Accent Color** <!--f:settings_appearance.php#config_theme_accent_custom--> (2) | None (empty) | A `#RRGGBB` colour that overrides the preset. [Details](#custom-accent-color) |
| **Card Corner Radius** <!--f:settings_appearance.php#config_theme_card_radius--> (3) | 14 px (field empty) | Rounding of cards, 0 to 40 px. Leave empty for the built-in 14 px. |
| **Logo Background** <!--f:settings_appearance.php#config_login_logo_bg--> (4) | #FFFFFF (white) | Colour of the backing behind the logo on the dark sign-in page and sidebar. [Details](#logo-background-and-no-backing) |
| **No backing** <!--f:settings_appearance.php#config_login_logo_bg_none--> (4) | Off | Shows the logo directly on the dark backdrop, for light or transparent logos. [Details](#logo-background-and-no-backing) |
| **Dark Mode** (default to dark mode company-wide) <!--f:settings_appearance.php#config_theme_dark_default--> (5) | Off | Makes dark the starting look for everyone who has not chosen their own. [Details](#dark-mode-default) |

Click **Save** to apply. The **Company Logo** card below only links to Company details. If the chosen accent is too light or too dark to read as text, an information box appears and lists how the app adjusts it for text and buttons.

#### Custom Accent Color
- **What it affects:** The accent hex used everywhere the preset colour would be used, including the employee portal, the training kiosk and the HTML email templates.
- **Default:** Empty, so the preset applies.
- **Example:** `#0F766E` gives a deep teal. The colour picker and the text box stay in sync. The X button clears the box.
- **If set badly:** Only a full six-digit hex counts. Anything else (`#0F7`, `teal`) is silently cleared on save and the preset returns. A very light or very dark colour is adjusted for text and buttons, so those will not match it exactly.
- **See also:** [Themes](../01-signing-in-and-the-app-shell.md#themes).

#### Logo Background and No backing
- **What it affects:** The backing behind the company logo on the sign-in page and in the agent sidebar.
- **Default:** White. `#FFFFFF` is saved as "no value", which means white.
- **Example:** A dark navy logo stays white-backed (the default). A white logo needs **No backing**, or a dark colour such as `#1E3A8A`.
- **If set badly:** A dark logo with **No backing** ticked disappears on the dark backdrop. **No backing** wins over any hex in the box: tick it and the hex is ignored.
- **See also:** [Company logo](#company-logo).

#### Dark mode default
- **What it affects:** The look for every person who has not picked **Light** or **Dark** under Account → Preferences. A personal choice always wins. The employee portal and the training kiosk follow only this company setting.
- **Default:** Off (light).
- **Example:** Turn it on and agents who left their preference on **Company default** see the dark theme at next page load. An agent who chose **Light** keeps light.
- **If set badly:** Nothing breaks. If staff report a sudden dark look, this switch is the first place to check.
- **See also:** [Themes](../01-signing-in-and-the-app-shell.md#themes), [Your account](../02-your-account.md).

## Defaults

**Where:** Administration → Settings → General → **Defaults**. **Permission:** Administrator. **Turn on:** nothing to enable.

![The Defaults page](../images/reference/general/05-defaults.png)

*Figure 5: Defaults. Start page, calendar, and two department defaults left over from billing.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Start Page** <!--f:settings_default.php#start_page--> | Department Management (`clients.php`) | Where people land after sign-in. [Details](#start-page) |
| **Calendar** <!--f:settings_default.php#calendar--> | - None - | The calendar that is pre-selected in the new-event pop-up. Pick one of your calendars to save a click. |
| **Net Terms** <!--f:settings_default.php#net_terms--> | 30 Days on a new install | Payment terms copied into new departments (On Receipt, 7, 10, 15, 30, 45, 60 or 90 days). This edition has no invoicing, so leave it alone. |
| **Department Hourly Rate** <!--f:settings_default.php#hourly_rate--> | 0.00 | Hourly rate copied into new departments. Digits with up to two decimals. This edition has no billing, so leave it at 0.00. |

Net terms and hourly rate pre-fill the **Add department** form, apply to departments created by CSV import, and (net terms only) to departments created by the Entra, Google and Odoo directory syncs. Existing departments are not changed. The field **Department Hourly Rate** is required: an empty value will not save.

#### Start page
- **What it affects:** The page opened by `/` after sign-in and by the "Go to home" buttons. Choices are **Dashboard (each user arranges their own widgets)**, **Support Tickets** and **Department Management**. The box accepts a typed value too, which the page keeps as-is.
- **Default:** `clients.php` (Department Management) from the schema.
- **Example:** Choose **Dashboard** so agents see their own widgets first.
- **If set badly:** A typed value that is not a real agent page would most likely send everyone to a not-found page after sign-in, so choose from the list. Logins that hold only one module (for example Training) are sent to that module instead, whatever you choose here.
- **See also:** [Make the Dashboard your start page](../60-dashboard-and-widgets.md#make-the-dashboard-your-start-page-administrators), [Signing in and the app shell](../01-signing-in-and-the-app-shell.md).

## Modules

**Where:** Administration → Settings → General → **Modules**. **Permission:** Administrator. **Turn on:** this page is the switchboard. The Training and Quality switches appear only once those pages are installed.

![The Modules page](../images/reference/general/06-modules.png)

*Figure 6: Modules. The demo has every switch on.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Show IT Documentation** <!--f:settings_module.php#config_module_enable_itdoc--> | On | Passwords, assets, networks, documents and the other documentation sections in the agent menu. Turning it off hides menu entries only. |
| **Show Ticketing** <!--f:settings_module.php#config_module_enable_ticketing--> | On | Tickets, the board and everything that depends on them, including Projects. [Details](#show-ticketing) |
| **Show Knowledge Base** <!--f:settings_module.php#config_module_enable_kb--> | Off | Adds the Knowledge Base for agents and departments: per-department articles plus a Central library. |
| **Show Training (LMS)** <!--f:settings_module.php#config_module_enable_training--> | Off | Courses, quizzes, assignments, records, certificates and the kiosk. Roles still need the Training permission. Shown only when the training pages are installed. |
| **Show Quality (quality system integration)** <!--f:settings_module.php#config_module_enable_quality--> | Off | Quality pages in the employee portal, linked to your separate quality system. Set it up under Quality first. Turning it off keeps every setting. |
| **Show Live Chat on Tickets** <!--f:settings_module.php#config_module_enable_live_chat--> | Off | A real-time chat panel on ticket views. Off also makes the two chat API endpoints answer "Live chat is not enabled". |
| **Enable Department Portal** <!--f:settings_module.php#config_client_portal_enable--> | On | The employee portal, its sign-in and the portal tiles in Settings. [Details](#enable-department-portal) |
| **Enable Remote MCP** <!--f:settings_module.php#config_module_enable_mcp--> | Off | Experimental read-only access for AI clients. [Details](#enable-remote-mcp-experimental) |

Click **Save** to apply to everyone at once. A switch hides pages; it never deletes data. A person still needs the matching role permission to see a menu entry. Other modules (endpoint agent, Intune, UniFi, ManageEngine MDM, Comet) are switched on their own settings pages.

**Note:** The page does not offer switches for features that are not in this edition. Saving always writes them as off.

#### Show Ticketing
- **What it affects:** Tickets, the board, Projects, **Settings → Ticketing** and **Settings → Projects**.
- **Default:** On.
- **Example:** A team that uses RivetIT only for documentation turns it off and its agents see no ticket menu.
- **If set badly:** Switching it off on a live help desk removes the ticket pages for every agent at once. Tell the team first. Data is kept and returns when you switch it on again.
- **See also:** [Turn modules on or off](../90-settings-reference.md#turn-modules-on-or-off).

#### Enable Department Portal
- **What it affects:** The employee portal, the sign-in choice for department logins, portal single sign-on, Portal announcements and Portal preview in Settings.
- **Default:** On.
- **Example:** Leave it on if employees raise requests and read the knowledge base in the portal.
- **If set badly:** Turning it off also ends portal sessions that are already signed in, not only new sign-ins, and blocks department logins with an error. Employees will report "I am suddenly signed out".
- **See also:** [Employee portal administration](../72-portal-administration.md).

#### Enable Remote MCP (Experimental)
- **What it affects:** Whether the Remote MCP endpoint answers AI clients. The checkbox is greyed out until the database update that adds it has been applied.
- **Default:** Off in the schema. The demo has it on.
- **Example:** Switch on only after you have set the issuer and audience on **Settings → Remote MCP**.
- **If set badly:** On without the provider configured gives AI clients errors, not data. The page itself says live OAuth testing is still pending.
- **See also:** [AI and Remote MCP](../103-ai-and-remote-mcp.md).

## RivetDocs

**Where:** Administration → Settings → Access & communication → **RivetDocs**. **Permission:** Administrator. **Turn on:** nothing to enable. **Known problem in 26.10.91:** the page's code says its two settings are added by database update 2.6.151, but no database update in this release creates them. On a database that lacks them the page shows only the notice **Run the database update first (Administration → Update)** and no form, and running the update does not change that, so the settings below cannot be saved yet (checked on the demo at database version 2.6.254).

![The RivetDocs page](../images/reference/general/14-rivetdocs.png)

*Figure 14: RivetDocs as it opens on the demo: the Off badge and the "Run the database update first" notice. The form (a switch and an address box) is shown only when the two settings exist in the database.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Show the RivetDocs link on client pages** <!--f:settings_rivetdocs.php#rivetdocs_enabled--> | Off | Adds an **Open in RivetDocs** link to each department page. [Details](#rivetdocs-link). |
| **RivetDocs address** <!--f:settings_rivetdocs.php#rivetdocs_url--> | Empty | The web address people use to open RivetDocs, for example `https://docs.example.com`. Only http and https; up to 255 characters. [Details](#rivetdocs-link). |

#### RivetDocs link
- **What it affects:** RivetDocs is an optional, separate documentation app; RivetIT does not need it. When the switch is on and an address is set, the link goes to the RivetDocs company list filtered by the department name. Nothing is sent to RivetDocs from this page and no passwords are shared. To pull departments, assets and contacts into RivetDocs, add this install in RivetDocs under Admin → Integrations, with this install's address and an API key from **API Keys**.
- **Default:** off, no address.
- **Example:** address `https://docs.summitridge.example`, switch on.
- **If set badly:** the address is normalised (lower case, no trailing slash) and refused if it has a user name, password, query, fragment or spaces. You cannot turn the link on without an address. Saving writes an audit entry.
- **See also:** [API getting started](../110-api-getting-started.md).

## Calendar sync

**Where:** Administration → Settings → Connections & data → **Calendar sync**. **Permission:** Administrator. **Turn on:** nothing to enable; each technician connects their own Outlook account afterwards.

![The Calendar sync page](../images/reference/general/07-calendar-sync.png)

*Figure 7: Calendar sync. The Outlook connection card on top and the Azure setup guide below. The Sync appointments card appears only after credentials are saved.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Tenant ID** <!--f:settings_calendar_sync.php#outlook_cal_tenant_id--> | None | The Directory (tenant) ID of your Azure app registration. [Details](#outlook-credentials) |
| **Application (Client) ID** <!--f:settings_calendar_sync.php#outlook_cal_client_id--> | None | The Application (client) ID from the same registration. [Details](#outlook-credentials) |
| **Client Secret** <!--f:settings_calendar_sync.php#outlook_cal_client_secret--> | None | The secret value (not the secret ID). Stored encrypted. Leave blank to keep the saved one. [Details](#outlook-credentials) |
| **Scope** <!--f:settings_calendar_sync.php#sync_scope--> | Upcoming appointments only | In the **Sync appointments to Outlook** card: push upcoming appointments, or all past and future ones. [Details](#sync-scope) |

The **Redirect URI** box is read-only: copy it into the Azure app registration. The badge by the card title reads **Needs setup** until all three values are saved, then **Credentials saved**. **Clear** (shown once saved) deletes all three values. Each technician then connects from their own account page; see [Sync with Outlook, two-way](../21-calendar-and-appointments.md#sync-with-outlook-two-way). This sandbox cannot reach Microsoft, so the connection itself was not run (not verified).

#### Outlook credentials
- **What it affects:** One Azure app registration serves every technician. With these values saved, technicians can connect their Outlook calendar and scheduled tickets create and update events there.
- **Default:** Empty.
- **Example:** Tenant ID `00000000-0000-0000-0000-000000000000` and Client ID `11111111-1111-1111-1111-111111111111` (example data). The Azure app needs the delegated Graph permissions `Calendars.ReadWrite` and `offline_access`, with admin consent.
- **If set badly:** A wrong tenant or an expired secret makes technicians' connections fail. Azure secrets expire (24 months is suggested): put the expiry date in your calendar. Paste the secret value, not its ID. **Clear** also wipes the tenant and client IDs, and technicians who are already connected may no longer be able to refresh their connection once the secret is gone (not verified).
- **See also:** [Sync with Outlook, two-way](../21-calendar-and-appointments.md#sync-with-outlook-two-way), [Your account](../02-your-account.md).

#### Sync scope
- **What it affects:** Which appointments **Sync Now** pushes. It runs on the server in one request (up to 120 seconds) and reports how many were synced, skipped (technician not connected, or no technician) and failed.
- **Default:** **Upcoming appointments only** (appointments starting today or later). Archived appointments are never pushed.
- **Example:** After reconnecting a revoked token, run **Upcoming appointments only**. Choose **All appointments (past & future)** only for a first migration.
- **If set badly:** **All** on a large history can run into the time limit and stop part-way. Each run creates or updates events, so a repeat is safe but slow. Failures are written to the PHP error log.
- **See also:** [Calendar and appointments](../21-calendar-and-appointments.md).

## Custom fields

**Where:** Administration → Settings → Workflows → **Custom fields**. **Permission:** Administrator. **Turn on:** nothing to enable.

![The Custom fields page](../images/reference/general/08-custom-fields.png)

*Figure 8: Custom fields for assets, with the "Stored only" notice. The **Departments** button switches the list.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Search** <!--f:settings_custom_fields.php#q--> | Empty | Filters the list of fields by label. The **Assets** and **Departments** buttons pick which record type you are listing. |

**Note:** Fields are saved but no asset or department page shows or edits them yet. The page says so ("Stored only"). Do not use them for day-to-day documentation.

![The create custom field pop-up](../images/reference/general/11-custom-field-create.png)

*Figure 9: The create pop-up. Its title shows the internal table name (`client_assets` for Assets).*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Label** (create) <!--f:modals/custom_field/custom_field_create.php#label--> | Empty | Name of the field, up to 255 characters. Required. |
| **Label** (edit) <!--f:modals/custom_field/custom_field_edit.php#label--> | The current label | Rename a field. Required. |
| **Type** (create) <!--f:modals/custom_field/custom_field_create.php#type--> | None selected | Only **Text** is offered. Required. |
| **Type** (edit) <!--f:modals/custom_field/custom_field_edit.php#type--> | See the note below | Only **Text** is offered. [Details](#custom-field-type) |

Deleting a field removes it at once and cannot be undone. Nothing else is affected, because no record displays the field.

#### Custom field type
- **What it affects:** The stored type of the field. Only **Text** exists.
- **Default:** Create saves the type as `Text` (capital T).
- **Example:** Create "Cost Centre" as **Text**. The list shows it with type Text.
- **If set badly:** The edit pop-up compares the stored value with lower-case `text`, so a field created in the normal way opens with **Select a field type** empty. Because the type is required, you must pick **Text** again before **Save** works. This happens for every field created through the pop-up. It is an app quirk, not a mistake on your side.
- **See also:** [Custom fields](../90-settings-reference.md#custom-fields).

## Custom links

**Where:** Administration → **Tags & Categories** → Links & AI → **Custom links**. **Permission:** Administrator. **Turn on:** nothing to enable.

![The Custom Links list](../images/reference/general/09-custom-links.png)

*Figure 10: Custom Links. Order shows a dash when no order is set; the checkmark after the address means it opens in a new tab.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Search Links** <!--f:custom_link.php#q--> | Empty | Filters the list by link name. |

![The New Custom Link pop-up](../images/reference/general/10-custom-link-add.png)

*Figure 11: The New Custom Link pop-up. The edit pop-up has the same fields, pre-filled.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Name** (new) <!--f:modals/custom_link/custom_link_add.php#name--> | Empty | Text shown in the menu, up to 200 characters. Required. |
| **Name** (edit) <!--f:modals/custom_link/custom_link_edit.php#name--> | Current name | Rename the link. Required. |
| **Order** (new) <!--f:modals/custom_link/custom_link_add.php#order--> | Blank (stored as 0) | Position among links in the same menu. [Details](#order) |
| **Order** (edit) <!--f:modals/custom_link/custom_link_edit.php#order--> | Current value | Change the position. [Details](#order) |
| **URI** (new) <!--f:modals/custom_link/custom_link_add.php#uri--> | Empty | Address to open, up to 500 characters. Required. [Details](#uri-and-open-new-tab) |
| **URI** (edit) <!--f:modals/custom_link/custom_link_edit.php#uri--> | Current address | Change the address. Required. [Details](#uri-and-open-new-tab) |
| **Open New Tab** (new) <!--f:modals/custom_link/custom_link_add.php#new_tab--> | Off | Tick to open the link in a new browser tab. Recommended for external sites. |
| **Open New Tab** (edit) <!--f:modals/custom_link/custom_link_edit.php#new_tab--> | Current value | Same, for an existing link. |
| **Icon** (new and edit, no form-field marker) | fa-link | Font Awesome icon chosen from a picker. An empty or unknown icon falls back to a link icon. |
| **Location** (new) <!--f:modals/custom_link/custom_link_add.php#location--> | Main Side Nav | Which menu shows the link. [Details](#location) |
| **Location** (edit) <!--f:modals/custom_link/custom_link_edit.php#location--> | Current value | Move the link to another menu. [Details](#location) |

Deleting a link removes it at once (after a confirmation) and cannot be undone.

#### Order
- **What it affects:** The sort position of the link inside its menu. Links are sorted by order, then by name.
- **Default:** Blank, which is stored as 0 and shown as a dash.
- **Example:** Links with order 1, 2 and 3 appear in that sequence.
- **If set badly:** Lower numbers come first, and 0 is lower than 1, so a link with no order appears before every numbered link, not after. If a "first" link keeps sitting on top, check for a blank order.
- **See also:** [Administration: Settings Reference](../90-settings-reference.md#a-quick-tour).

#### URI and Open New Tab
- **What it affects:** The target of the menu entry.
- **Default:** Empty; the tab box is off.
- **Example:** `https://wiki.summitridge.example/it` opens the runbook wiki. A relative path such as `/agent/tickets.php` stays inside the app.
- **If set badly:** A typo gives a dead menu entry for everyone who sees that menu. Include `https://` for outside sites: without it the browser treats the text as a path inside RivetIT. Without **Open New Tab**, an outside site replaces the app in the same tab.
- **See also:** [Signing in and the app shell](../01-signing-in-and-the-app-shell.md).

#### Location
- **What it affects:** Where the link appears. Five places: **Main Side Nav** (agent sidebar), **Top Nav (Icon Required)** (icon in the top bar), **Department Portal Nav** (employee portal), **Admin Nav** (Administration sidebar) and **Reports Nav** (reports sidebar).
- **Default:** Main Side Nav.
- **Example:** A link to the HR intranet with location **Department Portal Nav** shows only to employees in the portal.
- **If set badly:** Top Nav shows the icon only, with the name as a tooltip. The portal menu shows the name without an icon. Logins that are limited to one module do not see Main Side Nav or Top Nav links.
- **See also:** [The three kinds of sidebar](../01-signing-in-and-the-app-shell.md#the-three-kinds-of-sidebar).

## Access Modules (read-only list)

**Where:** `/admin/modules.php`. It has no menu entry in this release (the sidebar item is commented out in the code), so open the address directly. **Permission:** Administrator. **Turn on:** nothing to enable.

![The Access Modules list](../images/reference/general/12-access-modules.png)

*Figure 12: Access Modules. Each permission module the role editor knows, marked **Built in**.*

| Setting | Default | What it does, and when to change it |
|---|---|---|
| **Search Modules** <!--f:modules.php#q--> | Empty | Filters the list by module name or description. Nothing on this page can be edited; the levels themselves are granted in **Roles** (see [Users, roles and department logins](../80-users-roles-and-department-logins.md)). |

**Note:** The list is the raw catalogue of role-permission modules (names such as `module_support`). It also shows internal names for features that are not in this edition. Ignore those.

## Fields excluded from this chapter

None. Every field found on these pages has a row above. The theme colour swatches and the preset accent swatches have no field marker because the form scanner lists only inputs that carry their own name; they are described in the Theme and Appearance tables.
