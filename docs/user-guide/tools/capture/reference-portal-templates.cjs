// Reference chapter 05 (portal, onboarding and document templates). READ-ONLY: pages and pop-ups are opened and photographed, never saved.
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/reference-portal-templates.cjs
const { launch, login, goto, shot, settle } = require('../lib.cjs');
const G = 'reference/portal-templates';
let failures = 0;
async function step(name, fn) { try { await fn(); } catch (e) { failures++; console.error(`FAILED ${name}: ${e.message}`); } }
async function check(page, label) {
  const t = await page.evaluate(() => document.body.innerText);
  const bad = t.match(/(Fatal error|Parse error|Uncaught|Warning:|Notice:|Deprecated:)/);
  if (bad) throw new Error(`${label}: ${bad[1]}`);
}
async function page_(page, url, name, opts) { await goto(page, url); await check(page, name); await shot(page, `${G}/${name}`, opts || {}); }
async function modal(page, url, trigger, name) {
  await page.setViewportSize({ width: 1440, height: 1500 });
  await goto(page, url);
  await page.locator(trigger).first().click();
  await page.waitForSelector('.modal.show .modal-content', { timeout: 10000 });
  await settle(page, 700);
  await shot(page, `${G}/${name}`, { selector: '.modal.show .modal-content' });
  await page.keyboard.press('Escape');
  await settle(page, 300);
  await page.setViewportSize({ width: 1440, height: 900 });
}
(async () => {
  const { browser, page } = await launch({ height: 900 });
  try {
    for (let attempt = 0; attempt < 12; attempt++) {   // the demo is shared and sign-ins are rate limited
      await login(page, 'admin');
      if (!/login\.php/.test(page.url())) break;
      await page.waitForTimeout(60000);
    }
    await step('portal', () => page_(page, '/admin/settings_portal.php', '01-employee-portal', { fullPage: true }));
    await step('ann', () => page_(page, '/admin/portal_announcements.php', '02-announcements', { fullPage: true }));
    await step('users', () => page_(page, '/admin/portal_users.php', '03-department-logins'));
    await step('users-add', () => modal(page, '/admin/portal_users.php', 'button[data-modal-url*="portal_user_add"]', '04-new-department-login'));
    await step('kb', () => page_(page, '/admin/settings_kb.php', '05-knowledge-base-settings'));
    await step('proj', () => page_(page, '/admin/settings_project.php', '06-project-settings'));
    await step('wf', () => page_(page, '/admin/employee_workflow_templates.php', '07-workflow-templates', { fullPage: true }));
    await step('bulk', () => page_(page, '/admin/bulk_onboarding.php', '08-start-for-many'));
    await step('import', () => page_(page, '/admin/people_import.php', '09-people-import'));
    await step('lib', () => page_(page, '/admin/template_library.php', '10-template-library'));
    await step('ct', () => modal(page, '/admin/contract_template.php', 'button[data-modal-url*="contract_template_add"], a[data-modal-url*="contract_template_add"]', '11-contract-template-add'));
    await step('doc', () => modal(page, '/admin/document_template.php', '[data-modal-url*="document_template_add"]', '13-document-template-add'));
    await step('onb', () => modal(page, '/admin/onboarding_templates.php', '[data-modal-url*="onboarding_template_add"]', '14-onboarding-template-add'));
    await step('proj-t', () => modal(page, '/admin/project_template.php', '[data-modal-url*="project_template_add"]', '15-project-template-add'));
    await step('sw', () => modal(page, '/admin/software_template.php', '[data-modal-url*="software_template_add"]', '16-license-template-add'));
    await step('vendor', () => modal(page, '/admin/vendor_template.php', '[data-modal-url*="vendor_template_add"]', '17-vendor-template-add'));
    await step('wf-add', () => modal(page, '/admin/employee_workflow_templates.php', '[data-modal-url*="employee_workflow_template_add"]', '18-workflow-template-add'));
  } finally { await browser.close(); }
  if (failures) process.exit(1);
})();
