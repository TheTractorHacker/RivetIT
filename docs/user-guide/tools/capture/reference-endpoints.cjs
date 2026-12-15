// Screenshots for the settings reference chapter docs/user-guide/reference/08-endpoints-and-rmm.md
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/reference-endpoints.cjs
//   (GUIDE_CLEAN=1 writes the call-out-free copies to images-clean/; DEMO_URL points at another copy of the demo app)
//
// READ-ONLY: opens Administration > Settings > Endpoint agent, switches tabs and takes pictures. Nothing is saved.

const { launch, login, goto, shot, callout, clearCallouts } = require('../lib.cjs');

const G = 'reference/endpoints';

(async () => {
  const { browser, page } = await launch({ width: 1440, height: 900 });
  try {
    await login(page, 'admin');
    await goto(page, '/admin/settings_endpoint_agent.php');
    const tab = async (key) => {
      await page.click(`#ea-tab-${key}`);
      await page.waitForTimeout(500);
      await page.evaluate(() => window.scrollTo(0, 0));
    };

    await tab('overview');
    await shot(page, `${G}/01-overview`, { fullPage: true });

    await tab('updates');
    await shot(page, `${G}/02-agent-updates`, { fullPage: true });

    // The releases table: the card "Agent updates and rings" (ring, minimum version and rollout % per release).
    await page.locator('#releases').scrollIntoViewIfNeeded();
    await callout(page, [
      { selector: '#releases table thead th:nth-child(2)', n: 1, side: 'tl' },
      { selector: '#releases table thead th:nth-child(4)', n: 2, side: 'tl' },
    ]);
    await shot(page, `${G}/03-releases-table`, { selector: '#releases' });
    await clearCallouts(page);

    await tab('checks');
    await shot(page, `${G}/04-checks`, { fullPage: true });

    await tab('remote');
    await shot(page, `${G}/05-remote-and-mesh`, { fullPage: true });

    await tab('inventory');
    await shot(page, `${G}/06-inventory-and-logs`, { fullPage: true });

    await tab('patching');
    await shot(page, `${G}/07-patching`, { fullPage: true });

    await tab('software');
    await shot(page, `${G}/08-software-deployment`, { fullPage: true });

    await tab('hypervisor');
    await shot(page, `${G}/09-hypervisors`, { fullPage: true });

    await tab('security');
    await shot(page, `${G}/10-security-and-policy`, { fullPage: true });

    // Sync watch panel (Administration > Settings > Backup and recovery).
    await goto(page, '/admin/backup.php');
    const sw = page.locator('#sync-watch');
    if (await sw.count()) { await sw.scrollIntoViewIfNeeded(); await shot(page, `${G}/11-sync-watch`, { selector: '#sync-watch' }); }
  } finally {
    await browser.close();
  }
})().catch((e) => { console.error(e); process.exit(1); });
