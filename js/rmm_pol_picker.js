/*
 * Policy page behaviour (markup: includes/rmm_pol_ui.php).
 *
 *  - Lazy pickers (Assign this policy, Explain a device): a search box and a list that fill from agent/rmm_scope_options.php when they are used, instead of the
 *    page carrying every device, tag and group. Server text is written with textContent.
 *  - The "Inherited / Set by this policy" badge beside each setting follows the choice made in its select.
 */
(function () {
    'use strict';
    var url = '/agent/rmm_scope_options.php';

    Array.prototype.forEach.call(document.querySelectorAll('[data-pol-pick]'), function (box) {
        var q = box.querySelector('[data-pol-q]');
        var sel = box.querySelector('[data-pol-sel]');
        var note = box.querySelector('[data-pol-note]');
        var from = box.getAttribute('data-type-from');
        var fixed = box.getAttribute('data-type') || '';
        var target = box.closest('[data-pol-target]');
        var timer = null;
        var seq = 0;
        var words = { client: 'departments', site: 'sites', group: 'groups', tag: 'tags', device: 'devices' };

        function type() {
            if (!from) { return fixed; }
            var r = document.querySelector('input[name="' + from + '"]:checked');
            return r ? r.value : '';
        }
        function say(t) { if (note) { note.textContent = t; } }
        function show() { sel.hidden = !sel.options.length; }
        show();
        function load() {
            var t = type();
            if (t === 'global' || t === '') { return; }
            var n = ++seq;
            say('Loading...');
            fetch(url + '?' + new URLSearchParams({ type: t, q: q.value }).toString(), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (n !== seq) { return; }
                    if (!d || !d.success) { say('The list could not be loaded.'); return; }
                    var keep = sel.value;
                    sel.textContent = '';
                    d.options.forEach(function (o) {
                        var op = document.createElement('option');
                        op.value = String(o.id);
                        op.textContent = o.name;
                        if (String(o.id) === keep) { op.selected = true; }
                        sel.appendChild(op);
                    });
                    show();
                    if (!d.options.length) { say('Nothing matches. ' + (q.value ? 'Try fewer letters.' : 'There are no ' + words[t] + ' you can see.')); }
                    else { say((d.more ? 'Showing the first ' + d.options.length + '; type to narrow the list.' : d.options.length + ' ' + (d.options.length === 1 ? 'match' : 'matches') + '. Pick one.')); }
                })
                .catch(function () { if (n === seq) { say('The list could not be loaded.'); } });
        }
        function retype() {
            var t = type();
            if (from) {
                if (target) { target.classList.toggle('d-none', t === 'global'); }
                sel.disabled = t === 'global';
                if (t && t !== 'global') { sel.name = 'as_id_' + t; }
                sel.textContent = '';
                show();
                q.value = '';
            }
            load();
        }
        q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(load, 250); });
        if (from) {
            Array.prototype.forEach.call(document.querySelectorAll('input[name="' + from + '"]'), function (r) { r.addEventListener('change', retype); });
            retype();
        } else if (sel.options.length === 0) {
            q.addEventListener('focus', function once() { q.removeEventListener('focus', once); if (!sel.options.length) { load(); } });
        }
    });

    var label = { inherit: ['Inherited', 'badge text-bg-light border fw-normal pol-src'], set: ['Set by this policy', 'badge text-bg-primary fw-normal pol-src'], off: ['Not used by this policy', 'badge text-bg-secondary fw-normal pol-src'] };
    Array.prototype.forEach.call(document.querySelectorAll('.pol-src[data-pol-src]'), function (b) {
        var s = document.querySelector(b.getAttribute('data-pol-src'));
        if (!s) { return; }
        function sync() {
            var k = s.value === '' ? 'inherit' : (s.value === 'disable' ? 'off' : 'set');
            b.textContent = label[k][0];
            b.className = label[k][1];
        }
        s.addEventListener('change', sync);
        if (window.jQuery) { window.jQuery(s).on('change', sync); }
    });
})();
