// Alerts centre (agent/alerts.php): per-row and bulk Acknowledge / Resolve / Create ticket through each source's own handler.
(function () {
    'use strict';
    var card = document.getElementById('alertsCard');
    if (!card) { return; }
    var CSRF = card.getAttribute('data-csrf');
    var ENDPOINTS = window.ALERT_ENDPOINTS || {};
    var bar = document.getElementById('alertsBar');
    var barCount = document.getElementById('alertsBarCount');

    // The endpoint-agent handler speaks RivetCore's action names and answers JSON only when asked to.
    function request(source, id, action) {
        var agent = source === 'agent';
        var act = agent ? (action === 'acknowledge' ? 'ack_alert' : action === 'resolve' ? 'resolve_alert' : action) : action;
        var body = 'csrf_token=' + encodeURIComponent(CSRF) + '&action=' + encodeURIComponent(act) + '&alert_id=' + encodeURIComponent(id);
        return fetch(ENDPOINTS[source], {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: body
        }).then(function (r) { return r.json().catch(function () { return { success: false, error: 'Unexpected answer from the server.' }; }); });
    }

    // The four count tiles are, in order: new, critical + error still new, acknowledged, resolved (agent/alerts.php).
    function tile(position, delta) {
        var box = document.querySelector('.rmmx-kpis .rmmx-kpi:nth-child(' + position + ')');
        var value = box && box.querySelector('.rmmx-kpi-value');
        if (!value) { return; }
        var n = Math.max(0, (parseInt(value.textContent, 10) || 0) + delta);
        value.textContent = String(n);
        box.classList.toggle('is-zero', n === 0);
    }

    // The sidebar badge counts open critical and error alerts.
    function badge(delta) {
        var el = document.querySelector('a.nav-link[href="/agent/alerts.php"] .badge');
        if (!el || !el.firstChild) { return; }
        var n = Math.max(0, (parseInt(el.firstChild.textContent, 10) || 0) + delta);
        el.firstChild.textContent = String(n);
        el.hidden = n === 0;
    }

    // Say what happened at once: the row's state and the counts, so nobody taps a second time because it still says "New".
    function relabel(row, action) {
        var next = action === 'acknowledge' ? 'acknowledged' : action === 'resolve' ? 'resolved' : '';
        var cell = row.querySelector('.al-state'), label = cell && cell.querySelector('.rmmx-state');
        if (!next || !label) { return; }
        var was = label.textContent.trim().toLowerCase();
        if (was === next) { return; }
        label.textContent = next === 'acknowledged' ? 'Acknowledged' : 'Resolved';
        label.className = 'rmmx-state rmmx-tone-' + (next === 'acknowledged' ? 'warn' : 'ok');
        if (was === 'new') {
            tile(1, -1);
            if (row.classList.contains('rmmx-sev-critical') || row.classList.contains('rmmx-sev-error')) { tile(2, -1); badge(-1); }
        } else if (was === 'acknowledged') { tile(3, -1); }
        tile(next === 'acknowledged' ? 3 : 4, 1);
        var gone = next === 'acknowledged' ? '[data-alert-action="acknowledge"]' : '[data-alert-action="acknowledge"], [data-alert-action="resolve"]';
        Array.prototype.forEach.call(row.querySelectorAll(gone), function (b) { b.remove(); });
    }

    function done(rowId, action) {
        var row = document.getElementById('alert-row-' + rowId);
        if (row) {
            relabel(row, action);
            row.classList.add('is-done');
            var c = row.querySelector('.alert-chk'); if (c) { c.checked = false; c.disabled = true; }
        }
        updateBar();
    }

    function selected() { return [].slice.call(document.querySelectorAll('.alert-chk:checked')); }
    function updateBar() {
        if (!bar) { return; }
        var n = selected().length;
        bar.hidden = n === 0;
        if (barCount) { barCount.textContent = n + ' selected'; }
    }

    async function single(el) {
        var action = el.dataset.alertAction, source = el.dataset.source, id = el.dataset.alertId, rowId = el.dataset.rowId;
        if (action === 'create_ticket' && !(await RivetDialog.confirm('Create a ticket from this alert?', { title: 'Create ticket', okText: 'Create ticket' }))) { return; }
        el.disabled = true;
        request(source, id, action).then(function (d) {
            if (d.success) {
                if (d.vendor_warning) { RivetDialog.alert('Updated here, but not synced to the RMM: ' + d.vendor_warning); }
                if (d.redirect) { window.location.href = d.redirect; return; }
                done(rowId, action);
            } else {
                el.disabled = false;
                RivetDialog.alert('Failed: ' + (d.error || 'Unknown error'));
            }
        }).catch(function () { el.disabled = false; RivetDialog.alert('Failed: the request did not complete.'); });
    }

    async function bulk(action) {
        var boxes = selected();
        if (!boxes.length) { return; }
        var verb = action === 'acknowledge' ? 'Acknowledge' : 'Resolve';
        if (!(await RivetDialog.confirm(verb + ' ' + boxes.length + ' alert' + (boxes.length === 1 ? '' : 's') + '?', { title: verb + ' selected', okText: verb }))) { return; }
        // Acknowledging an alert that is already acknowledged is a no-op the server may refuse: leave those out instead of counting them as failures.
        var skipped = 0, errors = {}, failed = 0;
        if (action === 'acknowledge') {
            boxes = boxes.filter(function (c) { if (c.dataset.status && c.dataset.status !== 'new') { skipped++; return false; } return true; });
        }
        // Two at a time: a burst of parallel requests is refused or locked by the server and the API behind it.
        var queue = boxes.slice();
        async function worker() {
            while (queue.length) {
                var c = queue.shift();
                try {
                    var d = await request(c.dataset.source, c.dataset.id, action);
                    if (d.success) { done(c.dataset.row, action); } else { failed++; var m = d.error || 'Unknown error'; errors[m] = (errors[m] || 0) + 1; }
                } catch (err) { failed++; errors['The request did not complete.'] = (errors['The request did not complete.'] || 0) + 1; }
            }
        }
        await Promise.all([worker(), worker()]);
        if (failed) {
            var why = Object.keys(errors).map(function (m) { return errors[m] + '\u00d7 ' + m; }).join('; ');
            RivetDialog.alert(failed + ' alert' + (failed === 1 ? '' : 's') + ' could not be updated; the rest were. Reason: ' + why + (skipped ? ' (' + skipped + ' already acknowledged, left as they are.)' : ''));
        } else { setTimeout(function () { location.reload(); }, 600); }
    }

    document.addEventListener('click', function (e) {
        var el;
        if ((el = e.target.closest('.js-bulk-alert-action'))) { bulk(el.dataset.bulkAction); return; }
        if ((el = e.target.closest('.js-alert-action'))) { single(el); return; }
        if (e.target.id === 'alertsBarClear') { document.querySelectorAll('.alert-chk').forEach(function (c) { c.checked = false; }); var all = document.getElementById('selectAll'); if (all) { all.checked = false; } updateBar(); }
    });
    document.addEventListener('change', function (e) {
        if (e.target.closest('.js-toggle-select-all')) { document.querySelectorAll('.alert-chk:not(:disabled)').forEach(function (c) { c.checked = e.target.checked; }); }
        if (e.target.closest('.alert-chk, .js-toggle-select-all')) { updateBar(); }
    });
}());
