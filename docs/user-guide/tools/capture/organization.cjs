// Screenshots for docs/user-guide/02-departments-and-people.md and 02b-people-import-and-workflows.md
// (group "organization"). Needs seed/00-core.sql and seed/15-organization.sql applied.
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/organization.cjs
//
// Read-only with respect to app data: it opens pop-ups and types illustrative values but never saves.
// The one write-like step is the People Import preview (it only parses a file into the session and adds
// an audit-log line); it is always cancelled with "Cancel, Start Over".

const fs = require('fs');
const os = require('os');
const path = require('path');
const { launch, login, goto, shot, callout, clearCallouts, settle, OUT } = require('../lib.cjs');

const G = 'organization';
const W = 1440;

// ---------------------------------------------------------------- helpers ----
function fail(msg) { throw new Error('CAPTURE FAILED: ' + msg); }
const esc = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

// Stop loudly on a PHP error page or an unexpectedly empty list.
async function check(page, { rows = 0, text = [] } = {}) {
  const body = await page.evaluate(() => document.body.innerText);
  if (/(Fatal error|Parse error|Uncaught|Warning:|Notice:|Deprecated:)/.test(body)) fail(`PHP error text on ${page.url()}`);
  if (/Nothing to see here|You don't have access/.test(body)) fail(`Unexpected page on ${page.url()}`);
  if (rows) {
    const n = await page.locator('table tbody tr').count();
    if (n < rows) fail(`expected at least ${rows} table rows on ${page.url()}, found ${n}`);
  }
  for (const t of text) if (!body.includes(t)) fail(`"${t}" not found on ${page.url()}`);
}

// Tag an element so callout() (plain CSS selectors) can find it.
async function mark(locator, id) {
  await locator.first().evaluate((el, v) => el.setAttribute('data-ug', v), id);
  return `[data-ug="${id}"]`;
}

// Screenshot a rectangle of the page (lib.shot() only does the viewport or one element).
async function shotClip(page, name, clip, { keepHover = false } = {}) {
  const file = path.join(OUT, G, `${name}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  if (!keepHover) await page.mouse.move(2, 2);
  await settle(page, 400);
  await page.screenshot({ path: file, clip });
  console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..'), file));
}

// The CRM cards (Open Opportunities, Activity Timeline) are not part of this guide; keep them out of the pictures.
async function hideCrmCards(page) {
  await page.evaluate(() => {
    document.querySelectorAll('h5.card-title, h3.card-title').forEach((h) => {
      if (/Open Opportunities|Activity Timeline/.test(h.textContent)) {
        const card = h.closest('.card');
        const row = card && card.closest('.row');
        (row && row.children.length === 1 ? row : card).style.display = 'none';
      }
    });
  });
}

// Choose an option in a Tom Select control (the app's dropdown widget).
async function pickTom(page, selectSel, label) {
  await page.click(`${selectSel} + .ts-wrapper .ts-control`);
  await page.locator('.ts-dropdown .option', { hasText: label }).first().click();
  await page.waitForTimeout(300);
}

async function setHeight(page, h) { await page.setViewportSize({ width: W, height: h }); }

async function openModal(page, opener) {
  await opener.click();
  await page.waitForSelector('.modal.show .modal-content');
  await page.waitForTimeout(900);
}
async function closeModal(page) {
  await page.keyboard.press('Escape');
  await page.waitForFunction(() => !document.querySelector('.modal.show'), null, { timeout: 8000 }).catch(() => {});
  await page.waitForTimeout(500);
}

// Row of a list whose bold name equals `name`.
function deptRow(page, name) {
  return page.locator('table tbody tr')
    .filter({ has: page.locator('td .fw-bold', { hasText: new RegExp(`^\\s*${esc(name)}\\s*$`) }) })
    .first();
}
async function deptHref(page, name, archived = false) {
  await goto(page, `/agent/clients.php?sort=client_name&order=ASC${archived ? '&archived=1' : ''}`);
  const href = await deptRow(page, name).locator('a[href^="client_overview.php"]').first().getAttribute('href');
  if (!href) fail(`department "${name}" not found`);
  return '/agent/' + href;
}
async function personHref(page, name) {
  await goto(page, `/agent/contacts.php?q=${encodeURIComponent(name)}`);
  const href = await page.locator('table tbody tr a[href^="contact_details.php"]').first().getAttribute('href');
  if (!href) fail(`person "${name}" not found`);
  return '/agent/' + href;
}

// ------------------------------------------------------------------- main ----
(async () => {
  const { browser, page } = await launch({ width: W, height: 900 });
  // The demo is shared and sign-ins are rate limited: wait and retry instead of failing.
  for (let attempt = 0; attempt < 12; attempt++) {
    await login(page, 'admin');
    if (!/login\.php/.test(page.url())) break;
    console.log('sign-in throttled, waiting 60 s');
    await page.waitForTimeout(60000);
  }

  // ===== 01  Departments list: quick tour =====================================================
  await goto(page, '/agent/clients.php?sort=client_name&order=ASC');
  await check(page, { rows: 7, text: ['Production', 'Finance & Accounting'] });
  await callout(page, [
    { selector: 'input[name=q]', n: 1 },
    { selector: 'button[data-bs-target="#advancedFilter"]', n: 2, side: 'tr' },
    { selector: '.btn-toolbar .btn-group > a.btn', n: 3 },
    { selector: '.card-tools .btn-group', n: 4, side: 'tr' },
    { selector: 'table tbody tr:first-child button.btn-secondary', n: 5, side: 'tl' },
  ]);
  await shot(page, `${G}/01-departments-list`);
  await clearCallouts(page);

  // ===== 02  Filters: tag filter applied =========================================================
  await goto(page, '/agent/clients.php?sort=client_name&order=ASC');
  const tagId = await page.locator('select[name="tags[]"] option', { hasText: 'Regulated' }).first().getAttribute('value');
  if (!tagId) fail('tag "Regulated" missing (seed 15-organization)');
  await goto(page, `/agent/clients.php?sort=client_name&order=ASC&tags%5B%5D=${tagId}`);
  await page.waitForTimeout(700); // the filter panel opens by itself because a filter is active
  await check(page, { rows: 3 });
  await callout(page, [
    { selector: '#dateFilter', n: 1 },
    { selector: 'select[name="tags[]"] + .ts-wrapper', n: 2 },
    { selector: 'select[name=industry] + .ts-wrapper', n: 3 },
    { selector: 'select[name=referral] + .ts-wrapper', n: 4 },
  ]);
  await shot(page, `${G}/02-department-filters`);
  await clearCallouts(page);

  // ===== 03  Records pop-up ===================================================================
  await goto(page, '/agent/clients.php?sort=client_name&order=ASC');
  await deptRow(page, 'Finance & Accounting').locator('a[aria-label="Related records"]').hover();
  await page.waitForTimeout(1000);
  await shot(page, `${G}/03-department-records-popup`, { keepHover: true });

  // ===== 04 / 05  New Department pop-up (Details, Contact) =====================================
  await setHeight(page, 1300);
  await goto(page, '/agent/clients.php?sort=client_name&order=ASC');
  await openModal(page, page.locator('button.ajax-modal', { hasText: 'New Department' }).first());
  await page.fill('.modal.show input[name=name]', 'Quality Assurance');
  await page.fill('.modal.show input[name=abbreviation]', 'QA');
  await page.fill('.modal.show input[name=cost_center]', 'CC-520');
  await pickTom(page, '.modal.show select[name="tags[]"]', 'Regulated');
  await page.click('.modal.show .modal-title');
  await page.mouse.move(2, 2);
  const contactTab = await mark(page.locator('.modal.show a.nav-link', { hasText: 'Contact' }), 'nd-contact-tab');
  await callout(page, [
    { selector: '.modal.show input[name=name]', n: 1, side: 'tr' },
    { selector: '.modal.show input[name=cost_center]', n: 2, side: 'tr' },
    { selector: contactTab, n: 3, side: 'tr' },
  ]);
  await shot(page, `${G}/04-new-department-details`, { selector: '.modal.show .modal-content' });
  await clearCallouts(page);

  await page.click(contactTab);
  await page.waitForTimeout(500);
  await page.fill('.modal.show input[name=contact]', 'Rosa Chen');
  await page.fill('.modal.show input[name=title]', 'QA Lead');
  await page.fill('.modal.show input[name=contact_phone]', '6085550155');
  await page.fill('.modal.show input[name=contact_email]', 'rosa.chen@summitridge.example');
  await callout(page, [
    { selector: '.modal.show input[name=contact]', n: 1, side: 'tr' },
    { selector: '.modal.show button[name=add_client]', n: 2, side: 'tr' },
  ]);
  await shot(page, `${G}/05-new-department-contact`, { selector: '.modal.show .modal-content' });
  await clearCallouts(page);
  await closeModal(page);
  await setHeight(page, 900);

  // ===== 06  Archived departments, row menu with Restore ==========================================
  await goto(page, '/agent/clients.php?archived=1');
  await check(page, { rows: 1, text: ['Facilities & Maintenance'] });
  await page.locator('table tbody tr').first().locator('button.btn-secondary').click();
  await page.waitForTimeout(400);
  const restoreItem = await mark(page.locator('.dropdown-menu.show a', { hasText: 'Restore' }), 'restore-item');
  await callout(page, [
    { selector: '.btn-toolbar .btn-group > a.btn', n: 1 },
    { selector: restoreItem, n: 2, side: 'tl' },
  ]);
  await shot(page, `${G}/06-departments-archived`);
  await clearCallouts(page);
  await page.keyboard.press('Escape');

  // ===== 07  Department workspace ==================================================================
  const productionUrl = await deptHref(page, 'Production');
  const productionId = new URL(productionUrl, 'http://x').searchParams.get('client_id');
  await goto(page, productionUrl);
  await check(page, { text: ['Key Contacts', 'Quick Notes'] });
  await hideCrmCards(page);
  await callout(page, [
    { selector: 'a.client-nav-back', n: 1, side: 'br' },
    { selector: 'a.client-nav-header', n: 2, side: 'br' },
    { selector: 'aside a[href*="/agent/contacts.php?client_id="]', n: 3, side: 'tr' },
    { selector: 'button[aria-label="Department actions"]', n: 4, side: 'tl' },
    { selector: '.js-dept-stats', n: 5, side: 'tl' },
  ]);
  await shot(page, `${G}/07-department-workspace`);
  await clearCallouts(page);

  // ===== 08  Department actions menu ===============================================================
  await page.click('button[aria-label="Department actions"]');
  await page.waitForTimeout(500);
  const menu = page.locator('.card-tools .dropdown-menu.show');
  const editItem = await mark(menu.locator('a', { hasText: 'Edit Department' }), 'edit-dept-item');
  const portalItem = await mark(menu.locator('a', { hasText: 'View Department Portal' }), 'portal-item');
  const archiveItem = await mark(menu.locator('a', { hasText: 'Archive Department' }), 'archive-dept-item');
  await callout(page, [
    { selector: editItem, n: 1, side: 'tl' },
    { selector: portalItem, n: 2, side: 'tl' },
    { selector: archiveItem, n: 3, side: 'tl' },
  ]);
  await shotClip(page, '08-department-actions-menu', { x: 560, y: 84, width: 880, height: 380 });
  await clearCallouts(page);
  await page.keyboard.press('Escape');

  // ===== 09  Delete department (archived department only) ==========================================
  const archivedUrl = await deptHref(page, 'Facilities & Maintenance', true);
  await goto(page, archivedUrl);
  await check(page, { text: ['(archived)'] });
  await page.click('button[aria-label="Department actions"]');
  await page.waitForTimeout(400);
  await page.locator('.card-tools .dropdown-menu.show a', { hasText: 'Delete Department' }).click();
  await page.waitForSelector('.modal.show .modal-content');
  await page.waitForTimeout(800);
  await page.locator('.modal.show .js-validate-client-delete').pressSequentially('Facilities & Maintenance', { delay: 15 });
  await page.waitForTimeout(400);
  await shot(page, `${G}/09-delete-department`, { selector: '.modal.show .modal-content' });
  await closeModal(page); // never press "Yes, Delete!"

  // ===== 10 / 11  Org chart (list view, then the D3 chart view) =================================
  await goto(page, '/agent/org_chart.php');
  await page.waitForSelector('#orgChartShowMap:not([hidden])');
  await check(page, { rows: 10, text: ['Organizational Chart', 'Find a person in the list'] });
  await callout(page, [
    { selector: '#orgChartShowList', n: 1, side: 'tl' },
    { selector: '#orgChartShowMap', n: 2, side: 'tr' },
    { selector: 'select[name=client_id] + .ts-wrapper', n: 3 },
    { selector: 'select[name=location_id] + .ts-wrapper', n: 4 },
    { selector: 'select[name=status] + .ts-wrapper', n: 5 },
    { selector: '#orgChartListSearch', n: 6 },
  ]);
  await shot(page, `${G}/10-org-chart-list`);
  await clearCallouts(page);

  await goto(page, `/agent/org_chart.php?client_id=${productionId}`);
  await page.waitForSelector('#orgChartShowMap:not([hidden])');
  await page.click('#orgChartShowMap');
  await page.waitForSelector('.org-d3-group');
  await page.click('#orgChartExpandAll');
  await page.waitForSelector('.org-d3-person');
  await page.waitForTimeout(1200);
  await page.fill('#orgChartSearch', 'Nadia');
  await page.press('#orgChartSearch', 'Enter');
  await page.click('#orgChartZoomFit');
  await page.waitForTimeout(1200);
  await check(page, { text: ['Carlos Mendoza', 'Aisha Rahman', 'Nadia Kowalski', '1 of 1 matches'] });
  await callout(page, [
    { selector: '.org-chart-header .btn-group', n: 1, side: 'tl' },
    { selector: '#orgChartControls', n: 2, side: 'tl' },
    { selector: '#orgChartSearch', n: 3 },
    { selector: '#orgChartSearchCounter', n: 4, side: 'tr' },
    { selector: await mark(page.locator('.org-d3-person', { hasText: 'Nadia Kowalski' }), 'match-card'), n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/11-org-chart`);
  await clearCallouts(page);

  // ===== 12  People list (company-wide) ============================================================
  await goto(page, '/agent/contacts.php');
  await check(page, { rows: 10, text: ['Company-wide', 'Primary Contact'] });
  await callout(page, [
    { selector: 'input[name=q]', n: 1 },
    { selector: 'select[name="tags[]"] + .ts-wrapper', n: 2 },
    { selector: 'select[name=client] + .ts-wrapper', n: 3 },
    { selector: 'a[href*="archived=1"].btn', n: 4 },
    { selector: '.card-tools .btn-group', n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/12-people-list`);
  await clearCallouts(page);

  // ===== 13 / 14  New person (Details, Access) ===================================================
  await setHeight(page, 1300);
  await goto(page, '/agent/contacts.php');
  await openModal(page, page.locator('button.ajax-modal', { hasText: 'New Contact' }).first());
  await pickTom(page, '.modal.show select[name=client_id]', 'Production');
  await page.fill('.modal.show input[name=name]', 'Lucas Ferreira');
  await page.fill('.modal.show input[name=title]', 'Line Lead');
  await page.fill('.modal.show input[name=department]', 'Assembly Line 2');
  await page.fill('.modal.show input[name=start_date]', '2026-11-09');
  await page.fill('.modal.show input[name=phone]', '6085550156');
  await page.fill('.modal.show input[name=email]', 'lucas.ferreira@summitridge.example');
  await page.mouse.move(2, 2);
  await callout(page, [
    { selector: '.modal.show select[name=client_id] + .ts-wrapper', n: 1, side: 'tr' },
    { selector: '.modal.show input[name=contact_primary]', n: 2, side: 'tr' },
    { selector: '.modal.show input[name=department]', n: 3, side: 'tr' },
    { selector: '.modal.show input[name=start_date]', n: 4, side: 'tr' },
  ]);
  await shot(page, `${G}/13-new-person-details`, { selector: '.modal.show .modal-content' });
  await clearCallouts(page);

  await page.click('.modal.show a.nav-link:has-text("Access")');
  await page.waitForTimeout(500);
  await callout(page, [
    { selector: '.modal.show input[name=pin]', n: 1, side: 'tr' },
    { selector: '.modal.show select[name=auth_method] + .ts-wrapper', n: 2, side: 'tr' },
    { selector: '.modal.show input[name=contact_important]', n: 3, side: 'tr' },
    { selector: '.modal.show input[name=contact_technical]', n: 4, side: 'tr' },
  ]);
  await shot(page, `${G}/14-new-person-access`, { selector: '.modal.show .modal-content' });
  await clearCallouts(page);
  await closeModal(page);

  // ===== 15  Edit person (Employment fields) =======================================================
  await setHeight(page, 1500);
  await goto(page, '/agent/contacts.php?q=Nadia');
  await page.locator('table tbody tr').first().locator('button.btn-secondary').click();
  await page.waitForTimeout(300);
  await openModal(page, page.locator('.dropdown-menu.show a', { hasText: 'Edit' }).first());
  await page.mouse.move(2, 2);
  await callout(page, [
    { selector: '.modal.show input[name=employee_id]', n: 1, side: 'tr' },
    { selector: '.modal.show select[name=manager_id] + .ts-wrapper', n: 2, side: 'tr' },
    { selector: '.modal.show select[name=employee_type] + .ts-wrapper', n: 3, side: 'tr' },
    { selector: '.modal.show select[name=employment_status] + .ts-wrapper', n: 4, side: 'tr' },
    { selector: '.modal.show select[name=work_arrangement] + .ts-wrapper', n: 5, side: 'tr' },
    { selector: await mark(page.locator('.modal.show input[name=vacation_start]').locator('xpath=ancestor::div[contains(@class,"form-group")][1]'), 'vacation-group'), n: 6, side: 'tr' },
  ]);
  await shot(page, `${G}/15-edit-person`, { selector: '.modal.show .modal-content' });
  await clearCallouts(page);
  await closeModal(page);

  // ===== 16  Person page =========================================================================
  const nadiaUrl = await personHref(page, 'Nadia Kowalski');
  await goto(page, nadiaUrl);
  await check(page, { text: ['Employment', 'Workflows', 'Reports to'] });
  await hideCrmCards(page);
  await callout(page, [
    { selector: 'button.float-end.ajax-modal', n: 1, side: 'tr' },
    { selector: await mark(page.locator('.card', { has: page.locator('h5.card-title', { hasText: 'Employment' }) }), 'employment-card'), n: 2 },
    { selector: await mark(page.locator('.card', { has: page.locator('h5.card-title', { hasText: 'Workflows' }) }), 'workflows-card'), n: 3 },
    { selector: 'ol.breadcrumb + .btn-group', n: 4 },
    { selector: await mark(page.locator('.card', { has: page.locator('h3.card-title', { hasText: 'History' }) }), 'history-card'), n: 5, side: 'tl' },
  ]);
  await shot(page, `${G}/16-person-page`);
  await clearCallouts(page);

  // ===== 17  People, archived view with the bulk menu ================================================
  await setHeight(page, 900);
  await goto(page, '/agent/contacts.php?archived=1');
  await check(page, { rows: 2, text: ['Dale Whitaker'] });
  await page.locator('input.bulk-select').first().check();
  await page.waitForTimeout(400);
  await page.click('#bulkActionButton button.dropdown-toggle');
  await page.waitForTimeout(400);
  const bulkRestore = await mark(page.locator('#bulkActionButton .dropdown-menu button', { hasText: 'Restore' }), 'bulk-restore');
  const bulkDelete = await mark(page.locator('#bulkActionButton .dropdown-menu button', { hasText: 'Delete' }), 'bulk-delete');
  await callout(page, [
    { selector: 'a[href*="archived=0"].btn', n: 1 },
    { selector: bulkRestore, n: 2, side: 'tl' },
    { selector: bulkDelete, n: 3, side: 'tl' },
  ]);
  await shot(page, `${G}/17-people-archived`);
  await clearCallouts(page);
  await page.keyboard.press('Escape');

  // ===== 18  People Import (Administration) ========================================================
  await goto(page, '/admin/people_import.php');
  await check(page, { text: ['People Import', 'Required columns'] });
  await callout(page, [
    { selector: await mark(page.locator('a', { hasText: 'Download a sample CSV template' }), 'csv-template'), n: 1 },
    { selector: 'input[type=file][name=file]', n: 2 },
    { selector: 'button[name=preview_people_import]', n: 3, side: 'tr' },
  ]);
  await shot(page, `${G}/18-people-import`);
  await clearCallouts(page);

  // ===== 19  People Import preview =================================================================
  const csv = path.join(os.tmpdir(), 'rivetit-people-import-demo.csv');
  fs.writeFileSync(csv, [
    'employee_id,name,email,job_title,department,site,manager_email,phone,mobile,start_date,employee_type,employment_status,work_arrangement',
    'E1080,Anika Desai,anika.desai@summitridge.example,CAD Technician,Engineering,,yuki.tanaka@summitridge.example,6085550180,,2026-11-02,employee,pre-hire,hybrid',
    'E1081,Lucas Ferreira,lucas.ferreira@summitridge.example,Line Lead,Production,,carlos.mendoza@summitridge.example,6085550181,,2026-11-09,employee,pre-hire,onsite',
    'E1044,Nadia Kowalski,nadia.kowalski@summitridge.example,Quality Inspector,Production,,aisha.rahman@summitridge.example,6085550144,,2026-10-12,employee,pre-hire,onsite',
    'E1082,Sam Okoye,sam.okoye@summitridge.example,Buyer,Purchasing,,,6085550182,,2026-11-09,employee,pre-hire,onsite',
    '',
  ].join('\n'));
  await page.setInputFiles('input[type=file][name=file]', csv);
  await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('button[name=preview_people_import]')]);
  await settle(page, 600);
  await check(page, { text: ['to create', 'to update', 'with errors'] });
  await callout(page, [
    { selector: 'div.card-body > p:first-of-type', n: 1 },
    { selector: await mark(page.locator('table tbody tr').nth(0).locator('td .badge'), 'imp-create'), n: 2 },
    { selector: await mark(page.locator('table tbody tr').nth(2).locator('td .badge'), 'imp-update'), n: 3 },
    { selector: await mark(page.locator('table tbody tr').nth(3).locator('td .badge'), 'imp-skip'), n: 4 },
    { selector: 'button[name=approve_people_import]', n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/19-people-import-preview`);
  await clearCallouts(page);
  await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('button[name=cancel_people_import]')]);
  await settle(page, 400);
  fs.rmSync(csv, { force: true });

  // ===== 20  Employee Workflow Templates ===========================================================
  await goto(page, '/admin/employee_workflow_templates.php');
  await check(page, { rows: 3, text: ['New Employee Onboarding', 'Employee Offboarding'] });
  await callout(page, [
    { selector: 'button.ajax-modal', n: 1, side: 'tr' },
    { selector: 'table tbody tr:first-child td:first-child a', n: 2 },
    { selector: 'table tbody tr:first-child a.btn', n: 3, side: 'tr' },
    { selector: 'table tbody tr:first-child .dropdown button', n: 4, side: 'tr' },
  ]);
  // (picture 20-workflow-templates is not used by the current guide pages)
  await clearCallouts(page);

  // ===== 21  Template tasks ========================================================================
  await setHeight(page, 1060);
  await page.locator('table tbody tr a', { hasText: 'New Employee Onboarding' }).first().click();
  await settle(page, 600);
  await check(page, { text: ['Add Task', 'Create the network account and mailbox'] });
  await callout(page, [
    { selector: 'table tbody tr:first-child button[name=move_employee_workflow_template_task_down]', n: 1, side: 'tr' },
    { selector: await mark(page.locator('table thead th', { hasText: 'Required' }), 'required-col'), n: 2, side: 'tr' },
    { selector: 'form input[name=title]', n: 3 },
    { selector: 'button[name=add_employee_workflow_template_task]', n: 4, side: 'tr' },
  ]);
  // (picture 21-workflow-template-tasks is not used by the current guide pages)
  await clearCallouts(page);
  await setHeight(page, 900);

  // ===== 22  Person page, Workflows card =============================================================
  await goto(page, nadiaUrl);
  const wfCard = page.locator('.card', { has: page.locator('h5.card-title', { hasText: 'Workflows' }) }).first();
  await callout(page, [
    { selector: await mark(wfCard.locator('a[href*="workflow_run.php"]'), 'run-link'), n: 1 },
    { selector: await mark(wfCard.locator('form .ts-wrapper').first(), 'wf-select'), n: 2 },
    { selector: await mark(wfCard.locator('button[name=start_employee_workflow]'), 'wf-start'), n: 3, side: 'tr' },
  ]);
  // (picture 22-person-workflows-card is not used by the current guide pages)
  await clearCallouts(page);
  const runHref = await wfCard.locator('a[href*="workflow_run.php"]').first().getAttribute('href');

  // ===== 23  Workflow checklist ======================================================================
  await goto(page, '/agent/' + runHref);
  await check(page, { text: ['Checklist', 'Cancel Workflow', 'Skipped:'] });
  await callout(page, [
    { selector: 'h3.card-title .badge', n: 1 },
    { selector: 'button[name=complete_workflow_run_task]', n: 2, side: 'tl' },
    { selector: 'button[data-bs-target^="#skipTaskModal"]', n: 3, side: 'tr' },
    { selector: 'button[name=reopen_workflow_run_task]', n: 4, side: 'tl' },
    { selector: 'button[name=cancel_workflow_run]', n: 5 },
  ]);
  await shot(page, `${G}/23-workflow-checklist`);
  await clearCallouts(page);

  // ===== 24  Onboarding Template (department onboarding checklist) ===================================
  await goto(page, '/admin/onboarding_templates.php');
  await check(page, { rows: 1, text: ['New Department Onboarding'] });
  await page.locator('table tbody tr a', { hasText: 'New Department Onboarding' }).first().click();
  await settle(page, 600);
  await check(page, { text: ['Onboarding Checklist'] });
  const obCard = page.locator('.card', { has: page.locator('h5', { hasText: 'Onboarding Checklist' }) }).first();
  await callout(page, [
    { selector: 'input[name=task_name]', n: 1 },
    { selector: '#checklist_tasks tr:first-child .drag-handle', n: 2 },
    { selector: '#checklist_tasks tr:first-child button[data-bs-toggle=dropdown]', n: 3, side: 'tr' },
  ]);
  await shot(page, `${G}/24-onboarding-template`, { selector: await mark(obCard, 'ob-card-shot') });
  await clearCallouts(page);


  // ===== 25  Template list with the auto-start card, starters and all four types =====================
  await setHeight(page, 1100);
  await goto(page, '/admin/employee_workflow_templates.php');
  await check(page, { rows: 5, text: ['Office Onboarding with Approvals', 'Department Transfer', 'Start workflows automatically'] });
  await callout(page, [
    { selector: await mark(page.locator('.card', { has: page.locator('h5.card-title', { hasText: 'Start workflows automatically' }) }), 'auto-card'), n: 1 },
    { selector: await mark(page.locator('a', { hasText: 'Start for many people' }), 'bulk-btn'), n: 2, side: 'tr' },
    { selector: await mark(page.locator('button.js-starter').first(), 'starter-btn'), n: 3 },
    { selector: await mark(page.locator('table tbody tr td .badge').nth(3), 'type-badge'), n: 4, side: 'tr' },
  ]);
  await shot(page, `${G}/25-workflow-template-list`);
  await clearCallouts(page);

  // ===== 26  Advanced template: approval, automated, waits for, due, delay, condition ================
  await setHeight(page, 1250);
  await page.locator('table tbody tr a', { hasText: 'Office Onboarding with Approvals' }).first().click();
  await settle(page, 600);
  await check(page, { text: ['Manager confirms the first-day plan', 'automated:'] });
  await page.evaluate(() => window.scrollTo(0, 0));
  await callout(page, [
    { selector: await mark(page.locator('.card', { has: page.locator('text=Onboarding form:') }), 'form-card'), n: 1 },
    { selector: await mark(page.locator('table tbody tr .badge', { hasText: 'approval' }), 'appr-badge'), n: 2, side: 'tr' },
    { selector: await mark(page.locator('table tbody tr .badge', { hasText: 'automated: Assign' }), 'auto-badge'), n: 3, side: 'tr' },
    { selector: await mark(page.locator('table thead th', { hasText: 'Waits for' }), 'waits-col'), n: 4 },
    { selector: await mark(page.locator('table tbody tr .text-info', { hasText: 'Runs 30 days' }), 'delay-note'), n: 5, side: 'tr' },
    { selector: await mark(page.locator('table tbody tr .fa-filter'), 'cond-note'), n: 6, side: 'tr' },
  ]);
  await shot(page, `${G}/26-advanced-template`);
  await clearCallouts(page);

  // ===== 27  Add Task form, automated action + conditions =============================================
  await page.locator('select[name=task_type]').last().selectOption('action');
  await page.locator('details summary').last().click();
  await page.waitForTimeout(400);
  const addForm = page.locator('form', { has: page.locator('button[name=add_employee_workflow_template_task]') }).first();
  await addForm.scrollIntoViewIfNeeded();
  await callout(page, [
    { selector: await mark(addForm.locator('select[name=task_type]'), 'f-type'), n: 1 },
    { selector: await mark(addForm.locator('select[name="depends_on[]"]'), 'f-deps'), n: 2, side: 'tr' },
    { selector: await mark(addForm.locator('input[name=due_offset_days]'), 'f-due'), n: 3, side: 'tr' },
    { selector: await mark(addForm.locator('select[name=action_type]'), 'f-action'), n: 4 },
    { selector: await mark(addForm.locator('input[name=delay_days]'), 'f-delay'), n: 5, side: 'tr' },
    { selector: await mark(addForm.locator('details'), 'f-cond'), n: 6 },
  ]);
  await shot(page, `${G}/27-template-task-form`, { selector: await mark(page.locator('.card', { has: page.locator('h6', { hasText: 'Add Task' }) }), 'addtask-card') });
  await clearCallouts(page);

  // ===== 28  Edit template: Onboarding form ============================================================
  await setHeight(page, 1100);
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.locator('.card-header .dropdown button').first().click();
  await page.waitForTimeout(300);
  await openModal(page, page.locator('.dropdown-menu.show a', { hasText: 'Edit Template' }));
  await callout(page, [
    { selector: '.modal.show #tmplActive', n: 1, side: 'tr' },
    { selector: '.modal.show input[name="vars[0][name]"]', n: 2 },
    { selector: '.modal.show select[name="vars[0][type]"]', n: 3, side: 'tr' },
    { selector: '.modal.show input[name="vars[1][options]"]', n: 4, side: 'tr' },
  ]);
  await shot(page, `${G}/28-template-onboarding-form`, { selector: '.modal.show .modal-content' });
  await clearCallouts(page);
  await closeModal(page);

  // ===== 29  Start a workflow for a person: form answers + Preview =====================================
  await setHeight(page, 1300);
  const hannahUrl = await personHref(page, 'Hannah Brooks');
  await goto(page, hannahUrl);
  await page.locator('#wfTemplateSelect + .ts-wrapper .ts-control').scrollIntoViewIfNeeded();
  await pickTom(page, '#wfTemplateSelect', 'Role Change');
  await pickTom(page, '#wfTemplateSelect', 'Office Onboarding');
  const wf2 = page.locator('.card', { has: page.locator('h5.card-title', { hasText: 'Workflows' }) }).first();
  await callout(page, [
    { selector: await mark(wf2.locator('#startWorkflowForm .ts-wrapper').first(), 'sw-select'), n: 1 },
    { selector: await mark(wf2.locator('fieldset.wf-vars:not([hidden])'), 'sw-form'), n: 2 },
    { selector: await mark(wf2.locator('button.js-skip-csrf'), 'sw-preview'), n: 3, side: 'tr' },
    { selector: await mark(wf2.locator('button[name=start_employee_workflow]'), 'sw-start'), n: 4, side: 'tr' },
  ]);
  await shot(page, `${G}/29-start-workflow-form`, { selector: await mark(wf2, 'sw-card') });
  await clearCallouts(page);
  const hannahId = new URL(hannahUrl, 'http://x').searchParams.get('contact_id');

  // ===== 30  Preview (dry run) =========================================================================
  await setHeight(page, 1000);
  await goto(page, '/admin/employee_workflow_templates.php');
  const tplHref = await page.locator('table tbody tr a', { hasText: 'Office Onboarding with Approvals' }).first().getAttribute('href');
  const tplId = new URL(tplHref, 'http://x/admin/').searchParams.get('id');
  await goto(page, `/agent/workflow_preview.php?contact_id=${hannahId}&workflow_template_id=${tplId}&wv=1`);
  await check(page, { text: ['dry run', 'Manager confirms the first-day plan'] });
  await callout(page, [
    { selector: await mark(page.locator('.alert-info'), 'pv-alert'), n: 1 },
    { selector: await mark(page.locator('table thead th', { hasText: 'Starts' }), 'pv-starts'), n: 2 },
    { selector: await mark(page.locator('table thead th', { hasText: 'What would happen' }), 'pv-what'), n: 3, side: 'tr' },
    { selector: await mark(page.locator('button[name=start_employee_workflow]'), 'pv-start'), n: 4, side: 'tr' },
  ]);
  await shot(page, `${G}/30-workflow-preview`);
  await clearCallouts(page);

  // ===== 31  A run with an approval, blocked tasks and a scheduled one ================================
  await goto(page, hannahUrl);
  const runHref2 = await page.locator('a[href*="workflow_run.php"]').first().getAttribute('href');
  await setHeight(page, 1150);
  await goto(page, '/agent/' + runHref2);
  await check(page, { text: ['Checklist', 'Waiting for:', 'Scheduled for'] });
  await callout(page, [
    { selector: await mark(page.locator('.progress').first(), 'run-progress'), n: 1, side: 'tl' },
    { selector: await mark(page.locator('input[name=approval_comment]'), 'run-approve'), n: 2 },
    { selector: await mark(page.locator('.fa-lock').first(), 'run-lock'), n: 3 },
    { selector: await mark(page.locator('.badge', { hasText: 'Scheduled for' }), 'run-sched'), n: 4, side: 'tr' },
    { selector: await mark(page.locator('button[name=run_scheduled_workflow_task_now]'), 'run-now'), n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/31-workflow-run-advanced`);
  await clearCallouts(page);

  // ===== 32  Start for many people: preview =============================================================
  await setHeight(page, 900);
  await goto(page, '/admin/bulk_onboarding.php');
  await check(page, { text: ['Start a workflow for many people'] });
  await callout(page, [
    { selector: '#bulkTemplate', n: 1 },
    { selector: '#bulkEmails', n: 2 },
    { selector: 'button[name=preview_bulk_onboarding]', n: 3, side: 'tr' },
  ]);
  await shot(page, `${G}/32-bulk-start`);
  await clearCallouts(page);

  // ===== 33  Move department ===============================================================================
  await goto(page, '/agent/contacts.php?q=Ben+Carter');
  await page.locator('table tbody tr').first().locator('button.btn-secondary').click();
  await page.waitForTimeout(300);
  await openModal(page, page.locator('.dropdown-menu.show a', { hasText: 'Move department' }).first());
  await pickTom(page, '.modal.show select[name=new_client_id]', 'Production');
  await callout(page, [
    { selector: '.modal.show .ts-wrapper', n: 1, side: 'tr' },
    { selector: '.modal.show input[name=unassign_items]', n: 2, side: 'tr' },
    { selector: '.modal.show button[name=move_contact_department]', n: 3, side: 'tl' },
  ]);
  await shot(page, `${G}/33-move-department`, { selector: '.modal.show .modal-content' });
  await clearCallouts(page);
  await closeModal(page);

  // ===== 34  HR requests (agent inbox) ====================================================================
  await goto(page, '/agent/hr_requests.php');
  await check(page, { text: ['HR requests'] });
  await callout(page, [
    { selector: await mark(page.locator('.btn-group a, .card-header a').filter({ hasText: 'Approved' }), 'hr-tabs'), n: 1, side: 'tr' },
  ]);
  await shot(page, `${G}/34-hr-requests`);
  await clearCallouts(page);

  // ===== 35  Workflows page (Service Desk > Workflows) ===================================================
  await setHeight(page, 900);
  await goto(page, '/agent/workflows.php');
  await check(page, { rows: 2, text: ['Start workflow', 'Edit templates'] });
  await callout(page, [
    { selector: 'input[name=q]', n: 1 },
    { selector: 'select[name=status]', n: 2 },
    { selector: 'select[name=type]', n: 3 },
    { selector: await mark(page.locator('button.ajax-modal', { hasText: 'Start workflow' }), 'wfp-start'), n: 4, side: 'tr' },
    { selector: await mark(page.locator('a', { hasText: 'Edit templates' }), 'wfp-edit'), n: 5, side: 'tr' },
    { selector: await mark(page.locator('table tbody tr').first().locator('a.btn', { hasText: 'Open' }), 'wfp-open'), n: 6, side: 'tl' },
  ]);
  await shot(page, `${G}/35-workflows-page`);
  await clearCallouts(page);

  // ===== 36 / 37  Tickets > New from workflow... ==========================================================
  await goto(page, '/agent/tickets.php');
  await page.locator('.btn-group button.dropdown-toggle-split[title="More ways to create tickets"]').first().click();
  await page.waitForTimeout(300);
  await callout(page, [
    { selector: await mark(page.locator('.dropdown-menu.show a', { hasText: 'New from workflow' }), 'nfw-item'), n: 1, side: 'tr' },
  ]);
  await shotClip(page, `36-new-from-workflow-menu`, { x: 700, y: 60, width: 740, height: 300 }, { keepHover: true });
  await clearCallouts(page);
  await setHeight(page, 1100);
  await openModal(page, page.locator('.dropdown-menu.show a', { hasText: 'New from workflow' }));
  await pickTom(page, '.modal.show select[name=contact_id]', 'Hannah Brooks').catch(async () => {
    await page.locator('.modal.show select[name=contact_id]').selectOption({ index: 1 });
  });
  await pickTom(page, '.modal.show #tfwTemplate', 'Office Onboarding').catch(async () => {
    await page.locator('.modal.show #tfwTemplate').selectOption({ index: 1 });
  });
  await callout(page, [
    { selector: '.modal.show select[name=contact_id] + .select2, .modal.show select[name=contact_id] + .ts-wrapper', n: 1 },
    { selector: '.modal.show #tfwTemplate + .select2, .modal.show #tfwTemplate + .ts-wrapper', n: 2 },
    { selector: '.modal.show button[name=start_employee_workflow]', n: 3, side: 'tl' },
  ]);
  await shot(page, `${G}/37-new-from-workflow`, { selector: '.modal.show .modal-content' });
  await clearCallouts(page);
  await closeModal(page);

  // ===== 38  The onboarding/offboarding switch =============================================================
  await setHeight(page, 900);
  await goto(page, '/admin/employee_workflow_templates.php');
  const hlCard = page.locator('.card', { has: page.locator('#workflows_hire_leave') }).first();
  await callout(page, [
    { selector: '#workflows_hire_leave', n: 1 },
    { selector: await mark(hlCard.locator('button[name=save_hire_leave_workflows]'), 'hl-save'), n: 2, side: 'tr' },
  ]);
  await shot(page, `${G}/38-hire-leave-switch`, { selector: await mark(hlCard, 'hl-card') });
  await clearCallouts(page);

  // ===== 39  Row menu with Clone ===========================================================================
  await setHeight(page, 1300);
  await goto(page, '/admin/employee_workflow_templates.php');
  const rowBtn = page.locator('table tbody tr').first().locator('.dropdown button, button[data-bs-toggle=dropdown]').first();
  await rowBtn.scrollIntoViewIfNeeded();
  await rowBtn.click();
  await page.waitForTimeout(300);
  await callout(page, [
    { selector: await mark(page.locator('.dropdown-menu.show a', { hasText: 'Clone' }), 'clone-item'), n: 1, side: 'tl' },
  ]);
  await shot(page, `${G}/39-template-clone-menu`);
  await clearCallouts(page);
  await page.keyboard.press('Escape');

  // ===== 40  Built-in presets, including "Open an onboarding ticket" =======================================
  await setHeight(page, 1100);
  await page.locator('table tbody tr a', { hasText: 'New Employee Onboarding' }).first().click();
  await settle(page, 600);
  await page.selectOption('#presetSelect', { label: 'Open an onboarding ticket' });
  await page.waitForTimeout(400);
  const presetCard = page.locator('.card', { has: page.locator('#presetSelect') }).first();
  await presetCard.scrollIntoViewIfNeeded();
  await callout(page, [
    { selector: '#presetSelect', n: 1 },
    { selector: await mark(page.locator('#presetDesc'), 'preset-desc'), n: 2, side: 'tr' },
    { selector: 'button[name=add_workflow_preset]', n: 3, side: 'tr' },
  ]);
  await shot(page, `${G}/40-workflow-presets`, { selector: await mark(presetCard, 'preset-card') });
  await clearCallouts(page);

  // ===== 41  Onboarding Packet window (person page) ========================================================
  await setHeight(page, 1500);
  await goto(page, nadiaUrl);
  await page.locator('.dropdown-toggle, button', { hasText: /^\s*New\s*$/ }).first().click();
  await page.waitForTimeout(300);
  await openModal(page, page.locator('.dropdown-menu.show a', { hasText: 'Onboarding Packet' }));
  await page.fill('.modal.show input[name=start_date]', '2026-12-27');
  await page.fill('.modal.show input[name="computer[name]"]', 'SR-LAP-0412');
  await page.fill('.modal.show input[name="computer[username]"]', 'nkowalski');
  await page.fill('.modal.show input[name="email[name]"]', 'nadia.kowalski@summitridge.example');
  await page.click('.modal.show .modal-title');
  await callout(page, [
    { selector: '.modal.show #obpk-department ~ .select2-container, .modal.show #obpk-department ~ .ts-wrapper', n: 1 },
    { selector: '.modal.show input[name="computer[change]"][type=checkbox]', n: 2, side: 'tr' },
    { selector: '.modal.show input[name="computer[save]"][type=checkbox]', n: 3, side: 'tr' },
    { selector: '.modal.show input[name="email[name]"]', n: 4 },
    { selector: '.modal.show #obpk-email-same', n: 5, side: 'tr' },
    { selector: '.modal.show #obpk-add-software', n: 6, side: 'tr' },
    { selector: '.modal.show button[type=submit]', n: 7, side: 'tl' },
  ]);
  await shot(page, `${G}/41-onboarding-packet-window`, { selector: '.modal.show .modal-content' });
  await clearCallouts(page);
  await closeModal(page);

  // ===== 42  Onboarding Packet menu entry on a ticket ======================================================
  await setHeight(page, 900);
  await goto(page, '/agent/tickets.php');
  const tHref = await page.locator('table tbody tr a[href^="ticket.php"]').first().getAttribute('href');
  await goto(page, '/agent/' + tHref);
  await page.locator('#newItemDropdown').click();
  await page.waitForTimeout(300);
  await callout(page, [
    { selector: await mark(page.locator('.dropdown-menu.show a', { hasText: 'Onboarding Packet' }), 'tk-packet'), n: 1, side: 'tl' },
  ]);
  await shot(page, `${G}/42-ticket-packet-menu`);
  await clearCallouts(page);
  await page.keyboard.press('Escape');

  // ===== 43  Administration > Templates > Onboarding packet ================================================
  await setHeight(page, 1500);
  await goto(page, '/admin/onboarding_packet_template.php');
  await check(page, { text: ['Onboarding Packet', 'Restore defaults'] });
  await callout(page, [
    { selector: await mark(page.locator('a[href="settings_it_department.php"]'), 'pk-it'), n: 1, side: 'tr' },
    { selector: await mark(page.locator('a[href="settings_appearance.php"]'), 'pk-acc'), n: 2, side: 'tr' },
    { selector: '#opt-title', n: 3 },
    { selector: '#opt-intro', n: 4 },
    { selector: 'button[name=save_onboarding_packet_template]', n: 5, side: 'tr' },
    { selector: 'button[name=reset_onboarding_packet_template]', n: 6, side: 'tr' },
  ]);
  await shot(page, `${G}/43-onboarding-packet-template`, { fullPage: true });
  await clearCallouts(page);

  // ===== 44  The generated packet (first page of the PDF) ==================================================
  // Generated for the demo person with nothing ticked to save and no ticket copy, so nothing is stored.
  await setHeight(page, 1500);
  await goto(page, nadiaUrl);
  await page.locator('.dropdown-toggle, button', { hasText: /^\s*New\s*$/ }).first().click();
  await page.waitForTimeout(300);
  await openModal(page, page.locator('.dropdown-menu.show a', { hasText: 'Onboarding Packet' }));
  await page.fill('.modal.show input[name=start_date]', '2026-12-27');
  await page.fill('.modal.show input[name=manager_name]', 'Aisha Rahman');
  await page.fill('.modal.show input[name="computer[name]"]', 'SR-LAP-0412');
  await page.fill('.modal.show input[name="computer[username]"]', 'nkowalski');
  await page.fill('.modal.show input[name="computer[password]"]', 'Sample-Pass-2026');
  await page.fill('.modal.show input[name="email[name]"]', 'nadia.kowalski@summitridge.example');
  await page.check('.modal.show #obpk-email-same');
  const [dl] = await Promise.all([
    page.waitForEvent('download', { timeout: 30000 }),
    page.click('.modal.show #obpk-form button[type=submit]'),
  ]);
  const pdfFile = path.join(os.tmpdir(), 'ug-onboarding-packet.pdf');
  await dl.saveAs(pdfFile);
  require('child_process').execFileSync('pdftoppm', ['-png', '-r', '80', '-f', '1', '-l', '1', '-singlefile', pdfFile, path.join(os.tmpdir(), 'ug-onboarding-packet')]);
  fs.mkdirSync(path.join(OUT, G), { recursive: true });
  fs.copyFileSync(path.join(os.tmpdir(), 'ug-onboarding-packet.png'), path.join(OUT, G, '44-onboarding-packet-pdf.png'));
  console.log('saved', `${G}/44-onboarding-packet-pdf.png`);
  fs.rmSync(pdfFile, { force: true });
  await closeModal(page);

  await browser.close();
  console.log('organization captures done');
})().catch((e) => { console.error(e); process.exit(1); });
