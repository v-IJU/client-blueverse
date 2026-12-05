// Small form helpers used across admin pages.

const slugify = (s) => s.toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');

// <input data-slug-from="#title">: fills itself from the title until edited by hand.
document.querySelectorAll('[data-slug-from]').forEach((slug) => {
    const source = document.querySelector(slug.dataset.slugFrom);
    if (!source) return;
    let touched = slug.value !== '';
    slug.addEventListener('input', () => { touched = slug.value !== ''; });
    source.addEventListener('input', () => {
        if (!touched) {
            slug.placeholder = slugify(source.value);
            if (slug.dataset.slugFill !== undefined) slug.value = slugify(source.value);
        }
        document.querySelectorAll('[data-slug-preview]').forEach((el) => { el.textContent = slug.value || slugify(source.value) || '…'; });
    });
});

// <input data-counter="60">: shows "12 / 60 characters" in [data-counter-for="id"].
document.querySelectorAll('[data-counter]').forEach((input) => {
    const out = document.querySelector(`[data-counter-for="${input.id}"]`);
    const max = Number(input.dataset.counter);
    const update = () => {
        if (!out) return;
        out.textContent = `${input.value.length} / ${max} characters`;
        out.classList.toggle('text-danger', input.value.length > max);
    };
    input.addEventListener('input', update);
    update();
});

// Live Google preview on the post / page form.
document.querySelectorAll('[data-preview-source]').forEach((input) => {
    const target = document.querySelector(input.dataset.previewSource);
    const fallback = input.dataset.previewFallback ? document.querySelector(input.dataset.previewFallback) : null;
    const update = () => { if (target) target.textContent = input.value || fallback?.value || target.dataset.default || ''; };
    input.addEventListener('input', update);
    fallback?.addEventListener('input', update);
});

// Show / hide password.
document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-toggle-password]');
    if (!btn) return;
    const input = document.querySelector(btn.dataset.togglePassword);
    input.type = input.type === 'password' ? 'text' : 'password';
    btn.querySelector('.bi')?.classList.toggle('bi-eye-slash');
});

// Password strength meter: <input data-strength="#meter">.
const score = (p) => [p.length >= 8, p.length >= 12, /[a-z]/.test(p) && /[A-Z]/.test(p), /\d/.test(p), /[^A-Za-z0-9]/.test(p)].filter(Boolean).length;
const levels = [['', 0, 'secondary'], ['Weak', 20, 'danger'], ['Weak', 40, 'danger'], ['Fair', 60, 'warning'], ['Good', 80, 'primary'], ['Strong', 100, 'success']];

document.querySelectorAll('[data-strength]').forEach((input) => {
    const meter = document.querySelector(input.dataset.strength);
    const update = () => {
        const [label, width, color] = levels[input.value ? score(input.value) : 0];
        meter.querySelector('.progress-bar').style.width = `${width}%`;
        meter.querySelector('.progress-bar').className = `progress-bar bg-${color}`;
        meter.querySelector('[data-strength-label]').textContent = label;
    };
    input.addEventListener('input', update);
    update();
});

// Generate a strong password into the fields listed in data-generate-password.
document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-generate-password]');
    if (!btn) return;
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$%&*?';
    const bytes = crypto.getRandomValues(new Uint32Array(14));
    let pass = 'Aa1!';
    bytes.forEach((b) => { pass += chars[b % chars.length]; });
    btn.dataset.generatePassword.split(',').forEach((sel) => {
        const input = document.querySelector(sel.trim());
        if (!input) return;
        input.value = pass;
        input.type = 'text';
        input.dispatchEvent(new Event('input'));
    });
});

// Copy to clipboard: <button data-copy="text to copy">.
document.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-copy]');
    if (!btn) return;
    try {
        await navigator.clipboard.writeText(btn.dataset.copy);
        const original = btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-check2"></i>';
        setTimeout(() => { btn.innerHTML = original; }, 1200);
    } catch { /* clipboard not available */ }
});

