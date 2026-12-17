// Screenshots for the "Start here" pages: 01-signing-in-and-the-app-shell.md and 02-your-account.md
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/getting-started.cjs
//   (GUIDE_CLEAN=1 for the call-out-free copies in images-clean/)
//
// Needs the demo seeds 00-core.sql, 05-getting-started.sql and 06-getting-started.php (the demo's two-step
// user Devon Hart, notifications, a top-bar link). The installer pictures come from setup-wizard.cjs.
//
// It signs in, opens pages and pop-ups and takes the pictures. It never enters a wrong password. Only
// Devon Hart's own account changes, and only in ways that do not matter to anyone else: signing in adds a
// browser to his session list (older ones from earlier runs are signed out again), "Make new recovery codes"
// replaces his fictional codes, and the dark-theme picture saves his theme and then restores it.
// Exits non-zero on a PHP error or an unexpectedly empty page.

const fs = require('fs');
const path = require('path');
const { launch, login, goto, shot, clearCallouts, settle, BASE, OUT, CLEAN } = require('../lib.cjs');

const G = 'getting-started';
const REPO = path.resolve(__dirname, '..', '..', '..', '..');

// ---------------------------------------------------------------------------------------------------
// helpers
// ---------------------------------------------------------------------------------------------------
function fail(msg) {
  throw new Error(msg);
}

// Fail loudly when a page shows a PHP problem or bounced us back to the login page.
async function assertClean(page, label, { publicPage = false } = {}) {
  if (!publicPage && /\/login\.php/.test(page.url())) fail(`${label}: redirected to the login page (${page.url()})`);
  const text = await page.locator('body').innerText();
  const bad = text.match(/(Fatal error|Parse error|Warning:|Notice:|Deprecated:|Stack trace|Uncaught \w+)/);
  if (bad) fail(`${label}: page shows a PHP problem ("${bad[1]}")`);
}

async function assertCount(page, selector, min, label) {
  const n = await page.locator(selector).count();
  if (n < min) fail(`${label}: expected at least ${min} of "${selector}", found ${n}`);
  return n;
}

// Numbered call-outs, same look as lib.callout(), with a few extras the sidebar and top bar need:
//   selector | selectors[]  the element, or the union of several elements
//   side                    corner the badge sits on: tl (default) tr bl br
//   pad                     how far the red frame stands off the element (default 3)
//   inset                   draw the frame INSIDE the element and the badge on its right (full-width rows)
//   trim { l, t, r, b }     shrink (positive) or grow (negative) the frame on one side
async function mark(page, items) {
  if (CLEAN) return;
  await page.evaluate((items) => {
    document.querySelectorAll('.ug-callout').forEach((n) => n.remove());
    const sx = window.scrollX, sy = window.scrollY;
    items.forEach((it) => {
      const sels = it.selectors || [it.selector];
      let l = Infinity, t = Infinity, r = -Infinity, b = -Infinity;
      sels.forEach((s) => {
        const el = document.querySelector(s);
        if (!el) return;
        const q = el.getBoundingClientRect();
        l = Math.min(l, q.left); t = Math.min(t, q.top); r = Math.max(r, q.right); b = Math.max(b, q.bottom);
      });
      if (!isFinite(l)) return;
      const tr = Object.assign({ l: 0, t: 0, r: 0, b: 0 }, it.trim || {});
      l += tr.l; t += tr.t; r -= tr.r; b -= tr.b;
      const pad = it.inset ? -2 : (it.pad == null ? 3 : it.pad);
      const bl = l - pad, bt = t - pad, bw = r - l + 2 * pad, bh = b - t + 2 * pad;
      const box = document.createElement('div');
      box.className = 'ug-callout';
      box.style.cssText = `position:absolute;z-index:2147483646;pointer-events:none;box-sizing:border-box;border:3px solid #e03131;border-radius:6px;left:${bl + sx}px;top:${bt + sy}px;width:${bw}px;height:${bh}px;box-shadow:0 0 0 2px rgba(255,255,255,.7)`;
      const side = it.side || 'tl';
      let bx, by;
      if (it.inset) { bx = bl + bw - 34; by = bt + (bh - 26) / 2; }
      else {
        bx = side.includes('r') ? bl + bw - 10 : bl - 12;
        by = side.includes('b') ? bt + bh - 10 : bt - 12;
      }
      const badge = document.createElement('div');
      badge.className = 'ug-callout';
      badge.textContent = String(it.n);
      badge.style.cssText = `position:absolute;z-index:2147483647;pointer-events:none;left:${bx + sx}px;top:${by + sy}px;width:26px;height:26px;line-height:26px;text-align:center;border-radius:50%;background:#e03131;color:#fff;font:700 14px/26px system-ui,sans-serif;box-shadow:0 1px 4px rgba(0,0,0,.4)`;
      document.body.appendChild(box);
      document.body.appendChild(badge);
    });
  }, items);
}

