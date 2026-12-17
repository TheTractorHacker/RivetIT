// Screenshots for the Managed devices guide pages 50 to 56 (docs/user-guide/50-*.md ... 56-*.md)
//
//   cd /home/user/RivetIT && NODE_PATH=$(npm root -g) node docs/user-guide/tools/capture/endpoints.cjs
//   (DEMO_URL=http://127.0.0.1:PORT points it at another copy of the demo app)
//
// Needs seeds 60 to 64 applied (third-party RMM, built-in agent devices, automation, patching/software/logs/hypervisors, Mesh/RivetPanel/MDM). READ-ONLY: it opens pages and pop-ups, types illustrative values
// into a few forms and closes them again; nothing is saved.
//
// There is no real Comet Backup server or Tactical RMM in the demo, so this script starts a tiny mock
// on 127.0.0.1:18060 (the URL the seed stores for both) for the duration of the run. The mock answers
// the handful of API calls the Backups page and the RMM "live" tabs make with clearly sample data.
// It is stopped again when the script ends.

const http = require('http');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const { launch, login, goto, callout, clearCallouts, settle, OUT } = require('../lib.cjs');

const MOCK_PORT = 18060;
const G = 'endpoints';

// ---------------------------------------------------------------------------------------------
// Mock Comet Backup + Tactical RMM API
// ---------------------------------------------------------------------------------------------
const sha = (algo, s) => crypto.createHash(algo).update(s).digest('hex');
const agentId = (name) => sha('sha1', 'summit-ridge-demo-agent-' + name).slice(0, 40);   // same rule as the seed
const cometDevId = (name) => sha('sha256', 'comet-' + name);
const nowS = () => Math.floor(Date.now() / 1000);
const GB = 1024 ** 3, MB = 1024 ** 2;

// Comet: username -> devices. job = [status, minutes ago, upload bytes, error] or null (no backup yet)
const COMET = {
  'summitridge-exec':    [['LT-EXEC-01', 200, [5000, 190, 1.8 * GB, '']], ['LT-OPS-12', 60 * 24, null]],
  'summitridge-fin':     [['LT-FIN-02', 200, [5000, 300, 2.6 * GB, '']]],
  'summitridge-hr':      [['DT-HR-01', 200, [5000, 26 * 60, 640 * MB, '']]],
  'summitridge-sales':   [['DT-SALES-03', 200, [5000, 74 * 60, 910 * MB, '']], ['MAC-MKT-03', 90, [5000, 240, 3.1 * GB, '']]],
  'summitridge-plant':   [['PC-PLANT-07', 200, [5000, 360, 420 * MB, '']], ['WS-QC-11', 200, [6001, 10, 85 * MB, '']]],
  'summitridge-whse':    [['DT-WHSE-05', 200, [5000, 30 * 60, 510 * MB, '']]],
  'summitridge-eng':     [['LT-ENG-04', 200, [7001, 300, 14.2 * GB, '3 files were skipped because another program had them open']]],
  'summitridge-servers': [['SRV-FILE-01', 200, [7002, 380, 0, 'VSS snapshot failed while reading D:\\Shares (access is denied)']],
                          ['SRV-APP-02', 200, [5000, 120, 22.7 * GB, '']]],
};

function cometUsers() {
  const out = {};
  for (const [user, devs] of Object.entries(COMET)) {
    out[user] = { Username: user, Devices: {} };
    for (const [name, regDays] of devs) {
      out[user].Devices[cometDevId(name)] = { FriendlyName: name, RegistrationTime: nowS() - regDays * 86400, ClientVersion: '24.9.2' };
    }
    // Comet reports tabs (Storage, Devices): protected items owned by each device (one device has none), a destination bucket and a policy
    out[user].Sources = {};
    for (const [name] of devs) if (name !== 'LT-OPS-12') out[user].Sources['src-' + cometDevId(name).slice(0, 8)] = { OwnerDevice: cometDevId(name), PolicySourceID: '' };
    out[user].Destinations = { 'dst-1': { CometBucket: 'bkt-' + user, Statistics: { ClientProvidedSize: { Size: Math.round((2 + devs.length * 3) * GB) } } } };
    out[user].PolicyID = 'pol-standard';
  }
  return out;
}
function cometJobs(user) {
  const jobs = [];
  for (const [name, , job] of COMET[user] || []) {
    if (!job) continue;
    const [status, minAgo, size, err] = job;
    const start = nowS() - minAgo * 60;
    jobs.push({ DeviceID: cometDevId(name), Username: user, Classification: 4001, Status: status, StartTime: start,
                EndTime: status === 6001 ? 0 : start + 420, UploadSize: Math.round(size), TotalSize: Math.round(size), ErrorString: err });
    // an older successful run, so "last job per device" really picks the newest
    jobs.push({ DeviceID: cometDevId(name), Username: user, Classification: 4001, Status: 5000, StartTime: start - 86400, EndTime: start - 86400 + 400,
                UploadSize: 400 * MB, TotalSize: 400 * MB, ErrorString: '' });
  }
  return jobs;
}

// Comet reports tabs: every job of the last 7 days (a handful per device), with GUIDs, so Jobs, Devices and the job page have data
function cometAllJobs() {
  const jobs = [];
  let n = 0;
  for (const user of Object.keys(COMET)) {
    for (const j of cometJobs(user)) { jobs.push({ ...j, GUID: 'job-' + String(++n).padStart(4, '0'), TotalFiles: 18000 + n * 311, TotalDirectories: 2100 + n * 17, ClientVersion: '24.9.2' }); }
    for (const [name, , job] of COMET[user]) {
      if (!job) continue;
      for (let d = 2; d <= 5; d++) jobs.push({ DeviceID: cometDevId(name), Username: user, Classification: 4001, Status: 5000, StartTime: nowS() - d * 86400 - job[1] * 60, EndTime: nowS() - d * 86400 - job[1] * 60 + 380,
        UploadSize: 300 * MB, TotalSize: Math.round(job[2]) || 300 * MB, ErrorString: '', GUID: 'job-' + String(++n).padStart(4, '0'), TotalFiles: 18000 + n * 311, TotalDirectories: 2100 + n * 17, ClientVersion: '24.9.2' });
    }
  }
  return jobs;
}

// Tactical RMM: sample "live" data for the asset page tabs. Known device names get specific data.
const KNOWN_AGENTS = ['LT-EXEC-01', 'LT-FIN-02', 'DT-HR-01', 'DT-SALES-03', 'LT-ENG-04', 'PC-PLANT-07', 'SRV-FILE-01', 'WS-QC-11',
                      'LT-OPS-12', 'SRV-APP-02', 'DT-WHSE-05', 'MAC-MKT-03'];
