# Integrations and Tickets

Clients connect their support mailbox with **one click**: Admin › System › Integrations ›
**Connect Gmail** (or Outlook), sign in, approve. Every email to that address becomes a ticket in
Admin › Main › **Tickets**, and staff replies go out from the same address. The client never
creates an API key, never types a password (for Gmail and Outlook), and never opens a Google or
Microsoft developer console.

| Mailbox | How it connects | What the client does |
|---|---|---|
| Gmail / Google Workspace | Gmail API with OAuth | Click Connect, sign in with Google, approve |
| Outlook.com / Microsoft 365 | Microsoft Graph with OAuth | Click Connect, sign in with Microsoft, approve (some companies: their IT admin approves once) |
| Anything else (cPanel, Zoho, Hostinger…) | IMAP + SMTP with a password | Fill in the server details; the connection is tested before saving |

---

## 1. How one click works: the Connect Hub

Google and Microsoft only let an app connect when it is registered with them, together with every
address they may send the user back to. Registering a new app for every client would bring back
the work we want to remove. So **Dhina Technologies registers one app with each provider, on one
central site: the Connect Hub** (e.g. `connect.dhinatech.com`). Every client install connects
through it.

```
 client1.com/admin ─ "Connect Gmail" ─▶ connect.dhinatech.com ──▶ Google sign-in + approve
        ▲                                  │ stores the refresh token (encrypted)
        └──── back, signed result ─────────┘
 client1.com fetches mail: asks the hub for a 1-hour access token, then talks to Gmail directly.
```

- The **provider client secrets and the refresh tokens stay on the hub only**. A client install
  holds only an id of its connection.
- Installs and the hub authenticate with a shared secret (HMAC). Browser hand-offs are signed and
  expire after 10 minutes. Server calls are signed and rejected when older than 5 minutes. The
  hub only sends the browser back to the hosts registered for that install.
- The hub is a normal LaunchKit deployment with `INTEGRATIONS_HUB_SERVER=true`. You don't need a
  separate codebase.

**Three ways an install can run:**

| Mode | `.env` | When |
|---|---|---|
| Through the hub (normal) | `INTEGRATIONS_HUB_URL`, `INTEGRATIONS_HUB_INSTALL_ID`, `INTEGRATIONS_HUB_SECRET` | Every client site |
| The hub itself | `INTEGRATIONS_HUB_SERVER=true` + provider keys | `connect.dhinatech.com` (it can also connect its own mailboxes) |
| Standalone | provider keys only | A client with their own Google / Microsoft app, or local testing |

With none of these set, only "Other email (IMAP)" is offered.

### 1.1 Without the hub: which option when

| Client's mailbox | Use | Hub needed? |
|---|---|---|
| Hosting mailbox (cPanel, Hostinger, GoDaddy…), Zoho | **Other email (IMAP)**, with the mailbox password | No |
| Gmail with 2-Step Verification | **IMAP** with an app password, or option A / B below | No |
| Google Workspace (own domain on Google) | **A**: the client's own Google app, *Internal* (no verification, no warning) | No |
| Microsoft 365 / Outlook.com | **A**: the client's own Microsoft app, or **B**: your app (Microsoft no longer accepts passwords for IMAP) | No |
| Many clients, nobody registering apps | **C**: the Connect Hub | Yes |

- **A. The client's own app.** Their Google Workspace or Microsoft 365 admin registers the app in their own console:
  - Google: Audience **Internal**.
  - Microsoft: "Accounts in this organizational directory only", with `MICROSOFT_TENANT=<their tenant ID>`.

  The keys go in **that client's** `.env`. It's free, and there are no warnings and no verification.
- **B. Your own app**, registered with your **personal** account. The keys go in the client's `.env`.
  - Google: your Gmail account, **External**, then **Publish app**. Never leave it in "Testing": connections then expire after 7 days. It shows an "unverified" warning and allows 100 users until verified.
  - Microsoft: a personal Microsoft account first needs a free directory (azure.microsoft.com/free; Visa or Mastercard for verification only, RuPay is not accepted). Use `MICROSOFT_TENANT=common`.