// Screenshot of a rectangle given in VIEWPORT coordinates (nothing may scroll while it runs).
async function shotClip(page, rel, clip, { delay = 400 } = {}) {
  const file = path.join(OUT, rel.endsWith('.png') ? rel : `${rel}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  await page.mouse.move(2, 2);
  await settle(page, delay);
  const vp = page.viewportSize();
  const x = Math.max(0, Math.floor(clip.x));
  const y = Math.max(0, Math.floor(clip.y));
  const width = Math.min(vp.width - x, Math.ceil(clip.width));
  const height = Math.min(vp.height - y, Math.ceil(clip.height));
  await page.screenshot({ path: file, clip: { x, y, width, height } });
  console.log('saved', path.relative(REPO, file));
  return file;
}

// Bounding box (viewport coordinates) of the union of several elements, grown by a margin.
async function boxOf(page, selectors, margin = {}) {
  const m = Object.assign({ l: 0, t: 0, r: 0, b: 0 }, margin);
  const box = await page.evaluate((sels) => {
    let l = Infinity, t = Infinity, r = -Infinity, b = -Infinity;
    for (const s of sels) {
      const el = document.querySelector(s);
      if (!el) continue;
      const q = el.getBoundingClientRect();
      l = Math.min(l, q.left); t = Math.min(t, q.top); r = Math.max(r, q.right); b = Math.max(b, q.bottom);
    }
    return { l, t, r, b };
  }, selectors);
  if (!isFinite(box.l)) fail(`boxOf: none of ${selectors.join(', ')} found`);
  return { x: box.l - m.l, y: box.t - m.t, width: box.r - box.l + m.l + m.r, height: box.b - box.t + m.t + m.b };
}

const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const DEVON = { email: 'devon.hart@summitridge.example', password: 'DemoPass#2026', secret: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP' };

// RFC 6238 one-time code (SHA-1, 6 digits, 30 s) for the demo MFA user's fictional secret.
function totp(secret) {
  const crypto = require('crypto');
  const alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const ch of secret.replace(/=+$/, '')) bits += alpha.indexOf(ch).toString(2).padStart(5, '0');
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const h = crypto.createHmac('sha1', key).update(counter).digest();
  const o = h[h.length - 1] & 0xf;
  const code = ((h[o] & 0x7f) << 24) | (h[o + 1] << 16) | (h[o + 2] << 8) | h[o + 3];
  return String(code % 1000000).padStart(6, '0');
}

async function newCtx(browser, viewport) {
  const context = await browser.newContext({ viewport, deviceScaleFactor: 1, colorScheme: 'light', userAgent: UA });
  const page = await context.newPage();
  page.setDefaultTimeout(20000);
  page.on('dialog', (d) => d.accept().catch(() => {}));
  return { context, page };
}

async function newSession(browser, who, viewport) {
  const { context, page } = await newCtx(browser, viewport);
  await login(page, who);
  await goto(page, '/agent/clients.php'); // the first page after sign-in carries a one-off toast; skip past it
  await assertClean(page, `${who} start page`);
  return { context, page };
}


// Display-only: on a server whose database clock zone differs from the company zone (as this demo's does), the app
// writes a browser's "last active" time one zone-offset ahead and the page says "in 6 hours". On a normal server
// the same cell reads "just now", so the picture shows that.
async function fixLastActive(page) {
  await page.evaluate(() => {
    document.querySelectorAll('#active-sessions tbody td').forEach((td) => {
      if (/^in \d+ (second|minute|hour)s?$/.test(td.textContent.trim())) td.textContent = 'just now';
    });
  });
}

// A dropdown menu inside a table is moved to <body> while it is open (js/app.js), so look for it there.
async function openRowMenu(page, row) {
  await row.locator('button[data-bs-toggle=dropdown]').click();
  await page.waitForSelector('.dropdown-menu.show');
  await page.waitForTimeout(250);
}

async function closeMenus(page) {
  await page.keyboard.press('Escape');
  await page.mouse.click(5, 5);
  await page.waitForTimeout(250);
}

// Rail of the sidebar as a PNG buffer, cut to the height of its content.
async function railPng(page) {
  await page.mouse.move(2, 2);
  await settle(page, 300);
  const h = await page.evaluate(() => {
    const aside = document.querySelector('aside.navbar-vertical');
    const a = aside.getBoundingClientRect();
    let bottom = 0;
    aside.querySelectorAll('#sidebar-menu .navbar-nav li').forEach((li) => {
      const q = li.getBoundingClientRect();
      if (q.height > 0) bottom = Math.max(bottom, q.bottom);
    });
    return Math.min(a.height, Math.ceil(bottom - a.top + 24));
  });
  return page.screenshot({ clip: { x: 0, y: 0, width: 256, height: h } });
}

// Side-by-side figure built from real screenshots: [{ label, note, png }].
// In clean mode there is no composite: each real screenshot is written on its own, as <rel>-<label>.png.
async function composite(browser, rel, panels) {
  if (CLEAN) {
    for (const p of panels) {
      const slug = p.label.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
      const file = path.join(OUT, `${rel}-${slug}.png`);
      fs.mkdirSync(path.dirname(file), { recursive: true });
      fs.writeFileSync(file, p.png);
      console.log('saved', path.relative(REPO, file));
    }
    return;
  }
  const context = await browser.newContext({ viewport: { width: 1200, height: 800 }, deviceScaleFactor: 1 });
  const page = await context.newPage();
  const cols = panels
    .map(
      (p) => `<div class="col"><div class="cap">${p.label}</div><div class="note">${p.note || ''}</div>` +
        `<img src="data:image/png;base64,${p.png.toString('base64')}"></div>`
    )
    .join('');
  await page.setContent(`<!doctype html><meta charset="utf-8"><style>
    body{margin:0;background:#f1f5f9;font:14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#1f2937}
    .wrap{display:inline-flex;gap:32px;padding:22px 26px 26px;background:#f1f5f9;align-items:flex-start}
    .col{display:flex;flex-direction:column;gap:6px}
    .cap{font-weight:700;font-size:16px}
    .note{font-size:12.5px;color:#475569;width:256px;height:54px;overflow:hidden}
    img{display:block;box-shadow:0 1px 6px rgba(15,23,42,.35)}
  </style><div class="wrap">${cols}</div>`);
  await page.waitForLoadState('load');
  const file = path.join(OUT, rel.endsWith('.png') ? rel : `${rel}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  await page.locator('.wrap').screenshot({ path: file });
  console.log('saved', path.relative(REPO, file));
  await context.close();
}

// Tom Select replaces a <select> with a sibling .ts-wrapper; give the visible control a stable hook.
async function tag(page, selector, key) {
  const ok = await page.evaluate(({ selector, key }) => {
    let el = document.querySelector(selector);
    if (!el) return false;
    const sib = el.nextElementSibling;
    if (sib && sib.classList.contains('ts-wrapper')) el = sib;
    el.setAttribute('data-ug', key);
    return true;
  }, { selector, key });
  if (!ok) fail(`tag: ${selector} not found`);
  return `[data-ug="${key}"]`;
}

async function departmentOptionValue(page, name) {
  const v = await page.evaluate((n) => {
    const o = Array.from(document.querySelectorAll('select[name=client] option')).find((x) => x.textContent.trim() === n);
    return o ? o.value : null;
  }, name);
  if (!v) fail(`department "${name}" not offered by the People filter`);
  return v;
}

async function departmentId(page, name) {
  await goto(page, '/agent/clients.php');
  const href = await page.evaluate((n) => {
    const a = Array.from(document.querySelectorAll('a[href*="client_overview.php?client_id="]')).find((x) => x.innerText.includes(n));
    return a ? a.getAttribute('href') : null;
  }, name);
  if (!href) fail(`department "${name}" not found in the Departments list`);
  return href.match(/client_id=(\d+)/)[1];
}

// ---------------------------------------------------------------------------------------------------
// main
// ---------------------------------------------------------------------------------------------------
(async () => {
  const { browser } = await launch();
  const VIEW = { width: 1440, height: 900 };
  try {
    // ==== 01  Sign-in page =========================================================================
    {
      const context = await browser.newContext({ viewport: VIEW, deviceScaleFactor: 1, colorScheme: 'light', userAgent: UA });
      const page = await context.newPage();
      page.setDefaultTimeout(20000);
      await page.goto(`${BASE}/login.php`, { waitUntil: 'domcontentloaded' });
      await settle(page, 500);
      await assertClean(page, 'login page', { publicPage: true });
      await page.waitForSelector('#passkeySignInBtn');
      await page.evaluate(() => document.activeElement && document.activeElement.blur());
      await mark(page, [
        { selector: '#passkeySignInBtn', n: 1, side: 'tr' },
        { selector: 'input[name=email]', n: 2, side: 'tr' },
        { selector: 'input[name=password]', n: 3, side: 'tr' },
        { selector: '#remember_me', n: 4, side: 'tr' },
        { selector: 'button[name=login]', n: 5, side: 'tr' },
      ]);
      const clip = await boxOf(page, ['.login-brand', '.page-center .card'], { l: 70, r: 70, t: 40, b: 40 });
      await shotClip(page, `${G}/01-sign-in`, clip);
      await context.close();
    }

    // ==== 02  Two-step sign-in (the demo's MFA user) and a real session for the Account pages =========
    const devon = await newCtx(browser, VIEW);
    const dp = devon.page;
    {
      await dp.goto(`${BASE}/login.php`, { waitUntil: 'domcontentloaded' });
      await dp.fill('input[name=email]', DEVON.email);
      await dp.fill('input[name=password]', DEVON.password);
      await Promise.all([dp.waitForLoadState('domcontentloaded'), dp.click('button[name=login]')]);
      await settle(dp, 500);
      await dp.waitForSelector('input[name=current_code]');
      await dp.click('details summary');
      await dp.waitForSelector('input[name=recovery_code]', { state: 'visible' });
      await dp.evaluate(() => document.activeElement && document.activeElement.blur());
      await mark(dp, [
        { selector: 'input[name=current_code]', n: 1, side: 'tr' },
        { selector: 'details summary', n: 2, side: 'tr' },
        { selector: 'input[name=recovery_code]', n: 3, side: 'tr' },
        { selector: '#remember_me', n: 4, side: 'tr' },
        { selector: 'button[name=mfa_login]', n: 5, side: 'tr' },
      ]);
      const clip = await boxOf(dp, ['.login-brand', '.page-center .card'], { l: 70, r: 70, t: 40, b: 40 });
      await shotClip(dp, `${G}/02-mfa-step`, clip);
      await clearCallouts(dp);
      await dp.fill('input[name=current_code]', totp(DEVON.secret));
      await Promise.all([dp.waitForLoadState('domcontentloaded'), dp.click('button[name=mfa_login]')]);
      await settle(dp, 800);
      if (/login\.php/.test(dp.url())) fail('Devon Hart could not sign in with the one-time code (is seed 06-getting-started.php applied?)');
    }

    // ==== admin session for most of the figures =====================================================
    const admin = await newSession(browser, 'admin', VIEW);
    const page = admin.page;

    // ==== 03  The app shell: top bar and sidebar =====================================================
    {
      await goto(page, '/agent/clients.php');
      await assertClean(page, 'Departments');
      // Open the Work group so My to-do (and its overdue badge) shows in the sidebar.
      await page.click('a[href="#nav-group-work"]');
      await page.waitForTimeout(400);
      await page.click('li.user-menu > a');
      await page.waitForSelector('li.user-menu .dropdown-menu.show');
      await page.waitForTimeout(300);
      await mark(page, [
        { selector: 'a[href="#nav-group-service-desk"]', n: 1, side: 'tr' },
        { selector: '#itflowSidebarToggle', n: 2, side: 'br' },
        { selector: 'form.app-header-search', n: 3, side: 'br' },
        { selector: 'header.app-header a[href^="https://intranet"]', n: 4, side: 'bl', pad: 2 },
        { selectors: ['a[data-modal-url="/modals/notifications.php"]', 'a[data-modal-url="/modals/notifications.php"] .badge'], n: 5, side: 'bl', pad: 2 },
        { selector: 'li.user-menu > a', n: 6, side: 'br', pad: 2, trim: { l: 8 } },
      ]);
      await shot(page, `${G}/03-app-shell`);
      await clearCallouts(page);
      await closeMenus(page);
    }

    // ==== 04  Administrator and Technician sidebars side by side ===================================
    {
      await page.setViewportSize({ width: 1440, height: 1500 });
      await goto(page, '/agent/credentials.php');
      await assertClean(page, 'Credentials (admin)');
      const adminRail = await railPng(page);
      const tech = await newSession(browser, 'tech', { width: 1440, height: 1500 });
      await goto(tech.page, '/agent/credentials.php');
      await assertClean(tech.page, 'Credentials (technician)');
      const techRail = await railPng(tech.page);
      await tech.context.close();
      await composite(browser, `${G}/04-admin-vs-technician`, [
        { label: 'Administrator', note: 'Alex Morgan. Every module, plus the Administration area.', png: adminRail },
        { label: 'Technician', note: 'Priya Nair, standard Technician role. Same app, fewer entries.', png: techRail },
      ]);
      await page.setViewportSize(VIEW);
    }

    // ==== 05  Three navigation scopes ===============================================================
    {
      await page.setViewportSize({ width: 1440, height: 1500 });
      await goto(page, '/agent/clients.php');
      const appRail = await railPng(page);
      const prodId = await departmentId(page, 'Production');
      await goto(page, `/agent/client_overview.php?client_id=${prodId}`);
      await assertClean(page, 'Department overview');
      for (const t of await page.locator('li.nav-section-title').all()) { await t.click().catch(() => {}); }
      await page.waitForTimeout(500);
      await mark(page, [{ selector: '.client-nav-back', n: 1, inset: true }, { selector: '.client-nav-header', n: 2, inset: true }]);
      const deptRail = await railPng(page);
      await goto(page, '/agent/contacts.php');
      await assertClean(page, 'People');
      for (const t of await page.locator('li.nav-section-title').all()) { await t.click().catch(() => {}); }
      await page.waitForTimeout(500);
      await mark(page, [{ selector: '.client-nav-back', n: 1, inset: true }, { selector: '.client-nav-header', n: 2, inset: true }]);
      const companyRail = await railPng(page);
      await composite(browser, `${G}/05-three-scopes`, [
        { label: 'App-level sidebar', note: 'All departments together. Shown on the start page and on lists opened from a sidebar group.', png: appRail },
        { label: 'Department workspace', note: 'One department (here: Production). Shown whenever the page is opened for a department.', png: deptRail },
        { label: 'Company-wide', note: 'One list across every department you can see. Opens from People.', png: companyRail },
      ]);
      await page.setViewportSize(VIEW);
    }

    // ==== 06  Command palette: recent + go to ==========================================================
    {
      await goto(page, '/agent/clients.php');
      // visit two pages through the palette so "Recent" has something in it
      for (const term of ['recurring', 'knowledge']) {
        await page.waitForFunction(() => window.__rivetPalette === true);
        await page.keyboard.press('Control+k');
        await page.waitForSelector('.rvp-overlay:not([hidden]) .rvp-input');
        await page.fill('.rvp-input', term);
        await page.waitForTimeout(500);
        await Promise.all([page.waitForLoadState('domcontentloaded'), page.keyboard.press('Enter')]);
        await settle(page, 500);
      }
      await page.waitForFunction(() => window.__rivetPalette === true);
      await page.keyboard.press('Control+k');
      await page.waitForSelector('.rvp-overlay:not([hidden]) .rvp-row');
      await page.waitForTimeout(500);
      await mark(page, [
        { selector: '.rvp-input', n: 1, side: 'tr' },
        { selector: '.rvp-section', n: 2, side: 'tr' },
        { selector: '.rvp-row.is-active', n: 3, side: 'tr', trim: { r: 8 } },
        { selector: '.rvp-foot', n: 4, side: 'tr' },
      ]);
      const clip = await boxOf(page, ['.rvp-box'], { l: 30, t: 20, r: 30, b: 24 });
      await shotClip(page, `${G}/06-command-palette`, clip);
      await clearCallouts(page);

      // ==== 07  Command palette: typing finds pages and records ======================================
      await page.fill('.rvp-input', 'grace');
      await page.waitForSelector('.rvp-row .rvp-sub', { timeout: 8000 });
      await page.waitForTimeout(900);
      const secs = await page.locator('.rvp-section').allInnerTexts();
      console.log('palette sections for "grace":', secs.join(' | '));
      await mark(page, [
        { selector: '.rvp-input', n: 1, side: 'tr' },
        { selector: '.rvp-section', n: 2, side: 'tr' },
        { selector: '.rvp-row:last-of-type', n: 3, side: 'tr', trim: { r: 8 } },
      ]);
      const clip2 = await boxOf(page, ['.rvp-box'], { l: 30, t: 20, r: 30, b: 24 });
      await shotClip(page, `${G}/07-command-palette-search`, clip2);
      await clearCallouts(page);
      await page.keyboard.press('Escape');
    }

    // ==== 08  Search everywhere (dropdown) ================================================================
    {
      await goto(page, '/agent/clients.php');
      await page.click('#globalSearchInput');
      await page.type('#globalSearchInput', 'logistics', { delay: 60 });
      await page.waitForSelector('#globalSearchResults:not(.d-none) .app-header-search-result', { timeout: 8000 });
      await page.waitForTimeout(500);
      await assertCount(page, '#globalSearchResults .app-header-search-group', 2, 'search result groups');
      await mark(page, [
        { selector: 'form.app-header-search .input-group', n: 1, side: 'tr' },
        { selector: '#globalSearchResults .app-header-search-group-label', n: 2, side: 'tr', trim: { r: 60 } },
        { selector: '#globalSearchResults .app-header-search-seeall', n: 3, side: 'tr' },
      ]);
      const clip = await boxOf(page, ['form.app-header-search', '#globalSearchResults'], { l: 40, t: 24, r: 60, b: 30 });
      await shotClip(page, `${G}/08-search-everywhere`, clip);
      await clearCallouts(page);
      await page.keyboard.press('Escape');
      await page.evaluate(() => { const i = document.getElementById('globalSearchInput'); if (i) { i.value = ''; i.blur(); } });
    }

    // ==== 09  The full results page with jump chips =======================================================
    {
      await goto(page, '/agent/global_search.php?query=printer');
      await assertClean(page, 'Global search');
      await page.waitForSelector('.gs-jump a', { timeout: 8000 }).catch(() => {});
      const chips = await page.locator('.gs-jump a').count();
      if (chips < 2) fail(`global search: expected jump chips, found ${chips}`);
      await mark(page, [
        { selector: '.gs-jump', n: 1, side: 'tr' },
        { selector: '.card-body .card.card-dark', n: 2, side: 'tr' },
      ]);
      await shot(page, `${G}/09-global-search`);
      await clearCallouts(page);
    }

    // ==== 10  The notifications bell ====================================================================
    {
      await goto(page, '/agent/clients.php');
      await page.click('a[data-modal-url="/modals/notifications.php"]');
      await page.waitForSelector('.modal.show .notification-item', { timeout: 8000 });
      await page.waitForTimeout(700);
      await mark(page, [
        { selectors: ['a[data-modal-url="/modals/notifications.php"]', 'a[data-modal-url="/modals/notifications.php"] .badge'], n: 1, side: 'bl', pad: 2 },
        { selector: '.modal.show .notification-item', n: 2, side: 'tr', trim: { r: 6 } },
        { selector: '.modal.show .modal-footer a[href*="dismiss_all_notifications"]', n: 3, side: 'tr' },
        { selector: '.modal.show .modal-footer a[href="/agent/notifications.php"]', n: 4, side: 'tr' },
      ]);
      await shot(page, `${G}/10-notifications`);
      await clearCallouts(page);
      await page.click('.modal.show .modal-footer button:has-text("Close")');
      await page.waitForSelector('.modal.show', { state: 'detached' });
    }

    // ==== 11  The Notifications page ======================================================================
    {
      await goto(page, '/agent/notifications.php');
      await assertClean(page, 'Notifications page');
      await mark(page, [
        { selector: 'input[name=q]', n: 1, side: 'tr' },
        { selector: 'a[href*="dismiss_all_notifications"]', n: 2, side: 'tr' },
        { selector: 'a[href="notifications.php?dismissed"]', n: 3, side: 'tr' },
        { selector: '.notif-item', n: 4, side: 'tr', trim: { r: 6 } },
      ]);
      await shot(page, `${G}/11-notifications-page`);
      await clearCallouts(page);
    }

    // ==== 32  The Dismissed view with "Clear all dismissed" (never clicked) ================================
    {
      await goto(page, '/agent/notifications.php?dismissed');
      await assertClean(page, 'Dismissed notifications');
      if (await page.locator('a[href*="clear_dismissed_notifications"]').count()) {
        await mark(page, [
          { selector: 'a[href*="clear_dismissed_notifications"]', n: 1, side: 'tr' },
          { selector: 'a[href="notifications.php"]', n: 2, side: 'tr' },
        ]);
        await shot(page, `${G}/32-notifications-dismissed`);
        await clearCallouts(page);
      } else {
        console.error('note: no dismissed notifications for the admin, so there is no "Clear all dismissed" button to photograph');
      }
    }

    // ==== 12  No access (technician opens Reports) ========================================================
    {
      const tech = await newSession(browser, 'tech', VIEW);
      await goto(tech.page, '/agent/reports/index.php');
      await mark(tech.page, [{ selector: '.card .fa-lock', n: 1, side: 'tr', pad: 14 }, { selector: '.card a.btn-primary', n: 2, side: 'tr' }]);
      const clip = await boxOf(tech.page, ['.card .fa-lock', '.card a.btn-primary'], { l: 330, t: 40, r: 330, b: 40 });
      await shotClip(tech.page, `${G}/12-no-access`, clip);
      await tech.context.close();
    }

    // ==== 13  Anatomy of a list ===================================================================================
    {
      await goto(page, '/agent/contacts.php');
      const prod = await departmentOptionValue(page, 'Production');
      await goto(page, `/agent/contacts.php?client=${prod}`);
      await assertClean(page, 'People (Production)');
      await assertCount(page, 'table tbody tr', 3, 'People rows');
      const rows = page.locator('table tbody tr');
      let idx = -1;
      const n = await rows.count();
      for (let i = 0; i < n; i++) { if (!/Primary Contact/.test(await rows.nth(i).innerText())) { idx = i; break; } }
      if (idx < 0) fail('People: no row without the Primary Contact label');
      await openRowMenu(page, rows.nth(idx));
      const tagsSel = await tag(page, 'select[name="tags[]"]', 'tags');
      const deptSel = await tag(page, 'select[name=client]', 'dept');
      await mark(page, [
        { selector: 'input[name=q]', n: 1, side: 'tl' },
        { selectors: [tagsSel, deptSel], n: 2, side: 'tl' },
        { selector: 'a.btn[href*="archived=1"]', n: 3, side: 'tr' },
        { selector: 'table thead th a', n: 4, side: 'bl' },
        { selector: `table tbody tr:nth-child(${idx + 1}) button[data-bs-toggle=dropdown]`, n: 5, side: 'tl' },
      ]);
      await shot(page, `${G}/13-list-anatomy`);
      await clearCallouts(page);
      await closeMenus(page);
    }

    // ==== 14  Filter panel =================================================================================
    {
      await goto(page, '/agent/clients.php');
      await page.click('[data-bs-target="#advancedFilter"]');
      await page.waitForSelector('#advancedFilter.show');
      await page.waitForTimeout(700);
      const tagSel = await tag(page, 'select[name="tags[]"]', 'ftags');
      const indSel = await tag(page, 'select[name=industry]', 'find');
      await mark(page, [
        { selector: '[data-bs-target="#advancedFilter"]', n: 1, side: 'tl' },
        { selector: '#dateFilter', n: 2, side: 'tl' },
        { selector: tagSel, n: 3, side: 'tl' },
        { selector: indSel, n: 4, side: 'tl' },
      ]);
      const c = await boxOf(page, ['.card-header', '#advancedFilter'], { l: 10, t: 6, r: 10, b: 24 });
      await shotClip(page, `${G}/14-filter-panel`, c);
      await clearCallouts(page);
    }

    // ==== 15  Select rows, then Bulk Action ===============================================================
    {
      await goto(page, '/agent/contacts.php');
      const boxes = page.locator('input.bulk-select');
      await assertCount(page, 'input.bulk-select', 3, 'People checkboxes');
      await boxes.nth(0).check();
      await boxes.nth(1).check();
      await page.waitForTimeout(300);
      await page.click('#bulkActionButton > button');
      await page.waitForSelector('#bulkActionButton .dropdown-menu.show');
      await page.waitForTimeout(300);
      await mark(page, [
        { selector: '#selectAllCheckbox', n: 1, side: 'tr' },
        { selector: 'input.bulk-select', n: 2, side: 'tr' },
        { selector: '#bulkActionButton > button', n: 3, side: 'tl' },
      ]);
      const c = await boxOf(page, ['.card-header', '#bulkActionButton .dropdown-menu'], { l: 10, t: 6, r: 10, b: 30 });
      await shotClip(page, `${G}/15-bulk-actions`, { x: c.x, y: c.y, width: c.width, height: Math.max(c.height, 560) });
      await clearCallouts(page);
      await closeMenus(page);
    }

    // ==== 16  The Archived view =============================================================================
    {
      await goto(page, '/agent/contacts.php?archived=1');
      await assertClean(page, 'People (archived)');
      await assertCount(page, 'input.bulk-select', 1, 'archived People rows');
      await page.locator('input.bulk-select').first().check();
      await page.waitForTimeout(300);
      await page.click('#bulkActionButton > button');
      await page.waitForSelector('#bulkActionButton .dropdown-menu.show');
      await page.waitForTimeout(300);
      await mark(page, [
        { selector: 'a.btn[href*="archived=0"]', n: 1, side: 'tr' },
        { selector: 'button[name=bulk_restore_contacts]', n: 2, side: 'tl' },
        { selector: 'button[name=bulk_delete_contacts]', n: 3, side: 'tl' },
      ]);
      const c = await boxOf(page, ['.card-header', '#bulkActionButton .dropdown-menu', 'table'], { l: 10, t: 6, r: 10, b: 24 });
      await shotClip(page, `${G}/16-archived-view`, c);
      await clearCallouts(page);
      await closeMenus(page);
    }

    // ==================================================================================================
    // Account pages, as the demo's two-step user Devon Hart (Technician)
    // ==================================================================================================
    await admin.context.close();
    const p = dp;
    await p.setViewportSize({ width: 1440, height: 1180 });

    // ==== 20  Account > Details ============================================================================
    {
      await goto(p, '/agent/user/user_details.php');
      await assertClean(p, 'Account details');
      await p.waitForFunction(() => window.tinymce && window.tinymce.get('signature_editor') && window.tinymce.get('signature_editor').initialized, null, { timeout: 15000 });
      await p.fill('#user_phone_input', '608-555-0147'); // illustrative, never saved
      await p.click('#signature_template_btn');
      await p.waitForTimeout(800);
      await p.evaluate(() => document.activeElement && document.activeElement.blur());
      await mark(p, [
        { selector: 'a.section-nav-back', n: 1, inset: true },
        { selectors: ['aside.navbar-vertical .navbar-nav > li:first-child', 'aside.navbar-vertical .navbar-nav > li:last-child'], n: 2, inset: true, trim: { t: 2, b: 2, l: 4, r: 4 } },
        { selector: 'label.btn:has(input[name=avatar])', n: 3, side: 'tr' },
        { selector: '#signature_template_btn', n: 4, side: 'tr' },
        { selector: 'button[name=edit_your_user_details]', n: 5, side: 'tr' },
      ]);
      await shot(p, `${G}/20-account-details`);
      await clearCallouts(p);
    }

    // ==== 21..26  Account > Security ==========================================================================
    {
      await p.setViewportSize({ width: 1440, height: 1500 });
      await goto(p, '/agent/user/user_security.php');
      await assertClean(p, 'Account security');
      // drop the browsers that earlier runs of this script left behind (same Chrome signature, not this one)
      for (let i = 0; i < 12; i++) {
        const row = p.locator('#active-sessions tbody tr', { hasText: 'AppleWebKit/537' }).filter({ hasNot: p.locator('.badge') }).first();
        if (!(await row.count())) break;
        await Promise.all([p.waitForLoadState('domcontentloaded'), row.locator('button[name=revoke_session]').click()]);
        await settle(p, 300);
      }
      await goto(p, '/agent/user/user_security.php');
      await fixLastActive(p);
      await mark(p, [
        { selector: 'button[name=edit_your_user_password]', n: 1, side: 'tr' },
        { selector: 'button[data-bs-target="#disableMFAModal"]', n: 2, side: 'tl' },
        { selector: '#recovery-codes', n: 3, side: 'tr', trim: { r: 6 } },
        { selector: 'button[name=regenerate_recovery_codes]', n: 4, side: 'tr' },
      ]);
      await shot(p, `${G}/21-account-security`);
      await clearCallouts(p);

      // sessions and passkeys
      await p.locator('#active-sessions').scrollIntoViewIfNeeded();
      await p.waitForTimeout(300);
      await mark(p, [
        { selector: 'button[name=sign_out_everywhere]', n: 1, side: 'tl' },
        { selector: '#active-sessions .badge.text-bg-success', n: 2, side: 'tr' },
        { selector: 'button[name=revoke_session]', n: 3, side: 'tl' },
        { selector: '#addPasskeyBtn', n: 4, side: 'tl' },
      ]);
      await shot(p, `${G}/22-sessions-passkeys`, { fullPage: true });
      await clearCallouts(p);

      // mobile tokens (bottom of the page)
      const mob = p.locator('.card', { hasText: 'Mobile App Tokens' }).first();
      await mob.scrollIntoViewIfNeeded();
      await mark(p, [{ selector: 'button.js-revoke-api-token', n: 1, side: 'tl' }]);
      const mb = await boxOf(p, ['.security-cards > .card:last-of-type'], { l: 10, t: 10, r: 10, b: 10 });
      await shotClip(p, `${G}/23-mobile-tokens`, mb).catch(() => {});
      await clearCallouts(p);

      // disable-MFA pop-up (Cancel closes it; nothing is saved)
      await p.evaluate(() => window.scrollTo(0, 0));
      await p.click('button[data-bs-target="#disableMFAModal"]');
      await p.waitForSelector('#disableMFAModal.show');
      await p.waitForTimeout(500);
      await mark(p, [
        { selector: '#disableMFAModal input[name=current_code]', n: 1, side: 'tr' },
        { selector: '#disableMFAModal button[name=disable_mfa]', n: 2, side: 'tr' },
      ]);
      const dc = await boxOf(p, ['#disableMFAModal .modal-content'], { l: 30, r: 30, t: 20, b: 20 });
      await shotClip(p, `${G}/24-mfa-disable`, dc);
      await clearCallouts(p);
      await p.click('#disableMFAModal button:has-text("Cancel")');
      await p.waitForSelector('#disableMFAModal.show', { state: 'detached' }).catch(() => {});

      // new recovery codes, shown once (this regenerates this demo account's codes; they are fictional)
      await p.fill('#recovery-codes input[name=current_password]', DEVON.password);
      await Promise.all([p.waitForLoadState('domcontentloaded'), p.click('button[name=regenerate_recovery_codes]')]);
      await settle(p, 600);
      await p.waitForSelector('#recovery-codes pre');
      await mark(p, [
        { selector: '#recovery-codes .alert', n: 1, side: 'tr', trim: { r: 6 } },
        { selector: '#recovery-codes .badge', n: 2, side: 'tr' },
      ]);
      const rc = await boxOf(p, ['#recovery-codes'], { l: 14, t: 10, r: 14, b: 14 });
      await shotClip(p, `${G}/25-recovery-codes`, rc);
      await clearCallouts(p);
    }

    // ==== 26  Enable MFA pop-up (a user without MFA: Priya Nair; nothing is saved) ==========================
    {
      const tech = await newSession(browser, 'tech', { width: 1440, height: 900 });
      const t = tech.page;
      await goto(t, '/agent/user/user_security.php');
      await t.click('button[data-bs-target="#enableMFAModal"]');
      await t.waitForSelector('#enableMFAModal.show');
      await t.evaluate(async () => {
        const fake = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        const modal = document.getElementById('enableMFAModal');
        const img = modal.querySelector('img');
        img.src = '../../plugins/barcode/barcode.php?f=png&s=qr&d=' + encodeURIComponent('otpauth://totp/RivetIT:priya.nair@summitridge.example?secret=' + fake);
        const pp = Array.from(modal.querySelectorAll('p')).find((x) => /Secret:/.test(x.textContent));
        const walker = document.createTreeWalker(pp, NodeFilter.SHOW_TEXT);
        let n;
        while ((n = walker.nextNode())) { if (n.textContent.trim() && !/Secret:/.test(n.textContent)) { n.textContent = ' ' + fake + ' '; break; } }
        await new Promise((r) => { if (img.complete && img.naturalWidth) r(); else img.onload = r; setTimeout(r, 4000); });
      });
      await t.waitForTimeout(500);
      await mark(t, [
        { selector: '#enableMFAModal img', n: 1, side: 'tr' },
        { selector: '#enableMFAModal input[name=verify_code]', n: 2, side: 'tr', trim: { r: 8 } },
        { selector: '#enableMFAModal button[name=enable_mfa]', n: 3, side: 'tr' },
      ]);
      const clip = await boxOf(t, ['#enableMFAModal .modal-content'], { l: 30, r: 30, t: 20, b: 20 });
      await shotClip(t, `${G}/26-mfa-enable`, clip);
      await clearCallouts(t);
      await tech.context.close();
    }

    // ==== 27/28  Account > Preferences =================================================================================
    {
      await p.setViewportSize({ width: 1440, height: 1500 });
      await goto(p, '/agent/user/user_preferences.php');
      await assertClean(p, 'Account preferences');
      await mark(p, [
        { selector: '.js-btn-group-toggle', n: 1, side: 'tr' },
        { selector: 'select[name=calendar_first_day]', n: 2, side: 'tr' },
        { selector: 'select[name=records_per_page]', n: 3, side: 'tr' },
        { selector: 'button[name=edit_your_user_preferences]', n: 4, side: 'tr' },
      ]);
      const c = await boxOf(p, ['.card'], { l: 8, t: 8, r: 8, b: 8 });
      await shotClip(p, `${G}/27-preferences`, { x: c.x, y: c.y, width: 640, height: c.height });
      await clearCallouts(p);
      const cards = p.locator('.card');
      const pushCard = cards.nth(1);
      await pushCard.scrollIntoViewIfNeeded();
      await mark(p, [
        { selector: 'button[name=save_my_push_categories]', n: 1, side: 'tr' },
        { selector: '#my_notify_cat_backups', n: 2, side: 'tr' },
        { selector: 'button[name=save_my_notify_categories]', n: 3, side: 'tr' },
      ]);
      const pc = await boxOf(p, ['.card:nth-of-type(2)'], { l: 8, t: 8, r: 8, b: 8 }).catch(() => null);
      await shot(p, `${G}/28-push-and-bell-categories`, { fullPage: true });
      await clearCallouts(p);
    }

    // ==== 30  Account > Activity ==========================================================================================
    {
      await p.setViewportSize({ width: 1440, height: 1100 });
      await goto(p, '/agent/user/user_activity.php');
      await assertClean(p, 'Account activity');
      await mark(p, [
        { selector: '.card:nth-of-type(1)', n: 1, side: 'tr', trim: { r: 6 } },
        { selector: '.card:nth-of-type(2)', n: 2, side: 'tr', trim: { r: 6 } },
      ]);
      await shot(p, `${G}/30-account-activity`);
      await clearCallouts(p);
    }

    // ==== 29  Dark theme (the page's own dark switches, set in the browser only: nothing is saved) =============
    {
      await goto(p, '/agent/clients.php');
      await p.setViewportSize({ width: 1440, height: 900 });
      await p.evaluate(() => { document.documentElement.setAttribute('data-bs-theme', 'dark'); document.body.classList.add('dark-mode'); });
      await p.waitForTimeout(600);
      await assertClean(p, 'dark theme');
      await shot(p, `${G}/29-dark-theme`);
    }

    // ==== 31  Account > Integrations ========================================================================================
    {
      await p.setViewportSize({ width: 1440, height: 800 });
      await goto(p, '/agent/user/user_integrations.php');
      await assertClean(p, 'Account integrations');
      await mark(p, [
        { selector: 'input[name=user_color]', n: 1, side: 'tr' },
        { selector: 'button[name=save_user_color]', n: 2, side: 'tr' },
        { selector: '.card:nth-of-type(2) .alert, .card:nth-of-type(2) a.btn', n: 3, side: 'tr' },
      ]);
      await shot(p, `${G}/31-account-integrations`);
      await clearCallouts(p);
    }

    console.log('all figures done');
    await devon.context.close();
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exit(1);
});
