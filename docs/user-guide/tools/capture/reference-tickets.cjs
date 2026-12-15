// Screenshots for the settings reference chapter "Tickets, SLA, catalog and request settings":
//   docs/user-guide/reference/03-tickets-and-service-desk.md
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/reference-tickets.cjs
//   GUIDE_CLEAN=1 ...    (call-out-free copies into images-clean/)
//
// Only opens pages and pop-ups; nothing is saved.
const { launch, login, goto: baseGoto, shot, settle } = require('../lib.cjs');

// The shared demo can end a sign-in at any time: sign in again and re-open the page.
async function goto(page, url, ...rest) {
  for (let i = 0; i < 5; i++) {
    await baseGoto(page, url, ...rest);
    if (!/login\.php/.test(page.url())) return;
    await login(page, 'admin');
    await page.waitForTimeout(1500 * (i + 1));
  }
}

const G = 'reference/tickets';
const problems = [];

async function modal(page, url, height = 1400) {
  await page.setViewportSize({ width: 1440, height });
  await page.evaluate((u) => {
    const a = document.createElement('a');
    a.href = '#'; a.className = 'ajax-modal'; a.dataset.modalUrl = u; a.id = '__m';
    document.body.appendChild(a); a.click();
  }, url);
  await page.waitForSelector('.modal.show .modal-content', { timeout: 15000 });
  await settle(page, 900);
}
async function closeModal(page) {
  await page.evaluate(() => {
    const m = document.querySelector('.modal.show');
    if (m && window.bootstrap) window.bootstrap.Modal.getInstance(m)?.hide();
    document.querySelectorAll('.modal-backdrop').forEach((b) => b.remove());
    document.body.classList.remove('modal-open');
  });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.waitForTimeout(300);
}

(async () => {
  const { browser, page } = await launch();
  page.on('pageerror', (e) => problems.push(String(e)));
  await login(page, 'admin');

  const pages = [
    ['01-ticket-settings', '/admin/settings_ticket.php', true],
    ['02-ticket-statuses', '/admin/ticket_status.php', false],
    ['04-labor-types', '/admin/labor_type.php', false],
    ['05-sla-calendars', '/admin/sla_calendars.php', false],
    ['07-sla-policies', '/admin/sla_policies.php', false],
    ['09-holidays', '/admin/holidays.php', false],
    ['11-ticket-templates', '/admin/ticket_template.php', false],
    ['12-ticket-template-tasks', '/admin/ticket_template_details.php?ticket_template_id=3', false],
    ['13-canned-responses', '/admin/canned_responses.php', false],
    ['14-worksheet-templates', '/admin/worksheet_template.php', false],
    ['15-worksheet-fields', '/admin/worksheet_template_details.php?id=1', false],
    ['16-service-catalog', '/admin/service_catalog.php', true],
    ['18-ticket-categories', '/admin/category.php?category=Ticket', false],
    ['20-ticket-tags', '/admin/tag.php?type=6', false],
    ['21-ticket-automation', '/admin/ticket_automation.php', false],
  ];
  for (const [name, url, full] of pages) {
    await goto(page, url);
    const txt = await page.locator('body').innerText();
    if (/Fatal error|Warning:|Parse error|Stack trace/.test(txt)) problems.push(`${url}: PHP error text`);
    await shot(page, `${G}/${name}`, { fullPage: full });
  }

  const modals = [
    ['03-status-edit', '/admin/ticket_status.php', 'modals/ticket_status/ticket_status_edit.php?id=7'],
    ['06-calendar-edit', '/admin/sla_calendars.php', 'modals/sla/calendar_edit.php?id=2'],
    ['08-policy-edit', '/admin/sla_policies.php', 'modals/sla/policy_edit.php?id=2'],
    ['10-holiday-load', '/admin/holidays.php', 'modals/holiday/holiday_load.php'],
    ['19-category-add', '/admin/category.php?category=Ticket', 'modals/category/category_add.php?category=Ticket'],
    ['22-rule-add', '/admin/ticket_automation.php', 'modals/ticket_automation/add_rule.php'],
  ];
  for (const [name, url, m] of modals) {
    await goto(page, url);
    await modal(page, m, 1400);
    await shot(page, `${G}/${name}`, { selector: '.modal.show .modal-content' });
    await closeModal(page);
  }

  await browser.close();
  if (problems.length) { console.log('PROBLEMS\n' + problems.join('\n')); process.exit(1); }
})();