- **C. The Connect Hub**: see §2. Use it when you have many clients.

The admin page walks you through this: each Gmail and Outlook card has a **How to set up** button with
these steps and **this site's exact redirect URLs** (built from `APP_URL`). "Why the Connect Hub?" at
the top explains the choice. A and B use standalone mode (provider keys in `.env`, no `INTEGRATIONS_HUB_*`).

**Turning one-click connect on or off:** Settings › **Integrations** has a switch for Gmail and one for Outlook.
Turned off, the card is hidden and connecting is blocked; mailboxes already connected keep working
until they are disconnected. IMAP is always available.

| Switch | Where |
|---|---|
| Show / allow the Gmail or Outlook card | Settings › Integrations (per site) |
| This app is the hub for other sites | `.env` `INTEGRATIONS_HUB_SERVER=true` |
| This site uses a hub | `.env` `INTEGRATIONS_HUB_URL` + install ID + secret (empty = not used) |

---

## 2. One-time setup (Dhina Technologies)

### 2.1 Deploy the hub

Deploy LaunchKit to `connect.dhinatech.com` (DEPLOY.md), then set:

```dotenv
INTEGRATIONS_HUB_SERVER=true
MICROSOFT_CLIENT_ID=
MICROSOFT_CLIENT_SECRET=
MICROSOFT_TENANT=common
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=
```

The redirect URIs to register with the providers are:

```
https://connect.dhinatech.com/integrations-hub/callback/google
https://connect.dhinatech.com/integrations-hub/callback/microsoft
https://connect.dhinatech.com/integrations-hub/microsoft/consented     (IT admin approval)
```

### 2.2 Microsoft (Outlook / Microsoft 365)

