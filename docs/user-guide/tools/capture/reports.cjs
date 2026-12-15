// Screenshots for the "Dashboard and reports" pages (group 8, image folder images/reports/):
//   60-dashboard-and-widgets.md
//   61-reports-saved-views-exports-and-schedules.md
//   62-report-reference.md
//   63-power-bi-and-reporting-views.md
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/reports.cjs
//   GUIDE_CLEAN=1 ...   writes the call-out-free copies into images-clean/reports/
//   Only some sections: node reports.cjs dash | reports | ref | bi   (default: all)
//
// Needs seed/90-reports.sql (a year of ticket history, the open queue, credential rotation dates) and
// seed/91-reports-views-schedules.sql (saved views, schedules, recipient groups, Alex's 12-widget dashboard), plus whatever
// the other chapters seed (assets, RMM alerts, training, service catalog requests).
//
// Almost everything is read-only. The only writes are on the dashboard of the demo administrator: for the widgets Alex does not
// show by default the script adds them, photographs them and removes them again, and it hides one widget and shows it again.
// If it is stopped half way, re-run seed/91 to restore the layout. It never saves a view, schedule or recipient group.

const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');
const { launch, login, goto, shot, callout, clearCallouts, settle, BASE, OUT, CLEAN } = require('../lib.cjs');

const problems = [];
function fail(msg) { problems.push(msg); console.error('PROBLEM:', msg); }
const want = new Set(process.argv.slice(2));
const run = (name) => want.size === 0 || want.has(name);

// The app runs in the company time zone (America/Chicago in the demo).
function appDate(offsetDays = 0) {
  const d = new Date(Date.now() + offsetDays * 86400000);
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Chicago', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(d);
  const g = (t) => parts.find((p) => p.type === t).value;
  return { ymd: `${g('year')}-${g('month')}-${g('day')}`, year: Number(g('year')), month: Number(g('month')) };
}

