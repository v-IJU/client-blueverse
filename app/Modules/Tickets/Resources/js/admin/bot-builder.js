// Integrations › Website chat › Bot page:
//   [data-bot-preview]  the live preview: talks to the real bot (admin endpoint, nothing logged)
//   [data-bot-editor]   "How this button looks" while editing a button
// Everything is drawn with textContent: bot texts are never HTML.

const h = (tag, cls, text) => {
    const el = document.createElement(tag);
    if (cls) el.className = cls;
    if (text != null) el.textContent = text;
    return el;
};

const STYLE = `
.lkb{display:flex;flex-direction:column;height:520px;background:#f8fafc;border-radius:0 0 .5rem .5rem;overflow:hidden}
.lkb-head{background:var(--bot-color);color:#fff;padding:12px 16px;font-weight:600}
.lkb-head small{display:block;font-weight:400;opacity:.85;font-size:12px}
.lkb-body{flex:1;overflow-y:auto;padding:14px;display:flex;flex-direction:column;gap:8px}
.lkb-msg{max-width:85%;padding:8px 11px;border-radius:12px;font-size:13.5px;line-height:1.45;white-space:pre-wrap;word-wrap:break-word}
.lkb-msg small{display:block;font-size:11px;opacity:.7}
.lkb-bot{align-self:flex-start;background:#fff;border:1px solid #e5e7eb;border-bottom-left-radius:4px;color:#1f2937}
.lkb-me{align-self:flex-end;background:var(--bot-color);color:#fff;border-bottom-right-radius:4px}
.lkb-chips{display:flex;flex-wrap:wrap;gap:6px}
.lkb-chip{border:1px solid var(--bot-color);color:var(--bot-color);background:#fff;border-radius:999px;padding:4px 11px;font-size:12.5px;cursor:pointer;text-decoration:none;line-height:1.3}
.lkb-chip:hover{background:var(--bot-color);color:#fff}
.lkb-foot{border-top:1px solid #e5e7eb;background:#fff;padding:10px;display:flex;flex-direction:column;gap:6px}
.lkb-foot input,.lkb-foot textarea{border:1px solid #d1d5db;border-radius:8px;padding:6px 9px;font-size:13px;width:100%}
.lkb-row{display:flex;gap:6px}
.lkb-send{border:0;border-radius:8px;background:var(--bot-color);color:#fff;font-weight:600;font-size:13px;padding:6px 12px}
.lkb-note{font-size:11.5px;color:#6b7280;text-align:center}
.lkb-label{font-size:11.5px;color:#4b5563;margin-bottom:-3px}
[data-bot-mini] .lkb-body{padding:0;overflow:visible}
`;

function injectStyle() {
    if (document.getElementById('lkb-style')) return;
    const style = h('style');
    style.id = 'lkb-style';
    style.textContent = STYLE;
    document.head.appendChild(style);
}

function bubble(body, from, text, name) {
    const msg = h('div', `lkb-msg ${from === 'me' ? 'lkb-me' : 'lkb-bot'}`);
    if (from !== 'me' && name) msg.appendChild(h('small', null, name));
    msg.appendChild(document.createTextNode(text));
    body.appendChild(msg);
    return msg;
}

function chips(body, buttons, onPress) {
    if (!buttons.length) return;
    const wrap = h('div', 'lkb-chips');
    buttons.forEach((b) => {
        const chip = b.url ? h('a', 'lkb-chip', b.label) : h('button', 'lkb-chip', b.label);
        if (b.url) { chip.href = b.url; chip.target = '_blank'; chip.rel = 'noopener'; }
        else { chip.type = 'button'; if (onPress) chip.addEventListener('click', () => onPress(b)); }
        wrap.appendChild(chip);
    });
    body.appendChild(wrap);
}

function fieldInputs(foot, fields, extra = []) {
    const inputs = [];
    [...fields, ...extra].forEach((f) => {
        foot.appendChild(h('div', 'lkb-label', f.label + (f.required ? ' *' : '')));
        const input = h(f.type === 'textarea' ? 'textarea' : 'input');
        input.name = f.name;
        if (f.type && f.type !== 'textarea') input.type = f.type;
        foot.appendChild(input);
        inputs.push(input);
    });
    return inputs;
}

