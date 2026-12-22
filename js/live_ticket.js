/* Live ticket updates: SSE-driven status/reply notices + chat panel */
(function () {
    'use strict';

    var root = document.querySelector('[data-ticket-id]');
    if (!root || typeof EventSource === 'undefined') return;

    var ticketId = root.dataset.ticketId;
    var csrfToken = root.dataset.csrf;
    var userName = root.dataset.userName || '';
    var userId = root.dataset.userId || '0';
    var userType = root.dataset.userType || '';

    var repliesNotice = document.getElementById('ticket-replies-notice');
    var statusBadge = document.getElementById('ticketStatusBadge');
    var statusText = document.getElementById('ticket-status-text');
    var statusDot = document.getElementById('quickStatusColorDot');
    var statusSelect = document.getElementById('quickStatusSelect');

    var chatList = document.getElementById('ticket-chat-messages');
    var chatForm = document.getElementById('ticket-chat-form');
    var chatInput = document.getElementById('ticket-chat-input');

    function showReplyNotice(by) {
        if (!repliesNotice || repliesNotice.childElementCount) return;

        var alertBox = document.createElement('div');
        alertBox.className = 'alert alert-info d-flex justify-content-between align-items-center';

        var label = document.createElement('span');
        label.innerHTML = '<i class="fas fa-fw fa-sync-alt mr-2"></i>This ticket has new activity' + (by ? ' from ' + escapeHtml(by) : '') + '.';

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-sm btn-primary ml-3';
        btn.textContent = 'Refresh';
        btn.addEventListener('click', function () {
            location.reload();
        });

        alertBox.appendChild(label);
        alertBox.appendChild(btn);
        repliesNotice.appendChild(alertBox);
    }

    function updateStatus(data) {
        if (statusBadge) {
            statusBadge.textContent = data.status_name;
            statusBadge.style.backgroundColor = data.status_color;
        }
        var pillLabel = document.querySelector('#ticketStatusPill .ticket-status-label');
        if (pillLabel) {
            var pill = document.getElementById('ticketStatusPill');
            pillLabel.textContent = data.status_name;
            // .tk-pill paints from --pill (!important); an inline background-color is ignored.
            pill.style.removeProperty('background-color');
            pill.style.setProperty('--pill', /^#[0-9a-fA-F]{3}([0-9a-fA-F]{3}([0-9a-fA-F]{2})?)?$/.test(String(data.status_color)) ? data.status_color : '#6c757d');
            pill.setAttribute('aria-label', 'Ticket status: ' + data.status_name + '. Change status');
        }
        if (statusText) {
            statusText.textContent = data.status_name;
        }
        if (statusDot) {
            statusDot.style.backgroundColor = data.status_color;
        }
        if (statusSelect) {
            statusSelect.value = data.status_id;
            statusSelect.style.backgroundColor = data.status_color;
        }
    }

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    function formatTime(value) {
        var d = new Date((value || '').replace(' ', 'T'));
        if (isNaN(d.getTime())) return '';
        return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    }

    function appendChatMessage(data, isMine) {
        if (!chatList) return;

        if (data.chat_id && chatList.querySelector('[data-chat-id="' + data.chat_id + '"]')) {
            return;
        }

        var wrap = document.createElement('div');
        wrap.className = 'mb-2 d-flex ' + (isMine ? 'justify-content-end' : 'justify-content-start');
        if (data.chat_id) {
            wrap.dataset.chatId = data.chat_id;
        }

        var bubble = document.createElement('div');
        bubble.className = 'p-2 rounded ' + (isMine ? 'bg-primary text-white' : 'bg-light');
        bubble.style.maxWidth = '85%';

        var meta = document.createElement('div');
        meta.className = 'small';
        meta.style.opacity = '0.75';
        meta.textContent = (data.sender_name || '') + (data.created_at ? ' · ' + formatTime(data.created_at) : '');

        var body = document.createElement('div');
        body.style.whiteSpace = 'pre-wrap';
        body.textContent = data.message || '';

        bubble.appendChild(meta);
        bubble.appendChild(body);
        wrap.appendChild(bubble);
        chatList.appendChild(wrap);
        chatList.scrollTop = chatList.scrollHeight;
    }

    /* A live stream holds a PHP process on the server for as long as it is open, so only a tab somebody can see has one. A hidden tab closes it and asks
       once when it comes back; if the server has no stream free for this person, the page asks every 30 seconds instead. */
    var url = 'sse_ticket_stream.php?ticket_id=' + encodeURIComponent(ticketId);
    var es = null, timer = null, again = null, seen = null, wantPolling = false;

    function poll() {
        fetch(url + '&poll=1', { credentials: 'same-origin', headers: { 'X-Rivet-Background': '1' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (now) {
                if (!now) { return; }
                if (seen) {
                    if (now.status_id !== seen.status_id) { updateStatus(now); }
                    if (now.reply_id > seen.reply_id || now.chat_id > seen.chat_id) { showReplyNotice(''); }
                }
                seen = now;
            })
            .catch(function () { /* offline: the next round tries again */ });
    }

    function stop() {
        if (es) { es.close(); es = null; }
        if (timer) { clearInterval(timer); timer = null; }
        if (again) { clearTimeout(again); again = null; }
    }

    function connect() {
        stop();
        if (document.hidden) { return; }
        if (wantPolling) {
            timer = setInterval(poll, 30000);
            again = setTimeout(function () { wantPolling = false; poll(); connect(); }, 180000);
            return;
        }
        es = new EventSource(url);

        es.onmessage = function (event) {
            var data;
            try {
                data = JSON.parse(event.data);
            } catch (e) {
                return;
            }

            if (data.type === 'status') {
                updateStatus(data);
                if (seen) { seen.status_id = data.status_id; }
            } else if (data.type === 'reply') {
                showReplyNotice(data.by);
            } else if (data.type === 'chat') {
                var isMine = String(data.sender_id) === String(userId) && data.sender_type === userType;
                appendChatMessage(data, isMine);
                if (seen && data.chat_id > seen.chat_id) { seen.chat_id = Number(data.chat_id); }
            }
        };
        es.onerror = function (event) {
            // A stream that simply ends reconnects by itself. One that was refused is closed for good, and one that says it cannot work (the server sends
            // "event: error", for example without Redis) would only reconnect to hear it again: both fall back to asking, and try a stream again later.
            if (es && (es.readyState === EventSource.CLOSED || (event && event.data !== undefined))) {
                wantPolling = true;
                connect();
            }
        };
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) { stop(); return; }
        poll();
        wantPolling = false;
        connect();
    });
    window.addEventListener('pagehide', stop);

    /* Two ways in, one per side of the app. The AGENT page still sets
       window.__ticketChatHistory from a nonced inline <script>. The PORTAL has no
       nonce, so client/ticket.php ships the same array as a
       <script type="application/json"> data block instead - never executed, so
       script-src does not apply to it - and it is parsed here. */
    function ticketChatHistory() {
        if (window.__ticketChatHistory) {
            return window.__ticketChatHistory;
        }
        var node = document.getElementById('ticket-chat-history');
        if (!node) {
            return [];
        }
        try {
            return JSON.parse(node.textContent) || [];
        } catch (err) {
            return [];
        }
    }

    ticketChatHistory().forEach(function (data) {
        var isMine = String(data.sender_id) === String(userId) && data.sender_type === userType;
        appendChatMessage(data, isMine);
    });

    poll();
    connect();

    if (chatForm && chatInput) {
        chatForm.addEventListener('submit', function (e) {
            e.preventDefault();

            var message = chatInput.value.trim();
            if (!message) return;

            var formData = new FormData();
            formData.append('add_ticket_chat_message', '1');
            formData.append('ticket_id', ticketId);
            formData.append('message', message);
            formData.append('csrf_token', csrfToken);

            chatInput.disabled = true;

            /* X-Requested-With is what tells the server side this caller wants JSON.
               Without it a FormData fetch sends a wildcard Accept header, so any
               handler that answers an error with a rendered page - the read-only
               portal-preview gate is the live example - hands back HTML, r.json()
               chokes on it, and the box just goes quiet with no reason given. */
            fetch('post.php', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(function (r) { return r.json(); })
                .then(function (resp) {
                    if (resp.ok) {
                        if (seen && resp.id > seen.chat_id) { seen.chat_id = Number(resp.id); }
                        appendChatMessage({
                            chat_id: resp.id,
                            message: message,
                            sender_name: userName,
                            created_at: new Date().toISOString().slice(0, 19).replace('T', ' ')
                        }, true);
                        chatInput.value = '';
                    }
                })
                .catch(function () {
                    // Refused, offline, or not JSON. Say so rather than swallowing it -
                    // the message was NOT sent and the input still holds the only copy.
                    if (typeof window.toastr !== 'undefined') {
                        window.toastr.error('That message could not be sent.');
                    } else {
                        // The client portal loads no toast library. The typed message is
                        // still sitting in the input either way - nothing is lost, and the
                        // console says why for anyone looking.
                        if (window.console) { console.warn('Chat message was not sent.'); }
                    }
                })
                .finally(function () {
                    chatInput.disabled = false;
                    chatInput.focus();
                });
        });
    }
})();
