// Screenshots for the Administration "settings, mail, ticketing set-up and operations" pages of the user guide:
//   90-settings-reference.md, 91-mail-intake-and-email-templates.md,
//   92-ticketing-setup-templates-and-categories.md, 93-backup-update-jobs-and-server.md
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/admin-config.cjs
//   ... admin-config.cjs --only=backup     (run just the shots whose name contains "backup")
//   GUIDE_CLEAN=1 ...                       (call-out-free copies into images-clean/)
//
// It only opens pages and pop-ups, and types illustrative values into a few fields that are never submitted.
// Needs seed/85-admin-config.(sql|php) and seed/86-admin-ops.sql applied first. Before shooting it refreshes the
// time-based demo rows (mailbox "last polled" times) through the mysql command line so the health badges are current.
// Exits non-zero on a PHP error or an unexpectedly empty list.

const path = require('path');
const fs = require('fs');
const { execSync } = require('child_process');
const { launch, login, goto: baseGoto, shot, callout, clearCallouts, settle, OUT } = require('../lib.cjs');

// The shared demo can end a sign-in at any time (other writers sign in as the same user): open the page again after signing in once more.
async function goto(page, url, ...rest) {
  for (let i = 0; i < 5; i++) {
    await baseGoto(page, url, ...rest);
    if (!/login\.php/.test(page.url())) return;
    await login(page, 'admin');
    await page.waitForTimeout(1500 * (i + 1));
  }
}

const ONLY = (process.argv.find((a) => a.startsWith('--only=')) || '').slice(7);
const G = 'admin-config';
const problems = [];
const VIEW = { width: 1440, height: 900 };