// ---------------------------------------------------------------- live preview
document.querySelectorAll('[data-bot-preview]').forEach((root) => {
    injectStyle();
    const { url, context, name, title } = root.dataset;
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    let query = '';

    const box = h('div', 'lkb');
    const head = h('div', 'lkb-head', title);
    head.appendChild(h('small', null, context ? `Context: ${context}` : 'Default menu'));
    const body = h('div', 'lkb-body');
    const foot = h('form', 'lkb-foot');
    box.append(head, body, foot);
    root.appendChild(box);

    const call = (params, post = false) => {
        const data = { ...params, context: context || '' };
        const req = post
            ? fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify(data) })
            : fetch(`${url}?${new URLSearchParams(data)}`, { headers: { Accept: 'application/json' } });
        return req.then((r) => (r.ok ? r.json() : r.json().then((j) => Promise.reject(j)))).then((j) => show(j.data))
            .catch((j) => bubble(body, 'bot', j?.message || 'Could not load (check the field values).', name));
    };

    const show = (reply) => {
        if (reply.text) bubble(body, 'bot', reply.text, name);
        chips(body, reply.buttons || [], (b) => { bubble(body, 'me', b.label); call({ node: b.id, q: query }); });
        foot.textContent = '';
        const input = reply.input || {};

        if (reply.handoff || (input.type === 'form' && input.ticket)) {
            // The live site asks name + email (+ the form's questions) and creates a ticket. Not sent here.
            fieldInputs(foot, input.fields || [], [{ name: 'name', label: 'Name', required: true }, { name: 'email', label: 'Email', type: 'email', required: true }]);
            if (!input.fields) fieldInputs(foot, [{ name: 'message', label: 'Message', type: 'textarea' }]);
            foot.appendChild(h('div', 'lkb-note', 'On the website this creates a ticket for your team. (Not sent from the preview.)'));
            const back = h('button', 'lkb-chip', '↩ Back to the menu');
            back.type = 'button';
            back.addEventListener('click', restart);
            foot.appendChild(back);
            foot.onsubmit = (e) => e.preventDefault();
        } else if (input.type === 'form') {
            // Lookups really run, so the developer's webhook / action can be tested here.
            const inputs = fieldInputs(foot, input.fields || []);
            const go = h('button', 'lkb-send', 'Check');
            foot.appendChild(go);
            foot.onsubmit = (e) => {
                e.preventDefault();
                const fields = Object.fromEntries(inputs.map((i) => [i.name, i.value]));
                bubble(body, 'me', inputs.map((i) => i.value).join(' · '));
                call({ run: input.node, fields }, true);
            };
        } else {
            const row = h('div', 'lkb-row');
            const text = h('input');
            text.placeholder = 'Ask a question… (try one)';
            const go = h('button', 'lkb-send', 'Ask');
            row.append(text, go);
            foot.appendChild(row);
            foot.onsubmit = (e) => {
                e.preventDefault();
                const q = text.value.trim();
                if (!q) return;
                query = q;
                bubble(body, 'me', q);
                call({ q }, true);
            };
        }
        body.scrollTop = body.scrollHeight;
    };

    const restart = () => { body.textContent = ''; query = ''; call({ node: 'main' }); };
    document.querySelectorAll('[data-bot-restart]').forEach((b) => b.addEventListener('click', restart));
    restart();
});

// ---------------------------------------------------------------- "How this button looks"
document.querySelectorAll('[data-bot-editor]').forEach((form) => {
    injectStyle();
    const mini = form.querySelector('[data-bot-mini]');
    const data = JSON.parse(form.dataset.preview || '{}');
    const val = (n) => form.querySelector(`[name="${n}"]`)?.value?.trim() || '';
    const defaults = {
        answer: '(Write the answer in “Bot message”)',
        menu: 'Choose one:',
        faq_group: '',
        faq_search: "Type your question below and I'll look for an answer 👇",
        link: '',
        form: 'Please fill in these details:',
        webhook: 'Please enter:',
        action: 'Please enter:',
        handoff: 'Sure! Leave your details and a member of our team will reply.',
    };
    const parseFields = (text) => text.split('\n').map((l) => l.split('|').map((p) => p.trim())).filter((p) => p[0])
        .map((p) => ({ name: p[0], label: p[1] || p[0], type: p[2] || 'text', required: (p[3] || '').toLowerCase() === 'required' }));

    const draw = () => {
        const type = val('type');
        const label = val('label') || 'Button text';
        mini.textContent = '';
        const body = h('div', 'lkb-body');
        mini.appendChild(body);

        body.appendChild(h('div', 'lkb-note', 'Visitor taps'));
        chips(body, [{ label }]);
        body.appendChild(h('div', 'lkb-note', 'Bot replies'));

        let text = val('content') || defaults[type] || '';
        let buttons = [];
        let fields = null;
        if (type === 'faq_group') {
            const group = val('group');
            const questions = (data.groups || {})[group] || [];
            text = val('content') || (group ? `Common questions about ${group}:` : '(Choose an FAQ group)');
            buttons = questions.map((q) => ({ label: q }));
        } else if (type === 'link') {
            text = val('content') || label;
            buttons = [{ label: val('button') || 'Open ↗' }];
        } else if (type === 'menu') {
            buttons = [{ label: '(its sub-buttons)' }];
        } else if (type === 'form' || type === 'webhook') {
            fields = parseFields(val('fields'));
        } else if (type === 'action') {
            fields = ((data.actions || {})[val('action')] || []).map((l) => ({ label: l }));
        }
        if (text) bubble(body, 'bot', text, 'Bot');
        if (type !== 'handoff' && type !== 'form') buttons.push({ label: '↩ Main menu' }, { label: '💬 Talk to a person' });
        chips(body, buttons);

        if (fields || type === 'handoff') {
            const foot = h('div', 'lkb-foot');
            foot.style.borderRadius = '8px';
            foot.style.border = '1px solid #e5e7eb';
            const extra = type === 'form' || type === 'handoff' ? [{ label: 'Name', required: true }, { label: 'Email', required: true }] : [];
            fieldInputs(foot, fields || [], extra).forEach((i) => { i.disabled = true; });
            if (fields && !fields.length && type !== 'action') foot.appendChild(h('div', 'lkb-note', 'Add questions in “Questions to ask”.'));
            if (type === 'form') foot.appendChild(h('div', 'lkb-note', '→ creates a ticket with these answers'));
            body.appendChild(foot);
        }
    };

    form.addEventListener('input', draw);
    form.addEventListener('change', draw);
    draw();
});
