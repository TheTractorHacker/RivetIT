// Screenshots for docs/user-guide/reference/04-users-roles-and-security.md (settings reference, area 04).
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/reference-security.cjs
//   GUIDE_CLEAN=1 NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/reference-security.cjs   # call-out-free copies
//
// READ-ONLY: opens pages and pop-ups, never submits a form (a guard aborts the run if a post.php request is attempted).
// Output: docs/user-guide/images/reference/security/NN-name.png (and images-clean/... in clean mode).

const { launch, login, goto, shot, callout, settle, BASE } = require('../lib.cjs');

const G = 'reference/security';

async function openModal(page, selector) {
  await page.locator(selector).first().click();
  await page.waitForSelector('.modal.show .modal-content', { timeout: 15000 });
  await page.waitForSelector('.modal.show .modal-body', { timeout: 15000 });
  await page.waitForTimeout(900);
}
async function closeModal(page) {
  await page.keyboard.press('Escape');
  await page.waitForSelector('.modal.show', { state: 'detached', timeout: 8000 }).catch(() => {});
  await page.waitForTimeout(400);
}
async function scrollTo(page, locator) {
  await locator.first().evaluate((el) => el.scrollIntoView({ block: 'start' }));
  await page.waitForTimeout(300);
}

(async () => {
  const { browser, page } = await launch();
  page.on('request', (r) => {
    if (r.method() === 'POST' && /post\.php/.test(r.url())) throw new Error('read-only script attempted a POST: ' + r.url());
  });
  await login(page, 'admin');

  // 01 Security page: the Network path card with its self-check
  await goto(page, `${BASE}/admin/settings_security.php`);
  await scrollTo(page, page.locator('h5:has-text("Network path")'));
  await shot(page, `${G}/01-network-path`);

  // 02 Credential restore
  await goto(page, `${BASE}/admin/credential_restore.php`);
  await shot(page, `${G}/02-credential-restore`, { selector: '.card' });

  // 03 Audit trail: the integrity panel opened (hash chain and copy to a file or syslog)
  await goto(page, `${BASE}/admin/audit_trail.php`);
  const details = page.locator('button:has-text("Show details")').first();
  if (await details.count()) {
    await details.click();
    await page.waitForTimeout(600);
  }
  await shot(page, `${G}/03-audit-copy-to-file`, { selector: '#audit-integrity' });

  // 04 Users: the "IR" pop-up that resets every technician password
  await goto(page, `${BASE}/admin/users.php`);
  await page.locator('.card-tools .dropdown-toggle-split').click();
  await page.waitForTimeout(300);
  await openModal(page, 'a[data-modal-url="modals/user/user_all_reset_password.php"]');
  await shot(page, `${G}/04-reset-all-passwords`);
  await closeModal(page);

  // 05 Users: the export pop-up
  await page.locator('.card-tools .dropdown-toggle-split').click();
  await page.waitForTimeout(300);
  await openModal(page, 'a[data-modal-url="modals/user/user_export.php"]');
  await shot(page, `${G}/05-export-users`);
  await closeModal(page);

  // 06 Compliance framework: create form and the restore-test form
  await goto(page, `${BASE}/admin/compliance_framework.php`);
  await scrollTo(page, page.locator('h4:has-text("Create a framework")'));
  await shot(page, `${G}/06-framework-editor`);
  await scrollTo(page, page.locator('h4:has-text("Restore tests")'));
  await shot(page, `${G}/07-restore-tests`);

  // 08 API keys: the edit pop-up (expiry and allowed addresses)
  await goto(page, `${BASE}/admin/api_keys.php`);
  const edit = page.locator('button[data-modal-url^="modals/api/api_key_edit.php"]:visible').first();
  if (await edit.count()) {
    await openModal(page, 'button[data-modal-url^="modals/api/api_key_edit.php"]:visible');
    await shot(page, `${G}/08-api-key-edit`);
    await closeModal(page);
  } else {
    console.log('no API key in the demo: skipped 08');
  }

  await browser.close();
  console.log('done');
})().catch((e) => { console.error(e); process.exit(1); });
