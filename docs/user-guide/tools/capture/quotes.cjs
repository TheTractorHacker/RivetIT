// Screenshots for docs/user-guide/35-price-quotes.md (group "quotes").
// Needs seed/00-core.sql and seed/11-price-quotes.sql applied.
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/quotes.cjs
//
// Read-only: it opens pages, dialogs and menus and never saves anything.

const { launch, login, goto, shot, callout, clearCallouts, settle } = require('../lib.cjs');

const G = 'quotes';
let n = 0;
const next = (slug) => `${G}/${String(++n).padStart(2, '0')}-${slug}`;
const MODAL = '.modal.show .modal-content';

async function check(page, text = []) {
  const body = await page.locator('body').innerText();
  if (/(Fatal error|Parse error|Uncaught|Warning:|Notice:|Deprecated:|Undefined )/.test(body)) throw new Error(`PHP problem on ${page.url()}`);
  for (const t of text) if (!body.toLowerCase().includes(t.toLowerCase())) throw new Error(`"${t}" not found on ${page.url()}`);
}
async function mark(locator, id) {
  if (!(await locator.count())) throw new Error(`cannot mark ${id}`);
  await locator.first().evaluate((el, v) => el.setAttribute('data-ug', v), id);
  return `[data-ug="${id}"]`;
}
async function waitModal(page) {
  await page.waitForSelector(MODAL);
  await settle(page, 900);
}
async function closeModal(page) {
  await page.keyboard.press('Escape');
  await page.waitForSelector('.modal.show', { state: 'detached', timeout: 5000 }).catch(() => {});
  await settle(page, 300);
}
async function quoteHref(page, title) {
  await goto(page, `/agent/price_quotes.php?q=${encodeURIComponent(title)}`);
  const href = await page.evaluate((t) => {
    const a = [...document.querySelectorAll('tbody tr td a')].find((x) => x.textContent.trim() === t);
    return a ? a.getAttribute('href') : null;
  }, title);
  if (!href) throw new Error(`quote ${title} not found - was seed/11-price-quotes.sql applied?`);
  return `/agent/${href}`;
}

