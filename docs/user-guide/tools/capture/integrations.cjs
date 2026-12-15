// Screenshots for docs/user-guide/101-webhooks-chat-and-notifications.md, 102-directory-entra-intune-and-odoo.md
// and 103-ai-and-remote-mcp.md.
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/integrations.cjs
//   GUIDE_CLEAN=1 ... for the call-out-free copies in images-clean/integrations/
//
// READ-ONLY: it opens pages, wizard steps and pop-ups and types made-up values into a few fields that are never
// saved (the Add webhook wizard is left before its last step). Everything shown is example data, not a live
// connection. Needs seed/95..99 applied first. Output: docs/user-guide/images/integrations/NN-slug.png

const path = require('path');
const fs = require('fs');
const { launch, login, goto, shot, callout, clearCallouts, settle, OUT } = require('../lib.cjs');
const G = 'integrations';

// ---- helpers (copied into each capture script: run-all.cjs runs every .cjs here, so no shared module) -------
const VIEW = { width: 1440, height: 900 };
const PHP_ERROR = /(<b>(Warning|Notice|Fatal error|Parse error|Deprecated)<\/b>:|Fatal error:|Uncaught [A-Za-z\\]+(Exception|Error)|Stack trace:)/;

async function check(page, label, { text = null } = {}) {
  const html = await page.content();
  if (PHP_ERROR.test(html)) throw new Error(`${label}: the page shows a PHP error`);
  if (/undefined|Access denied|don't have access to this page/i.test(await page.evaluate(() => document.body.innerText))) throw new Error(`${label}: "undefined" or access denied on the page`);
  if (text && !(await page.content()).includes(text)) throw new Error(`${label}: expected text not found: ${text}`);
}

// Give the first element whose own text matches `re` (inside `scope`) an attribute so call-outs can address it with CSS.
async function tag(page, scope, re, attr, { nth = 0, closest = null } = {}) {
  const ok = await page.evaluate(({ scope, re, attr, nth, closest }) => {
    const rx = new RegExp(re, 'i');
    const els = [...document.querySelectorAll(scope)].filter((e) => rx.test((e.innerText || e.value || '').trim()));
    let el = els[nth];
    if (!el) return false;
    if (closest) el = el.closest(closest) || el;
    el.setAttribute(attr, '1');
    return true;
  }, { scope, re, attr, nth, closest });
  if (!ok) throw new Error(`tag: nothing matches ${scope} /${re}/`);
}

// Clip screenshot of one element with a margin (so call-out badges that hang over its edge are not cut off).
async function shotEl(page, rel, selector, { pad = 14, fixed = false } = {}) {
  await page.mouse.move(2, 2);
  await settle(page, 400);
  const loc = page.locator(selector).first();
  if (!fixed) await loc.scrollIntoViewIfNeeded();
  const b = await loc.boundingBox();
  const m = await page.evaluate(() => ({ sx: window.scrollX, sy: window.scrollY, w: document.documentElement.scrollWidth, h: document.documentElement.scrollHeight }));
  const bx = b.x + (fixed ? 0 : m.sx), by = b.y + (fixed ? 0 : m.sy);
  const x0 = Math.max(0, bx - pad), y0 = Math.max(0, by - pad);
  const x1 = Math.min(fixed ? VIEW.width : m.w, bx + b.width + pad), y1 = Math.min(fixed ? 99999 : m.h, by + b.height + pad);
  const file = path.join(OUT, rel.endsWith('.png') ? rel : `${rel}.png`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  await page.screenshot({ path: file, fullPage: !fixed, clip: { x: x0, y: y0, width: x1 - x0, height: y1 - y0 } });
  console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..', '..'), file));
}

// Tag a card by the text of its header, so call-outs and clips can address it.
const card = (page, re, attr) => tag(page, '.card-header, .card > h3, .card > h4', re, attr, { closest: '.card' });

(async () => {
  const { browser, page } = await launch({ width: VIEW.width, height: VIEW.height });
  let failed = false;
  const posts = [];
  page.on('request', (r) => { if (r.method() === 'POST' && /post\.php|webhook_action/.test(r.url()) && !/webhook_action\.php/.test(r.url())) posts.push(r.url()); });
  try {
    await login(page, 'admin');

    // ---------------------------------------------------------------- 101 webhooks
    await goto(page, '/admin/settings_webhooks.php');
    await check(page, 'webhooks list', { text: 'Slack #it-alerts' });
    await page.evaluate(() => { const r = [...document.querySelectorAll('table tbody tr')].find((x) => /Plant floor push/.test(x.innerText)); if (r) r.setAttribute('data-g-fail', '1'); const s = [...document.querySelectorAll('table tbody tr')].find((x) => /Slack #it-alerts/.test(x.innerText)); if (s) s.setAttribute('data-g-ok', '1'); });
    await callout(page, [
      { selector: 'a[href="webhook_new.php"].btn-primary', n: 1 },
      { selector: 'a[href="settings_webhook_guides.php"].btn', n: 2 },
      { selector: 'input[placeholder^="Search webhooks"]', n: 3 },
      { selector: '[data-g-ok] td:nth-child(3)', n: 4 },
      { selector: '[data-g-fail] td:nth-child(5)', n: 5 },
      { selector: '[data-g-fail] td:nth-child(6)', n: 6 },
    ]);
    await page.setViewportSize({ width: VIEW.width, height: 960 });
    await shot(page, `${G}/01-webhooks-list`);
    await page.setViewportSize({ width: VIEW.width, height: VIEW.height });
    await clearCallouts(page);

    await card(page, 'Internal network access', 'data-g-net');
    await card(page, 'Slack interactive actions', 'data-g-slackint');
    await callout(page, [{ selector: '[data-g-slackint] input[type=checkbox]', n: 1 }]);
    await shotEl(page, `${G}/02-slack-actions-and-networks`, '[data-g-slackint]');
    await clearCallouts(page);
    await callout(page, [{ selector: '[data-g-net] textarea', n: 1 }, { selector: '[data-g-net] .btn-primary', n: 2 }]);
    await shotEl(page, `${G}/03-internal-network`, '[data-g-net]');
    await clearCallouts(page);

    await card(page, 'Deliveries', 'data-g-deliv');
    await callout(page, [{ selector: '[data-g-deliv] table', n: 1 }]);
    await shotEl(page, `${G}/04-deliveries-log`, '[data-g-deliv]');
    await clearCallouts(page);

    // the Add wizard: platform, connect, events, review (nothing is saved)
    await goto(page, '/admin/webhook_new.php');
    await check(page, 'wizard platform');
    await callout(page, [
      { selector: '[data-wz-stepnav=platform]', n: 1 },
      { selector: '[data-wz-psearch]', n: 2 },
      { selector: '.wz-catchips', n: 3 },
      { selector: '.wz-popular', n: 4 },
    ]);
    await page.setViewportSize({ width: VIEW.width, height: 1000 });
    await shot(page, `${G}/05-wizard-platform`);
    await clearCallouts(page);
    await goto(page, '/admin/webhook_new.php?dest=n8n&step=connect');
    await check(page, 'wizard connect');
    await page.fill('input[name=webhook_name]', 'n8n: new-hire automation (example)');
    await page.fill('input[name=webhook_url]', 'http://192.168.50.20:5678/webhook/it-events');
    await page.evaluate(() => { const d = document.querySelector('[data-wz-advanced]'); if (d) d.open = true; });
    await page.evaluate(() => { const i = document.querySelector('input[name=webhook_secret]'); if (i) i.value = 'example-secret-not-real'; });
    await callout(page, [
      { selector: 'input[name=webhook_name]', n: 1 },
      { selector: 'input[name=webhook_url]', n: 2 },
      { selector: 'input[name=webhook_secret]', n: 3 },
      { selector: '[data-wz-help]', n: 4 },
    ]);
    await shot(page, `${G}/06-wizard-connect`, { fullPage: true });
    await clearCallouts(page);
    await page.click('[data-wz-next]');
    await settle(page, 1000);
    await page.locator('.wz-step:not([hidden]) button[data-wz-preset=recommended]').click();
    await settle(page, 500);
    await callout(page, [{ selector: '.wz-step:not([hidden]) button[data-wz-preset=recommended]', n: 1 }]);
    await shot(page, `${G}/07-wizard-events`, { fullPage: true });
    await clearCallouts(page);
    await page.click('[data-wz-next]');
    await settle(page, 2000);
    await callout(page, [
      { selector: '[data-wz-summary]', n: 1 },
      { selector: '[data-wz-sample]', n: 2 },
      { selector: '[data-wz-test]', n: 3 },
      { selector: '.wz-footer .wz-next', n: 4 },
    ]);
    await shot(page, `${G}/08-wizard-review`, { fullPage: true });
    await clearCallouts(page);
    await page.setViewportSize({ width: VIEW.width, height: VIEW.height });

    // edit page: the Deliveries tab of the failing webhook, and one delivery's payload
    await goto(page, '/admin/settings_webhooks.php');
    const editHref = await page.evaluate(() => { const r = [...document.querySelectorAll('table tbody tr')].find((x) => /Plant floor push/.test(x.innerText)); const a = r && [...r.querySelectorAll('a')].find((x) => /webhook_edit/.test(x.getAttribute('href') || '')); return a ? a.getAttribute('href') : null; });
    if (!editHref) throw new Error('no edit link for the Plant floor webhook');
    await goto(page, `/admin/${editHref}${editHref.includes('?') ? '&' : '?'}tab=deliveries`);
    await check(page, 'webhook edit deliveries');
    await callout(page, [
      { selector: '[data-wz-tab=connection]', n: 1 },
      { selector: '[data-wz-tab=events]', n: 2 },
      { selector: '[data-wz-tab=advanced]', n: 3 },
      { selector: '[data-wz-tab=deliveries]', n: 4 },
      { selector: '[data-wz-pane=deliveries] table', n: 5 },
    ]);
    await shot(page, `${G}/09-webhook-edit-deliveries`);
    await clearCallouts(page);
    await goto(page, `/admin/${editHref}${editHref.includes('?') ? '&' : '?'}tab=advanced`);
    await shot(page, `${G}/10-webhook-edit-advanced`, { fullPage: true });

    await goto(page, '/admin/settings_webhook_guides.php');
    await check(page, 'guides');
    await shot(page, `${G}/11-webhook-guides`);

    // ---------------------------------------------------------------- 101 chat
    await goto(page, '/admin/settings_chat.php');
    await check(page, 'chat page', { text: 'Identity links' });
    await card(page, 'Chat \\(Slack and Microsoft Teams\\)', 'data-g-chat-top');
    await card(page, '^\\s*Slack app', 'data-g-slack');
    await card(page, 'What chat may do', 'data-g-may');
    await card(page, 'Microsoft Teams bot', 'data-g-teams');
    await card(page, 'Identity links', 'data-g-ident');
    await card(page, 'App files', 'data-g-files');
    await callout(page, [{ selector: '[data-g-chat-top] .badge, [data-g-chat-top] .text-warning', n: 1 }].filter(() => false));
    await shotEl(page, `${G}/12-chat-top-and-slack`, '[data-g-chat-top]');
    await shotEl(page, `${G}/13-chat-slack-app`, '[data-g-slack]');
    await callout(page, [{ selector: '[data-g-may] .form-check-input >> nth=0', n: 1 }].filter(() => false));
    await shotEl(page, `${G}/14-chat-what-chat-may-do`, '[data-g-may]');
    await shotEl(page, `${G}/15-chat-teams-bot`, '[data-g-teams]');
    await shotEl(page, `${G}/16-chat-identity-links`, '[data-g-ident]');
    await shotEl(page, `${G}/17-chat-app-files`, '[data-g-files]');

    // ---------------------------------------------------------------- 102 directory, Entra, Intune, Odoo
    await goto(page, '/admin/settings_integrations.php?tab=directorysync');
    await check(page, 'directory sync');
    await card(page, 'Microsoft 365 / Entra ID', 'data-g-ms');
    await card(page, 'Entra scheduled and incremental sync', 'data-g-sched');
    await card(page, 'Google Workspace', 'data-g-google');
    await card(page, 'Field Mapping', 'data-g-map');
    await card(page, 'Recent Microsoft Directory Syncs', 'data-g-dlog');
    await callout(page, [
      { selector: '[data-g-ms] input[type=text] >> nth=0', n: 1 },
    ].filter(() => false));
    await shotEl(page, `${G}/20-directory-microsoft-card`, '[data-g-ms]');
    await shotEl(page, `${G}/21-directory-scheduled`, '[data-g-sched]');
    await shotEl(page, `${G}/22-directory-google`, '[data-g-google]');
    await shotEl(page, `${G}/23-directory-field-mapping`, '[data-g-map]');
    await shotEl(page, `${G}/24-directory-sync-log`, '[data-g-dlog]');

    await goto(page, '/admin/entra_status.php');
    await check(page, 'entra status', { text: 'Client secret' });
    await page.evaluate(() => { const r = [...document.querySelectorAll('#entra-syncs tbody tr')].find((x) => /Entra directory/.test(x.innerText)); if (r) r.setAttribute('data-g-dir', '1'); });
    await callout(page, [
      { selector: '#entra-secret .badge', n: 1 },
      { selector: '#entra-syncs thead', n: 2 },
      { selector: '[data-g-dir] .btn-success', n: 3 },
      { selector: '[data-g-dir] .btn-outline-secondary', n: 4 },
    ]);
    await page.setViewportSize({ width: VIEW.width, height: 1000 });
    await shot(page, `${G}/25-entra-status`);
    await page.setViewportSize({ width: VIEW.width, height: VIEW.height });
    await clearCallouts(page);

    await goto(page, '/admin/settings_integrations.php?tab=devicesync');
    await check(page, 'device sync');
    await card(page, 'Intune Sync', 'data-g-intune');
    await card(page, 'Recent Intune Syncs', 'data-g-ilog');
    await shotEl(page, `${G}/26-device-sync-intune`, '[data-g-intune]');
    await shotEl(page, `${G}/27-device-sync-log`, '[data-g-ilog]');

    await goto(page, '/admin/settings_integrations.php?tab=odoo');
    await check(page, 'odoo tab', { text: 'Employee links' });
    await card(page, '^\\s*Odoo', 'data-g-odoo');
    await card(page, 'Odoo Department Portal sign-in', 'data-g-sso');
    await card(page, 'Odoo employee links', 'data-g-links');
    await card(page, 'Nightly Odoo directory sync', 'data-g-night');
    await card(page, 'Recent Odoo Syncs', 'data-g-olog');
    await callout(page, [{ selector: '[data-g-odoo]', n: 1 }].filter(() => false));
    await tag(page, 'a.nav-link', '^\\s*Odoo\\s*$', 'data-g-odootab');
    await page.setViewportSize({ width: VIEW.width, height: 1250 });
    await page.evaluate(() => window.scrollTo(0, 0));
    await callout(page, [
      { selector: '[data-g-odootab]', n: 1 },
      { selector: '[data-g-odoo]', n: 2, side: 'tr' },
    ]);
    await shot(page, `${G}/28-odoo-tab`);
    await clearCallouts(page);
    await page.setViewportSize({ width: VIEW.width, height: VIEW.height });
    await shotEl(page, `${G}/29-odoo-employee-links`, '[data-g-links]');
    await shotEl(page, `${G}/30-odoo-sso`, '[data-g-sso]');
    await shotEl(page, `${G}/31-odoo-nightly-and-log`, '[data-g-olog]');


    // ---------------------------------------------------------------- 103 AI
    await goto(page, '/admin/settings_ai.php');
    await check(page, 'ai settings', { text: 'AI Providers' });
    await tag(page, 'button, a', '^Add Provider', 'data-g-addprov');
    await tag(page, 'button, a', '^Manage Models', 'data-g-models');
    await page.evaluate(() => { const l = [...document.querySelectorAll('label')].find((x) => /AI Features/.test(x.innerText)); if (l && l.nextElementSibling) l.nextElementSibling.setAttribute('data-g-aienable', '1'); const m = [...document.querySelectorAll('label')].find((x) => /Max Input/.test(x.innerText)); if (m && m.nextElementSibling) m.nextElementSibling.setAttribute('data-g-aimax', '1'); const t = [...document.querySelectorAll('table')].find((x) => /Local LLM/.test(x.innerText)); if (t) t.setAttribute('data-g-provtable', '1'); });
    await callout(page, [
      { selector: '[data-g-aienable]', n: 1 },
      { selector: '[data-g-aimax]', n: 2 },
      { selector: '[data-g-models]', n: 3 },
      { selector: '[data-g-addprov]', n: 4, side: 'tr' },
      { selector: '[data-g-provtable] td:nth-child(3)', n: 5 },
    ]);
    await shot(page, `${G}/40-ai-settings`);
    await clearCallouts(page);
    await page.click('[data-g-addprov]');
    await page.waitForSelector('.modal.show input[name=provider]');
    await settle(page, 600);
    await shot(page, `${G}/41-ai-add-provider`);
    await page.keyboard.press('Escape');
    await settle(page, 500);
    await goto(page, '/admin/ai_model.php');
    await check(page, 'ai models');
    await shot(page, `${G}/42-ai-models`);

    await goto(page, '/agent/tickets.php?q=Label+printer+prints+blank+labels');
    const tlink = await page.evaluate(() => { const a = [...document.querySelectorAll('a')].find((x) => /ticket\.php\?ticket_id=\d+/.test(x.getAttribute('href') || '') && /Label printer prints blank labels/.test(x.closest('tr, li, div')?.innerText || '')); return a ? a.getAttribute('href') : null; });
    const turl = tlink || '/agent/ticket.php?ticket_id=21';
    await goto(page, turl.startsWith('/') ? turl : `/agent/${turl}`);
    await check(page, 'ticket page');
    await page.click('#dropdownMenuButton');
    await settle(page, 300);
    await tag(page, '.dropdown-menu.show a', 'Summarize', 'data-g-summ');
    await callout(page, [{ selector: '#dropdownMenuButton', n: 1 }, { selector: '[data-g-summ]', n: 2 }]);
    await shot(page, `${G}/43-ticket-summarize-menu`);
    await clearCallouts(page);
    await page.click('[data-g-summ]');
    await page.waitForSelector('.modal.show');
    await settle(page, 2500);
    await shot(page, `${G}/44-ticket-summary`);
    await page.keyboard.press('Escape');
    await settle(page, 500);
    await page.locator('#ai-draft-reply-btn').scrollIntoViewIfNeeded();
    await callout(page, [{ selector: '#ai-draft-reply-btn', n: 1 }]);
    await shot(page, `${G}/45-draft-with-ai`);
    await clearCallouts(page);

    // ---------------------------------------------------------------- 103 Remote MCP
    await goto(page, '/admin/settings_mcp.php');
    await check(page, 'mcp page', { text: 'Registered apps' });
    await card(page, 'Remote MCP', 'data-g-mcp1');
    await card(page, '^\\s*Built-in sign-in', 'data-g-mcp2');
    await card(page, 'Active connections', 'data-g-mcp3');
    await card(page, 'Client ID Metadata Documents', 'data-g-mcp4');
    await card(page, 'Registered apps', 'data-g-mcp5');
    await card(page, 'Recent activity', 'data-g-mcp6');
    await page.evaluate(() => { const t = document.getElementById('mcp_url'); if (t) t.setAttribute('data-g-mcpurl', '1'); });
    await callout(page, [{ selector: '#mcp_enabled', n: 1 }, { selector: '[data-g-mcpurl]', n: 2 }, { selector: '[name=save_mcp_settings]', n: 3 }, { selector: '[name=run_mcp_checks]', n: 4 }]);
    await shotEl(page, `${G}/46-mcp-top`, '[data-g-mcp1]');
    await clearCallouts(page);
    await callout(page, [{ selector: '#mcp_oauth_builtin', n: 1 }, { selector: '#mcp_oauth_registration', n: 2 }, { selector: '#mcp_as_url', n: 3 }]);
    await shotEl(page, `${G}/47-mcp-builtin`, '[data-g-mcp2]');
    await clearCallouts(page);
    await callout(page, [{ selector: '[data-g-mcp3] table', n: 1 }, { selector: '[data-g-mcp3] [name=revoke_mcp_oauth_grant]', n: 2 }]);
    await shotEl(page, `${G}/48-mcp-connections`, '[data-g-mcp3]');
    await clearCallouts(page);
    await callout(page, [{ selector: '[name=trust_claude_cimd]', n: 1 }, { selector: '[data-g-mcp4] input[type=radio]:checked', n: 2 }]);
    await shotEl(page, `${G}/49-mcp-client-metadata`, '[data-g-mcp4]');
    await clearCallouts(page);
    await callout(page, [{ selector: '[data-g-mcp5] table', n: 1 }, { selector: '[data-g-mcp5] [name=toggle_mcp_oauth_client]', n: 2 }, { selector: '[data-g-mcp5] [name=add_mcp_oauth_client]', n: 3 }]);
    await shotEl(page, `${G}/50-mcp-registered-apps`, '[data-g-mcp5]');
    await clearCallouts(page);
    await shotEl(page, `${G}/51-mcp-recent-activity`, '[data-g-mcp6]');

    await goto(page, '/agent/user/user_security.php');
    await tag(page, '.card-header, .card > h3, .card > h4', 'Connected AI tools', 'data-g-cai', { closest: '.card' }).catch(() => {});
    if (await page.locator('[data-g-cai]').count()) await shotEl(page, `${G}/52-account-connected-ai-tools`, '[data-g-cai]');

    if (posts.length) throw new Error('a form was submitted: ' + posts.join(', '));
  } catch (e) {
    failed = true;
    console.error('FAILED:', e.message);
  }
  await browser.close();
  if (failed) process.exit(1);
})();
