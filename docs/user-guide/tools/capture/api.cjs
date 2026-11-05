// Screenshots for docs/user-guide/110-api-getting-started.md and 111-api-reference-guide.md
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/api.cjs
//   GUIDE_CLEAN=1 ... for the call-out-free copies in images-clean/api/
//
// Unlike most capture scripts this one SAVES: it creates three throw-away API keys ("Guide ...") through the
// Administration > API Keys pop-up, takes the pictures, and DELETES them again in a finally block (it also deletes
// leftovers of an earlier aborted run first). It never calls the API itself. Output: docs/user-guide/images/api/NN-slug.png

const path = require('path');
const fs = require('fs');
const { launch, login, goto, shot, callout, clearCallouts, settle, OUT } = require('../lib.cjs');
const G = 'api';

// ---- helpers (copied into each capture script: run-all.cjs runs every .cjs here, so no shared module) -------
const VIEW = { width: 1440, height: 900 };
const PHP_ERROR = /(<b>(Warning|Notice|Fatal error|Parse error|Deprecated)<\/b>:|Fatal error:|Uncaught [A-Za-z\\]+(Exception|Error)|Stack trace:)/;

async function check(page, label, { text = null } = {}) {
  const html = await page.content();
  if (PHP_ERROR.test(html)) throw new Error(`${label}: the page shows a PHP error`);
  if (/undefined|Access denied|don't have access to this page/i.test(await page.evaluate(() => document.body.innerText))) throw new Error(`${label}: "undefined" or access denied on the page`);
  if (text && !(await page.content()).includes(text)) throw new Error(`${label}: expected text not found: ${text}`);
}

// Give the first element whose own text matches `re` (inside `scope`) an attribute so call-outs can address it with CSS.
async function tag(page, scope, re, attr, { nth = 0, closest = null } = {}) {
  const ok = await page.evaluate(({ scope, re, attr, nth, closest }) => {
    const rx = new RegExp(re, 'i');
    const els = [...document.querySelectorAll(scope)].filter((e) => rx.test((e.innerText || e.value || '').trim()));
    let el = els[nth];
    if (!el) return false;
    if (closest) el = el.closest(closest) || el;
    el.setAttribute(attr, '1');
    return true;
  }, { scope, re, attr, nth, closest });
  if (!ok) throw new Error(`tag: nothing matches ${scope} /${re}/`);
}

// Clip screenshot of one element with a margin (so call-out badges that hang over its edge are not cut off).
async function shotEl(page, rel, selector, { pad = 14, fixed = false } = {}) {
  await page.mouse.move(2, 2);
  await settle(page, 400);
  const loc = page.locator(selector).first();
  if (!fixed) await loc.scrollIntoViewIfNeeded();
  const b = await loc.boundingBox();
  const m = await page.evaluate(() => ({ sx: window.scrollX, sy: window.scrollY, w: document.documentElement.scrollWidth, h: document.documentElement.scrollHeight }));
  const bx = b.x + (fixed ? 0 : m.sx), by = b.y + (fixed ? 0 : m.sy);
  const x0 = Math.max(0, bx - pad), y0 = Math.max(0, by - pad);
  const x1 = Math.min(fixed ? VIEW.width : m.w, bx + b.width + pad), y1 = Math.min(fixed ? 99999 : m.h, by + b.height + pad);
  const file = path.join(OUT, rel.endsWith('.png') ? rel : `${rel}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  await page.screenshot({ path: file, fullPage: !fixed, clip: { x: x0, y: y0, width: x1 - x0, height: y1 - y0 } });
  console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..', '..'), file));
}

const card = (page, re, attr) => tag(page, '.card-header, .card > h3, .card > h4', re, attr, { closest: '.card' });
const NAMES = ['Guide: BI dashboard (read only)', 'Guide: Plant scripts (Production only)', 'Guide: Training feed (QMS)'];

async function deleteGuideKeys(page) {
  for (let i = 0; i < 12; i++) {
    await goto(page, '/admin/api_keys.php');
    const row = page.locator('tr[id^=client-]', { hasText: /Guide(:| probe)/ }).first();
    if (!(await row.count())) return;
    await row.locator('[data-bs-toggle=dropdown]').first().click();
    await settle(page, 300);
    await page.locator('.dropdown-menu.show [data-ak-confirm=delete]').first().click();
    await settle(page, 600);
    await Promise.all([page.waitForNavigation(), page.locator('#akConfirmModal .ak-confirm-go, .modal.show .ak-confirm-go').first().click()]);
  }
}

async function createKey(page, { name, expires = '', ips = '', dept, preset = null, scopes = [] }) {
  await goto(page, '/admin/api_keys.php');
  await page.click('text=Add API key');
  await page.waitForSelector('#akNewName');
  await page.fill('#akNewName', name);
  if (ips) await page.fill('#akNewIps', ips);
  if (dept === 'all') await page.check('input[name=dept_mode][value=all]');
  else { await page.check('input[name=dept_mode][value=selected]'); await page.locator('label', { hasText: new RegExp('^' + dept + '$') }).first().click(); }
  if (preset) await page.click(`[data-ak-preset=${preset}]`);
  for (const v of scopes) await page.check(`input[name="scopes[]"][value="${v}"]`);
  await Promise.all([page.waitForNavigation(), page.click('button[name=add_integration_client]')]);
  await page.waitForSelector('#akSecretValue');
}

(async () => {
  const { browser, page } = await launch({ width: VIEW.width, height: VIEW.height });
  let failed = false;
  try {
    await login(page, 'admin');
    await deleteGuideKeys(page);

    // 06 the one-time secret pop-up (shot right after creating the first key)
    await createKey(page, { name: NAMES[0], ips: '192.168.50.0/24', dept: 'all', preset: 'read' });
    await settle(page, 800);
    await callout(page, [
      { selector: '#akClientIdValue', n: 1 },
      { selector: '#akSecretValue', n: 2 },
      { selector: '.ak-secret-modal .alert-warning', n: 3 },
      { selector: '.ak-secret-modal .modal-footer .btn', n: 4 },
    ]);
    await shot(page, `${G}/06-secret-popup`);
    await clearCallouts(page);
    await page.click('.ak-secret-modal .modal-footer .btn');
    await settle(page, 600);

    await createKey(page, { name: NAMES[1], dept: 'Production', preset: 'readwrite' });
    await page.click('.ak-secret-modal .modal-footer .btn');
    await createKey(page, { name: NAMES[2], dept: 'all', scopes: ['directory:read', 'lms:read', 'lms:completions:read'] });
    await page.click('.ak-secret-modal .modal-footer .btn');
    await settle(page, 600);

    // 01 the list, 02 one key opened
    await goto(page, '/admin/api_keys.php');
    await check(page, 'api keys list', { text: NAMES[0] });
    await page.setViewportSize({ width: VIEW.width, height: 760 });
    await callout(page, [
      { selector: 'button.ajax-modal.btn-primary', n: 1 },
      { selector: 'table.ak-table thead th:nth-child(4)', n: 2 },
      { selector: 'table.ak-table thead th:nth-child(5)', n: 3 },
      { selector: 'table.ak-table thead th:nth-child(6)', n: 4 },
      { selector: 'table.ak-table thead th:nth-child(8)', n: 5 },
      { selector: 'table.ak-table thead th:nth-child(9)', n: 6 },
    ].map((c) => c));
    await shot(page, `${G}/01-api-keys-list`);
    await clearCallouts(page);
    await page.locator('tr[id^=client-]', { hasText: NAMES[0] }).locator('.ak-toggle button, .ak-toggle').first().click();
    await settle(page, 600);
    await page.evaluate((n) => { const r = [...document.querySelectorAll('tr[id^=client-]')].find((x) => x.innerText.includes(n)); if (r && r.nextElementSibling) r.nextElementSibling.setAttribute('data-g-detail', '1'); }, NAMES[0]);
    await callout(page, [
      { selector: '[data-g-detail] .ak-marks', n: 1 },
      { selector: '[data-g-detail] [data-ak-confirm=secret]', n: 2 },
      { selector: '[data-g-detail] select[name=overlap_hours]', n: 3 },
      { selector: '[data-g-detail] button[name=rotate_integration_secret]', n: 4 },
    ]);
    await page.setViewportSize({ width: VIEW.width, height: 1000 });
    await shot(page, `${G}/02-key-details`);
    await clearCallouts(page);

    // 03..05 the Add API key pop-up
    await goto(page, '/admin/api_keys.php');
    await page.setViewportSize({ width: VIEW.width, height: 1100 });
    await page.click('text=Add API key');
    await page.waitForSelector('#akNewName');
    await page.fill('#akNewName', 'Reporting export');
    await page.check('input[name=dept_mode][value=selected]');
    await page.locator('label', { hasText: /^Finance & Accounting$/ }).first().click();
    await settle(page, 600);
    await callout(page, [
      { selector: '#akNewName', n: 1 },
      { selector: '#akNewExpires', n: 2 },
      { selector: '.ak-dept-fieldset', n: 3 },
      { selector: '.ak-presets', n: 4 },
      { selector: '#akNewIps', n: 5 },
    ].filter((c) => c.selector !== '#akNewIps'));
    await shot(page, `${G}/03-add-key-top`);
    await clearCallouts(page);
    await page.click('[data-ak-preset=read]');
    await page.evaluate(() => { const s = document.querySelector('.modal.show .ak-scope-scroll'); if (s) s.scrollTop = 0; });
    await callout(page, [
      { selector: '.modal.show .ak-scope-table thead', n: 1 },
      { selector: '.modal.show .ak-scope-table tbody tr:nth-child(1)', n: 2 },
    ]);
    await shot(page, `${G}/04-add-key-access`);
    await clearCallouts(page);
    await page.evaluate(() => { const s = document.querySelector('.modal.show .ak-scope-scroll'); if (s) s.scrollTop = s.scrollHeight; const b = document.querySelector('.modal.show .modal-body'); if (b) b.scrollTop = b.scrollHeight; });
    await settle(page, 500);
    await shot(page, `${G}/05-add-key-other-access`);
    await page.keyboard.press('Escape');
    await page.setViewportSize({ width: VIEW.width, height: VIEW.height });

    // 07 the Access column wording of the three kinds of key, one row each (list already shown in 01) - the "..." menu
    await goto(page, '/admin/api_keys.php');
    await page.locator('tr[id^=client-]', { hasText: NAMES[1] }).locator('[data-bs-toggle=dropdown]').click();
    await settle(page, 400);
    await page.evaluate((n) => { const r = [...document.querySelectorAll('tr[id^=client-]')].find((x) => x.innerText.includes(n)); const m = r && r.querySelector('.dropdown-menu.show'); if (m) m.setAttribute('data-g-menu', '1'); }, NAMES[1]);
    await callout(page, [
      { selector: '[data-g-menu] [data-ak-confirm=revoke]', n: 1 },
      { selector: '[data-g-menu] [data-ak-confirm=delete]', n: 2 },
    ]);
    await page.setViewportSize({ width: VIEW.width, height: 760 });
    await shot(page, `${G}/07-key-menu`);
    await clearCallouts(page);
    await page.keyboard.press('Escape');
    await page.setViewportSize({ width: VIEW.width, height: VIEW.height });

    // 08..10 API Docs inside Administration (Scalar in a frame) and the public viewer
    await goto(page, '/admin/api_docs.php');
    await check(page, 'api docs');
    await callout(page, [
      { selector: 'a[href*="openapi"]', n: 1 },
      { selector: 'a[href*="docs"].btn, a.btn[target=_blank]', n: 2 },
      { selector: 'iframe', n: 3 },
    ].filter((c) => !c.selector.includes('docs"]')));
    await shot(page, `${G}/08-api-docs-admin`, { fullPage: true });
    await clearCallouts(page);

    await goto(page, '/api/v1/docs');
    await page.waitForSelector('.scalar-app, [class*=scalar]', { timeout: 20000 }).catch(() => {});
    await settle(page, 2500);
    await page.setViewportSize({ width: VIEW.width, height: 1000 });
    await settle(page, 800);
    await shot(page, `${G}/09-scalar-public`);

    // open "Tickets" in the Scalar sidebar, then one endpoint
    const tickets = page.locator('a, button, div[role=button]', { hasText: /^Tickets$/ }).first();
    if (await tickets.count()) { await tickets.click(); await settle(page, 1200); }
    const ep = page.locator('a, button', { hasText: /List tickets|Create a ticket|ticket/i }).filter({ hasText: /^(?!.*Tickets$)/ }).first();
    if (await ep.count()) { await ep.click({ timeout: 4000 }).catch(() => {}); await settle(page, 1500); }
    await shot(page, `${G}/10-scalar-endpoint`);

    // 11 Scalar search
    await page.keyboard.press('Control+k');
    await settle(page, 800);
    await page.keyboard.type('tickets', { delay: 40 });
    await settle(page, 900);
    await shot(page, `${G}/11-scalar-search`);
    await page.keyboard.press('Escape');
    await page.setViewportSize({ width: VIEW.width, height: VIEW.height });

    // 12 Account > Security > Mobile App Tokens (the person-bound tokens of the mobile app)
    await goto(page, '/agent/user/user_security.php');
    await check(page, 'user security');
    await card(page, 'Mobile App Tokens', 'data-g-tokens');
    await callout(page, [{ selector: '[data-g-tokens] .badge', n: 1 }, { selector: '[data-g-tokens] table, [data-g-tokens] .card-body', n: 2 }]);
    await shotEl(page, `${G}/12-mobile-app-tokens`, '[data-g-tokens]');
  } catch (e) {
    failed = true;
    console.error('FAILED:', e.message);
  } finally {
    try { await deleteGuideKeys(page); } catch (e) { console.error('cleanup failed:', e.message); failed = true; }
  }
  await browser.close();
  if (failed) process.exit(1);
})();
