# Website chat: how it works, setup and debugging

A chat bubble on the website with a **bot that answers first** (buttons, FAQs, live lookups) and a
**person when needed**. Every chat with a person becomes a **ticket** in Admin › Main › Tickets, with
the bot conversation attached. Agents answer from the ticket; the visitor sees the answer in the bubble
within seconds, or by email if they have left. It works on LaunchKit's own website and on any separate
site (Next.js, React, WordPress, plain HTML) with one script tag.

**Contents**

| Part | Sections |
|---|---|
| Website chat (visitor ↔ agent) | [1 Flow](#1-the-whole-flow) · [2 Setup](#2-setup) · [3 Settings](#3-settings-integrations--website-chat) · [4 Rules](#4-rules) · [5 Agents](#5-using-it-agents) |
| Chat bot (no code) | [11 Bot builder](#11-the-chat-bot-no-code) |
| Live lookups (developers) | [12 Project actions & webhooks](#12-live-lookups-project-actions-and-webhooks) |
| Reference | [6 Code map](#6-code-map) · [7 API](#7-api-reference) · [8 Widget](#8-inside-the-widget) · [9 Security](#9-security) |
| Realtime | [14 WebSockets (Reverb) and polling](#14-realtime-websockets-reverb-and-polling) |
| Problems | [10 Chat debugging](#10-debugging) · [13 Bot debugging](#13-bot-debugging) · [14.6 Realtime debugging](#146-realtime-debugging) |

| Guide | For |
|---|---|
| This file | Website chat end to end: setup, how it works, code, API, debugging |
| [INTEGRATIONS.md](INTEGRATIONS.md) | Mailboxes (Gmail, Outlook, IMAP), ticket agents, the Connect Hub |
| [HEADLESS.md](HEADLESS.md) | Using LaunchKit as the CMS for a Next.js site |

---

## 1. The whole flow

**Bot first** (when there are FAQs or bot buttons, §11):

```
 bubble opens → GET /chat/bot?node=main ─▶ "What can I help you with?" + buttons
   tap a button   → GET /chat/bot?node=n12 ─▶ answer / sub-menu / FAQ list / link / form
   type question  → POST /chat/bot/search ─▶ best FAQ answer + 👍 / 👎    (no match → logged in Insights)
   lookup         → POST /chat/bot/run     ─▶ webhook or PHP action answers ("Order 55 is out for delivery")
   "💬 Talk to a person" (always offered) → name + email → POST /chat/start (+ bot transcript)
                                            → ticket, with the bot conversation as an internal note
```

**Then the person-to-person chat:**

```
 VISITOR'S BROWSER (website)              LAUNCHKIT                                AGENT'S BROWSER (admin)
 chat-widget.js                           /api/v1/content/chat/*                   forms.js

 1. page loads → GET /chat/config ──────▶ chat on? title, colour, greeting
 2. bubble → name, email, message
    POST /chat/start ───────────────────▶ new Ticket (channel "chat", status Open)
                                          random token → only its hash stored
                                          assigned by "New chats go to"   ──bell──▶ "New ticket … assigned to you"
    ◀── token + messages
    token saved in localStorage
 3. every 4 s (panel open) / 30 s (closed)
    GET /chat/messages?after=ID ────────▶ new messages since ID                    ticket page, every 5 s:
    header X-Chat-Token                   + "visitor last seen" = now ◀──────────── GET /admin/tickets/{id}/thread
                                          + ended = resolved/closed?               conversation swapped in, "Live" badge
 4. visitor writes
    POST /chat/messages ────────────────▶ message on the ticket (Waiting → Open) ─▶ appears within 5 s
 5.                                       agent: Send reply ◀────────────────────── POST /admin/tickets/{id}/reply
                                          visitor seen < 2 min? → "Shown in the chat" (no email)
                                          else, "email when left" on → emailed (queue)
    ◀── reply appears within 4 s
 6.                                       agent: Resolved / Closed
    ◀── ended: true → "This conversation has ended" + [Start a new chat]
 7. Start a new chat (name + email prefilled) → POST /chat/start → NEW ticket
```

No FAQs and no bot buttons (or the bot switched off)? The bubble opens straight on step 2.

**Realtime: WebSockets when Reverb runs, polling always as the fallback.** With `BROADCAST_CONNECTION=reverb`
(the Docker default) both sides get a "fetch now" signal the moment something changes (under a second) and
poll only every 30 s as a safety net. Without Reverb, or if it stops, both sides simply poll (4–5 s). Nothing
to switch in the code: §14.

---

## 2. Setup

### 2.1 On LaunchKit's own website

1. Run `php artisan migrate` (adds `tickets.chat_token`, `visitor_last_seen_at` and `page`).
2. Go to System › **Integrations** › **Website chat** › **Set up**.
3. Tick **Show the chat bubble on the website**, fill in the fields (§3) and click **Save**.
4. Open the website. The bubble appears bottom-right; the layout adds the script automatically.
5. **Bot:** the **Bot** button on the same card (§11). With FAQs already in the FAQs module it works
   straight away; build a menu there for more.

### 2.2 On a separate website (Next.js, React, WordPress, HTML)

1. **LaunchKit `.env`**: allow that site's browsers to call the chat API:
   ```dotenv
   CORS_ALLOWED_ORIGINS=https://client.com,https://www.client.com     # local: http://localhost:3000
   ```
   Then run `php artisan config:clear` (in Docker: `docker compose exec app php artisan config:clear`).
2. **The site**: load the widget from LaunchKit.
   - **The LaunchKit Next.js starter**: nothing to add. `app/layout.tsx` loads it when the site API says
     `features.chat_widget: true`. `NEXT_PUBLIC_LAUNCHKIT_URL` must point at LaunchKit.
   - **Any other Next.js app**, in the root layout:
     ```tsx
     import Script from 'next/script';
     <Script src="https://api.client.com/chat-widget.js" strategy="afterInteractive" />
     ```
   - **HTML / WordPress**, before `</body>`:
     ```html
     <script src="https://api.client.com/chat-widget.js" defer></script>
     ```
3. **A different bot menu on some pages** (a school, a branch): add `data-context`, §11.4:
   ```html
   <script src="https://api.client.com/chat-widget.js" data-context="school-12" defer></script>
   ```
4. If that site has its **own** Content-Security-Policy, add the LaunchKit domain to `script-src`
   and `connect-src`.

The widget code lives only in LaunchKit (`/chat-widget.js`). Every site loads it from there, so updating
LaunchKit updates the bubble everywhere.

### 2.3 Production checklist

- [ ] The ticket agent role has `dashboard.view`, `tickets.view`, `tickets.reply` and `tickets.manage` (INTEGRATIONS.md §3.1).
- [ ] **New chats go to** is set (a role or a person). Otherwise everyone with `tickets.view` is notified.
- [ ] Settings › Tickets › **Who gets a bell notification** fits the team (default: assignee + supervisors).
- [ ] **Send emails from** is a connected mailbox, so the visitor's email replies come back into the ticket.
- [ ] The queue (Horizon) is running, so emailed replies get sent.
- [ ] Separate site: its exact origin is in `CORS_ALLOWED_ORIGINS`, then `config:clear` was run.
- [ ] Bot: no test FAQs left (FAQ group names become buttons), every quick-start placeholder ("Edit this answer…") rewritten.
- [ ] Bot: clicked through the **Live preview**, typed 3–4 real customer questions, tried each lookup.
- [ ] Open the site in a private window, start a chat, reply from the admin, resolve it, and start a new chat.

---

## 3. Settings (Integrations › Website chat)

| Field | Effect | Stored as |
|---|---|---|
| Show the chat bubble | On/off for every site using the widget. Off: no bubble, API returns 404 | `chat_widget_enabled` |
| Title / Colour / Greeting | Bubble header, colour, first message (empty = defaults; colour = brand colour) | `chat_widget_title`, `_color`, `_greeting` |
| New chats go to | Nobody / a role (fewest open tickets first) / one person | `chat_widget_assign_to` (`12` or `role:name`) |
| Send emails from | Mailbox used when replies are emailed; its incoming mail threads back into the ticket | `chat_widget_mailbox` (integration id) |
| Email our replies when the visitor has left | Off: replies only appear in the chat (seen when they come back). On: also emails a chat reply the visitor didn't look at within 3 minutes | `chat_widget_email_away` |
| Reply time shown to visitors | Text on the "talk to a person" form, e.g. "We usually reply within an hour". Empty = hidden | `chat_widget_reply_time` |

**Bot settings** (Integrations › Website chat › **Bot**, top card):

| Field | Effect | Stored as |
|---|---|---|
| Bot answers first | Off: the bubble opens on the chat form directly | `chat_bot_enabled` (default on) |
| Bot name | Name above bot messages | `chat_bot_name` (default "Assistant") |

Search tuning, webhook timeout and extra action classes: `config/chatbot.php` (§11.5, §12).

These are normal settings (the `settings` table, cached). Saving them also refreshes a headless
frontend's cached site data, so the Next.js bubble turns on or off within seconds.

---

## 4. Rules

| Topic | Rule |
|---|---|
| **One chat per browser** | The token is kept in the visitor's browser (localStorage). Reloads and later visits continue the same chat while the ticket is **Open** or **Waiting on customer** |
| **Chat ends** | When an agent sets the ticket to **Resolved** or **Closed**. The bubble shows "This conversation has ended" + **Start a new chat** |
| **New chat** | "Start a new chat" or the **+ New chat** button. Name and email are kept, the history is cleared, and the next message creates a **new ticket**. The old one stays resolved |
| **Message on an ended chat** | Refused (409). The bubble switches to the "ended" view |
| **Visitor writes while "Waiting on customer"** | Ticket goes back to **Open**, agent notified |
| **Live** badge / "Visitor is in the chat" | Ticket Open or Waiting **and** the visitor's page checked in the last **2 minutes** (it checks every 30 s even on another tab, so Live = the page is still open) |
| **Where the agent's reply goes** | Live → **shown in the chat** (no email, no signature). Not live → **emailed**, if "email when left" is on, otherwise chat only |
| **Reply shown but never looked at** | "Seen" = the visitor had the chat open on a visible tab. A chat reply not seen within **3 minutes** is emailed (with signature) and a history line says so. Needs a real queue (Redis / Horizon); with `QUEUE_CONNECTION=sync` this safety net is skipped |
| **Visitor on another tab** | The tab title shows "(1) New message", and the bubble shows a badge |
| **What the visitor sees** | Their messages and staff replies only. **Internal notes and history lines are never sent** to the widget |
| **Notifications** | New chat → assignee + supervisors by default (Settings › Tickets, INTEGRATIONS.md "Who gets notified"); everyone with `tickets.view` if unassigned. New visitor message → assignee |
| **Ticket list** | Updates by itself (new tickets, NEW badges, Live badges, tab counts), and so does the sidebar badge. Instant with Reverb, otherwise every 20 s / 60 s |
| **Bot menu is always fresh** | The visitor's last menu is kept in their browser, but each time the bubble opens it is fetched again, so buttons and FAQs you add show at once |
| **Bot never traps the visitor** | Every bot reply has **↩ Main menu** and **💬 Talk to a person** (forms have Cancel / Back) |
| **Bot conversation → ticket** | On "Talk to a person" or a *Collect details* form, the last 40 bot lines are saved as an **internal note** (never shown to the visitor) |
| **No auto-acknowledgement email** | Chats don't get the "we received your request" email; the greeting does that job |

---

## 5. Using it (agents)

- Chat tickets have a 💬 icon, show **Live** while the visitor is there, and display the page the chat started on.
- Open the ticket and type under **Reply to customer**. New visitor messages appear while you type,
  because the conversation refreshes every 5 s and your draft is kept.
- Each reply shows **Shown in the chat** → **Seen in the chat** (the visitor looked at it), **Sending… / Sent** (emailed), or **Not sent + Try again**.
  "The visitor left before seeing a chat reply, so it was emailed…" in the history = the 3-minute safety net worked.
- **Send and resolve** answers and ends the chat in one step.
- If the visitor used the bot first, the first internal note shows the bot conversation ("Visitor: … / Bot: …") and the context. Read it before replying, so you don't repeat what the bot already said.
- A *Collect details* form arrives as the first message, e.g. "Request a callback / Phone: 98765 43210 / Best time: evening".
- **Internal note** is for your team only. Assigning, status and priority changes work like email tickets.

---

## 6. Code map

| Part | File |
|---|---|
| **Widget** (bubble, form, polling, badge, ended / new chat) | `app/Modules/Tickets/Resources/chat-widget.js` |
| Serves `/chat-widget.js` (no Vite build, cache 1 h, any origin) | `app/Modules/Tickets/Providers/TicketsServiceProvider.php` |
| Adds the script to LaunchKit's website | `resources/views/layouts/web.blade.php` |
| Adds the script in the Next.js starter | `launchkit-next/app/layout.tsx` (`site.features.chat_widget`) |
| **Chat API** routes | `app/Modules/Tickets/Routes/content.php` → `/api/v1/content/chat/*` |
| Chat API controller | `app/Modules/Tickets/Controllers/Content/ChatController.php` |
| Chat logic (start, token, messages for the visitor, last seen, ended) | `app/Modules/Tickets/Support/ChatWidget.php` |
| `Live` and `isOpen` | `app/Modules/Tickets/Models/Ticket.php` → `visitorOnline()` |
| Reply: chat or email | `TicketController::reply()` + `TicketMailer::queueReply(…, $chatOnly)` |
| **Agent live refresh** (JS) | `resources/admin/js/forms.js` → `[data-live-thread]` block (bundled by Vite into `admin.js`) |
| Agent live refresh (endpoint) | `TicketController::thread()`, route `admin.tickets.thread` |
| Conversation HTML (page + refresh) | `app/Modules/Tickets/Views/admin/_messages.blade.php` |
| Settings card / save | `Views/admin/_chat_widget_card.blade.php`, `Controllers/Admin/ChatWidgetController.php` |
| Who gets the chat | `app/Modules/Tickets/Support/TicketAssigner.php` |
| `chat_widget` flag for headless sites | `app/Http/Controllers/Api/Content/SiteController.php` |
| DB columns | migration `…_add_chat_to_tickets.php`: `chat_token` (sha256), `visitor_last_seen_at`, `page` |
| **Bot engine** (menus, FAQ fallback, replies, run lookups) | `app/Modules/Tickets/Support/Bot/ChatBot.php` |
| FAQ search (scoring, stemming, cache) | `app/Modules/Tickets/Support/Bot/FaqSearch.php` |
| Project action interface / example | `Support/Bot/ChatBotAction.php`, `Support/Bot/Actions/TicketStatusAction.php` |
| Your project actions (auto-found) | `app/Bot/*Action.php` (made by `php artisan make:bot-action`) |
| Quick-start menus | `app/Modules/Tickets/Support/Bot/BotTemplates.php` |
| Bot builder page, preview, templates, insights | `Controllers/Admin/ChatBotController.php`, `Views/admin/bot.blade.php`, `_bot_tree.blade.php` |
| Live preview + "How this button looks" (JS) | `app/Modules/Tickets/Resources/js/admin/bot-builder.js` (bundled by Vite) |
| Bot transcript → ticket note | `ChatWidget::attachBotContext()` |
| Bot config | `config/chatbot.php` |
| Bot tables | `chat_bot_nodes` (menu tree), `chat_bot_events` (unanswered / helpful / not_helpful / handoff) |
| **Realtime** (nudge, channels, Reverb-down pause) | `app/Modules/Tickets/Support/TicketRealtime.php`, `Events/TicketUpdated.php`; fired from `Ticket` / `TicketMessage` model events |
| Agent channel permission | `routes/channels.php` (`tickets`, `tickets.{id}` and their `tenant.{tenant}.…` versions, need `tickets.view`) |
| Live ticket list + sidebar badge | `Tickets/Resources/js/admin/tickets-live.js`, `TicketController::list()` / `unread()`, views `_list` / `_tabs` |
| Who gets the bell | `Tickets/Support/TicketNotifier.php`, setting `ticket_notify_new` |
| Unseen chat reply → email | `app/Modules/Tickets/Jobs/EmailUnseenChatReply.php`, `ChatWidget::markSeen()`, `ChatWidget::UNSEEN_EMAIL_MINUTES` |
| Chat polling rate limit (per chat) | `app/Providers/AppServiceProvider.php` → `RateLimiter::for('content')` |
| Tests | `tests/Feature/ChatWidgetTest.php`, `tests/Feature/ChatBotTest.php`, `tests/Feature/ChatRealtimeTest.php` |

---

## 7. API reference

Base: `{LaunchKit}/api/v1/content/chat`. JSON. Full docs: `/docs` › "Content · Chat".

| Method | Path | Token | Limit | Returns |
|---|---|---|---|---|
| GET | `/config` | – | 120/min per IP | `{data: {enabled, title, greeting, color, site, bot, bot_name}}` (cached 60 s) |
| GET | `/bot?node=main&context=&q=` | – | 120/min per IP | Bot reply (below) · `no-store` |
| POST | `/bot/search` | – | **40/min per IP** | `{q, context?}` → bot reply |
| POST | `/bot/run` | – | **15/min per IP** | `{node: "n7", fields: {…}, context?}` → bot reply · `422` missing field · `404` not a lookup button |
| POST | `/start` | – | **5/min per IP**, honeypot `website` | `201 {token, reference, messages}` · `422` validation · `404` chat off |
| GET | `/messages?after=ID&seen=ID` | `X-Chat-Token` | **60/min per chat** (600 per IP) | `{messages: [{id, from: visitor\|agent, name, text, at}], status, ended, channel}` · never cached (`no-store`) |
| POST | `/messages?after=ID&seen=ID` | `X-Chat-Token` | **30/min per IP** | `201 {messages}` · `409 {ended: true}` · `404` wrong token or chat off |

- `seen` = last message id the visitor has looked at (panel open, tab visible): marks chat replies "Seen".
- `channel` (also in the `start` answer) = the visitor's WebSocket channel, `null` without Reverb. `config.realtime` =
  `{key, host, port, tls}` to connect, `null` without Reverb (§14).

`start` body: `{name, email, message, page?}`; from the bot also `context`, `transcript: [{from: "bot"|"visitor", text}]` (max 60),
and for a *Collect details* form `node: "n5"` + `fields: {…}` (then `message` is optional). `messages` POST body: `{body}`.
All text is plain text.

**Bot reply** (every bot call):

```json
{"data": {
  "text": "Common questions about Returns:",
  "buttons": [{"id": "f:12", "label": "How long does a refund take?"}, {"url": "https://…", "label": "Size chart"},
              {"id": "main", "label": "↩ Main menu"}, {"id": "handoff", "label": "💬 Talk to a person"}],
  "input": {"type": "search"},
  "handoff": false,
  "faq": null
}}
```

- `input`: `null`, `{"type": "search"}` (show the question box) or `{"type": "form", "node": "n7", "fields": [{name, label, type, required}], "ticket": bool}`.
  `ticket: true` = *Collect details* (send with `/start`), `false` = lookup (send to `/bot/run`).
- `handoff: true` = show the name / email form.
- Button ids: `main`, `n{id}` (builder button), `g:{group}` (FAQ group), `f:{id}` (FAQ), `search`, `handoff`, `yes:{faq}` / `no:{faq}` (feedback; add `&q=` with the question).

---

## 8. Inside the widget

- **Finds LaunchKit** from its own `src` (`https://x/chat-widget.js` → `https://x/api/v1/content/chat`).
  To override: `<script src="…" data-api="https://other-host">`.
- **Shadow DOM**: its CSS can't be broken by the site's CSS, and doesn't leak into the site.
- **Storage**: `localStorage["lk-chat:<LaunchKit URL>"]` = `{token, channel, messages (last 200), lastId, seen, name, email, ended, mode, bot: {log (last 60), reply, node, query, missed, form}}`.
- **Bot**: `bot.reply` is the menu on screen and `bot.node` the button it came from; when the panel opens, `refreshBot()` asks for `bot.node` again.
  `data-context` on the script tag picks a context menu.
- **Polling**: 4 s with the panel open on a visible tab; 30 s when the panel is closed, the tab is hidden, or the
  WebSocket is connected (§14); none before a chat starts or after it ended.
- **WebSocket**: when `/config` has `realtime`, the widget connects to Reverb (Pusher protocol, no library), subscribes to
  `channel`, and polls at once on every `ticket.updated`. Reconnects with back-off (2 s … 60 s); polling covers the gaps.
- **Unread**: badge on the bubble, and "(1) New message · …" in the tab title while the tab is hidden or the panel closed.
- **Phones**: full-width panel, `100dvh` height (keyboard-safe), 16px inputs (iOS doesn't zoom).
- **JavaScript API** (single-page sites, e.g. Next.js, one script in the layout):
  ```js
  window.LaunchKitChat.setContext('school-12');   // bot menu for this route ('' = default)
  window.LaunchKitChat.open();                     // e.g. from a "Chat with us" button
  window.LaunchKitChat.close();
  ```
  Next.js, a client component placed in a route's page:
  ```tsx
  'use client';
  import { useEffect } from 'react';
  export function ChatContext({ value }: { value: string }) {
    useEffect(() => {
      (window as any).LaunchKitChat?.setContext(value);
      return () => (window as any).LaunchKitChat?.setContext('');
    }, [value]);
    return null;
  }
  ```
- **Safety**: server text is inserted with `textContent` (never `innerHTML`); no cookies (`credentials: 'omit'`).

**Tuning:** the intervals are in `schedule()` in `chat-widget.js` (4000 / 30000) and in `forms.js` (5000 / 30000 with
Reverb). The "live" window is `subMinutes(2)` in `Ticket::visitorOnline()`; the unseen-reply email delay is
`ChatWidget::UNSEEN_EMAIL_MINUTES` (3). The widget file is cached 5 minutes, then revalidated (ETag).

---

## 9. Security

- The widget file is public, like every chat widget. It contains **no secrets**.
- WebSocket messages contain **no text**, only "fetch now"; the text still needs the token. The visitor's channel name is a
  hash derived from the stored token hash (unguessable); agents' ticket channels are private and need `tickets.view`.
- Reading a chat needs its 48-character random token. The database stores only `sha256(token)`; a wrong token gets 404.
- The visitor API never returns notes, history, other tickets or staff emails.
- Limits: 5 new chats a minute per IP, 30 messages a minute, a honeypot, and max 5000 characters per message.
- CORS lets only your listed sites' browsers call the API. Admin endpoints need login + `tickets.view`.
- Bot: link buttons only allow `https://`, `http://`, `/page`, `mailto:` and `tel:`; lookups are limited to 15 a minute per IP;
  webhook secrets are stored encrypted and requests are signed (§12.3). Lookup answers are plain text (HTML removed).
- Bot lookups are **public**: an action or webhook must check the details belong together (order number AND its phone), §12.1.
- Heavy spam: add a captcha (e.g. Cloudflare Turnstile) to the start form.

---

## 10. Debugging

### 10.1 Bubble doesn't appear

Check, in order:
1. **Is chat on?** `curl http://localhost:8090/api/v1/content/chat/config` → `"enabled": true`.
   If false, go to Integrations › Website chat › tick and Save.
2. **Does the script load?** Open `http://localhost:8090/chat-widget.js` in the browser; the code should show.
   - 404: Tickets module off (Admin › Modules) or the update isn't copied.
   - Then run `php artisan optimize:clear`.
3. **Browser console** (F12 › Console) on the website:
   - `blocked by CORS policy`: the site's origin isn't in `CORS_ALLOWED_ORIGINS` (exact `http(s)://host:port`, no
     trailing slash). Fix it, then `config:clear`.
   - `Refused to load the script` / CSP: the site's own CSP must allow the LaunchKit domain (`script-src`, `connect-src`).
4. **Network tab** (F12 › Network, filter "chat"): `chat-widget.js` 200 and `config` 200 with `enabled: true`.
5. **Next.js starter**: `curl http://localhost:8090/api/v1/content/site | grep chat_widget` should be `true`.
   If you just switched it on, the site cache refreshes via the revalidate webhook; restart
   `npm start` if revalidation isn't set up.
6. **Old widget version** (missing "+ New chat", etc.): the file is cached for 5 minutes (1 hour in versions before this update), so press **Ctrl+F5**.

### 10.2 "Start chat" fails

| Message / status | Cause |
|---|---|
| "Too many messages. Please wait a minute." (429) | More than 5 chats a minute from this IP, which is easy to hit while testing. Wait, or run `php artisan cache:clear` locally |
| A field error (422) | Invalid email or empty message |
| "Could not send…" | Network / CORS: check the console |

### 10.3 Agent's reply doesn't reach the visitor

1. On the ticket, what does the reply show?
   - **Shown in the chat**: it's in the API. On the visitor's side, the bubble must be on the page; it checks every
     4 s (open) or 30 s (closed: badge). A hidden tab pauses checking until it's visible again.
   - **Sending…**: it's being emailed, and the queue isn't running. Run `docker compose exec app php artisan horizon:terminate`
     and check `docker compose ps`.
   - **Not sent: …**: the reason is shown. Fix the mailbox or SMTP, then click **Try again**.
2. Check the API directly (§10.6) with the visitor's token: is the reply in `messages`?
3. Is the chat ended (`"ended": true`)? Then the bubble shows the ended view.

### 10.4 Visitor's message doesn't appear for the agent

- The agent page refreshes every 5 s, but only for **website chat tickets**, and only while the browser tab is visible.
- Look at F12 › Network on the admin: `…/admin/tickets/{id}/thread` every 5 s, status 200.
  - 401/419: logged out.
  - 403: no `tickets.view`.
- Old admin JS: rebuild the assets (`docker compose run --rm node sh -c "npm install && npm run build"`), or
  restart the `node` dev container. Then Ctrl+F5.

### 10.5 "Live" looks wrong

- Live = ticket **Open/Waiting** + last check under 2 minutes ago. It's never shown on Resolved or Closed tickets.
- It disappears up to 2 minutes after the visitor closes the tab. The bubble being closed with the page still open
  keeps it, because it checks every 30 s.
- Look at the stored value:
  ```bash
  docker compose exec app php artisan tinker --execute="echo App\Modules\Tickets\Models\Ticket::where('channel','chat')->latest('id')->first(['id','status','visitor_last_seen_at'])"
  ```

### 10.6 Test the API by hand (Git Bash)

```bash
API=http://localhost:8090/api/v1/content/chat

curl -s $API/config

# start a chat → copy "token" from the answer
curl -s -X POST $API/start -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"name":"Debug","email":"debug@example.com","message":"Test from curl"}'

TOKEN=paste-the-token-here
curl -s "$API/messages?after=0" -H "X-Chat-Token: $TOKEN" -H "Accept: application/json"
curl -s -X POST "$API/messages" -H "X-Chat-Token: $TOKEN" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"body":"second message"}'
```
Then reply to the "Debug" ticket in the admin and run the `messages` call again: your reply is listed with `"from":"agent"`.

### 10.7 Reset a visitor's chat (testing)

In the browser: F12 › **Application** › Local Storage › your site › delete the key `lk-chat:http://localhost:8090`,
then reload. Or click **+ New chat** in the bubble.

### 10.8 Useful commands

```bash
# latest chats
docker compose exec app php artisan tinker --execute="App\Modules\Tickets\Models\Ticket::where('channel','chat')->latest('id')->take(5)->get(['id','status','requester_email','assigned_to','visitor_last_seen_at'])->each(fn(\$t)=>print(\$t->toJson().PHP_EOL));"

# routes
docker compose exec app php artisan route:list --path=chat

# errors
docker compose exec app tail -n 50 storage/logs/laravel.log      # or Admin › Monitoring › Error log

# tests
docker compose exec app php artisan test --filter=ChatWidgetTest
```

| Symptom | Most likely cause |
|---|---|
| No bubble anywhere | Chat switched off, or Tickets module off |
| Bubble on LaunchKit site but not Next.js | CORS, `NEXT_PUBLIC_LAUNCHKIT_URL`, or stale site cache |
| Old behaviour after update | Browser cache: Ctrl+F5 (widget cached 5 min) |
| Reply emailed although the visitor was chatting | They didn't look at it within 3 min (tab hidden / panel closed). History line explains it. Normal |
| Every chat reply emailed straight away | Old version with `QUEUE_CONNECTION=sync`: update (now skipped on the sync queue) |
| 429 for many visitors in one office / school | Fixed: polling is limited per chat (60/min), not per IP |
| 429 while testing | Limit of 5 new chats a minute per IP |
| Replies "Sending…" forever | Queue / Horizon not running |
| Agent page not updating | Not a chat ticket, tab hidden, or admin assets not rebuilt |
| "Live" on old ticket | It's still Open/Waiting and the visitor's page is open; resolve it to end the chat |

## 11. The chat bot (no code)

Integrations › Website chat › **Bot**. The page explains itself:

| Part of the page | What it's for |
|---|---|
| **How it works** (button, top right) | The guide: 4 steps and what every button type does. Open until the first buttons exist |
| **Quick start** (empty menu) | One click adds a ready menu: *From my FAQs*, *Service business*, *Online shop*, *School / institute*. Texts start with "Edit this answer:" to rewrite |
| **Menu** | The buttons. Click one to edit it, ↑ ↓ to reorder, 🗑 deletes it with its sub-buttons |
| **Edit button** + **How this button looks** | The form, and a mini preview that updates as you type |
| **Live preview** (right) | The real bot, clickable. Tries here don't count in Insights, forms are shown but not sent, lookups really run (to test them). Works while the bubble is off |
| **Insights** (right) | What the bot couldn't answer, and answers marked 👎 (§11.6) |

### 11.1 What the visitor sees

- **No buttons built:** your FAQ groups are the menu (max 8), plus "🔎 Ask a question" and "💬 Talk to a person".
  So clean test FAQs first: a group called "Group 1" becomes a button "Group 1".
- **Buttons built:** your buttons, plus "💬 Talk to a person" (always added, last).
- Every reply after that has **↩ Main menu** and **💬 Talk to a person**.
- The question box is always there: typing anything searches the FAQs.

### 11.2 Button types

| Type | Does | You fill in | Example |
|---|---|---|---|
| Show an answer | Shows a fixed text (and its sub-buttons) | Bot message = the answer | Opening hours |
| Open more buttons | A sub-menu: add sub-buttons after saving | Bot message (optional line above) | Fees → Due dates / Pay online |
| List an FAQ group | That group's questions as buttons; answers come from FAQs | FAQ group | Returns |
| Ask a question | Asks the visitor to type; searches FAQs | - | 🔎 Ask a question |
| Open a link | A link button | URL: `https://…`, `/page`, `tel:+91…`, `mailto:…` | Pay online, Call us |
| Collect details → ticket | Asks your questions + name/email, creates a ticket | Questions to ask | Request a callback, Get a quote |
| Look up via webhook | Asks questions, calls your API, shows its answer | URL, questions, secret (§12.3) | Where is my order? (other system) |
| Run a project action | Asks the action's questions, runs PHP, shows the answer | Lookup (§12) | Check my request, Order status |
| Talk to a person | Opens the "talk to our team" form | - | Talk to admissions (in a sub-menu) |

**Questions to ask** (forms and webhooks), one per line: `name | Question | type | required`

```
phone  | Phone number      | tel   | required
budget | Your budget       | text
notes  | Anything else?    | textarea
```

Types: text, email, tel, number, textarea. Max 10. For *Collect details* the name and email are asked automatically.

**Sub-buttons:** save a *Show an answer*, *Open more buttons* or *Open a link* button, then **Add a sub-button**
(or choose it in "Show it in"). **Untick Active** to hide a button without deleting it.

### 11.3 Example: a service business in 5 minutes

1. Bot page → Quick start → **Service business**.
2. Click **Our services** → write 2 lines → Save. Same for **Prices** and **Opening hours**.
3. **Request a callback** is a *Collect details* form: keep it, or change the questions.
4. Add your top 10 customer questions in **FAQs** (with group names like *Pricing*, *Process*). "🔎 Ask a question" searches them.
5. Live preview → click every button, type 3 real questions, tap 👍 / 👎. Done.

### 11.4 Different menu per page (contexts)

For a different menu on some pages (each school, each branch):

1. Under the menu: type a context name (`school-12`) → **Start a context menu**, then add its buttons (or a Quick start).
2. On those pages add `data-context` to the script tag:
   ```html
   <script src="https://api.client.com/chat-widget.js" data-context="school-12" defer></script>
   ```
   Next.js: `<Script src={`${api}/chat-widget.js`} data-context={school.slug} strategy="afterInteractive" />`
3. Switch between menus with the dropdown at the top of the menu card; the Live preview follows it.

A context with no buttons uses the default menu. The context is written on the ticket note and in Insights.
Context names: letters, numbers, `- _ .`.

### 11.5 How the FAQ search decides

No AI: word matching (`Support/Bot/FaqSearch.php`).
- Small words ("how", "the", "my", "do"…) are ignored; simple endings are removed ("delivering" → "deliver", "orders" → "order").
- Each of the visitor's words found in an FAQ **question** counts 3, in its answer or group name 1. Score = found / possible (0–1), +0.3 if the whole typed phrase is inside the question.
- Score ≥ **0.6** (`confident`): that answer. Between **0.3** (`show_from`) and 0.6: never answered directly, even with
  one match: "Is this what you mean?" (one) or "Which one matches?" (up to 3), plus Talk to a person. So "can I pay with
  bitcoin" doesn't get the "How do I pay?" answer just because "pay" matched. Below 0.3: "couldn't find" + Talk to a person, logged in Insights.
- Tune in `config/chatbot.php` → `search`. The FAQ list is cached per content version, so saving an FAQ shows in the bot at once.

**Write FAQs the way customers ask:** "How long does a refund take?" beats "Refund policy". Put the words people use in the question.

### 11.6 Insights: make it better every week

Right side of the Bot page, last 30 days:
- **Questions the bot couldn't answer**, most asked first. **Add FAQ** opens a new FAQ with the question filled in. ✕ clears the row.
- **Answers marked 👎**: **Improve** opens that FAQ.
- Counts: 👍 helped, 👎 didn't, no answer, handed to a person.

Weekly routine (5 minutes): add FAQs for the top unanswered questions, fix the 👎 answers, clear the rows.

---

## 12. Live lookups: project actions and webhooks

For answers that depend on the visitor's data (order status, fee due, appointment time). Two ways:

| | **Project action** (PHP, in this app) | **Webhook** (any other system) |
|---|---|---|
| Data lives | In this LaunchKit database | Another app / ERP / API, any language |
| Who sets it up | A developer writes one PHP class | A developer gives a URL (+ secret); the client pastes it in the builder |
| Questions asked | Defined in the class | Typed in the builder ("Questions to ask") |
| Test | Live preview, tinker, PHPUnit | Live preview, curl |

### 12.1 Project action, step by step: "Where's my order?"

**1. Create the class**

```bash
php artisan make:bot-action OrderStatus          # Docker: docker compose exec app php artisan make:bot-action OrderStatus
```

This creates `app/Bot/OrderStatusAction.php`. Every `app/Bot/*Action.php` is found automatically: nothing to register.

**2. Fill it in**

```php
<?php

declare(strict_types=1);

namespace App\Bot;

use App\Models\Order;                                   // your model
use App\Modules\Tickets\Support\Bot\ChatBotAction;

class OrderStatusAction implements ChatBotAction
{
    public function key(): string
    {
        return 'order-status';                          // saved on the button: don't change it later
    }

    public function label(): string
    {
        return 'Order status';                          // shown in the bot builder
    }

    public function fields(): array                     // what the bot asks (max 10)
    {
        return [
            ['name' => 'number', 'label' => 'Order number', 'required' => true],
            ['name' => 'phone', 'label' => 'Phone number on the order', 'type' => 'tel', 'required' => true],
        ];
    }

    public function handle(array $fields): string      // values are trimmed; required ones are checked already
    {
        $digits = preg_replace('/\D/', '', $fields['phone']);

        $order = Order::query()
            ->where('number', ltrim($fields['number'], '#'))
            ->where('phone', 'like', '%'.substr($digits, -10))   // the number AND its phone must match
            ->first();

        if (! $order) {
            return "We couldn't find an order with that number and phone. Please check both, or talk to a person.";
        }

        return match ($order->status) {
            'shipped' => "Order #{$order->number} is on its way 🚚\nCourier: {$order->courier}, tracking {$order->tracking_no}.",
            'delivered' => "Order #{$order->number} was delivered on {$order->delivered_at->format('d M Y')}.",
            default => "Order #{$order->number} is {$order->status}. Expected dispatch: {$order->eta?->format('d M')}.",
        };
    }
}
```

Rules for `handle()`:
- **Return plain text.** New lines (`\n`) are kept, HTML is removed, max 2000 characters.
- **Check ownership.** Anyone can type any order number: always match a second detail (phone, email, date of birth).
- **Don't throw for "not found":** return a friendly text. Real errors (exceptions) are logged and the visitor sees "Sorry, I can't check that right now".
- Keep it fast (one or two queries). For slow systems, use a webhook with its own caching.
- Need the context (school, branch)? Use a webhook (it receives `context`), or one action per context.

**3. Add the button**

Admin › Integrations › Website chat › **Bot** → **+ Button** → text "Where's my order?" → *What happens when tapped*:
**Run a project action** → *Lookup*: **Order status** → Add button.

**4. Test it**

- **Live preview** on the same page: tap the button, enter a real order number + phone, then a wrong phone.
- **Tinker** (runs `handle()` directly):
  ```bash
  php artisan tinker --execute="echo app(App\Bot\OrderStatusAction::class)->handle(['number' => '1055', 'phone' => '9876543210']);"
  ```
- **The API, like the widget** (button id from the builder URL `?edit=7` → `n7`):
  ```bash
  curl -s -X POST http://localhost:8090/api/v1/content/chat/bot/run -H "Content-Type: application/json" -H "Accept: application/json" \
    -d '{"node":"n7","fields":{"number":"1055","phone":"9876543210"}}'
  ```
- **PHPUnit:**
  ```php
  public function test_order_status_needs_the_right_phone(): void
  {
      $order = Order::factory()->create(['number' => '1055', 'phone' => '9876543210', 'status' => 'shipped']);
      $action = new \App\Bot\OrderStatusAction;

      $this->assertStringContainsString('on its way', $action->handle(['number' => '1055', 'phone' => '+91 98765 43210']));
      $this->assertStringContainsString("couldn't find", $action->handle(['number' => '1055', 'phone' => '1111111111']));
  }
  ```

**More actions later:** `php artisan make:bot-action FeeDue`, `…AppointmentTime`, etc. Each appears in the builder's *Lookup* list.
A class outside `app/Bot` (e.g. inside a module): list it in `config/chatbot.php` → `actions`. The built-in example is
`app/Modules/Tickets/Support/Bot/Actions/TicketStatusAction.php` (request number + email → ticket status).

### 12.2 Where actions are configured

| What | Where |
|---|---|
| The code (questions + answer) | `app/Bot/{Name}Action.php` |
| Which actions exist | Automatic for `app/Bot/*Action.php`; others in `config/chatbot.php` → `actions` |
| Which button runs it, its text, menu position, intro line | Admin › Bot › the button (type *Run a project action*) |
| Stored on the button | `chat_bot_nodes.config = {"action": "order-status"}` |

### 12.3 Webhook lookups (another system)

In the builder: type **Look up via webhook**, URL (https), questions, and a signing secret (stored encrypted).
The visitor's answers are sent like this:

```http
POST https://erp.client.com/bot/order-status
Content-Type: application/json
X-Chatbot-Signature: sha256=<HMAC-SHA256 of the raw body, key = the secret>

{"node": 7, "label": "Where's my order?", "fields": {"order": "1055", "phone": "9876543210"}, "context": "shop"}
```

Answer within **8 seconds** (`config/chatbot.php` → `webhook_timeout`), HTTP 2xx:

```json
{"text": "Order 1055 is out for delivery today."}
```

Anything else (error, timeout, no `text`) → "Sorry, I can't check that right now. Please try again later or talk to a person."

Receiving side, Laravel:

```php
Route::post('/bot/order-status', function (Request $request) {
    $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), config('services.chatbot.secret'));
    abort_unless(hash_equals($expected, (string) $request->header('X-Chatbot-Signature')), 401);

    $order = Order::where('number', $request->input('fields.order'))
        ->where('phone', $request->input('fields.phone'))->first();

    return ['text' => $order ? "Order {$order->number} is {$order->status}." : "We couldn't find that order."];
});
```

Node.js (Express):

```js
app.post('/bot/order-status', express.raw({ type: 'application/json' }), (req, res) => {
  const sig = 'sha256=' + crypto.createHmac('sha256', process.env.BOT_SECRET).update(req.body).digest('hex');
  if (req.get('X-Chatbot-Signature') !== sig) return res.sendStatus(401);
  const { fields } = JSON.parse(req.body);
  res.json({ text: `Order ${fields.order} is being packed.` });
});
```

Test the endpoint without the bot:

```bash
BODY='{"node":7,"label":"test","fields":{"order":"1055","phone":"9876543210"},"context":null}'
SIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "your-secret" | sed 's/^.* //')
curl -s -X POST https://erp.client.com/bot/order-status -H "Content-Type: application/json" -H "X-Chatbot-Signature: sha256=$SIG" -d "$BODY"
```

---

## 13. Bot debugging

### 13.1 Quick checks

```bash
API=http://localhost:8090/api/v1/content/chat
curl -s $API/config                                    # "bot": true ?
curl -s "$API/bot?node=main"                           # the main menu the visitor gets
curl -s "$API/bot?node=main&context=school-12"         # a context menu
curl -s -X POST $API/bot/search -H "Content-Type: application/json" -d '{"q":"refund how long"}'

# menu in the database
php artisan tinker --execute="App\Modules\Tickets\Models\ChatBotNode::orderBy('context')->orderBy('parent_id')->orderBy('sort_order')->get(['id','parent_id','context','label','type','is_active'])->each(fn(\$n)=>print(json_encode(\$n).PHP_EOL));"

# registered project actions
php artisan tinker --execute="print_r(array_map(fn(\$a)=>\$a->label(), App\Modules\Tickets\Support\Bot\ChatBot::actions()));"

# last bot events (unanswered / helpful / not_helpful / handoff)
php artisan tinker --execute="App\Modules\Tickets\Models\ChatBotEvent::latest('id')->take(10)->get()->each(fn(\$e)=>print(json_encode(\$e).PHP_EOL));"

php artisan test --filter=ChatBotTest
```

### 13.2 Symptoms

| Symptom | Cause → fix |
|---|---|
| Bubble opens on the name/email form, no bot | `"bot": false` in `/config`: bot unticked, or no active FAQ and no active button. `/config` is cached 60 s |
| Buttons "Group 1", "Group 2"… | No buttons built, so FAQ group names are the menu. Rename the groups in FAQs, delete test FAQs, or build a menu (§11.1) |
| **New button / FAQ not showing on the website** | Close and reopen the bubble: the menu is re-fetched each time it opens. Still old? The browser has an **old `chat-widget.js`** (cached 1 h, from before this fix): Ctrl+F5. Check `curl $API/bot?node=main` shows the button (active? right context?) |
| Shows on LaunchKit site but not on Next.js | Same API, so it's the widget file cache (Ctrl+F5) or a different `data-context` |
| Context menu not used | `data-context` must match exactly; an empty context menu falls back to the default |
| A FAQ isn't found by typing | Its question lacks the visitor's words. Reword the question (§11.5) or check the score: `php artisan tinker --execute="print_r(array_map(fn(\$r)=>[\$r['faq']->question,\$r['score']], App\Modules\Tickets\Support\Bot\FaqSearch::search('your words')));"` |
| Lookup says "Sorry, I can't check that right now" | **Action:** exception, see `storage/logs/laravel.log`; run `handle()` in tinker. **Webhook:** log has the HTTP error; endpoint must be https, 2xx, `{"text": …}`, under 8 s, signature checked with the same secret |
| Lookup: "This lookup is not set up yet" | The generated `handle()` wasn't filled in |
| Action missing from the builder's *Lookup* list | File not in `app/Bot/`, name not ending in `Action.php`, wrong namespace (`App\Bot`), or doesn't implement `ChatBotAction`. In production: `composer dump-autoload -o` after adding files; config-listed classes need `php artisan config:clear` |
| A button "doesn't work" (goes to main menu) | It was deleted or set inactive; the visitor's old menu still had it. Reopen the bubble |
| Link button missing | Only `https://`, `http://`, `/page`, `mailto:`, `tel:` links are shown |
| 429 while testing | 40 searches / 15 lookups a minute per IP. `php artisan cache:clear` locally |
| Insights stay empty | Preview tries don't count (on purpose). Test on the real website |
| Visitor stuck in a strange state | **+ New chat**, or clear `localStorage` key `lk-chat:<LaunchKit URL>` (F12 › Application) |
| Search error "incomplete object … Faq" | Fixed: the FAQ index was cached as models, which Redis / file caches can't rebuild (`serializable_classes = false`). Update, then `php artisan cache:clear` once |
| Live preview empty / errors | Admin assets not rebuilt: `npm run build` (Docker: the `node` container), Ctrl+F5. F12 › Network: `admin/chat-bot/preview` 200 |

---

## 14. Realtime: WebSockets (Reverb) and polling

### 14.1 How it works

```
 something changes on a ticket (visitor message, agent reply, note, status, assignee)
   └─ Ticket / TicketMessage model event → TicketRealtime::nudge()   (after the DB commit)
        └─ Reverb event "ticket.updated" {what: "message" | "status"}   ← no text, only "fetch now"
             ├─ public  "lkchat.{hash}"   → visitor's bubble   → GET /chat/messages   (token checked as always)
             ├─ private "tickets.{id}"    → agent's ticket page → GET /admin/tickets/{id}/thread
             └─ private "tickets"         → every agent's ticket list + sidebar badge → GET /admin/tickets/live/list, /live/unread
 polling keeps running as a safety net: 30 s with a socket, 4–5 s without
```

Why "nudge, then fetch": one code path for both modes, the same permission checks, nothing secret on the
socket, and a missed nudge is caught by the next poll. Internal notes nudge agents only.

### 14.2 Turn it on

It is on when `BROADCAST_CONNECTION=reverb` and the `reverb` container runs (the Docker setup already has both).
Check: `curl http://localhost:8090/api/v1/content/chat/config` shows `"realtime": {"key": …, "host": …, "port": …}`.

`.env` (LaunchKit):

```dotenv
BROADCAST_CONNECTION=reverb
REVERB_APP_KEY=…            # public, sent to browsers
REVERB_HOST=localhost       # what BROWSERS connect to   (production: ws.client.com or the site domain)
REVERB_PORT=8081            #                            (production: 443)
REVERB_SCHEME=http          #                            (production: https → wss://)
REVERB_INTERNAL_HOST=reverb # what the APP connects to inside Docker
REVERB_INTERNAL_PORT=8080
```

Then `php artisan config:clear`, and rebuild admin assets once (`npm run build`).

**Off:** `BROADCAST_CONNECTION=log` (or `null`). Everything keeps working by polling; `"realtime": null`.

### 14.3 Production

- Browsers must reach Reverb over **wss://**. The production nginx already forwards `/app/…` on the site's own domain
  to the `reverb` container (DEPLOY.md, "Websockets"), so set `REVERB_HOST=<your domain>`, `REVERB_PORT=443`, `REVERB_SCHEME=https`.
- **Separate site** (Next.js on another domain): Reverb accepts any origin (`config/reverb.php` → `allowed_origins`);
  if that site has its own CSP, add `wss://ws.client.com` to `connect-src`.
- **Scale:** each open bubble = one WebSocket. One Reverb process handles thousands; for more, see Laravel Reverb's
  scaling docs (Redis). With polling only, cost is ~1 light request per visitor every 4 s while the panel is open.
- **Reverb down:** the app pauses realtime for 60 s after a failure (so messages never wait for a dead server; connect timeout
  2 s), logs `Ticket realtime nudge not sent (polling continues)`, and both sides poll. Browsers reconnect by themselves.

### 14.4 SaaS mode

Agent channels include the tenant (`tenant.{tenant}.tickets.{id}`), so ticket 5 of tenant A and of tenant B never share a
channel; the channel check also requires the tenant of the request. Visitor channels are unique hashes.

### 14.5 Using another provider (Pusher, Ably, Soketi)

The server side uses Laravel broadcasting, so another Pusher-compatible service is a `.env` change
(`BROADCAST_CONNECTION=pusher` + its keys) plus two small edits:
- `TicketRealtime::enabled()` / `publicConfig()`: read the `pusher` connection and its public host;
- `chat-widget.js` → `realtime()`: the URL (`wss://ws-{cluster}.pusher.com/app/{key}?protocol=7`).
The admin page uses Echo, which already supports Pusher / Ably.

### 14.6 Realtime debugging

| Check | How |
|---|---|
| Realtime on? | `curl …/chat/config` → `realtime` not null. `null`: `BROADCAST_CONNECTION` isn't `reverb`, or `REVERB_APP_KEY` empty; `config:clear` |
| Reverb running? | `docker compose ps reverb`, `docker compose logs -f reverb` |
| Visitor connected? | Website F12 › Network › **WS**: `…/app/{key}?protocol=7…` status 101; Messages tab shows `pusher_internal:subscription_succeeded`, then `ticket.updated` when the agent replies |
| Agent connected? | Admin F12 › Console: `Echo.connector.pusher.connection.state` = `connected`; Network › WS shows `private-tickets.{id}` subscribed. Not there: rebuild admin assets (`npm run build`), Ctrl+F5 |
| `/broadcasting/auth` 403 | The user lacks `tickets.view` (or wrong tenant) |
| App can't reach Reverb | `storage/logs/laravel.log`: "Ticket realtime nudge not sent…" (cURL error 7 = wrong `REVERB_INTERNAL_HOST/PORT`). Realtime retries after 60 s; `php artisan cache:forget tickets.realtime.down` to retry now |
| Browser can't reach Reverb | WS fails / 404: `REVERB_HOST/PORT/SCHEME` are what the **browser** uses (not the Docker name). Production: wss proxy on 443 |
| Still 4–5 s delay | Socket not connected, so polling only. Use the checks above |
| New tickets need a refresh | Admin assets not rebuilt (`npm run build`); F12 › Network › WS should show `private-tickets` subscribed |
| No bell for a new ticket | Queue not running (AdminAlert is queued), or the setting says "Only the assigned agent" and it was assigned to someone else |

Test the push by hand:

```bash
docker compose exec app php artisan tinker --execute="App\Modules\Tickets\Support\TicketRealtime::nudge(App\Modules\Tickets\Models\Ticket::where('channel','chat')->latest('id')->first(), 'message');"
```

The open bubble / ticket page fetches immediately (watch F12 › Network).
