// Screenshots for docs/user-guide/80-users-roles-and-department-logins.md, 81-sign-in-security-and-single-sign-on.md,
// 82-audit-compliance-and-trust.md and 83-quality-module-and-sso-provider.md
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/admin-accounts.cjs
//
// READ-ONLY by design: this script opens pages, pop-ups and menus and types illustrative values into
// forms, but it never submits anything. A guard aborts (and fails the run) if any request to a
// post.php handler is attempted. Needs the demo data from seeds 80-admin-accounts.sql, 82-audit-compliance.php and 83-quality-sso.php.
// Output: docs/user-guide/images/admin-accounts/NN-slug.png

const { launch, login, goto, shot: realShot, callout, clearCallouts, settle, BASE } = require('../lib.cjs');
// ONLY=14-,19- re-takes just the pictures whose names (after the group folder) start with one of the prefixes; the rest of the walk still runs but writes nothing.
const ONLY = (process.env.ONLY || '').split(',').map((x) => x.trim()).filter(Boolean);
const shot = (page, rel, opts) => (ONLY.length && !ONLY.some((o) => rel.split('/').pop().startsWith(o)) ? Promise.resolve() : realShot(page, rel, opts));
const { execFileSync } = require('child_process');

const G = 'admin-accounts';
const VIEW_W = 1440;
const VIEW_H = 900;

// ---------------------------------------------------------------------------------------------
// helpers
// ---------------------------------------------------------------------------------------------
const PHP_ERROR = /(<b>(Warning|Notice|Fatal error|Parse error|Deprecated)<\/b>:|Fatal error:|Uncaught [A-Za-z\\]+(Exception|Error)|Stack trace:)/;

async function check(page, label, { min = 0, selector = null, text = null } = {}) {
  const html = await page.content();
  if (PHP_ERROR.test(html)) throw new Error(`${label}: the page shows a PHP error`);
  if (text && !html.includes(text)) throw new Error(`${label}: expected text not found: ${text}`);
  if (selector) {
    const n = await page.locator(selector).count();
    if (n < min) throw new Error(`${label}: expected at least ${min} of "${selector}", found ${n} (empty state? re-apply the seed)`);
  }
}

// Mark the table row that contains `text` so callouts can address it with plain CSS.
async function tagRow(page, text, attr) {
  const ok = await page.evaluate(({ text, attr }) => {
    const row = [...document.querySelectorAll('tbody tr')].find((tr) => tr.textContent.includes(text));
    if (row) row.setAttribute(attr, '1');
    return !!row;
  }, { text, attr });
  if (!ok) throw new Error(`table row containing "${text}" not found`);
}

async function openModal(page, clickTarget) {
  await clickTarget.click();
  await page.waitForSelector('.modal.show .modal-content', { timeout: 15000 });
  await page.waitForSelector('.modal.show .modal-body, .modal.show .modal-footer', { timeout: 15000 });
  await page.waitForTimeout(900);
}

async function closeModal(page) {
  await page.keyboard.press('Escape');
  await page.waitForSelector('.modal.show', { state: 'detached', timeout: 8000 }).catch(() => {});
  await page.waitForTimeout(500);
}

async function resize(page, height) {
  await page.setViewportSize({ width: VIEW_W, height });
  await page.waitForTimeout(250);
}