async function open(page, url, mustHave = []) {
  await goto(page, url);
  const text = await page.locator('body').innerText();
  if (/Fatal error|Uncaught|Parse error|Warning:|Notice:|Deprecated:|undefined/.test(text)) fail(`PHP/JS message on ${url}`);
  if (/You don't have access to this page|Your role needs/.test(text) && !url.includes('no-access')) fail(`Access denied on ${url}`);
  for (const sel of mustHave) if ((await page.locator(sel).count()) === 0) fail(`Missing ${sel} on ${url}`);
}
async function chartsDone(page, ms = 1900) { await page.waitForTimeout(ms); }
async function setView(page, h) { await page.setViewportSize({ width: 1440, height: h }); await settle(page, 350); }

// Screenshot the union of several elements (plus a margin) as one picture.
async function clipShot(page, rel, selectors, { pad = 8 } = {}) {
  const box = await page.evaluate(({ selectors, pad }) => {
    const rs = selectors.map((s) => document.querySelector(s)).filter(Boolean).map((e) => e.getBoundingClientRect());
    if (!rs.length) return null;
    const x1 = Math.min(...rs.map((r) => r.left)), y1 = Math.min(...rs.map((r) => r.top));
    const x2 = Math.max(...rs.map((r) => r.right)), y2 = Math.max(...rs.map((r) => r.bottom));
    return { x: Math.max(0, x1 - pad), y: Math.max(0, y1 + window.scrollY - pad), width: x2 - x1 + 2 * pad, height: y2 - y1 + 2 * pad };
  }, { selectors, pad });
  if (!box) { fail(`clipShot ${rel}: nothing found`); return; }
  const file = path.join(OUT, rel.endsWith('.png') ? rel : `${rel}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  await page.mouse.move(2, 2);
  await settle(page, 300);
  await page.screenshot({ path: file, fullPage: true, clip: box });
  console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..'), file));
}

// A gallery: clones the static cards of some widgets into one tidy grid and photographs it.
async function gallery(page, rel, ids, cols = 3) {
  const ok = await page.evaluate(({ ids, cols }) => {
    document.getElementById('ug-gallery')?.remove();
    const wrap = document.createElement('div');
    wrap.id = 'ug-gallery';
    wrap.style.cssText = `position:absolute;left:272px;top:80px;width:1130px;z-index:5;display:grid;grid-template-columns:repeat(${cols},1fr);gap:12px;align-items:start;padding:12px;background:var(--tblr-bg-surface-secondary,#f6f8fb);`;
    let n = 0;
    for (const id of ids) {
      const el = document.querySelector(`[data-widget="${id}"] .card`);
      if (!el) continue;
      const c = el.cloneNode(true);
      c.style.margin = '0';
      wrap.appendChild(c);
      n++;
    }
    document.body.appendChild(wrap);
    window.scrollTo(0, 0);
    return n;
  }, { ids, cols });
  if (ok !== ids.length) fail(`gallery ${rel}: only ${ok} of ${ids.length} widgets found`);
  await page.waitForTimeout(300);
  await shot(page, rel, { selector: '#ug-gallery' });
  await page.evaluate(() => document.getElementById('ug-gallery')?.remove());
}

async function dashPost(page, action, widget, extra = {}) {
  const csrf = await page.locator('#dash-widgets').getAttribute('data-csrf');
  const form = { csrf_token: csrf, layout_action: action, widget, customise: '1', ...extra };
  const r = await page.context().request.post(`${BASE}/agent/my_dashboard.php`, { form, maxRedirects: 0 }).catch((e) => e);
  return r;
}

(async () => {
  const { browser, page } = await launch();
  await login(page, 'admin');

  // ================================================================= DASHBOARD (page 60)
  if (run('dash')) {
    await open(page, '/agent/my_dashboard.php', ['#dash-widgets', '[data-widget="tickets_by_status"]']);
    await chartsDone(page);
    await setView(page, 900);
    await callout(page, [
      { selector: 'aside .nav-link[href="/agent/my_dashboard.php"]', n: 1, side: 'tr' },
      { selector: 'a[href="my_dashboard.php?customise=1"]', n: 2, side: 'bl' },
      { selector: '[data-widget="tickets_opened_today"] .card', n: 3 },
      { selector: '[data-widget="tickets_by_status"] .card', n: 4 },
      { selector: '[data-widget="sla_at_risk"] .card-body table tbody tr:first-child td:first-child a', n: 5, side: 'tr' },
    ]);
    await shot(page, 'reports/01-dashboard-top');
    await clearCallouts(page);

    // The whole page, to show how widgets of different sizes pack together.
    await shot(page, 'reports/02-dashboard-full', { fullPage: true });

    // Chart types: Alex has "by status" as bars and "by priority" as a pie.
    await chartsDone(page, 600);
    await clipShot(page, 'reports/03-dashboard-chart-types', ['[data-widget="tickets_by_status"] .card', '[data-widget="tickets_by_priority"] .card']);

    // The widgets a technician sees by default: 30 of them, which is the cap.
    // ---- Customise mode
    await open(page, '/agent/my_dashboard.php?customise=1', ['.dash-drag', 'button[data-bs-target="#dash-add-widget"]']);
    await chartsDone(page, 1200);
    await setView(page, 1180);
    await callout(page, [
      { selector: 'button[data-bs-target="#dash-reset-modal"]', n: 1, side: 'bl' },
      { selector: 'a.btn-primary[href="my_dashboard.php"]', n: 2, side: 'tr' },
      { selector: '.card-header.py-2 strong', n: 3, side: 'tr' },
      { selector: 'button[data-bs-target="#dash-add-widget"]', n: 4, side: 'tr' },
      { selector: '[data-widget="tickets_by_status"] .dash-drag', n: 5 },
      { selector: '[data-widget="tickets_by_status"] .card-header .d-flex.gap-1', n: 6, side: 'br' },
    ]);
    await shot(page, 'reports/04-customise-mode');
    await clearCallouts(page);

    // Close-up of the card controls: size (3 buttons), chart type (3), hide, remove.
    await page.evaluate(() => { const c = document.querySelector('[data-widget="tickets_by_status"]'); c && c.scrollIntoView({ block: 'center' }); });
    await settle(page, 300);
    const ctl = '[data-widget="tickets_by_status"] .card-header';
    await callout(page, [
      { selector: `${ctl} .dash-drag`, n: 1 },
      { selector: `${ctl} form:nth-child(1)`, n: 2, side: 'bl' },
      { selector: `${ctl} form:nth-child(4)`, n: 3, side: 'bl' },
      { selector: `${ctl} form:nth-child(7)`, n: 4, side: 'bl' },
      { selector: `${ctl} form:nth-child(8)`, n: 5, side: 'br' },
    ]);
    await shot(page, 'reports/05-card-controls', { selector: '[data-widget="tickets_by_status"] .card' });
    await clearCallouts(page);

    // Add a widget panel, expanded.
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.click('button[data-bs-target="#dash-add-widget"]');
    await page.waitForTimeout(700);
    await setView(page, 900);
    await callout(page, [
      { selector: 'button[data-bs-target="#dash-add-widget"]', n: 1, side: 'bl' },
      { selector: '#dash-add-widget .dash-add-category', n: 2 },
      { selector: '#dash-add-widget .dash-chip', n: 3 },
    ]);
    await shot(page, 'reports/06-add-a-widget');
    await clearCallouts(page);

    // A hidden widget (hide it, photograph it, show it again).
    const hid = await dashPost(page, 'toggle', 'csat');
    await open(page, '/agent/my_dashboard.php?customise=1', ['[data-widget="csat"]']);
    if (!(await page.locator('[data-widget="csat"]').innerText()).includes('Hidden. Choose Show')) fail('hide did not take effect');
    await callout(page, [{ selector: '[data-widget="csat"] .card-header .d-flex.gap-1 form:nth-last-child(2)', n: 1, side: 'bl' }]);
    await shot(page, 'reports/07-hidden-widget', { selector: '[data-widget="csat"] .card' });
    await clearCallouts(page);
    await dashPost(page, 'toggle', 'csat');

    // Widgets Alex does not show by default: add, photograph, remove.
    const extra = ['rmm_devices_offline', 'rmm_patches_pending', 'training_expiring', 'training_achievements_month', 'rmm_alerts_open'];
    const added = [];
    for (const w of extra) { await dashPost(page, 'add', w); added.push(w); }
    await open(page, '/agent/my_dashboard.php', ['#dash-widgets']);
    await chartsDone(page, 800);
    await gallery(page, 'reports/12-widgets-rmm-training', ['rmm_devices_offline', 'rmm_alerts_open', 'rmm_patches_pending', 'training_expiring', 'training_achievements_month', 'training_overdue'], 3);
    for (const w of added) { if (w !== 'rmm_alerts_open') await dashPost(page, 'remove', w); }

    // ---- A second user with the default dashboard (Priya Nair, technician): 30 widgets, the cap.
    const tech = await launch();
    await login(tech.page, 'tech');
    await open(tech.page, '/agent/my_dashboard.php', ['#dash-widgets', '#dash-year']);
    await chartsDone(tech.page);
    await callout(tech.page, [
      { selector: '#dash-year', n: 1, side: 'bl' },
      { selector: 'a[href="my_dashboard.php?customise=1"]', n: 2, side: 'bl' },
      { selector: '[data-widget="tickets_flow_year"] .card', n: 3 },
    ]);
    await shot(tech.page, 'reports/08-year-picker', { fullPage: false });
    await clearCallouts(tech.page);
    await setView(tech.page, 900);
    await open(tech.page, '/agent/my_dashboard.php?customise=1', ['#dash-widgets']);
    await tech.page.click('button[data-bs-target="#dash-add-widget"]');
    await tech.page.waitForTimeout(700);
    await callout(tech.page, [
      { selector: '#dash-add-widget .alert-warning', n: 1 },
      { selector: 'button[data-bs-target="#dash-add-widget"]', n: 2, side: 'bl' },
      { selector: '#dash-add-widget .dash-chip', n: 3 },
    ]);
    await shot(tech.page, 'reports/09-widget-limit');
    await clearCallouts(tech.page);

    // Galleries of the widgets, from the technician's default dashboard (every widget the role may read).
    await open(tech.page, '/agent/my_dashboard.php', ['#dash-widgets']);
    await chartsDone(tech.page, 800);
    await gallery(tech.page, 'reports/10-widgets-numbers', ['tickets_opened_today', 'tickets_resolved_week', 'tickets_waiting_on_customer', 'avg_resolution', 'csat', 'tickets_created_year',
      'tickets_resolved_year', 'avg_resolution_year', 'departments_active', 'departments_added_year', 'contacts_added_year', 'assets_added_year', 'projects_open'], 4);
    await gallery(tech.page, 'reports/11-widgets-lists', ['tickets_by_status', 'tickets_by_priority', 'tickets_by_category', 'tickets_by_technician_open', 'tickets_resolved_by_technician_year',
      'assets_by_type', 'assets_by_status', 'needs_attention'], 3);
    await gallery(tech.page, 'reports/13-widgets-tables', ['sla_at_risk', 'my_tickets', 'expiring', 'workflow_runs_in_progress', 'workflow_tasks_due', 'project_tasks_due', 'project_tasks_overdue'], 2);
    await gallery(tech.page, 'reports/14-widgets-charts', ['created_vs_closed', 'tickets_flow_year'], 1);
    await tech.browser.close();

    // The two switches that change a dashboard widget (Administration > Settings > Ticketing > Reporting).
    await open(page, '/admin/settings_ticket.php', ['#avgResolutionEnableSwitch']);
    await page.evaluate(() => {
      const h = [...document.querySelectorAll('h6')].find((n) => n.textContent.trim() === 'Reporting');
      if (h) { h.scrollIntoView({ block: 'start' }); window.scrollBy(0, -80); }
    });
    await settle(page, 300);
    await callout(page, [
      { selector: '#avgResolutionEnableSwitch', n: 1, side: 'tr' },
      { selector: '#avgResolutionExcludeProjectsSwitch', n: 2, side: 'tr' },
      { selector: '#csatEnableSwitch', n: 3, side: 'tr' },
    ]);
    await shot(page, 'reports/15-ticketing-reporting-settings');
    await clearCallouts(page);
  }

  // ================================================================= REPORTS (page 61)
  if (run('reports')) {
    await open(page, '/agent/reports/', ['.it-stat-grid', '.rc-grid']);
    await setView(page, 1000);
    await callout(page, [
      { selector: 'aside .navbar-nav', n: 1, side: 'tr' },
      { selector: '.it-stat-grid', n: 2 },
      { selector: '.rc-item[href$="service_desk.php"]', n: 3 },
      { selector: '.rc-item[href$="schedules.php"]', n: 4 },
    ]);
    await shot(page, 'reports/20-reports-hub');
    await clearCallouts(page);

    await open(page, '/agent/reports/service_desk.php?canned_date=last90', ['#rpt-saved-view', '#rpt-filters-toggle']);
    await chartsDone(page);
    await setView(page, 900);
    await callout(page, [
      { selector: '#rpt-saved-view', n: 1 },
      { selector: '#rpt-filters-toggle', n: 2 },
      { selector: 'button[data-bs-target="#rpt-save-view"]', n: 3 },
      { selector: 'a.btn[href="/agent/reports/saved_views.php"]', n: 4 },
      { selector: 'a.btn-success[href*="export=csv"]', n: 5, side: 'tr' },
      { selector: 'a[href*="export=pdf"]', n: 6, side: 'tr' },
      { selector: 'a[href*="print=1"]', n: 7, side: 'tr' },
      { selector: '.card.d-print-none a[href="/agent/reports/schedules.php"]', n: 8, side: 'tr' },
      { selector: '.rpt-headline', n: 9, side: 'bl' },
    ]);
    await shot(page, 'reports/21-report-toolbar');
    await clearCallouts(page);

    // Date range picker, open
    await page.click('.drp-btn');
    await page.waitForTimeout(500);
    await callout(page, [{ selector: '.drp-btn', n: 1 }, { selector: '.drp-presets', n: 2, side: 'tr' }]);
    await shot(page, 'reports/22-date-range-picker');
    await clearCallouts(page);

    // Filters panel with two filters applied
    const prio = 'High';
    await open(page, `/agent/reports/service_desk.php?canned_date=last90&f_priority=${prio}`, ['#rpt-filters']);
    await chartsDone(page);
    if (!(await page.locator('#rpt-filters.show').count())) { await page.click('#rpt-filters-toggle'); }
    await page.waitForTimeout(700);
    await callout(page, [
      { selector: '#rpt-filters-toggle', n: 1 },
      { selector: '#rpt-f_client', n: 2 },
      { selector: '#rpt-f_priority', n: 3 },
      { selector: '#rpt-filter-form .btn-primary', n: 4, side: 'tr' },
    ]);
    await shot(page, 'reports/23-filters-panel');
    await clearCallouts(page);

    // Save this view
    await open(page, '/agent/reports/service_desk.php?canned_date=last90&f_priority=High', ['#rpt-save-view']);
    await page.click('button[data-bs-target="#rpt-save-view"]');
    await page.waitForTimeout(600);
    await page.fill('#rpt-view-name', 'Last 90 days, high priority');
    await callout(page, [
      { selector: '#rpt-view-name', n: 1 },
      { selector: '#rpt-view-shared', n: 2 },
      { selector: '#rpt-save-view .btn-primary', n: 3, side: 'tr' },
    ]);
    await shot(page, 'reports/24-save-view');
    await clearCallouts(page);

    // Manage saved views
    await open(page, '/agent/reports/saved_views.php', ['table']);
    if ((await page.locator('table tbody tr').count()) < 4) fail('saved views list looks empty');
    await callout(page, [
      { selector: 'table tbody tr:first-child td:nth-child(2) input', n: 1 },
      { selector: 'table tbody tr:first-child td:nth-child(4) input', n: 2 },
      { selector: 'table tbody tr:first-child td:nth-child(5)', n: 3, side: 'tr' },
    ]);
    await shot(page, 'reports/25-saved-views');
    await clearCallouts(page);

    // PDF: fetch the file as Alex and draw its first page.
    const pdfRes = await page.context().request.get(`${BASE}/agent/reports/service_desk.php?canned_date=last90&export=pdf`);
    const pdfBuf = await pdfRes.body();
    if (!pdfRes.ok() || pdfBuf.slice(0, 5).toString() !== '%PDF-') fail('Service Desk PDF export did not return a PDF');
    else {
      const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'ugpdf-'));
      fs.writeFileSync(path.join(tmp, 'r.pdf'), pdfBuf);
      execFileSync('pdftoppm', ['-png', '-r', '70', '-f', '1', '-l', '1', '-singlefile', path.join(tmp, 'r.pdf'), path.join(tmp, 'page')]);
      const dest = path.join(OUT, 'reports/26-pdf-download.png');
      fs.mkdirSync(path.dirname(dest), { recursive: true });
      fs.copyFileSync(path.join(tmp, 'page.png'), dest);
      console.log('saved reports/26-pdf-download.png');
    }

    // Scheduled reports
    await open(page, '/agent/reports/schedules.php', ['select[name=schedule_source]', 'select[name=schedule_delivery]', 'select[name=schedule_frequency]', 'input[name=schedule_recipients]']);
    if ((await page.locator('table.table-striped tbody tr').count()) < 4) fail('No report schedules to show');
    await setView(page, 1000);
    await page.selectOption('select[name=schedule_source]', 'r:ticket_backlog');
    await page.selectOption('select[name=schedule_delivery]', 'pdf');
    await page.selectOption('select[name=schedule_frequency]', 'weekly');
    await page.fill('input[name=schedule_recipients]', 'alex.morgan@summitridge.example');
    await callout(page, [
      { selector: 'select[name=schedule_source]', n: 1 },
      { selector: 'select[name=schedule_delivery]', n: 2 },
      { selector: 'select[name=schedule_frequency]', n: 3 },
      { selector: 'input[name=schedule_recipients]', n: 4 },
      { selector: 'button[type=submit].btn-primary.btn-block', n: 5, side: 'tr' },
      { selector: 'input[name^="group_target"]', n: 6 },
    ]);
    await shot(page, 'reports/27-schedule-form');
    await clearCallouts(page);

    await page.click('button[data-bs-target="#rpt-groups"]');
    await page.waitForTimeout(700);
    await callout(page, [
      { selector: '#grp-name', n: 1 },
      { selector: '#grp-rcpt', n: 2 },
      { selector: '#rpt-groups table', n: 3 },
    ]);
    await clipShot(page, 'reports/28-recipient-groups', ['button[data-bs-target="#rpt-groups"]', '#rpt-groups']);
    await clearCallouts(page);

    await page.evaluate(() => document.querySelector('table.table-striped').scrollIntoView({ block: 'start' }));
    await settle(page, 300);
    await callout(page, [
      { selector: 'table.table-striped thead th:nth-child(2)', n: 1 },
      { selector: 'table.table-striped tbody tr:nth-child(3) td:nth-child(4)', n: 2 },
      { selector: 'table.table-striped tbody tr:first-child td:nth-child(6)', n: 3 },
      { selector: 'table.table-striped tbody tr:first-child td:nth-child(9)', n: 4, side: 'tr' },
    ]);
    await clipShot(page, 'reports/29-schedule-list', ['table.table-striped'], { pad: 24 });
    await clearCallouts(page);

    await callout(page, [{ selector: 'input[name=allowed_recipients]', n: 1 }]);
    await clipShot(page, 'reports/30-approved-recipients', ['input[name=allowed_recipients]', 'input[name=allowed_recipients] ~ button']);
    await clearCallouts(page);

    // A role without Reporting
    const tech = await launch();
    await login(tech.page, 'tech');
    await tech.page.goto(`${BASE}/agent/reports/`, { waitUntil: 'domcontentloaded' });
    await settle(tech.page);
    if (!/Your role needs/.test(await tech.page.locator('body').innerText())) fail('Technician was not denied the Reports page');
    await shot(tech.page, 'reports/31-no-access');
    await tech.browser.close();
  }

  // ================================================================= REPORT REFERENCE (page 62)
  if (run('ref')) {
    await setView(page, 900);
    const to = appDate(0);
    const R = '/agent/reports/';
    const tour = async (rel, url, must, marks, opts = {}) => {
      await open(page, url, must);
      if (opts.charts !== false) await chartsDone(page, opts.wait || 1900);
      if (opts.height) await setView(page, opts.height); else await setView(page, 900);
      await callout(page, marks);
      await shot(page, rel, opts.fullPage ? { fullPage: true } : {});
      await clearCallouts(page);
      if (opts.height) await setView(page, 900);
    };
    await tour('reports/40-service-desk', R + 'service_desk.php?canned_date=last90', ['#volumeTrendChart', '#agingChart'], [
      { selector: '.rpt-headline', n: 1 }, { selector: '.drp', n: 2 }, { selector: '.it-stat-grid, .row.px-3', n: 3 }, { selector: '#volumeTrendChart', n: 4 }, { selector: '#agingChart', n: 5 },
    ], { height: 1250 });
    await tour('reports/41-tickets', R + 'ticket_summary.php', ['#tickets'], [
      { selector: '.rpt-headline', n: 1 }, { selector: '#ticket-summary-year', n: 2 }, { selector: '.table-responsive-sm', n: 3 },
    ]);
    await tour('reports/42-day-by-day', R + 'ticket_day_breakdown.php?canned_date=last30', ['#dayBreakdownChart'], [
      { selector: '.rpt-headline', n: 1 }, { selector: '#dayBreakdownChart', n: 2 }, { selector: 'table', n: 3 },
    ], { height: 1100 });
    const m = to.month, y = to.year;
    await tour('reports/43-tickets-by-department', R + `ticket_by_client.php?year=${y}&month=${m}`, ['select[name=year]', 'select[name=month]'], [
      { selector: '.rpt-headline', n: 1 }, { selector: 'select[name=year]', n: 2 }, { selector: 'select[name=month]', n: 3 },
    ], { charts: false, height: 1300 });
    await tour('reports/44-time-by-technician', R + `time_by_tech.php?year=${y}`, ['select[name=year]'], [
      { selector: '.rpt-headline', n: 1 }, { selector: 'select[name=year]', n: 2 }, { selector: 'table', n: 3 },
    ], { charts: false });
    await tour('reports/45-technician-performance', R + 'technician_performance.php?canned_date=last90', ['#tpHoursChart'], [
      { selector: '.rpt-headline', n: 1 }, { selector: '.it-stat-grid', n: 2 }, { selector: '#tpHoursChart', n: 3 }, { selector: '.table-responsive-sm', n: 4 },
    ], { height: 1150 });
    await tour('reports/46-customer-satisfaction', R + 'csat.php?canned_date=last90', ['#csatDistChart', '#csatTrendChart'], [
      { selector: '.rpt-headline', n: 1 }, { selector: '#csatDistChart', n: 2 }, { selector: '#csatTrendChart', n: 3 },
    ], { height: 1100 });
    await tour('reports/47-service-catalog', R + 'service_catalog.php?canned_date=last90', ['.catalog-report-stats'], [
      { selector: '.catalog-report-stats', n: 1 }, { selector: 'table', n: 2 },
    ], { charts: false, height: 1100 });
    if (/No catalog requests in this period/.test(await page.locator('body').innerText())) fail('Service Catalog Requests report is empty (seed catalog requests)');
    await tour('reports/48-rmm-health', R + 'rmm_health.php?canned_date=last90', ['#rmmCanned, .drp'], [
      { selector: '.rpt-headline', n: 1 }, { selector: '#rmmTrendChart', n: 2 },
    ], { height: 1250 });
    await tour('reports/49-sla-breach-aging', R + 'sla_breach_aging.php?canned_date=last90', ['.it-stat-grid'], [
      { selector: '.drp', n: 1 }, { selector: '.it-stat-grid', n: 2 }, { selector: '.card-title', n: 3 },
    ], { charts: false, height: 1300 });
    await tour('reports/50-ticket-backlog', R + 'ticket_backlog.php?weeks=12', ['#bl-weeks'], [
      { selector: '#bl-weeks', n: 1 }, { selector: '.it-stat-grid', n: 2 }, { selector: '.card-title', n: 3 },
    ], { charts: false, height: 1300 });
    await tour('reports/51-asset-lifecycle', R + 'asset_lifecycle.php?days=365&age_years=3', ['#al-days'], [
      { selector: '#al-days', n: 1 }, { selector: '#al-age', n: 2 }, { selector: '.it-stat-grid', n: 3 },
    ], { charts: false, height: 1250 });
    await tour('reports/52-credential-rotation', R + 'credential_rotation.php', ['input[name=days]'], [
      { selector: 'input[name=days]', n: 1 }, { selector: '.rpt-headline', n: 2 },
    ], { charts: false });
    await tour('reports/53-credential-rotation-due', R + 'credential_rotation_v2.php', ['input[name=days]'], [
      { selector: 'input[name=days]', n: 1 }, { selector: '.rpt-headline', n: 2 },
    ], { charts: false });
    await tour('reports/54-department-time-audit', R + 'client_ticket_time_detail.php', ['select[name=billing_increment], form'], [
      { selector: 'form select', n: 1 },
    ], { charts: false });
    await tour('reports/55-included-support-issues', R + 'included_issues.php', ['select'], [
      { selector: '.rpt-headline', n: 1 },
    ], { charts: false });
  }

  // ================================================================= POWER BI (page 63)
  if (run('bi')) {
    await setView(page, 900);
    await open(page, '/admin/reporting.php', ['button[name=rebuild_reporting_views]']);
    await callout(page, [
      { selector: '.card-body.p-0, .card.mb-3 .card-body', n: 1 },
      { selector: 'button[name=rebuild_reporting_views]', n: 2, side: 'tr' },
    ]);
    await shot(page, 'reports/60-reporting-page');
    await clearCallouts(page);
    await page.evaluate(() => { const t = [...document.querySelectorAll('h4.card-title')].find((h) => h.textContent.trim() === 'Views'); t && t.scrollIntoView({ block: 'start' }); });
    await settle(page, 300);
    await clipShot(page, 'reports/61-reporting-views', ['h4.card-title ~ *'].slice(0, 0).concat(['.table.table-sm.align-middle']));
    await page.evaluate(() => { const t = [...document.querySelectorAll('h4.card-title')].find((h) => h.textContent.startsWith('Create or rotate')); t && t.scrollIntoView({ block: 'start' }); });
    await settle(page, 300);
    await callout(page, [
      { selector: 'input[name=account_user]', n: 1 },
      { selector: 'input[name=account_host]', n: 2 },
      { selector: '#require_tls', n: 3 },
      { selector: 'input[name=admin_user]', n: 4 },
      { selector: 'button[name=provision_reporting]', n: 5, side: 'tr' },
    ]);
    await shot(page, 'reports/62-create-account');
    await clearCallouts(page);
    // Power Query sample for one view (a placeholder host name).
    await open(page, '/admin/reporting.php?pq=rpt_alerts&pq_server=db.example.com%3A3306', ['pre']);
    await page.evaluate(() => { const t = [...document.querySelectorAll('h4.card-title')].find((h) => h.textContent.startsWith('Power Query')); t && t.scrollIntoView({ block: 'start' }); });
    await settle(page, 300);
    await callout(page, [{ selector: 'select[name=pq]', n: 1 }, { selector: 'input[name=pq_server]', n: 2 }, { selector: 'button.clipboardjs', n: 3, side: 'tr' }]);
    await shot(page, 'reports/63-power-query');
    await clearCallouts(page);
  }

  await browser.close();
  if (problems.length) { console.error(`\n${problems.length} problem(s):\n - ` + problems.join('\n - ')); process.exit(1); }
})().catch((e) => { console.error(e); process.exit(1); });
