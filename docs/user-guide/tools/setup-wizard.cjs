// Walks the browser installer (/setup/) on a BRAND-NEW instance and screenshots each step, then takes the
// first few screens an administrator sees after installing. Pictures go to images/setup-wizard/ (or
// images-clean/setup-wizard/ with GUIDE_CLEAN=1).
//
// Unlike the scripts in capture/, this one is NOT read-only: it installs the app. Point it at an instance that
// has no config.php yet and an empty, pre-created database. It is not part of run-all.cjs.
//
//   1. Copy the app WITHOUT config.php and without anything under uploads/ (build-demo.sh --no-setup does this),
//      create an empty database and a database user for it.
//   2. Serve the copy on port 80 so the address has no port in it (the installer's "valid host name" check
//      rejects "host:8081"); the script maps a made-up host name to 127.0.0.1 inside the browser, so no DNS or
//      hosts-file change is needed:
//          cd <copy> && php -d upload_max_filesize=500M -d post_max_size=500M -S 127.0.0.1:80 -t .
//   3. Run:
//          WIZ_URL=http://it.summitridge.example WIZ_DB=rivetit_wiz WIZ_DB_USER=rivetit_wiz WIZ_DB_PASS='...' \
//          WIZ_CONFIG=<copy>/config.php NODE_PATH=$(npm root -g) node docs/user-guide/tools/setup-wizard.cjs
//      Add GUIDE_CLEAN=1 for the call-out-free set (run it against a second fresh copy; the installer only
//      installs once).
//
// WIZ_CONFIG (optional): path of the copy's config.php. After step 8 (the HTTPS-only message) the script sets
// $config_https_only = FALSE there, exactly as the guide describes for a private test server, so it can sign
// in and take the post-install pictures (09 onwards). Without it only 01-08 are taken.
// WIZ_AVATAR (optional): path of a small image to upload on the "user" step.

const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');
const { shot, callout, clearCallouts, settle, OUT, CLEAN } = require('./lib.cjs');

const BASE = (process.env.WIZ_URL || 'http://it.summitridge.example').replace(/\/$/, '');
const HOST = new URL(BASE).hostname;
const DB = process.env.WIZ_DB || 'rivetit_wiz';
const DB_USER = process.env.WIZ_DB_USER || 'rivetit_wiz';
const DB_PASS = process.env.WIZ_DB_PASS || 'WizDbPass_2026';
const CONFIG = process.env.WIZ_CONFIG || '';
const AVATAR = process.env.WIZ_AVATAR || '';
const ADMIN_EMAIL = 'alex.morgan@summitridge.example';
const ADMIN_PASSWORD = 'WizardPass#2026';
const g = 'setup-wizard';

async function go(page, url) {
  await page.goto(url.startsWith('http') ? url : `${BASE}${url}`, { waitUntil: 'domcontentloaded' });
  await settle(page);
}

// The country/locale/currency/timezone lists are select2 widgets over a hidden <select>.
async function setSelect(page, name, value) {
  await page.evaluate(({ name, value }) => {
    const el = document.querySelector(`select[name="${name}"]`);
    if (!el) throw new Error(`no select named ${name}`);
    el.value = value;
    if (window.jQuery) window.jQuery(el).val(value).trigger('change');
    else el.dispatchEvent(new Event('change', { bubbles: true }));
  }, { name, value });
}

async function assertClean(page, label) {
  const text = await page.locator('body').innerText();
  const bad = text.match(/(Fatal error|Parse error|Warning:|Notice:|Deprecated:|Stack trace|Uncaught \w+)/);
  if (bad) throw new Error(`${label}: page shows a PHP problem ("${bad[1]}")`);
}