const nameOfAgent = (id) => KNOWN_AGENTS.find((n) => agentId(n) === id) || null;
function tacticalAgent(id) {
  return { agent_id: id, hostname: nameOfAgent(id) || 'DEMO-HOST', make_model: 'Dell Inc. Latitude 5440',
           cpu_model: ['13th Gen Intel(R) Core(TM) i5-1345U'], total_ram: 16, graphics: 'Intel(R) Iris(R) Xe Graphics',
           local_ips: '10.0.20.12, fe80::5a1c:3ff:fe1a:44', physical_disks: ['KBG50ZNV512G KIOXIA 512.1 GB (Sample NVMe)'],
           disks: [{ device: 'C:', fstype: 'NTFS', total: '475.7 GB', used: '456.8 GB', free: '18.9 GB', percent: 96 },
                   { device: 'D:', fstype: 'NTFS', total: '1.8 TB', used: '0.4 TB', free: '1.4 TB', percent: 22 }] };
}
function tacticalChecks(id) {
  const name = nameOfAgent(id);
  const iso = (m) => new Date(Date.now() - m * 60000).toLocaleString('sv-SE', { timeZone: 'America/Chicago' }).replace(' ', 'T');
  const rows = [
    ['Disk Space Check: Drive C', name === 'LT-FIN-02' ? 'failing' : 'passing', name === 'LT-FIN-02' ? 'Total: 475.7GB, Free: 18.9GB (96% used)' : 'Total: 475.7GB, Free: 210.3GB (56% used)', 3],
    ['Memory Check', 'passing', 'Total: 16GB, Used: 12.6GB (79%)', 2],
    ['CPU Load Check', 'passing', 'Average CPU Load: 18%', 2],
    ['Service Check: Print Spooler (Spooler)', 'passing', 'Status RUNNING', 4],
    ['Ping Check: 10.0.0.1', 'passing', 'Reply from 10.0.0.1: time=1ms', 1],
  ];
  return rows.map(([desc, status, info, m]) => ({ readable_desc: desc, check_type: 'diskspace', check_result: { status, more_info: info, last_run: iso(m) } }));
}
const tacticalPatches = () => [
  { kb: 'KB5043076', title: '2024-09 Cumulative Update for Windows 11 Version 23H2 for x64-based Systems', severity: 'Critical', installed: false, downloaded: true },
  { kb: 'KB5042421', title: '2024-09 Security Update for .NET Framework 3.5 and 4.8.1', severity: 'Important', installed: false, downloaded: false },
  { kb: 'KB890830', title: 'Windows Malicious Software Removal Tool x64 - v5.129', severity: 'Moderate', installed: false, downloaded: false },
  { kb: 'KB5039302', title: '2024-06 Cumulative Update for Windows 11 Version 23H2', severity: 'Critical', installed: true, downloaded: true },
];

function startMock() {
  const server = http.createServer((req, res) => {
    let body = '';
    req.on('data', (c) => (body += c));
    req.on('end', () => {
      const json = (o, code = 200) => { res.writeHead(code, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(o)); };
      const url = req.url.split('?')[0];
      const form = new URLSearchParams(body);
      let m;
      // ---- Comet Backup Server ----
      if (url === '/api/v1/admin/meta/version') return json({ Version: '24.9.1' });
      if (url === '/api/v1/admin/list-users-full') return json(cometUsers());
      if (url === '/api/v1/admin/get-jobs-for-user') return json(cometJobs(form.get('TargetUser')));
      if (url === '/api/v1/admin/get-jobs-recent') return json([]);
      if (url === '/api/v1/admin/get-jobs-for-date-range') { const a = +form.get('Start'), b = +form.get('End'); return json(cometAllJobs().filter((j) => j.StartTime >= a && j.StartTime <= b)); }
      if (url === '/api/v1/admin/get-job-properties') return json(cometAllJobs().find((j) => j.GUID === form.get('JobID')) || {});
      if (url === '/api/v1/admin/get-job-log-entries') return json([
        { Time: nowS() - 3600, Severity: 'I', Message: 'Starting backup of the protected items' },
        { Time: nowS() - 3500, Severity: 'W', Message: 'Skipped C:\\Users\\Public\\pagefile.sys (in use by another program)' },
        { Time: nowS() - 3300, Severity: 'E', Message: 'Could not read D:\\Shares (access is denied)' },
        { Time: nowS() - 3200, Severity: 'I', Message: 'Backup finished' }]);
      if (url === '/api/v1/admin/storage/list-buckets') { const o = {}; Object.keys(COMET).forEach((u, i) => { o['bkt-' + u] = { OrganizationID: '', Size: { Size: Math.round((12 + i * 7) * GB) }, CreateTime: nowS() - 200 * 86400 }; }); return json(o); }
      if (url === '/api/v1/admin/storage/free-space') return json({ Unlimited: false, UsedPercent: 62, AvailableBytes: 1.4 * 1024 * GB });
      if (url === '/api/v1/admin/squota/list-all') return json({ Entries: { 'q-1': { Description: 'Shared quota: Summit Ridge', OrganizationID: '', LimitBytes: 4 * 1024 * GB } } });
      if (url === '/api/v1/admin/dispatcher/list-active') return json(Object.entries(cometUsers()).flatMap(([u, v]) => Object.keys(v.Devices).filter((id) => id !== cometDevId('LT-OPS-12') && id !== cometDevId('DT-WHSE-05')).map((id) => ({ Username: u, DeviceID: id, ReportedVersion: '24.9.2', ReportedPlatform: 'windows', ConnectionTime: nowS() - 7200 }))));
      if (url === '/api/v1/admin/policies/list') return json({ 'pol-standard': 'Standard workstation' });
      if (url === '/api/v1/admin/constellation/status') return json({ DeletionEnabled: false, Targets: ['t1', 't2'], TargetNames: ['Bucket group A', 'Bucket group B'], Stats: { LastCheckStart: nowS() - 86400, TotalChecksStarted: 14, TotalBucketsDeleted: 0, ChecksCurrentlyActive: 0 } });
      if (url === '/api/v1/admin/constellation/last-report') return json({ CheckStarted: nowS() - 86400, CheckCompleted: nowS() - 86400 + 5400, Usage: { a: 1, b: 2 } });
      if (url === '/api/v1/admin/account/session-start') return json({ SessionKey: 'demo-session-key' });
      // ---- Tactical RMM ----
      if (url === '/agents/') return json(KNOWN_AGENTS.map(agentId).map(tacticalAgent));
      if ((m = url.match(/^\/agents\/([^/]+)\/checks\/$/))) return json(tacticalChecks(m[1]));
      if ((m = url.match(/^\/agents\/([^/]+)\/$/))) return json(tacticalAgent(m[1]));
      if ((m = url.match(/^\/winupdate\/([^/]+)\/$/))) return json(tacticalPatches());
      if ((m = url.match(/^\/software\/([^/]+)\/$/))) return json({ software: [{ name: '7-Zip 23.01 (x64)', version: '23.01', publisher: 'Igor Pavlov' }, { name: 'Microsoft 365 Apps for enterprise', version: '16.0.17726', publisher: 'Microsoft Corporation' }] });
      if ((m = url.match(/^\/services\/([^/]+)\/$/))) return json([{ name: 'Spooler', display_name: 'Print Spooler', status: 'running', start_type: 'Automatic' }]);
      if (url === '/alerts/') return json([]);
      json({ detail: 'Not found' }, 404);
    });
  });
  return new Promise((resolve, reject) => {
    server.once('error', (e) => reject(new Error(`Cannot start the mock on port ${MOCK_PORT}: ${e.message}`)));
    server.listen(MOCK_PORT, '127.0.0.1', () => resolve(server));
  });
}

