// js/rmm_launch.js, Rivet Console part (no browser needed: a tiny fake DOM). Run: node tests/console_launch_js_test.js
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const src = fs.readFileSync(path.join(__dirname, '..', 'js', 'rmm_launch.js'), 'utf8');
let fails = 0;
function t(name, ok) { console.log((ok ? 'PASS  ' : 'FAIL  ') + name); if (!ok) { fails++; } }

function El(tag) {
    return { tag, className: '', textContent: '', children: [], attrs: {}, listeners: {}, parentNode: null, disabled: false,
        setAttribute(k, v) { this.attrs[k] = v; }, getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; },
        appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
        removeChild(c) { this.children = this.children.filter((x) => x !== c); c.parentNode = null; },
        addEventListener(ev, fn) { this.listeners[ev] = fn; },
        querySelectorAll(sel) { const out = []; const want = sel.replace('.', ''); (function walk(n) { n.children.forEach((c) => { if ((c.className || '').split(' ').includes(want)) { out.push(c); } walk(c); }); })(this); return out; },
        all() { const out = []; (function walk(n) { n.children.forEach((c) => { out.push(c); walk(c); }); })(this); return out; } };
}
function run(attrs) {
    const nav = []; const opened = []; const timers = [];
    const script = El('script'); Object.keys(attrs).forEach((k) => script.setAttribute(k, attrs[k]));
    const win = { location: { assign: (u) => nav.push(u) }, open: (u) => { opened.push(u); return { closed: false, document: { body: {} }, location: { replace() {} } }; }, setTimeout: (fn, ms) => { timers.push([fn, ms]); return timers.length; } };
    const doc = { currentScript: script, createElement: El };
    vm.runInNewContext(src, { window: win, document: doc, setTimeout: win.setTimeout });
    return { L: win.RivetRmmLaunch, nav, opened, timers };
}
const ANSWER = { success: true, url: 'https://mesh.example/stock', console: { url: 'rivetconsole://connect?v=1&origin=https%3A%2F%2Frmm.example.com&code=' + 'A'.repeat(43), fallback_url: 'https://mesh.example/stock?login=tok' } };

// switch OFF: no data-console attribute
let r = run({});
t('off: consoleOn is false', r.L.consoleOn === false);
t('off: withConsole adds nothing to the request', JSON.stringify(r.L.withConsole({ force: '1' })) === '{"force":"1"}');
t('off: begin() still opens the blank tab inside the click', (() => { r.L.begin(); return r.opened[0] === 'about:blank'; })());
t('off: begin({console:true}) also keeps the blank tab', (() => { r.L.begin({ console: true }); return r.opened.length === 2; })());
const host0 = El('div');
t('off: present() refuses to act even if an answer carried a console member', r.L.present(ANSWER, { host: host0 }) === false && host0.children.length === 0 && r.nav.length === 0);

// switch ON
r = run({ 'data-console': '1', 'data-console-download': 'https://dl.example.com/rivet/console' });
t('on: consoleOn', r.L.consoleOn === true);
t('on: withConsole adds console=1', r.L.withConsole({ force: '' }).console === '1');
const tab = r.L.begin({ console: true });
t('on: begin({console:true}) opens no blank tab', r.opened.length === 0 && tab.blocked === false);
const legacy = r.L.begin();
t('on: a caller that does not pass console:true (the legacy asset page) still gets its blank tab inside the click', r.opened.length === 1 && r.opened[0] === 'about:blank' && legacy.blocked === false);
r.opened.length = 0;
const host = El('div'); let retried = 0;
t('on: present() handles a console answer', r.L.present(ANSWER, { host, retry: () => { retried++; } }) === true);
t('on: the console link is opened once, immediately, in this tab', r.nav.length === 1 && r.nav[0] === ANSWER.console.url);
const kids = host.all();
const labels = kids.map((k) => k.textContent);
t('on: Open Rivet Console, Download Rivet Console, Open in browser instead and Try again are offered', ['Open Rivet Console', 'Download Rivet Console', 'Open in browser instead', 'Try again'].every((l) => labels.includes(l)));
const dl = kids.find((k) => k.textContent === 'Download Rivet Console');
t('on: the download link is the administrator\'s https link, opened safely', dl.attrs.href === undefined ? dl.href === 'https://dl.example.com/rivet/console' && dl.rel === 'noopener noreferrer' && dl.target === '_blank' : false);
const fb = kids.find((k) => k.textContent === 'Open in browser instead');
t('on: Open in browser instead is the stock link', fb.href === 'https://mesh.example/stock?login=tok' && fb.rel === 'noopener noreferrer');
t('on: the one-time code is in no attribute or text of the panel', !kids.some((k) => JSON.stringify([k.attrs, k.textContent, k.href]).includes('A'.repeat(43))));
kids.find((k) => k.textContent === 'Open Rivet Console').listeners.click();
t('on: the Open button (a fresh click) opens the link again', r.nav.length === 2);
kids.find((k) => k.textContent === 'Try again').listeners.click();
t('on: Try again drops the old panel and asks the page for a NEW launch', retried === 1 && host.children.length === 0);
const host2 = El('div');
r.L.present(ANSWER, { host: host2 });
const n = r.nav.length;
r.timers[r.timers.length - 1][0]();
const open2 = host2.all().find((k) => k.textContent === 'Open Rivet Console');
t('on: the expiry text reads "link"', open2.disabled === true && host2.all().some((k) => k.textContent === 'This link has expired. Use Try again.'));
t('on: an expired link is disabled and never opened', open2.disabled === true && (open2.listeners.click(), r.nav.length === n));
t('on: a non-rivetconsole link in the answer is ignored', r.L.present({ console: { url: 'https://evil.example/x' } }, { host: El('div') }) === false);
t('on: no host element, no panel', r.L.present(ANSWER, {}) === false);
r = run({ 'data-console': '1', 'data-console-download': 'javascript:alert(1)' });
const h3 = El('div'); r.L.present(ANSWER, { host: h3 });
t('on: a non-https download link is never rendered', !h3.all().some((k) => k.textContent === 'Download Rivet Console'));
process.exit(fails ? 1 : 0);
