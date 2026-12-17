// Screenshots for the "My to-do list" section of docs/user-guide/20-projects-and-tasks.md  (group: work)
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/todo.cjs
//   UG_COOKIES=/tmp/ug-todo-cookies.json ...   reuse the saved sign-in between runs (the demo login throttles repeated failures)
//
// Needs the demo data from tools/seed/43-work-todos.sql (Priya Nair's private to-do list). The to-do list is per user, so
// the pictures are taken as Priya (a technician). READ-ONLY: it opens the pages and the task pop-up, takes the picture and leaves.
const fs = require('fs');
const { launch, login, goto, shot, callout, clearCallouts } = require('../lib.cjs');

const G = 'work';
function fail(m) { throw new Error(m); }

async function check(page, label) {
  const html = await page.content();
  if (/<b>(Fatal error|Warning|Notice|Parse error)<\/b>|Fatal error:|Uncaught /.test(html)) fail(`${label}: PHP error`);
  const text = await page.evaluate(() => document.body.innerText);
  if (/not available to this account|needs a database update|You don't have access/.test(text)) fail(`${label}: not available`);
}

async function mark(page, tag, css, text = null) {
  const ok = await page.evaluate(({ tag, css, text }) => {
    document.querySelectorAll(`[data-ug="${tag}"]`).forEach((e) => e.removeAttribute('data-ug'));
    const el = Array.from(document.querySelectorAll(css)).find((e) => !text || e.textContent.replace(/\s+/g, ' ').includes(text));
    if (!el) return false;
    el.setAttribute('data-ug', tag);
    return true;
  }, { tag, css, text });
  if (!ok) fail(`mark(${tag}): nothing matches ${css} ${text || ''}`);
  return `[data-ug="${tag}"]`;
}

(async () => {
  const { browser, context, page } = await launch();
  try {
    const cookieFile = process.env.UG_COOKIES;
    if (cookieFile && fs.existsSync(cookieFile)) await context.addCookies(JSON.parse(fs.readFileSync(cookieFile, 'utf8')));
    await goto(page, '/agent/todo.php');
    if (/login/.test(page.url())) {
      await login(page, 'tech');
      if (cookieFile) fs.writeFileSync(cookieFile, JSON.stringify(await context.cookies()));
      await goto(page, '/agent/todo.php');
    }
    await check(page, 'to-do list');
    if (!(await page.locator('.todo-item').count())) fail('to-do list is empty: run seed/43-work-todos.sql');

    // 24 - List view
    await callout(page, [
      { selector: await mark(page, 'td-nav', 'a.dropdown-item.active', 'My to-do'), n: 1, side: 'tr' },
      { selector: await mark(page, 'td-views', '.btn-group[aria-label=View]'), n: 2, side: 'tr' },
      { selector: '#todoAdd', n: 3, side: 'tr' },
      { selector: '#todoSearch', n: 4, side: 'tr' },
      { selector: '#todoStarOnly', n: 5, side: 'tr' },
      { selector: await mark(page, 'td-group', '.todo-group .fw-semibold', 'Overdue'), n: 6, side: 'tl' },
      { selector: await mark(page, 'td-star', '.todo-item .fa-star'), n: 7, side: 'tr' },
    ]);
    await shot(page, `${G}/24-todo-list`);
    await clearCallouts(page);

    // 25 - Board view
    await goto(page, '/agent/todo.php?view=board');
    await check(page, 'to-do board');
    await callout(page, [
      { selector: await mark(page, 'td-lane', '.todo-col', 'Back burner'), n: 1, side: 'tr' },
      { selector: await mark(page, 'td-card', '.todo-card'), n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/25-todo-board`);
    await clearCallouts(page);

    // 26 - Schedule view
    await goto(page, '/agent/todo.php?view=schedule');
    await check(page, 'to-do schedule');
    await callout(page, [
      { selector: await mark(page, 'td-col', '.todo-col', 'Today'), n: 1, side: 'tr' },
    ]);
    await shot(page, `${G}/26-todo-schedule`);
    await clearCallouts(page);

    // 27 - Calendar view
    await goto(page, '/agent/todo.php?view=calendar');
    await check(page, 'to-do calendar');
    await callout(page, [
      { selector: await mark(page, 'td-today', '.todo-cal-today'), n: 1, side: 'tr' },
      { selector: await mark(page, 'td-chip', 'a.todo-chip-late'), n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/27-todo-calendar`);
    await clearCallouts(page);

    // 28 - the task pop-up of a to-do (opens read-only)
    await goto(page, '/agent/todo.php');
    await page.locator('a.todo-open', { hasText: 'Draft the quarterly patching summary' }).first().click();
    await page.waitForSelector('.modal.show .task-view', { timeout: 10000 }).catch(() => fail('to-do pop-up did not open'));
    await page.waitForTimeout(700);
    await callout(page, [
      { selector: await mark(page, 'td-edit', '.modal.show .btn', 'Edit'), n: 1, side: 'tr' },
    ]);
    await shot(page, `${G}/28-todo-popup`, { selector: '.modal.show .modal-content' });
    await clearCallouts(page);
  } finally {
    await browser.close();
  }
})().catch((e) => { console.error(e); process.exit(1); });
