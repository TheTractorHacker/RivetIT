// Screenshots for the Training delivery and compliance pages (group 6):
//   43-assignments-rules-and-reminders.md
//   44-records-sessions-certificates-and-reports.md
//   45-kiosks-devices-pins-and-fleet-links.md
//   46-the-learner-and-trainer-experience.md
//   47-training-administration-and-odoo.md
//
//   cd <repo> && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/training-delivery.cjs
//   ONLY=43,45 ... runs just those pages (the numbers above). GUIDE_CLEAN=1 writes call-out-free copies to images-clean/.
//
// Needs seeds 50-54 (courses, from the authoring group), 55-training-delivery.php, 56-training-devices.php,
// 57-training-compliance.php and 92-training-kiosk-kb.sql applied.
//
// Agent pages are captured through BASE (default http://127.0.0.1:8080). The training KIOSK checks the browser's Origin against
// config_base_url ("localhost:8080" on the demo server), so the kiosk part opens http://localhost:8080 instead (override with
// KIOSK_URL). Nothing here saves a form: side sheets are opened, filled with illustrative values and closed. The one exception is
// a fleet link, which the script creates (and revokes again) so the once-only "Your new link" panel can be shown.
// The kiosk part signs in with the demo training PIN (ordinary kiosk sign-in rows) and only reads course pages; the exam that is
// opened was started by the seed and is left unanswered.
//
// Keep in step with seed/55-training-delivery.php (DEVICE_TOKEN, PIN) and seed/56-training-devices.php (TRAINER_PIN, FLEET_LINK).

const { launch, login, goto, shot, callout, clearCallouts, settle, BASE, CLEAN } = require('../lib.cjs');

const G = 'training-delivery';
const KIOSK = (process.env.KIOSK_URL || 'http://localhost:8080').replace(/\/$/, '');
const DEVICE_TOKEN = 'ugdeliveryfabshopipadtoken00000000000001abc';
const PIN = '481516';
const TRAINER_PIN = '739204';
const KIOSK_VIEW = { width: 1180, height: 820 };
const ONLY = (process.env.ONLY || '').split(',').map((s) => s.trim()).filter(Boolean);
const want = (n) => ONLY.length === 0 || ONLY.includes(String(n));
let failures = 0;

function fail(msg) { throw new Error(msg); }
async function step(name, fn) {
  try { await fn(); } catch (e) { failures++; console.error(`FAILED ${name}: ${e.message}`); }
}
async function expectNoError(page, what) {
  const txt = await page.locator('body').innerText();
  if (/Fatal error|Warning:|Uncaught|Stack trace|undefined/.test(txt)) fail(`PHP/JS error text on ${what}`);
}
async function need(page, selector, what) {
  if (!(await page.locator(selector).count())) fail(`Missing ${what} (${selector}) on ${page.url()}`);
}
// Tag the first element matching css whose text matches re, so a call-out can find it.
async function mark(page, tag, css, re) {
  const ok = await page.evaluate(([tag, css, src]) => {
    const rx = src ? new RegExp(src, 'i') : null;
    const el = [...document.querySelectorAll(css)].find((e) => !rx || rx.test(e.textContent));
    if (el) el.setAttribute('data-ug', tag);
    return !!el;
  }, [tag, css, re ? re.source : null]);
  if (!ok) fail(`mark ${tag}: nothing matches ${css} ${re || ''}`);
}
async function closeSheet(page) {
  await page.keyboard.press('Escape');
  await page.waitForTimeout(500);
  await page.evaluate(() => document.querySelectorAll('.offcanvas-backdrop').forEach((n) => n.remove()));
}
async function sheetShot(page, name, height, extra = []) {
  await page.setViewportSize({ width: 1440, height });
  await page.waitForTimeout(400);
  if (extra.length) await callout(page, extra);
  await shot(page, name, { selector: '.offcanvas.show' });
  await clearCallouts(page);
  await page.setViewportSize({ width: 1440, height: 900 });
}
async function jsonGet(page, action, params) {
  const qs = new URLSearchParams({ action, ...params }).toString();
  return page.evaluate(async (u) => (await fetch(u, { headers: { Accept: 'application/json' } })).json(), `/agent/training_ajax.php?${qs}`);
}
async function kioskSession(browser, token) {
  const context = await browser.newContext({ viewport: KIOSK_VIEW, colorScheme: 'light' });
  const page = await context.newPage();
  page.setDefaultTimeout(20000);
  await page.goto(`${KIOSK}/kiosk/#d=${token || DEVICE_TOKEN}`, { waitUntil: 'domcontentloaded' });
  await settle(page, 2500);
  return { context, page };
}
async function pressPin(page, pin) {
  for (const d of pin) {
    await page.locator('button', { hasText: new RegExp('^' + d + '$') }).first().click();
    await page.waitForTimeout(120);
  }
}
async function kioskSignIn(browser, name, pattern) {
  const { context, page } = await kioskSession(browser);
  await page.fill('input[type=search], input[type=text]', name);
  await settle(page, 1000);
  await page.locator('button, a').filter({ hasText: pattern }).first().click();
  await settle(page, 700);
  await pressPin(page, PIN);
  await page.locator('button', { hasText: /^OK$/ }).first().click();
  await page.waitForURL(/me\.php/, { timeout: 25000 }).catch(() => {});
  await settle(page, 1500);
  if (!/me\.php/.test(page.url())) await page.screenshot({ path: process.env.DEBUG_SHOT || '/tmp/kiosk-fail.png' });
  if (!/me\.php/.test(page.url())) fail(`Kiosk sign-in for ${name} did not reach My training (${page.url()})`);
  return { context, page };
}

