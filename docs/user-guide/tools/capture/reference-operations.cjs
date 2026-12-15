// Reference chapter 10 (backups, updates, jobs, server): screenshots not already in the guide.
// Run: NODE_PATH=$(npm root -g) DEMO_URL=http://127.0.0.1:8080 node tools/capture/reference-operations.cjs
const { launch, login, goto, shot, callout, settle } = require('../lib.cjs');
const G = 'reference/operations';
(async () => {
  const { browser, page } = await launch();
  try {
    await login(page, 'admin');
    await goto(page, '/admin/app_log.php');
    await settle(page);
    await callout(page, [
      { selector: 'input[name=q]', n: 1 },
      { selector: 'select[name=type] + .select2, select[name=type]', n: 2 },
      { selector: 'select[name=category] + .select2, select[name=category]', n: 3 },
    ]);
    await shot(page, `${G}/01-app-log`, { fullPage: false });
    await goto(page, '/admin/settings_redis.php');
    await settle(page);
    await shot(page, `${G}/02-redis`, { fullPage: true });
  } finally { await browser.close(); }
})();
