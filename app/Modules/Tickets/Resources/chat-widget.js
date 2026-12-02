/*!
 * LaunchKit website chat widget. Served at /chat-widget.js. Every chat becomes a ticket.
 *
 * This site:          added automatically when Website chat is on (Integrations).
 * Other site/Next.js: <script src="https://api.client.com/chat-widget.js" defer></script>
 *                     (that domain must be in CORS_ALLOWED_ORIGINS of LaunchKit).
 *
 * No framework, no cookies. The visitor's chat token lives in localStorage. Everything shown is
 * text (never HTML from the server). Styles are isolated in a shadow root.
 */
(function () {
    'use strict';
    if (window.__lkChat) return;
    window.__lkChat = true;

    var script = document.currentScript;
    var base = (script && script.dataset.api) || (script ? new URL(script.src, location.href).origin : location.origin);
    var api = base.replace(/\/$/, '') + '/api/v1/content/chat';
    var storeKey = 'lk-chat:' + base;

    var state = load();
    var cfg = null;
    var open = false;
    var timer = null;
    var busy = false;

    function load() {
        try { return JSON.parse(localStorage.getItem(storeKey)) || {}; } catch (e) { return {}; }
    }
    function save() {
        try { localStorage.setItem(storeKey, JSON.stringify(state)); } catch (e) { /* private mode */ }
    }

    function request(method, path, body) {
        var headers = { Accept: 'application/json' };
        if (body) headers['Content-Type'] = 'application/json';
        if (state.token) headers['X-Chat-Token'] = state.token;
        return fetch(api + path, { method: method, headers: headers, body: body ? JSON.stringify(body) : undefined, credentials: 'omit' })
            .then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (json) { return { status: res.status, ok: res.ok, json: json }; });
            });
    }

    // ------------------------------------------------------------------ UI
    var host = document.createElement('div');
    host.id = 'lk-chat';
    var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;

    function el(tag, attrs, text) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) { node.setAttribute(k, attrs[k]); });
        if (text != null) node.textContent = text;
        return node;
    }

    function css(color) {
        return [
            ':host{all:initial}',
            '*{box-sizing:border-box;font-family:-apple-system,"Segoe UI",Roboto,Arial,sans-serif}',
            '.bubble{position:fixed;right:20px;bottom:20px;width:58px;height:58px;border-radius:50%;border:0;cursor:pointer;background:' + color + ';color:#fff;box-shadow:0 8px 24px rgba(0,0,0,.18);display:flex;align-items:center;justify-content:center;z-index:2147483000;transition:transform .15s}',
            '.bubble:hover{transform:scale(1.06)}',
            '.bubble svg{width:26px;height:26px}',
            '.dot{position:absolute;top:2px;right:2px;min-width:20px;height:20px;padding:0 6px;border-radius:10px;background:#ef4444;color:#fff;font-size:12px;font-weight:700;line-height:20px;text-align:center;display:none}',
            '.panel{position:fixed;right:20px;bottom:90px;width:370px;max-width:calc(100vw - 24px);height:560px;max-height:calc(100vh - 110px);background:#fff;border-radius:16px;box-shadow:0 16px 48px rgba(0,0,0,.2);display:none;flex-direction:column;overflow:hidden;z-index:2147483000;color:#1f2937}',
            '.panel.open{display:flex}',
            '.head{background:' + color + ';color:#fff;padding:16px 18px;display:flex;align-items:center;justify-content:space-between}',
            '.head b{font-size:16px}.head small{display:block;opacity:.85;font-size:12px;margin-top:2px}',
            '.x{background:transparent;border:0;color:#fff;font-size:22px;cursor:pointer;line-height:1;padding:4px}',
            '.tools{display:flex;align-items:center;gap:4px}',
            '.new{background:rgba(255,255,255,.18);border:0;color:#fff;font-size:12px;font-weight:600;border-radius:8px;padding:5px 9px;cursor:pointer}',
            '.new:hover{background:rgba(255,255,255,.3)}',
            '.ended{padding:16px;border-top:1px solid #e5e7eb;background:#fff;text-align:center;font-size:14px;color:#4b5563}',
            '.ended .send{margin-top:10px;width:100%}',
            '.body{flex:1;overflow-y:auto;padding:16px;background:#f8fafc;display:flex;flex-direction:column;gap:10px}',
            '.msg{max-width:82%;padding:9px 12px;border-radius:14px;font-size:14px;line-height:1.45;white-space:pre-wrap;word-wrap:break-word}',
            '.msg small{display:block;font-size:11px;opacity:.7;margin-bottom:2px}',
            '.visitor{align-self:flex-end;background:' + color + ';color:#fff;border-bottom-right-radius:4px}',
            '.agent{align-self:flex-start;background:#fff;border:1px solid #e5e7eb;border-bottom-left-radius:4px}',
            '.note{font-size:12px;color:#6b7280;text-align:center}',
            '.form{padding:14px 16px;border-top:1px solid #e5e7eb;display:flex;flex-direction:column;gap:8px;background:#fff}',
            'input,textarea{width:100%;border:1px solid #d1d5db;border-radius:10px;padding:9px 11px;font-size:14px;outline:none;resize:none;color:#111827;background:#fff}',
            'input:focus,textarea:focus{border-color:' + color + ';box-shadow:0 0 0 3px ' + color + '22}',
            '.row{display:flex;gap:8px;align-items:flex-end}',
            '.send{border:0;border-radius:10px;background:' + color + ';color:#fff;font-weight:600;font-size:14px;padding:10px 16px;cursor:pointer;white-space:nowrap}',
            '.send:disabled{opacity:.6;cursor:default}',
            '.err{color:#b91c1c;font-size:12px;min-height:0}',
            '.hp{position:absolute;left:-9999px;width:1px;height:1px;opacity:0}',
            '@media (max-width:480px){.panel{right:12px;left:12px;width:auto;bottom:84px;height:calc(100vh - 100px)}}'
        ].join('');
    }

    var bubble, dot, panel, body, form, errorBox, newChat;

    function build() {
        var style = el('style');
        style.textContent = css(cfg.color || '#2563eb');
        root.appendChild(style);

        bubble = el('button', { class: 'bubble', type: 'button', 'aria-label': cfg.title });
        bubble.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>';
        dot = el('span', { class: 'dot' });
        bubble.appendChild(dot);

        panel = el('div', { class: 'panel', role: 'dialog', 'aria-label': cfg.title });
        var head = el('div', { class: 'head' });
        var title = el('div');
        title.appendChild(el('b', {}, cfg.title));
        title.appendChild(el('small', {}, cfg.site));
        var close = el('button', { class: 'x', type: 'button', 'aria-label': 'Close' }, '×');
        newChat = el('button', { class: 'new', type: 'button', title: 'Start a new conversation' }, '+ New chat');
        var tools = el('div', { class: 'tools' });
        tools.appendChild(newChat);
        tools.appendChild(close);
        head.appendChild(title);
        head.appendChild(tools);
        body = el('div', { class: 'body', 'aria-live': 'polite' });
        form = el('form', { class: 'form' });
        panel.appendChild(head);
        panel.appendChild(body);
        panel.appendChild(form);

        root.appendChild(panel);
        root.appendChild(bubble);
        document.body.appendChild(host);

        bubble.addEventListener('click', function () { toggle(!open); });
        close.addEventListener('click', function () { toggle(false); });
        newChat.addEventListener('click', startOver);
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && open) toggle(false); });

        render();
        schedule();
    }

    function toggle(value) {
        open = value;
        panel.classList.toggle('open', open);
        if (open) {
            state.seen = state.lastId || 0;
            save();
            badge(0);
            poll();
            var first = form.querySelector('textarea') || form.querySelector('input:not(.hp)');
            if (first) setTimeout(function () { first.focus(); }, 50);
        }
        schedule();
    }

    function badge(n) {
        dot.textContent = n > 9 ? '9+' : String(n);
        dot.style.display = n > 0 ? 'block' : 'none';
    }

    function addMessage(m) {
        var node = el('div', { class: 'msg ' + (m.from === 'visitor' ? 'visitor' : 'agent') });
        if (m.from !== 'visitor') node.appendChild(el('small', {}, m.name));
        node.appendChild(document.createTextNode(m.text));
        body.appendChild(node);
    }

    function render() {
        body.textContent = '';
        form.textContent = '';
        body.appendChild(el('div', { class: 'msg agent' }, cfg.greeting));
        (state.messages || []).forEach(addMessage);
        body.scrollTop = body.scrollHeight;

        errorBox = el('div', { class: 'err' });
        newChat.style.display = state.token ? '' : 'none';
        form.style.display = '';
        var oldEnded = panel.querySelector('.ended');
        if (oldEnded) oldEnded.remove();

        if (state.token && state.ended) {
            // Staff resolved / closed it: the next question is a new chat (and a new ticket).
            form.style.display = 'none';
            var ended = el('div', { class: 'ended' });
            ended.appendChild(el('div', {}, 'This conversation has ended. Thanks for chatting with us!'));
            var again = el('button', { class: 'send', type: 'button' }, 'Start a new chat');
            again.addEventListener('click', startOver);
            ended.appendChild(again);
            panel.appendChild(ended);
            return;
        }

        if (!state.token) {
            var name = el('input', { name: 'name', placeholder: 'Your name', required: '', maxlength: '100', autocomplete: 'name' });
            var email = el('input', { name: 'email', type: 'email', placeholder: 'Your email (for our reply)', required: '', maxlength: '255', autocomplete: 'email' });
            // Coming back for a new question: we already know who they are.
            if (state.name) name.value = state.name;
            if (state.email) email.value = state.email;
            var text = el('textarea', { name: 'message', rows: '3', placeholder: 'Type your message…', required: '', maxlength: '5000' });
            var hp = el('input', { name: 'website', class: 'hp', tabindex: '-1', autocomplete: 'off', 'aria-hidden': 'true' });
            var send = el('button', { class: 'send', type: 'submit' }, 'Start chat');
            [name, email, text, hp, errorBox, send].forEach(function (n) { form.appendChild(n); });
            form.onsubmit = function (e) {
                e.preventDefault();
                if (busy) return;
                busy = true; send.disabled = true; errorBox.textContent = '';
                request('POST', '/start', { name: name.value, email: email.value, message: text.value, page: location.pathname, website: hp.value })
                    .then(function (r) {
                        if (!r.ok) throw r;
                        state = { token: r.json.token, messages: r.json.messages || [], name: name.value, email: email.value, ended: false };
                        state.lastId = lastId(state.messages);
                        state.seen = state.lastId;
                        save();
                        render();
                        schedule();
                    })
                    .catch(function (r) { errorBox.textContent = friendly(r); })
                    .then(function () { busy = false; send.disabled = false; });
            };
        } else {
            var row = el('div', { class: 'row' });
            var box = el('textarea', { rows: '2', placeholder: 'Write a message…', maxlength: '5000', 'aria-label': 'Message' });
            var btn = el('button', { class: 'send', type: 'submit' }, 'Send');
            row.appendChild(box); row.appendChild(btn);
            form.appendChild(row);
            form.appendChild(errorBox);
            box.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.onsubmit(e); }
            });
            form.onsubmit = function (e) {
                e.preventDefault();
                var value = box.value.trim();
                if (!value || busy) return;
                busy = true; btn.disabled = true; errorBox.textContent = '';
                request('POST', '/messages?after=' + (state.lastId || 0), { body: value })
                    .then(function (r) {
                        if (r.status === 404) return reset();
                        if (r.status === 409) { state.ended = true; save(); render(); return schedule(); }
                        if (!r.ok) throw r;
                        box.value = '';
                        merge(r.json.messages || []);
                    })
                    .catch(function (r) { errorBox.textContent = friendly(r); })
                    .then(function () { busy = false; btn.disabled = false; box.focus(); });
            };
        }
    }

    function lastId(list) {
        return list.reduce(function (max, m) { return Math.max(max, m.id); }, 0);
    }

    function merge(list) {
        var known = {};
        (state.messages || []).forEach(function (m) { known[m.id] = true; });
        var fresh = list.filter(function (m) { return !known[m.id]; });
        if (!fresh.length) return;
        state.messages = (state.messages || []).concat(fresh).slice(-200);
        state.lastId = lastId(state.messages);
        fresh.forEach(addMessage);
        body.scrollTop = body.scrollHeight;
        if (open) state.seen = state.lastId;
        else badge(state.messages.filter(function (m) { return m.id > (state.seen || 0) && m.from === 'agent'; }).length);
        save();
    }

    function poll() {
        if (!state.token || document.hidden) return;
        request('GET', '/messages?after=' + (state.lastId || 0))
            .then(function (r) {
                if (r.status === 404) return reset();
                if (!r.ok) return;
                merge(r.json.messages || []);
                if (!!r.json.ended !== !!state.ended) {
                    state.ended = !!r.json.ended;
                    save();
                    render();
                    schedule();
                }
            })
            .catch(function () { /* offline: try again next tick */ });
    }

    // Open: every 4 s. Closed: every 30 s (for the unread badge). Nothing until a chat exists.
    function schedule() {
        clearInterval(timer);
        if (!state.token || state.ended) return;
        timer = setInterval(poll, open ? 4000 : 30000);
    }

    function reset() {
        state = { name: state.name, email: state.email };
        save();
        render();
        schedule();
    }

    // "New chat" / "Start a new chat": forget this conversation (it stays in the admin), keep name + email.
    function startOver() {
        reset();
        badge(0);
        var box = form.querySelector('textarea');
        if (box) box.focus();
    }

    function friendly(r) {
        if (r && r.status === 422 && r.json && r.json.errors) {
            var first = Object.keys(r.json.errors)[0];
            return r.json.errors[first][0];
        }
        if (r && r.status === 429) return 'Too many messages. Please wait a minute.';
        return 'Could not send. Please check your connection and try again.';
    }

    fetch(api + '/config', { headers: { Accept: 'application/json' }, credentials: 'omit' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (json) {
            if (!json || !json.data || !json.data.enabled) return;
            cfg = json.data;
            if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', build);
            else build();
        })
        .catch(function () { /* chat unavailable: show nothing */ });

    document.addEventListener('visibilitychange', function () { if (!document.hidden && open) poll(); });
})();
