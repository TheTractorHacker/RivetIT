// Screenshots for docs/user-guide/reference/07-training.md (one per section of Administration > Training).
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/reference-training.cjs
//   GUIDE_CLEAN=1 ... the same, writing call-out-free copies to images-clean/reference/training/
//
// READ-ONLY: opens the page and photographs each section; nothing is saved.
const { launch, login, goto, shot, settle } = require('../lib.cjs');
const G = 'reference/training';

(async () => {
  const { browser, page } = await launch();
  page.on('pageerror', (e) => { throw new Error('Browser error: ' + e.message); });
  await login(page, 'admin');
  const sections = [['general', '01-general-media'], ['compliance', '02-compliance'], ['kiosk', '03-kiosk-signin'],
    ['certificates', '04-certificates'], ['automation', '05-reminders-automation'], ['ledger', '06-records-ledger']];
  for (const [id, file] of sections) {
    await goto(page, `/admin/settings_training.php#${id}`);
    await page.waitForTimeout(800);
    const bad = await page.evaluate(() => /(Fatal error|Warning:|Notice:|Uncaught|Stack trace)/i.test(document.body.innerText));
    if (bad) throw new Error('PHP error text on section ' + id);
    const loc = page.locator(`section#${id}`);
    if (!(await loc.count())) throw new Error('Missing section#' + id);
    await loc.scrollIntoViewIfNeeded();
    const box = await loc.boundingBox();
    await page.setViewportSize({ width: 1440, height: Math.max(Math.min(Math.round((box ? box.height : 900) + 180), 3200), 700) });
    await shot(page, `${G}/${file}`, { selector: `section#${id}` });
    await page.setViewportSize({ width: 1440, height: 900 });
  }
  await browser.close();
})().catch((e) => { console.error(e); process.exit(1); });
