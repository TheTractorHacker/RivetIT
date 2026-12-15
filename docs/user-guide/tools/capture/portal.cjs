// Screenshots for pages 70-72 (group "portal"): the employee portal for employees, for leads/HR requests/approvals, and its administration.
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/portal.cjs
//
// Needs seed/70-portal.php and seed/71-portal-people.php. READ-ONLY: forms are filled in only to be photographed, never submitted.
// Side effects the app itself has: entering/leaving a portal preview is audit-logged; "Notifications" does not mark anything read
// unless the button is pressed (it is not).

const { launch, login, goto, shot, callout, clearCallouts, settle, BASE } = require('../lib.cjs');
const PW = 'DemoPass#2026';
const U = (n) => ({ email: `${n}@summitridge.example`, password: PW });

async function check(page, label, must) {
  const text = await page.evaluate(() => document.body.innerText);
  const bad = text.match(/(Fatal error|Parse error|Uncaught|Warning:|Notice:|Deprecated:|undefined)/);
  if (bad) throw new Error(`${label}: page shows a problem (${bad[1]})`);
  for (const s of [].concat(must || [])) if (!text.toLowerCase().includes(s.toLowerCase())) throw new Error(`${label}: expected "${s}" (${page.url()})`);
}
async function open(page, url, label, must) { await goto(page, url); await check(page, label, must); }
async function ticketHref(page, subject) {
  await goto(page, '/client/tickets.php?status=%25');
  const l = page.locator('table a', { hasText: subject }).first();
  if (!(await l.count())) throw new Error(`ticket "${subject}" not found`);
  return l.getAttribute('href');
}
async function tag(page, loc, name) { await loc.first().evaluate((el, n) => el.setAttribute('data-ug', n), name); return `[data-ug=${name}]`; }
let failures = 0;
async function step(name, fn) {
  try { await fn(); } catch (e) { failures++; console.error(`FAILED ${name}: ${e.message}`); }
}
async function session(who, opts, fn) {
  const { browser, page } = await launch(opts);
  try { if (who) await login(page, who === 'admin' ? 'admin' : U(who)); await fn(page); } finally { await browser.close(); }
}

