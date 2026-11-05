// Screenshots for docs/user-guide/40-training-overview-and-permissions.md, 41-courses-and-content.md and
// 42-quizzes-question-library-paths-badges-and-covers.md.
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/training-authoring.cjs
//   GUIDE_CLEAN=1 ... the same, writing call-out-free copies to images-clean/training-authoring/
//
// Needs seeds 50-54 (courses, banks, paths, badges, one manual award) and 00-core. READ-ONLY: it opens pages,
// dialogs and panels and closes them again; nothing is saved. (An empty "Add content" window creates no lesson:
// the app saves a lesson only once it has a title.) Ids are looked up by title through the app's own JSON
// endpoints, never hard-coded. Fails (non-zero exit) on a PHP error or a missing element.
//
// Picture notes. The demo runs on PHP's built-in server, which cannot serve uploaded files (the app hands file bytes
// to nginx). So no course has an uploaded or gallery cover (cards use the course colour and an icon), and the
// built-in gallery is shown only in the cover picker and the Cover Library, where its thumbnails are plain files.

const fs = require('fs');
const path = require('path');
const { launch, login, goto, shot, callout, clearCallouts, settle, OUT } = require('../lib.cjs');

const G = 'training-authoring';

(async () => {
  const { browser, page } = await launch();
  page.on('pageerror', (e) => { throw new Error('Browser error: ' + e.message); });

  // ---- helpers -------------------------------------------------------------------------------------------
  async function noPhpError(where) {
    const bad = await page.evaluate(() => /(Fatal error|Warning:|Notice:|Uncaught|Stack trace|undefined index)/i.test(document.body.innerText));
    if (bad) throw new Error('PHP error text on ' + where);
  }
  async function must(selector, where, timeout = 20000) {
    try {
      await page.waitForSelector(selector, { timeout });
    } catch (e) {
      throw new Error(`Expected ${selector} on ${where}`);
    }
  }
  async function api(action, params = {}) {
    const qs = new URLSearchParams({ action, ...params }).toString();
    const r = await page.evaluate(async (u) => (await fetch(u, { credentials: 'same-origin' })).json(), `/agent/training_ajax.php?${qs}`);
    if (!r.ok) throw new Error(`API ${action} failed: ${JSON.stringify(r.error)}`);
    return r.data;
  }
  async function open(url, readySelector, extraMs = 1200) {
    await goto(page, url);
    await must(readySelector, url);
    await settle(page, extraMs);
    await noPhpError(url);
  }
  async function closeModal(sel) {
    await page.click(`${sel} [data-bs-dismiss="modal"]`);
    await page.waitForFunction((s) => !document.querySelector(s + '.show'), sel);
    await page.waitForTimeout(500);
  }
  // The window the picture shows must be the app's own window, so most shots are the viewport.
  // A picture of part of the window (a region in page coordinates), written where shot() would write it.
  async function shotClip(rel, clip) {
    const file = path.join(OUT, `${rel}.png`);
    fs.mkdirSync(path.dirname(file), { recursive: true });
    await page.mouse.move(2, 2);
    await settle(page, 400);
    await page.screenshot({ path: file, clip });
    console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..', '..'), file));
  }
  const VIEW = { width: 1440, height: 900 };
  async function tall(h) { await page.setViewportSize({ width: VIEW.width, height: h }); await page.evaluate(() => window.scrollTo(0, 0)); await settle(page, 600); }
  async function normal() { await page.setViewportSize(VIEW); await settle(page, 300); }

  await login(page, 'admin');

  // ---- look up ids by title -------------------------------------------------------------------------------
  await goto(page, '/agent/training_courses.php');
  const list = (await api('course_list', { status: 'all' })).courses;
  const byName = (n) => {
    const c = list.find((x) => x.name === n);
    if (!c) throw new Error('Course missing (run seeds 50-51): ' + n);
    return c.id;
  };
  const cyber = byName('Cybersecurity Awareness');
  const forklift = byName('Forklift Safety Refresher');
  const coc = byName('Code of Conduct & Ethics');
  const policy = byName('IT Acceptable Use Policy');
  const ergo = byName('Ergonomics at Your Desk (2024 edition)');
  const cyberDetail = await api('course_get', { course_id: cyber });
  const examLesson = cyberDetail.lessons.find((l) => l.type === 'quiz').id;

  // =====================================================================================================
  // Page 40 - overview and permissions
  // =====================================================================================================

  // 01 The Training menu in the sidebar (administrator view)
  await open('/agent/training_courses.php', '.tr-course-card');
  await callout(page, [
    { selector: '#nav-group-training a[href="/agent/training.php"]', n: 1, side: 'tr' },
    { selector: '#nav-group-training a[href="/agent/training_courses.php"] .badge', n: 2, side: 'tr' },
    { selector: '#nav-group-training a[href="/agent/training_banks.php"]', n: 3, side: 'tr' },
    { selector: '#nav-group-training a[href^="/agent/training_assignments.php"] .badge', n: 4, side: 'tr' },
    { selector: '#nav-group-training a[href="/agent/training_devices.php"]', n: 5, side: 'tr' },
  ]);
  const menuBox = await page.evaluate(() => { const r = document.querySelector('#nav-group-training').parentElement.getBoundingClientRect(); return { x: 0, y: Math.max(0, r.top - 6), width: 290, height: r.height + 12 }; });
  await shotClip(`${G}/01-training-menu`, menuBox);
  await clearCallouts(page);

  // 02 Training overview
  await open('/agent/training_dashboard.php', '.trr-kpis', 2500);
  await callout(page, [
    { selector: '.trr-filterbar', n: 1 },
    { selector: '.trr-nextstep', n: 2 },
    { selector: '.trr-kpis', n: 3 },
  ]);
  await shot(page, `${G}/02-training-overview`);
  await clearCallouts(page);

  // 03 Settings > Modules: Show Training (LMS)
  await open('/admin/settings_module.php', '#customSwitchTraining');
  await callout(page, [{ selector: '#customSwitchTraining', n: 1 }]);
  await shot(page, `${G}/03-modules-switch`);
  await clearCallouts(page);

  // 04 Roles list: what each role holds
  await open('/admin/roles.php', 'table');
  const trainingRow = page.locator('tr', { hasText: 'Training Manager' }).first();
  await trainingRow.evaluate((el) => el.setAttribute('id', 'ug-role-training'));
  await callout(page, [{ selector: '#ug-role-training td:first-child', n: 1 }]);
  await shot(page, `${G}/04-roles-list`);
  await clearCallouts(page);

  // 05 New Role window: Start from... Training Manager, and the Training group of levels
  await page.click('button[data-modal-url="modals/role/role_add.php"]');
  await must('.modal.show .modal-body', 'new role window');
  await settle(page, 1200);
  await page.click('.modal.show .nav-link:has-text("Permissions")');
  await settle(page, 600);
  const preset = page.locator('.modal.show select.js-role-preset');
  const presetOptions = await preset.locator('option').allTextContents();
  const tm = presetOptions.find((t) => /Training Manager/.test(t));
  if (!tm) throw new Error('Start from... has no Training Manager preset');
  await preset.selectOption({ label: tm });
  await settle(page, 800);
  await page.evaluate(() => {
    const m = document.querySelector('.modal.show .modal-body');
    const h = [...m.querySelectorAll('*')].find((e) => e.children.length === 0 && /^Training$/.test(e.textContent.trim()));
    if (h) h.scrollIntoView({ block: 'start' });
  });
  await settle(page, 600);
  await shot(page, `${G}/05-role-training-levels`);
  await page.click('.modal.show button[data-bs-dismiss="modal"].btn-light, .modal.show [data-bs-dismiss="modal"]');
  await page.waitForFunction(() => !document.querySelector('.modal.show'));
  await page.waitForTimeout(500);

  // 06 Settings hub: the Training tile
  await open('/admin/settings.php', 'a[href="/admin/settings_training.php"]');
  await page.evaluate(() => { const a = document.querySelector('a[href="/admin/settings_training.php"]'); a.setAttribute('id', 'ug-train-tile'); a.scrollIntoView({ block: 'center' }); });
  await callout(page, [{ selector: '#ug-train-tile', n: 1 }]);
  await shot(page, `${G}/06-settings-hub-tile`);
  await clearCallouts(page);

  // =====================================================================================================
  // Page 41 - courses and content
  // =====================================================================================================

  // 07 Courses list
  await open('/agent/training_courses.php', '.tr-course-card');
  if ((await page.locator('.tr-course-card').count()) < 5) throw new Error('Course list looks empty');
  await callout(page, [
    { selector: '.btn-group [data-tr-new="training"]', n: 1, side: 'tl' },
    { selector: '#tr-tpl-strip', n: 2 },
    { selector: '#tr-stats', n: 3 },
    { selector: '.tr-filters__row', n: 4 },
    { selector: '.tr-course-card', n: 5 },
  ]);
  await shot(page, `${G}/07-courses-list`);
  await clearCallouts(page);

  // 08 List view with every status
  await open('/agent/training_courses.php?status=all', '.tr-course-card');
  await page.click('#tr-view-list');
  await settle(page, 800);
  await callout(page, [
    { selector: '#tr-status', n: 1 },
    { selector: '#tr-view-list', n: 2, side: 'tr' },
  ]);
  await shot(page, `${G}/08-courses-list-view`);
  await clearCallouts(page);
  await page.click('#tr-view-grid');   // the choice is remembered in the browser; put it back
  await settle(page, 500);

  // 09 New course window (Safety starters)
  await open('/agent/training_courses.php', '.tr-course-card');
  await page.click('button.btn-primary[data-tr-new="training"]');
  await must('#tr-new-course.show', 'new course window');
  await settle(page, 800);
  await page.click('#tr-nc-tab-safety');
  await page.waitForTimeout(700);
  await callout(page, [
    { selector: '#tr-nc-tab-safety', n: 1 },
    { selector: '#tr-nc-cards', n: 2 },
    { selector: '#tr-nc-name', n: 3 },
    { selector: '#tr-nc-cover-change', n: 4 },
    { selector: '#tr-nc-create', n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/09-new-course`);
  await clearCallouts(page);
  await closeModal('#tr-new-course');

  // 10 Category manager
  await page.click('#tr-cat-manage');
  await page.waitForTimeout(1200);
  await settle(page, 600);
  await shot(page, `${G}/10-category-manager`);
  await page.keyboard.press('Escape');
  await page.waitForTimeout(600);

  // 11 Course builder (Content tab)
  await open(`/agent/training_course.php?course_id=${cyber}`, '#tr-outline .tr-lesson__title', 1800);
  await callout(page, [
    { selector: '#tr-preview-btn', n: 1, side: 'tr' },
    { selector: '#tr-publish-btn', n: 2, side: 'tr' },
    { selector: '#tr-tabs', n: 3 },
    { selector: '#tr-outline .tr-section', n: 4 },
    { selector: '#tr-aside .tr-aside-card', n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/11-course-builder`);
  await clearCallouts(page);

  // 12 Builder side panel (draft course: To do, Languages, Versions, Quick add)
  await open(`/agent/training_course.php?course_id=${coc}`, '#tr-outline .tr-lesson__title', 1800);
  await tall(1900);
  await callout(page, [
    { selector: '#tr-todo-title', n: 1, side: 'tr' },
    { selector: '#tr-langs-card', n: 2, side: 'tr' },
    { selector: '#tr-vmini-title', n: 3, side: 'tr' },
    { selector: '#tr-quick', n: 4, side: 'tr' },
  ]);
  await shotClip(`${G}/12-builder-side-panel`, { x: 256, y: 60, width: 1184, height: 1840 });
  await clearCallouts(page);
  await normal();
  await page.evaluate(() => window.scrollTo(0, 0));

  // 13 Add content: Video (a blank window creates nothing until a title is typed)
  await page.click('[data-tr-quick="video"]');
  await must('#tr-cm.show', 'content window');
  await settle(page, 1200);
  await callout(page, [
    { selector: '#tr-cm-title', n: 1 },
    { selector: '#tr-cm .tr-type-tile[data-type="video"]', n: 2 },
    { selector: '#tr-cm [data-pane="video"] .tr-segment, #tr-cm [data-src="youtube"]', n: 3 },
    { selector: '#tr-cm-vurl-check', n: 4, side: 'tr' },
    { selector: '#tr-cm-watch', n: 5 },
  ]);
  await shot(page, `${G}/13-add-video`);
  await clearCallouts(page);

  // 14 Add content: Document (PDF)
  await page.click('#tr-cm .tr-type-tile[data-type="document"]');
  await settle(page, 800);
  await callout(page, [
    { selector: '#tr-cm .tr-type-tile[data-type="document"]', n: 1 },
    { selector: '#tr-cm [data-pane="document"] .tr-drop', n: 2 },
    { selector: '#tr-cm-aside-seq', n: 3, side: 'tr' },
  ]);
  await shot(page, `${G}/14-add-document`);
  await clearCallouts(page);
  await page.click('#tr-cm-close');
  await page.waitForFunction(() => !document.querySelector('#tr-cm.show'));
  await page.waitForTimeout(700);
  if ((await api('course_get', { course_id: coc })).lessons.length !== 5) throw new Error('A blank content window created a lesson');

  // 15, 16, 17 Content window of an existing article: Content, Quick check, Settings
  await open(`/agent/training_course.php?course_id=${cyber}`, '#tr-outline .tr-lesson__title', 1500);
  await page.locator('.tr-lesson__title', { hasText: 'Spotting phishing emails' }).click();
  await must('#tr-cm.show', 'content window');
  await settle(page, 2000);
  await callout(page, [
    { selector: '#tr-cm-title', n: 1 },
    { selector: '#tr-cm-tab-content', n: 2 },
    { selector: '#tr-cm-kb-btn, #tr-cm-docx-btn', n: 3 },
    { selector: '#tr-cm-preview', n: 4, side: 'tr' },
    { selector: '#tr-cm-done', n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/15-content-article`);
  await clearCallouts(page);
  await page.click('#tr-cm-tab-quiz');
  await settle(page, 1500);
  await shot(page, `${G}/16-quick-check`);
  await page.click('#tr-cm-tab-settings');
  await settle(page, 1000);
  await shot(page, `${G}/17-lesson-settings`);
  await page.click('#tr-cm-done');
  await page.waitForFunction(() => !document.querySelector('#tr-cm.show'));
  await page.waitForTimeout(600);

  // 18 Settings tab: Basics
  await page.click('#tr-tab-settings');
  await settle(page, 1500);
  await tall(1700);
  await shot(page, `${G}/18-course-settings`);
  // 19 Settings tab: Learning flow, Prerequisites, Certification, Completion rules, Danger zone
  await normal();
  await page.evaluate(() => { const y = document.querySelector('[data-tr-card="flow"]').getBoundingClientRect().top + window.scrollY; window.scrollTo(0, y - 90); });
  await settle(page, 700);
  await callout(page, [
    { selector: '[data-tr-card="flow"]', n: 1, side: 'tr' },
    { selector: '[data-tr-card="prereqs"]', n: 2, side: 'tr' },
    { selector: '[data-tr-card="odoo-cert"]', n: 3, side: 'tr' },
    { selector: '[data-tr-card="completion"]', n: 4, side: 'tr' },
  ]);
  await shot(page, `${G}/19-course-settings-flow`);
  await clearCallouts(page);

  // 20 Completion rules (Forklift)
  await open(`/agent/training_course.php?course_id=${forklift}#settings`, '#tr-tab-settings', 1500);
  await page.click('#tr-tab-settings');
  await settle(page, 1200);
  await page.click('details[data-tr-card="completion"] summary');
  await page.waitForTimeout(700);
  await shot(page, `${G}/20-completion-rules`, { selector: 'details[data-tr-card="completion"]' });

  // 21 Required document builder
  await page.setViewportSize({ width: 1440, height: 1150 });
  await open(`/agent/training_course.php?course_id=${policy}`, '#tr-doc-step-ack-body', 1800);
  await callout(page, [
    { selector: '#tr-doc-step-doc', n: 1 },
    { selector: '#tr-doc-step-ack', n: 2 },
    { selector: '#tr-doc-step-check', n: 3 },
  ]);
  await shot(page, `${G}/21-required-document`);
  await clearCallouts(page);
  await normal();

  // 22 Preview as learner
  await open(`/agent/training_preview.php?course_id=${cyber}`, '#tr-player .trp-course, #tr-player button', 2500);
  await callout(page, [
    { selector: '.trp-toolbar__pill', n: 1 },
    { selector: '#tr-preview-lang', n: 2 },
    { selector: '#tr-preview-device', n: 3 },
    { selector: '#tr-preview-reset', n: 4, side: 'tr' },
  ]);
  await shot(page, `${G}/22-preview-learner`);
  await clearCallouts(page);

  // 23, 24, 25 Versions tab, Publish window (ready), Compare to draft
  await open(`/agent/training_course.php?course_id=${cyber}`, '#tr-tab-versions', 1500);
  await page.click('#tr-tab-versions');
  await must('#tr-timeline-body .tr-btn, #tr-timeline-body button', 'versions timeline');
  await settle(page, 1200);
  await page.evaluate(() => window.scrollTo(0, 0));
  await callout(page, [
    { selector: '#tr-draft-card', n: 1, side: 'tr' },
    { selector: '#tr-draft-publish', n: 2, side: 'tr' },
    { selector: '#tr-timeline-body', n: 3, side: 'tr' },
  ]);
  await shot(page, `${G}/23-versions`);
  await clearCallouts(page);

  await page.click('#tr-publish-btn');
  await must('#tr-pub.show', 'publish window');
  await must('#tr-pub-form:not([hidden])', 'publish readiness', 40000);
  await page.fill('#tr-pub-note', 'Added a Passkeys section to the passwords lesson.');
  await settle(page, 600);
  await callout(page, [
    { selector: '#tr-pub-s1', n: 1 },
    { selector: '#tr-pub-s2', n: 2 },
    { selector: '#tr-pub-note', n: 3 },
    { selector: '#tr-pub-retrain-section', n: 4 },
  ]);
  await shot(page, `${G}/24-publish-ready`);
  await clearCallouts(page);
  await closeModal('#tr-pub');

  await page.locator('button', { hasText: 'Compare to draft' }).first().click();
  await must('#tr-compare-panel:not([hidden])', 'compare panel');
  await settle(page, 1200);
  await shot(page, `${G}/25-compare-draft`);

  // 26 Publish blocked (Code of Conduct draft)
  await open(`/agent/training_course.php?course_id=${coc}`, '#tr-publish-btn', 1500);
  await page.click('#tr-publish-btn');
  await must('#tr-pub.show', 'publish window (draft)');
  await must('#tr-pub-form:not([hidden])', 'publish readiness (draft)', 40000);
  await settle(page, 600);
  await shot(page, `${G}/26-publish-blocked`);
  await closeModal('#tr-pub');

  // 27 An archived course
  await open(`/agent/training_course.php?course_id=${ergo}`, '#tr-archived-banner', 1500);
  await callout(page, [
    { selector: '#tr-archived-banner', n: 1 },
    { selector: '#tr-restore-course', n: 2, side: 'tr' },
  ]);
  await shot(page, `${G}/27-archived-course`);
  await clearCallouts(page);

  // =====================================================================================================
  // Page 42 - quizzes, Question Library, paths, badges and covers
  // =====================================================================================================

  // 28 Quiz builder
  await page.setViewportSize({ width: 1440, height: 1750 });
  await open(`/agent/training_quiz.php?lesson_id=${examLesson}`, '#tr-quiz-builder .trq-card', 2500);
  await callout(page, [
    { selector: '.trq-settings', n: 1, side: 'tr' },
    { selector: '.trq-pool', n: 2, side: 'tr' },
    { selector: '.trq-list', n: 3, side: 'tr' },
    { selector: '.trq-ready', n: 4, side: 'tr' },
    { selector: '.trq-preview', n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/28-quiz-builder`);
  await clearCallouts(page);
  await normal();

  // 29 + Question menu, 30 Import menu, 31 Paste questions, 32 Draw from a bank
  await open(`/agent/training_quiz.php?lesson_id=${examLesson}`, '#tr-quiz-builder .trq-card', 2000);
  await page.getByRole('button', { name: 'Import' }).first().click();
  await page.waitForTimeout(500);
  await shot(page, `${G}/29-quiz-import-menu`);
  await page.getByText('Paste questions…').first().click();
  await settle(page, 900);
  const sample = 'Where must safety glasses be worn?\nA) Only at machines\nB) Everywhere on the plant floor\nC) Only in the dock\nANSWER: B\n\nA tag alone is as safe as a lock.\nA) True\nB) False\nANSWER: B';
  await page.locator('.tr-panel:not([hidden]) textarea, .trq-panel:not([hidden]) textarea, [role=dialog]:not([hidden]) textarea').last().fill(sample);
  await page.getByRole('button', { name: 'Check questions' }).click();
  await settle(page, 1500);
  await shot(page, `${G}/30-quiz-paste-questions`);
  await page.keyboard.press('Escape');
  await page.waitForTimeout(600);
  await page.getByRole('button', { name: 'Draw from a bank' }).first().click();
  await settle(page, 1200);
  await shot(page, `${G}/42-quiz-draw-from-bank`);
  await page.keyboard.press('Escape');
  await page.waitForTimeout(600);

  // 31 Question library
  await open('/agent/training_banks.php', '#trb-tree .trb-node__row', 1800);
  await callout(page, [
    { selector: '#trb-new', n: 1, side: 'tl' },
    { selector: '#trb-tree', n: 2 },
    { selector: '#trb-head', n: 3 },
    { selector: '#trb-questions', n: 4 },
  ]);
  await shot(page, `${G}/31-question-library`);
  await clearCallouts(page);

  // 32 A bank's menu
  await page.locator('#trb-tree .trb-node__row').first().locator('button[data-bs-toggle=dropdown]').click();
  await page.waitForTimeout(500);
  await shot(page, `${G}/32-bank-menu`);
  await page.keyboard.press('Escape');
  await page.waitForTimeout(400);

  // 33 Learning paths
  await open('/agent/training_paths.php', '.tr-path-card', 1500);
  await callout(page, [
    { selector: '#tr-path-new', n: 1, side: 'tr' },
    { selector: '.tr-path-toolbar', n: 2 },
    { selector: '.tr-path-card', n: 3 },
    { selector: '.tr-prereq-card', n: 4 },
  ]);
  await shot(page, `${G}/33-learning-paths`);
  await clearCallouts(page);

  // 34 Path editor
  await page.locator('.tr-path-card__title', { hasText: 'Forklift Operator Qualification' }).first().click();
  await must('#tr-path-editor.show', 'path editor');
  await page.setViewportSize({ width: 1440, height: 1250 });
  await settle(page, 1200);
  await callout(page, [
    { selector: '#tr-path-name', n: 1, side: 'tr' },
    { selector: '#tr-path-sequential', n: 2, side: 'tr' },
    { selector: '#tr-path-course-add', n: 3, side: 'tr' },
    { selector: '#tr-path-courses', n: 4, side: 'tr' },
    { selector: '#tr-path-achievement', n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/34-path-editor`);
  await clearCallouts(page);
  await normal();
  await page.click('#tr-path-editor [data-bs-dismiss="offcanvas"]');
  await page.waitForTimeout(800);

  // 35 Achievements
  await open('/agent/training_achievements.php', '.tr-ach-card', 1500);
  await callout(page, [
    { selector: '#tr-ach-filter', n: 1 },
    { selector: '.tr-ach-card', n: 2 },
    { selector: '#tr-ach-new', n: 3, side: 'tr' },
  ]);
  await shot(page, `${G}/35-achievements`);
  await clearCallouts(page);

  // 36 Achievement editor
  await page.locator('.tr-ach-card', { hasText: 'Onboarding Complete' }).first().click();
  await must('#tr-ach-panel:not([hidden])', 'achievement panel');
  await page.setViewportSize({ width: 1440, height: 1350 });
  await settle(page, 1000);
  await callout(page, [
    { selector: '.tr-ach-preview', n: 1, side: 'tr' },
    { selector: '#tr-ach-icons', n: 2, side: 'tr' },
    { selector: '#tr-ach-rule', n: 3, side: 'tr' },
    { selector: '#tr-ach-active', n: 4, side: 'tr' },
  ]);
  await shot(page, `${G}/36-achievement-editor`);
  await clearCallouts(page);
  await normal();
  await page.click('#tr-ach-cancel');
  await page.waitForTimeout(500);

  // 37 Awarded badges, 38 Award manually
  await open('/agent/training_awards.php', '#tr-aw-rows tr:not(.tr-skeleton)', 1500);
  await callout(page, [
    { selector: '#tr-aw-filter', n: 1 },
    { selector: '#tr-aw-table', n: 2 },
    { selector: '#tr-aw-open', n: 3, side: 'tr' },
  ]);
  await shot(page, `${G}/37-awarded-badges`);
  await clearCallouts(page);
  await page.click('#tr-aw-open');
  await must('#tr-aw-panel:not([hidden])', 'award panel');
  await page.setViewportSize({ width: 1440, height: 1000 });
  await settle(page, 800);
  await page.fill('#tr-aw-reason', 'Stopped a forklift near-miss on Line 2 and coached the new starter.');
  await settle(page, 400);
  await callout(page, [
    { selector: '#tr-aw-badge', n: 1, side: 'tr' },
    { selector: '#tr-aw-person-q', n: 2, side: 'tr' },
    { selector: '#tr-aw-reason', n: 3, side: 'tr' },
  ]);
  await shot(page, `${G}/38-award-manually`);
  await clearCallouts(page);
  await normal();
  await page.click('#tr-aw-cancel');
  await page.waitForTimeout(500);

  // 39 Cover Library
  await open('/agent/training_cover_library.php', '.trcl-card', 2000);
  await callout(page, [
    { selector: '#trcl-search', n: 1 },
    { selector: '#trcl-cats', n: 2 },
    { selector: '#trcl-upload-card', n: 3 },
    { selector: '.trcl-card', n: 4 },
  ]);
  await shot(page, `${G}/39-cover-library`);
  await clearCallouts(page);

  // 40, 41 Cover picker (from a course): Gallery, Upload your own
  await open(`/agent/training_course.php?course_id=${coc}`, '#tr-outline .tr-lesson__title', 1500);
  await page.click('#tr-cover-menu-btn');
  await page.waitForTimeout(400);
  await page.click('#tr-cover-gallery');
  await must('.tr-cover-picker.show .tr-cover-grid > *', 'cover picker');
  await settle(page, 1500);
  await page.locator('.tr-cover-picker.show .tr-cover-grid > *', { hasText: 'Fall Protection' }).first().click();
  await settle(page, 600);
  await callout(page, [
    { selector: '.tr-cover-picker.show .nav-link.active', n: 1, side: 'tr' },
    { selector: '.tr-cover-picker.show input[type=search]', n: 2, side: 'tr' },
    { selector: '.tr-cover-picker.show .tr-cover-cats', n: 3, side: 'tr' },
    { selector: '.tr-cover-picker.show .tr-cover-preview__art', n: 4, side: 'tr' },
    { selector: '.tr-cover-picker.show .tr-cover-swatches', n: 5, side: 'tr' },
  ]);
  await shot(page, `${G}/40-cover-picker`);
  await clearCallouts(page);
  await page.click('.tr-cover-picker.show .nav-link:has-text("Upload your own")');
  await settle(page, 800);
  await shot(page, `${G}/41-cover-picker-upload`);
  await page.click('.tr-cover-picker.show button:has-text("Cancel")');
  await page.waitForFunction(() => !document.querySelector('.tr-cover-picker.show'));
  await page.waitForTimeout(500);

  await browser.close();
})().catch((e) => { console.error(e); process.exit(1); });
