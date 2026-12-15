// Screenshots for docs/user-guide/32-assets.md, 33-locations-vendors-licenses-domains-certificates.md and 34-networks-racks-services-contracts-files.md (group "infrastructure").
// Needs seed/00-core.sql, 10-infrastructure.sql, 20-knowledge.php and 29-relationships.sql applied.
// ONLY=assets|orgs|net runs one section (assets: images 01-29, orgs: 31-59, net: 61-89).
// The assets section also needs seed/12-asset-trash.sql (trashed assets, public IP, interface mask/gateway/DNS).
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/infrastructure.cjs
//
// Read-only with respect to app data: it opens pop-ups and menus and may type search text, but it never
// saves, archives, links or deletes anything.

const fs = require('fs');
const path = require('path');
const { launch, login, goto, shot, callout, clearCallouts, settle, OUT } = require('../lib.cjs');

const G = 'infrastructure';
const W = 1440;
const H = 900;
const TALL = 1500;   // tall viewport for long pop-up forms

// ---------------------------------------------------------------- helpers ----
function fail(msg) { throw new Error('CAPTURE FAILED: ' + msg); }

async function check(page, { rows = 0, text = [] } = {}) {
  const body = await page.evaluate(() => document.body.innerText);
  if (/(Fatal error|Parse error|Uncaught|Warning:|Notice:|Deprecated:)/.test(body)) fail(`PHP error text on ${page.url()}`);
  if (/Nothing to see here|You don't have access|Access Denied/.test(body)) fail(`Unexpected page on ${page.url()}`);
  if (rows) {
    const n = await page.locator('table tbody tr').count();
    if (n < rows) fail(`expected at least ${rows} table rows on ${page.url()}, found ${n}`);
  }
  // innerText follows CSS text-transform (table headers are upper-cased), so compare case-insensitively
  const lower = body.toLowerCase();
  for (const t of text) if (!lower.includes(t.toLowerCase())) fail(`"${t}" not found on ${page.url()}`);
}

async function mark(locator, id) {
  const l = locator.first();
  if (!(await l.count())) fail(`cannot mark ${id}: element not found`);
  await l.evaluate((el, v) => el.setAttribute('data-ug', v), id);
  return `[data-ug="${id}"]`;
}

async function shotClip(page, name, clip) {
  const file = path.join(OUT, G, `${name}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  await page.mouse.move(2, 2);
  await settle(page, 400);
  await page.screenshot({ path: file, clip, fullPage: true });
  console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..'), file));
}

// Union of the bounding boxes of some elements, padded, in page coordinates.
async function boxOf(page, selectors, pad = 8) {
  return page.evaluate(({ selectors, pad }) => {
    let x1 = 1e9, y1 = 1e9, x2 = 0, y2 = 0;
    for (const s of selectors) {
      const el = document.querySelector(s);
      if (!el) continue;
      const r = el.getBoundingClientRect();
      x1 = Math.min(x1, r.left + scrollX); y1 = Math.min(y1, r.top + scrollY);
      x2 = Math.max(x2, r.right + scrollX); y2 = Math.max(y2, r.bottom + scrollY);
    }
    return { x: Math.max(0, x1 - pad), y: Math.max(0, y1 - pad), width: x2 - x1 + 2 * pad, height: y2 - y1 + 2 * pad };
  }, { selectors, pad });
}

async function openModal(page, trigger, { tall = false } = {}) {
  if (tall) await page.setViewportSize({ width: W, height: TALL });
  await page.locator(trigger).first().click();
  await page.waitForSelector('.modal.show .modal-content');
  await settle(page, 800);
}
async function closeModal(page) {
  await page.keyboard.press('Escape');
  await page.waitForSelector('.modal.show', { state: 'detached', timeout: 5000 }).catch(() => {});
  await page.setViewportSize({ width: W, height: H });
  await settle(page, 300);
}
async function modalTab(page, name) {
  await page.click(`.modal.show .nav-link:has-text("${name}")`);
  await settle(page, 500);
}
// Let a scrolling pop-up grow to its full height (the Relationships pop-up is longer than the window).
async function expandModal(page) {
  await page.addStyleTag({ content: '.modal.show .modal-dialog{max-height:none!important}.modal.show .modal-content{max-height:none!important;height:auto!important}.modal.show .modal-body{max-height:none!important;overflow:visible!important}' });
  await settle(page, 300);
}
const modalShot = (page, name) => shot(page, `${G}/${name}`, { selector: '.modal.show .modal-content' });

// Read ids through the UI so the script never hard-codes them.
async function deptId(page, name) {
  await goto(page, '/agent/assets.php');
  const v = await page.evaluate((n) => {
    const o = [...document.querySelectorAll('select[name=client] option')].find((x) => x.textContent.trim() === n);
    return o ? o.value : null;
  }, name);
  if (v) return v;
  await goto(page, '/agent/locations.php');
  const v2 = await page.evaluate((n) => {
    const o = [...document.querySelectorAll('select[name=client] option')].find((x) => x.textContent.trim() === n);
    return o ? o.value : null;
  }, name);
  if (!v2) fail(`department ${name} not found`);
  return v2;
}
async function assetId(page, name) {
  await goto(page, `/agent/assets.php?q=${encodeURIComponent(name)}`);
  const id = await page.evaluate((n) => {
    const tr = [...document.querySelectorAll('tr[data-asset-id]')].find((r) => r.innerText.includes(n));
    return tr ? tr.getAttribute('data-asset-id') : null;
  }, name);
  if (!id) {
    await goto(page, `/agent/assets.php?q=${encodeURIComponent(name)}&archived=1`);
    const id2 = await page.evaluate((n) => {
      const tr = [...document.querySelectorAll('tr[data-asset-id]')].find((r) => r.innerText.includes(n));
      return tr ? tr.getAttribute('data-asset-id') : null;
    }, name);
    if (!id2) fail(`asset ${name} not found`);
    return id2;
  }
  return id;
}
async function rowLinkHref(page, url, text) {
  await goto(page, url);
  const href = await page.evaluate((t) => {
    const a = [...document.querySelectorAll('tbody tr a')].find((x) => x.textContent.trim().split('\n')[0].trim() === t && /details\.php/.test(x.getAttribute('href') || ''));
    return a ? a.getAttribute('href') : null;
  }, text);
  if (!href) fail(`row link for ${text} not found on ${url}`);
  return href.startsWith('/') ? href : `/agent/${href}`;
}

// ------------------------------------------------------------------- main ----
// Sections: assets (32-assets.md, images 01-29), orgs (33-..., images 31-59), net (34-..., images 61-89).
// ONLY=assets|orgs|net runs a single section.
let N = 0;
const nx = (slug) => `${String(++N).padStart(2, '0')}-${slug}`;
const only = (process.env.ONLY || '').split(',').filter(Boolean);
const want = (k) => only.length === 0 || only.includes(k);
const WIDE = 1700;

(async () => {
  const { browser, context, page } = await launch({ width: W, height: H });
  // Sign in once and reuse the session cookies between runs (the login form allows 10 attempts per 5 minutes; a shared demo uses them up).
  const stateFile = process.env.UG_COOKIES;
  let signedIn = false;
  if (stateFile && fs.existsSync(stateFile)) {
    await context.addCookies(JSON.parse(fs.readFileSync(stateFile, 'utf8')));
    await page.goto(`${process.env.DEMO_URL || 'http://127.0.0.1:8080'}/agent/locations.php`, { waitUntil: 'domcontentloaded' });
    signedIn = !/login\.php/.test(page.url());
  }
  for (let t = 0; !signedIn && t < 15; t++) {
    await login(page, 'admin');
    signedIn = !/login\.php/.test(page.url());
    if (!signedIn) { console.log('login refused, waiting 90 s'); await page.waitForTimeout(90000); }
  }
  if (!signedIn) fail('could not sign in');
  if (stateFile) fs.writeFileSync(stateFile, JSON.stringify(await context.cookies()));

  const exec = await deptId(page, 'Executive Office');
  const prod = await deptId(page, 'Production');
  const fin = await deptId(page, 'Finance & Accounting');
  const eng = await deptId(page, 'Engineering');
  const srvId = await assetId(page, 'SRV-FILE-01');
  const finLaptopId = await assetId(page, 'LT-FIN-02');

  // =================================================== 32-assets.md ===========
  if (want('assets')) {
    N = 0;
    // 01 - the list, wide window so every column is visible
    await page.setViewportSize({ width: WIDE, height: 1000 });
    await goto(page, '/agent/assets.php?type=workstation');
    await check(page, { rows: 5, text: ['Workstations', 'Needs attention'] });
    await callout(page, [
      { selector: await mark(page.locator('.btn-toolbar .btn-group').first(), 'tabs'), n: 1 },
      { selector: await mark(page.locator('.asset-attention'), 'att'), n: 2, side: 'tr' },
      { selector: await mark(page.locator('input[name=q]').locator('xpath=..'), 'search'), n: 3 },
      { selector: await mark(page.locator('.card-tools .btn-group').first(), 'new'), n: 4, side: 'tr' },
      { selector: await mark(page.locator('#assetMoreFilters'), 'filters'), n: 5, side: 'tr' },
      { selector: await mark(page.locator('tr[data-asset-id] td[data-field=status]').first(), 'cell'), n: 6, side: 'tr' },
      { selector: await mark(page.locator('a:has-text("Archived")').first(), 'arch'), n: 7, side: 'tr' },
    ]);
    await shot(page, `${G}/${nx('assets-list')}`);
    await clearCallouts(page);

    // 02 - active filters become chips with a count and Clear all
    await goto(page, '/agent/assets.php?atype[]=Laptop&status[]=Deployed&managed=none');
    await check(page, { text: ['Clear all'] });
    await callout(page, [
      { selector: await mark(page.locator('#assetMoreFilters'), 'f2'), n: 1, side: 'tr' },
      { selector: await mark(page.locator('.filter-summary'), 'chips'), n: 2, side: 'tr' },
      { selector: await mark(page.locator('.filter-summary a:has-text("Clear all")'), 'clr'), n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/${nx('assets-filters')}`);
    await clearCallouts(page);

    // 03 - optional columns: purchase date and warranty expiry (department workspace)
    await goto(page, `/agent/assets.php?client_id=${eng}&type=workstation&show_column[]=Purchase_Date&show_column[]=Warranty_Expire`);
    await check(page, { rows: 3, text: ['Purchase Date', 'Warranty Expire'] });
    await shot(page, `${G}/${nx('assets-columns')}`);

    // 04 - inline status change (open only)
    await goto(page, '/agent/assets.php?type=workstation');
    await page.locator('tr[data-asset-id] td[data-field=status] .asset-inline-trigger').first().click();
    await page.locator('.ts-dropdown:visible').first().waitFor();
    await settle(page, 500);
    let bb = await page.locator('tr[data-asset-id]').first().boundingBox();
    await shotClip(page, nx('inline-status'), { x: 280, y: Math.max(0, bb.y - 60), width: 1380, height: 330 });
    await page.keyboard.press('Escape');

    // 05 - inline "Assigned To" search (typed text only, never saved)
    await goto(page, '/agent/assets.php?type=workstation');
    await page.locator('tr[data-asset-id] td[data-field=contact] .asset-inline-trigger').first().click();
    await page.locator('.ts-control input:visible').first().waitFor();
    await page.keyboard.type('Ma', { delay: 80 });
    await page.waitForTimeout(1200);
    bb = await page.locator('tr[data-asset-id]').first().boundingBox();
    await shotClip(page, nx('inline-assign'), { x: 280, y: Math.max(0, bb.y - 60), width: 1380, height: 470 });
    await page.keyboard.press('Escape');

    // 06 - bulk actions (department workspace shows the full menu)
    await page.setViewportSize({ width: W, height: 1100 });
    await goto(page, `/agent/assets.php?client_id=${exec}&type=workstation`);
    await page.locator('input.bulk-select').nth(0).check();
    await page.locator('input.bulk-select').nth(1).check();
    await settle(page, 300);
    await page.locator('#bulkActionButton > button').click();
    await settle(page, 400);
    await shot(page, `${G}/${nx('bulk-actions')}`);
    await page.setViewportSize({ width: W, height: H });

    // 07-10 - New Asset pop-up
    await goto(page, `/agent/assets.php?client_id=${exec}`);
    await openModal(page, 'button.ajax-modal:has-text("New Asset")', { tall: true });
    await page.evaluate(() => { const s = document.querySelector('.modal.show select[name=type]'); if (s.tomselect) s.tomselect.setValue('Laptop'); else window.jQuery(s).val('Laptop').trigger('change'); });
    await page.fill('.modal.show input[name=name]', 'LT-EXEC-09');
    await page.fill('.modal.show input[name=asset_tag]', 'SRM-0120');
    await page.fill('.modal.show input[name=make]', 'Lenovo');
    await page.fill('.modal.show input[name=model]', 'ThinkPad T14 Gen 4');
    await modalShot(page, nx('new-asset-details'));
    await modalTab(page, 'Assignment');
    await page.fill('.modal.show input[name=physical_location]', 'Executive suite, office 3');
    await modalShot(page, nx('new-asset-assignment'));
    await modalTab(page, 'Network');
    await modalShot(page, nx('new-asset-network'));
    await modalTab(page, 'Purchase');
    await modalShot(page, nx('new-asset-purchase'));
    await closeModal(page);

    // 11 - import
    await goto(page, `/agent/assets.php?client_id=${exec}`);
    await page.locator('.card-tools .dropdown-toggle-split').first().click();
    await page.locator('a.dropdown-item:has-text("Import")').first().click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 600);
    await modalShot(page, nx('import-assets'));
    await closeModal(page);

    // 12 - asset page tour: a server linked to an endpoint-management device (seeded example data)
    await page.setViewportSize({ width: WIDE, height: 1000 });
    await goto(page, `/agent/asset_details.php?client_id=${exec}&asset_id=${srvId}`);
    await check(page, { text: ['SRV-FILE-01', 'Interfaces', 'Network'] });
    const hasStrip = (await page.locator('.asset-devstrip .dev-seg, .rmm-strip, .asset-devstrip').count()) > 0;
    const calls = [
      { selector: await mark(page.locator('.asset-actions .btn-primary').first(), 'anew'), n: 1, side: 'tl' },
      { selector: await mark(page.locator('.asset-actions .btn-outline-primary').first(), 'alink'), n: 2, side: 'tr' },
      { selector: await mark(page.locator('#asset-details-content .asset-side > .card').first(), 'aleft'), n: 4, side: 'tr' },
    ];
    if (await page.locator('.asset-devstrip .dev-seg').count()) calls.push({ selector: await mark(page.locator('.asset-devstrip .dev-seg').first(), 'astrip'), n: 3, side: 'tl' });
    if (await page.locator('#rmmDetailTabs').count()) calls.push({ selector: await mark(page.locator('#rmmDetailTabs'), 'atabs'), n: 5, side: 'tr' });
    if (await page.locator('.asset-lifecycle').count()) calls.push({ selector: await mark(page.locator('.asset-lifecycle .dropdown > button'), 'amanage'), n: 6, side: 'br' });
    await callout(page, calls);
    await shot(page, `${G}/${nx('asset-page')}`);
    await clearCallouts(page);

    // 13 - interfaces, credentials and linked items further down (tall window so the whole page is laid out)
    await page.setViewportSize({ width: WIDE, height: 3400 });
    await goto(page, `/agent/asset_details.php?client_id=${exec}&asset_id=${srvId}`);
    const span = await page.evaluate(() => {
      const cards = [...document.querySelectorAll('#asset-details-content .card')].filter((c) => c.getBoundingClientRect().height > 0);
      const find = (re) => cards.find((c) => re.test((c.querySelector('.card-title') || {}).textContent || ''));
      const a = find(/Interfaces/), b = find(/Linked Services/);
      if (!a || !b) return null;
      const ar = a.getBoundingClientRect(), br = b.getBoundingClientRect();
      return { y1: ar.top + scrollY, y2: br.bottom + scrollY, x: ar.left, w: ar.width };
    });
    if (!span) fail('linked cards not found on asset page');
    await shotClip(page, nx('asset-linked-items'), { x: span.x - 8, y: span.y1 - 10, width: span.w + 16, height: span.y2 - span.y1 + 20 });

    // 13a - the Network card (public IP, LAN IP); it is shot below as image 23 (see the end of this section)
    // 14 - Relationships: since 26.10.84 a button in the Edit pop-up opens it as a pop-up (links, vendors with roles, referenced-by, impact)
    await page.setViewportSize({ width: W, height: 1500 });
    await goto(page, `/agent/asset_details.php?client_id=${exec}&asset_id=${srvId}`);
    await page.locator('#asset-details-content button.ajax-modal[data-modal-url*="asset_edit"]').first().click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 800);
    await page.locator('.modal.show .modal-footer button:has-text("Relationships")').click();
    await page.waitForFunction(() => document.querySelectorAll('.modal.show #relationships-card').length > 0, null, { timeout: 15000 });
    await settle(page, 900);
    await expandModal(page);
    await page.locator('.modal.show').last().evaluate((el) => el.setAttribute('data-ug', 'relmodal'));
    await shot(page, `${G}/${nx('asset-relationships')}`, { selector: '[data-ug="relmodal"] .modal-content' });
    await closeModal(page);
    await page.keyboard.press('Escape');
    await settle(page, 300);
    await page.setViewportSize({ width: WIDE, height: 3400 });
    await goto(page, `/agent/asset_details.php?client_id=${exec}&asset_id=${srvId}`);

    // 15 - the device strip and the tabs for an endpoint-managed asset
    await page.evaluate(() => window.scrollTo(0, 0));
    const stripBox = await boxOf(page, ['.asset-topbar', '#rmmDetailTabs'], 10);
    await shotClip(page, nx('asset-device-strip'), { x: stripBox.x, y: stripBox.y, width: stripBox.width, height: Math.min(stripBox.height + 330, 700) });
    await page.setViewportSize({ width: W, height: H });

    // 16 - the Link item pop-up (Relationships)
    await goto(page, `/agent/asset_details.php?client_id=${exec}&asset_id=${srvId}`);
    await page.locator('#asset-details-content button.ajax-modal[data-modal-url*="asset_edit"]').first().click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 800);
    await page.locator('.modal.show .modal-footer button:has-text("Relationships")').click();
    await page.waitForFunction(() => document.querySelectorAll('.modal.show #relationships-card').length > 0, null, { timeout: 15000 });
    await settle(page, 800);
    // in the pop-up the "Link item" form is inline at the foot (no second pop-up)
    await page.setViewportSize({ width: W, height: 1700 });
    await expandModal(page);
    await page.selectOption('.modal.show select[name=link_type]', 'depends_on').catch(() => {});
    await page.selectOption('.modal.show select[name=dst_type]', 'asset').catch(() => {});
    await page.fill('.modal.show input[data-rel-search]', 'SW-CORE').catch(() => {});
    await page.waitForTimeout(1500);
    await callout(page, [
      { selector: await mark(page.locator('.modal.show select[name=link_type]'), 'lt'), n: 1 },
      { selector: await mark(page.locator('.modal.show select[name=dst_type]'), 'dt'), n: 2 },
      { selector: await mark(page.locator('.modal.show input[data-rel-search]'), 'ls'), n: 3 },
      { selector: await mark(page.locator('.modal.show select[name=dst_id]'), 'lr'), n: 4, side: 'tr' },
    ]);
    await page.locator('.modal.show').last().evaluate((el) => el.setAttribute('data-ug', 'relmodal'));
    await shot(page, `${G}/${nx('link-item')}`, { selector: '[data-ug="relmodal"] .modal-content' });
    await clearCallouts(page);
    await closeModal(page);

    // 17 - the Link menu
    await goto(page, `/agent/asset_details.php?client_id=${exec}&asset_id=${srvId}`);
    await page.locator('.asset-actions .btn-outline-primary').first().click();
    await settle(page, 400);
    bb = await page.locator('.asset-actions').first().boundingBox();
    await shotClip(page, nx('asset-link-menu'), { x: Math.max(0, bb.x - 260), y: bb.y - 10, width: 560, height: 300 });
    await page.keyboard.press('Escape');

    // 18 - assignment history (laptop that changed hands)
    await goto(page, `/agent/asset_details.php?client_id=${fin}&asset_id=${finLaptopId}`);
    await check(page, { text: ['Assignment History'] });
    const ah = await page.evaluate(() => {
      const cs = [...document.querySelectorAll('.card')].filter((c) => /Assignment/.test((c.querySelector('.card-header, h5, h3') || {}).textContent || ''));
      if (!cs.length) return null;
      let y1 = 1e9, y2 = 0, x1 = 1e9, x2 = 0;
      for (const c of cs) { const r = c.getBoundingClientRect(); y1 = Math.min(y1, r.top + scrollY); y2 = Math.max(y2, r.bottom + scrollY); x1 = Math.min(x1, r.left); x2 = Math.max(x2, r.right); }
      return { x: x1 - 8, y: y1 - 8, width: x2 - x1 + 16, height: y2 - y1 + 16 };
    });
    if (!ah) fail('assignment cards not found');
    await shotClip(page, nx('asset-assignment-history'), ah);

    // 19 - Edit Asset pop-up, History tab
    await goto(page, `/agent/asset_details.php?client_id=${exec}&asset_id=${srvId}`);
    await page.locator('#asset-details-content button.ajax-modal[data-modal-url*="asset_edit"]').first().click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 800);
    await modalTab(page, 'History');
    await modalShot(page, nx('edit-asset-history'));
    await closeModal(page);

    // 20 - archived assets with the row menu open
    await goto(page, `/agent/assets.php?client_id=${fin}&archived=1`);
    await check(page, { rows: 1, text: ['LT-OLD-03'] });
    await page.locator('tbody tr').first().locator('button:has(.fa-ellipsis-h)').click();
    await settle(page, 400);
    await shot(page, `${G}/${nx('archived-assets')}`);
    await page.keyboard.press('Escape');

    // 21 - Asset Trash (needs seed/12-asset-trash.sql)
    N = 20;
    await page.setViewportSize({ width: WIDE, height: 700 });
    await goto(page, '/agent/asset_trash.php');
    await check(page, { text: ['Asset Trash', 'LT-FIN-OLD-05', 'Days left'] });
    await callout(page, [
      { selector: await mark(page.locator('#assetTrash .card-body > p').first(), 'tnote'), n: 1, side: 'tr' },
      { selector: await mark(page.locator('#trashBulkBar'), 'tbar'), n: 2, side: 'tr' },
      { selector: await mark(page.locator('#trashTable tbody tr').first(), 'trow'), n: 3, side: 'tl' },
      { selector: await mark(page.locator('#trashTable tbody tr').first().locator('td').nth(6), 'tdays'), n: 4, side: 'tr' },
      { selector: await mark(page.locator('[data-trash-status] .badge').first(), 'twait'), n: 5, side: 'tr' },
      { selector: await mark(page.locator('#trashTable tbody tr').first().locator('td').last(), 'tact'), n: 6, side: 'tr' },
    ]);
    await shot(page, `${G}/${nx('asset-trash')}`);
    await clearCallouts(page);

    // 22 - the Manage menu of an asset that has an endpoint agent (open only)
    const agentLaptopId = await assetId(page, 'LT-FIN-32');
    await page.setViewportSize({ width: WIDE, height: 1000 });
    await goto(page, `/agent/asset_details.php?client_id=${fin}&asset_id=${agentLaptopId}`);
    await page.locator('.asset-lifecycle .dropdown > button').first().click();
    await page.waitForSelector('.asset-lifecycle .dropdown-menu.show');
    await settle(page, 400);
    const mb = await boxOf(page, ['.asset-topbar', '.asset-lifecycle .dropdown-menu.show'], 6);
    await shotClip(page, nx('asset-manage-menu'), { x: mb.x, y: mb.y, width: mb.width, height: mb.height });
    await page.keyboard.press('Escape');

    // 23 - the Network card (public IP from the RMM, LAN IP)
    await goto(page, `/agent/asset_details.php?client_id=${exec}&asset_id=${srvId}`);
    const netCard = page.locator('#asset-details-content .card:has(.card-title:text-is("Network"))').first();
    if (!(await netCard.count())) fail('Network card not found on the asset page');
    await callout(page, [
      { selector: await mark(netCard.locator('code').first(), 'npub'), n: 1, side: 'tr' },
      { selector: await mark(netCard.locator('code').last(), 'nlan'), n: 2, side: 'tr' },
    ]);
    const nb = await netCard.boundingBox();
    await shotClip(page, nx('asset-network-card'), { x: nb.x - 8, y: nb.y - 8, width: nb.width + 16, height: nb.height + 16 });
    await clearCallouts(page);

    // 24 - interface form with subnet mask, gateway and DNS (opened for NIC1, never saved)
    await page.setViewportSize({ width: W, height: TALL });
    await goto(page, `/agent/asset_details.php?client_id=${exec}&asset_id=${srvId}`);
    await page.locator('a.ajax-modal[data-modal-url*="asset_interface_edit"]', { hasText: 'NIC1' }).first().click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 800);
    await modalTab(page, 'Network');
    await modalShot(page, nx('interface-form'));
    await closeModal(page);

    // 25 - Move to Trash confirmation (typed name, never submitted)
    await page.setViewportSize({ width: WIDE, height: 1000 });
    await goto(page, `/agent/asset_details.php?client_id=${fin}&asset_id=${finLaptopId}`);
    await page.locator('.asset-lifecycle .dropdown > button').first().click();
    await page.locator('.asset-lifecycle a[data-lc-do="delete"]').click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 700);
    await modalShot(page, nx('trash-confirm'));
    await closeModal(page);
    await page.setViewportSize({ width: W, height: H });
  }

  // ============================================ 33-locations-... .md ========
  if (want('orgs')) {
    N = 30;
    // 31 - Infrastructure group in the sidebar
    await goto(page, '/agent/locations.php');
    const navBox = await page.locator('#nav-group-infrastructure').locator('xpath=..').boundingBox();
    await shotClip(page, nx('sidebar-infrastructure'), { x: 0, y: navBox.y - 6, width: 256, height: navBox.height + 12 });

    // 32 - locations list
    await goto(page, '/agent/locations.php');
    await check(page, { rows: 3, text: ['Headquarters - Madison'] });
    await callout(page, [
      { selector: await mark(page.locator('.card-tools .btn-group').first(), 'lnew'), n: 1, side: 'tr' },
      { selector: await mark(page.locator('table tbody tr').first().locator('td').nth(1), 'lname'), n: 2 },
      { selector: await mark(page.locator('table tbody tr').first().locator('td').nth(4), 'lwan'), n: 3 },
      { selector: await mark(page.locator('table tbody tr').first().locator('td').nth(5), 'lhours'), n: 4 },
      { selector: await mark(page.locator('table tbody tr').first().locator('td').nth(6), 'ldept'), n: 5 },
    ]);
    await shot(page, `${G}/${nx('locations-list')}`);
    await clearCallouts(page);

    // 33 - location pop-up, Departments tab
    await openModal(page, 'button.ajax-modal:has-text("New Location")');
    await modalTab(page, 'Departments');
    await page.locator('.modal.show input[name="departments[]"]').nth(1).check();
    await page.locator('.modal.show input[name="departments[]"]').nth(2).check();
    await modalShot(page, nx('location-departments'));
    await closeModal(page);

    // 34 - vendors list
    await goto(page, '/agent/vendors.php');
    await check(page, { rows: 4, text: ['Lakeshore Technology Partners'] });
    await callout(page, [
      { selector: await mark(page.locator('.card-tools .btn-group').first(), 'vnew'), n: 1, side: 'tr' },
      { selector: await mark(page.locator('tbody tr').first().locator('td').nth(1), 'vname'), n: 2 },
      { selector: await mark(page.locator('tbody tr').first().locator('td').nth(3), 'vcontact'), n: 3 },
      { selector: await mark(page.locator('tbody tr', { hasText: 'NameHarbor' }).first().locator('.badge:has-text("Shared")'), 'vshared'), n: 4, side: 'tr' },
      { selector: await mark(page.locator('a.btn:has-text("Shared")').first(), 'vsharedbtn'), n: 5, side: 'tl' },
    ]);
    await shot(page, `${G}/${nx('vendors-list')}`);
    await clearCallouts(page);

    // 35 - vendor page
    const vHref = await page.evaluate(() => { const a = [...document.querySelectorAll('tbody tr a')].find((x) => /vendor_details\.php/.test(x.getAttribute('href') || '') ); return a ? a.getAttribute('href') : null; });
    if (vHref) {
      await goto(page, `/agent/${vHref}`);
      await check(page, { text: ['Vendor'] });
      await shot(page, `${G}/${nx('vendor-page')}`, { fullPage: true });
    } else {
      await page.locator('tbody tr a.ajax-modal', { hasText: 'Lakeshore' }).first().click();
      await page.waitForSelector('.modal.show .modal-content');
      await settle(page, 600);
      await modalShot(page, nx('vendor-page'));
      await closeModal(page);
    }

    // 36 - New Vendor pop-up (Details tab)
    await goto(page, '/agent/vendors.php');
    await openModal(page, 'button.ajax-modal:has-text("New Vendor")', { tall: true });
    await page.fill('.modal.show input[name=name]', 'Northgate Cabling');
    await page.fill('.modal.show input[name=description]', 'Structured cabling contractor');
    await page.fill('.modal.show input[name=account_number]', 'NGC-2210');
    await modalShot(page, nx('new-vendor'));
    await closeModal(page);

    // 37 - licenses list
    await goto(page, '/agent/software.php');
    await check(page, { rows: 5, text: ['Microsoft 365 Business Premium', 'Adobe Acrobat Pro'] });
    await callout(page, [
      { selector: await mark(page.locator('tbody tr', { hasText: 'Microsoft 365' }).locator('td').nth(3), 'sseat'), n: 1, side: 'tl' },
      { selector: await mark(page.locator('tbody tr', { hasText: 'Adobe Acrobat' }).locator('td').nth(4), 'ssoon'), n: 2, side: 'tl' },
      { selector: await mark(page.locator('tbody tr', { hasText: 'Creative Cloud' }).locator('td').nth(4), 'sgone'), n: 3, side: 'tl' },
    ]);
    await shot(page, `${G}/${nx('licenses-list')}`);
    await clearCallouts(page);

    // 38, 39 - New License pop-up (department workspace has the Devices and Users tabs)
    await goto(page, `/agent/software.php?client_id=${eng}`);
    await openModal(page, 'button.ajax-modal:has-text("New License")', { tall: true });
    await modalTab(page, 'Licensing');
    await page.evaluate(() => window.jQuery('.modal.show select[name=license_type]').val('Device').trigger('change'));
    await page.fill('.modal.show input[name=seats]', '4');
    await page.fill('.modal.show input[name=key]', 'DEMO-XXXXX-XXXXX');
    await modalShot(page, nx('new-license-licensing'));
    await modalTab(page, 'Devices');
    await page.locator('.modal.show input.asset-checkbox').first().check();
    await modalShot(page, nx('new-license-devices'));
    await closeModal(page);

    // 40 - domains list (wide window: the Domain column is narrow otherwise)
    await page.setViewportSize({ width: WIDE, height: 1000 });
    await goto(page, '/agent/domains.php');
    await check(page, { rows: 4, text: ['summitridge.example'] });
    await callout(page, [
      { selector: await mark(page.locator('tbody tr', { hasText: 'summitridge.example' }).filter({ hasText: 'NameHarbor' }).first().locator('td').nth(2), 'dreg'), n: 1 },
      { selector: await mark(page.locator('tbody tr.table-warning, tbody tr').first().locator('td').nth(6), 'dexp'), n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/${nx('domains-list')}`);
    await clearCallouts(page);
    await page.setViewportSize({ width: W, height: H });

    // 41 - domain details
    await goto(page, await rowLinkHref(page, '/agent/domains.php?q=summitridge.example', 'summitridge.example'));
    await check(page, { text: ['WHOIS & DNS Records'] });
    await shot(page, `${G}/${nx('domain-details')}`, { fullPage: true });

    // 42 - New Domain pop-up
    await goto(page, `/agent/domains.php?client_id=${exec}`);
    await openModal(page, 'button.ajax-modal:has-text("New Domain")', { tall: true });
    await page.fill('.modal.show input[name=name]', 'summitridge-events.example');
    await page.fill('.modal.show input[name=description]', 'Trade show microsite');
    await modalShot(page, nx('new-domain'));
    await closeModal(page);

    // 43 - certificates list
    await goto(page, '/agent/certificates.php');
    await check(page, { rows: 4, text: ['Employee portal'] });
    await callout(page, [
      { selector: await mark(page.locator('tbody tr', { hasText: 'Employee portal' }).locator('td').nth(4), 'cexp'), n: 1, side: 'tr' },
      { selector: await mark(page.locator('tbody tr', { hasText: 'Legacy reports' }).locator('td').nth(4), 'cold'), n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/${nx('certificates-list')}`);
    await clearCallouts(page);

    // 44 - certificate details
    await goto(page, await rowLinkHref(page, '/agent/certificates.php?q=Employee', 'Employee portal'));
    await check(page, { text: ['Public Key'] });
    await shot(page, `${G}/${nx('certificate-details')}`, { fullPage: true });

    // 45 - New Certificate pop-up, Certificate tab
    await goto(page, `/agent/certificates.php?client_id=${exec}`);
    await openModal(page, 'button.ajax-modal:has-text("New Certificate")', { tall: true });
    await page.fill('.modal.show input[name=name]', 'Intranet wiki');
    await modalTab(page, 'Certificate');
    await page.fill('.modal.show input[name=domain]', 'wiki.summitridge.example');
    await page.fill('.modal.show input[name=issued_by]', 'Harbor Trust CA');
    await modalShot(page, nx('new-certificate'));
    await closeModal(page);

    // 46 - the row menu of a domain, with Relationships; 47 - the Relationships pop-up for a service-less record (software)
    await goto(page, '/agent/software.php');
    await page.locator('tbody tr', { hasText: 'Windows Server' }).locator('button[data-bs-toggle=dropdown]').click();
    await page.waitForSelector('.dropdown-menu.show');
    await callout(page, [{ selector: await mark(page.locator('.dropdown-menu.show a:has-text("Relationships")'), 'srel'), n: 1, side: 'tl' }]);
    await shot(page, `${G}/${nx('license-row-menu')}`, { keepHover: true });
    await clearCallouts(page);
    await page.locator('.dropdown-menu.show a:has-text("Relationships")').click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 900);
    await modalShot(page, nx('license-relationships'));
    await closeModal(page);

    // 48 - Edit Location pop-up, Contact tab with the WAN IP field
    N = 47;
    await goto(page, '/agent/locations.php');
    await page.locator('tbody tr', { hasText: 'Headquarters - Madison' }).locator('button[data-bs-toggle=dropdown]').click();
    await page.locator('.dropdown-menu.show a:has-text("Edit")').first().click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 800);
    await modalTab(page, 'Contact');
    await callout(page, [{ selector: await mark(page.locator('.modal.show input[name=wan_ip]'), 'wanfield'), n: 1, side: 'tr' }]);
    await modalShot(page, nx('location-edit-wan-ip'));
    await clearCallouts(page);
    await closeModal(page);

    // 49 - Edit Vendor pop-up of a central vendor: the shared switch and the Relationships button
    await goto(page, '/agent/vendors.php');
    await page.locator('tbody tr', { hasText: 'NameHarbor' }).locator('button[data-bs-toggle=dropdown]').click();
    await page.locator('.dropdown-menu.show a:has-text("Edit")').first().click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 800);
    await callout(page, [
      { selector: await mark(page.locator('.modal.show #vendorSharedToggle').locator('xpath=..'), 'vshare'), n: 1, side: 'tr' },
      { selector: await mark(page.locator('.modal.show button:has-text("Relationships")'), 'vrelbtn'), n: 2, side: 'tl' },
    ]);
    await modalShot(page, nx('vendor-edit-shared'));
    await clearCallouts(page);
    await closeModal(page);

    // 50 - a department's Vendors tab: central shared vendors read-only, marked Central
    await goto(page, `/agent/vendors.php?client_id=${exec}`);
    await check(page, { text: ['Central'] });
    await shot(page, `${G}/${nx('vendors-department-central')}`);

    // 51 - Edit Domain pop-up with the Relationships button
    await goto(page, '/agent/domains.php?q=summitridge.example');
    await page.locator('tbody tr').first().locator('button[data-bs-toggle=dropdown]').click();
    await page.locator('.dropdown-menu.show a:has-text("Edit")').first().click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 900);
    await callout(page, [{ selector: await mark(page.locator('.modal.show button:has-text("Relationships")'), 'drel'), n: 1, side: 'tl' }]);
    await modalShot(page, nx('domain-edit-relationships'));
    await clearCallouts(page);
    await closeModal(page);
  }

  // ============================================ 34-networks-... .md =========
  if (want('net')) {
    N = 60;
    // 61 - department workspace sidebar, Documentation group
    await page.setViewportSize({ width: W, height: 1200 });
    await goto(page, `/agent/networks.php?client_id=${exec}`);
    await callout(page, [
      { selector: await mark(page.locator('aside a:has-text("Networks")').first(), 'snets'), n: 1, side: 'tr' },
      { selector: await mark(page.locator('aside a:has-text("Racks")').first(), 'sracks'), n: 2, side: 'tr' },
      { selector: await mark(page.locator('aside a:has-text("Services")').first(), 'ssvc'), n: 3, side: 'tr' },
      { selector: await mark(page.locator('aside a:has-text("Contracts")').first(), 'scon'), n: 4, side: 'tr' },
      { selector: await mark(page.locator('aside a:has-text("Files")').first(), 'sfiles'), n: 5, side: 'tr' },
    ]);
    await shotClip(page, nx('department-sidebar'), { x: 0, y: 70, width: 256, height: 1130 });
    await clearCallouts(page);
    await page.setViewportSize({ width: W, height: H });

    // 62 - networks list
    await goto(page, `/agent/networks.php?client_id=${exec}`);
    await check(page, { rows: 2, text: ['HQ Offices'] });
    await shot(page, `${G}/${nx('networks-list')}`);

    // 63 - New Network pop-up, Network tab
    await openModal(page, 'button.ajax-modal:has-text("New Network")', { tall: true });
    await page.fill('.modal.show input[name=name]', 'HQ Guest Wi-Fi');
    await modalTab(page, 'Network');
    await page.fill('.modal.show input[name=vlan]', '30');
    await page.fill('.modal.show input[name=network]', '10.10.30.0/24');
    await page.fill('.modal.show input[name=gateway]', '10.10.30.1');
    await page.fill('.modal.show input[name=dhcp_range]', '10.10.30.100-10.10.30.250');
    await modalShot(page, nx('new-network'));
    await closeModal(page);

    // 64 - rack
    await goto(page, `/agent/racks.php?client_id=${exec}`);
    await check(page, { text: ['HQ Server Room - Rack A'] });
    const rackCard = page.locator('.card.card-dark .card.card-dark').first();
    const rmark = await mark(rackCard, 'rack');
    await shot(page, `${G}/${nx('rack')}`, { selector: rmark });

    // 65 - Add Device to rack
    await rackCard.locator('button[data-bs-toggle=dropdown]').first().click();
    await page.locator('a.dropdown-item:has-text("Add Device")').first().click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 700);
    await page.fill('.modal.show input[name=unit_start]', '4').catch(() => {});
    await modalShot(page, nx('rack-add-device'));
    await closeModal(page);

    // 66 - New Rack: the Model field is saved now
    await goto(page, `/agent/racks.php?client_id=${exec}`);
    await openModal(page, 'button.ajax-modal:has-text("New Rack")', { tall: true });
    await page.fill('.modal.show input[name=name]', 'IDF Closet Rack').catch(() => {});
    await modalShot(page, nx('new-rack'));
    await closeModal(page);

    // 67 - services list
    await goto(page, `/agent/services.php?client_id=${exec}`);
    await check(page, { rows: 3, text: ['Company File Shares'] });
    await shot(page, `${G}/${nx('services-list')}`);

    // 68 - service details pop-up
    await page.locator('tbody tr a.ajax-modal', { hasText: 'Company File Shares' }).first().click();
    await page.waitForSelector('.modal.show .modal-content');
    await settle(page, 800);
    await modalShot(page, nx('service-details'));
    await closeModal(page);

    // 69 - contracts list (Production has a contract that is due for renewal)
    await goto(page, `/agent/contracts.php?client_id=${prod}`);
    await check(page, { rows: 1, text: ['Production Floor Support SLA', 'Due in'] });
    await callout(page, [
      { selector: await mark(page.locator('tbody tr').first().locator('td').nth(5), 'csla'), n: 1, side: 'tl' },
      { selector: await mark(page.locator('tbody tr').first().locator('td').nth(8), 'cren'), n: 2, side: 'tl' },
      { selector: await mark(page.locator('tbody tr').first().locator('td').last(), 'cact'), n: 3, side: 'tl' },
    ]);
    await shot(page, `${G}/${nx('contracts-list')}`);
    await clearCallouts(page);

    // 70 - the contract row menu
    await page.locator('tbody tr').first().locator('button[aria-label="Contract actions"]').click();
    await page.waitForSelector('.dropdown-menu.show');
    await shot(page, `${G}/${nx('contract-row-menu')}`, { keepHover: true });
    await page.keyboard.press('Escape');

    // 71 - New Contract pop-up
    await goto(page, `/agent/contracts.php?client_id=${prod}`);
    await openModal(page, 'button.ajax-modal:has-text("New Contract")', { tall: true });
    await page.fill('.modal.show input[name=contract_name]', 'Quality Lab Support SLA');
    await modalShot(page, nx('new-contract'));
    await closeModal(page);

    // 72 - files page
    await goto(page, `/agent/files.php?client_id=${exec}`);
    await check(page, { text: ['Network Diagrams', 'Runbooks'] });
    await shot(page, `${G}/${nx('files-page')}`);

    // 73 - the New menu on the Files page, inside a folder
    await page.locator('.nav-pills a:has-text("Runbooks")').first().click();
    await settle(page, 800);
    await page.locator('.card-tools .dropdown-toggle').first().click();
    await settle(page, 400);
    await shot(page, `${G}/${nx('files-new-menu')}`);
    await page.keyboard.press('Escape');

    // 74 - company-wide Networks list (company-wide rail)
    await goto(page, '/agent/networks.php');
    await check(page, { text: ['Networks'] });
    await shot(page, `${G}/${nx('networks-company-wide')}`);
  }

  await browser.close();
  console.log('done');
})().catch((e) => { console.error(e); process.exit(1); });