// ---------------------------------------------------------------------------------------------
// helpers
// ---------------------------------------------------------------------------------------------
const file = (rel) => path.join(OUT, G, rel + '.png');
const ONLY = (process.env.ONLY || '').split(',').filter(Boolean);
const failures = [];
async function clean(page, label) {
  const html = await page.content();
  if (/Fatal error|Parse error|<b>Warning<\/b>|<b>Notice<\/b>|Uncaught |mysqli_sql_exception|Stack trace|Could not reach Comet|undefined index|Undefined (variable|array)/.test(html)) {
    throw new Error(`Error text on page: ${label}`);
  }
}
async function snap(page, rel, { selector = null, fullPage = false, clip = null, tall = false } = {}) {
  fs.mkdirSync(path.dirname(file(rel)), { recursive: true });
  await page.mouse.move(2, 2);
  await settle(page, 500);
  if (tall || (fullPage && !clip && !selector)) {
    // tall: resize the window to the page's own height (as lib.shot does) so the fixed sidebar is not cut off in a long picture
    const vp = page.viewportSize();
    const h = await page.evaluate(() => Math.max(document.documentElement.scrollHeight, document.body ? document.body.scrollHeight : 0));
    const target = Math.min(Math.max(h, vp.height), 4200);
    if (target > vp.height) { await page.setViewportSize({ width: vp.width, height: target }); await settle(page, 350); }
    await page.screenshot({ path: file(rel), clip: clip || undefined });
    if (target > vp.height) { await page.setViewportSize(vp); await settle(page, 150); }
  } else if (selector) await page.locator(selector).first().screenshot({ path: file(rel) });
  else await page.screenshot({ path: file(rel), fullPage: fullPage || !!clip, clip: clip || undefined });
  console.log('saved', path.relative(path.resolve(__dirname, '..', '..', '..'), file(rel)));
}
/** Run one picture; a failure is reported at the end instead of stopping the run. ONLY=50,51 limits to those pages. */
async function step(name, fn) {
  if (ONLY.length && !ONLY.some((o) => name.startsWith(o))) return;
  try { await fn(); } catch (e) { failures.push(`${name}: ${e.message.split('\n')[0]}`); console.error('FAILED', name, e.message.split('\n')[0]); }
}
/** Call-outs by CSS selector or by visible text: {css} or {t:'Add device', tag:'a,button', nth:0}. Numbers match the explanation in the page. */
async function co(page, items) {
  const resolved = [];
  for (const it of items) {
    const sel = await page.evaluate(({ t, tag, nth, n, exact, css }) => {
      let vis;
      if (css) {
        vis = [...document.querySelectorAll(css)].filter((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0; });
      } else {
        const cands = [...document.querySelectorAll(tag || 'a,button,h1,h2,h3,h4,h5,h6,label,th,summary,.nav-link,.badge,.btn,div,span,p,td')];
        const norm = (el) => el.textContent.replace(/\s+/g, ' ').trim();
        const hits = cands.filter((el) => { const r = el.getBoundingClientRect(); const x = norm(el); return r.width > 0 && r.height > 0 && (exact ? x === t : x.toLowerCase().includes(t.toLowerCase())); });
        vis = hits.filter((el) => !hits.some((o) => o !== el && el.contains(o)));   // keep the deepest match
      }
      const el = vis[nth || 0];
      if (!el) return null;
      el.setAttribute('data-ugn', String(n));
      return `[data-ugn="${n}"]`;
    }, { t: it.t, tag: it.tag, nth: it.nth, n: it.n, exact: it.exact, css: it.css });
    if (!sel) throw new Error(`call-out ${it.n}: nothing matches ${it.t || it.css}`);
    resolved.push({ selector: sel, n: it.n, side: it.side });
  }
  await callout(page, resolved);
}
async function expandNav(page) {
  await page.evaluate(() => {
    document.querySelectorAll('.sidebar a, .main-sidebar a, nav a').forEach((a) => { const t = a.textContent.trim(); if (['Devices', 'Automation', 'Patching & software', 'Settings & logs', 'Overview'].includes(t) && a.getAttribute('aria-expanded') === 'false') a.click(); });
  });
  await page.waitForTimeout(400);
}
async function openTab(page, id) {
  await page.click(`#ea-tab-${id}`);
  await page.waitForTimeout(500);
}
async function closeModal(page) {
  await page.keyboard.press('Escape');
  await page.waitForSelector('.modal.show', { state: 'detached', timeout: 5000 }).catch(() => {});
  await page.waitForTimeout(300);
}
async function deviceUrl(page, hostname) {
  await goto(page, '/agent/rmm_fleet.php');
  const l = page.locator(`a:text-is("${hostname}")`).first();
  const href = await l.getAttribute('href');
  return href;
}

/** The agent devices in the demo are seeded with a check-in "a few seconds ago"; an agent is Offline after 15 minutes, so a run that starts later would show every PC offline.
 *  Put the heartbeat of the PCs that are meant to be online back to "now" (the offline and stale examples are left alone). Needs the mysql client; skipped quietly without it. */
function refreshHeartbeats() {
  try {
    const { execSync } = require('child_process');
    const db = process.env.DEMO_DB || 'rivetit_demo';
    const mysql = process.env.MYSQL_ROOT || 'mysql -u root';
    execSync(`${mysql} ${db} -e "UPDATE endpoint_agent_devices SET last_checkin_at = UTC_TIMESTAMP() - INTERVAL 25 SECOND, last_collected_at = UTC_TIMESTAMP() - INTERVAL 25 SECOND WHERE kind = 'agent' AND last_checkin_at IS NOT NULL AND hostname NOT IN ('DT-SALES-34','DT-WHSE-38'); DELETE FROM rmm_cache"`, { stdio: 'ignore' });
  } catch (e) { console.error('heartbeat refresh skipped:', e.message.split('\n')[0]); }
}
const VIEWPORT = { x: 0, y: 0, width: 1440, height: 900 };

