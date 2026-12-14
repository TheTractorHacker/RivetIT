/*
 * RMM device custom name: a click on any .js-rmm-edit-name button (data-link-id, data-display-name, data-hostname, data-csrf) asks for the name in a
 * RivetDialog prompt and posts it to agent/post/rmm_display_name.php. Display only: the computer is not renamed, the hostname stays under the name and a
 * sync never overwrites it. An empty name clears it. Delegated, so there is no inline onclick (CSP).
 */
(function () {
    'use strict';
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.js-rmm-edit-name');
        if (!btn) { return; }
        e.preventDefault();
        var host = btn.getAttribute('data-hostname') || '';
        RivetDialog.prompt('Shown instead of the hostname' + (host ? ' (' + host + ')' : '') + '. This does not rename the computer. Leave empty to use the hostname.',
            { title: 'Custom name', defaultValue: btn.getAttribute('data-display-name') || '', placeholder: host, okText: 'Save', maxLength: 100 }).then(function (v) {
            if (v === null) { return; }
            var body = new URLSearchParams({ csrf_token: btn.getAttribute('data-csrf') || '', link_id: btn.getAttribute('data-link-id') || '', display_name: v });
            fetch('/agent/post/rmm_display_name.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
                .then(function (r) { return r.json(); })
                .then(function (d) { if (d.success) { window.location.reload(); } else { RivetDialog.alert('Could not save the name: ' + (d.error || 'Unknown error')); } })
                .catch(function () { RivetDialog.alert('Network error saving the name.'); });
        });
    });
}());
