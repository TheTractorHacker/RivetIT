// Screenshots for the settings reference chapter "Mail, notifications and templates":
//   docs/user-guide/reference/02-mail-and-notifications.md
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/reference-mail.cjs
//   GUIDE_CLEAN=1 ...    (call-out-free copies into images-clean/)
//
// Only opens pages and pop-ups; nothing is saved or sent. The demo has no mail server (UNVERIFIED LIVE).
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

const G = 'reference/mail';
const problems = [];

async function modal(page, url) {
  await page.evaluate((u) => {
    const a = document.createElement('a');
    a.href = '#'; a.className = 'ajax-modal'; a.dataset.modalUrl = u; a.id = '__m';
    document.body.appendChild(a); a.click();
  }, url);
  await page.waitForSelector('.modal.show .modal-content', { timeout: 15000 });
  await settle(page, 600);
}

(async () => {
  const { browser, page } = await launch();
  page.on('pageerror', (e) => problems.push(String(e)));
  await login(page, 'admin');

  const pages = [
    ['01-settings-mail', '/admin/settings_mail.php'],
    ['02-notifications', '/admin/settings_notification.php'],
    ['03-email-templates', '/admin/settings_mail_templates.php'],
    ['04-mailboxes', '/admin/mailbox.php'],
    ['08-mail-domain-routing', '/admin/mail_domain_routing.php'],
    ['06-email-log', '/admin/email_log.php'],
    ['07-mail-queue', '/admin/mail_queue.php'],
  ];
  for (const [name, url] of pages) {
    await goto(page, url);
    const txt = await page.locator('body').innerText();
    if (/Fatal error|Warning:|Parse error|Stack trace/.test(txt)) problems.push(`${url}: PHP error text`);
    await shot(page, `${G}/${name}`, { fullPage: name !== '07-mail-queue' && name !== '06-email-log' });
  }

  // One template opened with its block builder
  await goto(page, '/admin/settings_mail_templates.php');
  await page.click('.mt-card-toggle >> nth=0');
  await settle(page, 900);
  await shot(page, `${G}/03b-email-template-open`, { selector: '.mail-template-card >> nth=0' });

  // Add Mailbox pop-up
  await goto(page, '/admin/mailbox.php');
  await page.setViewportSize({ width: 1440, height: 1500 });
  await modal(page, 'modals/mailbox/mailbox_add.php');
  await shot(page, `${G}/05-mailbox-add`, { selector: '.modal.show .modal-content' });

  await browser.close();
  if (problems.length) { console.error(problems.join('\n')); process.exit(1); }
})();
