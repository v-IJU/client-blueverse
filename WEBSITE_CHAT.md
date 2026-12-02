# Website chat: how it works, setup and debugging

A chat bubble on the website. Every chat becomes a **ticket** in Admin › Main › Tickets. Agents
answer from the ticket; the visitor sees the answer in the bubble within seconds, or by email if they
have left. It works on LaunchKit's own website and on any separate site (Next.js, React, WordPress,
plain HTML) with one script tag.

| Guide | For |
|---|---|
| This file | Website chat end to end: setup, how it works, code, API, debugging |
| [INTEGRATIONS.md](INTEGRATIONS.md) | Mailboxes (Gmail, Outlook, IMAP), ticket agents, the Connect Hub |
| [HEADLESS.md](HEADLESS.md) | Using LaunchKit as the CMS for a Next.js site |

---

## 1. The whole flow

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

**It's polling, not WebSockets.** Both sides check every few seconds. That works on any domain,
needs no WebSocket setup or visitor login, and feels instant for support chat.

---

## 2. Setup

### 2.1 On LaunchKit's own website

1. Run `php artisan migrate` (adds `tickets.chat_token`, `visitor_last_seen_at` and `page`).
2. Go to System › **Integrations** › **Website chat** › **Set up**.
3. Tick **Show the chat bubble on the website**, fill in the fields (§3) and click **Save**.
4. Open the website. The bubble appears bottom-right; the layout adds the script automatically.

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
3. If that site has its **own** Content-Security-Policy, add the LaunchKit domain to `script-src`
   and `connect-src`.

The widget code lives only in LaunchKit (`/chat-widget.js`). Every site loads it from there, so updating
LaunchKit updates the bubble everywhere.

### 2.3 Production checklist

- [ ] The ticket agent role has `dashboard.view`, `tickets.view`, `tickets.reply` and `tickets.manage` (INTEGRATIONS.md §3.1).
- [ ] **New chats go to** is set (a role or a person). Otherwise everyone with `tickets.view` is notified.
- [ ] **Send emails from** is a connected mailbox, so the visitor's email replies come back into the ticket.
- [ ] The queue (Horizon) is running, so emailed replies get sent.
- [ ] Separate site: its exact origin is in `CORS_ALLOWED_ORIGINS`, then `config:clear` was run.
- [ ] Open the site in a private window, start a chat, reply from the admin, resolve it, and start a new chat.

---

## 3. Settings (Integrations › Website chat)

| Field | Effect | Stored as |
|---|---|---|
| Show the chat bubble | On/off for every site using the widget. Off: no bubble, API returns 404 | `chat_widget_enabled` |
| Title / Colour / Greeting | Bubble header, colour, first message (empty = defaults; colour = brand colour) | `chat_widget_title`, `_color`, `_greeting` |
| New chats go to | Nobody / a role (fewest open tickets first) / one person | `chat_widget_assign_to` (`12` or `role:name`) |
| Send emails from | Mailbox used when replies are emailed; its incoming mail threads back into the ticket | `chat_widget_mailbox` (integration id) |
| Email our replies when the visitor has left | Off: replies only appear in the chat (seen when they come back) | `chat_widget_email_away` |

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
| **Live** badge / "Visitor is in the chat" | Ticket Open or Waiting **and** the visitor's bubble checked in the last **2 minutes** |
| **Where the agent's reply goes** | Live → **shown in the chat** (no email, no signature). Not live → **emailed**, if "email when left" is on, otherwise chat only |
| **What the visitor sees** | Their messages and staff replies only. **Internal notes and history lines are never sent** to the widget |
| **Notifications** | New chat → assignee only (or everyone with `tickets.view` if unassigned). New visitor message → assignee |
| **No auto-acknowledgement email** | Chats don't get the "we received your request" email; the greeting does that job |

---

## 5. Using it (agents)

- Chat tickets have a 💬 icon, show **Live** while the visitor is there, and display the page the chat started on.
- Open the ticket and type under **Reply to customer**. New visitor messages appear while you type,
  because the conversation refreshes every 5 s and your draft is kept.
- Each reply shows **Shown in the chat**, **Sending… / Sent** (emailed), or **Not sent + Try again**.
- **Send and resolve** answers and ends the chat in one step.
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
| Tests | `tests/Feature/ChatWidgetTest.php` |

---

## 7. API reference

Base: `{LaunchKit}/api/v1/content/chat`. JSON. Full docs: `/docs` › "Content · Chat".

| Method | Path | Token | Limit | Returns |
|---|---|---|---|---|
| GET | `/config` | – | 120/min per IP | `{data: {enabled, title, greeting, color, site}}` |
| POST | `/start` | – | **5/min per IP**, honeypot `website` | `201 {token, reference, messages}` · `422` validation · `404` chat off |
| GET | `/messages?after=ID` | `X-Chat-Token` | 120/min per IP | `{messages: [{id, from: visitor\|agent, name, text, at}], status, ended}` · never cached (`no-store`) |
| POST | `/messages?after=ID` | `X-Chat-Token` | **30/min per IP** | `201 {messages}` · `409 {ended: true}` · `404` wrong token or chat off |

`start` body: `{name, email, message, page?}`. `messages` POST body: `{body}`. Message text is plain text.

---

## 8. Inside the widget

- **Finds LaunchKit** from its own `src` (`https://x/chat-widget.js` → `https://x/api/v1/content/chat`).
  To override: `<script src="…" data-api="https://other-host">`.
- **Shadow DOM**: its CSS can't be broken by the site's CSS, and doesn't leak into the site.
- **Storage**: `localStorage["lk-chat:<LaunchKit URL>"]` = `{token, messages (last 200), lastId, seen, name, email, ended}`.
- **Polling**: 4 s with the panel open, 30 s closed (unread badge), none before a chat starts or after
  it ended, and paused while the browser tab is hidden.
- **Safety**: server text is inserted with `textContent` (never `innerHTML`); no cookies (`credentials: 'omit'`).

**Tuning:** the intervals are in `schedule()` in `chat-widget.js` (4000 / 30000) and in `forms.js` (5000).
The "live" window is `subMinutes(2)` in `Ticket::visitorOnline()`.

---

## 9. Security

- The widget file is public, like every chat widget. It contains **no secrets**.
- Reading a chat needs its 48-character random token. The database stores only `sha256(token)`; a wrong token gets 404.
- The visitor API never returns notes, history, other tickets or staff emails.
- Limits: 5 new chats a minute per IP, 30 messages a minute, a honeypot, and max 5000 characters per message.
- CORS lets only your listed sites' browsers call the API. Admin endpoints need login + `tickets.view`.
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
6. **Old widget version** (missing "+ New chat", etc.): the file is cached for 1 h, so press **Ctrl+F5**.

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
| Old behaviour after update | Browser cache: Ctrl+F5 (widget cached 1 h) |
| 429 while testing | Limit of 5 new chats a minute per IP |
| Replies "Sending…" forever | Queue / Horizon not running |
| Agent page not updating | Not a chat ticket, tab hidden, or admin assets not rebuilt |
| "Live" on old ticket | It's still Open/Waiting and the visitor's page is open; resolve it to end the chat |
