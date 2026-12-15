// Screenshots for docs/user-guide/reference/09-integrations-automation-ai.md (settings reference).
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/reference-integrations.cjs
//   GUIDE_CLEAN=1 ... for the call-out-free copies in images-clean/reference/integrations/
//
// READ-ONLY: opens pages and tabs, never presses Save, Test or Sync. Output: images/reference/integrations/NN-name.png
const { launch, login, goto, shot, callout, clearCallouts, settle } = require('../lib.cjs');
const G = 'reference/integrations';
const PHP_ERROR = /(<b>(Warning|Notice|Fatal error|Parse error|Deprecated)<\/b>:|Fatal error:|Uncaught [A-Za-z\\]+(Exception|Error)|Stack trace:)/;
async function check(page, label) {
  const html = await page.content();
  if (PHP_ERROR.test(html)) throw new Error(`${label}: PHP error on the page`);
  if (/Access denied|don't have access to this page/i.test(await page.evaluate(() => document.body.innerText))) throw new Error(`${label}: access denied`);
}
async function tab(page, key) {
  await goto(page, `/admin/settings_integrations.php?tab=${key}`);
  await check(page, `tab ${key}`);
}
(async () => {
  const { browser, page } = await launch({ width: 1440, height: 900 });
  try {
    await login(page, 'admin');

    // 01 Automation: the on/off switch and the action switches
    await goto(page, '/admin/automation.php');
    await check(page, 'automation');
    await callout(page, [
      { selector: '#automation_enabled', n: 1 },
      { selector: '#automation_run_script_enabled', n: 2 },
      { selector: '#automation_odoo_user_enabled', n: 3 },
      { selector: '#automation_cert_days', n: 4 },
    ]);
    await shot(page, `${G}/01-automation-switches`);
    await clearCallouts(page);

    // 02 Test rule (dry run, nothing is run)
    const href = await page.evaluate(() => { const a = document.querySelector('a[href^="automation_test.php?rule_id="]'); return a ? a.getAttribute('href') : null; });
    if (href) {
      await goto(page, '/admin/' + href);
      await check(page, 'test rule');
      await callout(page, [{ selector: '#src', n: 1 }, { selector: '.src-box:not([style*="none"]) select, textarea[name=synthetic_json]', n: 2 }]);
      await shot(page, `${G}/02-test-rule`);
      await clearCallouts(page);
    } else { console.log('no event rule in the demo: test-rule picture skipped'); }

    // 03 RMM tab, 04 alert tickets card
    await tab(page, 'rmm');
    await callout(page, [{ selector: '#rmm_module_enabled', n: 1 }]);
    await shot(page, `${G}/03-integrations-rmm`, { fullPage: true });
    await clearCallouts(page);
    if (await page.locator('#alert-ticket-card').count()) {
      await shot(page, `${G}/04-rmm-alert-tickets`, { selector: '#alert-ticket-card' });
    }

    // 05 Backups, 06 Firewalls, 07 UniFi
    await tab(page, 'backups');
    await shot(page, `${G}/05-integrations-backups`, { fullPage: true });
    await tab(page, 'firewalls');
    await shot(page, `${G}/06-integrations-firewalls`, { fullPage: true });
    await tab(page, 'unifi');
    await shot(page, `${G}/07-integrations-unifi`, { fullPage: true });
  } catch (e) {
    console.error('FAILED:', e.message);
    process.exitCode = 1;
  } finally {
    await browser.close();
  }
})();
