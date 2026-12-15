// Screenshots for docs/user-guide/reference/01-general-and-appearance.md (settings reference, General area).
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/reference-general.cjs
//   GUIDE_CLEAN=1 ...   (call-out-free copies into images-clean/reference/general/)
// Only opens pages and pop-ups; nothing is saved or submitted.
const { launch, login, goto, shot, callout, clearCallouts, settle } = require('../lib.cjs');
const G = 'reference/general';
const VIEW = { width: 1440, height: 900 };
const problems = [];

async function check(page, label) {
  const txt = await page.evaluate(() => document.body.innerText || '');
  if (/Fatal error|Parse error|Uncaught|Warning:|Notice:|Deprecated:/.test(txt)) problems.push(`${label}: PHP error text`);
  if (/don't have access to this page/i.test(txt)) problems.push(`${label}: access denied`);
}
async function closeModal(page) {
  await page.evaluate(() => {
    const m = document.querySelector('.modal.show');
    if (m && window.bootstrap) window.bootstrap.Modal.getInstance(m)?.hide();
  });
  await page.waitForTimeout(500);
  await page.evaluate(() => {
    document.querySelectorAll('.modal-backdrop').forEach((b) => b.remove());
    document.body.classList.remove('modal-open');
    document.body.style.removeProperty('overflow');
  });
}

(async () => {
  const { browser, page } = await launch(VIEW);
  await login(page, 'admin');

  const pages = [
    ['01-company-details', '/admin/settings_company.php', true],
    ['02-language-region', '/admin/settings_localization.php', true],
    ['04-theme', '/admin/settings_theme.php', true],
    ['05-defaults', '/admin/settings_default.php', false],
    ['06-modules', '/admin/settings_module.php', true],
    ['07-calendar-sync', '/admin/settings_calendar_sync.php', true],
    ['08-custom-fields', '/admin/settings_custom_fields.php', false],
    ['09-custom-links', '/admin/custom_link.php', false],
    ['12-access-modules', '/admin/modules.php', false],
    ['13-it-department', '/admin/settings_it_department.php', false],
    ['14-rivetdocs', '/admin/settings_rivetdocs.php', false],
  ];
  const ONLY = process.env.ONLY || '';
  for (const [name, url, full] of pages) {
    if (ONLY && !ONLY.split(',').some((o) => name.includes(o))) continue;
    await goto(page, url);
    await check(page, name);
    await shot(page, `${G}/${name}`, { fullPage: full });
  }

  if (ONLY) { await browser.close(); if (problems.length) { console.error('PROBLEMS:\n - ' + problems.join('\n - ')); process.exit(1); } console.log('reference-general: ONLY shots OK'); return; }

  // Appearance, with call-outs the text refers to
  await goto(page, '/admin/settings_appearance.php');
  await check(page, 'appearance');
  await callout(page, [
    { selector: '.accent-swatch-grid', n: 1 },
    { selector: '#custom_accent_hex', n: 2, side: 'tr' },
    { selector: 'input[name=config_theme_card_radius]', n: 3, side: 'tr' },
    { selector: '#logo_bg_hex', n: 4, side: 'tr' },
    { selector: '#darkModeDefaultSwitch', n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/03-appearance`, { fullPage: true });
  await clearCallouts(page);

  // New custom link pop-up
  await goto(page, '/admin/custom_link.php');
  await page.locator('button:has-text("New Link")').first().click();
  await page.waitForSelector('.modal.show .modal-content', { timeout: 15000 });
  await settle(page, 900);
  await check(page, 'custom-link-add');
  await shot(page, `${G}/10-custom-link-add`, { selector: '.modal.show .modal-content' });
  await closeModal(page);

  // Create custom field pop-up
  await goto(page, '/admin/settings_custom_fields.php');
  await page.locator('button:has-text("Create")').first().click();
  await page.waitForSelector('.modal.show .modal-content', { timeout: 15000 });
  await settle(page, 700);
  await shot(page, `${G}/11-custom-field-create`, { selector: '.modal.show .modal-content' });
  await closeModal(page);

  await browser.close();
  if (problems.length) { console.error('PROBLEMS:\n - ' + problems.join('\n - ')); process.exit(1); }
  console.log('reference-general: all shots OK');
})().catch((e) => { console.error(e); process.exit(1); });
