# Headless: LaunchKit as CMS + API for a separate website

Use this when the client's public website is built separately (Next.js / React on `client.com`)
and LaunchKit runs only the admin panel and the API (`api.client.com`).

```
 Visitors ──▶ client.com (Next.js, Amplify / Vercel)
                 │  server-side fetch, cached by tags
                 ▼
             api.client.com (LaunchKit) ── /api/v1/content/…    pages, blog, menus, settings
                 │                       ── /api/v1/shop/…       customer accounts (optional)
                 │  content saved in the admin
                 └──▶ POST client.com/api/revalidate {tags}  →  Next.js refreshes only those pages
```

| Part | Repo |
|---|---|
| Backend: admin panel + API (this repo) | `dhina-tech-launchkit-l13` |
| Frontend: Next.js website starter | [`dhina-tech-launchkit-next`](https://github.com/v-IJU/dhina-tech-launchkit-next) |

Staff still edit everything in the admin panel: pages (page builder), blog, sliders, services,
testimonials, FAQs, menus, settings. Enquiries and subscribers from the new website land in the
same Inbox.

---

## 1. Backend setup (LaunchKit)

`.env` on `api.client.com`:

```dotenv
FRONTEND_URL=https://client.com
FRONTEND_REVALIDATE_URL=https://client.com/api/revalidate
FRONTEND_REVALIDATE_SECRET=        # openssl rand -hex 32  (same value in the frontend)
CORS_ALLOWED_ORIGINS=https://client.com,https://www.client.com
# Amplify branch previews (optional):
# CORS_ALLOWED_ORIGIN_PATTERNS=#^https://[a-z0-9-]+\.d123abc\.amplifyapp\.com$#
CONTENT_API_CACHE=300
```

Then `php artisan config:cache` (deploy.sh does it), and when the new website is live:
**Settings → Headless → Send website visitors to the frontend**.

| Setting | What it does |
|---|---|
| `FRONTEND_URL` | Customer emails (reset password, welcome, email confirmed) link to the frontend. CORS default. |
| `FRONTEND_REVALIDATE_URL` + `_SECRET` | After a save in the admin, LaunchKit tells the frontend which content changed. |
| `CORS_ALLOWED_ORIGINS` | Browsers on these domains may call the API (contact form, customer login). |
| `CONTENT_API_CACHE` | Seconds the API keeps each response in Redis. Saving content clears it at once. |
| Headless switch | Pages on `api.client.com` 301 to the same path on `client.com`; robots.txt blocks indexing of the API domain. Admin, API and signed-in staff are not affected. |

The queue worker (Horizon) must run: revalidation is a queued job. Without a worker
(`QUEUE_CONNECTION=sync`) it is sent right after the admin's response instead.

---

## 2. Content API

Base: `https://api.client.com/api/v1/content`. No token. JSON. Full reference with examples:
`/docs` (API docs) → the "Content · …" groups.

| Method | Path | Returns | Revalidate tag |
|---|---|---|---|
| GET | `/site` | name, logo, colours, contact, social, SEO defaults, languages, features | `site` |
| GET | `/menus` | header + footer menus (internal links as paths) | `menus` |
| GET | `/sitemap` | every public path + last change | `content` |
| GET | `/pages` | published pages (title, slug, path) | `pages` |
| GET | `/pages/home` | home page with blocks | `home` |
| GET | `/pages/{slug}` | page with SEO and blocks | `page:{slug}` |
| GET | `/blog/posts?page&per_page&category&tag&featured&q` | post cards + `meta` | `blog` |
| GET | `/blog/posts/{slug}` | full post (HTML), SEO, related | `post:{slug}` |
| GET | `/blog/categories` | categories + post counts | `blog` |
| GET | `/sliders` `/services` `/testimonials` `/faqs?group=` | active items in admin order | same name |
| POST | `/contact` | `{name, email, phone?, subject?, message, page?}` → 201 | – |
| POST | `/newsletter` | `{email}` → 201 | – |
| GET | `/chat/config` | website chat on/off, title, greeting, colour | – |
| POST | `/chat/start`, GET/POST `/chat/messages` | website chat (header `X-Chat-Token`); easiest via `<script src="{LaunchKit}/chat-widget.js">` | – |

- **Language**: `?lang=ta` or the `Accept-Language` header (languages enabled in Settings → Languages).
  Falls back to the main language when a page has no translation.
- **Images** are always absolute URLs (served from `api.client.com/storage/…` or S3/CloudFront).
- **Only published / active** content is returned. Drafts, scheduled posts and inactive items: 404 / hidden.
- **Disabled module** (e.g. Blog off in Admin → Modules): its endpoints return 404 and `site.features.blog` is false.
- **Rate limit**: 120 requests/min per IP. The Next.js *server* fetches for every visitor from one IP,
  so it sends `X-Frontend-Key: <FRONTEND_REVALIDATE_SECRET>` and is not limited. Never send that
  header from the browser.
- **Forms**: 5 per minute per IP. Call them from the browser (so the limit is per visitor).
  Include a hidden empty `website` field: bots that fill it get a fake success.

### A page response

```json
{
  "data": {
    "title": "About", "slug": "about", "path": "/about", "is_home": false, "locale": "en",
    "seo": { "title": "About Acme", "description": "…", "image": "https://api.client.com/storage/og.jpg" },
    "blocks": [
      { "type": "hero", "data": { "heading": "…", "use_sliders": true }, "slides": [ { "title": "…", "image": "https://…" } ] },
      { "type": "features", "data": { "heading": "What we do" }, "services": [ { "title": "Web design", "icon": "bi-brush", "summary": "…" } ] },
      { "type": "stats", "data": { "items": "120+|Projects" }, "items": [ { "value": "120+", "label": "Projects" } ] },
      { "type": "faq", "data": { "group": "Billing" }, "faqs": [ { "question": "…", "answer": "…" } ] },
      { "type": "latest_posts", "data": { "count": 3 }, "posts": [ { "title": "…", "path": "/blog/hello" } ] },
      { "type": "text", "data": { "heading": "…", "body": "<p>HTML</p>" } }
    ]
  }
}
```

Block types: `hero`, `text`, `image_text`, `features`, `stats`, `testimonials`, `faq`,
`latest_posts`, `cta`, `contact_form`, `map`, `gallery`. `data` holds exactly what staff typed in
the page builder; the extra key (`slides`, `services`, `items`, `faqs`, `posts`, `testimonials`,
`images`, `form`) holds the content the block shows, so one request renders the whole page.

HTML fields (`text.body`, post `content`, FAQ answers) are already sanitised by LaunchKit
(HTMLPurifier on save), so rendering them with `dangerouslySetInnerHTML` is safe.

---

## 3. Frontend: the Next.js starter

Start every headless client website from **[dhina-tech-launchkit-next](https://github.com/v-IJU/dhina-tech-launchkit-next)** (Next.js 16, React 19,
Tailwind 4). It already uses every endpoint above: all 12 blocks, blog, menus, contact and newsletter,
customer accounts (sign-in with 2FA, profile, addresses, password, delete), sitemap, robots, the
revalidate webhook, plus Docker and Amplify configs. Its README covers the code in detail.

```bash
git clone https://github.com/v-IJU/dhina-tech-launchkit-next.git client-web && cd client-web
cp .env.example .env.local
npm install && npm run dev            # http://localhost:3000
```

`.env.local`:

```dotenv
LAUNCHKIT_URL=http://localhost:8080             # LaunchKit, used by the Next.js server
NEXT_PUBLIC_LAUNCHKIT_URL=http://localhost:8080 # LaunchKit, used by the browser (forms)
LAUNCHKIT_KEY=<same value as FRONTEND_REVALIDATE_SECRET>
SITE_URL=http://localhost:3000
```

Where the API calls are written in the frontend:

| File | Calls | Runs on |
|---|---|---|
| `lib/content.ts` | Content API `/api/v1/content/…`, cached with tags (`getPage`, `getPosts`, `getSite`…) | server |
| `lib/shop.ts` + `actions/*.ts` | Customer API `/api/v1/shop/…` with the token from an httpOnly cookie | server |
| `lib/browser-api.ts` | `POST /content/contact`, `/content/newsletter` | browser (needs CORS) |
| `app/api/revalidate/route.ts` | the webhook LaunchKit calls → `revalidateTag(tag, { expire: 0 })` | server |

**`LAUNCHKIT_KEY` = `FRONTEND_REVALIDATE_SECRET`**: one random value (`openssl rand -hex 32`) in both
apps. It has two uses: it proves revalidate calls really come from LaunchKit (`X-Revalidate-Secret`), and
it lets the Next.js server skip the 120/min rate limit (`X-Frontend-Key`). Keep it server-side only
(never `NEXT_PUBLIC_`), and use a different value per environment.

## 4. Customer accounts (optional)

If the website has sign-in (Customers module), use the customer API `/api/v1/shop/…`
(API docs → "Customer API"): `auth/register`, `auth/token`, `auth/forgot-password`,
`auth/reset-password`, `profile`, `addresses`, 2FA.

- Call the token endpoint from a **Next.js route handler / server action**, and keep the token in an
  **httpOnly, Secure, SameSite=Lax cookie**. Never store it in localStorage.
- Server components read the cookie and call LaunchKit with `Authorization: Bearer <token>`.
- The frontend needs these pages, because LaunchKit's emails link to them when `FRONTEND_URL` is set:
  - `/reset-password?token=…&email=…` → POST `auth/reset-password`
  - `/account` (welcome email; after email confirmation: `/account?verified=1`)
- The email-confirmation link itself stays on `api.client.com` (it checks the signature there),
  then redirects to `client.com/account?verified=1`.

---

## 5. Deploy

- **Frontend**: AWS Amplify Hosting (or Vercel), SSR. Env vars from §3. Domain `client.com`.
- **LaunchKit**: as usual (DEPLOY.md) on `api.client.com`. Images: keep `/storage` public, or use S3 +
  CloudFront (`UPLOADS_DISK=s3`) and allow that host in `next.config.js` → `images.remotePatterns`.
- **Staging**: the staging frontend points at the staging API (`.env.staging.example`).
  `STAGING_BASIC_AUTH` locks the website pages and admin, never `/api`, so the staging frontend can still fetch.
- After go-live: Settings → Headless → switch on the redirect, so old links and Google results move
  to `client.com` with a 301.

## 6. Local setup and testing (LaunchKit in Docker, Next.js on your PC)

**The Docker gotcha.** Inside a container, `localhost` is the container itself, not your PC. So
LaunchKit (in Docker) must call Next.js (on your PC) at **`host.docker.internal`**. Using
`localhost:3000` gives `cURL error 7: Failed to connect to localhost port 3000` in the error log.

LaunchKit `.env`:

```dotenv
FRONTEND_URL=http://localhost:3000                                  # links in emails (your browser opens them)
FRONTEND_REVALIDATE_URL=http://host.docker.internal:3000/api/revalidate   # called from inside Docker
FRONTEND_REVALIDATE_SECRET=<random, same as LAUNCHKIT_KEY>
CORS_ALLOWED_ORIGINS=http://localhost:3000
```

```bash
# run in the LaunchKit folder (where compose.yaml is)
docker compose exec app php artisan config:clear
docker compose exec app php artisan horizon:terminate     # workers keep the old .env until restarted
```

Next.js: test in **production mode**, because `npm run dev` doesn't cache like production does:

```bash
npm run build && npm start
```

**Step by step**

1. API answers: `curl http://localhost:8080/api/v1/content/site` returns JSON.
2. Webhook and secret (from Git Bash):
   `curl -X POST http://localhost:3000/api/revalidate -H "X-Revalidate-Secret: <secret>" -H "Content-Type: application/json" -d '{"tags":["content"]}'`
   returns `{"revalidated":["content"],…}`. A wrong secret returns 401.
3. Docker can reach Next.js (run from the LaunchKit folder):
   `docker compose exec app curl -s -X POST http://host.docker.internal:3000/api/revalidate -H "X-Revalidate-Secret: <secret>" -H "Content-Type: application/json" -d '{"tags":["content"]}'`
4. Full test: change the home hero heading in Admin → Pages and save. About 5 s later Horizon → Completed
   Jobs shows `RevalidateFrontend`, and refreshing `localhost:3000` shows the new heading.
5. Repeat with a FAQ, a post, Settings → site name and a menu item: each refreshes only its own pages.
6. Without the admin: `docker compose exec app php artisan tinker --execute="App\Core\Headless\ContentChanges::touch(['faqs']);"`
7. Backend tests: `php artisan test --filter=HeadlessContentApiTest`.

```bash
curl -i -H 'Origin: http://localhost:3000' http://localhost:8080/api/v1/content/site | grep -i access-control   # CORS
```

| Problem | Cause / fix |
|---|---|
| `cURL error 7 … localhost port 3000` (error log / Horizon) | Use `host.docker.internal` in `FRONTEND_REVALIDATE_URL`, then `config:clear` + `horizon:terminate` |
| `no configuration file provided` | Run `docker compose` from the LaunchKit folder, not your home folder |
| No `RevalidateFrontend` job after a save | `FRONTEND_REVALIDATE_URL` empty or config still cached; Horizon not running (`docker compose ps`) |
| Job failed with 401 | `FRONTEND_REVALIDATE_SECRET` and `LAUNCHKIT_KEY` differ (restart Next.js after editing `.env.local`) |
| Job completed but the page is unchanged | Testing with `npm run dev`; use `npm run build && npm start` |
| Browser: "blocked by CORS policy" | Origin missing in `CORS_ALLOWED_ORIGINS` (exact scheme + host + port, no trailing slash), then `config:clear` |
| 429 Too Many Requests on the Next.js server | `LAUNCHKIT_KEY` missing or different, so `X-Frontend-Key` doesn't match |
| Images broken on the frontend | `APP_URL` wrong (image URLs are built from it) |
| `/horizon` shows 404 | `optimize:clear`; check `composer show laravel/horizon`; sign in as super admin first |

In production the webhook is just the real URL: `FRONTEND_REVALIDATE_URL=https://client.com/api/revalidate`.

## 7. Adding content to the API (new module)

1. Model: `use TouchesContent;`, `contentTags()` (e.g. `['products']`) and `toContent()` (the public fields).
2. `app/Modules/<Module>/Routes/content.php`:
   `Route::get('products', [Content\ProductController::class, 'index'])->name('products');`
3. Controller: `ContentCache::remember('products', fn () => Product::query()->where('is_active', true)->get()->map->toContent()->all())`.
4. Frontend (`lib/content.ts`): `export const getProducts = async () => (await data<Product[]>('/products', ['products'])) ?? [];`
   The tag matches `contentTags()`, so saving a product refreshes those pages automatically.

## 8. How revalidation works (and where the code is)

Next.js caches every Content API answer (`cache: 'force-cache'`, tags, 1 hour). That keeps the site fast
and puts almost no load on LaunchKit. The catch is that edits wouldn't show for up to an hour. So LaunchKit
tells Next.js exactly which tags changed, and only those answers are fetched again on the next visit.

```
Staff click Save
 → model saved/deleted          TouchesContent trait               app/Core/Headless/TouchesContent.php
 → contentTags()                e.g. ['pages', 'page:about']       each model (Page, Post, Faq, …)
 → ContentChanges::touch()      clears LaunchKit's API cache,      app/Core/Headless/ContentChanges.php
                                adds tags to a pending list,
                                queues ONE job per 5 seconds
 → RevalidateFrontend job       POST FRONTEND_REVALIDATE_URL       app/Core/Headless/RevalidateFrontend.php
                                X-Revalidate-Secret, {"tags":[…]}
 → Next.js                      revalidateTag(tag, {expire: 0})    app/api/revalidate/route.ts (frontend)
 → next visitor                 Next.js fetches fresh data, caches it again for everyone after
```

| Piece | File | Notes |
|---|---|---|
| Trait | `app/Core/Headless/TouchesContent.php` | hooks Eloquent `saved` / `deleted` |
| Tags per model | `contentTags()` in Page (`pages`, `page:{slug}`, `home`), Post (`blog`, `post:{slug}`), Category, Faq, Slider, Service, Testimonial, MenuItem (`menus`, not for admin menus) | must match the tags in the frontend's `lib/content.ts` |
| Settings | `app/Core/Settings/SettingsRepository.php` → `ContentChanges::touch(['site'])` | settings aren't a model |
| Pending tags + 5 s batching | `app/Core/Headless/ContentChanges.php` | cache keys `content-api.pending-tags`, `content-api.revalidate-scheduled` |
| Job | `app/Core/Headless/RevalidateFrontend.php` | 3 tries (10 s, 60 s); on failure the tags are put back for the retry |
| LaunchKit's own response cache | `app/Core/Headless/ContentCache.php` | Redis; `bump()` invalidates everything at once |
| Config | `config/starter.php` → `headless` | `FRONTEND_URL`, `FRONTEND_REVALIDATE_URL`, `FRONTEND_REVALIDATE_SECRET`, `CONTENT_API_CACHE` |

Why a queued job instead of calling Next.js during the save: the save stays instant, it still works
when the website is down or redeploying (the job retries), and several quick saves become one call.
Without a worker (`QUEUE_CONNECTION=sync`), the call is sent right after the admin's response instead.
The 1-hour `revalidate` in the frontend is a backup in case a call is ever lost.

> **Caching rule for content endpoints:** cache plain arrays only (`->toArray()`, `->all()` of arrays). Production caches
> don't rebuild PHP objects (`config/cache.php` → `serializable_classes = false`): a cached model, Collection or `stdClass`
> comes back as `__PHP_Incomplete_Class`. Cast to objects after reading the cache (see `SiteController::site()` → `social`).
> `tests/Feature/CacheSerializationTest.php` checks every endpoint against a real file cache: add new endpoints there.
