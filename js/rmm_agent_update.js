// Agent update card (includes/rmm_update_ui.php): save the update ring, or send the newest version to this one computer. Both ask first.
(function () {
    var card = document.getElementById('rmm-agent-update');
    if (!card) { return; }
    var msg = card.querySelector('[data-rmm-update-msg]');
    function say(text, ok) { msg.textContent = text; msg.className = 'small mt-2 ' + (ok ? 'text-success' : 'text-danger'); }
    function send(button, data) {
        var body = new URLSearchParams(data);
        body.set('csrf_token', card.dataset.csrf);
        body.set('device_id', card.dataset.deviceId);
        button.disabled = true;
        fetch('/agent/post/rmm_agent.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: body })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.success) { button.disabled = false; say(d.error || 'Not saved.', false); return; }
                say(d.message || 'Saved.', true);
                window.setTimeout(function () { window.location.reload(); }, 1200);
            })
            .catch(function () { button.disabled = false; say('Network error.', false); });
    }
    var save = card.querySelector('[data-rmm-ring-save]');
    save.addEventListener('click', function () {
        var ring = card.querySelector('#rmm-ring').value;
        var what = ring === 'pilot' ? 'Pilot computers also get pilot releases.' : 'Stable computers get stable releases only.';
        RivetDialog.confirm('Put ' + card.dataset.host + ' in the ' + ring + ' ring?\n\n' + what, { title: 'Update ring', okText: 'Save ring' })
            .then(function (ok) { if (ok) { send(save, { action: 'set_ring', ring: ring }); } });
    });
    var push = card.querySelector('[data-rmm-update-to]');
    if (push) {
        push.addEventListener('click', function () {
            var version = push.getAttribute('data-rmm-update-to');
            RivetDialog.confirm('Update ' + card.dataset.host + ' to ' + version + '?\n\nAt the next check-in the agent updates and restarts. The computer itself does not restart. Other computers are not changed.',
                { title: 'Update this computer', okText: 'Update' })
                .then(function (ok) { if (ok) { send(push, { action: 'update_push', version: version }); } });
        });
    }
}());