(async () => {
  const { browser, page } = await launch();
  try {
    await login(page, 'admin');

    // 01 - the list with the pipeline strip
    await goto(page, '/agent/price_quotes.php');
    await check(page, ['Price Quotes', 'Engineering workstation refresh', 'quoted']);
    await callout(page, [
      { selector: await mark(page.locator('button:has-text("New Quote")'), 'nq'), n: 1, side: 'tl' },
      { selector: await mark(page.locator('input[name=q]'), 'q'), n: 2 },
      { selector: await mark(page.locator('a:has-text("Archived")').first(), 'arch'), n: 3, side: 'tr' },
      { selector: await mark(page.locator('#quotePipeline'), 'pipe'), n: 4, side: 'tl' },
      { selector: await mark(page.locator('tbody tr').first().locator('.badge'), 'badge'), n: 5, side: 'tr' },
      { selector: await mark(page.locator('tbody tr').first().locator('td').nth(3), 'tot'), n: 6, side: 'tl' },
    ]);
    await shot(page, next('quotes-list'));
    await clearCallouts(page);

    // 02 - filtered to Sent by clicking the strip
    await page.locator('#quotePipeline a:has-text("Sent")').click();
    await settle(page, 600);
    await check(page, ['Showing Sent quotes']);
    await callout(page, [
      { selector: await mark(page.locator('#quotePipeline a:has-text("Sent")'), 'sent'), n: 1, side: 'tl' },
      { selector: await mark(page.locator('p:has-text("Showing Sent quotes") a'), 'showall'), n: 2, side: 'tr' },
    ]);
    await shot(page, next('quotes-filtered'));
    await clearCallouts(page);

    // 03 - the row menu
    await goto(page, '/agent/price_quotes.php');
    await page.locator('tbody tr').first().locator('button[data-bs-toggle=dropdown]').click();
    await page.waitForSelector('.dropdown-menu.show');
    await callout(page, [
      { selector: await mark(page.locator('.dropdown-menu.show a:has-text("Open")'), 'open'), n: 1, side: 'tl' },
      { selector: await mark(page.locator('.dropdown-menu.show a:has-text("Archive")'), 'archive'), n: 2, side: 'tl' },
    ]);
    await shot(page, next('quotes-row-menu'), { keepHover: true });
    await clearCallouts(page);
    await page.keyboard.press('Escape');

    // 04 - New Quote
    await goto(page, '/agent/price_quotes.php');
    await page.click('button:has-text("New Quote")');
    await waitModal(page);
    await page.evaluate(() => { const s = document.querySelector('.modal.show select[name=client_id]'); if (s && s.tomselect) s.tomselect.setValue(''); });
    await page.fill(`${MODAL} input[name=title]`, 'Plant break-room kiosk PC');
    await page.fill(`${MODAL} textarea[name=description]`, 'One small-form-factor PC with a wall mount for the plant break room.');
    await callout(page, [
      { selector: await mark(page.locator(`${MODAL} .input-group:has(select[name=client_id])`), 'dep'), n: 1 },
      { selector: await mark(page.locator(`${MODAL} input[name=title]`), 'title'), n: 2 },
      { selector: await mark(page.locator(`${MODAL} textarea[name=description]`), 'desc'), n: 3 },
    ]);
    await shot(page, next('new-quote'), { selector: MODAL });
    await clearCallouts(page);
    await closeModal(page);

    // 05 - a quote page (Sent): details, status strip, line items
    const href = await quoteHref(page, 'Engineering workstation refresh');
    await page.setViewportSize({ width: 1440, height: 1000 });
    await goto(page, href);
    await check(page, ['Line Items', 'Where is this quote?', 'Total']);
    await callout(page, [
      { selector: await mark(page.locator('.card-tools a:has-text("Print / PDF")'), 'print'), n: 1, side: 'tl' },
      { selector: await mark(page.locator('.card-tools button:has-text("Edit")'), 'edit'), n: 2, side: 'tr' },
      { selector: await mark(page.locator('.btn-group[aria-label="Quote status"]'), 'status'), n: 3, side: 'tl' },
      { selector: await mark(page.locator('table thead'), 'thead'), n: 4, side: 'tl' },
      { selector: await mark(page.locator('tbody tr').first().locator('td').last(), 'rowact'), n: 5, side: 'tr' },
      { selector: await mark(page.locator('tfoot tr'), 'total'), n: 6, side: 'tl' },
    ]);
    await shot(page, next('quote-page'));
    await clearCallouts(page);

    // 06 - the add-line form at the foot of the page
    const addForm = page.locator('form:has(button[name=add_price_quote_item])').first();
    await addForm.locator('input[name=description]').fill('Extended on-site setup');
    await addForm.locator('input[name=quantity]').fill('1');
    await addForm.locator('input[name=unit_price]').fill('180.00');
    await callout(page, [
      { selector: await mark(addForm.locator('input[name=description]'), 'ad'), n: 1 },
      { selector: await mark(addForm.locator('input[name=quantity]'), 'aq'), n: 2 },
      { selector: await mark(addForm.locator('input[name=unit_price]'), 'ap'), n: 3 },
      { selector: await mark(addForm.locator('button[name=add_price_quote_item]'), 'ab'), n: 4, side: 'tr' },
    ]);
    await shot(page, next('add-line-item'), { selector: '.card:has(h3:has-text("Line Items"))' });
    await clearCallouts(page);

    // 07 - Edit Line Item
    await goto(page, href);
    await page.locator('tbody tr').first().locator('a[title=Edit]').click();
    await waitModal(page);
    await shot(page, next('edit-line-item'), { selector: MODAL });
    await closeModal(page);

    // 08 - Edit Price Quote
    await page.locator('.card-tools button:has-text("Edit")').click();
    await waitModal(page);
    await shot(page, next('edit-quote'), { selector: MODAL });
    await closeModal(page);

    // 09 - a Draft quote shows the Draft state and the hint under the status buttons
    const href2 = await quoteHref(page, 'Finance laptop replacements');
    await goto(page, href2);
    await check(page, ['Draft']);
    await shot(page, next('draft-quote'));

    // 10 - the department workspace list (no Department column; department rail on the left)
    await goto(page, '/agent/price_quotes.php?q=Plant');
    const wsHref = await page.evaluate(() => {
      const a = [...document.querySelectorAll('tbody tr td a')].find((x) => /client_overview/.test(x.getAttribute('href') || ''));
      return a ? a.getAttribute('href') : null;
    });
    const cid = (wsHref || '').match(/client_id=(\d+)/);
    if (!cid) throw new Error('department id not found');
    await goto(page, `/agent/price_quotes.php?client_id=${cid[1]}`);
    await check(page, ['Plant floor tablet rollout']);
    await callout(page, [
      { selector: await mark(page.locator('aside a:has-text("Price Quotes")').first(), 'rail'), n: 1, side: 'tr' },
      { selector: await mark(page.locator('#quotePipeline'), 'pipe2'), n: 2, side: 'tl' },
    ]);
    await shot(page, next('department-quotes'));
    await clearCallouts(page);

    // 11 - the archived view
    await goto(page, '/agent/price_quotes.php?archived=1');
    await check(page, ['HR document scanner']);
    await shot(page, next('archived-quotes'));

    // 12 - the print view: what comes out when you choose Print / PDF (the browser's own print dialog is not captured)
    await goto(page, `${href}&print=1`);
    await settle(page, 800);
    await shot(page, next('print-view'), { selector: '.card:visible' });

    console.log('done -', n, 'screenshots');
  } finally {
    await browser.close();
  }
})().catch((e) => { console.error(e); process.exit(1); });