// ---- helpers ---------------------------------------------------------------------------------------
async function shotEl(page, rel, selector, { pad = null, modal = false, maxH = 0 } = {}) {
  if (pad === null) pad = modal ? 0 : 12;
  await page.evaluate(() => document.activeElement && document.activeElement.blur && document.activeElement.blur());
  await page.mouse.move(2, 2);
  await settle(page, 400);
  const loc = page.locator(selector).first();
  await loc.scrollIntoViewIfNeeded();
  const b = await loc.boundingBox();
  const m = await page.evaluate(() => ({
    sx: window.scrollX, sy: window.scrollY,
    w: document.documentElement.scrollWidth, h: document.documentElement.scrollHeight,
  }));
  const bx = b.x + m.sx, by = b.y + m.sy;
  const x0 = Math.max(0, bx - pad), y0 = Math.max(0, by - pad);
  const x1 = Math.min(m.w, bx + b.width + pad); let y1 = Math.min(m.h, by + b.height + pad);
  if (maxH) y1 = Math.min(y1, y0 + maxH);
  const file = path.join(OUT, rel.endsWith('.png') ? rel : `${rel}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  await page.screenshot({ path: file, fullPage: !modal, clip: { x: x0, y: y0, width: x1 - x0, height: y1 - y0 } });
  console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..', '..'), file));
}

async function shotClip(page, rel, clip) {
  await page.mouse.move(2, 2);
  await page.waitForTimeout(200);
  const file = path.join(OUT, rel.endsWith('.png') ? rel : `${rel}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  await page.screenshot({ path: file, clip });
  console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..', '..'), file));
}

async function phpErrors(page, label) {
  const txt = await page.evaluate(() => document.body.innerText || '');
  if (/Fatal error|Parse error|Uncaught|Warning:|Notice:|Deprecated:|undefined/.test(txt)) {
    problems.push(`${label}: PHP error or "undefined" text on the page`);
  }
  if (/don't have access to this page|Access denied/i.test(txt)) problems.push(`${label}: access denied`);
}
async function needRows(page, label, min = 1, sel = 'table tbody tr') {
  const n = await page.locator(sel).count();
  if (n < min) problems.push(`${label}: expected at least ${min} rows (${sel}), found ${n}`);
}
async function need(page, label, sel) {
  if (!(await page.locator(sel).count())) problems.push(`${label}: missing ${sel}`);
}

async function openModal(page, clickSel, height = 1500) {
  await page.setViewportSize({ width: VIEW.width, height });
  await page.waitForTimeout(300);
  await page.locator(clickSel).first().click();
  await page.waitForSelector('.modal.show .modal-content', { timeout: 15000 });
  await settle(page, 900);
}
async function closeModal(page) {
  await page.evaluate(() => {
    const m = document.querySelector('.modal.show');
    if (m && window.bootstrap) window.bootstrap.Modal.getInstance(m)?.hide();
  });
  await page.waitForTimeout(500);
  await page.evaluate(() => {
    document.querySelectorAll('.modal-backdrop').forEach((b) => b.remove());
    document.body.classList.remove('modal-open');
    document.body.style.removeProperty('overflow');
    document.body.style.removeProperty('padding-right');
  });
  await page.setViewportSize(VIEW);
  await page.waitForTimeout(300);
}
const cardWith = (text) => `.card:has(.card-title:has-text("${text}")), .card:has(h3:has-text("${text}")), .card:has(h4:has-text("${text}"))`;

// Refresh the time-based demo rows so "last polled 2 min ago" is true when the picture is taken.
function refreshDemoRows() {
  const sql = [
    "UPDATE mailboxes SET mailbox_last_polled_at = NOW() - INTERVAL 2 MINUTE, mailbox_last_success_at = NOW() - INTERVAL 2 MINUTE WHERE mailbox_email = 'it-support@summitridge.example'",
    "UPDATE mailboxes SET mailbox_last_polled_at = NOW() - INTERVAL 3 MINUTE WHERE mailbox_email = 'plant-it@summitridge.example'",
  ].join('; ');
  try {
    execSync(`mysql -u root ${process.env.DEMO_DB || 'rivetit_demo'} -e "${sql}"`, { stdio: 'ignore' });
  } catch (e) {
    console.log('note: could not refresh the mailbox times (mysql not available); health badges may read "Not polled"');
  }
}

(async () => {
  refreshDemoRows();
  const { browser, page } = await launch();
  // The demo throttles repeated sign-ins; retry a few times, waiting between tries.
  for (let attempt = 0; attempt < 6; attempt++) {
    await login(page, 'admin');
    await goto(page, '/admin/');
    if (!/login\.php/.test(page.url())) break;
    console.log('sign-in not accepted yet, waiting 30 s');
    await page.waitForTimeout(30000);
  }
  const want = (name) => !ONLY || ONLY.split(',').some((o) => name.includes(o));

  // =====================================================================================================
  // 90 - Settings reference
  // =====================================================================================================
  if (want('open-administration')) {
    await goto(page, '/agent/clients.php');
    await phpErrors(page, 'open-administration');
    await page.locator('li.user-menu > a').click();
    await page.waitForSelector('li.user-menu .dropdown-menu.show');
    await page.waitForTimeout(300);
    await callout(page, [
      { selector: 'li.user-menu > a', n: 1, side: 'bl' },
      { selector: 'li.user-menu a[href="/admin/"]', n: 2, side: 'tl' },
    ]);
    await shotClip(page, `${G}/01-open-administration`, { x: 940, y: 0, width: 500, height: 330 });
    await clearCallouts(page);
    await page.keyboard.press('Escape');
    await page.mouse.click(700, 500).catch(() => {});
  }

  if (want('settings-hub')) {
    await goto(page, '/admin/settings.php');
    await phpErrors(page, 'settings-hub');
    await need(page, 'settings-hub', '.admin-directory__tile');
    await callout(page, [
      { selector: 'aside a.nav-link[href="/admin/settings.php"]', n: 1, side: 'tr' },
      { selector: '.admin-directory__attn', n: 2 },
      { selector: '.admin-directory__search', n: 3 },
      { selector: '.admin-directory__nav', n: 4 },
      { selector: '#general .admin-directory__tile:first-child', n: 5, side: 'tr' },
    ]);
    await shot(page, `${G}/02-settings-hub`);
    await clearCallouts(page);

    // filter box
    await page.fill('[data-admin-directory-filter]', 'mail');
    await page.waitForTimeout(500);
    await callout(page, [
      { selector: '.admin-directory__search', n: 1 },
      { selector: '.admin-directory__count', n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/03-settings-filter`);
    await clearCallouts(page);
  }

  if (want('company')) {
    await goto(page, '/admin/settings_company.php');
    await phpErrors(page, 'company');
    await page.fill('input[name=ms_tenant_id]', '00000000-1111-4222-8333-444444444444');
    await page.fill('input[name=default_email_domain]', 'summitridge.example');
    await page.fill('input[name=security_contact_email]', 'security@summitridge.example');
    await page.fill('input[name=hr_contact_email]', 'hr@summitridge.example');
    await callout(page, [
      { selector: '#company_logo_file', n: 1, side: 'tr' },
      { selector: 'input[name=name]', n: 2, side: 'tr' },
      { selector: 'input[name=ms_tenant_id]', n: 3, side: 'tr' },
      { selector: 'button[name=edit_company]', n: 4, side: 'tr' },
    ]);
    await shotEl(page, `${G}/04-company-details`, '.card');
    await clearCallouts(page);
  }

  if (want('language')) {
    await goto(page, '/admin/settings_localization.php');
    await phpErrors(page, 'language');
    await callout(page, [
      { selector: '.input-group:has(select[name=locale])', n: 1, side: 'tr' },
      { selector: '.input-group:has(select[name=currency_code])', n: 2, side: 'tr' },
      { selector: '.input-group:has(select[name=timezone])', n: 3, side: 'tr' },
      { selector: '#whatsapp_enabled', n: 4 },
    ]);
    await shot(page, `${G}/05-language-region`);
    await clearCallouts(page);
  }

  if (want('theme')) {
    await goto(page, '/admin/settings_theme.php');
    await phpErrors(page, 'theme');
    await shotEl(page, `${G}/06-theme`, '.card >> nth=0');
  }

  if (want('appearance')) {
    await goto(page, '/admin/settings_appearance.php');
    await phpErrors(page, 'appearance');
    await callout(page, [
      { selector: '.accent-swatch-grid', n: 1 },
      { selector: '#custom_accent_hex', n: 2, side: 'tr' },
      { selector: '#darkModeDefaultSwitch', n: 3 },
    ]);
    await shotEl(page, `${G}/07-appearance`, '.card >> nth=0');
    await clearCallouts(page);
  }

  if (want('defaults')) {
    await goto(page, '/admin/settings_default.php');
    await phpErrors(page, 'defaults');
    await callout(page, [
      { selector: '.input-group:has(select[name=start_page])', n: 1, side: 'tr' },
      { selector: '.input-group:has(select[name=calendar])', n: 2, side: 'tr' },
      { selector: '.input-group:has(select[name=net_terms])', n: 3, side: 'tr' },
    ]);
    await shotEl(page, `${G}/08-defaults`, '.card >> nth=0');
    await clearCallouts(page);
  }

  if (want('modules')) {
    await goto(page, '/admin/settings_module.php');
    await phpErrors(page, 'modules');
    await need(page, 'modules', '#customSwitch1');
    await callout(page, [
      { selector: 'a.section-nav-back', n: 1, side: 'br' },
      { selector: '#customSwitch1', n: 2 },
      { selector: '#customSwitchTraining', n: 3 },
      { selector: '#customSwitchMcp', n: 4 },
      { selector: 'button[name=edit_module_settings]', n: 5, side: 'tr' },
    ]);
    await shot(page, `${G}/09-modules`);
    await clearCallouts(page);
  }

  if (want('notifications')) {
    await goto(page, '/admin/settings_notification.php');
    await phpErrors(page, 'notifications');
    await callout(page, [
      { selector: '#enableCronSwitch', n: 1, side: 'tr' },
      { selector: 'input[name=config_ticket_new_ticket_notification_email]', n: 2, side: 'tr' },
      { selector: '#clientNotifSwitch', n: 3 },
      { selector: '#domainExpireSwitch', n: 4 },
    ]);
    await shotEl(page, `${G}/10-notifications`, 'form:has(#enableCronSwitch)');
    await clearCallouts(page);

    await callout(page, [
      { selector: '#inapp-notify-card .card-title', n: 1, side: 'tr' },
      { selector: 'button[name=save_notify_categories]', n: 2, side: 'tr' },
    ]);
    await shotEl(page, `${G}/11-notifications-inapp`, '#inapp-notify-card');
    await clearCallouts(page);
  }

  if (want('custom-fields')) {
    await goto(page, '/admin/settings_custom_fields.php');
    await phpErrors(page, 'custom-fields');
    await needRows(page, 'custom-fields', 2);
    await shotEl(page, `${G}/12-custom-fields`, '.card >> nth=0');
  }

  // =====================================================================================================
  // 91 - Mail intake and email templates
  // =====================================================================================================
  if (want('mail-settings')) {
    await goto(page, '/admin/settings_mail.php');
    await phpErrors(page, 'mail-settings');
    await need(page, 'mail-settings', '#config_smtp_provider');
    await page.evaluate(() => { document.querySelectorAll('*').forEach((e) => { if (getComputedStyle(e).position === 'sticky' && /ON THIS PAGE/i.test(e.textContent) && e.textContent.length < 400) e.style.visibility = 'hidden'; }); });
    await callout(page, [
      { selector: '#config_smtp_provider', n: 1, side: 'tr' },
      { selector: 'input[name=config_smtp_host]', n: 2, side: 'tr' },
      { selector: 'select[name=config_smtp_encryption]', n: 3, side: 'tr' },
      { selector: 'button[name=edit_mail_smtp_settings]', n: 4, side: 'tr' },
    ]);
    await shotEl(page, `${G}/21-mail-smtp`, '.card >> nth=0');
    await clearCallouts(page);

    await callout(page, [
      { selector: 'input[name=config_mail_from_email]', n: 1, side: 'tr' },
      { selector: 'input[name=config_ticket_from_email]', n: 2, side: 'tr' },
      { selector: 'button[name=edit_mail_from_settings]', n: 3, side: 'tr' },
    ]);
    await shotEl(page, `${G}/22-mail-sender-details`, cardWith('Sender details'));
    await clearCallouts(page);

    await need(page, 'mail-settings', 'button[name=test_email_smtp]');
    await callout(page, [
      { selector: 'button[name=test_email_smtp]', n: 1, side: 'tr' },
    ]);
    await shotEl(page, `${G}/23-mail-test`, cardWith('Test Email Sending'));
    await clearCallouts(page);
  }

  if (want('mailboxes')) {
    await goto(page, '/admin/mailbox.php');
    await phpErrors(page, 'mailboxes');
    await needRows(page, 'mailboxes', 3);
    await callout(page, [
      { selector: '.alert-warning', n: 1 },
      { selector: 'button[data-modal-url*="mailbox_add"]', n: 2, side: 'tr' },
      { selector: 'table thead th:nth-child(4)', n: 3, side: 'tr' },
      { selector: 'table thead th:nth-child(5)', n: 4, side: 'tr' },
    ]);
    await shot(page, `${G}/24-mailboxes`);
    await clearCallouts(page);

    await callout(page, [
      { selector: '.card:has(.fa-biohazard)', n: 1 },
      { selector: 'input[name=rate_cap_per_hour]', n: 2, side: 'tr' },
      { selector: '#clamavSwitch', n: 3 },
    ]);
    await page.evaluate(() => window.scrollTo(0, 560));
    await page.waitForTimeout(300);
    await shot(page, `${G}/25-mail-intake-settings`);
    await clearCallouts(page);

    // Sender authentication fields at the foot of the Mail intake settings card
    await callout(page, [
      { selector: 'input[name=mail_auth_authserv_ids]', n: 1, side: 'tl' },
      { selector: '#mxTrustedSwitch', n: 2 },
      { selector: '#holdUnenforcedSwitch', n: 3 },
    ]);
    await page.setViewportSize({ width: VIEW.width, height: 1600 });
    await shotEl(page, `${G}/34-mail-sender-authentication`, cardWith('Mail intake settings'));
    await clearCallouts(page);
    await page.setViewportSize(VIEW);

    await page.evaluate(() => window.scrollTo(0, 0));
    await openModal(page, 'button[data-modal-url*="mailbox_add"]');
    await page.fill('.modal.show input[name=mailbox_name]', 'Finance Requests');
    await page.fill('.modal.show input[name=mailbox_email]', 'finance-it@summitridge.example');
    await callout(page, [
      { selector: '.modal.show select[name=mailbox_type]', n: 1, side: 'tr' },
      { selector: '.modal.show input[name=mailbox_parse_unknown_senders]', n: 2 },
      { selector: '.modal.show select[name=mailbox_default_client_id] + .ts-wrapper', n: 3, side: 'tr' },
    ]);
    await shotEl(page, `${G}/26-mailbox-add`, '.modal.show .modal-content', { modal: true });
    await clearCallouts(page);
    await closeModal(page);

    // Edit the Microsoft 365 mailbox (shows Connect / Needs reconnect)
    const editHref = await page.locator('table tbody tr:has-text("Plant Floor Requests") a[data-modal-url*="mailbox_edit"]').first().getAttribute('data-modal-url');
    await openModal(page, `a[data-modal-url="${editHref}"]`);
    await shotEl(page, `${G}/27-mailbox-edit`, '.modal.show .modal-content', { modal: true });
    await closeModal(page);
  }

  if (want('mail-routing')) {
    await goto(page, '/admin/mail_domain_routing.php');
    await phpErrors(page, 'mail-routing');
    await needRows(page, 'mail-routing', 2);
    await callout(page, [
      { selector: '#routing_client_id', n: 1, side: 'tr' },
      { selector: '#routing_domain', n: 2, side: 'tr' },
      { selector: 'button[name=add_mail_domain_routing]', n: 3, side: 'tr' },
      { selector: 'button[name=remove_mail_domain_routing]', n: 4, side: 'tl' },
    ]);
    await shotEl(page, `${G}/35-mail-domain-routing`, '.card >> nth=0');
    await clearCallouts(page);
  }

  if (want('mail-queue')) {
    await goto(page, '/admin/mail_queue.php');
    await phpErrors(page, 'mail-queue');
    await needRows(page, 'mail-queue', 4);
    await callout(page, [
      { selector: 'table thead th:nth-child(7)', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(8)', n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/28-mail-queue`);
    await clearCallouts(page);
  }

  if (want('mail-requests')) {
    await goto(page, '/admin/mail_requests.php');
    await phpErrors(page, 'mail-requests');
    await needRows(page, 'mail-requests', 3);
    await callout(page, [
      { selector: 'table tbody tr:first-child a[data-modal-url*="mail_request_view"]', n: 1 },
      { selector: 'table tbody tr:first-child a[data-modal-url*="mail_request_convert"]', n: 2 },
      { selector: 'table tbody tr:first-child a[href*="dismiss_mail_request"]', n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/29-mail-requests`);
    await clearCallouts(page);

    await openModal(page, 'table tbody tr:first-child a[data-modal-url*="mail_request_convert"]');
    await shotEl(page, `${G}/30-mail-request-convert`, '.modal.show .modal-content', { modal: true });
    await closeModal(page);
  }

  if (want('email-log')) {
    await goto(page, '/admin/email_log.php');
    await phpErrors(page, 'email-log');
    await needRows(page, 'email-log', 5);
    await callout(page, [
      { selector: '.ts-wrapper', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(5)', n: 2, side: 'tr' },
      { selector: 'table thead th:nth-child(6)', n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/31-email-log`);
    await clearCallouts(page);
  }

  if (want('email-templates')) {
    await goto(page, '/admin/settings_mail_templates.php');
    await phpErrors(page, 'email-templates');
    await need(page, 'email-templates', '.mail-template-card');
    await callout(page, [
      { selector: '#mt-card-ticket_created .card-header', n: 1 },
      { selector: '#mt-card-ticket_assigned .card-header .badge', n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/32-email-templates`);
    await clearCallouts(page);

    // open the "Ticket created" card (the block builder is drawn by JavaScript)
    await page.setViewportSize({ width: VIEW.width, height: 1500 });
    await page.locator('#mt-card-ticket_created .mt-card-toggle').click();
    await page.waitForTimeout(1500);
    await need(page, 'email-templates', '#mt-card-ticket_created .mt-block');
    await callout(page, [
      { selector: '#mt-card-ticket_created input[name=enabled]', n: 1 },
      { selector: '#mt-card-ticket_created .mt-subject-input', n: 2, side: 'tr' },
      { selector: '#mt-card-ticket_created .mt-block-list', n: 3 },
      { selector: '#mt-card-ticket_created .mt-preview-pane', n: 4, side: 'tr' },
    ]);
    await shotEl(page, `${G}/33-email-template-editor`, '#mt-card-ticket_created', { maxH: 1000 });
    await clearCallouts(page);
    await page.setViewportSize(VIEW);

  }

  // =====================================================================================================
  // 92 - Ticketing set-up, templates and categories
  // =====================================================================================================
  if (want('ticketing-hub')) {
    await goto(page, '/admin/ticketing_setup.php');
    await phpErrors(page, 'ticketing-hub');
    await need(page, 'ticketing-hub', '.admin-directory__tile');
    await callout(page, [
      { selector: '.admin-directory__tile[data-search^="mailboxes"]', n: 1, side: 'tr' },
      { selector: '.admin-directory__tile[data-search^="sla policies"]', n: 2, side: 'tr' },
      { selector: '.admin-directory__tile[data-search^="ticket automation"]', n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/41-ticketing-hub`);
    await clearCallouts(page);
  }

  if (want('templates-hub')) {
    await goto(page, '/admin/template_library.php');
    await phpErrors(page, 'templates-hub');
    await need(page, 'templates-hub', '.admin-directory__tile');
    await callout(page, [
      { selector: '.admin-directory__tile[data-search^="ticket templates"] .admin-directory__add', n: 1, side: 'tr' },
      { selector: '.admin-directory__tile[data-search^="service catalog"]', n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/42-templates-hub`);
    await clearCallouts(page);
  }

  if (want('tags-hub')) {
    await goto(page, '/admin/catalog_setup.php');
    await phpErrors(page, 'tags-hub');
    await need(page, 'tags-hub', '.admin-directory__tile');
    await callout(page, [
      { selector: '.admin-directory__tile[data-search^="categories"]', n: 1, side: 'tr' },
      { selector: '.admin-directory__tile[data-search^="tags"]', n: 2, side: 'tr' },
      { selector: '.admin-directory__tile[data-search^="custom links"]', n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/43-tags-categories-hub`);
    await clearCallouts(page);
  }

  if (want('ticket-settings')) {
    await goto(page, '/admin/settings_ticket.php');
    await phpErrors(page, 'ticket-settings');
    await callout(page, [
      { selector: 'input[name=config_ticket_prefix]', n: 1, side: 'tr' },
      { selector: '#emailToTicketParseSwitch', n: 2 },
      { selector: 'input[name=config_ticket_autoclose_hours]', n: 3, side: 'tr' },
      { selector: 'select[name=config_ticket_default_technician_id] + .ts-wrapper', n: 4, side: 'tr' },
    ]);
    await page.setViewportSize({ width: VIEW.width, height: 1500 });
    await shotEl(page, `${G}/44-ticket-settings`, '.card >> nth=0');
    await clearCallouts(page);
    await page.setViewportSize(VIEW);
    await callout(page, [
      { selector: '#csatEnableSwitch', n: 1 },
    ]);
    await page.evaluate(() => document.querySelector('#csatEnableSwitch').scrollIntoView({ block: 'center' }));
    await page.waitForTimeout(400);
    await shot(page, `${G}/45-ticket-settings-csat`);
    await clearCallouts(page);
  }

  if (want('ticket-statuses')) {
    await goto(page, '/admin/ticket_status.php');
    await phpErrors(page, 'ticket-statuses');
    await needRows(page, 'ticket-statuses', 6);
    await callout(page, [
      { selector: 'button[data-modal-url*="ticket_status_add"]', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(3)', n: 2, side: 'tr' },
      { selector: 'table thead th:nth-child(4)', n: 3, side: 'tr' },
      { selector: 'table thead th:nth-child(5)', n: 4, side: 'tr' },
      { selector: 'table tbody tr:last-child td:nth-child(1)', n: 5 },
    ]);
    await shotEl(page, `${G}/46-ticket-statuses`, '.card >> nth=0');
    await clearCallouts(page);

    await openModal(page, 'button[data-modal-url*="ticket_status_add"]');
    await page.fill('.modal.show input[name=name]', 'Waiting on Employee');
    await callout(page, [
      { selector: '.modal.show #closes_ticket_add', n: 1 },
      { selector: '.modal.show #pauses_sla_add', n: 2 },
      { selector: '.modal.show #parked_add', n: 3 },
    ]);
    await shotEl(page, `${G}/47-ticket-status-add`, '.modal.show .modal-content', { modal: true });
    await clearCallouts(page);
    await closeModal(page);
  }

  if (want('sla-calendars')) {
    await goto(page, '/admin/sla_calendars.php');
    await phpErrors(page, 'sla-calendars');
    await needRows(page, 'sla-calendars', 2);
    await callout(page, [
      { selector: 'button[data-modal-url*="calendar_add"]', n: 1, side: 'tr' },
      { selector: 'table tbody tr:first-child td:nth-child(2)', n: 2 },
      { selector: 'table tbody tr:first-child td:nth-child(4)', n: 3, side: 'tr' },
    ]);
    await shotEl(page, `${G}/48-sla-calendars`, '.card >> nth=0');
    await clearCallouts(page);

    await openModal(page, 'table tbody tr a.ajax-modal:has-text("Standard Support")', 2300);
    await shotEl(page, `${G}/49-sla-calendar-edit`, '.modal.show .modal-content', { modal: true });
    await closeModal(page);
  }

  if (want('sla-policies')) {
    await goto(page, '/admin/sla_policies.php');
    await phpErrors(page, 'sla-policies');
    await needRows(page, 'sla-policies', 2);
    await callout(page, [
      { selector: 'table thead th:nth-child(2)', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(3)', n: 2, side: 'tr' },
      { selector: 'table thead th:nth-child(4)', n: 3, side: 'tr' },
      { selector: 'table thead th:nth-child(5)', n: 4, side: 'tr' },
    ]);
    await shotEl(page, `${G}/50-sla-policies`, '.card >> nth=0');
    await clearCallouts(page);

    await openModal(page, 'table tbody tr a.ajax-modal:has-text("Standard Support")');
    await shotEl(page, `${G}/51-sla-policy-edit`, '.modal.show .modal-content', { modal: true });
    await closeModal(page);
  }

  if (want('holidays')) {
    await goto(page, '/admin/holidays.php');
    await phpErrors(page, 'holidays');
    await needRows(page, 'holidays', 10);
    await callout(page, [
      { selector: 'button[data-modal-url*="holiday_load"]', n: 1 },
      { selector: 'button.dropdown-toggle-split', n: 2, side: 'tr' },
      { selector: 'table thead th:nth-child(5)', n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/52-holidays`);
    await clearCallouts(page);

    await openModal(page, 'button[data-modal-url*="holiday_load"]');
    await shotEl(page, `${G}/53-holiday-load`, '.modal.show .modal-content', { modal: true });
    await closeModal(page);
  }

  if (want('labor-types')) {
    await goto(page, '/admin/labor_type.php');
    await phpErrors(page, 'labor-types');
    await needRows(page, 'labor-types', 3);
    await callout(page, [
      { selector: 'button[data-modal-url*="labor_type_add"]', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(2)', n: 2, side: 'tr' },
    ]);
    await shotEl(page, `${G}/54-labor-types`, '.card >> nth=0');
    await clearCallouts(page);
  }

  if (want('ticket-templates')) {
    await goto(page, '/admin/ticket_template.php');
    await phpErrors(page, 'ticket-templates');
    await needRows(page, 'ticket-templates', 3);
    await callout(page, [
      { selector: 'button[data-modal-url*="ticket_template_add"]', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(2)', n: 2, side: 'tr' },
    ]);
    // open the row menu of the first template so the Clone command shows
    await page.setViewportSize({ width: VIEW.width, height: 1100 });
    await page.locator('table tbody tr:first-child button[data-bs-toggle=dropdown]').click();
    await page.waitForSelector('table tbody tr:first-child .dropdown-menu.show');
    await callout(page, [
      { selector: 'button[data-modal-url*="ticket_template_add"]', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(2)', n: 2, side: 'tr' },
      { selector: 'table tbody tr:first-child .dropdown-menu.show a[href*="clone_ticket_template"]', n: 3, side: 'tl' },
    ]);
    await shotEl(page, `${G}/55-ticket-templates`, '.card >> nth=0');
    await clearCallouts(page);
    await page.keyboard.press('Escape');
    await page.setViewportSize(VIEW);

    const href = await page.locator('table tbody tr a[href*="ticket_template_details"]:has-text("New Hire IT Setup")').first().getAttribute('href');
    await goto(page, `/admin/${href}`);
    await phpErrors(page, 'ticket-template-details');
    await need(page, 'ticket-template-details', '#tasks');
    await callout(page, [
      { selector: 'a[href*="clone_ticket_template"]', n: 1, side: 'tl' },
      { selector: 'button[data-bs-target="#editTicketTemplateModal"]', n: 2, side: 'tr' },
      { selector: 'input[name=task_name]', n: 3, side: 'tr' },
      { selector: '#tasks .drag-handle', n: 4 },
    ]);
    await shot(page, `${G}/56-ticket-template-details`);
    await clearCallouts(page);

    // The Edit pop-up of a template that carries a worksheet (Shared Printer Setup), cancelled
    await goto(page, '/admin/ticket_template.php');
    const prHref = await page.locator('table tbody tr a[href*="ticket_template_details"]:has-text("Shared Printer Setup")').first().getAttribute('href');
    await goto(page, `/admin/${prHref}`);
    await page.setViewportSize({ width: VIEW.width, height: 1500 });
    await page.locator('button[data-bs-target="#editTicketTemplateModal"]').click();
    await page.waitForSelector('#editTicketTemplateModal.show .modal-content', { timeout: 15000 });
    await settle(page, 900);
    await callout(page, [
      { selector: '#editTicketTemplateModal .form-group:has(select[name=worksheet_template_id]) .input-group', n: 1, side: 'tr' },
    ]);
    await shotEl(page, `${G}/65-ticket-template-edit`, '#editTicketTemplateModal .modal-content', { modal: true });
    await clearCallouts(page);
    await closeModal(page);
    await page.setViewportSize(VIEW);
  }

  if (want('canned')) {
    await goto(page, '/admin/canned_responses.php');
    await phpErrors(page, 'canned');
    await needRows(page, 'canned', 4);
    await callout(page, [
      { selector: 'button[data-modal-url*="canned_response_add"]', n: 1, side: 'tr' },
      { selector: 'table tbody tr:first-child td:nth-child(1) a', n: 2 },
    ]);
    await shotEl(page, `${G}/57-canned-responses`, '.card >> nth=0');
    await clearCallouts(page);
  }

  if (want('ticket-automation')) {
    await goto(page, '/admin/ticket_automation.php');
    await phpErrors(page, 'ticket-automation');
    await needRows(page, 'ticket-automation', 3);
    await callout(page, [
      { selector: 'a[href*="post.php?clone="]', n: 1, side: 'tl' },
      { selector: 'a[href*="post.php?toggle="]', n: 2, side: 'tl' },
    ]);
    await shotEl(page, `${G}/66-ticket-automation-rules`, '.card >> nth=0');
    await clearCallouts(page);
  }

  if (want('worksheets')) {
    await goto(page, '/admin/worksheet_template.php');
    await phpErrors(page, 'worksheets');
    await needRows(page, 'worksheets', 1);
    await callout(page, [
      { selector: 'button[data-modal-url*="worksheet_template_add"]', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(3)', n: 2, side: 'tr' },
    ]);
    await page.setViewportSize({ width: VIEW.width, height: 1100 });
    await page.locator('table tbody tr:first-child button[data-bs-toggle=dropdown]').click();
    await page.waitForSelector('table tbody tr:first-child .dropdown-menu.show');
    await callout(page, [
      { selector: 'button[data-modal-url*="worksheet_template_add"]', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(3)', n: 2, side: 'tr' },
      { selector: 'table tbody tr:first-child .dropdown-menu.show a[href*="clone_worksheet_template"]', n: 3, side: 'tl' },
    ]);
    await shotEl(page, `${G}/58-worksheet-templates`, ".card >> nth=0", { pad: 40 });
    await clearCallouts(page);
    await page.keyboard.press('Escape');
    await page.setViewportSize(VIEW);

    const wh = await page.locator('table tbody tr a[href*="worksheet_template_details"]').first().getAttribute('href');
    await goto(page, `/admin/${wh}`);
    await phpErrors(page, 'worksheet-details');
    await shot(page, `${G}/59-worksheet-template-fields`);
  }

  if (want('catalog')) {
    await goto(page, '/admin/service_catalog.php');
    await phpErrors(page, 'catalog');
    await needRows(page, 'catalog', 4);
    await callout(page, [
      { selector: 'button[data-modal-url*="service_catalog_item_add"]', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(1)', n: 2, side: 'tr' },
      { selector: 'table thead th:nth-child(7)', n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/60-service-catalog`, { fullPage: true });
    await clearCallouts(page);
  }

  if (want('categories')) {
    await page.setViewportSize({ width: 1920, height: 1000 });
    await goto(page, '/admin/category.php?category=Ticket');
    await phpErrors(page, 'categories');
    await needRows(page, 'categories', 6);
    await callout(page, [
      { selector: 'a[href="?category=Ticket"]', n: 1 },
      { selector: 'button[data-modal-url*="category_add"]', n: 2, side: 'tr' },
      { selector: 'table tbody tr.table-secondary:first-child td:first-child', n: 3 },
    ]);
    await shotEl(page, `${G}/61-ticket-categories`, '.card >> nth=0');
    await clearCallouts(page);
    await page.setViewportSize(VIEW);

    await openModal(page, 'button[data-modal-url*="category_add"]');
    await page.fill('.modal.show input[name=name]', 'Conference Rooms');
    await callout(page, [
      { selector: '.modal.show .input-group:has(select[name=category_parent])', n: 1, side: 'tr' },
      { selector: '.modal.show #categorySlaExempt', n: 2 },
      { selector: '.modal.show #categoryNonBillable', n: 3 },
    ]);
    await shotEl(page, `${G}/62-category-add`, '.modal.show .modal-content', { modal: true });
    await clearCallouts(page);
    await closeModal(page);
  }

  if (want('tags')) {
    await goto(page, '/admin/tag.php?type=6');
    await phpErrors(page, 'tags');
    await needRows(page, 'tags', 3);
    await callout(page, [
      { selector: 'a[href="?type=6"]', n: 1 },
      { selector: 'button[data-modal-url*="tag_add"]', n: 2, side: 'tr' },
    ]);
    await shotEl(page, `${G}/63-ticket-tags`, '.card >> nth=0');
    await clearCallouts(page);
  }

  if (want('custom-links')) {
    await goto(page, '/admin/custom_link.php');
    await phpErrors(page, 'custom-links');
    await needRows(page, 'custom-links', 3);
    await callout(page, [
      { selector: 'button[data-modal-url*="custom_link_add"]', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(3)', n: 2, side: 'tr' },
      { selector: 'table thead th:nth-child(4)', n: 3, side: 'tr' },
    ]);
    await shotEl(page, `${G}/64-custom-links`, '.card >> nth=0');
    await clearCallouts(page);
  }

  // =====================================================================================================
  // 93 - Backup, update, jobs and server
  // =====================================================================================================
  if (want('maintenance-hub')) {
    await goto(page, '/admin/maintenance.php');
    await phpErrors(page, 'maintenance-hub');
    await need(page, 'maintenance-hub', '.admin-directory__tile');
    await callout(page, [
      { selector: '.admin-directory__tile[data-search^="scheduled jobs"]', n: 1, side: 'tr' },
      { selector: '.admin-directory__tile[data-search^="server status"]', n: 2, side: 'tr' },
      { selector: '.admin-directory__tile[data-search^="backups"]', n: 3, side: 'tr' },
      { selector: '.admin-directory__tile[data-search^="update "]', n: 4, side: 'tr' },
    ]);
    await shot(page, `${G}/71-maintenance-hub`);
    await clearCallouts(page);
  }

  if (want('backup')) {
    await page.setViewportSize({ width: VIEW.width, height: 1100 });
    await goto(page, '/admin/backup.php');
    await phpErrors(page, 'backup');
    await need(page, 'backup', 'a[href*="backup_save"]');
    await callout(page, [
      { selector: 'a[href*="backup_download_fresh"]', n: 1 },
      { selector: 'a[href*="backup_save"]', n: 2, side: 'tr' },
      { selector: '#backup_auto', n: 3 },
      { selector: 'input[name=config_backup_passphrase]', n: 4, side: 'tr' },
      { selector: 'button[name=backup_master_key]', n: 5, side: 'tr' },
    ]);
    await shot(page, `${G}/72-backup`);
    await clearCallouts(page);

    await callout(page, [
      { selector: '#backup_s3_enabled', n: 1 },
      { selector: 'input[name=config_backup_s3_bucket]', n: 2, side: 'tr' },
      { selector: 'button[name=backup_s3_test]', n: 3, side: 'tr' },
    ]);
    await shotEl(page, `${G}/73-backup-remote-storage`, cardWith('Remote Storage'));
    await clearCallouts(page);

    await callout(page, [
      { selector: '#recovery .col-md-4:nth-child(1)', n: 1 },
      { selector: '#recovery .col-md-4:nth-child(2)', n: 2 },
      { selector: '#recovery .col-md-4:nth-child(3)', n: 3 },
    ]);
    await shotEl(page, `${G}/74-backup-recovery-status`, '#recovery');
    await clearCallouts(page);

    await callout(page, [
      { selector: 'button[name=run_restore_drill]', n: 1, side: 'tr' },
      { selector: '#drill_enabled', n: 2 },
      { selector: 'input[name=drill_db_user]', n: 3, side: 'tr' },
      { selector: 'input[name=backup_stale_hours]', n: 4, side: 'tr' },
    ]);
    await shotEl(page, `${G}/75-restore-drill`, '#restore-drill');
    await clearCallouts(page);

    const hist = cardWith('Backup History');
    await callout(page, [
      { selector: 'a[href*="backup_serve"]', n: 1, side: 'tr' },
      { selector: 'a[href*="backup_delete"]', n: 2, side: 'tr' },
    ]);
    await shotEl(page, `${G}/76-backup-history`, hist);
    await clearCallouts(page);
    await page.setViewportSize(VIEW);
  }

  if (want('update')) {
    await page.setViewportSize({ width: VIEW.width, height: 1300 });
    await goto(page, '/admin/update.php');
    await phpErrors(page, 'update');
    await need(page, 'update', '#update-status');
    await callout(page, [
      { selector: '#update-status', n: 1 },
      { selector: '.upd-tile', n: 2 },
    ]);
    await shot(page, `${G}/77-update-status`);
    await clearCallouts(page);

    await callout(page, [
      { selector: '#update-checks', n: 1 },
    ]);
    await shotEl(page, `${G}/78-update-checks`, '#update-checks');
    await clearCallouts(page);

    const ch = cardWith('Release channel');
    await callout(page, [
      { selector: '.upd-channel', n: 1 },
      { selector: '.col-md-6:nth-child(2) .upd-channel, .col-sm-6:nth-child(2) .upd-channel', n: 2 },
      { selector: 'button[name=save_release_channel]', n: 3, side: 'tr' },
    ]);
    await shotEl(page, `${G}/79-update-channel`, ch);
    await clearCallouts(page);

    await shotEl(page, `${G}/80-update-history`, cardWith('Update history'));
    await page.setViewportSize(VIEW);
  }

  if (want('cron')) {
    await goto(page, '/admin/cron.php');
    await phpErrors(page, 'cron');
    await need(page, 'cron', 'button:has-text("Run Now")');
    await callout(page, [
      { selector: 'input[name=run_cron_now] + button', n: 1, side: 'tr' },
      { selector: '.alert-warning', n: 2 },
    ]);
    await shot(page, `${G}/81-scheduled-jobs`);
    await clearCallouts(page);

    // The schedule builder only exists on a server with the Cron Manager helper, which the demo does not have.
    // This copies the dialog markup from admin/cron.php into the page, loads the app's own js/cron_schedule_builder.js
    // against it and opens it for the installer's standard "every five minutes" entry.
    await page.evaluate(async () => {
      const days = [['1', 'Mon'], ['2', 'Tue'], ['3', 'Wed'], ['4', 'Thu'], ['5', 'Fri'], ['6', 'Sat'], ['0', 'Sun']]
        .map(([n, d]) => `<label class="form-check form-check-inline mb-0 me-2"><input class="form-check-input" type="checkbox" name="cron_weekday" value="${n}"><span class="form-check-label">${d}</span></label>`).join('');
      const html = `
<div class="modal fade" id="cronScheduleModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form id="cronScheduleForm" onsubmit="return false">
<input type="hidden" id="cronScheduleFile"><input type="hidden" id="cronScheduleLine"><input type="hidden" id="cronScheduleHash">
<div class="modal-header"><h2 class="modal-title h5" id="cronScheduleTitle">Edit schedule</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
<p class="text-muted mb-3">Job: <code id="cronScheduleJob"></code><br>Current: <code id="cronScheduleCurrent"></code></p>
<div class="mb-3"><label for="cronScheduleType" class="form-label">Repeat</label><select id="cronScheduleType" class="form-select">
<option value="minutes">Every few minutes</option><option value="hourly">Hourly</option><option value="daily">Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option><option value="custom">Custom cron expression</option></select></div>
<div class="mb-3" data-cron-control="minutes"><label for="cronEveryMinutes" class="form-label">Run every</label><div class="input-group" style="max-width:180px"><input type="number" id="cronEveryMinutes" class="form-control" min="1" max="59" step="1" value="5"><span class="input-group-text">minutes</span></div><div class="form-text">Intervals start again at the top of each hour.</div></div>
<div class="mb-3 d-none" data-cron-control="hourly"><label for="cronMinute" class="form-label">Minute of each hour</label><input type="number" id="cronMinute" class="form-control" min="0" max="59" step="1" value="0" style="max-width:120px"></div>
<div class="mb-3 d-none" data-cron-control="time"><label for="cronTime" class="form-label">Time of day</label><input type="time" id="cronTime" class="form-control" value="09:00" style="max-width:180px"><div class="form-text">Uses the server's cron time zone.</div></div>
<fieldset class="mb-3 d-none" data-cron-control="weekly"><legend class="form-label fs-6 mb-2">Days of the week</legend><div class="d-flex flex-wrap gap-2">${days}</div></fieldset>
<div class="mb-3 d-none" data-cron-control="monthly"><label for="cronMonthDay" class="form-label">Day of the month</label><input type="number" id="cronMonthDay" class="form-control" min="1" max="31" step="1" value="1" style="max-width:120px"><div class="form-text">Days 29-31 are skipped in shorter months.</div></div>
<div class="mb-2"><label for="cronScheduleExpression" class="form-label">Cron expression</label><input type="text" id="cronScheduleExpression" class="form-control font-monospace" maxlength="100" spellcheck="false" readonly><div class="form-text">For custom schedules: minute, hour, day of month, month, day of week. Use <code>*</code> for every value.</div></div>
<div id="cronScheduleSummary" class="text-muted" aria-live="polite"></div><div id="cronScheduleError" class="text-danger d-none" role="alert"></div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="cronScheduleSave" disabled>Save schedule</button></div>
</form></div></div></div>
<button type="button" id="ugOpenCron" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#cronScheduleModal"
 data-cron-file="rivetit-demo" data-cron-line="3" data-cron-hash="x" data-cron-script="cron.php" data-cron-current="*/5 * * * *" style="position:fixed;left:0;top:0;opacity:.01">open</button>`;
      document.body.insertAdjacentHTML('beforeend', html);
      await new Promise((res) => {
        const sc = document.createElement('script');
        sc.src = '/js/cron_schedule_builder.js';
        sc.onload = res; sc.onerror = res;
        document.body.appendChild(sc);
      });
      document.dispatchEvent(new Event('DOMContentLoaded'));
    });
    await page.setViewportSize({ width: VIEW.width, height: 1100 });
    await page.evaluate(() => { const m = document.getElementById('cronScheduleModal'); window.bootstrap.Modal.getOrCreateInstance(m).show(document.getElementById('ugOpenCron')); });
    await page.waitForSelector('#cronScheduleModal.show', { timeout: 10000 });
    await page.waitForTimeout(700);
    await page.selectOption('#cronScheduleType', 'weekly');
    await page.fill('#cronTime', '02:30');
    await page.evaluate(() => {
      document.querySelectorAll('#cronScheduleModal [name=cron_weekday]').forEach((i) => { i.checked = ['1', '3', '5'].includes(i.value); });
      document.getElementById('cronTime').dispatchEvent(new Event('input', { bubbles: true }));
    });
    await page.waitForTimeout(400);
    await callout(page, [
      { selector: '#cronScheduleType', n: 1, side: 'tr' },
      { selector: '#cronScheduleModal [data-cron-control="weekly"]', n: 2 },
      { selector: '#cronScheduleExpression', n: 3, side: 'tr' },
      { selector: '#cronScheduleSave', n: 4, side: 'tr' },
    ]);
    await shotEl(page, `${G}/82-scheduled-jobs-edit`, '#cronScheduleModal .modal-content', { modal: true, pad: 6 });
    await clearCallouts(page);
    await page.setViewportSize(VIEW);
  }

  if (want('job-queue')) {
    await goto(page, '/admin/job_queue.php');
    await phpErrors(page, 'job-queue');
    await need(page, 'job-queue', 'button[name=run_job_worker]');
    await needRows(page, 'job-queue', 3);
    await callout(page, [
      { selector: '.row.g-3 .col-6:nth-child(1)', n: 1 },
      { selector: '.row.g-3 .col-6:nth-child(4)', n: 2 },
      { selector: 'button[name=retry_all_failed]', n: 3, side: 'tr' },
      { selector: 'button[name=run_job_worker]', n: 4, side: 'tr' },
    ]);
    await page.setViewportSize({ width: VIEW.width, height: 1100 });
    await shot(page, `${G}/83-job-queue`);
    await clearCallouts(page);
    await page.setViewportSize(VIEW);
  }

  if (want('server-status')) {
    await page.setViewportSize({ width: VIEW.width, height: 1000 });
    await goto(page, '/admin/server_tasks.php');
    await phpErrors(page, 'server-status');
    // the demo lives in a scratch folder; show a typical install path instead
    await page.evaluate(() => {
      const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
      let n; while ((n = w.nextNode())) { n.nodeValue = n.nodeValue.split('/tmp/rivetit-user-guide-demo').join('/var/www/rivetit').split('--domain localhost').join('--domain rivetit.example.com'); }
    });
    await callout(page, [
      { selector: '.badge.fs-6', n: 1, side: 'tr' },
      { selector: 'a.btn[href="/admin/update.php"]', n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/84-server-status`);
    await clearCallouts(page);

    // the commands card, opened
    await page.evaluate(() => document.querySelectorAll('details').forEach((d, i) => { d.open = i === 0 || i === 2; }));
    await page.waitForTimeout(300);
    const tasksCard = '.card:has(h4:has-text("Tasks that need the server itself"))';
    await callout(page, [
      { selector: 'details > summary', n: 1 },
      { selector: '.js-copy-text', n: 2, side: 'tr' },
    ]);
    await shotEl(page, `${G}/85-server-tasks`, tasksCard);
    await clearCallouts(page);
    await page.setViewportSize(VIEW);
  }

  if (want('redis')) {
    await page.setViewportSize({ width: VIEW.width, height: 1000 });
    await goto(page, '/admin/settings_redis.php');
    await phpErrors(page, 'redis');
    await callout(page, [
      { selector: 'input[name=api_rate_limit]', n: 1, side: 'tr' },
      { selector: 'button[name=save_api_rate_limit]', n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/86-redis`, { fullPage: true });
    await clearCallouts(page);
    await page.setViewportSize(VIEW);
  }

  await browser.close();
  if (problems.length) {
    console.error('\nPROBLEMS:\n - ' + problems.join('\n - '));
    process.exit(1);
  }
  console.log('\nadmin-config: all shots OK');
})().catch((e) => { console.error(e); process.exit(1); });
