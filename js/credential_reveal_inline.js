// IT-DS-20: reveal / copy a credential username or password on pages that render the placeholder from
// includes/credential_reveal_markup.php. The page carries no secrets; each click asks agent/credential_reveal.php, which enforces the
// password step-up and the per-user cap and audits the access. A revealed value is masked again after 30 seconds; nothing is cached.
(function () {
    'use strict';
    var SHOW_MS = 30000;
    var MASK = '••••••••';
    var messages = {
        rate_limited: 'Reveal limit reached: too many credentials shown in a short time. This was recorded. Try again in a few minutes.',
        vault_locked: 'The credential vault is locked for this session. Sign in again to view credentials.',
        stepup_locked: 'Too many wrong passwords. Try again in a few minutes.',
        denied: 'You do not have access to this credential.',
        not_found: 'That credential no longer exists.',
        decrypt_failed: 'This credential could not be decrypted with your vault key.',
        csrf: 'Your page is out of date. Reload it and try again.',
        network: 'Could not reach the server. Try again.'
    };

    function send(cell, params) {
        var body = new URLSearchParams();
        Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
        return fetch(cell.getAttribute('data-reveal-url') || '/agent/credential_reveal.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body: body.toString()
        }).then(function (r) {
            return r.json().then(function (j) { return { status: r.status, body: j }; },
                function () { return { status: r.status, body: { ok: false, error: 'bad_response' } }; });
        }, function () { return { status: 0, body: { ok: false, error: 'network' } }; });
    }

    function say(cell, text) {
        var m = cell.querySelector('.js-credx-msg');
        if (!m) { return; }
        m.textContent = text || '';
        m.hidden = !text;
    }

    // The same re-authentication prompt the Credentials list uses: its #credStepUpModal when on the page, else the app's password dialog.
    function askPassword(wrong) {
        var modalEl = document.getElementById('credStepUpModal');
        var formEl = document.getElementById('credStepUpForm');
        var pwEl = document.getElementById('credStepUpPassword');
        var errEl = document.getElementById('credStepUpError');
        if (modalEl && formEl && pwEl && window.bootstrap) {
            return new Promise(function (resolve) {
                var settled = false;
                function finish(v) {
                    if (settled) { return; }
                    settled = true;
                    formEl.removeEventListener('submit', onSubmit);
                    modalEl.removeEventListener('hidden.bs.modal', onHidden);
                    resolve(v);
                }
                function onSubmit(e) {
                    e.preventDefault();
                    var pw = pwEl.value;
                    pwEl.value = '';
                    window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
                    finish(pw);
                }
                function onHidden() { finish(null); }
                if (errEl) { errEl.hidden = !wrong; }
                pwEl.value = '';
                formEl.addEventListener('submit', onSubmit);
                modalEl.addEventListener('hidden.bs.modal', onHidden);
                window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
                setTimeout(function () { pwEl.focus(); }, 200);
            });
        }
        if (window.RivetDialog && window.RivetDialog.prompt) {
            return window.RivetDialog.prompt((wrong ? 'That password was not right. ' : '') + 'Enter your password to continue', { title: 'Confirm your password', type: 'password' });
        }
        return Promise.resolve(null);
    }

    function attempt(cell, params, wrong) {
        return send(cell, params).then(function (res) {
            var b = res.body || {};
            if (b.ok) { return b.value; }
            if (b.stepup) {
                return askPassword(wrong).then(function (pw) {
                    if (pw === null || pw === undefined) { say(cell, 'Password confirmation is needed to show this value.'); return null; }
                    var again = {}; Object.keys(params).forEach(function (k) { again[k] = params[k]; });
                    again.stepup_password = pw;
                    return attempt(cell, again, true);
                });
            }
            say(cell, messages[b.error] || 'This credential could not be shown right now.');
            return null;
        });
    }

    function fetchValue(cell, mode) {
        say(cell, '');
        return attempt(cell, {
            credential_id: cell.getAttribute('data-credential-id') || '',
            field: cell.getAttribute('data-field') || '',
            mode: mode,
            csrf_token: cell.getAttribute('data-csrf') || window.csrfToken || ''
        }, false);
    }

    function mask(cell) {
        var v = cell.querySelector('.js-credx-value');
        if (v) { v.textContent = MASK; v.setAttribute('data-masked', '1'); v.classList.add('cred-mask'); }
        var eye = cell.querySelector('.js-credx-reveal i');
        if (eye) { eye.className = 'far fa-eye'; }
        if (cell._credxTimer) { clearTimeout(cell._credxTimer); cell._credxTimer = null; }
    }

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) { return navigator.clipboard.writeText(text); }
        return new Promise(function (resolve, reject) {
            var ta = document.createElement('textarea');
            ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select();
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
            document.body.removeChild(ta);
            ok ? resolve() : reject(new Error('copy'));
        });
    }

    document.addEventListener('click', function (e) {
        var rev = e.target.closest ? e.target.closest('.js-credx-reveal') : null;
        var cpy = e.target.closest ? e.target.closest('.js-credx-copy') : null;
        if (!rev && !cpy) { return; }
        e.preventDefault();
        var cell = (rev || cpy).closest('.js-credx');
        if (!cell) { return; }

        if (rev) {
            var v = cell.querySelector('.js-credx-value');
            if (v.getAttribute('data-masked') !== '1') { mask(cell); return; }
            rev.disabled = true;
            fetchValue(cell, 'reveal').then(function (value) {
                rev.disabled = false;
                if (value === null || value === undefined) { return; }
                v.textContent = value === '' ? '(empty)' : value;
                v.setAttribute('data-masked', '0');
                v.classList.remove('cred-mask');
                var eye = rev.querySelector('i');
                if (eye) { eye.className = 'far fa-eye-slash'; }
                if (cell._credxTimer) { clearTimeout(cell._credxTimer); }
                cell._credxTimer = setTimeout(function () { mask(cell); }, SHOW_MS);
            });
            return;
        }
        cpy.disabled = true;
        fetchValue(cell, 'copy').then(function (value) {
            cpy.disabled = false;
            if (value === null || value === undefined) { return; }
            copyText(value).then(function () {
                var icon = cpy.querySelector('i');
                if (icon) { icon.className = 'fas fa-check text-success'; setTimeout(function () { icon.className = 'far fa-copy'; }, 1500); }
            }, function () { say(cell, 'Could not copy to the clipboard in this browser.'); });
        });
    });
})();

// Edit form (agent/modals/credential/credential_edit.php): typing in a secret input means "replace it", so the matching keep_* flag is cleared.
document.addEventListener('input', function (e) {
    var el = e.target;
    if (!el || !el.getAttribute) { return; }
    var which = el.getAttribute('data-credx-keep');
    if (!which || !el.form) { return; }
    var flag = el.form.querySelector('input[name="keep_' + which + '"]');
    if (flag) { flag.value = el.value === '' ? '1' : '0'; }
});
