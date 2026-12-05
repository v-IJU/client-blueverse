// Tickets, live in the admin (WEBSITE_CHAT.md §14, INTEGRATIONS.md):
//   [data-live-list]      the ticket list + tab counts refresh when a ticket is created or changes
//   [data-tickets-badge]  the sidebar "Tickets" unread badge, on every admin page
// With Reverb (data-tickets-channel / window.Echo): refresh the moment something changes, plus a slow
// safety-net check. Without Reverb: the list checks every 20 s and the badge every 60 s.
// (The open conversation itself is refreshed by forms.js → [data-live-thread].)

const debounce = (fn, ms) => { let t; return () => { clearTimeout(t); t = setTimeout(fn, ms); }; };

const badge = document.querySelector('[data-tickets-badge]');
const list = document.querySelector('[data-live-list]');
const tabs = document.querySelector('[data-live-tabs]');
const channelName = badge?.dataset.ticketsChannel;

async function refreshBadge() {
    if (!badge || document.hidden) return;
    try {
        const res = await fetch(badge.dataset.ticketsBadge, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) return;
        const { count } = await res.json();
        badge.textContent = count > 99 ? '99+' : String(count);
        badge.classList.toggle('d-none', !count);
    } catch { /* offline: next time */ }
}

// null = never checked: the first answer always replaces the list (it may have changed since the page was rendered).
let listKey = null;
async function refreshList() {
    if (!list || document.hidden) return;
    try {
        const url = new URL(list.dataset.liveList, location.href);
        if (listKey) url.searchParams.set('key', listKey);
        const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) return;
        const data = await res.json();
        if (data.list !== undefined) {
            const scroll = list.scrollTop;
            list.innerHTML = data.list;
            list.scrollTop = scroll;
            if (tabs && data.tabs !== undefined) tabs.innerHTML = data.tabs;
        }
        listKey = data.key;
    } catch { /* offline: next time */ }
}

const onChange = debounce(() => { refreshList(); refreshBadge(); }, 400);
let socket = false;
let timers = [];
const schedule = () => {
    timers.forEach(clearInterval);
    timers = [];
    if (list) timers.push(setInterval(refreshList, socket ? 60000 : 20000));
    if (badge) timers.push(setInterval(refreshBadge, socket ? 120000 : 60000));
};

if (list) refreshList();   // remembers the current key
schedule();
document.addEventListener('visibilitychange', () => { if (!document.hidden) onChange(); });

// realtime.js creates window.Echo; wait until every module has run.
window.addEventListener('DOMContentLoaded', () => {
    if (!channelName || !window.Echo) return;
    const channel = window.Echo.private(channelName).listen('.ticket.updated', onChange);
    // Check once more when the socket is ready (changes between page load and subscription).
    channel.subscribed?.(() => { socket = true; schedule(); onChange(); });
    channel.error?.(() => { socket = false; schedule(); });
});