(async () => {
  // ---------- signed out ----------
  await session(null, { height: 820 }, async (page) => {
    await step('sign-in', async () => {
      await open(page, '/login.php', 'sign in', 'Sign In');
      await callout(page, [{ selector: 'input[name=email]', n: 1 }, { selector: 'input[name=password]', n: 2 }, { selector: 'button[name=login]', n: 3 }]);
      await shot(page, 'portal/01-sign-in');
    });
  });

  // ---------- Sophie Tran: an ordinary employee ----------
  await session('sophie.tran', { width: 1500, height: 1000 }, async (page) => {
    await step('home', async () => {
      await open(page, '/client/index.php', 'home', ['How can we help?', 'My devices']);
      await callout(page, [
        { selector: '#navbarSupportedContent .navbar-nav.me-auto', n: 1, side: 'bl' },
        { selector: '#announcements', n: 2 },
        { selector: '.portal-help', n: 3 },
        { selector: '.col-lg-7 .portal-card', n: 4 },
        { selector: '.col-lg-5 .portal-card', n: 5 },
      ]);
      await shot(page, 'portal/02-employee-home', { fullPage: true });
      await clearCallouts(page);
    });
    await step('help box', async () => {
      await open(page, '/client/index.php', 'home', 'How can we help?');
      await page.fill('input[name=q]', 'Wi-Fi');
      await page.waitForSelector('#portalHelpResults:not([hidden])', { timeout: 8000 });
      await callout(page, [{ selector: 'input[name=q]', n: 1 }, { selector: '#portalHelpResults', n: 2 }, { selector: '#portalHelpRaise', n: 3, side: 'tr' }]);
      await page.evaluate(() => { document.querySelectorAll('.portal-nav-sticky').forEach((n) => n.classList.remove('portal-nav-sticky')); document.querySelector('.portal-help').scrollIntoView({ block: 'center' }); });
      await shot(page, 'portal/03-help-box', { selector: '.portal-help' });
      await clearCallouts(page);
    });
    await step('request something', async () => {
      await open(page, '/client/service_catalog.php', 'catalog', 'What do you need?');
      await callout(page, [{ selector: '[data-portal-filter-input]', n: 1 }, { selector: '[data-portal-cattiles], .portal-chips', n: 2 }, { selector: '.portal-request', n: 3 }]);
      await shot(page, 'portal/04-request-something');
      await clearCallouts(page);
    });
    await step('request form with approval', async () => {
      await goto(page, '/client/service_catalog.php');
      const href = await page.locator('a.portal-request', { hasText: 'Request a software license' }).first().getAttribute('href');
      await open(page, '/client/' + href, 'approval form', ['Request details', 'needs approval']);
      await callout(page, [{ selector: '.portal-request-banner', n: 1 }, { selector: '.alert-info', n: 2 }, { selector: 'input[name=subject]', n: 3, side: 'tr' }]);
      await shot(page, 'portal/05-request-needs-approval', { fullPage: true });
      await clearCallouts(page);
    });
    await step('new ticket form', async () => {
      await open(page, '/client/ticket_add.php', 'new ticket', ['Submit a new ticket', 'Submit ticket']);
      await page.fill('input[name=subject]', 'Laptop fan is very loud');
      await callout(page, [
        { selector: 'input[name=subject]', n: 1, side: 'tr' },
        { selector: await tag(page, page.locator('.form-group:has(select[name=priority])'), 'prio'), n: 2, side: 'tr' },
        { selector: await tag(page, page.locator('.form-group:has(select[name=category])'), 'cat'), n: 3, side: 'tr' },
        { selector: await tag(page, page.locator('.form-group:has(textarea[name=details]), .form-group:has(.tox-tinymce)').last(), 'det'), n: 4, side: 'tr' },
        { selector: 'button[name=add_ticket]', n: 5 },
      ]);
      await shot(page, 'portal/16-new-ticket', { fullPage: true });
      await clearCallouts(page);
    });
    await step('ticket list', async () => {
      await open(page, '/client/tickets.php', 'tickets', 'HR office printer');
      await callout(page, [{ selector: '.col-md-9 .card', n: 1 }, { selector: '.col-md-3 .list-group', n: 2 }, { selector: '.col-md-3 > a.btn-primary', n: 3 }]);
      await shot(page, 'portal/06-ticket-list');
      await clearCallouts(page);
    });
    await step('ticket', async () => {
      const h = await ticketHref(page, 'HR office printer prints blank pages');
      await open(page, '/client/' + h, 'ticket', ['HR office printer', 'Priya Nair']);
      await callout(page, [{ selector: '.card[data-ticket-id]', n: 1 }, { selector: '.card:has(#ticket-chat-messages)', n: 2 }, { selector: 'button[name=add_ticket_comment]', n: 3 }]);
      await shot(page, 'portal/07-ticket', { fullPage: true });
      await clearCallouts(page);
    });
    await step('resolved ticket', async () => {
      const h = await ticketHref(page, 'Outlook keeps asking for my password');
      await open(page, '/client/' + h, 'resolved ticket', ['Your ticket has been resolved']);
      await callout(page, [{ selector: 'a[href*=reopen_ticket]', n: 1 }, { selector: 'a[href*=close_ticket]', n: 2 }]);
      await shot(page, 'portal/08-ticket-resolved', { fullPage: true });
      await clearCallouts(page);
    });
    await step('rate', async () => {
      const h = await ticketHref(page, 'Monitor at the reception desk flickers');
      await open(page, '/client/' + h, 'closed ticket', ['How did we do?']);
      await callout(page, [{ selector: '.csat-faces', n: 1 }, { selector: 'button[name=add_ticket_feedback]', n: 2 }]);
      await shot(page, 'portal/09-rate-ticket');
      await clearCallouts(page);
    });
    await step('my devices', async () => {
      await open(page, '/client/assets.php', 'devices', 'My devices');
      await callout(page, [{ selector: '.portal-device', n: 1 }, { selector: '.portal-device a.btn', n: 2 }]);
      await shot(page, 'portal/10-my-devices');
      await clearCallouts(page);
    });
    await step('notifications', async () => {
      await open(page, '/client/notifications.php', 'notifications', 'Notifications');
      await callout(page, [{ selector: '.col-auto button', n: 1 }, { selector: '#portal-feed li:first-child', n: 2 }, { selector: '.portal-feed-item .badge', n: 3, side: 'tr' }]);
      await shot(page, 'portal/11-notifications');
      await clearCallouts(page);
    });
    await step('kb', async () => {
      await open(page, '/client/kb_articles.php', 'kb', 'Knowledge Base');
      await shot(page, 'portal/12-knowledge-base');
    });
    await step('profile', async () => {
      await open(page, '/client/profile.php', 'profile', ['Your details', 'Two-factor']);
      await callout(page, [{ selector: 'input[name=new_password]', n: 1 }, { selector: 'button[name=edit_profile]', n: 2 }, { selector: 'button[name=enable_portal_mfa], input[name=verify_code]', n: 3 }]);
      await shot(page, 'portal/13-profile', { fullPage: true });
      await clearCallouts(page);
    });
  });

  // ---------- Riley Quinn: a new hire with a checklist ----------
  await session('riley.quinn', { width: 1500, height: 900 }, async (page) => {
    await step('checklist', async () => {
      await open(page, '/client/index.php', 'riley home', 'checklist');
      await callout(page, [{ selector: '#checklist', n: 1 }, { selector: '#checklist .portal-badge', n: 2, side: 'tr' }]);
      await page.evaluate(() => document.querySelector('#checklist').scrollIntoView({ block: 'center' }));
      await shot(page, 'portal/14-onboarding-checklist');
      await clearCallouts(page);
    });
  });

  // ---------- phone width ----------
  await session('sophie.tran', { width: 390, height: 844 }, async (page) => {
    await step('mobile', async () => {
      await open(page, '/client/index.php', 'mobile home', 'How can we help?');
      await shot(page, 'portal/15-phone-home');
    });
  });

  // ---------- Aisha Rahman: a manager ----------
  await session('aisha.rahman', { width: 1920, height: 1000 }, async (page) => {
    await step('manager home', async () => {
      await open(page, '/client/index.php', 'manager home', 'Waiting on me');
      await callout(page, [
        { selector: '#navbarSupportedContent a[href*=my_approvals]', n: 1, side: 'bl' },
        { selector: '#navbarSupportedContent a[href*=onboarding_request]', n: 2, side: 'bl' },
        { selector: '#navbarSupportedContent a[href*=hr_request]', n: 3, side: 'bl' },
        { selector: await tag(page, page.locator('.card', { has: page.locator('h2', { hasText: 'Waiting on me' }) }), 'wait'), n: 4 },
      ]);
      await shot(page, 'portal/20-manager-home', { fullPage: true });
      await clearCallouts(page);
    });
    await step('approvals', async () => {
      await open(page, '/client/my_approvals.php', 'approvals', 'Request a software license');
      await page.setViewportSize({ width: 1920, height: 900 });
      await callout(page, [{ selector: '.card.portal-card h5', n: 1 }, { selector: 'dl', n: 2 }, { selector: 'textarea[name=comment]', n: 3 }, { selector: 'button[value=approve]', n: 4 }, { selector: 'button[value=reject]', n: 5 }]);
      await shot(page, 'portal/21-my-approvals');
      await clearCallouts(page);
    });
    await step('onboarding', async () => {
      await open(page, '/client/onboarding_request.php', 'onboarding', 'Request onboarding for a new hire');
      await page.fill('#ob_name', 'Dana Whitcomb');
      await page.fill('#ob_email', 'dana.whitcomb.personal@example.org');
      await page.fill('#ob_title', 'Machine Operator');
      await callout(page, [{ selector: '#ob_name', n: 1, side: 'tr' }, { selector: '#ob_start', n: 2, side: 'tr' }, { selector: '#ob_manager', n: 3, side: 'tr' }, { selector: 'button[name=request_onboarding]', n: 4 }]);
      await shot(page, 'portal/22-onboarding-request');
      await clearCallouts(page);
    });
    await step('hr form', async () => {
      await open(page, '/client/hr_request.php', 'hr', 'Ask HR to start a workflow');
      await page.selectOption('#hr_type', 'role_change');
      await page.waitForTimeout(300);
      await callout(page, [{ selector: '#hr_type', n: 1, side: 'tr' }, { selector: '#hr_subject', n: 2, side: 'tr' }, { selector: '#hr_newtitle', n: 3, side: 'tr' }, { selector: 'button[name=submit_hr_request]', n: 4 }]);
      await shot(page, 'portal/23-hr-request-form', { fullPage: true });
      await clearCallouts(page);
    });
    await step('hr list', async () => {
      await open(page, '/client/hr_request.php', 'hr', 'My HR requests');
      const tb = await tag(page, page.locator('.card', { has: page.locator('h3', { hasText: 'My HR requests' }) }).locator('table'), 'hrt');
      await callout(page, [{ selector: tb, n: 1 }, { selector: 'button[name=cancel_hr_request]', n: 2 }]);
      await page.evaluate(() => { document.querySelectorAll('.portal-nav-sticky').forEach((n) => n.classList.remove('portal-nav-sticky')); document.querySelector('[data-ug=hrt]').scrollIntoView({ block: 'center' }); });
      await shot(page, 'portal/24-hr-requests-list');
      await clearCallouts(page);
    });
  });

  // ---------- Carlos Mendoza: department primary contact ----------
  await session('carlos.mendoza', { width: 1920, height: 1000 }, async (page) => {
    await step('lead home', async () => {
      await open(page, '/client/index.php', 'lead home', 'Needs attention');
      await callout(page, [{ selector: '.portal-stats', n: 1 }, { selector: '#tech-alerts', n: 2 }, { selector: '#navbarDropdown2', n: 3, side: 'bl' }]);
      await shot(page, 'portal/25-lead-home', { fullPage: true });
      await clearCallouts(page);
    });
    await step('it resources menu', async () => {
      await open(page, '/client/index.php', 'lead home', 'Needs attention');
      await page.click('#navbarDropdown2');
      await page.waitForTimeout(300);
      await page.setViewportSize({ width: 1920, height: 520 });
      await callout(page, [{ selector: '#navbarDropdown2', n: 1, side: 'bl' }, { selector: '#navbarDropdown2 + .dropdown-menu', n: 2 }]);
      await shot(page, 'portal/26-it-resources-menu');
      await clearCallouts(page);
      await page.setViewportSize({ width: 1920, height: 1000 });
    });
    await step('all tickets', async () => {
      await open(page, '/client/ticket_view_all.php', 'all tickets', 'Production');
      await shot(page, 'portal/27-all-tickets');
    });
    await step('assets', async () => {
      await open(page, '/client/assets.php', 'assets', 'Assets');
      await callout(page, [{ selector: '.btn-group[aria-label="Which assets"]', n: 1 }, { selector: 'table', n: 2 }]);
      await shot(page, 'portal/28-department-assets');
      await clearCallouts(page);
    });
    await step('contacts', async () => {
      await open(page, '/client/contacts.php', 'contacts', 'Contacts');
      await shot(page, 'portal/29-contacts');
    });
  });

  // ---------- administrator and agent screens ----------
  await session('admin', { width: 1440, height: 900 }, async (page) => {
    await step('modules', async () => {
      await open(page, '/admin/settings_module.php', 'modules', 'Enable Department Portal');
      await callout(page, [{ selector: '.form-check:has(#customSwitch4)', n: 1 }]);
      await shot(page, 'portal/40-modules-toggle');
      await clearCallouts(page);
    });
    await step('settings tiles', async () => {
      await open(page, '/admin/settings.php', 'settings', 'Employee portal');
      const t = page.locator('a.admin-directory__item[href$="identity_provider.php"], a.admin-directory__item[href$="settings_portal.php"], a.admin-directory__item[href$="portal_announcements.php"], a.admin-directory__item[href$="portal_preview.php"]');
      const n = await t.count();
      const items = [];
      for (let i = 0; i < n; i++) { await t.nth(i).evaluate((el, i) => el.setAttribute('data-ug', 't' + i), i); items.push({ selector: `[data-ug=t${i}]`, n: i + 1 }); }
      await callout(page, items);
      await page.evaluate(() => document.querySelector('[data-ug=t0]').scrollIntoView({ block: 'center' }));
      await shot(page, 'portal/41-settings-tiles');
      await clearCallouts(page);
    });
    await step('portal settings', async () => {
      await page.setViewportSize({ width: 1440, height: 1000 });
      await open(page, '/admin/settings_portal.php', 'portal settings', 'Home page sections');
      await callout(page, [{ selector: '#portal_sec_requests', n: 1 }, { selector: '#portal_onb', n: 2 }, { selector: '#portal_onb_tpl', n: 3 }, { selector: '#portal_hr', n: 4 }, { selector: 'button[name=edit_portal_settings]', n: 5 }]);
      await shot(page, 'portal/42-portal-settings', { fullPage: true });
      await clearCallouts(page);
    });
    await step('announcements', async () => {
      await open(page, '/admin/portal_announcements.php', 'announcements', 'All announcements');
      await callout(page, [{ selector: '#ann_sev', n: 1, side: 'tr' }, { selector: '#ann_dept', n: 2, side: 'tr' }, { selector: '#ann_pub', n: 3, side: 'tr' }, { selector: '#ann_pin', n: 4 }, { selector: 'button[name=add_announcement]', n: 5 }]);
      await shot(page, 'portal/43-announcements-form', { fullPage: true });
      await clearCallouts(page);
    });
    await step('preview list', async () => {
      await open(page, '/admin/portal_preview.php', 'preview list', ['Portal Preview', 'Portal Enabled']);
      await page.locator('tr', { hasText: 'Finance & Accounting' }).locator('a.btn').first().evaluate((el) => el.setAttribute('data-ug', 'view'));
      await callout(page, [{ selector: '.card-header .badge', n: 1, side: 'tr' }, { selector: '[data-ug=view]', n: 2 }]);
      await shot(page, 'portal/44-portal-preview-list');
      await clearCallouts(page);
      await Promise.all([page.waitForURL('**/client/index.php'), page.click('[data-ug=view]')]);
      await settle(page);
      await check(page, 'preview', 'Read-only preview');
      await page.setViewportSize({ width: 1440, height: 480 });
      await callout(page, [{ selector: 'div.sticky-top strong.text-uppercase', n: 1, side: 'bl' }, { selector: 'div.sticky-top a.btn', n: 2, side: 'bl' }]);
      await shot(page, 'portal/45-preview-banner');
      await clearCallouts(page);
      await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('div.sticky-top a.btn')]);
      await settle(page);
      await page.setViewportSize({ width: 1440, height: 900 });
    });
    await step('people access', async () => {
      await open(page, '/agent/clients.php', 'departments', 'Human Resources');
      const href = await page.locator('table a[href*="client_overview.php"]', { hasText: 'Human Resources' }).first().getAttribute('href');
      const id = new URL(href, BASE).searchParams.get('client_id');
      await open(page, `/agent/contacts.php?client_id=${id}`, 'people', 'Sophie Tran');
      await page.locator('tr', { hasText: 'Sophie Tran' }).first().locator('a.dropdown-item.ajax-modal[data-modal-url*="contact_edit.php"]').evaluate((el) => el.click());
      await page.waitForSelector('.modal.show .modal-content');
      await page.locator('.modal.show a.nav-link', { hasText: 'Access' }).click();
      await page.waitForSelector('.modal.show .authForm', { state: 'visible' });
      await callout(page, [{ selector: '.modal.show .authForm .input-group', n: 1 }, { selector: '.modal.show #contactTechnicalCheckbox' + (await page.locator('.modal.show input[name=contact_technical]').getAttribute('id')).replace('contactTechnicalCheckbox', ''), n: 2 }]);
      await shot(page, 'portal/46-people-portal-access', { selector: '.modal.show .modal-content' });
      await clearCallouts(page);
      await page.keyboard.press('Escape');
    });
    await step('department logins', async () => {
      await open(page, '/admin/portal_users.php?show=all', 'department logins', 'Department logins');
      await callout(page, [{ selector: await tag(page, page.locator('button', { hasText: 'New Department Login' }), 'nd'), n: 1 }, { selector: await tag(page, page.locator('a', { hasText: 'Include other portal logins' }), 'io'), n: 2 }, { selector: 'table', n: 3 }]);
      await shot(page, 'portal/47-department-logins');
      await clearCallouts(page);
    });
    await step('identity provider', async () => {
      await open(page, '/admin/identity_provider.php', 'idp', 'Department Portal SSO');
      await shot(page, 'portal/48-identity-provider');
    });
    await step('hr queue', async () => {
      await open(page, '/agent/hr_requests.php', 'hr queue', 'HR requests');
      await callout(page, [{ selector: '.btn-group[aria-label=Status]', n: 1 }, { selector: '.card.mb-3', n: 2 }]);
      await shot(page, 'portal/30-hr-requests-queue', { fullPage: true });
      await clearCallouts(page);
    });
  });
  if (failures) { console.error(`${failures} step(s) failed`); process.exit(1); }
})();