// ---------------------------------------------------------------------------------------------
(async () => {
  // The mock only serves the Comet and Tactical pages of 54 to 56; the pictures of 50 to 53 do not need it, and another run may already hold the port.
  const mock = await startMock().catch((e) => { console.error('mock not started (' + e.message + '): pages that need Comet or Tactical RMM data will show less'); return null; });
  const { browser, page } = await launch({ height: Number(process.env.GUIDE_HEIGHT) || 900 });
  try {
    await login(page, 'admin');
    refreshHeartbeats();

    // ================= 50 Managed devices overview and alerts =================
    await step('50-01', async () => {
      await goto(page, '/agent/rmm_dashboard.php');
      await expandNav(page);
      await page.evaluate(() => document.querySelectorAll('details.nav-subgroup').forEach((d) => { d.open = true; }));   // every group open for the picture
      await page.waitForTimeout(300);
      await co(page, [{ t: 'Managed devices', tag: 'a', n: 1, side: 'tr' }, { t: 'RMM Dashboard', n: 2, side: 'tr' }, { t: 'Agent Fleet', n: 3, side: 'tr' }, { t: 'Add device', n: 4, side: 'tr' }]);
      await snap(page, '50-01-sidebar', { tall: true, clip: { x: 0, y: 412, width: 262, height: 1162 } });
    });
    await step('50-02', async () => {
      await goto(page, '/agent/rmm_dashboard.php');
      await clean(page, 'rmm dashboard');
      await co(page, [{ t: 'Create installer', tag: 'a,button', n: 1, side: 'bl' }, { t: 'Online', tag: 'span,div,p', exact: true, n: 2, side: 'tr' }, { t: 'New Alerts', tag: 'span,div,p', exact: true, n: 3, side: 'tr' }, { t: 'Fleet Health', tag: 'h3,h4,h5,span,div', n: 4, side: 'tr' }, { t: 'Patch Compliance', tag: 'h3,h4,h5,span,div', n: 5, side: 'tr' }]);
      await snap(page, '50-02-rmm-dashboard');
    });
    await step('50-03', async () => {
      await goto(page, '/agent/rmm_dashboard.php');
      await snap(page, '50-03-rmm-dashboard-full', { fullPage: true });
    });
    await step('50-04', async () => {
      await goto(page, '/agent/alerts.php');
      await clean(page, 'alerts');
      await co(page, [{ t: 'New alerts', exact: true, n: 1, side: 'tr' }, { t: 'Source', tag: 'label', n: 2, side: 'tr' }, { t: 'State', tag: 'label', n: 3, side: 'tr' }, { t: 'View', tag: 'label', n: 4, side: 'tr' }, { t: 'Ticket', tag: 'a,button', n: 5, side: 'tl' }, { t: 'Apply', tag: 'button', n: 6, side: 'tr' }]);
      await snap(page, '50-04-alert-centre');
    });
    await step('50-05', async () => {
      await goto(page, '/agent/alerts.php?view=device');
      await snap(page, '50-05-alerts-grouped');
    });
    await step('50-06', async () => {
      await goto(page, '/agent/rmm_maintenance.php');
      await clean(page, 'maintenance');
      await co(page, [{ t: 'New window', tag: 'a,button', n: 1, side: 'bl' }, { t: 'Mode', tag: 'th', n: 2, side: 'tr' }, { t: 'Edit', tag: 'a,button', n: 3, side: 'tl' }]);
      await snap(page, '50-06-maintenance-windows');
    });
    await step('50-07', async () => {
      await goto(page, '/agent/rmm_maintenance.php');
      await page.locator('a:has-text("New window"), button:has-text("New window")').first().click();
      await page.waitForTimeout(1200);
      if (await page.locator('.modal.show').count()) { await snap(page, '50-07-new-maintenance-window', { selector: '.modal.show .modal-content' }); await closeModal(page); }
      else await snap(page, '50-07-new-maintenance-window', { fullPage: true });
    });
    await step('50-08', async () => {
      await goto(page, '/agent/rmm_escalations.php');
      await clean(page, 'escalations');
      await co(page, [{ t: 'New policy', n: 1, side: 'bl' }, { t: 'Fallback contact', tag: 'h5,h4,h3,div', n: 2, side: 'tr' }]);
      await snap(page, '50-08-escalation-policies');
    });

    // ================= 51 Endpoint agent: installing and fleet =================
    await step('51-01', async () => {
      await goto(page, '/agent/rmm_add_device.php');
      await clean(page, 'add device');
      await co(page, [{ t: 'Department', tag: 'label', n: 1, side: 'tr' }, { t: 'Update ring', tag: 'label', n: 2, side: 'tr' }, { t: 'Device type', tag: 'label', n: 3, side: 'tr' }, { t: 'Windows x64', n: 4, side: 'tr' }]);
      await snap(page, '51-01-add-device');
    });
    await step('51-02', async () => {
      await goto(page, '/agent/rmm_add_device.php');
      await page.selectOption('select >> nth=0', { label: 'Production' }).catch(() => {});
      await page.waitForTimeout(500);
      await page.locator('summary:has-text("Advanced")').first().click().catch(() => {});
      await page.waitForTimeout(300);
      await snap(page, '51-02-add-device-advanced', { fullPage: true });
    });
    await step('51-03', async () => {
      await goto(page, '/agent/rmm_add_device.php');
      await page.locator('text=Linux x64').first().click();
      await page.selectOption('select >> nth=0', { label: 'Engineering' }).catch(() => {});
      await page.waitForTimeout(500);
      await snap(page, '51-03-add-device-linux', { fullPage: true });
    });
    await step('51-04', async () => {
      await goto(page, '/agent/rmm_fleet.php');
      await clean(page, 'fleet');
      await co(page, [{ t: 'Online', tag: 'div,span', n: 1, side: 'tr' }, { t: 'Need approval', tag: 'div,span', n: 2, side: 'tr' }, { t: 'Fleet health', tag: 'h5,h4,h3,div', n: 3, side: 'tr' }, { t: 'Devices needing approval', tag: 'h5,h4,h3,div', n: 4, side: 'tr' }]);
      await snap(page, '51-04-agent-fleet');
    });
    await step('51-05', async () => {
      await goto(page, '/agent/rmm_fleet.php');
      await snap(page, '51-05-agent-fleet-devices', { fullPage: true });
    });
    await step('51-06', async () => {
      await goto(page, '/admin/settings_endpoint_agent.php');
      await openTab(page, 'overview');
      await page.locator('h4:has-text("Waiting for approval")').first().scrollIntoViewIfNeeded();
      await co(page, [{ t: 'Waiting for approval', tag: 'h4', n: 1, side: 'tr' }]);
      await snap(page, '51-06-approval-queue', { selector: '.card:has(h4:has-text("Waiting for approval"))' });
    });
    await step('51-07', async () => {
      await goto(page, await deviceUrl(page, 'LT-FIN-32'));
      await clean(page, 'device page');
      await co(page, [{ t: 'Reboot pending', tag: 'span,div,.badge', n: 1, side: 'tr' }, { t: 'Run script', n: 2, side: 'tl' }, { t: 'Reboot', tag: 'a,button', exact: true, n: 3, side: 'tl' }, { t: 'Map Mesh node', n: 4, side: 'tl' }, { t: 'Overview', tag: 'a,button', exact: true, n: 5, side: 'tl' }]);
      await snap(page, '51-07-device-page');
    });
    await step('51-08', async () => {
      await goto(page, await deviceUrl(page, 'LT-FIN-32'));
      await page.waitForTimeout(800);
      await snap(page, '51-08-device-live-health', { fullPage: true });
    });
    for (const [n, tab, slug] of [['09', 'Software', 'software'], ['10', 'Jobs', 'jobs'], ['11', 'Policy and fields', 'policy-fields'], ['12', 'Alerting', 'alerting']]) {
      await step('51-' + n, async () => {
        await goto(page, await deviceUrl(page, 'LT-FIN-32'));
        await page.locator(`a:text-is("${tab}"), button:text-is("${tab}")`).first().click();
        await page.waitForTimeout(900);
        await snap(page, `51-${n}-device-${slug}`, { fullPage: true });
      });
    }
    await step('51-13', async () => {
      await goto(page, '/admin/settings_endpoint_agent.php');
      await openTab(page, 'security');
      await page.locator('h4:has-text("Enrollment tokens")').first().scrollIntoViewIfNeeded();
      await snap(page, '51-13-enrollment-tokens', { selector: '.card:has(h4:has-text("Enrollment tokens"))' });
    });

    // --- new in the 26.10.91 beta: Device groups, Device approvals, the Run as selector
    await step('51-14', async () => {
      await goto(page, '/agent/rmm_groups.php');
      await clean(page, 'device groups');
      await co(page, [{ t: 'Create group', tag: 'button', n: 1, side: 'tr' }, { t: 'Open', tag: 'a', exact: true, n: 2, side: 'tl' }]);
      await snap(page, '51-14-device-groups', { tall: true });
    });
    await step('51-15', async () => {
      await goto(page, '/agent/rmm_groups.php');
      const href = await page.locator('a:text-is("Shop floor PCs")').first().getAttribute('href');
      await goto(page, href + '&q=LT-');
      await clean(page, 'device group detail');
      await snap(page, '51-15-device-group-members', { tall: true });
    });
    await step('51-16', async () => {
      await goto(page, '/agent/rmm_device_approvals.php');
      await clean(page, 'device approvals');
      await snap(page, '51-16-device-approvals', { tall: true });
    });
    await step('51-17', async () => {
      await goto(page, await deviceUrl(page, 'DT-HR-33'));
      await page.locator('a:text-is("Jobs"), button:text-is("Jobs")').first().click();
      await page.waitForTimeout(900);
      await page.locator('summary:has-text("What the contexts mean")').first().click();
      await page.waitForTimeout(300);
      await snap(page, '51-17-device-run-as', { tall: true });
    });

    // --- RivetIT beta after 26.10.91: the Agent update line with Push button (needs RivetCore rc.83) and the failed-update note on Administration > Devices.
    // Both need a device that skipped an agent version after a failed update (the demo seed does not leave one: set update_state_json of DT-SALES-34 to
    // {"failed_versions":["1.4.0"],"last":{"detail":"checksum mismatch after download"}} and its agent_version to 1.3.2 before this runs, and put it back afterwards).
    await step('51-19', async () => {
      await goto(page, await deviceUrl(page, 'DT-SALES-34'));
      await page.waitForSelector('#rmm-update-line:not([hidden])', { timeout: 10000 });
      await clean(page, 'device page agent update line');
      await co(page, [{ css: '#rmm-update-line', n: 1, side: 'tl' }, { t: 'Push 1.4.0 now', tag: 'button', n: 2, side: 'tr' }]);
      await page.locator('#rmm-update-line').scrollIntoViewIfNeeded();
      await snap(page, '51-19-device-agent-update');
    });
    await step('51-20', async () => {
      await goto(page, '/admin/settings_endpoint_agent.php');
      await openTab(page, 'overview');
      await page.locator('#devices').scrollIntoViewIfNeeded();
      await co(page, [{ t: 'Update to 1.4.0 failed', tag: 'div', n: 1, side: 'tr' }, { t: 'Clear failed updates', tag: 'button', n: 2, side: 'tl' }]);
      await snap(page, '51-20-fleet-failed-update', { selector: '#devices' });
    });

    // ================= 52 Policies, scripts, schedules and checks =================
    await step('52-01', async () => {
      await goto(page, '/agent/rmm_policies.php');
      await clean(page, 'policies');
      await co(page, [{ t: 'New policy', tag: 'a,button', n: 1, side: 'bl' }, { t: 'Reaches', tag: 'th', n: 2, side: 'tr' }, { t: 'Edit', tag: 'a,button', n: 3, side: 'tl' }, { t: 'Turn on', tag: 'a,button', n: 4, side: 'tl' }]);
      await snap(page, '52-01-policies');
    });
    // 52-02 / 52-14 / 52-15: one policy page (summary card, grouped settings with Inherited / Set badges, two-step Assign panel, Explain a device)
    const openPolicy = async () => {
      await goto(page, '/agent/rmm_policies.php');
      await page.locator('a:has-text("Production floor: quiet hours")').first().click();
      await page.waitForSelector('#pol-summary, #pol-assignments', { timeout: 8000 }).catch(() => {});
      await page.waitForTimeout(1200);
    };
    await step('52-02', async () => {
      await openPolicy();
      await clean(page, 'policy page');
      await co(page, [{ t: 'What this policy does', tag: 'h3,h4,h5,h6,div,span', exact: true, n: 1, side: 'tr' }, { t: 'Reporting schedule', tag: 'legend', n: 2, side: 'tr' }, { t: 'Set by this policy', tag: 'span', nth: 0, n: 3, side: 'tr' },
        { t: 'Inherited', tag: 'span', nth: 0, n: 4, side: 'tr' }, { t: 'Assign this policy', tag: 'h6', n: 5, side: 'tr' }, { t: 'Explain a device', tag: 'h3,h4,h5,h6,div,span', exact: true, n: 6, side: 'tr' }]);
      await snap(page, '52-02-policy-detail', { fullPage: true });
    });
    await step('52-14', async () => {
      await openPolicy();
      await page.locator('label[for=as_type_tag]').click();
      await page.waitForSelector('#as_sel option', { timeout: 8000 });
      await page.fill('#as_q', 'd');
      await page.waitForTimeout(900);
      await page.locator('#as_sel option').first().click();
      await page.locator('#as_sel').scrollIntoViewIfNeeded();
      await clean(page, 'assign panel');
      await co(page, [{ t: '1. Choose what it applies to', tag: 'span', n: 1, side: 'tr' }, { t: '2. Choose which one', tag: 'label', n: 2, side: 'tr' }, { css: '#as_priority', n: 3, side: 'tr' }, { css: '#as_enforce', n: 4, side: 'tr' }, { t: 'Assign', tag: 'button', exact: true, n: 5, side: 'tr' }]);
      await page.evaluate(() => window.scrollTo(0, 0));
      const box = await page.locator('#pol-assignments').boundingBox();
      await snap(page, '52-14-policy-assign', { fullPage: true, clip: { x: box.x - 8, y: box.y - 8 + (await page.evaluate(() => window.scrollY)), width: box.width + 16, height: box.height + 16 } });
    });
    await step('52-15', async () => {
      await openPolicy();
      await page.fill('#explain_q', 'WS-PROD-37');
      await page.waitForSelector('#explain_sel option', { timeout: 8000 });
      await page.waitForTimeout(500);
      await page.locator('#explain_sel option').first().click();
      await Promise.all([page.waitForLoadState('domcontentloaded'), page.locator('button:has-text("Show its effective policy")').click()]);
      await page.waitForTimeout(1200);
      await clean(page, 'explain a device');
      await co(page, [{ t: 'Show its effective policy', tag: 'button', n: 1, side: 'tr' }]);
      const box = await page.locator('#pol-explain-card').boundingBox();
      const sy = await page.evaluate(() => window.scrollY);
      await snap(page, '52-15-policy-explain', { fullPage: true, clip: { x: box.x - 8, y: box.y + sy - 8, width: box.width + 16, height: Math.min(box.height, 620) + 16 } });
    });
    await step('52-03', async () => {
      await goto(page, '/agent/rmm_script_library.php');
      await clean(page, 'script library');
      await co(page, [{ t: 'Starter pack', tag: 'a,button', n: 1, side: 'bl' }, { t: 'New script', tag: 'a,button', n: 2, side: 'bl' }, { t: 'Synced from', tag: 'a,button', n: 3, side: 'br' }, { t: 'Run', tag: 'a,button', exact: true, n: 4, side: 'tl' }, { t: 'Filter', tag: 'button', n: 5, side: 'tr' }]);
      await snap(page, '52-03-script-library');
    });
    await step('52-04', async () => {
      await goto(page, '/agent/rmm_script_library.php');
      await page.fill('input[name=q], input[placeholder*="Name or description"]', 'Rotate local admin');
      await page.locator('button:has-text("Filter")').first().click();
      await page.waitForTimeout(1500);
      await page.locator('a:text-is("Edit"), button:text-is("Edit")').first().click();
      await page.waitForTimeout(1500);
      await clean(page, 'script editor');
      await snap(page, '52-04-script-detail', { fullPage: true });
    });
    await step('52-05', async () => {
      await goto(page, '/agent/rmm_starter_pack.php');
      await clean(page, 'starter pack');
      await snap(page, '52-05-starter-pack');
    });
    await step('52-06', async () => {
      await goto(page, '/agent/rmm_schedules.php');
      await clean(page, 'schedules');
      await co(page, [{ t: 'New schedule', tag: 'a,button', n: 1, side: 'bl' }, { t: 'Waiting for approval', tag: 'span,div,a', n: 2, side: 'tr' }, { t: 'Pause', tag: 'a,button', n: 3, side: 'tl' }]);
      await snap(page, '52-06-schedules');
    });
    await step('52-07', async () => {
      await goto(page, '/agent/rmm_approvals.php');
      await clean(page, 'approvals');
      await page.locator('summary:has-text("Details and decision")').first().click().catch(() => {});
      await page.waitForTimeout(400);
      await co(page, [{ t: 'State', tag: 'label', n: 1, side: 'tr' }, { t: 'Waiting for approval', tag: 'span,div', n: 2, side: 'tr' }]);
      await snap(page, '52-07-approvals');
    });
    await step('52-08', async () => {
      await goto(page, '/admin/settings_endpoint_agent.php');
      await openTab(page, 'checks');
      await co(page, [{ t: 'Recommended', tag: 'button,a,label', n: 1, side: 'tr' }, { t: 'Low disk space', tag: 'h5,h6,div,label', n: 2, side: 'tr' }, { t: 'Important services stopped', tag: 'h5,h6,div,label', n: 3, side: 'tr' }, { t: 'How often to check', tag: 'h5,h6,div,label', n: 4, side: 'tr' }, { t: 'Save settings', tag: 'button', n: 5, side: 'tr' }]);
      await snap(page, '52-08-check-options', { fullPage: true });
    });
    await step('52-09', async () => {
      await goto(page, '/agent/rmm_fields.php');
      await clean(page, 'fields');
      await snap(page, '52-09-custom-fields');
    });
    await step('52-10', async () => {
      await goto(page, '/agent/rmm_checks.php');
      await clean(page, 'check policies (third party)');
      await snap(page, '52-10-check-policies-legacy');
    });

    // 52-11 / 51-18 / 52-12 share one short, real suspension of a quiet device (DT-WHSE-38), set and lifted again through the pages themselves, so the
    // Suspensions list, the device banner and the audit trail show real rows. The suspension is always lifted again in the finally block.
    await step('52-11', async () => {
      const suspend = async (reason) => {
        await goto(page, '/agent/rmm_exec_control.php');
        await page.evaluate(() => {
          const t = document.getElementById('sus_type'); t.value = 'device'; t.dispatchEvent(new Event('change', { bubbles: true }));
          const d = document.getElementById('sus_id_device');
          const o = [...d.options].find((x) => x.textContent.trim() === 'DT-WHSE-38'); d.value = o.value; d.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await page.fill('#sus_reason', reason);
        await page.locator('button:has-text("Suspend execution")').first().click();
        await page.waitForSelector('.modal.show', { timeout: 5000 });
        await page.locator('.modal.show button:has-text("Suspend")').last().click();
        await page.waitForLoadState('domcontentloaded');
        await page.waitForTimeout(1000);
      };
      const resume = async (reason) => {
        await goto(page, '/agent/rmm_exec_control.php');
        await page.fill('input[name=reason][id^=res_]', reason);
        await page.locator('button:has-text("Resume")').first().click();
        await page.waitForLoadState('domcontentloaded');
        await page.waitForTimeout(1000);
      };
      // A first, short suspension that is lifted again, so the Suspensions list also shows a lifted row.
      await suspend('Paused while a failing patch script is checked');
      await resume('Script fixed and signed again; scripts may run again');
      await suspend('Paused while the account-rotation script is reviewed');
      await page.waitForTimeout(6000);   // let the "suspended" toast fade out of the picture
      try {
        await clean(page, 'execution control');
        await co(page, [{ t: 'Suspensions', tag: 'h3,h4,h5,h6,div,span', exact: true, n: 1, side: 'tr' }, { t: 'Suspend script execution', tag: 'h3,h4,h5,h6,div,span', exact: true, n: 2, side: 'tr' }, { t: 'Execution policy (instance default)', tag: 'h3,h4,h5,h6,div,span', exact: true, n: 3, side: 'tr' }]);
        await snap(page, '52-11-execution-control', { tall: true });
        await goto(page, await deviceUrl(page, 'DT-WHSE-38'));
        await page.locator('a:text-is("Jobs"), button:text-is("Jobs")').first().click();
        await page.waitForTimeout(900);
        await snap(page, '51-18-device-suspended', { tall: true });
      } finally {
        await resume('Cause found and fixed; scripts may run again');
      }
    });
    await step('52-12', async () => {
      await goto(page, '/agent/rmm_exec_audit.php');
      await clean(page, 'execution audit');
      await snap(page, '52-12-execution-audit', { tall: true });
    });
    await step('52-13', async () => {
      await goto(page, '/agent/rmm_schedules.php');
      await page.locator('a:has-text("New schedule"), button:has-text("New schedule")').first().click();
      await page.waitForTimeout(1200);
      await clean(page, 'new schedule');
      await snap(page, '52-13-new-schedule', { tall: true });
    });

    // ================= 53 Patching, software, logs, hypervisors =================
    for (const [n, url, slug] of [['01', '/agent/rmm_patches.php', 'patch-compliance'], ['02', '/agent/rmm_patch_updates.php', 'patch-approvals'], ['03', '/agent/rmm_patch_policies.php', 'patch-policies'],
      ['04', '/agent/rmm_software.php', 'software-catalog'], ['05', '/agent/rmm_software_assignments.php', 'software-assignments'], ['06', '/agent/rmm_software_report.php', 'software-report'],
      ['07', '/agent/rmm_logs.php', 'logs'], ['08', '/agent/rmm_log_rules.php', 'log-rules'], ['09', '/agent/rmm_hypervisors.php', 'hypervisors']]) {
      await step('53-' + n, async () => {
        await goto(page, url);
        await clean(page, slug);
        const marks = { '01': [{ t: 'Department', tag: 'label', n: 1, side: 'tr' }, { t: 'Group by', tag: 'label', n: 2, side: 'tr' }, { t: 'Overdue after', tag: 'label', n: 3, side: 'tr' }, { t: 'Not compliant', tag: 'span,div,p', n: 4, side: 'tr' }],
          '03': [{ t: 'New policy', tag: 'a,button', n: 1, side: 'bl' }, { t: 'Rings', exact: true, n: 2, side: 'tr' }],
          '04': [{ t: 'New package', tag: 'a,button', n: 1, side: 'bl' }, { t: 'Allowed installer hosts', exact: true, n: 2, side: 'tr' }, { t: 'Hosted installer files', exact: true, n: 3, side: 'tr' }],
          '07': [{ t: 'Device', tag: 'label', n: 1, side: 'tr' }, { t: 'Time range', tag: 'label', n: 2, side: 'tr' }] };
        if (marks[n]) await co(page, marks[n]);
        await snap(page, `53-${n}-${slug}`, { fullPage: n === '03' || n === '04' });
      });
    }

    await step('53-10', async () => {
      await goto(page, '/agent/rmm_hypervisors.php');
      await page.locator('a:has-text("PVE-HOST-01")').first().click();
      await page.waitForTimeout(1500);
      await clean(page, 'hypervisor host');
      await snap(page, '53-10-hypervisor-host', { fullPage: true });
    });
    await step('53-11', async () => {
      await goto(page, '/agent/rmm_linux_fleet.php');
      await clean(page, 'linux fleet');
      await co(page, [{ t: 'Group', tag: 'label', n: 1, side: 'tr' }, { t: 'Servers', tag: 'div,span', exact: true, n: 2, side: 'tr' }, { t: 'healthy', tag: 'span', n: 3, side: 'tr' }, { t: 'PostgreSQL', tag: 'th', n: 4, side: 'tr' }]);
      await snap(page, '53-11-linux-fleet', { tall: true });
    });
    // ================= 54 Remote access =================
    await step('54-01', async () => {
      await goto(page, '/admin/settings_mesh_wizard.php');
      await clean(page, 'mesh wizard');
      await snap(page, '54-01-mesh-wizard', { fullPage: true });
    });
    await step('54-02', async () => {
      await goto(page, '/admin/settings_endpoint_agent.php');
      await openTab(page, 'remote');
      await snap(page, '54-02-admin-remote-tab', { fullPage: true });
    });
    await step('54-03', async () => {
      await goto(page, await deviceUrl(page, 'LT-ENG-31'));
      await page.locator('a:text-is("Remote"), button:text-is("Remote")').first().click();
      await page.waitForTimeout(900);
      await snap(page, '54-03-device-remote-tab', { fullPage: true });
    });
    await step('54-04', async () => {
      const cid = await (async () => { await goto(page, '/agent/clients.php'); const h = await page.locator('a:has-text("Production")').first().getAttribute('href'); return new URL(h, 'http://x').searchParams.get('client_id'); })();
      await goto(page, `/agent/panel_deploy.php?client_id=${cid}`);
      await clean(page, 'rivetpanel');
      await snap(page, '54-04-rivetpanel', { fullPage: true });
    });

    // ================= 55 Intune, MDM, UniFi, backups, third-party RMM =================
    await step('55-01', async () => {
      await goto(page, '/agent/rmm_assets.php');
      await clean(page, 'rmm assets');
      await snap(page, '55-01-rmm-assets');
    });
    await step('55-02', async () => {
      await goto(page, '/admin/settings_integrations.php?tab=rmm');
      await clean(page, 'settings rmm');
      await snap(page, '55-02-settings-rmm', { fullPage: true });
    });
    await step('55-03', async () => {
      await goto(page, '/agent/intune_devices.php');
      await clean(page, 'intune');
      await snap(page, '55-03-intune-devices');
    });
    await step('55-04', async () => {
      await goto(page, '/admin/settings_integrations.php?tab=devicesync');
      await clean(page, 'device sync');
      await snap(page, '55-04-device-sync-settings', { fullPage: true });
    });
    await step('55-05', async () => {
      await goto(page, '/agent/mdm_devices.php');
      await clean(page, 'mdm');
      await snap(page, '55-05-mdm-devices', { fullPage: true });
    });
    await step('55-05b', async () => {
      await goto(page, '/agent/mdm_devices.php?view=unmatched');
      await clean(page, 'mdm needs review');
      await snap(page, '55-05b-mdm-needs-review', { fullPage: true });
    });
    await step('55-05c', async () => {
      await goto(page, '/agent/mdm_devices.php?view=users');
      await clean(page, 'mdm users to contacts');
      await snap(page, '55-05c-mdm-users-to-contacts', { fullPage: true });
    });
    await step('55-06', async () => {
      await goto(page, '/agent/network.php');
      await clean(page, 'network');
      await snap(page, '55-06-network');
    });
    await step('55-07', async () => {
      await goto(page, '/admin/settings_integrations.php?tab=unifi');
      await clean(page, 'unifi');
      await snap(page, '55-07-settings-unifi', { fullPage: true });
    });
    await step('55-08', async () => {
      await goto(page, '/agent/backups.php');
      await clean(page, 'backups');
      await snap(page, '55-08-backup-dashboard');
    });
    await step('55-09', async () => {
      await goto(page, '/admin/settings_integrations.php?tab=backups');
      await clean(page, 'comet settings');
      await page.fill('input[name=config_comet_server_url]', 'https://comet.summitridge.example').catch(() => {});
      await snap(page, '55-09-settings-comet', { fullPage: true });
    });

    // 54-05: the Rivet Console card on the Remote and Mesh tab (clipped to the card)
    await step('54-05', async () => {
      await goto(page, '/admin/settings_endpoint_agent.php');
      await openTab(page, 'remote');
      await snap(page, '54-05-rivet-console-card', { selector: '#rivet-console' });
    });
    // 55-10 .. 55-14: the Comet Backups tabs (the mock above answers their calls); 55-15: RMM Assets with devices ticked and the Bulk Action menu open
    for (const [n, tab, rel] of [['10', 'jobs', 'backups-jobs'], ['12', 'storage', 'backups-storage'], ['13', 'devices', 'backups-devices'], ['14', 'verification', 'backups-verification']]) {
      await step('55-' + n, async () => {
        await goto(page, '/agent/backups.php?tab=' + tab);
        await clean(page, 'backups ' + tab);
        await snap(page, `55-${n}-${rel}`, { fullPage: tab !== 'jobs' });   // the Jobs table is long: first screen only
      });
    }
    await step('55-11', async () => {
      await goto(page, '/agent/backups.php?tab=jobs&range=7d&status=failed');
      const href = await page.locator('a:text-is("Details")').first().getAttribute('href');
      await goto(page, '/agent/backups.php' + href);
      await clean(page, 'backup job');
      await snap(page, '55-11-backup-job-detail', { fullPage: true });
    });
    await step('55-15', async () => {
      await goto(page, '/agent/rmm_assets.php');
      await page.locator('input.bulk-select').nth(0).check();
      await page.locator('input.bulk-select').nth(1).check();
      await page.locator('#bulkActionButton button.dropdown-toggle').first().click();
      await page.waitForTimeout(400);
      await snap(page, '55-15-rmm-assets-bulk');
    });

    // ================= 56 Administration: Endpoint agent =================
    for (const [n, tab] of [['01', 'overview'], ['02', 'updates'], ['03', 'checks'], ['04', 'remote'], ['05', 'inventory'], ['06', 'patching'], ['07', 'software'], ['08', 'hypervisor'], ['09', 'security']]) {
      await step('56-' + n, async () => {
        await goto(page, '/admin/settings_endpoint_agent.php');
        await clean(page, 'admin endpoint agent ' + tab);
        await openTab(page, tab);
        await snap(page, `56-${n}-tab-${tab}`, { fullPage: true });
      });
    }

    // ================= 57 Agent updates: how they work =================
    // The Agent binaries card as one card per version. The demo has only two Windows versions, so for this picture add (and afterwards remove) temporary rows:
    //   INSERT INTO endpoint_agent_binaries (binary_id,version,arch,sha256,size_bytes,storage_name,uploaded_by,active,is_current,created_at,os) SELECT binary_id+900,'1.4.0',arch,SHA2(CONCAT('lx',binary_id),256),size_bytes,CONCAT('tmp_lx_',binary_id),uploaded_by,1,1,created_at,'linux' FROM endpoint_agent_binaries WHERE version='1.4.0';
    //   and copies of binary 1 as versions 1.3.3 and 1.3.2 (binary_id 901 .. 903); set DT-SALES-34 to agent 1.3.2 for the fleet line.
    await step('57-01', async () => {
      await goto(page, '/admin/settings_endpoint_agent.php');
      await clean(page, 'agent binaries cards');
      await openTab(page, 'updates');
      await page.evaluate(() => {
        const body = document.querySelector('#binaries .card-body');
        [...body.children].forEach((el, i, all) => {
          const keep = (el.tagName === 'P' && el.querySelector('.fa-server')) || el.matches('div.border.rounded.p-3') || (el.tagName === 'DETAILS' && /Older versions|Advanced: per build/.test(el.textContent.slice(0, 40)));
          if (!keep) el.style.display = 'none';
        });
        const first = body.querySelector('div.border.rounded.p-3 details');
        if (first) first.open = true;
      });
      await page.locator('#binaries').scrollIntoViewIfNeeded();
      await co(page, [
        { css: '#binaries .fa-server', n: 1, side: 'tl' },
        { css: '#binaries div.border.rounded.p-3 .badge.border', n: 2, side: 'tl' },
        { t: 'Offer as update', tag: 'button', n: 3, side: 'tr' },
        { t: 'SHA-256 and upload time', tag: 'summary', n: 4, side: 'tr' },
        { t: 'Older versions', tag: 'summary', n: 5, side: 'tr' },
        { t: 'Advanced: per build', tag: 'summary', n: 6, side: 'tr' },
      ]);
      await snap(page, '57-01-agent-binaries-cards', { selector: '#binaries' });
    });
    await step('57-02', async () => {
      await goto(page, '/admin/settings_endpoint_agent.php');
      await openTab(page, 'updates');
      await page.evaluate(() => {
        const body = document.querySelector('#binaries .card-body');
        const d = [...body.children].find((el) => el.tagName === 'DETAILS' && /Advanced: per build/.test(el.textContent.slice(0, 40)));
        d.open = true;
        [...body.children].forEach((el) => { if (el !== d) el.style.display = 'none'; });
      });
      await co(page, [{ t: 'Platform', tag: 'th', n: 1, side: 'tl' }, { t: 'Deactivate', tag: 'button', n: 2, side: 'tr' }]);
      await snap(page, '57-02-agent-binaries-per-build', { selector: '#binaries' });
    });
  } finally {
    await browser.close();
    if (mock) mock.close();
    if (failures.length) { console.error('\nSOME PICTURES FAILED:\n' + failures.join('\n')); process.exitCode = 1; }
  }
})().catch((e) => { console.error(e); process.exit(1); });
