// Screenshots for the Service Desk guide pages (10-tickets-list-and-views.md, 11-working-a-ticket.md,
// 12-recurring-requests-catalog-and-approvals.md, 13-problems-changes-and-csat.md).
// Read-only: it opens pages and pop-ups, types illustrative text, and never presses a save button
// (the only writes are the browser-side "hide the views rail" preference and typed text that is cancelled).
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/service-desk.cjs
//   GUIDE_CLEAN=1 ...            call-out-free copies into images-clean/
//   SD_ONLY=10,12 ...            only some pages (10, 11, 12, 13)
//
// Needs the data from seed/30-service-desk.sql, 31-service-desk-views-and-forms.sql and 32-service-catalog.php.
// Tickets are found by subject (their numbers depend on what else was seeded), so no ticket id is hard-coded.
const { launch, login, goto, shot, callout, clearCallouts, settle, BASE, OUT } = require('../lib.cjs');
const fs = require('fs');
const path = require('path');

// Sign-in is throttled when many people shoot against one demo, so a saved session (SD_AUTH_DIR) is reused when there is one.
const AUTH_DIR = process.env.SD_AUTH_DIR || '';
async function launchAs(who, size) {
  const l = await launch(size);
  if (!AUTH_DIR) { await login(l.page, who); return l; }
  const file = path.join(AUTH_DIR, `${who}.json`);
  if (fs.existsSync(file)) {
    const ctx = await l.browser.newContext({ viewport: { width: (size && size.width) || 1440, height: (size && size.height) || 900 }, deviceScaleFactor: 1, colorScheme: 'light', storageState: file });
    const pg = await ctx.newPage();
    pg.setDefaultTimeout(20000);
    await pg.goto(`${BASE}/agent/tickets.php`, { waitUntil: 'domcontentloaded' });
    if (!/login\.php/.test(pg.url())) return { browser: l.browser, context: ctx, page: pg };
    await ctx.close();
  }
  await login(l.page, who);
  if (/login\.php/.test(l.page.url())) throw new Error(`sign-in of ${who} failed (throttled? wait a few minutes)`);
  fs.mkdirSync(AUTH_DIR, { recursive: true });
  await l.context.storageState({ path: file });
  return l;
}

const G = 'service-desk';
const ONLY = (process.env.SD_ONLY || '10,11,12,13').split(',').map((s) => s.trim());
const problems = [];

function fail(msg) { problems.push(msg); console.error('PROBLEM:', msg); }

// Every page must render without a PHP error or an empty state where data is expected.
async function check(page, what, { expectSelector } = {}) {
  const text = await page.evaluate(() => document.body.innerText || '');
  if (/(Fatal error|Warning:|Notice:|Parse error|Uncaught|Stack trace|undefined index|Undefined)/i.test(text)) fail(`${what}: PHP error text on page`);
  if (expectSelector && !(await page.locator(expectSelector).count())) fail(`${what}: expected ${expectSelector}`);
}

// Find a ticket's URL by searching the list for its subject (exact link-text match).
async function ticketUrl(page, subject) {
  await goto(page, `/agent/tickets.php?status=All&q=${encodeURIComponent(subject)}`);
  const href = await page.evaluate((s) => {
    const a = Array.from(document.querySelectorAll('#bulkActions a[href^="ticket.php?ticket_id="]')).find((x) => x.textContent.trim() === s);
    return a ? a.getAttribute('href') : null;
  }, subject);
  if (!href) { fail(`ticket not found: ${subject}`); return null; }
  return `/agent/${href.replace(/&client_id=\d+/, '')}`;
}

async function openModal(page, trigger, { wait = 900 } = {}) {
  await page.locator(trigger).first().click();
  await page.waitForSelector('.modal.show .modal-content', { timeout: 15000 });
  await page.waitForTimeout(wait);
}

async function closeModal(page) {
  await page.evaluate(() => {
    document.querySelectorAll('.modal.show').forEach((m) => {
      const inst = window.bootstrap && window.bootstrap.Modal.getInstance(m);
      if (inst) inst.hide();
    });
  });
  await page.waitForTimeout(500);
  await page.evaluate(() => document.querySelectorAll('.modal-backdrop').forEach((b) => b.remove()));
}

// Close any open drop-down menu without clicking anything on the page.
async function dismiss(page) {
  await page.keyboard.press('Escape');
  await page.evaluate(() => {
    // never touch the sidebar's own groups (they use the same classes)
    document.querySelectorAll('.dropdown-menu.show, .dropdown-toggle.show').forEach((e) => { if (!e.closest('aside')) e.classList.remove('show'); });
    if (document.activeElement && document.activeElement.blur) document.activeElement.blur();
  });
  await page.waitForTimeout(200);
}

// Keep the Ticket Views rail open (the app hides it by default on windows narrower than 1700 px).
async function railPref(page, hidden) {
  await page.evaluate((h) => { try { localStorage.setItem('ticketRailHidden', h ? '1' : '0'); } catch (e) {} }, hidden);
}