// ---------------------------------------------------------------------------------------------
// Temporary settings. A few screens only look right when a sign-in provider is configured. The script
// writes the example values, takes the pictures and ALWAYS puts the original values back (finally).
// ---------------------------------------------------------------------------------------------
const SQL = (q) => execFileSync('mysql', ['-u', 'root', 'rivetit_demo', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim();
const IDP_INT = new Set(['config_oidc_enabled', 'config_oidc_agent_enabled', 'config_oidc_link_by_email', 'config_oidc_require_verified_email']);
const IDP_COLS = ['config_azure_client_id', 'config_azure_client_secret', 'config_oidc_enabled', 'config_oidc_issuer', 'config_oidc_client_id', 'config_oidc_client_secret',
  'config_oidc_agent_enabled', 'config_oidc_link_by_email', 'config_oidc_require_verified_email'];
function idpSnapshot() {
  const q = 'SELECT ' + IDP_COLS.map((c) => (IDP_INT.has(c) ? `IFNULL(${c},'~NULL~')` : `IFNULL(HEX(${c}),'~NULL~')`)).join(',') + ' FROM settings WHERE company_id = 1';
  return SQL(q).split('\t');
}
function idpRestore(snap) {
  const sets = IDP_COLS.map((c, i) => `${c} = ${snap[i] === '~NULL~' ? 'NULL' : (IDP_INT.has(c) ? Number(snap[i]) : (snap[i] === '' ? "''" : `UNHEX('${snap[i]}')`))}`).join(', ');
  SQL(`UPDATE settings SET ${sets} WHERE company_id = 1`);
}
function idpExample() {
  SQL("UPDATE settings SET config_azure_client_id = '00000000-0000-4000-8000-000000000000', config_azure_client_secret = 'example', config_oidc_enabled = 1, " +
    "config_oidc_issuer = 'https://login.example.org/application/o/rivetit', config_oidc_client_id = 'rivetit-example', config_oidc_client_secret = 'example', " +
    "config_oidc_agent_enabled = 1, config_oidc_link_by_email = 1, config_oidc_require_verified_email = 1 WHERE company_id = 1");
}

// callout() that also accepts Playwright selectors (:has-text, :text-is): those elements are tagged first.
async function co(page, items) {
  const out = [];
  for (let i = 0; i < items.length; i++) {
    const it = items[i];
    if (/:has-text|:text-is/.test(it.selector)) {
      const loc = page.locator(it.selector).first();
      if (await loc.count()) {
        await loc.evaluate((el, k) => el.setAttribute('data-ugt', k), String(i));
        out.push({ ...it, selector: `[data-ugt="${i}"]` });
        continue;
      }
    }
    out.push(it);
  }
  return callout(page, out);
}

// Clip a screenshot to one element, optionally padded.
async function card(page, selector, rel) {
  await page.locator(selector).first().scrollIntoViewIfNeeded();
  await shot(page, rel, { selector });
}

(async () => {
  const { browser, page } = await launch({ width: VIEW_W, height: VIEW_H });
  const blocked = [];
  const idpSnap = idpSnapshot();
  try {
    await login(page, 'admin');
    await page.route('**/*', (route) => {
      const req = route.request();
      if (!['GET', 'HEAD', 'OPTIONS'].includes(req.method()) && /post\.php/.test(req.url())) {
        blocked.push(`${req.method()} ${req.url()}`);
        return route.abort();
      }
      return route.continue();
    });

    // =====================================================================================================
    // PAGE 80 - users, roles and department logins
    // =====================================================================================================
    // 01 name menu
    await goto(page, '/agent/dashboard.php');
    await check(page, 'dashboard');
    await page.click('li.user-menu > a.nav-link');
    await page.waitForSelector('li.user-menu .dropdown-menu.show');
    await page.waitForTimeout(400);
    await co(page, [
      { selector: 'li.user-menu .dropdown-menu a[href="/admin/"]', n: 1, side: 'tl' },
      { selector: 'li.user-menu > a.nav-link', n: 2, side: 'bl' },
    ]);
    await shot(page, `${G}/01-administration-menu`);
    await clearCallouts(page);

    // 02 layout
    await goto(page, '/admin/users.php');
    await check(page, 'users (layout)', { selector: 'tbody tr', min: 3 });
    await co(page, [
      { selector: 'a.section-nav-back', n: 1, side: 'br' },
      { selector: 'a.nav-link[href="/admin/users.php"]', n: 2, side: 'tr' },
      { selector: 'a.nav-link[href="/admin/quality.php"]', n: 3, side: 'tr' },
      { selector: 'a.nav-link[href="/admin/maintenance.php"]', n: 4, side: 'tr' },
      { selector: 'a.nav-link[href="/admin/settings.php"]', n: 5, side: 'tr' },
    ]);
    await shot(page, `${G}/02-administration-layout`);
    await clearCallouts(page);

    // 03 users list
    await resize(page, 1250);
    await goto(page, '/admin/users.php');
    await check(page, 'users', { selector: 'tbody tr', min: 6, text: 'Jordan Ellis' });
    await tagRow(page, 'Jordan Ellis', 'data-ug-row');
    await co(page, [
      { selector: 'div[aria-label="User type"]', n: 1, side: 'tr' },
      { selector: '.card-tools .btn-group', n: 2, side: 'tl' },
      { selector: 'form.mb-4 .input-group', n: 3, side: 'tl' },
      { selector: 'a[href*="archived="]', n: 4, side: 'tl' },
      { selector: 'div[aria-label="Filter users"]', n: 5, side: 'tr' },
      { selector: 'thead th:nth-child(5)', n: 6, side: 'tl' },
      { selector: 'tr[data-ug-row] td:last-child .d-flex', n: 7, side: 'tr' },
    ]);
    await shot(page, `${G}/03-users-list`);
    await clearCallouts(page);

    // 04 row menu
    await page.locator('tr[data-ug-row] .dropdown button').click();
    await page.waitForTimeout(400);
    await co(page, [{ selector: 'tr[data-ug-row] .dropdown-menu', n: 1, side: 'tl' }]);
    await shot(page, `${G}/04-user-row-menu`, { keepHover: true });
    await clearCallouts(page);
    await page.keyboard.press('Escape');
    await resize(page, VIEW_H);

    // 05 new user
    await goto(page, '/admin/users.php');
    await resize(page, 1120);
    await openModal(page, page.locator('button.ajax-modal:has-text("New User")'));
    await page.fill('.modal.show input[name="name"]', 'Pat Morgan');
    await page.fill('.modal.show input[name="email"]', 'pat.morgan@summitridge.example');
    await page.evaluate(() => {
      const sel = document.querySelector('.modal.show select[name="role"]');
      const opt = [...sel.options].find((o) => o.textContent.trim() === 'Help Desk Lead');
      if (!opt) throw new Error('role "Help Desk Lead" not found (apply the seed)');
      if (sel.tomselect) sel.tomselect.setValue(opt.value); else sel.value = opt.value;
    });
    await page.fill('.modal.show input[name="password"]', 'Example-Only-1234');
    await page.check('.modal.show input[name="force_mfa"]');
    await page.waitForTimeout(500);
    await co(page, [
      { selector: '.modal.show input[name="email"]', n: 1, side: 'tr' },
      { selector: '.modal.show select[name="role"] + .ts-wrapper', n: 2, side: 'tr' },
      { selector: '.modal.show input[name="password"]', n: 3, side: 'tr' },
      { selector: '.modal.show input[name="force_mfa"]', n: 4, side: 'tl' },
      { selector: '.modal.show a.nav-link[href="#pills-user-access"]', n: 5, side: 'tr' },
    ]);
    await shot(page, `${G}/05-new-user`, { selector: '.modal.show .modal-content' });
    await clearCallouts(page);
    await closeModal(page);

    // 06 edit user, Security tab (Jordan: MFA on, one trusted device)
    await resize(page, 900);
    await goto(page, '/admin/users.php');
    await openModal(page, page.locator('tr:has-text("jordan.ellis") a.ajax-modal:has-text("Edit")'));
    await page.click('.modal.show a.nav-link:has-text("Security")');
    await page.waitForTimeout(600);
    await co(page, [
      { selector: '.modal.show .tab-pane.active a.confirm-link[href*="disable_2fa"]', n: 1, side: 'tl' },
      { selector: '.modal.show .tab-pane.active a.confirm-link[href*="revoke_remember_me"]', n: 2, side: 'tl' },
    ]);
    await shot(page, `${G}/06-edit-user-security`, { selector: '.modal.show .modal-content' });
    await clearCallouts(page);
    await closeModal(page);

    // 07 edit user, Access tab (Casey: Production and Warehouse)
    await resize(page, 1000);
    await goto(page, '/admin/users.php');
    await openModal(page, page.locator('tr:has-text("casey.brooks") a.ajax-modal:has-text("Edit")'));
    await page.click('.modal.show a.nav-link:has-text("Access")');
    await page.waitForTimeout(600);
    await co(page, [
      { selector: '.modal.show .js-user-access-help', n: 1, side: 'tr' },
      { selector: '.modal.show .js-toggle-all-clients', n: 2, side: 'tl' },
      { selector: '.modal.show .border.rounded .list-group', n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/07-edit-user-access`, { selector: '.modal.show .modal-content' });
    await clearCallouts(page);
    await closeModal(page);

    // 08 archive user
    await goto(page, '/admin/users.php');
    await page.locator('tr:has-text("sam.rivera") .dropdown button').click();
    await page.waitForTimeout(400);
    await openModal(page, page.locator('tr:has-text("sam.rivera") a.dropdown-item:has-text("Archive")'));
    await shot(page, `${G}/08-archive-user`, { selector: '.modal.show .modal-content' });
    await closeModal(page);
    await resize(page, VIEW_H);

    // 09 department logins
    await goto(page, '/admin/portal_users.php');
    await check(page, 'department logins', { selector: 'tbody tr', min: 3, text: 'Frank Delgado' });
    await tagRow(page, 'Ivan Petrov', 'data-ug-dl');
    await co(page, [
      { selector: 'div[aria-label="User type"]', n: 1, side: 'tr' },
      { selector: 'button.ajax-modal[data-modal-url*="portal_user_add"]', n: 2, side: 'tl' },
      { selector: 'a[href*="show="]', n: 3, side: 'tl' },
      { selector: 'thead th:nth-child(4)', n: 4, side: 'tl' },
      { selector: 'thead th:nth-child(5)', n: 5, side: 'tl' },
      { selector: 'tr[data-ug-dl] td:last-child .d-flex', n: 6, side: 'tr' },
    ]);
    await shot(page, `${G}/09-department-logins`);
    await clearCallouts(page);

    // 10 new department login
    await resize(page, 1300);
    await openModal(page, page.locator('button.ajax-modal:has-text("New Department Login")'));
    await page.selectOption('.modal.show select[name="client_id"]', { label: 'Production' });
    await page.waitForTimeout(300);
    await page.fill('.modal.show input[name="name"]', 'Dana Whitfield');
    await page.fill('.modal.show input[name="email"]', 'dana.whitfield@summitridge.example');
    await page.fill('.modal.show input[name="title"]', 'Production Manager');
    await page.selectOption('.modal.show select[name="portal_role"]', 'manager');
    await page.fill('.modal.show input[name="password"]', 'Example-Only-1234');
    await page.check('.modal.show input[name="force_mfa"]');
    await page.waitForTimeout(500);
    await co(page, [
      { selector: '.modal.show select[name="client_id"]', n: 1, side: 'tr' },
      { selector: '.modal.show select[name="contact_id"]', n: 2, side: 'tr' },
      { selector: '.modal.show select[name="portal_role"]', n: 3, side: 'tr' },
      { selector: '.modal.show select[name="user_role_id"]', n: 4, side: 'tr' },
      { selector: '.modal.show input[name="force_mfa"]', n: 5, side: 'tl' },
    ]);
    await shot(page, `${G}/10-new-department-login`, { selector: '.modal.show .modal-content' });
    await clearCallouts(page);
    await closeModal(page);

    // 11 edit department login (Raj: 2FA on)
    await goto(page, '/admin/portal_users.php');
    await openModal(page, page.locator('tr:has-text("Raj Patel") a.ajax-modal:has-text("Edit")'));
    await co(page, [
      { selector: '.modal.show select[name="portal_role"]', n: 1, side: 'tr' },
      { selector: '.modal.show select[name="auth_method"]', n: 2, side: 'tr' },
      { selector: '.modal.show input[name="new_password"]', n: 3, side: 'tr' },
      { selector: '.modal.show a[href*="disable_portal_2fa"]', n: 4, side: 'tl' },
    ]);
    await shot(page, `${G}/11-edit-department-login`, { selector: '.modal.show .modal-content' });
    await clearCallouts(page);
    await closeModal(page);
    await resize(page, VIEW_H);

    // 12 roles list
    await goto(page, '/admin/roles.php');
    await check(page, 'roles', { selector: 'tbody tr', min: 5, text: 'Training Manager' });
    await tagRow(page, 'Help Desk Lead', 'data-ug-hdl');
    await tagRow(page, 'Administrator', 'data-ug-admin');
    await co(page, [
      { selector: 'button.ajax-modal[data-modal-url*="role_add"]', n: 1, side: 'tl' },
      { selector: 'tr[data-ug-hdl] small.text-muted', n: 2, side: 'tr' },
      { selector: 'tr[data-ug-hdl] td:nth-child(2)', n: 3, side: 'tl' },
      { selector: 'tr[data-ug-admin] td:last-child i.fa-lock', n: 4, side: 'tr' },
      { selector: 'tr[data-ug-hdl] td:last-child button', n: 5, side: 'tl' },
    ]);
    await shot(page, `${G}/12-roles-list`);
    await clearCallouts(page);

    // 13 role editor, Details tab
    await resize(page, 1000);
    await page.locator('tr[data-ug-hdl] td:last-child button').click();
    await page.waitForTimeout(400);
    await openModal(page, page.locator('tr[data-ug-hdl] a.dropdown-item:has-text("Edit")'));
    await co(page, [
      { selector: '.modal.show input[name="role_name"]', n: 1, side: 'tr' },
      { selector: '.modal.show input[name="role_description"]', n: 2, side: 'tr' },
      { selector: '.modal.show .js-role-admin', n: 3, side: 'tl' },
    ]);
    await shot(page, `${G}/13-role-details`, { selector: '.modal.show .modal-content' });
    await clearCallouts(page);

    // 14 role editor, Permissions tab
    await closeModal(page);
    await resize(page, 2000);
    await page.locator('tr[data-ug-hdl] td:last-child button').click();
    await page.waitForTimeout(400);
    await openModal(page, page.locator('tr[data-ug-hdl] a.dropdown-item:has-text("Edit")'));
    await page.click('.modal.show a.nav-link:has-text("Permissions")');
    await page.waitForTimeout(700);
    // The Sales and Financial rows belong to billing, which this guide does not cover: left out of the picture.
    await page.evaluate(() => {
      document.querySelectorAll('.modal.show .js-role-perm').forEach((row) => {
        const m = row.getAttribute('data-module');
        if (m === 'module_sales' || m === 'module_financial') row.style.display = 'none';
      });
    });
    await page.waitForTimeout(300);
    await co(page, [
      { selector: '.modal.show .role-preset-box', n: 1, side: 'tr' },
      { selector: '.modal.show .js-role-perm[data-module="module_support"] .btn-group', n: 2, side: 'tr' },
      { selector: '.modal.show .js-role-perm[data-module="module_support"] .js-role-perm-help', n: 3, side: 'br' },
      { selector: '.modal.show .role-perm-more', n: 4, side: 'tr' },
      { selector: '.modal.show .role-preview', n: 5, side: 'tr' },
    ]);
    await shot(page, `${G}/14-role-permissions`, { selector: '.modal.show .modal-content' });
    await clearCallouts(page);
    await closeModal(page);
    await resize(page, VIEW_H);

    // =====================================================================================================
    // PAGE 81 - sign-in security and single sign-on
    // =====================================================================================================
    await goto(page, '/admin/settings_security.php');
    await check(page, 'security settings', { selector: 'input[name="config_log_retention"]', min: 1 });
    await page.evaluate(() => document.querySelectorAll('nav.page-index').forEach((n) => { n.style.display = 'none'; }));   // the sticky jump bar would sit on top of the card pictures
    const secCard = (title) => `.card:has(> .card-header > h3.card-title:text-is("${title}"))`;
    await co(page, [
      { selector: 'textarea[name="config_login_message"]', n: 1, side: 'tr' },
      { selector: 'input[name="config_login_key_required"]', n: 2, side: 'tl' },
      { selector: 'input[name="config_login_remember_me_expire"]', n: 3, side: 'tr' },
      { selector: 'input[name="config_login_session_lifetime"]', n: 4, side: 'tr' },
      { selector: 'input[name="config_log_retention"]', n: 5, side: 'tr' },
      { selector: '#destructiveDeletes', n: 6, side: 'tl' },
      { selector: 'select[name="config_proxy_hops"]', n: 7, side: 'tr' },
    ]);
    await card(page, secCard('Security'), `${G}/15-security-settings`);
    await clearCallouts(page);

    // 16 sign-in policy (the MFA choice is changed on screen only, never saved)
    await page.selectOption('select[name="mfa_policy"]', 'admins');
    await co(page, [
      { selector: 'select[name="mfa_policy"]', n: 1, side: 'tr' },
      { selector: 'input[name="mfa_grace_days"]', n: 2, side: 'tr' },
      { selector: '#rememberSkipsMfa', n: 3, side: 'tl' },
      { selector: 'input[name="password_min_length"]', n: 4, side: 'tr' },
      { selector: '#hibpCheck', n: 5, side: 'tl' },
      { selector: 'input[name="session_idle_minutes"]', n: 6, side: 'tr' },
      { selector: 'input[name="vault_stepup_minutes"]', n: 7, side: 'tr' },
    ]);
    await card(page, secCard('Sign-in policy'), `${G}/16-sign-in-policy`);
    await clearCallouts(page);

    // 17 vault and keys
    await co(page, [
      { selector: 'button[name="establish_canonical_vault_key"]', n: 1, side: 'tr' },
      { selector: '.card:has(h3:text-is("Encryption keys")) table.table-sm.table-borderless', n: 2, side: 'tr' },
      { selector: 'button[value="rewrap_dry"]', n: 3, side: 'tl' },
      { selector: 'button[value="set_active"]', n: 4, side: 'tl' },
    ]);
    await page.evaluate(() => window.scrollTo(0, 0));
    await resize(page, 1150);
    await shot(page, `${G}/17-vault-and-keys`);
    await clearCallouts(page);
    await resize(page, VIEW_H);

    // 18 identity provider: as shipped (nothing configured yet)
    await goto(page, '/admin/identity_provider.php');
    await check(page, 'identity provider', { selector: 'input[name="azure_client_id"]', min: 1 });
    await shot(page, `${G}/18-identity-provider-empty`, { fullPage: true });

    // 19 configured with example values
    idpExample();
    await goto(page, '/admin/identity_provider.php');
    await co(page, [
      { selector: 'div[aria-label="Sign-in provider status"]', n: 1, side: 'tr' },
      { selector: 'input[name="azure_client_id"]', n: 2, side: 'tr' },
      { selector: 'input[name="azure_client_secret"]', n: 3, side: 'tr' },
      { selector: '#oidc_enabled', n: 4, side: 'tl' },
      { selector: '#oidc_link_by_email', n: 5, side: 'tl' },
      { selector: '#oidc_agent_enabled', n: 6, side: 'tl' },
      { selector: '#oidc_issuer', n: 7, side: 'tr' },
      { selector: '#oidc_private_hosts_allow', n: 8, side: 'tr' },
    ]);
    await shot(page, `${G}/19-identity-provider`, { fullPage: true });
    await clearCallouts(page);

    // 20 the agent's company SSO link (only shown while agent SSO is on)
    await resize(page, 1500);
    await goto(page, '/admin/users.php');
    await openModal(page, page.locator('tr:has-text("marcus.lee") a.ajax-modal:has-text("Edit")'));
    await page.locator('.modal.show h6:has-text("Company SSO sign-in")').scrollIntoViewIfNeeded();
    await co(page, [{ selector: '.modal.show input[name="sso_subject"]', n: 1, side: 'tr' }]);
    await shot(page, `${G}/20-agent-company-sso`, { selector: '.modal.show .modal-content' });
    await clearCallouts(page);
    await closeModal(page);
    await resize(page, VIEW_H);
    // 38 the sign-in page while the providers are on (a fresh, signed-out browser window)
    {
      const ctx = await browser.newContext({ viewport: { width: 1100, height: 800 }, deviceScaleFactor: 1, colorScheme: 'light' });
      const lp = await ctx.newPage();
      await lp.goto(`${BASE}/login.php`, { waitUntil: 'domcontentloaded' });
      await settle(lp);
      await check(lp, 'login page', { text: 'Login' });
      await co(lp, [
        { selector: 'a[href="client/login_microsoft.php"] button', n: 1, side: 'tl' },
        { selector: 'a[href="client/login_oidc.php"]', n: 2, side: 'tl' },
      ]);
      await shot(lp, `${G}/38-sign-in-page`);
      await ctx.close();
    }
    idpRestore(idpSnap);

    // =====================================================================================================
    // PAGE 82 - audit, compliance and trust
    // =====================================================================================================
    await goto(page, '/admin/audit_log.php');
    await check(page, 'audit log', { selector: 'tbody tr', min: 8 });
    await page.fill('form input[name="q"]', 'Failed');
    await Promise.all([page.waitForLoadState('domcontentloaded'), page.press('form input[name="q"]', 'Enter')]);
    await settle(page);
    await check(page, 'audit log (search Failed)', { selector: 'tbody tr', min: 3, text: 'Failed' });
    await page.click('button[data-bs-target="#advancedFilter"]');
    await page.waitForTimeout(700);
    await co(page, [
      { selector: 'form input[name="q"]', n: 1, side: 'tl' },
      { selector: 'select[name="client"] + .ts-wrapper', n: 2, side: 'tl' },
      { selector: 'button[data-bs-target="#advancedFilter"]', n: 3, side: 'tr' },
      { selector: 'thead th:first-child a', n: 4, side: 'tr' },
    ]);
    await shot(page, `${G}/21-audit-log`);
    await clearCallouts(page);

    await goto(page, '/admin/audit_trail.php?type=user');
    await check(page, 'audit trail', { selector: 'tbody tr', min: 1 });
    await page.locator('button:has-text("details")').first().click().catch(() => {});
    await page.waitForTimeout(500);
    await co(page, [
      { selector: 'a.btn:has-text("Export CSV")', n: 1, side: 'tl' },
      { selector: '#audit-integrity', n: 2, side: 'tr' },
      { selector: 'div[aria-label="Filter by event group"]', n: 3, side: 'tr' },
      { selector: 'form.row select[name="actor"]', n: 4, side: 'tr' },
      { selector: 'tbody tr:first-child td:nth-child(2) .badge', n: 5, side: 'tl' },
    ]);
    await resize(page, 1000);
    await shot(page, `${G}/22-audit-trail`);
    await clearCallouts(page);

    await goto(page, '/admin/audit_trail.php');
    const showDetails = page.locator('#audit-integrity button:has-text("Show details")');
    if (await showDetails.count()) { await showDetails.click(); await page.waitForTimeout(600); }
    await co(page, [
      { selector: '#audit-integrity .badge', n: 1, side: 'tr' },
      { selector: 'button[name="verify_audit_chain"]', n: 2, side: 'tl' },
      { selector: '#audit_sink_path', n: 3, side: 'tr' },
      { selector: '#audit_sink_syslog', n: 4, side: 'tl' },
    ]);
    await card(page, '#audit-integrity', `${G}/23-audit-integrity`);
    await clearCallouts(page);
    await resize(page, VIEW_H);

    await goto(page, '/admin/settings_compliance.php');
    await check(page, 'compliance', { selector: '#compliance_profile', min: 1 });
    await resize(page, 1150);
    await co(page, [
      { selector: '#compliance_profile', n: 1, side: 'tr' },
      { selector: '#audit_retention_days', n: 2, side: 'tr' },
      { selector: '#log_retention_days', n: 3, side: 'tr' },
      { selector: '.card:has(h4:text-is("In effect now")) table', n: 4, side: 'tr' },
    ]);
    await shot(page, `${G}/24-compliance-retention`);
    await clearCallouts(page);

    await goto(page, '/admin/compliance_status.php');
    await check(page, 'compliance status', { text: 'Automatic checks' });
    await resize(page, 1000);
    await co(page, [
      { selector: 'a:has-text("Printable report")', n: 1, side: 'tl' },
      { selector: 'button[name="take_compliance_snapshot"]', n: 2, side: 'tl' },
      { selector: '.row.g-3.mb-3 > div:nth-child(1)', n: 3, side: 'tr' },
      { selector: '.row.g-3.mb-3 > div:nth-child(2)', n: 4, side: 'tr' },
    ]);
    await shot(page, `${G}/25-compliance-status`);
    await clearCallouts(page);

    await page.locator('.card:has(h4:has-text("Automatic checks"))').scrollIntoViewIfNeeded();
    await resize(page, 1250);
    await tagRow(page, 'Log retention meets the chosen standard', 'data-ug-chk');
    await page.evaluate(() => document.querySelector('tr[data-ug-chk]').scrollIntoView({ block: 'center' }));
    await page.waitForTimeout(300);
    await co(page, [
      { selector: 'tr[data-ug-chk] td:nth-child(2) .badge', n: 1, side: 'tr' },
      { selector: 'tr[data-ug-chk] td:nth-child(3)', n: 2, side: 'tr' },
      { selector: 'tr[data-ug-chk] td:nth-child(4)', n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/26-compliance-checks`);
    await clearCallouts(page);

    await page.locator('button:has-text("Record review")').first().click();
    await page.waitForTimeout(600);
    await resize(page, 1000);
    await page.evaluate(() => document.querySelector('.collapse.show form').scrollIntoView({ block: 'center' }));
    await page.waitForTimeout(300);
    await co(page, [
      { selector: '.collapse.show input[name="reviewer_name"]', n: 1, side: 'tl' },
      { selector: '.collapse.show input[name="reviewed_on"]', n: 2, side: 'tr' },
      { selector: '.collapse.show input[name="next_due_on"]', n: 3, side: 'tr' },
      { selector: '.collapse.show input[name="note"]', n: 4, side: 'tr' },
    ]);
    await shot(page, `${G}/27-compliance-review`);
    await clearCallouts(page);

    await goto(page, '/admin/compliance_framework.php');
    await check(page, 'framework', { selector: '#profile_key', min: 1 });
    await resize(page, 1050);
    await co(page, [
      { selector: '#profile_key', n: 1, side: 'tr' },
      { selector: 'button[name="select_compliance_profile"]', n: 2, side: 'tl' },
      { selector: '.card:has(h4:text-is("Retention minimums enforced now"))', n: 3, side: 'tr' },
    ]);
    await shot(page, `${G}/28-compliance-framework`);
    await clearCallouts(page);

    await goto(page, '/admin/security_trust.php');
    await check(page, 'trust', { text: 'Security and trust' });
    await co(page, [{ selector: 'a:has-text("Public page")', n: 1, side: 'tl' }]);
    await shot(page, `${G}/29-security-and-trust`);
    await clearCallouts(page);

    await goto(page, '/trust.php');
    await shot(page, `${G}/30-trust-public`);

    // =====================================================================================================
    // PAGE 83 - Quality and the single sign-on provider
    // =====================================================================================================
    await resize(page, 1250);
    await goto(page, '/admin/quality.php');
    await check(page, 'quality', { selector: '#health', min: 1 });
    await co(page, [
      { selector: '#health h4', n: 1, side: 'tl' },
      { selector: '#health .badge', n: 2, side: 'tr' },
      { selector: 'button[name="run_quality_sync"]', n: 3, side: 'tl' },
      { selector: '#qModule', n: 4, side: 'tl' },
      { selector: '#qEvents', n: 5, side: 'tl' },
      { selector: '#qSync', n: 6, side: 'tr' },
    ]);
    await shot(page, `${G}/31-quality-health-and-module`);
    await clearCallouts(page);
    await resize(page, VIEW_H);

    await co(page, [
      { selector: '#qUrl', n: 1, side: 'tr' },
      { selector: '#qSec', n: 2, side: 'tr' },
      { selector: 'button[name="test_quality_connection"]', n: 3, side: 'tl' },
      { selector: '#secrets', n: 4, side: 'tr' },
    ]);
    await page.evaluate(() => document.getElementById('connection').scrollIntoView({ block: 'start' }));
    await resize(page, 960);
    await page.evaluate(() => document.getElementById('connection').scrollIntoView({ block: 'start' }));
    await shot(page, `${G}/32-quality-connection`);
    await clearCallouts(page);

    await resize(page, 700);
    await page.evaluate(() => document.getElementById('access').scrollIntoView({ block: 'start' }));
    await co(page, [
      { selector: '#access .col-lg-6:nth-child(1) form', n: 1, side: 'tr' },
      { selector: '#access .col-lg-6:nth-child(2) form', n: 2, side: 'tr' },
      { selector: 'button[name="save_quality_departments"]', n: 3, side: 'tl' },
    ]);
    await shot(page, `${G}/33-quality-access`, { selector: '#access' });
    await clearCallouts(page);

    await resize(page, 900);
    await co(page, [
      { selector: 'button[name="replay_quality_dead"]', n: 1, side: 'tl' },
      { selector: '#events h5:has-text("Outbound")', n: 2, side: 'tl' },
    ]);
    await shot(page, `${G}/34-quality-events`, { selector: '#events' });
    await clearCallouts(page);
    await resize(page, VIEW_H);

    await goto(page, '/admin/sso_provider.php');
    await check(page, 'sso provider', { selector: '#ssoEnabled', min: 1, text: 'Recent sign-in activity' });
    await resize(page, 1250);
    await co(page, [
      { selector: 'a:has-text("Open Quality as administrator")', n: 1, side: 'tl' },
      { selector: '#ssoEnabled', n: 2, side: 'tl' },
      { selector: '#ssoAllowAdmins', n: 3, side: 'tl' },
      { selector: 'input[name="max_auth_age"]', n: 4, side: 'tr' },
      { selector: '#ssoDiscovery', n: 5, side: 'tr' },
    ]);
    await shot(page, `${G}/35-sso-provider`);
    await clearCallouts(page);
    await resize(page, 1400);
    await page.evaluate(() => window.scrollTo(0, 99999));
    await co(page, [
      { selector: 'textarea[name="redirect_uris"]', n: 1, side: 'tr' },
      { selector: 'input[name="login_url"]', n: 2, side: 'tr' },
      { selector: 'input[name="allow_profile"]', n: 3, side: 'tl' },
      { selector: 'button[name="rotate_sso_key"]', n: 4, side: 'tl' },
      { selector: 'table.table-sm', n: 5, side: 'tr' },
    ]);
    await shot(page, `${G}/36-sso-registration-and-activity`);
    await clearCallouts(page);
    await resize(page, VIEW_H);

    await goto(page, '/agent/dashboard.php');
    await page.click('li.user-menu > a.nav-link');
    await page.waitForSelector('li.user-menu .dropdown-menu.show');
    await page.waitForTimeout(400);
    await co(page, [{ selector: 'li.user-menu .dropdown-menu a:has-text("Open Quality")', n: 1, side: 'tl' }]);
    await shot(page, `${G}/37-account-menu-open-quality`);
    await clearCallouts(page);

    if (blocked.length) throw new Error('A save request was attempted and blocked: ' + blocked.join(', '));
  } finally {
    try { idpRestore(idpSnap); } catch (e) { console.error('RESTORE FAILED', e); }
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exit(1);
});
