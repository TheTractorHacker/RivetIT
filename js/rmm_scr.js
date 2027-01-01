/*
 * Script library, schedules, approvals and the "Run a library script" card (RMM Phase 2). Loaded after js/rmm_automation.js by the pages that list it in
 * $rmm_auto_extra_js. Two small jobs only: (1) the live size counter of the script editor, (2) keeping the confirmation sentence of a run button in step
 * with the version, script and target the person picked. The sentence is composed here from the same words the server uses for the first render; the server
 * (RivetCore) decides everything that matters, this only informs the person before they confirm. Server text is written with textContent only.
 */
(function () {
    'use strict';

    // ---- editor counter: characters and bytes against the limits (PowerShell is limited in characters)
    var counter = document.querySelector('[data-scr-counter]');
    if (counter) {
        var area = document.querySelector(counter.getAttribute('data-scr-counter'));
        var langSel = counter.getAttribute('data-lang-source') ? document.querySelector(counter.getAttribute('data-lang-source')) : null;
        var maxBytes = parseInt(counter.getAttribute('data-max-bytes'), 10) || 102400;
        var psChars = parseInt(counter.getAttribute('data-ps-chars'), 10) || 10000;
        var enc = window.TextEncoder ? new TextEncoder() : null;
        var update = function () {
            var text = area.value.replace(/\r\n/g, '\n');
            var chars = Array.from(text).length;
            var bytes = enc ? enc.encode(text).length : text.length;
            var lang = langSel ? langSel.value : counter.getAttribute('data-lang');
            var msg = chars.toLocaleString() + ' characters, ' + bytes.toLocaleString() + ' of ' + maxBytes.toLocaleString() + ' bytes';
            var over = bytes > maxBytes;
            if (lang === 'powershell') {
                msg += '; PowerShell limit ' + psChars.toLocaleString() + ' characters';
                over = over || chars > psChars;
            }
            counter.textContent = msg + (over ? ' - too long, it will be refused' : '');
            counter.classList.toggle('text-danger', over);
        };
        if (area) {
            area.addEventListener('input', update);
            if (langSel) { langSel.addEventListener('change', update); }
            update();
        }
    }

    // ---- editor hint: a PowerShell param() block at the top (the same question as rivetRmmScrHasParamBlock() in PHP)
    var hint = document.getElementById('scr_param_hint');
    var script = document.getElementById('scr_body');
    if (hint && script) {
        var picked = document.getElementById('scr_language');
        var before = /^(\s+|<#[\s\S]*?#>|#[^\n]*|using\s[^\n]*|\[(?:[^\[\]]|\[[^\]]*\])*\])/i;
        var fixed = counter ? counter.getAttribute('data-lang') : '';
        var check = function () {
            var text = script.value, m;
            while ((m = before.exec(text))) { text = text.slice(m[0].length); }
            hint.classList.toggle('d-none', !((picked ? picked.value : fixed) === 'powershell' && /^param\s*\(/i.test(text)));
        };
        script.addEventListener('input', check);
        if (picked) {
            picked.addEventListener('change', check);
            if (window.jQuery) { window.jQuery(picked).on('change', check); }   // select2 announces its changes through jQuery
        }
        check();
    }

    // ---- run buttons: the sentence of the confirmation dialog names the script, the version and the target
    function sentence(name, version, target, destructive) {
        return 'Run the script "' + name + '", version ' + version + ', on ' + target + '. One job is queued for each matching device that is linked and able to run it; a device that is offline runs it when it returns, until the job expires.'
            + (destructive ? ' This script is marked destructive: it changes or removes things on the devices.' : '');
    }
    var RUN_NOTE = 'One job is queued for each matching device that is linked and able to run it. A device that is offline runs it when it returns, until the job expires.';
    function apply(btn, need, text, destructive, facts) {
        if (!btn) { return; }
        if (need) {
            btn.setAttribute('data-rmm-confirm', text);
            if (facts) {
                btn.setAttribute('data-rmm-confirm-facts', JSON.stringify(facts));
                btn.setAttribute('data-rmm-confirm-note', RUN_NOTE + (destructive ? ' This script is marked destructive: it changes or removes things on the devices.' : ''));
            }
            btn.setAttribute('data-rmm-confirm-label', 'Run script');
            if (destructive) { btn.setAttribute('data-rmm-confirm-check', 'I confirm this destructive script may run now.'); } else { btn.removeAttribute('data-rmm-confirm-check'); }
        } else {
            btn.removeAttribute('data-rmm-confirm-facts');
            btn.removeAttribute('data-rmm-confirm-note');
            btn.removeAttribute('data-rmm-confirm');
            btn.removeAttribute('data-rmm-confirm-check');
        }
    }
    function targetText(form) {
        var typeSel = form.querySelector('[data-rmm-scope-type]');
        if (!typeSel) { return { type: 'device', text: 'the chosen target' }; }
        var type = typeSel.value;
        var word = typeSel.options[typeSel.selectedIndex] ? typeSel.options[typeSel.selectedIndex].text : type;
        if (type === 'all') { return { type: type, text: 'all devices' }; }
        var holder = form.querySelector('[data-rmm-scope-for="' + type + '"]');
        var inner = holder ? holder.querySelector('select') : null;
        var which = inner && inner.options[inner.selectedIndex] ? inner.options[inner.selectedIndex].text : '';
        return { type: type, text: word.toLowerCase() + (which ? ' "' + which + '"' : '') };
    }
    // ---- the live number of computers for the chosen target, counted by the server (RivetCore's preview); Run waits for it
    function reachFact(form) {
        return form.scrReach ? [['Computers', form.scrReach]] : [];
    }
    function countReach(form) {
        var line = form.querySelector('[data-scr-reach]');
        var type = form.querySelector('[data-rmm-scope-type]');
        if (!line || !type || !window.fetch) { return; }
        var holder = form.querySelector('[data-rmm-scope-for="' + type.value + '"]');
        var pick = holder ? holder.querySelector('select') : null;
        var key = type.value + ':' + (pick ? pick.value : '');
        if (key === form.scrReachKey) { return; }
        form.scrReachKey = key;
        form.scrReach = '';
        var body = new URLSearchParams();
        ['csrf_token', 'script_id'].forEach(function (n) { body.set(n, form.querySelector('input[name="' + n + '"]').value); });
        body.set('action', 'preview_run');   // only the target is sent, never the parameters
        body.set('tgt_type', type.value);
        if (pick) { body.set('tgt_id_' + type.value, pick.value); }
        var btn = form.querySelector('[data-scr-go]');
        btn.disabled = true;
        line.textContent = 'Counting computers...';
        var stop = window.AbortController ? new AbortController() : null;
        var timer = stop ? window.setTimeout(function () { stop.abort(); }, 15000) : null;
        var done = function (words, note) {
            window.clearTimeout(timer);
            if (key !== form.scrReachKey) { return; }   // an older answer for another target
            form.scrReach = words;
            line.textContent = note;
            btn.disabled = false;
            refreshRun(form);
        };
        // getAttribute: the field named "action" hides form.action
        fetch(form.getAttribute('action'), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: body, signal: stop ? stop.signal : undefined })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.success) { done(d.message, 'This target now: ' + d.message + '.'); } else { done('', d.error || 'The computers could not be counted.'); }
            })
            .catch(function () { form.scrReachKey = null; done('', 'The computers could not be counted.'); });
    }
    function refreshRun(form) {
        var btn = form.querySelector('[data-scr-go]');
        var destructive = form.getAttribute('data-destructive') === '1';
        var vSel = form.querySelector('#scr_run_version');
        var t = targetText(form);
        apply(btn, destructive || t.type !== 'device', sentence(form.getAttribute('data-script-name'), vSel ? vSel.value : '', t.text, destructive), destructive,
            [['Script', form.getAttribute('data-script-name')], ['Version', 'v' + (vSel ? vSel.value : '')], ['Runs on', t.text.charAt(0).toUpperCase() + t.text.slice(1)]].concat(reachFact(form)));
    }
    function refreshDevice(form) {
        var btn = form.querySelector('[data-scr-go]');
        var sel = form.querySelector('#rmm-ds-script');
        var opt = sel && sel.options[sel.selectedIndex];
        if (!opt) { return; }
        // nothing chosen yet: the Run button stays off until a script is picked
        if (!opt.value) {
            if (btn) { btn.disabled = true; btn.title = 'Choose a script first'; }
            apply(btn, false, '', false);
            return;
        }
        if (btn) { btn.disabled = false; btn.removeAttribute('title'); }
        var destructive = opt.getAttribute('data-destructive') === '1';
        var label = opt.text;
        var m = /^(.*) \(([^()]*), v(\d+)\)$/.exec(label);
        apply(btn, destructive, sentence(m ? m[1] : label, m ? m[3] : '', 'this device (' + form.getAttribute('data-scr-device') + ')', destructive), destructive,
            [['Script', m ? m[1] : label], ['Version', m ? 'v' + m[3] : ''], ['Runs on', 'This device (' + form.getAttribute('data-scr-device') + ')']]);
    }
    // the extra checkbox of the confirmation dialog IS the explicit confirmation Core asks for on a destructive script: copy it into the form just before the
    // dialog's Confirm button submits it (capture phase, so this runs before js/rmm_automation.js submits the form)
    var lastGo = null;
    document.addEventListener('click', function (e) {
        var go = e.target.closest ? e.target.closest('[data-scr-go]') : null;
        if (go) { lastGo = go; }
        if (e.target.closest && e.target.closest('#rmmAutoConfirmGo') && lastGo && lastGo.form && lastGo.hasAttribute('data-rmm-confirm-check')) {
            lastGo.form.querySelectorAll('input[name=confirm]:not(:disabled)').forEach(function (i) { i.value = '1'; });
        }
    }, true);
    document.querySelectorAll('form[data-scr-run]').forEach(function (f) {
        var go = function () { refreshRun(f); countReach(f); };
        f.addEventListener('change', go);
        go();
    });
    document.querySelectorAll('form[data-scr-device]').forEach(function (f) {
        var go = function () { refreshDevice(f); };
        f.addEventListener('change', go);
        go();
    });
    // ---- schedule form: the "When" choices, the plain sentence and the next three runs (all in the company time zone).
    // This only informs the person. The server builds the cron expression from the posted fields (time of day, weekdays, day of month); nothing made here is posted.
    (function () {
        var form = document.getElementById('sch-form');
        if (!form) { return; }
        var tz = form.getAttribute('data-sch-tz') || 'UTC';
        var DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        var ORDER = [1, 2, 3, 4, 5, 6, 0];
        var fmt;
        try { fmt = new Intl.DateTimeFormat('en-US', { timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', weekday: 'short', timeZoneName: 'short' }); } catch (e) { return; }
        function parts(ms) {
            var o = {};
            fmt.formatToParts(new Date(ms)).forEach(function (p) { o[p.type] = p.value; });
            return o;
        }
        function offsetMs(ms) {
            var o = parts(ms);
            return Date.UTC(+o.year, +o.month - 1, +o.day, (+o.hour) % 24, +o.minute, +o.second) - Math.floor(ms / 1000) * 1000;
        }
        function wallToEpoch(y, m, d, h, mi) {
            var guess = Date.UTC(y, m - 1, d, h, mi);
            var e = guess - offsetMs(guess);
            return guess - offsetMs(e);
        }
        function pad(n) { return (n < 10 ? '0' : '') + n; }
        function radio() { var r = form.querySelector('input[name=when]:checked'); return r ? r.value : 'daily'; }
        function val(id) { var e = document.getElementById(id); return e ? e.value : ''; }
        function checkedDays() {
            var out = [];
            form.querySelectorAll('input[name="days[]"]:checked').forEach(function (c) { out.push(parseInt(c.value, 10)); });
            return out;
        }
        function daysWords(days) {
            var d = days.slice().sort(function (a, b) { return a - b; });
            if (d.join() === '1,2,3,4,5') { return 'Monday to Friday'; }
            if (d.join() === '0,6') { return 'Saturday and Sunday'; }
            var names = ORDER.filter(function (x) { return d.indexOf(x) !== -1; }).map(function (x) { return DAYS[x]; });
            return names.length > 1 ? names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1] : (names[0] || '');
        }
        function intervalWords(n, unit) { return 'every ' + (n === 1 ? unit : n + ' ' + unit + 's'); }
        function targetPhrase() {
            var typeSel = form.querySelector('[data-rmm-scope-type]');
            if (!typeSel) { return 'the chosen computers'; }
            var type = typeSel.value;
            if (type === 'all') { return 'all devices'; }
            var holder = form.querySelector('[data-rmm-scope-for="' + type + '"]');
            var inner = holder ? holder.querySelector('select') : null;
            var name = inner && inner.options[inner.selectedIndex] ? inner.options[inner.selectedIndex].text.replace(/\s*\(\d+ devices?\)$/, '') : '';
            var lead = { group: 'the group ', tag: 'the devices tagged ', client: 'the department ', site: 'the site ', device: 'the computer ', policy: 'the devices of the policy ' }[type] || '';
            return name ? lead + name : 'the chosen computers';
        }
        function waitWords(hours) {
            var s = Math.round(hours * 3600);
            if (s >= 3600 && s % 3600 === 0) { var h = s / 3600; return h + ' hour' + (h === 1 ? '' : 's'); }
            var m = Math.max(1, Math.round(s / 60));
            return m + ' minute' + (m === 1 ? '' : 's');
        }
        function nextRuns(mode, at, days, dom) {
            var m = /^(\d{1,2}):(\d{2})/.exec(at);
            if (!m) { return []; }
            var h = parseInt(m[1], 10), mi = parseInt(m[2], 10), now = Date.now(), t = parts(now), out = [];
            for (var i = 0; i < 400 && out.length < 3; i++) {
                var dt = new Date(Date.UTC(+t.year, +t.month - 1, +t.day + i));
                var Y = dt.getUTCFullYear(), M = dt.getUTCMonth() + 1, D = dt.getUTCDate();
                if (mode === 'weekdays' && days.indexOf(dt.getUTCDay()) === -1) { continue; }
                if (mode === 'monthly' && D !== dom) { continue; }
                var e = wallToEpoch(Y, M, D, h, mi);
                if (e > now) { out.push(e); }
            }
            return out;
        }
        function show(e) {
            var o = parts(e);
            return o.weekday + ' ' + o.year + '-' + o.month + '-' + o.day + ' ' + pad((+o.hour) % 24) + ':' + o.minute + ' ' + o.timeZoneName;
        }
        function refresh() {
            var mode = radio();
            form.querySelectorAll('[data-sch-panel]').forEach(function (el) {
                el.classList.toggle('d-none', el.getAttribute('data-sch-panel').split(',').indexOf(mode) === -1);
            });
            var at = val('sch_at'), when = '', next = [];
            if (mode === 'daily' || mode === 'weekdays' || mode === 'monthly') {
                if (!/^\d{1,2}:\d{2}/.test(at)) { at = ''; }
                if (at) {
                    var days = checkedDays(), dom = parseInt(val('sch_dom'), 10) || 1;
                    if (mode === 'daily') { when = 'every day at ' + at; }
                    else if (mode === 'weekdays') { when = days.length ? 'every ' + daysWords(days) + ' at ' + at : ''; }
                    else { when = 'on day ' + dom + ' of every month at ' + at; }
                    if (when) { next = nextRuns(mode, at, days, dom).map(show); }
                }
            } else if (mode === 'interval') {
                var n = parseInt(val('sch_iv'), 10), unit = val('sch_ivu');
                when = n >= 1 ? intervalWords(n, unit) : '';
            } else {
                var c = val('sch_cron').trim(), zs = document.getElementById('sch_cron_zone'), zl = 'UTC';
                if (zs && zs.options[zs.selectedIndex]) { zl = zs.options[zs.selectedIndex].getAttribute('data-label') || 'UTC'; }
                when = c ? 'on the cron timetable ' + c + ' (' + zl + ')' : '';
            }
            var os = document.getElementById('sch_onstart');
            if (when && os && os.checked) { when += ', and also when a computer starts,'; }
            // an old UTC schedule: the daylight-saving note follows the "Follow local time" box
            var fl = document.getElementById('sch_follow'), dl = document.getElementById('sch_dst_local'), du = document.getElementById('sch_dst');
            if (fl && dl && du) { dl.classList.toggle('d-none', !fl.checked); du.classList.toggle('d-none', fl.checked); }
            var exp = parseFloat(val('sch_exp'));
            var sentence = when ? 'Runs ' + when + ' on ' + targetPhrase() + '.' + (exp > 0 ? ' Computers that are off get it when they start, up to ' + waitWords(exp) + ' later.' : '') : 'Fill in the time to see when it runs.';
            var se = document.getElementById('sch-sentence'), ne = document.getElementById('sch-next'), nl = document.getElementById('sch-next-label');
            if (se) { se.textContent = sentence; }
            if (ne) { ne.textContent = next.join('; '); }
            if (nl) { nl.textContent = next.length ? 'Next runs: ' : ''; }
        }
        function autoWait() {
            var exp = document.getElementById('sch_exp');
            if (!exp) { return; }
            var mode = radio(), daily = mode === 'daily' || mode === 'weekdays';
            if (daily && exp.value === '') { exp.value = '23'; exp.setAttribute('data-sch-auto', '1'); }
            else if (!daily && exp.getAttribute('data-sch-auto') === '1') { exp.value = ''; exp.removeAttribute('data-sch-auto'); }
        }
        form.addEventListener('change', function (e) {
            if (e.target.name === 'when') { autoWait(); }
            refresh();
        });
        form.addEventListener('input', function (e) {
            if (e.target.id === 'sch_exp') { e.target.removeAttribute('data-sch-auto'); }
            if (e.target.id === 'sch_cron') {
                var cr = document.getElementById('sch_when_cron');
                if (cr && !cr.checked && e.target.value.trim() !== '') { cr.checked = true; }
            }
            refresh();
        });
        if (window.jQuery) { window.jQuery(form).on('change', 'select', refresh); }   // select2 announces its changes through jQuery
        refresh();
    })();
})();