// A picture of just part of the window.
async function shotClip(page, rel, clip) {
  const file = path.join(OUT, `${rel}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  await page.mouse.move(2, 2);
  await settle(page, 300);
  await page.screenshot({ path: file, clip });
  console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..'), file));
}

// A picture of the side cards of a ticket whose headings start with the given words (they sit one under another).
async function shotCards(page, rel, labels, pad = 8) {
  await page.evaluate(() => window.scrollTo(0, 0));
  const box = await page.evaluate((labels) => {
    const cards = Array.from(document.querySelectorAll('.ticket-sidebar .card, .ticket-sidebar > div > .card'));
    const rects = [];
    labels.forEach((l) => {
      const c = cards.find((x) => (x.innerText || '').trim().toLowerCase().startsWith(l.toLowerCase()));
      if (c) { const r = c.getBoundingClientRect(); rects.push({ x: r.left + window.scrollX, y: r.top + window.scrollY, r: r.right + window.scrollX, b: r.bottom + window.scrollY }); }
    });
    if (!rects.length) return null;
    return { x: Math.min(...rects.map((r) => r.x)), y: Math.min(...rects.map((r) => r.y)), r: Math.max(...rects.map((r) => r.r)), b: Math.max(...rects.map((r) => r.b)) };
  }, labels);
  if (!box) { fail(`cards not found: ${labels.join(', ')}`); return; }
  const file = path.join(OUT, `${rel}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  await page.mouse.move(2, 2);
  await settle(page, 300);
  await page.screenshot({ path: file, fullPage: true, clip: { x: Math.max(0, box.x - pad), y: Math.max(0, box.y - pad), width: box.r - box.x + pad * 2, height: box.b - box.y + pad * 2 } });
  console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..'), file));
}

async function openCard(page, id) {
  const t = page.locator(`h5[data-bs-target="#sidebarBody-${id}"]`);
  if (await t.count()) { await t.click(); }
}

(async () => {
  const { browser, page } = await launchAs('admin');
  await goto(page, '/agent/tickets.php?status=Open');
  await railPref(page, false);

  // ================================================================== 10 - the ticket list and its views
  if (ONLY.includes('10')) {
    // 01 - where to find it: the Service Desk group of the sidebar
    await goto(page, '/agent/tickets.php?status=Open');
    await check(page, 'tickets', { expectSelector: '#bulkActions' });
    await shot(page, `${G}/01-sidebar-service-desk`, { selector: 'aside.navbar-vertical' });

    // 02 - list tour (wide window: every column fits next to the Ticket Views rail)
    await page.setViewportSize({ width: 1800, height: 1000 });
    await goto(page, '/agent/tickets.php?status=Open');
    const hwHref = await page.locator('#ticketViewsRail a', { hasText: 'Hardware' }).first().getAttribute('href');
    await goto(page, `/agent/tickets.php${hwHref}`);
    await check(page, 'tickets list', { expectSelector: '.ticket-group-header' });
    await callout(page, [
      { selector: '.ticket-stat-row', n: 1 },
      { selector: '#ticketViewsRail .card', n: 2 },
      { selector: '.ticket-filter-bar .filter-toolbar', n: 3 },
      { selector: '.tf-chips', n: 4 },
      { selector: 'button[data-modal-url*="ticket_add_v2"]', n: 5, side: 'tr' },
      { selector: '#ticketFilterToggle', n: 6, side: 'tr' },
      { selector: '#ticketRailToggle', n: 7, side: 'tr' },
      { selector: '#bulkActions table thead', n: 8 },
    ]);
    await shot(page, `${G}/02-ticket-list-tour`);
    await clearCallouts(page);

    // 03 - the multi-select filter menus: Assigned to
    await page.click('#tvp_assigned_btn, button[id$="assigned_btn"]');
    await page.waitForTimeout(500);
    await shotClip(page, `${G}/03-filter-assigned-menu`, { x: 256, y: 150, width: 1544, height: 460 });
    await dismiss(page);

    // 04 - the Status menu (Open / Closed / both, or specific statuses)
    await page.click('#tvp_status_btn');
    await page.waitForTimeout(500);
    await shotClip(page, `${G}/04-filter-status-menu`, { x: 256, y: 150, width: 1544, height: 520 });
    await dismiss(page);

    // 05 - the date range picker and the Date field (More filters open so the Date field is on screen)
    await page.click('button[data-bs-target="#advancedFilter"]');
    await page.waitForTimeout(600);
    await page.click('#ticketDateRange-btn');
    await page.waitForTimeout(700);
    await page.evaluate(() => document.querySelectorAll('#ticketDateRange-panel, #ticketDateRange-panel *').forEach((el) => { el.scrollTop = 0; }));
    await callout(page, [{ selector: '#ticketDateRange-btn', n: 1 }, { selector: '.col-auto:has(select[name=datefield]) .ts-wrapper', n: 2 }]);
    await shotClip(page, `${G}/05-date-range-picker`, { x: 256, y: 230, width: 1544, height: 520 });
    await clearCallouts(page);
    await dismiss(page);
    await page.mouse.click(5, 5);

    // 06 - More filters (still open)
    await shot(page, `${G}/06-more-filters`, { selector: 'form.ticket-filter-bar' });
    await page.click('button[data-bs-target="#advancedFilter"]');
    await page.waitForTimeout(400);

    // 07 - quick change from the list: the status pill menu
    await page.locator('#bulkActions .tkt-pill-badge.dropdown-toggle', { hasText: /^\s*(Open|New)\s*$/ }).first().scrollIntoViewIfNeeded();
    await page.locator('#bulkActions .tkt-pill-badge.dropdown-toggle', { hasText: /^\s*(Open|New)\s*$/ }).first().click();
    await page.waitForTimeout(500);
    await shot(page, `${G}/07-ticket-list-status-menu`);
    await page.keyboard.press('Escape');
    await dismiss(page);

    // 59 - the category quick-set menu with the category colours
    {
      await goto(page, '/agent/tickets.php?status=Open&category[]=' + (await page.evaluate(() => { const c = document.querySelector('#bulkActions .quick-cat-item[data-cat-id]:not([data-cat-id="0"])'); return c ? c.getAttribute('data-cat-id') : ''; })));
      const catPill = page.locator('#bulkActions .tkt-pill-badge.tk-dot.dropdown-toggle', { hasNotText: 'Uncategorized' }).first();
      await catPill.scrollIntoViewIfNeeded();
      await catPill.click();
      await page.waitForTimeout(600);
      const box = await page.evaluate(() => {
        const m = Array.from(document.querySelectorAll('.dropdown-menu.show')).find((x) => /set category/i.test(x.innerText));
        if (!m) return null;
        const r = m.getBoundingClientRect();
        return { x: Math.max(0, r.left - 330), y: Math.max(0, r.top - 90), w: r.width + 660, h: r.height + 110 };
      });
      if (box) await shotClip(page, `${G}/59-ticket-list-category-menu`, { x: box.x, y: box.y, width: Math.min(box.w, 1800 - box.x), height: Math.min(box.h, 1000 - box.y) });
      else fail('category menu did not open');
      await page.keyboard.press('Escape');
      await dismiss(page);
    }

    // 08 - bulk actions
    await page.evaluate(() => window.scrollTo(0, 0));
    const boxes = page.locator('#bulkActions input.bulk-select');
    await boxes.nth(0).check();
    await boxes.nth(1).check();
    await page.waitForTimeout(400);
    await page.click('#bulkActionButton button.dropdown-toggle');
    await page.waitForTimeout(500);
    await shot(page, `${G}/08-ticket-list-bulk-actions`);
    await page.keyboard.press('Escape');
    await boxes.nth(0).uncheck();
    await boxes.nth(1).uncheck();
    await dismiss(page);

    // 09 - kanban board
    await page.setViewportSize({ width: 1440, height: 900 });
    await railPref(page, true);
    await goto(page, '/agent/tickets.php?view=kanban&status=Open');
    await check(page, 'kanban', { expectSelector: '#kanban-board' });
    await shot(page, `${G}/09-ticket-kanban`);

    await railPref(page, false);

    // 10..11 - New Ticket form: Details (with the similar-ticket hint) and Asset & vendor
    await goto(page, '/agent/tickets.php?status=Open');
    await openModal(page, 'button[data-modal-url*="ticket_add_v2"]', { wait: 1500 });
    await page.evaluate(() => {
      const sel = document.getElementById('changeClientSelect');
      const opt = Array.from(sel.options).find((o) => /Finance/.test(o.text));
      if (opt && sel.tomselect) sel.tomselect.setValue(opt.value);
    });
    await page.waitForTimeout(1500);
    await page.fill('#subjectInput', 'Finance floor printer offline again');
    await page.waitForTimeout(1800);
    await callout(page, [
      { selector: '.modal.show .input-group:has(#changeClientSelect)', n: 1 },
      { selector: '#similarTickets', n: 2 },
      { selector: '#subjectInput', n: 3 },
    ]);
    await shot(page, `${G}/10-new-ticket-details`, { selector: '.modal.show .modal-content' });
    await clearCallouts(page);
    await page.click('.modal.show a[href="#pills-add-relationships"]');
    await page.waitForTimeout(600);
    await shot(page, `${G}/11-new-ticket-asset-vendor`, { selector: '.modal.show .modal-content' });
    await closeModal(page);

    // 60..61 - the arrow beside New Ticket and New from workflow
    await page.evaluate(() => window.scrollTo(0, 0));
    await goto(page, '/agent/tickets.php?status=Open');
    await page.click('button.dropdown-toggle-split[title="More ways to create tickets"]');
    await page.waitForTimeout(500);
    await shotClip(page, `${G}/60-new-ticket-menu`, { x: 1000, y: 150, width: 800, height: 250 });
    await page.locator('a[data-modal-url*="ticket_from_workflow"]').click();
    await page.waitForSelector('.modal.show .modal-content', { timeout: 15000 });
    await page.waitForTimeout(1200);
    await page.evaluate(() => {
      const sel = document.querySelector('.modal.show select[name=contact_id]');
      if (sel && sel.tomselect) { const o = Object.values(sel.tomselect.options).find((x) => /Maya Singh/.test(x.text || '')); if (o) sel.tomselect.setValue(o.value); }
      else if (sel) { const o = Array.from(sel.options).find((x) => /Maya Singh/.test(x.text)); if (o) sel.value = o.value; }
      const t = document.querySelector('.modal.show select[name=workflow_template_id]');
      if (t && t.tomselect) { const o = Object.values(t.tomselect.options).find((x) => /New Employee Onboarding/.test(x.text || '')); if (o) t.tomselect.setValue(o.value); }
      else if (t) { const o = Array.from(t.options).find((x) => /New Employee Onboarding/.test(x.text)); if (o) { t.value = o.value; t.dispatchEvent(new Event('change', { bubbles: true })); } }
    });
    await page.waitForTimeout(800);
    await shot(page, `${G}/61-new-from-workflow`, { selector: '.modal.show .modal-content' });
    await closeModal(page);

    // 12 - save a view
    await goto(page, '/agent/tickets.php?status=Open&priority[]=High');
    await openModal(page, 'button[data-modal-url*="ticket_saved_view_add"]');
    await page.fill('.modal.show input[name=name]', 'High priority, open');
    await shot(page, `${G}/12-save-view-modal`, { selector: '.modal.show .modal-content' });
    await closeModal(page);

    // 13 - department workspace list
    await goto(page, '/agent/clients.php?q=Finance');
    const financeId = await page.evaluate(() => {
      const a = Array.from(document.querySelectorAll('a[href*="client_id="]')).find((x) => /Finance/.test(x.textContent));
      const m = a && a.getAttribute('href').match(/client_id=(\d+)/);
      return m ? m[1] : null;
    });
    if (financeId) {
      await page.setViewportSize({ width: 1600, height: 1000 });
      await goto(page, `/agent/tickets.php?client_id=${financeId}&status=Open`);
      await check(page, 'department tickets', { expectSelector: '#bulkActions' });
      await shot(page, `${G}/13-department-ticket-list`);
      await page.setViewportSize({ width: 1440, height: 900 });
    } else fail('Finance department id not found');

    // 14..16 - Requests (email from senders the app does not know)
    await page.setViewportSize({ width: 1700, height: 1000 });
    await goto(page, '/agent/mail_requests.php');
    await check(page, 'requests', { expectSelector: 'table tbody tr' });
    // A row stamped in the future (another chapter's seed, written before daylight-saving time ended) would read "in 40 minutes": leave it out of the picture.
    await page.evaluate(() => document.querySelectorAll('table tbody tr').forEach((tr) => { if (/^\s*in \d+/.test((tr.children[3] || {}).innerText || '')) tr.remove(); }));
    await callout(page, [
      { selector: 'table tbody tr:nth-child(1) td:nth-child(2)', n: 1 },
      { selector: 'table tbody tr:nth-child(1) a[data-modal-url*="mail_request_view"], table tbody tr:nth-child(1) .btn-secondary', n: 2 },
      { selector: 'table tbody tr:nth-child(1) a[data-modal-url*="mail_request_convert"], table tbody tr:nth-child(1) .btn-primary', n: 3 },
    ]);
    await shot(page, `${G}/14-requests-list`);
    await clearCallouts(page);
    await openModal(page, 'table tbody tr:nth-child(1) a[data-modal-url*="mail_request_view"]');
    await shot(page, `${G}/15-request-view`, { selector: '.modal.show .modal-content' });
    await closeModal(page);
    await openModal(page, 'table tbody tr:nth-child(1) a[data-modal-url*="mail_request_convert"]');
    await shot(page, `${G}/16-request-convert`, { selector: '.modal.show .modal-content' });
    await closeModal(page);
    await page.setViewportSize({ width: 1440, height: 900 });

    // 03b - the default view for Priya: the banner and the star (a different login)
    {
      const tech = await launchAs('tech', { width: 1800, height: 1000 });
      await goto(tech.page, '/agent/tickets.php');
      await railPref(tech.page, false);
      await goto(tech.page, '/agent/tickets.php');
      await check(tech.page, 'default view', { expectSelector: '.tv-default-banner' });
      await callout(tech.page, [
        { selector: '.tv-default-banner', n: 1 },
        { selector: '.ticket-saved-views .saved-view-star.is-default', n: 2, side: 'tr' },
        { selector: '.btn-add-view', n: 3, side: 'tr' },
      ]);
      await shot(tech.page, `${G}/17-default-view-banner`);
      await clearCallouts(tech.page);
      await tech.browser.close();
    }
  }

  // ================================================================== 11 - working a ticket
  if (ONLY.includes('11')) {
    await page.setViewportSize({ width: 1440, height: 1000 });
    const laptop = await ticketUrl(page, 'Laptop will not boot after Windows update');
    if (laptop) {
      await goto(page, laptop);
      await check(page, 'ticket page', { expectSelector: '#ticketReplyForm' });
      // 18 - tour
      await callout(page, [
        { selector: '#ticketStatusPill', n: 1 },
        { selector: '#ticket_close', n: 2 },
        { selector: '#newItemDropdown', n: 3 },
        { selector: '#dropdownMenuButton', n: 4, side: 'tr' },
        { selector: '#quickAssignSelect', n: 5 },
        { selector: '.sla-meter', n: 6 },
        { selector: '#ticketReplyForm .btn-group.js-btn-group-toggle', n: 7 },
        { selector: '.time-entry-card', n: 8, side: 'tr' },
        { selector: '#commentTabs', n: 9 },
      ]);
      await shot(page, `${G}/18-ticket-page-tour`);
      await clearCallouts(page);

      // 19 - the status pill: Resolved and Closed ask for a second click (armed, not confirmed)
      await page.click('#ticketStatusPill');
      await page.waitForTimeout(400);
      await page.click('.ticket-status-set[data-status-id="4"]');
      await page.waitForTimeout(400);
      await shotClip(page, `${G}/19-status-pill-menu`, { x: 256, y: 90, width: 700, height: 440 });
      await page.keyboard.press('Escape');
      await dismiss(page);
      await goto(page, laptop);

      // 20 - reply composer with the canned response list
      await page.click('#cannedResponseDropdown');
      await page.waitForTimeout(400);
      await callout(page, [
        { selector: '#ticketReplyForm .btn-group.js-btn-group-toggle', n: 1 },
        { selector: '#cannedResponseDropdown', n: 2 },
        { selector: '#ticket-reply-editor + .tox, .tox-tinymce', n: 3 },
        { selector: '#ticket_add_reply', n: 4 },
      ]);
      await shotClip(page, `${G}/20-reply-composer-canned`, { x: 256, y: 330, width: 900, height: 460 });
      await clearCallouts(page);
      await page.keyboard.press('Escape');
      await dismiss(page);

      // 21 - Submit & set status menu
      await page.click('#ticketReplyForm button.dropdown-toggle-split');
      await page.waitForTimeout(400);
      await shotClip(page, `${G}/21-reply-status-menu`, { x: 256, y: 400, width: 900, height: 420 });
      await page.keyboard.press('Escape');
      await dismiss(page);

      // 22 - the ticket's action menu
      await page.click('#dropdownMenuButton');
      await page.waitForTimeout(400);
      await shotClip(page, `${G}/22-ticket-action-menu`, { x: 700, y: 80, width: 740, height: 420 });
      await page.keyboard.press('Escape');
      await dismiss(page);

      // 23 - the whole thread, one entry of each kind
      await shot(page, `${G}/23-ticket-full-page`, { fullPage: true });
    }

    // 24..26 - tasks (one needs approval), contact, time log, live chat, activity: the CAD ticket
    const cad = await ticketUrl(page, 'CAD workstation crashes when opening large assemblies');
    if (cad) {
      await goto(page, cad);
      await shotCards(page, `${G}/24-ticket-tasks-contact-cards`, ['Tasks', 'Contact']);
      for (const id of ['liveChat', 'timeEntryLog', 'activitySummary']) await openCard(page, id);
      await page.waitForTimeout(800);
      await shotCards(page, `${G}/26-ticket-log-chat-activity-cards`, ['Time Entry Log', 'Live Chat', 'Activity Summary']);
      // the Add approvers pop-up of the first task
      await page.evaluate(() => { const a = document.querySelector('a[data-modal-url*="ticket_task_approver_add"]'); if (a) a.click(); });
      try {
        await page.waitForSelector('.modal.show .modal-content', { timeout: 8000 });
        await page.waitForTimeout(800);
        await page.selectOption('.modal.show #approval_scope', 'internal');
        await page.waitForTimeout(500);
        await shot(page, `${G}/25-task-approver-modal`, { selector: '.modal.show .modal-content' });
        // 62 - a Department sign-off: the list of people it reaches and the confirmation (nothing is saved)
        const hasDept = await page.evaluate(() => !!document.querySelector('.modal.show #approval_scope option[value=client]'));
        if (hasDept) {
          await page.selectOption('.modal.show #approval_scope', 'client');
          await page.waitForTimeout(500);
          await page.evaluate(() => { const t = document.querySelector('.modal.show #approval_type'); if (t && t.options.length > 1) { t.selectedIndex = 1; t.dispatchEvent(new Event('change', { bubbles: true })); } });
          await page.waitForTimeout(700);
          // the list of people is a wide table: use the large pop-up width so nothing is cut off in the picture
          await page.evaluate(() => { const d = document.querySelector('.modal.show .modal-dialog'); if (d) d.classList.add('modal-lg'); });
          // the long red "not vetted" notes are drawn on one line and cut off by the table: let them wrap for the picture
          await page.evaluate(() => { const st = document.createElement('style'); st.textContent = '.ap-review .badge { white-space: normal !important; text-align: left; border-radius: 6px !important; padding: 6px 8px !important; display: block; font-weight: 500; }'; document.head.appendChild(st); });
          await page.waitForTimeout(400);
          await shot(page, `${G}/62-task-approver-department`, { selector: '.modal.show .modal-content' });
        } else fail('Department approval scope not offered');
        await closeModal(page);
      } catch (e) { fail('task approver modal did not open'); }
    }

    // 27..29 - appointments, technicians, watchers, worksheets (scanner visit); the add-worksheet pop-up
    const scanner = await ticketUrl(page, 'Handheld scanner will not sync to the inventory system');
    if (scanner) {
      await goto(page, scanner);
      for (const id of ['worksheets', 'appointments', 'technicians', 'watchers']) await openCard(page, id);
      await page.waitForTimeout(800);
      await shotCards(page, `${G}/27-ticket-appointments-technicians-cards`, ['Watchers', 'Appointments', 'Technicians']);
      await openModal(page, 'a[data-modal-url*="ticket_worksheet_add"]');
      await page.evaluate(() => { const s = document.querySelector('.modal.show select[name=worksheet_template_id]'); if (s) { if (s.tomselect) s.tomselect.setValue(s.options[1] && s.options[1].value); else s.selectedIndex = 1; } });
      await page.check('.modal.show #isOuttake').catch(() => {});
      await shot(page, `${G}/28-worksheet-add-modal`, { selector: '.modal.show .modal-content' });
      await closeModal(page);
    }
    if (cad) {
      await goto(page, cad);
      const wsId = await page.evaluate(() => { const e = document.querySelector('[id^="ws_body_"]'); return e ? e.id.replace('ws_body_', '') : null; });
      const tId = (cad.match(/ticket_id=(\d+)/) || [])[1];
      if (wsId) {
        await goto(page, `/agent/worksheet.php?worksheet_id=${wsId}&ticket_id=${tId}`);
        await check(page, 'worksheet');
        await callout(page, [{ selector: 'a[href*="worksheet_sign.php"]', n: 1 }, { selector: '#worksheetForm', n: 2 }, { selector: 'button[name=complete_worksheet]', n: 3 }]);
        await shot(page, `${G}/29-worksheet-fill-in`, { fullPage: true });
        await clearCallouts(page);
      } else fail('no worksheet on the CAD ticket');
    }

    // 31..33 - outtake form awaiting a signature
    const label = await ticketUrl(page, 'Label printer prints blank labels');
    if (label) {
      await goto(page, label);
      await page.waitForTimeout(500);
      await callout(page, [{ selector: '.js-create-outtake', n: 1 }, { selector: '.js-sign-outtake', n: 2 }, { selector: 'a[href*="outtake_form.php"]', n: 3 }]);
      await shotCards(page, `${G}/30-outtake-on-ticket`, ['Attachments']);
      await clearCallouts(page);
      const otHref = await page.evaluate(() => { const a = document.querySelector('a[href*="outtake_form.php"]'); return a ? a.getAttribute('href') : null; });
      if (otHref) {
        await goto(page, `/agent/${otHref}`);
        await check(page, 'outtake form');
        await callout(page, [{ selector: '.alert-warning', n: 1 }, { selector: 'button[name=send_outtake_email], .js-copy-outtake-link', n: 2 }, { selector: '.js-sign-outtake', n: 3 }, { selector: 'textarea[name=outtake_tech_notes]', n: 4 }]);
        await shot(page, `${G}/31-outtake-form-page`);
        await clearCallouts(page);
        await page.locator('.js-sign-outtake').first().click();
        try {
          await page.waitForSelector('.modal.show #outtake_sig_canvas', { timeout: 10000 });
          await page.waitForTimeout(900);
          // draw a short stroke so the pad is not empty (nothing is saved: the pop-up is cancelled)
          const box = await page.locator('.modal.show #outtake_sig_canvas').boundingBox();
          if (box) {
            await page.mouse.move(box.x + 30, box.y + 80); await page.mouse.down();
            for (let i = 0; i < 12; i++) await page.mouse.move(box.x + 30 + i * 18, box.y + 50 + (i % 2) * 40, { steps: 3 });
            await page.mouse.up();
          }
          await shot(page, `${G}/32-outtake-sign-modal`, { selector: '.modal.show .modal-content' });
          // closing the pop-up reloads the page (the app does that after a signing attempt): ride it out
          await closeModal(page).catch(() => {});
          await page.waitForLoadState('domcontentloaded').catch(() => {});
          await page.waitForTimeout(800);
        } catch (e) { fail('outtake sign pop-up: ' + String(e.message).split('\n')[0]); }
      }
    }

    // 32 - an SLA clock that is paused (On Hold) and the other SLA states
    const printer = await ticketUrl(page, 'Finance floor printer shows Offline for everyone');
    if (printer) {
      await goto(page, printer);
      await callout(page, [{ selector: '.ticket-header-compact div.mb-2.border-top', n: 1 }, { selector: '#ticketStatusPill', n: 2 }]);
      await shotClip(page, `${G}/33-sla-paused`, { x: 256, y: 60, width: 1184, height: 330 });
      await clearCallouts(page);
      // 33 - merge pop-up
      await page.click('#dropdownMenuButton');
      await page.locator('a[data-modal-url*="ticket_merge.php"]').click();
      await page.waitForSelector('.modal.show .modal-content');
      await page.waitForTimeout(900);
      await shot(page, `${G}/34-ticket-merge-modal`, { selector: '.modal.show .modal-content' });
      await closeModal(page);
    }

    // 34 - a closed ticket: Reopen, Schedule Reopen, the rating in the Activity Summary
    const closed = await ticketUrl(page, 'Password reset - locked out after the long weekend');
    if (closed) {
      await goto(page, closed);
      await openCard(page, 'activitySummary');
      await page.waitForTimeout(700);
      await callout(page, [
        { selector: 'a[href*="reopen_ticket"]', n: 1 },
        { selector: 'a[data-modal-url*="ticket_schedule_reopen"]', n: 2 },
        { selector: '#sidebarBody-activitySummary', n: 3 },
      ]);
      await shot(page, `${G}/35-closed-ticket`, { fullPage: true });
      await clearCallouts(page);
      // 35 - what the person sees from the link in the e-mail (no sign-in)
      const id = (closed.match(/ticket_id=(\d+)/) || [])[1];
      const key = require('crypto').createHash('md5').update('sd-url-key-Password reset - locked out after the long weekend').digest('hex');
      await goto(page, `/guest/guest_view_ticket.php?ticket_id=${id}&url_key=${key}`);
      await check(page, 'guest view');
      await shot(page, `${G}/36-guest-ticket-view`);
    }
  }

  // ================================================================== 12 - recurring tickets, the request catalog, approvals, HR requests
  if (ONLY.includes('12')) {
    await page.setViewportSize({ width: 1440, height: 900 });
    // 37..39 - recurring tickets
    await goto(page, '/agent/recurring_tickets.php');
    await check(page, 'recurring', { expectSelector: 'table tbody tr' });
    await callout(page, [
      { selector: 'button[data-modal-url*="recurring_ticket_add"]', n: 1, side: 'tr' },
      { selector: 'table thead th:nth-child(2)', n: 2 },
      { selector: 'table tbody tr:first-child td:nth-child(2) .badge, table tbody tr:first-child td:nth-child(2)', n: 3 },
      { selector: 'table thead th:nth-child(6)', n: 4 },
      { selector: 'table tbody tr:first-child button[data-bs-toggle="dropdown"]', n: 5, side: 'tr' },
    ]);
    await shot(page, `${G}/37-recurring-tickets-list`);
    await clearCallouts(page);
    await page.click('table tbody tr:first-child button[data-bs-toggle="dropdown"]');
    await page.waitForTimeout(400);
    await shot(page, `${G}/38-recurring-row-menu`);
    await page.keyboard.press('Escape');
    await dismiss(page);
    await openModal(page, 'table tbody tr:first-child td:nth-child(3) a', { wait: 1500 });
    await page.click('.modal.show a[href="#pills-edit-schedule"]');
    await page.waitForTimeout(500);
    await shot(page, `${G}/39-recurring-edit-schedule`, { selector: '.modal.show .modal-content' });
    await closeModal(page);

    // 40 - Request service: category tiles, approval and risk badges
    await goto(page, '/agent/service_catalog.php');
    await check(page, 'service catalog', { expectSelector: '.service-catalog-tile' });
    await callout(page, [
      { selector: '#catalogCategoryTiles', n: 1 },
      { selector: '.service-catalog-tile:has(.badge.text-bg-warning)', n: 2 },
      { selector: '.card-header .btn-secondary', n: 3, side: 'tr' },
      { selector: '.card-body > div.mb-3', n: 4 },
    ]);
    await shot(page, `${G}/40-request-something`);
    await clearCallouts(page);
    // 41 - one tile opens the New Ticket form with the item's questions (Table question, conditional question)
    await page.setViewportSize({ width: 1440, height: 1500 });
    await page.locator('.service-catalog-tile', { hasText: 'Order a laptop or workstation' }).first().click();
    await page.waitForSelector('.modal.show .modal-content', { timeout: 15000 });
    await page.waitForTimeout(1800);
    await page.evaluate(() => {
      const sel = document.getElementById('changeClientSelect');
      const opt = Array.from(sel.options).find((o) => /Engineering/.test(o.text));
      if (opt && sel.tomselect) sel.tomselect.setValue(opt.value);
    });
    await page.waitForTimeout(1200);
    await page.evaluate(() => {
      const sel = document.querySelector('.modal.show select[name="catalog_field[device_type]"], .modal.show select[name*="device_type"]');
      if (sel) { sel.value = 'CAD workstation'; sel.dispatchEvent(new Event('change', { bubbles: true })); if (sel.tomselect) sel.tomselect.setValue('CAD workstation'); }
    });
    await page.waitForTimeout(700);
    await shot(page, `${G}/41-request-form-with-questions`, { selector: '.modal.show .modal-content' });
    await closeModal(page);
    await page.setViewportSize({ width: 1440, height: 900 });

    // 42 - a held request ticket: the request block with answers, risk and the approval trail
    const held = await ticketUrl(page, 'Equipment order: CAD workstation for Maya Singh');
    if (held) {
      await goto(page, held);
      await check(page, 'request ticket');
      await page.setViewportSize({ width: 1440, height: 1250 });
      await goto(page, held);
      await shot(page, `${G}/42-request-ticket-approval-trail`);
      await page.setViewportSize({ width: 1440, height: 900 });
    }

    // 43 - the Approvals inbox as Priya: waiting for me, and her out-of-office delegate
    {
      const tech = await launchAs('tech', { width: 1440, height: 1100 });
      await goto(tech.page, '/agent/service_catalog_approvals.php');
      await check(tech.page, 'approvals (agent)', { expectSelector: '#catalogDelegation' });
      await callout(tech.page, [
        { selector: '#catalogDelegation', n: 1 },
        { selector: 'form:has(button[name=decide_service_catalog_request]) .badge, .card-body .badge', n: 2 },
        { selector: 'input[name=comment]', n: 3 },
        { selector: 'button[value=approve]', n: 4 },
        { selector: 'button[value=reject]', n: 5, side: 'tr' },
      ]);
      await shot(tech.page, `${G}/43-approvals-inbox-agent`);
      await clearCallouts(tech.page);
      await tech.browser.close();
    }
    // 44 - the Approvals inbox as the administrator: also every other pending request (override)
    await page.setViewportSize({ width: 1440, height: 1400 });
    await goto(page, '/agent/service_catalog_approvals.php');
    await check(page, 'approvals (admin)', { expectSelector: '#catalogDelegation' });
    await shot(page, `${G}/44-approvals-inbox-admin-override`, { fullPage: false });
    await page.setViewportSize({ width: 1440, height: 900 });

    // 45..46 - Administration > Service Catalog and one item's pop-up
    await goto(page, '/admin/service_catalog.php');
    await check(page, 'admin catalog', { expectSelector: 'table tbody tr' });
    await page.setViewportSize({ width: 1700, height: 1100 });
    await goto(page, '/admin/service_catalog.php');
    await callout(page, [
      { selector: '#catalogCategoryList', n: 1 },
      { selector: '#catalog_approval_cron', n: 2 },
      { selector: 'button[data-modal-url*="service_catalog_item_add"]', n: 3, side: 'tr' },
      { selector: 'table tbody tr:has(.badge.text-bg-warning)', n: 4 },
    ]);
    await shot(page, `${G}/45-admin-service-catalog`);
    await clearCallouts(page);
    // The item pop-up is a fixed 720 px wide, so its two wide tables are cramped on screen: show the top (name, tile group, ticket
    // category, priority) and the Approval + Risk rules part, which read well, and describe the rest in the text.
    await page.setViewportSize({ width: 1440, height: 3400 });
    await openModal(page, 'a[data-modal-url*="service_catalog_item_edit"]:has-text("Order a laptop or workstation")', { wait: 1800 });
    const regions = await page.evaluate(() => {
      const m = document.querySelector('.modal.show .modal-content').getBoundingClientRect();
      const hs = Array.from(document.querySelectorAll('.modal.show h6'));
      const top = (re) => { const h = hs.find((x) => re.test(x.textContent.trim())); return h ? h.getBoundingClientRect().top : null; };
      return { x: m.left, y: m.top, w: m.width, form: top(/^Request form/), appr: top(/^Approval \(/) || top(/^Approval/), steps: top(/^Approval steps/), rem: top(/^Reminders/) };
    });
    if (regions.form && regions.appr && regions.steps) {
      await shotClip(page, `${G}/46-catalog-item-form-top`, { x: regions.x, y: regions.y, width: regions.w, height: regions.form - regions.y - 8 });
      await shotClip(page, `${G}/47-catalog-item-approval-and-risk`, { x: regions.x, y: regions.appr - 8, width: regions.w, height: regions.steps - regions.appr });
    } else fail('catalog item pop-up sections not found');
    await closeModal(page);
    await page.setViewportSize({ width: 1440, height: 900 });

    // 48 - HR requests (needs Departments Modify and the Employee portal HR switch)
    await goto(page, '/agent/hr_requests.php');
    await check(page, 'hr requests', { expectSelector: '.card .card-body .card' });
    await page.setViewportSize({ width: 1440, height: 1300 });
    await goto(page, '/agent/hr_requests.php');
    await callout(page, [
      { selector: '.btn-group[aria-label=Status]', n: 1, side: 'tr' },
      { selector: '.card-body .card select[name=template_id]', n: 2 },
      { selector: '.card-body .card input[name=comment]', n: 3 },
      { selector: '.card-body .card button[value=approve]', n: 4 },
      { selector: '.card-body .card button[value=reject]', n: 5, side: 'tr' },
    ]);
    await shot(page, `${G}/48-hr-requests-inbox`);
    await clearCallouts(page);
    await page.setViewportSize({ width: 1440, height: 900 });
  }

  // ================================================================== 13 - problems, changes, CSAT
  if (ONLY.includes('13')) {
    await page.setViewportSize({ width: 1440, height: 900 });
    await goto(page, '/agent/problems.php');
    await check(page, 'problems', { expectSelector: 'table tbody tr' });
    await page.evaluate(() => { const c = document.querySelectorAll('.card-body .ts-wrapper'); if (c[0]) c[0].classList.add('ug-sel1'); });
    await callout(page, [
      { selector: 'button[data-modal-url*="problem_add"]', n: 1, side: 'tr' },
      { selector: '.ug-sel1', n: 2 },
      { selector: 'table thead th:nth-child(3)', n: 3 },
      { selector: 'table thead th:nth-child(4)', n: 4 },
    ]);
    await shot(page, `${G}/49-problems-list`);
    await clearCallouts(page);
    await openModal(page, 'button[data-modal-url*="problem_add"]');
    await page.fill('.modal.show input[name=title]', 'Example: file server keeps restarting');
    await shot(page, `${G}/50-problem-new`, { selector: '.modal.show .modal-content' });
    await closeModal(page);

    await goto(page, '/agent/problems.php');
    await page.locator('table tbody a', { hasText: 'Intermittent VPN disconnects' }).first().click();
    await page.waitForLoadState('domcontentloaded');
    await settle(page);
    await check(page, 'problem details', { expectSelector: 'button[name=link_problem_ticket]' });
    await callout(page, [
      { selector: 'ol[aria-label="Problem lifecycle"]', n: 1 },
      { selector: 'form:has(button[name=set_problem_status])', n: 2 },
      { selector: 'button[name=link_problem_ticket]', n: 3 },
      { selector: 'button[name=unlink_problem_change]', n: 4 },
    ]);
    await shot(page, `${G}/51-problem-details`);
    await clearCallouts(page);

    await goto(page, '/agent/problems.php');
    await page.locator('table tbody a', { hasText: 'Weak Wi-Fi coverage' }).first().click();
    await page.waitForLoadState('domcontentloaded');
    await settle(page);
    await shot(page, `${G}/52-problem-without-change`);

    await goto(page, '/agent/changes.php');
    await check(page, 'changes', { expectSelector: 'table tbody tr' });
    await page.evaluate(() => { const c = document.querySelectorAll('.card-body .ts-wrapper'); if (c[1]) c[1].classList.add('ug-sel2'); });
    await callout(page, [
      { selector: 'button[data-modal-url*="change_add"]', n: 1, side: 'tr' },
      { selector: '.ug-sel2', n: 2 },
      { selector: 'table tbody tr:first-child td:nth-child(3)', n: 3 },
    ]);
    await shot(page, `${G}/53-changes-list`);
    await clearCallouts(page);
    await page.setViewportSize({ width: 1440, height: 1100 });
    await openModal(page, 'button[data-modal-url*="change_add"]');
    await page.fill('.modal.show input[name=title]', 'Example: move the file server to new hardware');
    await shot(page, `${G}/54-change-new`, { selector: '.modal.show .modal-content' });
    await closeModal(page);
    await page.setViewportSize({ width: 1440, height: 900 });

    await goto(page, '/agent/changes.php');
    await page.locator('table tbody a', { hasText: 'Roll out the September Windows feature update' }).first().click();
    await page.waitForLoadState('domcontentloaded');
    await settle(page);
    await check(page, 'change details (awaiting)', { expectSelector: 'button[name=set_change_status]' });
    await shot(page, `${G}/55-change-awaiting-approval`);

    await goto(page, '/agent/changes.php');
    await page.locator('table tbody a', { hasText: 'Update the edge firewall' }).first().click();
    await page.waitForLoadState('domcontentloaded');
    await settle(page);
    await check(page, 'change details', { expectSelector: 'button[name=reschedule_change]' });
    await callout(page, [
      { selector: 'ol[aria-label="Change lifecycle"]', n: 1 },
      { selector: 'button[name=set_change_status]', n: 2 },
      { selector: 'button[name=reschedule_change]', n: 3 },
    ]);
    await shot(page, `${G}/56-change-scheduled`);
    await clearCallouts(page);

    await page.setViewportSize({ width: 1440, height: 1000 });
    await goto(page, '/agent/csat.php');
    await check(page, 'csat', { expectSelector: 'table tbody tr' });
    await callout(page, [
      { selector: 'a[href*="reports/csat.php"]', n: 1, side: 'tr' },
      { selector: '.row.g-2.mb-3', n: 2 },
      { selector: 'select[name=rating]', n: 3 },
      { selector: 'a[href*="followup="]:not(.d-block)', n: 4 },
      { selector: 'table tbody tr.table-danger', n: 5, side: 'tr' },
      { selector: '.js-csat-public-toggle', n: 6 },
    ]);
    await shot(page, `${G}/57-csat-ratings`);
    await clearCallouts(page);

    // 58 - Administration > Settings > Ticketing: the CSAT switches
    await page.setViewportSize({ width: 1440, height: 1500 });
    await goto(page, '/admin/settings_ticket.php');
    await check(page, 'ticket settings');
    const csatBox = await page.evaluate(() => {
      const l = document.querySelector('#csatEnableSwitch');
      if (!l) return null;
      const card = l.closest('.card, .form-group, .row') || l.parentElement;
      return true;
    });
    if (csatBox) {
      await page.evaluate(() => { const e = document.querySelector('#csatEnableSwitch'); e.scrollIntoView({ block: 'center' }); });
      await page.waitForTimeout(500);
      await callout(page, [{ selector: '#csatEnableSwitch', n: 1 }, { selector: 'input[name=config_ticket_csat_reminder_days]', n: 2 }, { selector: 'select[name=config_ticket_csat_low_rating_threshold]', n: 3 }]);
      const r = await page.evaluate(() => { const e = document.querySelector('#csatEnableSwitch').closest('.form-group, .mb-3, div').parentElement.getBoundingClientRect(); const a = document.querySelector('#csatEnableSwitch').getBoundingClientRect(); const b = document.querySelector('select[name=config_ticket_csat_low_rating_threshold]').getBoundingClientRect(); return { top: a.top, bottom: b.bottom }; });
      await shotClip(page, `${G}/58-settings-csat`, { x: 256, y: Math.max(0, r.top - 50), width: 1184, height: r.bottom - r.top + 90 });
      await clearCallouts(page);
    } else fail('CSAT switch not found on Ticket Settings');
    await page.setViewportSize({ width: 1440, height: 900 });
  }

  await browser.close();
  if (problems.length) { console.error(`\n${problems.length} problem(s)`); process.exit(1); }
})().catch((e) => { console.error(e); process.exit(1); });
