// IR3/IR17: run the REAL agent/js/share_modal.js generateShareLink() under node with a stubbed jQuery that hands the callback
// what jQuery 3 hands it for an application/json response: the already-decoded value (a plain URL string).
const fs = require('fs'), vm = require('vm'), path = require('path');
const src = fs.readFileSync(path.join(__dirname, '..', 'agent', 'js', 'share_modal.js'), 'utf8');
let fails = 0;
const ok = (c, l) => { console.log((c ? 'PASS' : 'FAIL') + '  ' + l); if (!c) fails++; };

function run(responseValue, httpFail) {
  const els = {};
  const el = (id, v) => (els[id] = { value: v || '', hidden: true, checked: false });
  el('csrf_token', 't'); el('share_client_id', '1'); el('share_item_type', 'Credential'); el('share_item_ref_id', '5');
  el('share_note', ''); el('share_views', ''); el('share_email', ''); el('div_share_link_form'); el('div_share_link_generate'); el('div_share_link_output'); el('share_link');
  const alerts = []; const clip = []; let thrown = null;
  const ctx = {
    document: { getElementById: (i) => els[i], querySelector: () => ({ value: '168 HOUR' }), addEventListener() {} },
    navigator: { clipboard: { writeText: (v) => clip.push(v) } },
    alert: (m) => alerts.push(m), window: {},
    jQuery: { get: (url, params, cb) => { try { if (!httpFail) cb(responseValue); } catch (e) { thrown = e; } return { fail() {} }; } },
  };
  vm.createContext(ctx); vm.runInContext(src, ctx);
  vm.runInContext('generateShareLink()', ctx);
  return { els, alerts, clip, thrown };
}

const url = 'https://itflow.example/guest/guest_view_item.php?id=5&key=abc123#ek=xyz789';
let r = run(url);
ok(r.thrown === null, 'plain URL string (jQuery already decoded it): the success callback does not throw');
ok(r.els.share_link.value === url && r.els.div_share_link_output.hidden === false, 'the link is shown exactly as given');
ok(r.clip.length === 1 && r.clip[0] === url, 'the link is copied to the clipboard unchanged');
ok(r.els.div_share_link_form.hidden === true, 'the form is hidden after success');

r = run({ error: 'Confirm your password' });
ok(r.thrown === null && r.els.div_share_link_output.hidden === true && r.alerts[0] === 'Confirm your password' && r.clip.length === 0, 'object (error) shape: message shown, no link, no clipboard');
r = run('');
ok(r.thrown === null && r.els.div_share_link_output.hidden === true && r.alerts.length === 1, 'empty string: generic error, no link');
process.exit(fails ? 1 : 0);