(async () => {
  const browser = await chromium.launch({
    args: ['--no-sandbox', `--host-resolver-rules=MAP ${HOST} 127.0.0.1`],
  });
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1, colorScheme: 'light' });
  const page = await context.newPage();
  page.setDefaultTimeout(20000);

  // ---- 01 Welcome ---------------------------------------------------------------------------------
  await go(page, '/setup/');
  await assertClean(page, 'welcome');
  await callout(page, [
    { selector: 'aside .nav-sidebar', n: 1, side: 'tr' },
    { selector: 'a[href="?checks"].btn', n: 2, side: 'tr' },
  ]);
  await shot(page, `${g}/01-welcome`);
  await clearCallouts(page);

  // ---- 02 Checks ----------------------------------------------------------------------------------
  await go(page, '/setup/?checks');
  await assertClean(page, 'checks');
  await shot(page, `${g}/02-checks`, { fullPage: true });

  // ---- 03 Database --------------------------------------------------------------------------------
  await go(page, '/setup/?database');
  await page.fill('input[name=database]', DB);
  await page.fill('input[name=host]', 'localhost');
  await page.fill('input[name=username]', DB_USER);
  await page.fill('input[name=password]', DB_PASS);
  await callout(page, [
    { selector: 'input[name=database]', n: 1, side: 'tr' },
    { selector: 'input[name=host]', n: 2, side: 'tr' },
    { selector: 'input[name=username]', n: 3, side: 'tr' },
    { selector: 'input[name=password]', n: 4, side: 'tr' },
    { selector: 'button[name=add_database]', n: 5, side: 'tr' },
  ]);
  await shot(page, `${g}/03-database`);
  await clearCallouts(page);
  await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('button[name=add_database]')]);
  await settle(page, 1500);

  // ---- 04 Restore page (offered once the database is connected) -------------------------------------
  await go(page, '/setup/');
  await assertClean(page, 'welcome after database');
  await shot(page, `${g}/09-welcome-after-database`);
  await go(page, '/setup/?restore');
  await assertClean(page, 'restore');
  await shot(page, `${g}/10-restore`, { fullPage: true });

  // ---- 04 First user --------------------------------------------------------------------------------
  await go(page, '/setup/?user');
  await page.fill('input[name=name]', 'Alex Morgan');
  await page.fill('input[name=email]', ADMIN_EMAIL);
  await page.fill('input[name=password]', ADMIN_PASSWORD);
  if (AVATAR) await page.setInputFiles('input[name=file]', AVATAR);
  await callout(page, [
    { selector: 'input[name=name]', n: 1, side: 'tr' },
    { selector: 'input[name=email]', n: 2, side: 'tr' },
    { selector: 'input[name=password]', n: 3, side: 'tr' },
    { selector: 'button[name=add_user]', n: 4, side: 'tr' },
  ]);
  await shot(page, `${g}/04-first-user`);
  await clearCallouts(page);
  await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('button[name=add_user]')]);
  await settle(page, 1000);

  // ---- 05 Company -----------------------------------------------------------------------------------
  await go(page, '/setup/?company');
  await page.fill('input[name=name]', 'Summit Ridge Manufacturing');
  await page.fill('input[name=address]', '1200 Ridge Road');
  await page.fill('input[name=city]', 'Madison');
  await page.fill('input[name=state]', 'WI');
  await page.fill('input[name=zip]', '53703');
  await setSelect(page, 'country', 'United States');
  await page.fill('input[name=phone]', '6085550100');
  await page.fill('input[name=email]', 'it@summitridge.example');
  await page.fill('input[name=website]', 'summitridge.example');
  await callout(page, [
    { selector: 'input[name=name]', n: 1, side: 'tr' },
    { selector: 'select[name=country]', n: 2, side: 'tr' },
    { selector: 'button[name=add_company_settings]', n: 3, side: 'tr' },
  ]);
  await shot(page, `${g}/05-company`, { fullPage: true });
  await clearCallouts(page);
  await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('button[name=add_company_settings]')]);
  await settle(page, 2500);

  // ---- 06 Region and language -------------------------------------------------------------------------
  await go(page, '/setup/?localization');
  await setSelect(page, 'locale', 'en_US');
  await setSelect(page, 'currency_code', 'USD');
  await setSelect(page, 'timezone', 'America/Chicago');
  await callout(page, [
    { selector: 'select[name=locale]', n: 1, side: 'tr' },
    { selector: 'select[name=currency_code]', n: 2, side: 'tr' },
    { selector: 'select[name=timezone]', n: 3, side: 'tr' },
  ]);
  await shot(page, `${g}/06-localization`);
  await clearCallouts(page);
  await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('button[name=add_localization_settings]')]);

  // ---- 07 Privacy and finish --------------------------------------------------------------------------
  await go(page, '/setup/?telemetry');
  await assertClean(page, 'privacy');
  await shot(page, `${g}/07-telemetry`, { fullPage: true });
  await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('button[name=add_telemetry]')]);
  // PHP's opcache can keep serving the old config.php (without the "setup finished" flag) for a couple of
  // seconds, which bounces the very first login request back to /setup - give it a moment.
  await page.waitForTimeout(3500);

  // ---- 08 First visit over plain http -----------------------------------------------------------------
  await go(page, '/login.php');
  console.log('finished at:', page.url());
  await shot(page, `${g}/08-first-sign-in`, { selector: 'body' });

  if (!CONFIG) {
    console.log('WIZ_CONFIG not set: stopping after the HTTPS-only message (pictures 01-10 only)');
    await browser.close();
    return;
  }

  // ---- allow plain http on this throw-away test server, then sign in -----------------------------------
  let cfg = fs.readFileSync(CONFIG, 'utf8');
  if (!/\$config_https_only\s*=\s*FALSE/i.test(cfg)) {
    cfg = cfg.replace(/\$config_https_only\s*=\s*TRUE\s*;/i, '$config_https_only = FALSE;');
    fs.writeFileSync(CONFIG, cfg);
  }
  await page.waitForTimeout(3500); // opcache
  await go(page, '/login.php');
  await page.fill('input[name=email]', ADMIN_EMAIL);
  await page.fill('input[name=password]', ADMIN_PASSWORD);
  await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('button[name=login]')]);
  await settle(page, 1500);
  console.log('signed in, now at:', page.url());

  // ---- 11 Start page of a new install ------------------------------------------------------------------
  await go(page, '/agent/my_dashboard.php');
  await assertClean(page, 'dashboard');
  await shot(page, `${g}/11-first-dashboard`);

  // ---- 13 Settings -> Notifications (the cron switch) ---------------------------------------------------
  await go(page, '/admin/settings_notification.php');
  await assertClean(page, 'notifications');
  const cron = await page.locator('input[name=config_enable_cron]').count();
  if (cron) {
    await callout(page, [{ selector: '#enableCronSwitch', n: 1, side: 'tr' }]);
  }
  await shot(page, `${g}/13-enable-cron`);
  await clearCallouts(page);

  // ---- 14 Maintenance -> Backups ------------------------------------------------------------------------
  await go(page, '/admin/backup.php');
  await assertClean(page, 'backups');
  await shot(page, `${g}/14-backups`);

  await browser.close();
})().catch((e) => { console.error(e); process.exit(1); });