1. Go to [Microsoft Entra admin center](https://entra.microsoft.com) › App registrations › **New registration**.
   - Name: e.g. "Dhina Technologies Connect" (customers see this name).
   - Supported account types: **Accounts in any organizational directory and personal Microsoft accounts**.
   - Redirect URI: *Web*, `https://connect.dhinatech.com/integrations-hub/callback/microsoft`.
2. Under Authentication, add the second redirect URI, `…/integrations-hub/microsoft/consented`.
3. Under Certificates & secrets, create a **New client secret**. Copy the value into `MICROSOFT_CLIENT_SECRET`;
   the Application (client) ID goes into `MICROSOFT_CLIENT_ID`. Secrets expire, so set a calendar
   reminder to rotate it before the expiry date.
4. Under API permissions › Microsoft Graph › **Delegated**, add `offline_access`, `openid`, `email`,
   `User.Read`, `Mail.ReadWrite` and `Mail.Send`.
5. Under Branding & properties, complete **Publisher verification** (free, needs a Microsoft AI Cloud Partner
   Program ID). Customers then see a blue "verified" badge, and many company tenants only allow
   verified apps.

Company tenants that block user consent show "Need admin approval" when someone connects. The
Outlook card in Integrations has an **IT admin approval link**: the customer's IT admin opens it
once and approves for the whole organisation.

### 2.3 Google (Gmail / Google Workspace)

1. Go to [Google Cloud console](https://console.cloud.google.com), create a project ("Dhina Technologies Connect"),
   and enable the **Gmail API**.
2. Google Auth Platform (OAuth consent screen):
   - Audience: **External**.
   - Branding: app name, logo, support email, home page, privacy policy, terms. The domains must be
     verified in Search Console.
   - Data access: add `openid`, `email`, `https://www.googleapis.com/auth/gmail.modify` and
     `https://www.googleapis.com/auth/gmail.send`.
3. Clients: **Create OAuth client**, type *Web application*, authorised redirect URI
   `https://connect.dhinatech.com/integrations-hub/callback/google`. Put the ID and secret in `.env`.
4. **Verification:** `gmail.modify` is a *restricted* scope. Before the app is verified:
   - users see an "unverified app" warning (Advanced › Continue)
   - it works for up to 100 users, which is fine for the first clients and for testing (add test users under Audience)

   For production, submit for verification. Restricted scopes also need an annual third-party
   security assessment (CASA); Google contacts you when it's time. Start this early: it takes weeks.

### 2.4 Register each client site on the hub

On the hub server:

```bash
php artisan integrations:hub-install "Acme Pvt Ltd" https://acme.com https://www.acme.com
```

It prints three lines. Put them in **the client's** `.env`, then run `php artisan config:clear` on the client:

```dotenv
INTEGRATIONS_HUB_URL=https://connect.dhinatech.com
INTEGRATIONS_HUB_INSTALL_ID=acme-pvt-ltd-k3f9xq
INTEGRATIONS_HUB_SECRET=…64 characters…
```

| Command | What it does |
|---|---|
| `php artisan integrations:hub-install --list` | Lists all installs, their connection count and when they were last seen |
| `php artisan integrations:hub-install --disable=acme-pvt-ltd-k3f9xq` | Client left: blocks connecting and tokens immediately |
| `php artisan integrations:hub-install --rotate=acme-pvt-ltd-k3f9xq` | Issues a new secret (secret lost or leaked) |

The URLs are the client's admin domains; the hub only redirects back to those hosts.

---

## 3. Using it (the client)

**Connecting**
1. Go to System › Integrations › **Connect Gmail** (or Outlook), sign in and approve. You're back on the page with
   "Connected", and new mail is checked every minute.
2. On the mailbox card:
   - **Name**: how the mailbox appears in the admin.
   - **New tickets go to** (see §3.1): nobody, one person, or shared between a role.
   - **Create tickets**: switch it off to pause the mailbox without disconnecting it.
3. Card buttons:
   - **Test**: checks the connection.
   - **Fetch now**: checks for mail without waiting for the next minute.
   - **Reconnect**: needed when access was removed or the password changed; the card turns red.
   - **Disconnect**: stops the mailbox; existing tickets are kept.

**Tickets**
- Tabs: **Open**, **Mine**, **Unassigned**, **Resolved**, **All**. Search by subject, email or ticket number. Unread tickets show
  "NEW" and are counted in the sidebar badge.
- Status, priority and assignee save as soon as you change them. Assigning someone notifies them.
- **Reply to customer** is emailed from the connected mailbox. You can add Cc and attachments, and choose
  "waiting on customer", "resolve" or "keep open". The first person who replies becomes the
  assignee if nobody is.
- **Internal note** is visible to staff only and never emailed.
- Each reply shows "Sending…", then "Sent", or "Not sent: reason" with a **Try again** button.
- **New ticket** is for phone calls and walk-ins. It is logged as a note, or emailed to the customer.

### 3.1 Ticket agents and assignment

**Set up a ticket agent role (once)**
1. Go to Access control › Roles › New role, e.g. "Ticket agent", and tick under Tickets:

   | Permission | Lets the agent |
   |---|---|
   | `view` | See tickets |
   | `reply` | Reply and add internal notes |
   | `manage` | Assign / reassign, change status and priority, create tickets (leave it off if only supervisors may reassign) |
   | `delete` | Delete tickets (usually off for agents) |

2. Give your agents that role (Users › edit › Roles).
3. In Integrations › your mailbox › **New tickets go to**, choose one of:
   - **Role: Ticket agent**: new tickets are shared between the active agents. Each new ticket goes to the
     agent with the fewest open tickets; on a tie, to the one who got a ticket longest ago.
     Deactivated users are skipped.
   - **One person**: everything goes to them.
   - **Nobody**: tickets stay unassigned, and everyone who can see tickets is notified; someone picks it up.

**Who gets notified** (bell + toast, live with Reverb). Settings › Tickets › **Who gets a bell notification for a new ticket**:

| Setting | New ticket, assigned | New ticket, unassigned | Customer reply |
|---|---|---|---|
| **The assigned agent + supervisors** (default) | assignee + everyone with `tickets.manage` + super admins | everyone with `tickets.view` | assignee (unassigned: everyone with `tickets.view`) |
| Only the assigned agent | assignee | everyone with `tickets.view` | same |
| Everyone who can see tickets | everyone with `tickets.view` | everyone with `tickets.view` | same |

- Nobody is notified twice (an assignee who is also a supervisor gets one bell).
- The bell is sent through the **queue**: Horizon must run (`docker compose ps horizon`). No bell at all = check the queue first.
- Code: `app/Modules/Tickets/Support/TicketNotifier.php`.

**Live ticket list:** the Tickets list, its tab counts and the sidebar **Tickets** badge update by themselves when a
ticket arrives or changes: instantly with Reverb (private channel `tickets`, needs `tickets.view`), otherwise the list
checks every 20 s and the badge every 60 s. Code: `app/Modules/Tickets/Resources/js/admin/tickets-live.js`,
`TicketController::list()` / `unread()`.

**Reassigning**: anyone with `tickets.manage` (an agent or the super admin) changes **Assigned to** on the
ticket. The new person is notified, and the conversation gets a history line, e.g. "Anu assigned this to Ravi".
Status and priority changes are logged the same way. Whoever replies first to an unassigned
ticket takes it.

**Settings › Tickets**
- The ticket number prefix (TKT-00042).
- Whether closed tickets reopen when the customer replies.
- The automatic "we received your request" email.
- The signature added under staff replies.

**Permissions**
- `tickets.view`: see tickets.
- `tickets.reply`: reply and add notes.
- `tickets.manage`: change status, priority and assignee, and create tickets.
- `tickets.delete`: delete tickets.
- `integrations.view` and `integrations.manage`: see and manage mailboxes.

---

## 3.2 Website chat

Full guide (flow, code, API, debugging): **[WEBSITE_CHAT.md](WEBSITE_CHAT.md)**.

A chat bubble on the website; every chat becomes a ticket (channel "Website chat"). There's nothing to connect and nothing to approve.

**Switch it on:** System › Integrations › **Website chat** › Set up:
- **Show the chat bubble**, plus the title, colour and greeting.
- **New chats go to**: nobody, one person, or shared between a role (same rules as mailboxes).
- **Send emails from**: pick a connected mailbox, so the visitor's email replies come back into the same
  ticket. Empty = the site's normal email (`MAIL_*`).
- **Email our replies when the visitor has left**: on by default.

**How it works**
- **Visitor:** clicks the bubble, enters name, email and message. A ticket is created and the agent is
  notified. The conversation stays in their browser, so it's still there after a reload or days later,
  and they can keep writing for as long as the ticket is **Open** or **Waiting on customer**.
- **When the chat ends:** an agent marks the ticket **Resolved** or **Closed** (e.g. "Send and resolve"). The
  visitor sees "This conversation has ended" and a **Start a new chat** button, with name and email already
  filled in. Their next question becomes a **new ticket**, so old and new questions never mix; the
  old ticket shows under "Other tickets from …". The **+ New chat** button in the widget header does the
  same at any time.
- **Agent:** the ticket shows "Website chat", **Live** / "Visitor is in the chat", and the page it started on.
  The conversation refreshes by itself every 5 s, so new visitor messages appear while you type.
- **Agent reply:**
  - while the visitor is there, it appears in their chat window within a few seconds (marked "Shown in the chat")
  - after they've left (no activity for 2 min), it's **emailed**, if that setting is on
- Internal notes and history lines are never shown to the visitor.

**Separate website (Next.js…):** add
`<script src="https://your-launchkit-domain/chat-widget.js" defer></script>` (the Next.js starter does
this automatically when `features.chat_widget` is true) and put that site in `CORS_ALLOWED_ORIGINS`.

**Safety**
- The visitor gets a random token, kept in their browser; only its hash is stored.
- Starting a chat is limited to 5 a minute per visitor (with a honeypot), sending to 30 a minute.
- Everything shown in the widget is plain text, and the widget's styles are isolated (shadow DOM).
- The message endpoints are never cached.

API: `GET /api/v1/content/chat/config`, `POST …/chat/start`, `GET|POST …/chat/messages`
(header `X-Chat-Token`; `ended: true` / 409 once the ticket is resolved or closed). See `/docs` › "Content · Chat".

---

## 4. How emails become tickets

```
Scheduler (every minute) ─ tickets:fetch ─▶ one queued FetchMailbox job per mailbox (unique)
   → driver->fetch(): new emails since the saved cursor, as raw MIME
       Gmail:   Gmail API  (in:inbox -from:me after:<cursor>)
       Outlook: Graph      (Inbox, receivedDateTime ≥ cursor, message $value)
       IMAP:    UID > last UID
   → InboundProcessor: new ticket or reply → mark read in the mailbox
Staff reply → SendTicketMessage job → driver->send(): Gmail API / Graph sendMail (MIME) / SMTP
```

**Rules**
- **Threading**: an email whose `In-Reply-To` or `References` matches a message on a ticket goes to that ticket. Otherwise
  `[TKT-00042]` in the subject is used, but only when the sender is that ticket's customer, so
  strangers can't post into a ticket by guessing its number.
- **Never ticketed, never answered:**
  - out-of-office and auto-replies (`Auto-Submitted`, `X-Autoreply`, `Precedence: bulk/junk/list`)
  - bounces (`mailer-daemon`, `postmaster`) and `noreply@` senders
  - copies of our own mail
  - emails already imported

  This prevents mail loops.
- **Safety:**
  - Email HTML is cleaned with HTML Purifier (no scripts, forms or event handlers). Remote images
    are blocked by the admin's CSP, so tracking pixels don't fire.
  - Inline images are stored and shown from the app.
  - The quoted earlier conversation is split off and collapsed.
- **Attachments** are saved on the private `tickets` disk (`TICKETS_DISK=local|s3`) and downloaded only after a
  permission check, with `nosniff`. Anything over `INTEGRATIONS_MAX_ATTACHMENT_MB` is skipped.
- **Outgoing mail:**
  - From: "Agent name · Site name" <the mailbox address>.
  - Our own Message-ID, plus In-Reply-To and References, so the reply stays in the customer's
    thread; in Gmail it stays in the same conversation.
  - Automatic emails carry `Auto-Submitted: auto-replied`.
- **Failures**: a mailbox error marks the card "Error", retries with back-off (2, 4, 8, then every 15 min) and alerts
  admins after 3 failures in a row (once). Removed OAuth access (Outlook / Gmail API) marks it "Reconnect needed" at once
  and alerts admins. A failed reply notifies the agent who wrote it.
- **Refused IMAP login** (Gmail, Yahoo, cPanel…): servers sometimes refuse a *valid* app password (busy, too many
  logins, a security check). So a refusal is retried with the same back-off and shown as "Error … Retrying automatically
  (try 2)", with the server's own words. Only after 5 refusals in a row over 30+ minutes does it say **Reconnect needed**
  (one alert). Even then it retries hourly and goes back to **Connected** by itself when the login works again.
  "Fetch now" and "Test" try immediately. Tuning: `config/integrations.php` → `mail.login_failures_before_reconnect`,
  `mail.login_failing_minutes_before_reconnect`.
- **Check frequency**: Outlook / Gmail API every minute; IMAP every 2 minutes (each IMAP check is a login; 720 a day
  keeps Gmail happy). `INTEGRATIONS_IMAP_INTERVAL=1` for every minute.

The queue (Horizon) must run. Without a worker, `QUEUE_CONNECTION=sync` works for small sites;
fetching still runs from the scheduler.

---

## 5. Local testing

**IMAP (no hub needed):** connect any test mailbox (Mailtrap, a cPanel test account, or Dovecot
in Docker) under "Other email (IMAP)", send it an email, then:

```bash
php artisan tickets:fetch --now          # runs here and prints "Support (help@x.com): 1 new"
php artisan schedule:work                # or keep the scheduler running
```

**Gmail / Outlook locally:** use standalone mode with your own test app:
1. Put the provider keys in `.env`.
2. Register `http://localhost:8080/integrations-hub/callback/microsoft` (or `/google`) as a redirect URI.
   Google allows `http://localhost`; Microsoft allows `http://localhost`.
3. Click Connect.

To test the hub and client pair locally, run two copies (e.g. ports 8080 and 8090). Make 8080 the hub with
`INTEGRATIONS_HUB_SERVER=true` and the keys, run `integrations:hub-install "Local" http://localhost:8090`
there, then put the printed lines in the 8090 copy's `.env`.

Automated tests: `php artisan test --filter=IntegrationsTicketsTest`. These cover:
- the full OAuth round trip through the hub
- signatures, refresh and revoke
- the Gmail and Outlook drivers
- threading and loop rules
- the admin screens

A real IMAP round trip runs when Dovecot listens on 127.0.0.1:1143.

---

## 6. Troubleshooting

| What you see | Cause / fix |
|---|---|
| Card says "Needs the Connect Hub" | The client's `.env` has no `INTEGRATIONS_HUB_*` lines; add them and run `config:clear` |
| Hub page: "Unknown install" | Run `integrations:hub-install` on the hub, or the install was disabled |
| Hub page: "return address is not registered" | The admin is on a domain that wasn't passed to `hub-install`; run it again with that URL |
| Google: "This app isn't verified" | Normal before verification (Advanced › Continue). Over 100 users: complete verification |
| Microsoft: "Need admin approval" | Send the IT admin the approval link from the Outlook card |
| "Reconnect needed" | The user removed access, changed their password (Microsoft), or the refresh token expired; click Reconnect |
| IMAP: "refused the login … Retrying automatically" | Usually temporary (Gmail does this a few times a week): it retries by itself, nothing to do. Same message for hours → see the next row |
| IMAP: "Reconnect needed … kept refusing" | Wrong / revoked password, or the provider needs an app password (Gmail, Yahoo, iCloud, Zoho with 2FA). Gmail: make a new App password (myaccount.google.com › Security › App passwords), paste it in **Mailbox settings**. Server words `[ALERT] Web login required` / `Please log in via your web browser`: sign in to that Gmail once in a browser from the same network, then click Test |
| IMAP: "Could not connect" | Network / host / port problem (not the password). Retried with back-off |
| No new tickets | Is the scheduler running? (`schedule:work` or cron). Is the queue running? Is "Create tickets" on? Is the email automated? |
| Reply "Not sent" | Read the reason on the reply. Fix the mailbox (Reconnect / password), then click **Try again** |

---

## 7. Adding more integrations (WhatsApp next)

Each service is a definition plus a driver:

1. In `app/Modules/Integrations/Support/Providers.php`, add the label, icon and description, plus OAuth endpoints and scopes if it uses OAuth.
2. Add a driver. Mailboxes implement `Support/Mail/MailboxDriver` (fetch, markProcessed, send, test).
   Other kinds get their own interface.
3. OAuth providers work through the same hub flow with no extra code. Add the provider name to the
   callback route's `whereIn`, and register its redirect URI.

**WhatsApp** (Meta Cloud API) uses Meta's *Embedded Signup* popup instead of a redirect. The
client connects their number in Meta's window; the hub (as a Meta Tech Provider) receives the
business token and phone number id, subscribes to the webhook, and incoming messages land in the
same Tickets inbox. This needs Meta business verification and app review first.