// Show a field only when a select has a value: <div data-show-when="#status" data-show-value="scheduled">.
document.querySelectorAll('[data-show-when]').forEach((el) => {
    const source = document.querySelector(el.dataset.showWhen);
    // data-show-value can list several values: "form,webhook".
    const update = () => el.classList.toggle('d-none', !el.dataset.showValue.split(',').includes(source.value));
    source?.addEventListener('change', update);
    if (source) update();
});

// Live preview of an uploaded image file: <input type="file" data-image-preview="#preview">.
document.addEventListener('change', (e) => {
    const input = e.target.closest('[data-image-preview]');
    if (!input || !input.files?.[0]) return;
    const box = document.querySelector(input.dataset.imagePreview);
    const img = document.createElement('img');
    img.src = URL.createObjectURL(input.files[0]);
    img.alt = '';
    box.innerHTML = '';
    box.append(img);
});

// <form data-auto-submit>: submits as soon as a select / checkbox inside it changes (e.g. ticket status).
document.querySelectorAll('form[data-auto-submit]').forEach((form) => {
    form.addEventListener('change', (e) => {
        if (e.target.matches('select, input[type=checkbox], input[type=radio]')) form.requestSubmit();
    });
});

// [data-scroll-bottom]: long conversations open at the newest message.
document.querySelectorAll('[data-scroll-bottom]').forEach((el) => { el.scrollTop = el.scrollHeight; });

// [data-live-thread="url"]: website-chat tickets refresh their conversation (new visitor messages
// appear without reloading, so a half-written reply is never lost). Every 5 s; with Reverb on
// ([data-live-channel]) it refreshes the moment something changes and checks every 30 s as a safety net.
// Unchanged checks are cheap: the page sends its key and the server skips rendering.
document.querySelectorAll('[data-live-thread]').forEach((thread) => {
    // The key of what the server rendered: if the first check differs, the change is shown at once.
    let key = thread.dataset.liveKey || null;
    let timer = null;
    let socket = false;
    const status = document.querySelector('[data-visitor-status]');
    const tick = async () => {
        if (document.hidden) return;
        try {
            const url = new URL(thread.dataset.liveThread, location.href);
            if (key) url.searchParams.set('key', key);
            const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!res.ok) return;
            const data = await res.json();
            if (key !== null && data.key !== key && data.html !== null) {
                const nearBottom = thread.scrollHeight - thread.scrollTop - thread.clientHeight < 120;
                thread.innerHTML = data.html;
                if (nearBottom) thread.scrollTop = thread.scrollHeight;
            }
            key = data.key;
            if (status) {
                status.innerHTML = data.online
                    ? '<span class="text-success"><i class="bi bi-circle-fill" style="font-size: .5rem"></i> Visitor is in the chat</span>'
                    : 'Visitor has left the chat';
            }
        } catch (e) { /* offline: next tick */ }
    };
    const schedule = () => { clearInterval(timer); timer = setInterval(tick, socket ? 30000 : 5000); };
    tick();
    schedule();
    document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });

    // Reverb: realtime.js sets window.Echo (it runs after this file, so wait for the page to load).
    window.addEventListener('DOMContentLoaded', () => {
        const name = thread.dataset.liveChannel;
        if (!name || !window.Echo) return;
        const channel = window.Echo.private(name).listen('.ticket.updated', tick);
        // Check once more when the socket is ready: a message that arrived between page load and
        // subscription would otherwise wait for the 30 s safety-net check.
        channel.subscribed?.(() => { socket = true; schedule(); tick(); });
        channel.error?.(() => { socket = false; schedule(); });
        window.Echo.connector?.pusher?.connection?.bind('state_change', ({ current }) => {
            socket = current === 'connected' && socket;
            if (current !== 'connected') schedule();
        });
    });
});
