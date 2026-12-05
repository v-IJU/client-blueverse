/*!
 * LaunchKit website chat widget. Served at /chat-widget.js. Every chat becomes a ticket.
 *
 * This site:          added automatically when Website chat is on (Integrations).
 * Other site/Next.js: <script src="https://api.client.com/chat-widget.js" defer></script>
 *                     (that domain must be in CORS_ALLOWED_ORIGINS of LaunchKit).
 *
 * Bot (Integrations › Website chat › Bot): buttons, FAQ search and lookups answer first; "Talk to a
 * person" starts a real chat with the bot conversation attached. Per-page menus:
 *   <script src=".../chat-widget.js" data-context="school-12" defer></script>
 *
 * Next.js / SPA (one script in the layout, context per route):
 *   window.LaunchKitChat.setContext('school-12'); window.LaunchKitChat.open(); .close()
 *
 * Realtime: polls every 4 s (open) / 30 s. When LaunchKit runs Reverb (BROADCAST_CONNECTION=reverb),
 * it also listens on a WebSocket and polls only every 30 s as a safety net (WEBSITE_CHAT.md §14).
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
    var context = (script && script.dataset.context) || '';

    var state = load();
    var cfg = null;
    var open = false;
    var timer = null;
    var busy = false;
    var openWhenReady = false;
    var pageTitle = '', flashing = false;   // tab title while a reply is unread
    var ws = null, wsReady = false, wsChannel = null, wsRetry = 0, wsTimer = null;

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
            '.chips{display:flex;flex-wrap:wrap;gap:6px;align-self:flex-start;max-width:100%}',
            '.chip{border:1px solid ' + color + ';color:' + color + ';background:#fff;border-radius:999px;padding:6px 12px;font-size:13px;cursor:pointer;text-align:left;text-decoration:none;line-height:1.3}',
            '.chip:hover{background:' + color + ';color:#fff}',
            '.chip:disabled{opacity:.5;cursor:default}',
            '.typing{align-self:flex-start;font-size:12px;color:#6b7280}',
            '.link{background:none;border:0;color:#6b7280;font-size:12px;cursor:pointer;padding:0;text-align:left}',
            'label{font-size:12px;color:#4b5563;margin-bottom:-4px}',
            '.hp{position:absolute;left:-9999px;width:1px;height:1px;opacity:0}',
            // Phones: full width, dynamic viewport height (keyboard), 16px inputs so iOS doesn't zoom in.
            '@media (max-width:480px){.panel{right:12px;left:12px;width:auto;bottom:84px;height:calc(100vh - 100px);height:calc(100dvh - 100px);max-height:none}input,textarea{font-size:16px}}'
        ].join('');
    }

    var bubble, dot, panel, body, form, errorBox, newChat;

    function build() {
        var style = el('style');
        style.textContent = css(cfg.color || '#2563eb');
        root.appendChild(style);

        bubble = el('button', { class: 'bubble', type: 'button', 'aria-label': cfg.title, 'aria-expanded': 'false' });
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
        realtime();
        if (openWhenReady) toggle(true);
    }

    function toBottom() {
        setTimeout(function () { body.scrollTop = body.scrollHeight; }, 0);
    }

    function toggle(value) {
        open = value;
        panel.classList.toggle('open', open);
        bubble.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            refreshBot();
            toBottom();
            restoreTitle();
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
        var botLog = (state.bot && state.bot.log) || [];
        if (!botLog.length) body.appendChild(el('div', { class: 'msg agent' }, cfg.greeting));
        botLog.forEach(function (m) { addMessage({ from: m.from, name: cfg.bot_name || 'Assistant', text: m.text }); });
        (state.messages || []).forEach(addMessage);
        body.scrollTop = body.scrollHeight;

        errorBox = el('div', { class: 'err' });
        toBottom();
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

        if (!state.token && cfg.bot && state.mode !== 'handoff') {
            renderBot();
        } else if (!state.token) {
            var handoffForm = state.mode === 'handoff' && state.bot && state.bot.form;
            if (handoffForm) form.appendChild(el('div', { class: 'note' }, 'Your details for our team:'));
            var extra = handoffForm ? fieldInputs(handoffForm.fields) : [];
            var name = el('input', { name: 'name', placeholder: 'Your name', required: '', maxlength: '100', autocomplete: 'name' });
            var email = el('input', { name: 'email', type: 'email', placeholder: 'Your email (for our reply)', required: '', maxlength: '255', autocomplete: 'email' });
            // Coming back for a new question: we already know who they are.
            if (state.name) name.value = state.name;
            if (state.email) email.value = state.email;
            var text = el('textarea', { name: 'message', rows: handoffForm ? '2' : '3', placeholder: handoffForm ? 'Anything else? (optional)' : 'Type your message…', maxlength: '5000' });
            if (!handoffForm) text.setAttribute('required', '');
            // Coming from the bot after a question it couldn't answer: start with that question.
            if (!handoffForm && state.bot && state.bot.missed) text.value = state.bot.missed;
            var hp = el('input', { name: 'website', class: 'hp', tabindex: '-1', autocomplete: 'off', 'aria-hidden': 'true' });
            var send = el('button', { class: 'send', type: 'submit' }, handoffForm ? 'Send' : 'Start chat');
            extra.forEach(function (n) { form.appendChild(n); });
            [name, email, text, hp, errorBox].forEach(function (n) { form.appendChild(n); });
            if (cfg.reply_time) form.appendChild(el('div', { class: 'note' }, '⏱ ' + cfg.reply_time));
            form.appendChild(send);
            if (cfg.bot) {
                var back = el('button', { class: 'link', type: 'button' }, '← Back to the assistant');
                back.addEventListener('click', function () { state.mode = null; if (state.bot) { state.bot.form = null; state.bot.reply = null; } save(); render(); });   // back at the main menu
                form.appendChild(back);
            }
            form.onsubmit = function (e) {
                e.preventDefault();
                if (busy) return;
                busy = true; send.disabled = true; errorBox.textContent = '';
                request('POST', '/start', {
                    name: name.value, email: email.value, message: text.value, page: location.pathname, website: hp.value,
                    context: context || undefined,
                    node: handoffForm ? handoffForm.node : undefined,
                    fields: handoffForm ? values(extra) : undefined,
                    transcript: botLog.length ? botLog.slice(-60).map(function (m) { return { from: m.from, text: m.text.slice(0, 2000) }; }) : undefined
                })
                    .then(function (r) {
                        if (!r.ok) throw r;
                        state = { token: r.json.token, messages: r.json.messages || [], name: name.value, email: email.value, ended: false, bot: { log: botLog }, channel: r.json.channel || null };
                        state.lastId = lastId(state.messages);
                        state.seen = state.lastId;
                        save();
                        render();
                        schedule();
                        realtime();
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
                request('POST', '/messages?after=' + (state.lastId || 0) + '&seen=' + (state.seen || 0), { body: value })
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

    // ------------------------------------------------------------------ bot

    function renderBot() {
        if (!state.bot || !state.bot.reply) {
            body.appendChild(el('div', { class: 'typing' }, '…'));
            state.bot = state.bot || { log: [] };
            state.bot.node = 'main';
            return botCall('GET', '/bot?node=main' + ctx('&'));
        }
        var reply = state.bot.reply;
        var chips = el('div', { class: 'chips' });
        (reply.buttons || []).forEach(function (b) {
            var chip;
            if (b.url) {
                chip = el('a', { class: 'chip', href: b.url, target: '_blank', rel: 'noopener' }, b.label);
            } else {
                chip = el('button', { class: 'chip', type: 'button' }, b.label);
                chip.addEventListener('click', function () { press(b); });
            }
            chips.appendChild(chip);
        });
        if (chips.childNodes.length) body.appendChild(chips);
        body.scrollTop = body.scrollHeight;

        var input = reply.input || {};
        if (input.type === 'form') {
            // A lookup (webhook / project action) asks a few things, then answers here.
            var inputs = fieldInputs(input.fields || []);
            var go = el('button', { class: 'send', type: 'submit' }, 'Check');
            inputs.forEach(function (n) { form.appendChild(n); });
            form.appendChild(errorBox);
            form.appendChild(go);
            form.onsubmit = function (e) {
                e.preventDefault();
                if (busy) return;
                state.bot.node = null;
                log('visitor', inputs.filter(function (i) { return i.name; }).map(function (i) { return i.value; }).join(' · '));
                botCall('POST', '/bot/run', { node: input.node, fields: values(inputs), context: context || undefined });
            };
            if (inputs[1]) setTimeout(function () { inputs[1].focus(); }, 50);
            return;
        }

        var row = el('div', { class: 'row' });
        var box = el('input', { placeholder: 'Ask a question…', maxlength: '300', 'aria-label': 'Ask a question' });
        var btn = el('button', { class: 'send', type: 'submit' }, 'Ask');
        row.appendChild(box); row.appendChild(btn);
        form.appendChild(row);
        form.appendChild(errorBox);
        form.onsubmit = function (e) {
            e.preventDefault();
            var q = box.value.trim();
            if (!q || busy) return;
            log('visitor', q, true);
            state.bot.query = q;
            state.bot.node = null;
            botCall('POST', '/bot/search', { q: q, context: context || undefined });
        };
    }

    function press(b) {
        if (busy) return;
        if (b.id === 'handoff') log('visitor', b.label);
        else log('visitor', b.label);
        var q = state.bot.query ? '&q=' + encodeURIComponent(state.bot.query) : '';
        // Feedback buttons are not re-openable (that would count the 👍 twice).
        state.bot.node = /^(yes|no):/.test(b.id) ? null : b.id;
        botCall('GET', '/bot?node=' + encodeURIComponent(b.id) + ctx('&') + q);
    }

    function botCall(method, path, payload) {
        busy = true;
        if (errorBox) errorBox.textContent = '';
        return request(method, path, payload)
            .then(function (r) {
                if (!r.ok) throw r;
                var reply = r.json.data || {};
                state.bot = state.bot || { log: [] };
                if (reply.text) log('bot', reply.text);
                if (path === '/bot/search') state.bot.missed = reply.faq || (reply.buttons || []).some(function (b) { return b.id && b.id.indexOf('f:') === 0; }) ? null : payload.q;
                if (reply.input && reply.input.type === 'form' && reply.input.ticket) {
                    // "Collect details": their answers + name/email become the ticket.
                    state.bot.form = reply.input;
                    state.mode = 'handoff';
                } else if (reply.handoff) {
                    state.bot.form = null;
                    state.mode = 'handoff';
                }
                state.bot.reply = reply;
                save();
            })
            .catch(function (r) {
                if (!state.bot || !state.bot.reply) {
                    // Bot not reachable: the plain chat form still works.
                    cfg.bot = false;
                } else if (errorBox) {
                    errorBox.textContent = friendly(r);
                }
            })
            .then(function () { busy = false; render(); });
    }

    /*
     * The menu the visitor sees is kept in localStorage. Each time the panel opens, ask the server for
     * the same menu again, so buttons / FAQs added in the admin show at once (not the copy from an
     * earlier visit). Answers to typed questions / lookups aren't re-asked: they stay as they were.
     */
    function refreshBot() {
        if (state.token || !cfg.bot || state.mode === 'handoff' || busy || !state.bot || !state.bot.reply || !state.bot.node) return;
        request('GET', '/bot?node=' + encodeURIComponent(state.bot.node) + ctx('&'))
            .then(function (r) {
                if (!r.ok || !r.json.data || busy || state.mode === 'handoff') return;
                state.bot.reply = r.json.data;
                save();
                // Never redraw under a visitor who already started typing (slow server: the answer comes late).
                var typing = Array.prototype.some.call(form.querySelectorAll('input:not(.hp), textarea'), function (i) { return i.value.trim() !== ''; });
                if (!typing) render();
            })
            .catch(function () { /* offline: keep what we have */ });
    }

    function log(from, text, typed) {
        state.bot = state.bot || { log: [] };
        state.bot.log = (state.bot.log || []).concat([{ from: from, text: String(text), typed: !!typed }]).slice(-60);
        save();
    }

    function fieldInputs(fields) {
        var nodes = [];
        fields.forEach(function (f) {
            nodes.push(el('label', {}, f.label + (f.required ? ' *' : '')));
            var input = el(f.type === 'textarea' ? 'textarea' : 'input', { name: f.name, maxlength: '500', 'aria-label': f.label });
            if (f.type !== 'textarea') input.setAttribute('type', f.type || 'text');
            else input.setAttribute('rows', '2');
            if (f.required) input.setAttribute('required', '');
            if (f.type === 'email' && state.email) input.value = state.email;
            nodes.push(input);
        });
        return nodes;
    }

    function values(nodes) {
        var out = {};
        nodes.forEach(function (n) { if (n.name) out[n.name] = n.value; });
        return out;
    }

    function ctx(prefix) {
        return context ? prefix + 'context=' + encodeURIComponent(context) : '';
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
        var looking = open && !document.hidden;
        if (looking) {
            state.seen = state.lastId;
            // Tell LaunchKit straight away that the reply was seen (they may close the tab soon).
            if (fresh.some(function (m) { return m.from === 'agent'; })) setTimeout(poll, 300);
        }
        var unread = state.messages.filter(function (m) { return m.id > (state.seen || 0) && m.from === 'agent'; }).length;
        if (!open) badge(unread);
        // Visitor on another tab / panel closed: show it in the tab title too.
        if (unread && (document.hidden || !open)) {
            if (!flashing) { pageTitle = document.title; flashing = true; }
            document.title = '(' + unread + ') New message · ' + pageTitle;
        }
        save();
    }

    function poll() {
        if (!state.token) return;
        // "seen": what the visitor has really looked at, so unseen replies can be emailed later.
        request('GET', '/messages?after=' + (state.lastId || 0) + '&seen=' + (state.seen || 0))
            .then(function (r) {
                if (r.status === 404) return reset();
                if (!r.ok) return;
                merge(r.json.messages || []);
                if (r.json.channel && r.json.channel !== state.channel) {
                    state.channel = r.json.channel;
                    save();
                    realtime();
                }
                if (!!r.json.ended !== !!state.ended) {
                    state.ended = !!r.json.ended;
                    save();
                    render();
                    schedule();
                    realtime();
                }
            })
            .catch(function () { /* offline: try again next tick */ });
    }

    // Open and visible: every 4 s. Closed panel / other tab / WebSocket connected: every 30 s (safety
    // net: the socket says when to fetch). Nothing before a chat exists or after it ended.
    function schedule() {
        clearInterval(timer);
        if (!state.token || state.ended) return;
        timer = setInterval(poll, open && !document.hidden && !wsReady ? 4000 : 30000);
    }

    // ------------------------------------------------------------------ WebSocket (Reverb, optional)
    // Pusher protocol on a public channel named after the chat (unguessable). Messages carry no
    // content, only "fetch now": the text still comes from /messages with the chat token.
    function realtime() {
        var rt = cfg && cfg.realtime;
        if (!rt || !window.WebSocket || !state.token || state.ended || !state.channel) return closeSocket();
        if (ws && wsChannel === state.channel) return;
        closeSocket();
        wsChannel = state.channel;
        try {
            ws = new WebSocket((rt.tls ? 'wss' : 'ws') + '://' + rt.host + ':' + rt.port + '/app/' + encodeURIComponent(rt.key) + '?protocol=7&client=lk-chat&version=1.0');
        } catch (e) { ws = null; return; }
        ws.onmessage = function (e) {
            var m;
            try { m = JSON.parse(e.data); } catch (x) { return; }
            if (m.event === 'pusher:connection_established') {
                ws.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel: wsChannel } }));
            } else if (m.event === 'pusher_internal:subscription_succeeded') {
                wsReady = true; wsRetry = 0; schedule(); poll();
            } else if (m.event === 'pusher:ping') {
                ws.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
            } else if (m.event === 'ticket.updated') {
                poll();
            }
        };
        ws.onclose = function () {
            ws = null; wsReady = false; schedule();
            // Reverb restarting / offline: polling carries on; try again with back-off (2 s … 60 s).
            clearTimeout(wsTimer);
            wsTimer = setTimeout(realtime, Math.min(60000, 2000 * Math.pow(2, wsRetry++)));
        };
    }

    function restoreTitle() {
        if (flashing) { document.title = pageTitle; flashing = false; }
    }

    function closeSocket() {
        clearTimeout(wsTimer);
        if (ws) { ws.onclose = null; try { ws.close(); } catch (e) { /* already closed */ } }
        ws = null; wsReady = false; wsChannel = null;
    }

    function reset() {
        state = { name: state.name, email: state.email };   // bot starts again at the main menu
        save();
        closeSocket();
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

    document.addEventListener('visibilitychange', function () {
        if (!cfg || !panel) return;
        if (!document.hidden) {
            if (open) { poll(); state.seen = state.lastId || 0; save(); restoreTitle(); }
        }
        schedule();
    });

    // For single-page sites (Next.js): one script in the layout, menu context per route.
    window.LaunchKitChat = {
        open: function () { if (panel) toggle(true); else openWhenReady = true; },
        close: function () { if (panel) toggle(false); openWhenReady = false; },
        setContext: function (value) {
            value = value ? String(value) : '';
            if (value === context) return;
            context = value;
            if (state.bot && !state.token) { state.bot.reply = null; state.bot.node = null; save(); }
            if (panel && !state.token && state.mode !== 'handoff') render();
        }
    };
})();
