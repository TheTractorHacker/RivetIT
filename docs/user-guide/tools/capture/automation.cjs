// Screenshots for docs/user-guide/100-automation-and-event-rules.md
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/automation.cjs
//   GUIDE_CLEAN=1 ... for the call-out-free copies in images-clean/automation/
//
// READ-ONLY: it opens pages, drawers and the editor, and runs the dry-run "Test" (which writes nothing). It never
// saves a rule. Needs seed/95-automation.php applied first. Output: docs/user-guide/images/automation/NN-slug.png

const path = require('path');
const fs = require('fs');
const { launch, login, goto, shot, callout, clearCallouts, settle, OUT } = require('../lib.cjs');
const G = 'automation';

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

(async () => {
  const { browser, page } = await launch({ width: VIEW.width, height: VIEW.height });
  let failed = false;
  try {
    await login(page, 'admin');

    // 01 the Automation hub, top of the page
    await goto(page, '/admin/automation.php');
    await check(page, 'automation hub', { text: 'Action switches' });
    await tag(page, 'label', '^Enable automation rules', 'data-g-master', { closest: '.form-check, div' });
    await tag(page, 'label', 'Allow rules to run RMM scripts', 'data-g-rmm', { closest: '.form-check, div' });
    await tag(page, '.nav-tabs .nav-link', '^Event rules', 'data-g-tab-event');
    await tag(page, '.nav-tabs .nav-link', '^Run log', 'data-g-tab-log');
    await tag(page, 'h4,h5,h3,.card-title', '^Event rules', 'data-g-evcard', { closest: '.card' });
    await callout(page, [
      { selector: '[data-g-master]', n: 1 },
      { selector: '[data-g-rmm]', n: 2 },
      { selector: '.nav-tabs', n: 3 },
      { selector: '[data-g-evcard]', n: 4, side: 'tr' },
    ]);
    await shot(page, `${G}/01-automation-hub`, { fullPage: true });

    // 02 the Event rules page
    await goto(page, '/admin/event_rules.php');
    await check(page, 'event rules', { text: 'Laptop assigned to Finance' });
    await page.evaluate(() => { const r = [...document.querySelectorAll('#er-list > li')].find((x) => /Urgent ticket created/.test(x.innerText)); if (r) r.setAttribute('data-g-row', '1'); });
    await callout(page, [
      { selector: '.er-head-actions .btn-primary', n: 1 },
      { selector: '.er-strip', n: 2 },
      { selector: '.er-filters', n: 3 },
      { selector: '[data-g-row] .er-switch', n: 4 },
      { selector: '[data-g-row] .er-sentence', n: 5 },
      { selector: '[data-g-row] .er-stats', n: 6 },
      { selector: '[data-g-row] .er-actions-cell', n: 7, side: 'tr' },
    ]);
    await shot(page, `${G}/02-event-rules`, { fullPage: true });
    await clearCallouts(page);

    // 03 the recipe gallery (the "Start from a recipe" list under the rules)
    await page.evaluate(() => { const d = document.querySelector('details.er-recipes-wrap'); if (d) d.open = true; });
    await settle(page, 500);
    await callout(page, [{ selector: 'details.er-recipes-wrap', n: 1 }]);
    await shotEl(page, `${G}/03-recipes`, 'details.er-recipes-wrap');

    // 04..07 the editor, on a saved rule that has two conditions
    const href = await page.locator('#er-list > li', { hasText: 'Laptop assigned to Finance' }).locator('a.er-name').getAttribute('href');
    await goto(page, `/admin/${href}`);
    await check(page, 'editor');
    await callout(page, [
      { selector: '#er-sec-trigger .er-card-h', n: 1 },
      { selector: '#er-event-info', n: 2 },
      { selector: '#er-summary', n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/04-editor-when`);
    await clearCallouts(page);

    await page.locator('#er-sec-conditions').scrollIntoViewIfNeeded();
    await callout(page, [
      { selector: '#er-builder', n: 1 },
      { selector: '#er-check', n: 2 },
    ]);
    await shotEl(page, `${G}/05-editor-if`, '#er-sec-conditions');
    await clearCallouts(page);

    await page.locator('#er-sec-action').scrollIntoViewIfNeeded();
    await callout(page, [
      { selector: '#er-action-filter', n: 1 },
      { selector: '#er-actions', n: 2 },
    ]);
    await shotEl(page, `${G}/06-editor-then`, '#er-sec-action');
    await clearCallouts(page);

    await page.locator('#er-sec-settings').scrollIntoViewIfNeeded();
    await callout(page, [
      { selector: '#rule_name', n: 1 },
      { selector: '#rule_enabled', n: 2 },
      { selector: '#rule_priority', n: 3 },
      { selector: '#rate_limit', n: 4 },
      { selector: '#stop_on_match', n: 5 },
    ]);
    await shotEl(page, `${G}/07-editor-settings`, '#er-sec-settings');
    await clearCallouts(page);

    // 08 Test drawer (dry run) and 09 History drawer
    await goto(page, '/admin/event_rules.php');
    const row = page.locator('#er-list > li', { hasText: 'Ticket assigned: email the technician' });
    await row.locator('[data-er-test]').click();
    await settle(page, 1200);
    await page.locator('.er-drawer button', { hasText: 'Run test' }).click();
    await settle(page, 2000);
    await check(page, 'test drawer');
    await shot(page, `${G}/08-test-drawer`);

    await page.keyboard.press('Escape');
    await settle(page, 500);
    await page.locator('#er-list > li', { hasText: 'SLA breached: post to chat' }).locator('[data-er-history]').click();
    await settle(page, 1500);
    await page.evaluate(() => {
      const d = document.querySelector('.er-drawer');
      const t = d && d.querySelector('table');
      if (t) { t.setAttribute('data-g-hist', '1'); const b = [...t.querySelectorAll('button')].find((x) => /Run again/.test(x.innerText)); if (b) b.setAttribute('data-g-again', '1'); const tr = [...t.querySelectorAll('td')].find((x) => /try 3 of 3/.test(x.innerText)); if (tr) tr.setAttribute('data-g-try', '1'); }
    });
    await callout(page, [{ selector: '[data-g-try]', n: 1 }, { selector: '[data-g-again]', n: 2 }]);
    await shot(page, `${G}/09-history-drawer`);

    // 10 Run log tab
    await goto(page, '/admin/automation.php?tab=log');
    await check(page, 'run log', { text: 'Run log' });
    await page.evaluate(() => { const rows = [...document.querySelectorAll('table tbody tr')]; const f = rows.find((r) => /try 3 of 3/.test(r.innerText)); if (f) f.setAttribute('data-g-fail', '1'); const t = rows.find((r) => /throttled/.test(r.innerText)); if (t) t.setAttribute('data-g-thr', '1'); });
    await callout(page, [
      { selector: 'select[name=status], .card-body select', n: 1 },
      { selector: '[data-g-fail]', n: 2 },
    ]);
    await page.setViewportSize({ width: VIEW.width, height: 1400 });
    await shot(page, `${G}/10-run-log`);
    await page.setViewportSize({ width: VIEW.width, height: VIEW.height });

    // 11 Ticket rules tab, with the "Move ticket rules to event rules" table
    await goto(page, '/admin/automation.php?tab=ticket');
    await check(page, 'ticket rules');
    await page.evaluate(() => { const r = [...document.querySelectorAll('table tbody tr')].find((x) => /can import/.test(x.innerText)); if (r) r.setAttribute('data-g-conv', '1'); });
    await tag(page, 'button', '^Import selected', 'data-g-import');
    await callout(page, [{ selector: '[data-g-conv]', n: 1 }, { selector: '[data-g-import]', n: 2 }]);
    await shot(page, `${G}/11-ticket-rules`, { fullPage: true });

    // 12 Lifecycle workflows tab
    await goto(page, '/admin/automation.php?tab=workflows');
    await check(page, 'workflows tab');
    await shot(page, `${G}/12-lifecycle-tab`);
  } catch (e) {
    failed = true;
    console.error('FAILED:', e.message);
  }
  await browser.close();
  if (failed) process.exit(1);
})();
