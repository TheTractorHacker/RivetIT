/*
 * Opening a remote session (MeshCentral) in a new tab.
 *
 * A browser only lets a page open a tab inside the user's click: a window.open() that runs after an asynchronous request (the launch call that mints the login
 * token) is treated as a pop-up and may be blocked, and the session then never opens. So the click handler calls begin() FIRST, which opens a blank tab
 * synchronously, asks the server for the launch, and then calls go(url) to send that tab to the session. A failed launch calls close(); a refused tab (go()
 * returns false) is answered with a visible "Open remote session" link the person can click, which is a user gesture of its own.
 *
 * Every call opens a NEW tab (target _blank): a tab from an earlier launch is never reused, because its login token is single use and short lived.
 * The token is only ever in the URL handed to go(); it is not stored, logged or put in the page.
 *
 * RIVET CONSOLE (optional, off by default). When the administrator has switched the Rivet Console on, includes/footer.php adds data-console="1" and
 * data-console-download="<https link>" to the tag that loads this file; with the switch off neither attribute exists and nothing below runs. Then:
 *  - withConsole(data) adds console=1 to the launch request (the server adds a single-use rivetconsole:// link to its answer, Core checks everything again);
 *  - begin() does not open a blank tab (the console link is opened in THIS tab; "Open in browser instead" is a link the person clicks);
 *  - present(answer, {host, retry}) shows what to do and opens the link once, immediately (the launch answer arrives inside the browser's short window after the click
 *    that asked for it). Buttons: Open Rivet Console (the person's own click, a fresh user gesture), Download Rivet Console (the administrator's https link),
 *    Open in browser instead (the stock MeshCentral link) and Try again (asks for a NEW single-use link; an old one is never reused).
 * The rivetconsole:// link is a single-use credential valid 60 seconds. It is kept in a closure variable only: never in an attribute, a log, storage or the URL bar,
 * and it is dropped after 60 seconds or when Try again is used.
 */
