/*
 * The reply a technician is typing on a ticket (agent/ticket.php). Nothing typed is thrown away until the server has said it stored it.
 *
 *   ticket_draft_<id>  the text in the editor, with the chosen reply type: saved every 3 seconds, on a type change and when the page is left.
 *   ticket_sent_<id>   each submitted reply, under its own token, until a ticket page lists that token as stored. Without that sign it is
 *                      offered back as "may not have been sent".
 *
 * Another form on the page (a task, the status, time) reloads it. The text is stored first, the browser is not asked "leave site?", and it
 * is put back by itself when the same person is on the same ticket again within five minutes. Really leaving the page still asks.
 *
 * Reply types: '0' Internal, '1' Public note, '2' Public + Email. Unknown is always Internal, so a note can never come back as public.
 */
(function () {
    'use strict';

    var script = document.currentScript;
    var id = script.getAttribute('data-ticket');
    var stored = [];
    try { stored = JSON.parse(script.getAttribute('data-saved') || '[]'); } catch (e) { stored = []; }

    // The keys carry the person: on a shared computer nobody is offered somebody else's text.
    var user = script.getAttribute('data-user');
    var DRAFT = 'ticket_draft_u' + user + '_' + id, SENT = 'ticket_sent_u' + user + '_' + id;
    if (!user) { return; }
    var form = document.getElementById('ticketReplyForm');
    var mine = null;        // the draft this tab last wrote
    var sending = false;    // the reply is on its way: the editor's text must not be saved as a draft again

    var CARRY = 'ticket_carry_u' + user + '_' + id, CARRY_MS = 5 * 60000;

    function get(key) { try { return window.localStorage.getItem(key); } catch (e) { return null; } }
    function put(key, value) { try { window.localStorage.setItem(key, value); return true; } catch (e) { return false; } }
    function drop(key) { try { window.localStorage.removeItem(key); } catch (e) { /* blocked storage */ } }

    function known(type) { return type === '1' || type === '2' ? type : '0'; }
    function empty(html) { return !html || !String(html).replace(/<p>(\s|&nbsp;|<br[^>]*>)*<\/p>/g, '').trim(); }
    function parse(raw) {
        if (!raw) { return null; }
        if (raw.charAt(0) === '{') {
            try { var o = JSON.parse(raw); if (o && typeof o.html === 'string') { return { html: o.html, type: known(o.type) }; } } catch (e) { /* plain text below */ }
        }
        return { html: raw, type: '0' };   // a draft from before the type was stored
    }
    function sentList() {
        try { var list = JSON.parse(get(SENT) || '[]'); return Array.isArray(list) ? list : []; } catch (e) { return []; }
    }
    function writeSent(list) { if (list.length) { return put(SENT, JSON.stringify(list.slice(-5))); } drop(SENT); return true; }

    function editor() { return window.tinymce ? window.tinymce.get('ticket-reply-editor') : null; }
    function chosenType() {
        var radio = form && form.querySelector('input[name="public_reply_type"]:checked');
        return radio ? known(radio.value) : '0';
    }
    function choose(type) {
        if (!form) { return; }
        var radio = form.querySelector('input[name="public_reply_type"][value="' + known(type) + '"]') || form.querySelector('input[name="public_reply_type"][value="0"]');
        if (!radio) { return; }
        radio.checked = true;
        radio.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function save() {
        var ed = editor();
        if (sending || !ed || !ed.initialized) { return; }
        var html = ed.getContent();
        if (empty(html)) {
            // Only what this tab wrote is removed: an older draft still waiting to be restored stays.
            if (mine !== null) { if (get(DRAFT) === mine) { drop(DRAFT); } mine = null; }
            return;
        }
        var value = JSON.stringify({ html: html, type: chosenType() });
        if (value === mine && get(DRAFT) !== null) { return; }
        mine = value;
        put(DRAFT, value);
    }

    // Restoring never throws away what is already in the editor, and two different types together become Internal.
    function restore(item) {
        var ed = editor();
        if (!ed) { return false; }
        var current = ed.getContent();
        if (empty(current)) {
            ed.setContent(item.html);
            choose(item.type);
        } else {
            ed.setContent(current + item.html);
            choose(chosenType() === known(item.type) ? item.type : '0');
        }
        return true;
    }

    function banner(name, item, onDone) {
        var box = document.getElementById('ticket-reply-' + name + '-banner');
        if (!box) { return; }
        box.style.display = item ? 'flex' : 'none';
        if (!item) { return; }
        box.querySelector('[data-draft-restore]').onclick = function () { if (restore(item)) { box.style.display = 'none'; onDone(true); save(); } };
        box.querySelector('[data-draft-discard]').onclick = function () { box.style.display = 'none'; onDone(false); };
    }

    function offerUnsent() {
        var list = sentList(), item = list.length ? list[list.length - 1] : null;
        banner('unsent', item ? { html: item.html, type: known(item.type) } : null, function () {
            writeSent(sentList().filter(function (x) { return x.token !== item.token; }));
            offerUnsent();
        });
    }

    // Text stored before the keys carried a person cannot be told apart, so it is offered to nobody and removed a week after it is first seen.
    try {
        var now = Date.now(), stamp = 'ticket_draft_old_keys_seen', first = parseInt(get(stamp) || '0', 10);
        var old = Object.keys(window.localStorage).filter(function (k) { return /^ticket_(draft|sent)_\d+$/.test(k); });
        if (old.length && !first) { put(stamp, String(now)); }
        else if (old.length && now - first > 7 * 86400000) { old.forEach(drop); drop(stamp); }
    } catch (e) { /* blocked storage */ }

    // What the server says it stored is finished with.
    writeSent(sentList().filter(function (x) { return stored.indexOf(x.token) === -1; }));
    offerUnsent();

    var waiting = get(DRAFT);
    var draft = parse(waiting);
    var hasDraft = !!(draft && !empty(draft.html));
    var carried = parseInt(get(CARRY) || '0', 10);
    drop(CARRY);
    function offerDraft() { banner('draft', hasDraft ? draft : null, function (restored) { if (!restored && get(DRAFT) === waiting) { drop(DRAFT); } }); }
    if (hasDraft && carried && Date.now() - carried < CARRY_MS) {
        var tries = 0, wait = window.setInterval(function () {
            var ed = editor();
            if (ed && ed.initialized) {
                window.clearInterval(wait);
                restore(draft);
                ed.setDirty(true);   // unsent text: really leaving the page asks
                save();
            } else if (++tries > 100) {
                window.clearInterval(wait);
                offerDraft();   // no editor after ten seconds: offer it the usual way
            }
        }, 100);
    } else {
        offerDraft();
    }

    // A folded composer (phones) opens when there is something to restore.
    if (form && ((draft && !empty(draft.html)) || sentList().length)) { form.dispatchEvent(new CustomEvent('draft-waiting')); }

    window.setInterval(save, 3000);
    window.addEventListener('pagehide', save);
    window.addEventListener('pageshow', function (e) { if (e.persisted) { sending = false; offerUnsent(); } });
    if (form) { form.addEventListener('change', function (e) { if (e.target.name === 'public_reply_type') { save(); } }); }

    // On document, so a confirmation that stopped the submit (e.defaultPrevented) has already had its say.
    document.addEventListener('submit', function (e) {
        if (e.defaultPrevented) { return; }
        if (e.target !== form) {   // another form (task, status, time): keep the reply as it is now
            save();
            if (e.target.method === 'post' && !e.target.target && mine !== null && get(DRAFT) === mine) {
                put(CARRY, String(Date.now()));
                window.onbeforeunload = null;   // the editor's "leave site?" guard: nothing is lost
            }
            return;
        }
        var ed = editor();
        var html = ed ? ed.getContent() : '';
        if (empty(html)) { return; }
        var token = Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
        var field = form.querySelector('input[name="reply_token"]');
        if (!field) { field = document.createElement('input'); field.type = 'hidden'; field.name = 'reply_token'; form.appendChild(field); }
        field.value = token;
        var list = sentList();
        list.push({ token: token, html: html, type: chosenType(), at: Date.now() });
        if (!writeSent(list)) { return; }   // storage full or blocked: leave the draft where it is
        // Drop the draft this tab wrote (it may be a few keystrokes behind what is being sent) or one with the same text; another tab's stays.
        var waitingNow = get(DRAFT), current = parse(waitingNow);
        if ((mine !== null && waitingNow === mine) || (current && current.html === html)) { drop(DRAFT); }
        mine = null;
        sending = true;
    });
})();