(async () => {
  const { browser, page } = await launch();
  await login(page, 'admin');

  // =============================================================================================== 43 assignments, rules, reminders
  if (want(43)) {
    await step('43 assignments list', async () => {
      await goto(page, '/agent/training_assignments.php');
      await expectNoError(page, 'assignments');
      await need(page, '#tro-a-table tbody tr', 'assignment rows');
      await callout(page, [{ selector: '#tro-a-status', n: 1 }, { selector: '#tro-a-q', n: 2 }, { selector: '#tro-a-dept', n: 3 },
        { selector: '#tro-a-table tbody tr:first-child .tro-actions button[data-bs-toggle=dropdown]', n: 4, side: 'tr' },
        { selector: '#tro-assign', n: 5 }, { selector: '#tro-recalc', n: 6 }]);
      await shot(page, `${G}/01-assignments-list`);
      await clearCallouts(page);
      await goto(page, '/agent/training_assignments.php?status=all');
      await shot(page, `${G}/02-assignments-all`);
    });
    await step('43 row menu', async () => {
      await goto(page, '/agent/training_assignments.php?status=overdue');
      await page.locator('#tro-a-table tbody tr:nth-child(2) .tro-actions button[data-bs-toggle=dropdown]').click();
      await page.waitForSelector('.dropdown-menu.show');
      await page.setViewportSize({ width: 1440, height: 700 });
      await shot(page, `${G}/03-row-menu`, { keepHover: true });
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.keyboard.press('Escape');
    });
    await step('43 assign sheet', async () => {
      await goto(page, '/agent/training_assignments.php');
      await page.locator('#tro-assign').click();
      await page.waitForSelector('.offcanvas.show');
      await page.waitForTimeout(600);
      const pick = page.locator('.offcanvas.show input[type=search], .offcanvas.show input[type=text]').first();
      const option = page.locator('.offcanvas.show [role=option], .offcanvas.show .tro-picker__item, .offcanvas.show li, .offcanvas.show button');
      await pick.fill('Maya');
      await page.waitForTimeout(900);
      await option.filter({ hasText: /Maya Singh/ }).first().click();
      await pick.fill('Zoe');
      await page.waitForTimeout(900);
      await option.filter({ hasText: /Zoe Hartman/ }).first().click();
      const hazcom = await page.locator('.offcanvas.show select option').evaluateAll((os) => (os.find((o) => /^Hazard Communication/.test(o.textContent)) || {}).value);
      if (!hazcom) fail('HazCom course option not found in Assign training');
      await page.locator('.offcanvas.show select').first().selectOption(hazcom);
      await page.waitForTimeout(500);
      await sheetShot(page, `${G}/04-assign-training`, 700);
      await closeSheet(page);
    });
    await step('43 extend, waive, history, reset', async () => {
      await goto(page, '/agent/training_assignments.php?status=overdue');
      await need(page, '#tro-a-table tbody tr', 'overdue rows');
      const kebab = (n) => page.locator(`#tro-a-table tbody tr:nth-child(${n}) .tro-actions button[data-bs-toggle=dropdown]`);
      await kebab(1).click();
      await page.locator('.dropdown-menu.show .dropdown-item', { hasText: 'Extend' }).click();
      await page.waitForSelector('.offcanvas.show');
      await page.waitForTimeout(500);
      await page.locator('.offcanvas.show textarea, .offcanvas.show input[type=text]').first().fill('Waiting for the trainer to reopen the plant training room.');
      await sheetShot(page, `${G}/05-extend-due-date`, 600);
      await closeSheet(page);

      await kebab(3).click();
      await page.locator('.dropdown-menu.show .dropdown-item', { hasText: 'Waive' }).click();
      await page.waitForSelector('.offcanvas.show');
      await page.waitForTimeout(500);
      await page.locator('.offcanvas.show textarea, .offcanvas.show input[type=text]').first().fill('On medical leave until the end of the quarter.');
      await sheetShot(page, `${G}/06-waive`, 680);
      await closeSheet(page);

      await kebab(2).click();
      await page.locator('.dropdown-menu.show .dropdown-item', { hasText: 'History' }).click();
      await page.waitForSelector('.offcanvas.show');
      await page.waitForTimeout(1200);
      await sheetShot(page, `${G}/07-assignment-history`, 700);
      await closeSheet(page);

      await kebab(2).click();
      await page.locator('.dropdown-menu.show .dropdown-item', { hasText: 'Reset progress' }).click();
      await page.waitForSelector('.offcanvas.show');
      await page.waitForTimeout(1400);
      await sheetShot(page, `${G}/08-reset-progress`, 760);
      await closeSheet(page);
    });
    await step('43 waived and completed rows', async () => {
      await goto(page, '/agent/training_assignments.php?status=waived');
      await need(page, '#tro-a-table tbody tr', 'waived row');
      await shot(page, `${G}/09-waived-list`);
    });
    await step('43 rules list', async () => {
      await page.setViewportSize({ width: 1700, height: 900 });
      await goto(page, '/agent/training_assignments.php?tab=rules');
      await need(page, '#tro-r-table tbody tr', 'rules');
      await callout(page, [{ selector: '#tro-r-view', n: 1 }, { selector: 'a[href="/agent/training_rule.php"]', n: 2 },
        { selector: '#tro-r-table tbody tr:first-child td:nth-child(4)', n: 3 }]);
      await shot(page, `${G}/10-rules-list`);
      await clearCallouts(page);
      await goto(page, '/agent/training_assignments.php?tab=rules&view=manual');
      await need(page, '#tro-r-table tbody tr', 'manual rules');
      await shot(page, `${G}/11-rules-made-by-hand`);
      await page.setViewportSize({ width: 1440, height: 900 });
    });
    await step('43 rule editor', async () => {
      const ruleId = await (async () => {
        await goto(page, '/agent/training_assignments.php?tab=rules');
        return page.evaluate(() => {
          const a = [...document.querySelectorAll('#tro-r-table a[href*="training_rule.php?id="]')].find((x) => /Workplace Safety/.test(x.closest('tr').textContent));
          return a ? new URL(a.href).searchParams.get('id') : null;
        });
      })();
      if (!ruleId) fail('rule link not found');
      await goto(page, `/agent/training_rule.php?id=${ruleId}`);
      await page.waitForTimeout(1500);
      await expectNoError(page, 'rule editor');
      await callout(page, [{ selector: '#tro-rule-course', n: 1 }, { selector: '#tro-rule-conds', n: 2 }, { selector: '#tro-rule-preview', n: 3, side: 'tr' }]);
      await shot(page, `${G}/12-rule-editor`, { fullPage: true });
      await clearCallouts(page);
      // a new rule, started but never saved
      await goto(page, '/agent/training_rule.php');
      await page.waitForTimeout(1000);
      const val = await page.locator('#tro-rule-course select option').evaluateAll((os) => (os.find((o) => /^IT Acceptable/.test(o.textContent)) || {}).value);
      if (!val) fail('IT Acceptable Use Policy not offered in the rule editor');
      await page.locator('#tro-rule-course select').selectOption(val);
      await page.waitForTimeout(700);
      await page.locator('#tro-rule-add').click();
      await page.waitForSelector('#tro-rule-add-menu.show');
      await page.waitForTimeout(300);
      await shot(page, `${G}/13-rule-add-condition`, { keepHover: true });
      await page.locator('#tro-rule-add-menu button, #tro-rule-add-menu a').filter({ hasText: /^Department/ }).first().click();
      await page.waitForTimeout(600);
      await page.locator('.ts-dropdown .option', { hasText: 'Engineering' }).first().click();
      await page.keyboard.press('Escape');
      await page.waitForTimeout(1800);
      await callout(page, [{ selector: '#tro-rule-name', n: 1 }, { selector: '#tro-rule-preview', n: 2, side: 'tr' }, { selector: '#tro-rule-due-days', n: 3 }]);
      await shot(page, `${G}/14-rule-new-preview`, { fullPage: true });
      await clearCallouts(page);
    });
    await step('43 locked courses', async () => {
      await goto(page, '/agent/training_locked.php');
      await page.waitForSelector('#tr-locked-rows tr td button, #tr-locked-rows tr td a', { timeout: 8000 }).catch(() => {});
      await need(page, '#tr-locked-rows tr', 'locked rows');
      await expectNoError(page, 'locked courses');
      await shot(page, `${G}/15-locked-courses`);
    });
    await step('43 people roster and groups', async () => {
      await goto(page, '/agent/training_people.php');
      await need(page, '#tro-pr-q', 'roster search');
      await callout(page, [{ selector: '#tro-pr-q', n: 1 }, { selector: '#tro-pr-dept', n: 2 }, { selector: '#tro-pr-table tbody tr:first-child .tro-actions button, #tro-pr-table tbody tr:first-child button[data-bs-toggle=dropdown]', n: 3, side: 'tr' }]);
      await shot(page, `${G}/16-people-roster`);
      await clearCallouts(page);
      await goto(page, '/agent/training_people.php?tab=groups');
      await page.waitForTimeout(800);
      await expectNoError(page, 'job groups');
      await shot(page, `${G}/17-job-groups`);
    });
    await step('43 reminders settings', async () => {
      await goto(page, '/admin/settings_training.php#automation');
      await page.waitForTimeout(800);
      await need(page, '#reminders', 'reminder digests card');
      await shot(page, `${G}/18-reminder-digests`, { selector: '#reminders' });
    });
  }

  // =============================================================================================== 44 records, sessions, certificates, reports
  let kioskRow = null; let token = null;
  if (want(44) || want(46)) {
    await step('44 find a kiosk record', async () => {
      await goto(page, '/agent/training_records.php');
      const list = await jsonGet(page, 'completion_list', { q: 'Connor' });
      const rows = (list.data && list.data.rows) || list.rows || [];
      kioskRow = rows.find((r) => r.course && /Workplace Safety/.test(r.course.name));
      if (!kioskRow) fail('Liam O\'Connor Workplace Safety record not found (seed 58)');
    });
  }
  if (want(44)) {
    await step('44 overview', async () => {
      await goto(page, '/agent/training_dashboard.php');
      await expectNoError(page, 'overview');
      await need(page, '.trr-kpis', 'KPI row');
      await callout(page, [{ selector: '.trr-kpis .trr-kpi:nth-child(1)', n: 1 }, { selector: '.trr-kpis .trr-kpi:nth-child(2)', n: 2 },
        { selector: '.trr-kpis .trr-kpi:nth-child(3)', n: 3 }, { selector: '#trr-trend-chart', n: 4, side: 'tr' }]);
      await shot(page, `${G}/19-overview`);
      await clearCallouts(page);
      await shot(page, `${G}/20-overview-lower`, { fullPage: true });
    });
    await step('44 records list', async () => {
      await goto(page, '/agent/training_records.php');
      await need(page, '#tro-rec-table tbody tr', 'records');
      await callout(page, [{ selector: '#tro-rec-q', n: 1 }, { selector: '#tro-rec-method', n: 2 }, { selector: '#tro-rec-strength', n: 3 }, { selector: '#tro-rec-external', n: 4, side: 'tr' },
        { selector: '#tro-rec-csv', n: 5 }]);
      await shot(page, `${G}/21-records-list`);
      await clearCallouts(page);
    });
    await step('44 record detail', async () => {
      await goto(page, `/agent/training_record.php?id=${kioskRow.id}`);
      await expectNoError(page, 'record');
      await page.locator('details.tro-details summary').click();
      await page.waitForTimeout(600);
      const verifyText = await page.locator('input[aria-label="Verification link"]').first().inputValue();
      token = (verifyText.match(/[?&]t=([A-Za-z0-9_-]{24})/) || [])[1];
      if (!token) fail('verification link not found on the record page');
      await page.locator('#tro-record').scrollIntoViewIfNeeded();
      await shot(page, `${G}/22-record-evidence`, { fullPage: true });
      await need(page, '#tr-kiosk-evidence', 'kiosk evidence card');
      await page.locator('#tr-kiosk-evidence details > summary').first().click();
      await page.waitForTimeout(500);
      await shot(page, `${G}/23-kiosk-evidence`, { selector: '#tr-kiosk-evidence' });
    });
    await step('44 external record', async () => {
      await goto(page, '/agent/training_records.php');
      await page.locator('#tro-rec-external').click();
      await page.waitForSelector('.offcanvas.show');
      await page.waitForTimeout(700);
      await sheetShot(page, `${G}/24-record-external-form`, 1150);
      await closeSheet(page);
      await page.locator('#tro-rec-actions button.dropdown-toggle, #tro-rec-actions .dropdown-toggle').first().click().catch(() => {});
      await page.waitForTimeout(400);
      await shot(page, `${G}/25-record-menu`, { keepHover: true });
      await page.locator('#tro-rec-actions .dropdown-menu .dropdown-item', { hasText: 'New session' }).click();
      await page.waitForSelector('.offcanvas.show, #tro-session');
      await page.waitForTimeout(1200);
      await shot(page, `${G}/26-new-session`, { fullPage: true });
    });
    await step('44 practical evaluation sheet', async () => {
      await goto(page, '/agent/training_records.php');
      await page.locator('#tro-rec-actions .dropdown-toggle').first().click();
      await page.locator('#tro-rec-actions .dropdown-menu .dropdown-item', { hasText: 'Record practical evaluation' }).click();
      await page.waitForSelector('.offcanvas.show');
      await page.waitForTimeout(900);
      await sheetShot(page, `${G}/27-practical-evaluation-form`, 900);
      await closeSheet(page);
    });
    await step('44 sessions', async () => {
      await goto(page, '/agent/training_records.php?tab=sessions');
      await page.waitForTimeout(800);
      await need(page, '#tro-ses-table tbody tr', 'session rows');
      await shot(page, `${G}/28-sessions-list`);
      const href = await page.evaluate(() => { const a = document.querySelector('#tro-ses-table a[href*="training_session.php"]'); return a ? a.getAttribute('href') : null; });
      if (!href) fail('session link not found');
      await goto(page, href);
      await page.waitForTimeout(1200);
      await expectNoError(page, 'session');
      await shot(page, `${G}/29-session-detail`, { fullPage: true });
    });
    await step('44 transcript', async () => {
      const people = await jsonGet(page, 'people_search', { q: 'Aisha' });
      const pr = (people.data && (people.data.people || people.data.rows)) || people.people || people.rows || [];
      const aisha = pr.find((p) => /Aisha/.test(p.name || ''));
      if (!aisha) fail('Aisha Rahman not found');
      await goto(page, `/agent/training_transcript.php?contact_id=${aisha.contact_id || aisha.id}`);
      await expectNoError(page, 'transcript');
      await shot(page, `${G}/30-transcript`);
    });
    await step('44 certificate', async () => {
      await goto(page, `/agent/training_certificate.php?id=${kioskRow.id}`);
      await shot(page, `${G}/31-certificate`);
      const pub = await browser.newContext({ viewport: { width: 900, height: 760 }, colorScheme: 'light' });
      const vp = await pub.newPage();
      await vp.goto(`${BASE}/verify/?t=${token}`, { waitUntil: 'domcontentloaded' });
      await settle(vp, 500);
      if (!(await vp.locator('.tv-card--valid').count())) fail('verify page did not show a valid certificate');
      await shot(vp, `${G}/32-verify-valid`);
      await vp.goto(`${BASE}/verify/?t=AAAAAAAAAAAAAAAAAAAAAAAA`, { waitUntil: 'domcontentloaded' });
      await settle(vp, 500);
      await shot(vp, `${G}/33-verify-not-found`);
      await pub.close();
    });
    await step('44 reports', async () => {
      await goto(page, '/agent/training_reports.php');
      await expectNoError(page, 'matrix');
      await need(page, '.trr-cell', 'matrix cells');
      await page.evaluate(() => { const s = document.querySelector('.trr-filter__select'); if (s && s.parentElement) s.parentElement.setAttribute('data-ug', 'filter'); });
      await callout(page, [{ selector: '[data-ug=filter]', n: 1 }, { selector: '.trr-cell', n: 2 }]);
      await shot(page, `${G}/34-report-matrix`);
      await clearCallouts(page);
      await goto(page, '/agent/training_reports.php?tab=overdue');
      await expectNoError(page, 'overdue report');
      await shot(page, `${G}/35-report-overdue`);
      await goto(page, '/agent/training_reports.php?tab=expiring');
      await expectNoError(page, 'expiring report');
      await shot(page, `${G}/36-report-expiring`);
      await goto(page, '/agent/training_reports.php?tab=course');
      await expectNoError(page, 'course analytics');
      await shot(page, `${G}/37-report-course`, { fullPage: true });
      await goto(page, '/agent/training_reports.php?tab=documents');
      await expectNoError(page, 'document acknowledgments');
      await shot(page, `${G}/38-report-documents`);
    });
  }

  // =============================================================================================== 45 devices, PINs, fleet links
  if (want(45)) {
    await step('45 devices', async () => {
      await goto(page, '/agent/training_devices.php');
      await expectNoError(page, 'devices');
      await need(page, 'a[href="/agent/training_device_setup.php"]', 'Set up a device button');
      await need(page, '#tr-device-list input[type=checkbox]', 'tick box on the revoked device');
      await page.locator('#tr-device-list input[type=checkbox]').first().check();   // client-side only: nothing is removed
      await page.waitForTimeout(300);
      await page.evaluate(() => { const cb = document.querySelector('#tr-device-list input[type=checkbox]'); if (cb) cb.setAttribute('data-ug', 'revoked-pick'); });
      await page.setViewportSize({ width: 1440, height: 1000 });
      await callout(page, [{ selector: 'a[href="/agent/training_device_fleet.php"]', n: 1 }, { selector: 'a[href="/agent/training_device_bulk.php"]', n: 2 },
        { selector: 'a[href="/agent/training_device_setup.php"]', n: 3 }, { selector: '[data-ug=revoked-pick]', n: 4 }, { selector: '#tr-device-bulk-remove', n: 5 }]);
      await shot(page, `${G}/39-devices`, { fullPage: true });
      await clearCallouts(page);
      await page.setViewportSize({ width: 1440, height: 900 });
    });
    await step('45 device cards', async () => {
      await goto(page, '/agent/training_devices.php');
      await page.waitForSelector('#tr-device-list [data-kiosk]');
      await page.evaluate(() => {
        const cards = [...document.querySelectorAll('#tr-device-list [data-kiosk]')];
        const by = (re) => cards.find((c) => re.test(c.textContent));
        const personal = by(/Personal/); if (personal) personal.setAttribute('data-ug', 'personal');
        const temp = by(/Temporary/); if (temp) temp.setAttribute('data-ug', 'temp');
        const shared = by(/Receiving Dock PC/); if (shared) shared.setAttribute('data-ug', 'sharedAsset');
      });
      await need(page, '[data-ug=personal]', 'personal device card');
      await need(page, '[data-ug=temp]', 'temporary device card');
      await shot(page, `${G}/40-device-personal`, { selector: '[data-ug=personal]' });
      await shot(page, `${G}/41-device-temporary`, { selector: '[data-ug=temp]' });
      await shot(page, `${G}/42-device-shared-asset`, { selector: '[data-ug=sharedAsset]' });
      // Set end time: the inline form, nothing saved
      await page.locator('[data-ug=sharedAsset] button', { hasText: 'Set end time' }).click();
      await page.waitForTimeout(700);
      await shot(page, `${G}/43-device-set-end-time`, { selector: '[data-ug=sharedAsset]' });
    });
    await step('45 revoke form', async () => {
      await goto(page, '/agent/training_devices.php');
      await page.waitForSelector('#tr-device-list [data-kiosk]');
      await page.locator('[data-kiosk="2"] button', { hasText: 'Revoke' }).click();
      await page.waitForTimeout(600);
      await shot(page, `${G}/44-device-revoke`, { selector: '[data-kiosk="2"]' });
    });
    await step('45 people and pins', async () => {
      await goto(page, '/agent/training_devices.php?tab=people');
      await page.waitForSelector('#tr-people-body tr');
      await page.waitForTimeout(800);
      await page.selectOption('#tr-people-dept', { label: 'Executive Office' });
      await page.waitForTimeout(1000);
      await page.evaluate(() => {
        const row = [...document.querySelectorAll('#tr-people-body tr')].find((r) => /Raj Patel/.test(r.textContent));
        if (row) { const b = [...row.querySelectorAll('button')].find((x) => /Unlock/.test(x.textContent)); if (b) b.setAttribute('data-ug', 'unlock'); }
      });
      await need(page, '[data-ug=unlock]', 'Unlock button on a locked person');
      await callout(page, [{ selector: '#tr-people-q', n: 1 }, { selector: '#tr-people-dept', n: 2 }, { selector: '#tr-people-filter', n: 3 }, { selector: '#tr-people-slips', n: 4, side: 'tr' }, { selector: '[data-ug=unlock]', n: 5, side: 'tr' }]);
      await shot(page, `${G}/45-people-and-pins`);
      await clearCallouts(page);
      await page.locator('[data-ug=unlock]').click();
      await page.waitForTimeout(600);
      await shot(page, `${G}/46-pin-unlock`, { selector: '#tr-people-body tr:has([data-ug=unlock])' }).catch(() => shot(page, `${G}/46-pin-unlock`));
    });
    await step('45 setup guide', async () => {
      await goto(page, '/agent/training_devices.php?tab=guide');
      await page.waitForTimeout(600);
      await shot(page, `${G}/47-setup-guide`);
    });
    await step('45 device setup', async () => {
      await goto(page, '/agent/training_device_setup.php');
      await expectNoError(page, 'device setup');
      await page.waitForSelector('#tr-setup-assets .list-group-item, #tr-setup-assets [role=option]');
      await page.locator('#tr-setup-assets .list-group-item, #tr-setup-assets [role=option]').filter({ hasText: 'Not assigned' }).first().click();
      await page.waitForSelector('#tr-setup-details:not([hidden])');
      await page.waitForTimeout(500);
      await callout(page, [{ selector: 'label[for=tr-setup-kind-asset]', n: 1 }, { selector: 'label[for=tr-setup-kind-unlisted]', n: 2 }, { selector: '#tr-setup-assets', n: 3 },
        { selector: '#tr-setup-label', n: 4 }, { selector: '#tr-setup-dept', n: 5 }, { selector: '#tr-setup-life-keep', n: 6 }, { selector: '#tr-setup-go', n: 7 }]);
      await shot(page, `${G}/48-device-setup`, { fullPage: true });
      await clearCallouts(page);
      await page.locator('label[for=tr-setup-kind-unlisted]').click();
      await page.waitForTimeout(500);
      await page.locator('label:has(#tr-setup-life-temp)').click();
      await page.waitForTimeout(500);
      await shot(page, `${G}/49-device-setup-unlisted`, { fullPage: true });
    });
    await step('45 setup codes', async () => {
      await goto(page, '/agent/training_device_bulk.php');
      await expectNoError(page, 'device setup codes');
      await need(page, '#trb-go', 'Get setup codes button');
      await callout(page, [{ selector: '#trb-names', n: 1 }, { selector: '#trb-dept', n: 2 }, { selector: '#trb-go', n: 3 }]);
      await shot(page, `${G}/50-device-bulk-codes`, { fullPage: true });
      await clearCallouts(page);
    });
    await step('45 fleet links', async () => {
      await goto(page, '/agent/training_device_fleet.php');
      await page.waitForSelector('#trf-links-body tr');
      await page.waitForTimeout(800);
      await expectNoError(page, 'fleet links');
      await need(page, '#trf-pending-card:not([hidden])', 'pending tablets card');
      await page.evaluate(() => { const b = document.querySelector('#trf-pending-body button.btn-success'); if (b) b.setAttribute('data-ug', 'approve'); });
      await callout(page, [{ selector: '#trf-pending-card', n: 1 }, { selector: '[data-ug=approve]', n: 2 }, { selector: '#trf-label', n: 3 }, { selector: '#trf-links-body', n: 4 }]);
      await shot(page, `${G}/51-fleet-links`, { fullPage: true });
      await clearCallouts(page);
      // Approve form opened, nothing approved
      await page.locator('[data-ug=approve]').click();
      await page.waitForTimeout(600);
      await shot(page, `${G}/52-fleet-approve`, { selector: '#trf-pending-card' });
      await page.locator('[data-ug=approve]').click();
      // Create a link and show the once-only panel; it is revoked again at the end of this step
      await page.fill('#trf-label', 'Fab Shop iPads - example');
      await page.selectOption('#trf-dept', { label: 'Warehouse & Logistics' });
      await page.locator('#trf-create').click();
      await page.waitForSelector('#trf-reveal:not([hidden])');
      await page.waitForTimeout(600);
      await page.locator('#trf-dl-csv').click();
      await page.waitForSelector('#trf-pick:not([hidden])', { timeout: 8000 }).catch(() => {});
      await page.waitForTimeout(500);
      await callout(page, [{ selector: '#trf-url-plain', n: 1 }, { selector: '#trf-mdm', n: 2 }, { selector: '#trf-url-mdm', n: 3 },
        { selector: '#trf-dl-profile', n: 4 }, { selector: '#trf-dl-csv', n: 5 }, { selector: '#trf-pick', n: 6, side: 'tr' }]);
      await shot(page, `${G}/53-fleet-link-created`, { selector: '#trf-reveal' });
      await clearCallouts(page);
      await goto(page, '/agent/training_device_fleet.php');
      await page.waitForSelector('#trf-links-body tr');
      const rev = page.locator('#trf-links-body tr', { hasText: 'Fab Shop iPads - example' }).locator('button', { hasText: 'Revoke' });
      if (await rev.count()) {
        await rev.first().click();
        await page.waitForTimeout(500);
        await page.locator('.modal.show button', { hasText: /^Revoke$/ }).click().catch(() => {});
        await page.waitForTimeout(800);
      }
    });
    await step('45 kiosk not set up', async () => {
      const bare = await browser.newContext({ viewport: KIOSK_VIEW, colorScheme: 'light' });
      const bp = await bare.newPage();
      await bp.goto(`${KIOSK}/kiosk/`, { waitUntil: 'domcontentloaded' });
      await settle(bp, 900);
      await bp.evaluate(() => {
        for (const el of document.querySelectorAll('a, button')) {
          if (/Enter a setup code/.test(el.textContent)) el.setAttribute('data-ug', 'code');
          if (/Set up this device/.test(el.textContent)) el.setAttribute('data-ug', 'admin');
        }
      });
      await callout(bp, [{ selector: '[data-ug=admin]', n: 1 }, { selector: '[data-ug=code]', n: 2, side: 'tr' }]);
      await shot(bp, `${G}/54-kiosk-not-set-up`);
      await clearCallouts(bp);
      await bare.close();
    });
  }

  // =============================================================================================== 46 learner and trainer
  if (want(46)) {
    await step('46 kiosk sign-in', async () => {
      const { context, page: kp } = await kioskSession(browser);
      await kp.fill('input[type=search], input[type=text]', 'sul');
      await settle(kp, 1200);
      await kp.evaluate(() => {
        const el = [...document.querySelectorAll('button, a')].find((e) => /Sullivan/.test(e.textContent));
        if (el) el.setAttribute('data-ug', 'hit');
        const tr = [...document.querySelectorAll('button, a')].find((e) => /Trainer sign-in/.test(e.textContent));
        if (tr) tr.setAttribute('data-ug', 'trainer');
      });
      await callout(kp, [{ selector: 'input[type=search], input[type=text]', n: 1 }, { selector: '[data-ug=hit]', n: 2, side: 'tr' }, { selector: '[data-ug=trainer]', n: 3, side: 'tr' }]);
      await shot(kp, `${G}/55-kiosk-name-search`);
      await clearCallouts(kp);
      await kp.locator('button, a').filter({ hasText: /Sullivan/ }).first().click();
      await settle(kp, 800);
      await pressPin(kp, '48151');
      await shot(kp, `${G}/56-kiosk-pin`);
      await context.close();
    });
    await step('46 my training (Jake)', async () => {
      const jake = await kioskSignIn(browser, 'jake', /Sullivan/);
      await need(jake.page, 'a[href*="course.php?c="]', 'course cards');
      await callout(jake.page, [{ selector: 'a[href*="course.php?c="]', n: 1 }, { selector: 'a[href*="kb.php"]', n: 2 }, { selector: 'a[href*="quality.php"]', n: 3 }]);
      await shot(jake.page, `${G}/57-kiosk-my-training-jake`, { fullPage: true });
      await clearCallouts(jake.page);
      await jake.context.close();
    });
    await step('46 my training (Tara), course, lesson, exam, knowledge base', async () => {
      const tara = await kioskSignIn(browser, 'tara', /Whitfield/);
      const tp = tara.page;
      await need(tp, 'a[href*="certificate.php"]', 'certificate link');
      await callout(tp, [{ selector: 'a[href*="certificate.php"]', n: 1 }]);
      await shot(tp, `${G}/58-kiosk-my-training-tara`, { fullPage: true });
      await clearCallouts(tp);
      await tp.goto(`${KIOSK}/kiosk/kb.php`, { waitUntil: 'domcontentloaded' });
      await settle(tp, 1200);
      if (!/kb\.php/.test(tp.url())) fail('Knowledge base page did not open on the kiosk');
      await shot(tp, `${G}/59-kiosk-knowledge-base`, { fullPage: true });
      await tp.setViewportSize({ width: 1180, height: 1250 });
      await tp.goto(`${KIOSK}/kiosk/course.php?c=3`, { waitUntil: 'domcontentloaded' });
      await settle(tp, 2000);
      await shot(tp, `${G}/60-kiosk-course`);
      await tp.setViewportSize(KIOSK_VIEW);
      await tp.locator('button', { hasText: /What HazCom covers/ }).first().click();
      await settle(tp, 2500);
      await shot(tp, `${G}/61-kiosk-lesson`);
      await tp.goto(`${KIOSK}/kiosk/course.php?c=3`, { waitUntil: 'domcontentloaded' });
      await settle(tp, 2000);
      await tp.locator('button', { hasText: /Continue: HazCom exam/ }).first().click();
      await settle(tp, 2500);
      await tp.locator('button', { hasText: /Start the exam|Continue the exam|Resume/ }).first().click();
      await settle(tp, 2500);
      await shot(tp, `${G}/62-kiosk-exam-question`);
      await tara.context.close();
    });
    await step('46 sign to finish (Lena)', async () => {
      const lena = await kioskSignIn(browser, 'lena', /Fischer/);
      const lp = lena.page;
      await lp.setViewportSize({ width: 1180, height: 1250 });
      await lp.goto(`${KIOSK}/kiosk/course.php?c=1`, { waitUntil: 'domcontentloaded' });
      await settle(lp, 2000);
      await shot(lp, `${G}/63-kiosk-course-ready-to-sign`);
      const btn = lp.locator('button, a').filter({ hasText: /Sign|Finish/ }).first();
      if (await btn.count()) {
        await btn.click();
        await settle(lp, 2000);
        await shot(lp, `${G}/64-kiosk-sign-to-finish`);
      }
      await lena.context.close();
    });
    await step('46 learner certificate', async () => {
      const tara = await kioskSignIn(browser, 'tara', /Whitfield/);
      const tp = tara.page;
      await tp.locator('a[href*="certificate.php"]').first().click();
      await settle(tp, 1500);
      await shot(tp, `${G}/65-kiosk-certificate`);
      await tara.context.close();
    });
    await step('46 trainer mode', async () => {
      const { context, page: kp } = await kioskSession(browser);
      await kp.locator('button, a').filter({ hasText: /Trainer sign-in/ }).first().click();
      await settle(kp, 900);
      await shot(kp, `${G}/66-trainer-pick`);
      await kp.fill('input[type=search], input[type=text]', 'men');
      await settle(kp, 1000);
      await kp.locator('button, a').filter({ hasText: /Mendoza/ }).first().click();
      await settle(kp, 800);
      await pressPin(kp, TRAINER_PIN);
      await kp.locator('button', { hasText: /^OK$/ }).first().click();
      await kp.waitForURL(/trainer\.php/, { timeout: 25000 }).catch(() => {});
      await settle(kp, 1500);
      await expectNoError(kp, 'trainer home');
      await shot(kp, `${G}/67-trainer-home`);
      const start = kp.locator('button, a').filter({ hasText: /Evaluate/ }).first();
      if (await start.count()) {
        await start.click();
        await settle(kp, 1500);
        await shot(kp, `${G}/68-trainer-evaluate`);
      }
      await context.close();
    });
    await step('46 portal training tab', async () => {
      const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, colorScheme: 'light' });
      const pp = await ctx.newPage();
      pp.setDefaultTimeout(20000);
      await pp.goto(`${KIOSK}/login.php`, { waitUntil: 'domcontentloaded' });
      await pp.fill('input[name=email]', 'jake.sullivan@summitridge.example');
      await pp.fill('input[name=password]', 'DemoPass#2026');
      await Promise.all([pp.waitForLoadState('domcontentloaded'), pp.click('button[name=login]')]);
      await settle(pp, 800);
      await pp.goto(`${KIOSK}/client/training.php`, { waitUntil: 'domcontentloaded' });
      await settle(pp, 1000);
      await expectNoError(pp, 'portal training tab');
      await need(pp, 'form[action="training_start.php"] button', 'Start training button');
      await callout(pp, [{ selector: 'form[action="training_start.php"] button', n: 1 }]);
      await shot(pp, `${G}/69-portal-training-tab`);
      await clearCallouts(pp);
      await ctx.close();
    });
    await step('46 awarded badges', async () => {
      await goto(page, '/agent/training_awards.php');
      await expectNoError(page, 'awards');
      await need(page, 'table tbody tr, .tr-awards, [class*=award]', 'awards');
      await callout(page, [{ selector: '#tr-aw-open', n: 1 }, { selector: '#tr-aw-filter', n: 2 }]);
      await shot(page, `${G}/70-awarded-badges`);
      await clearCallouts(page);
    });
    await step('46 trainers tab', async () => {
      await goto(page, '/agent/training_people.php?tab=trainers');
      await page.waitForTimeout(800);
      await need(page, '#tro-pt-table tbody tr', 'trainer rows');
      await callout(page, [{ selector: '#tro-pt-new', n: 1 }, { selector: '#tro-pt-table tbody tr:first-child', n: 2 }]);
      await shot(page, `${G}/71-trainers-tab`);
      await clearCallouts(page);
    });
  }

  // =============================================================================================== 47 administration and Odoo
  if (want(47)) {
    await step('47 training settings top', async () => {
      await goto(page, '/admin/settings_training.php');
      await page.waitForTimeout(800);
      await expectNoError(page, 'admin training settings');
      await callout(page, [{ selector: '#tsNav', n: 1 }]);
      await shot(page, `${G}/73-admin-training-top`);
      await clearCallouts(page);
    });
    for (const [id, file] of [['general', `${G}/74-admin-general-media`], ['compliance', `${G}/75-admin-compliance`], ['kiosk', `${G}/76-admin-kiosk-signin`], ['certificates', `${G}/77-admin-certificates`],
      ['automation', `${G}/78-admin-reminders-automation`], ['ledger', `${G}/79-admin-records-ledger`], ['odoo', `${G}/80-admin-odoo-links`]]) {
      await step(`47 section ${id}`, async () => {
        await goto(page, `/admin/settings_training.php#${id}`);
        await page.waitForTimeout(800);
        await need(page, `section#${id}`, `section ${id}`);
        await page.locator(`section#${id}`).scrollIntoViewIfNeeded();
        const box = await page.locator(`section#${id}`).boundingBox();
        const tall = Math.min(Math.round((box ? box.height : 900) + 180), 2600);
        await page.setViewportSize({ width: 1440, height: Math.max(tall, 700) });
        await shot(page, file, { selector: `section#${id}` });
        await page.setViewportSize({ width: 1440, height: 900 });
      });
    }
    await step('47 odoo write-back card', async () => {
      await goto(page, '/admin/settings_training.php#automation');
      await page.waitForTimeout(800);
      const card = page.locator('#odoo-writeback');
      if (await card.count()) await shot(page, `${G}/81-admin-odoo-writeback`, { selector: '#odoo-writeback' });
    });
    await step('47 odoo send table', async () => {
      await goto(page, '/admin/settings_training.php#odoo-send');
      await page.waitForTimeout(800);
      const box = page.locator('#odoo-send');
      if (!(await box.count())) fail('#odoo-send missing');
      await box.locator('details > summary').first().click();
      await page.waitForTimeout(600);
      await shot(page, `${G}/82-admin-odoo-send`, { selector: '#odoo-send' });
    });
    await step('47 integrations odoo tab', async () => {
      await goto(page, '/admin/settings_integrations.php?tab=odoo');
      await page.waitForTimeout(800);
      await expectNoError(page, 'integrations odoo');
      await shot(page, `${G}/83-integrations-odoo`);
    });
    await step('47 training settings for non-admin training managers', async () => {
      await goto(page, '/agent/training_settings.php');
      await page.waitForTimeout(800);
      await expectNoError(page, 'training settings (agent)');
      await shot(page, `${G}/84-agent-training-settings`);
    });
    await step('47 people odoo links', async () => {
      await goto(page, '/agent/training_people.php?tab=links');
      await page.waitForTimeout(800);
      await expectNoError(page, 'odoo links');
      await shot(page, `${G}/85-people-odoo-links`);
    });
  }

  await browser.close();
  if (failures) { console.error(`${failures} step(s) failed`); process.exit(1); }
})().catch((e) => { console.error(e); process.exit(1); });