(function () {
    'use strict';

    var self = document.currentScript;
    var consoleOn = !!(self && self.getAttribute('data-console') === '1');
    var downloadUrl = self ? (self.getAttribute('data-console-download') || '') : '';
    function httpsUrl(u) { return typeof u === 'string' && /^https:\/\/[^\s]+$/i.test(u) ? u : ''; }

    // begin({console: true}) is for a caller that sends console=1 with its launch (withConsole) and handles the answer with present(): it opens no blank tab.
    // A caller that does not (the legacy asset page) keeps the blank tab opened inside the click, so its launch is never popup-blocked.
    function begin(opts) {
        if (consoleOn && opts && opts.console === true) {
            // No blank tab for the console. A launch that still comes back as a plain URL (the switch was turned off after this page loaded) is tried in a new tab.
            return {
                go: function (url) { try { return !!window.open(url, '_blank', 'noopener,noreferrer'); } catch (e) { return false; } },
                close: function () { /* nothing was opened */ },
                blocked: false
            };
        }
        var w = null;
        try { w = window.open('about:blank', '_blank'); } catch (e) { w = null; }
        if (w) {
            try { w.opener = null; } catch (e) { /* not fatal */ }
            try { w.document.title = 'Opening remote session'; w.document.body.textContent = 'Opening remote session…'; } catch (e) { /* a blank tab is fine */ }
        }
        return {
            // true when the tab existed (not blocked), is still open, and was sent to the session
            go: function (url) {
                if (!w || w.closed) { return false; }
                try { w.opener = null; } catch (e) { /* not fatal */ }
                try { w.location.replace(url); } catch (e) { w.location = url; }
                return true;
            },
            // drop the blank tab after a failed launch
            close: function () {
                try { if (w && !w.closed) { w.close(); } } catch (e) { /* nothing to do */ }
            },
            blocked: !w
        };
    }

    // The fallback when the browser refused the tab: a plain link, opened by the person's own click.
    function link(url, label) {
        var a = document.createElement('a');
        a.href = url; a.target = '_blank'; a.rel = 'noopener noreferrer';
        a.className = 'rmm-open-session-link';
        a.textContent = label || 'Open remote session';
        return a;
    }

    function withConsole(data) {
        var d = data || {};
        if (consoleOn) { d.console = '1'; }
        return d;
    }

    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text) { e.textContent = text; }
        return e;
    }

    // Show the console panel for a successful launch answer. Returns true when the answer carried a console link (and the panel is up), false otherwise.
    function present(answer, opts) {
        var c = answer && answer.console;
        if (!consoleOn || !c || typeof c.url !== 'string' || c.url.indexOf('rivetconsole://') !== 0) { return false; }
        var o = opts || {};
        var host = o.host;
        if (!host) { return false; }
        var deepLink = c.url;
        var fallback = httpsUrl(c.fallback_url);
        var old = host.querySelectorAll('.rmm-console-panel');
        for (var i = 0; i < old.length; i++) { old[i].parentNode.removeChild(old[i]); }
        var box = el('div', 'rmm-console-panel d-flex flex-wrap gap-2 align-items-center mt-2');
        box.setAttribute('role', 'group');
        box.setAttribute('aria-label', 'Rivet Console');
        var note = el('span', 'small me-1', 'Opening Rivet Console. If nothing opens, install it or use another way:');
        var openBtn = el('button', 'btn btn-sm btn-primary', 'Open Rivet Console');
        openBtn.type = 'button';
        function open() {
            if (!deepLink) { return; }
            try { window.location.assign(deepLink); } catch (e) { /* the buttons below stay available */ }
        }
        openBtn.addEventListener('click', open);
        box.appendChild(note);
        box.appendChild(openBtn);
        var dl = httpsUrl(downloadUrl);
        if (dl) {
            var a = el('a', 'btn btn-sm btn-outline-secondary', 'Download Rivet Console');
            a.href = dl; a.target = '_blank'; a.rel = 'noopener noreferrer';
            box.appendChild(a);
        }
        if (fallback) {
            var b = el('a', 'btn btn-sm btn-outline-secondary', 'Open in browser instead');
            b.href = fallback; b.target = '_blank'; b.rel = 'noopener noreferrer';
            box.appendChild(b);
        }
        var again = el('button', 'btn btn-sm btn-outline-primary', 'Try again');
        again.type = 'button';
        again.addEventListener('click', function () {
            deepLink = null;
            if (box.parentNode) { box.parentNode.removeChild(box); }
            if (typeof o.retry === 'function') { o.retry(); }
        });
        box.appendChild(again);
        host.appendChild(box);
        // A single-use code is good for 60 seconds: drop it after that, the button then says so instead of opening a dead link.
        window.setTimeout(function () {
            deepLink = null; openBtn.disabled = true; note.textContent = 'This link has expired. Use Try again.';
        }, 60000);
        open();
        return true;
    }

    // connect({linkId, type, csrf, host?}): the whole "Connect" click for the asset pages that launch through /agent/post/rmm_remote.php (the Assets list, the asset page, the
    // legacy asset page). Opens the Rivet Console when it is switched on and the device is an endpoint-agent device; otherwise the stock MeshCentral / vendor tab as before.
    // With no host element the Console panel is a small card at the bottom right of the page (these lists have no spot for it); it can be dismissed.
    function connect(o) {
        var tab = begin({console: true});
        var host = o.host || null, floating = null;
        function panelHost() {
            if (host) { return host; }
            floating = el('div', 'card shadow p-2 rmm-console-float');
            floating.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:2000;max-width:min(520px,calc(100vw - 32px))';
            var x = el('button', 'btn-close position-absolute top-0 end-0 m-2');
            x.type = 'button'; x.setAttribute('aria-label', 'Dismiss');
            x.addEventListener('click', function () { if (floating.parentNode) { floating.parentNode.removeChild(floating); } });
            floating.appendChild(x);
            document.body.appendChild(floating);
            return floating;
        }
        function fail(text) { tab.close(); if (window.RivetDialog) { window.RivetDialog.alert(text); } else { window.alert(text); } }
        var body = new URLSearchParams(withConsole({csrf_token: o.csrf, link_id: String(o.linkId), type: o.type || 'tactical'}));
        return fetch('/agent/post/rmm_remote.php', {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: body.toString()})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.success && d.console && present(d, {host: panelHost(), retry: function () { connect(o); }})) { return; }
                if (d.success && d.url) {
                    if (!tab.go(d.url)) {
                        var h = panelHost(), m = el('div', 'small', 'Your browser blocked the new tab. ');
                        m.appendChild(link(d.url, 'Open remote session')); h.appendChild(m);
                    }
                    return;
                }
                fail('Connect failed: ' + (d.error || 'Unknown error'));
            })
            .catch(function () { fail('Network error during remote connect.'); });
    }

    window.RivetRmmLaunch = { begin: begin, link: link, withConsole: withConsole, present: present, connect: connect, consoleOn: consoleOn };
})();
