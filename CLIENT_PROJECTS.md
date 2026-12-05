# Using LaunchKit for client projects

How to start a client project from LaunchKit, customise it safely, and keep pulling LaunchKit's new
features and fixes into it for years. Works the same whether the client repo is on GitHub or GitLab.

```
LaunchKit (GitHub, private)  = "upstream"   ← new features & fixes are built here, released as tags v1.3.0, v1.4.0…
        │  git fetch + git merge <tag>   (when YOU decide)
        ├──▶ client-school-uniform   (GitLab)  = "origin" of that project
        ├──▶ client-florist          (GitHub)
        └──▶ client-hms              (GitLab)
```

Every client repo has two remotes:

| Remote | Points to | Used for |
|---|---|---|
| `origin` | The client's own repo | Everyday work, pushes, CI/CD, deploys |
| `upstream` | LaunchKit | Only **fetching** new LaunchKit releases (never pushed to) |

The same applies to the Next.js starter (`launchkit-next`): each client's Next.js repo has its own `upstream`.

---

## 0. Before the first client project (once)

Clients start from a **tag**, so LaunchKit needs one first:

```bash
cd launchkit                                   # your clone of dhina-tech-launchkit-l13
git checkout main && git pull
# unzip update-v1.3.zip over it (if not done yet), then:
php artisan test                               # all green
git add -A && git commit -m "LaunchKit v1.3.0"
git tag -a v1.3.0 -m "v1.3.0: SaaS mode, customers, tickets, chat bot, headless API, QA hooks"
git push origin main --tags
```

**GitHub access** (both repos private):

| Repo | Who |
|---|---|
| `v-IJU/dhina-tech-launchkit-l13` | You and the developers who update clients from LaunchKit (read is enough for them) |
| `v-IJU/client-<name>` (or the client's org) | The client project team (write); the client only if the contract says so |

A developer without LaunchKit access can still work on the client repo; only the person who merges LaunchKit
releases needs it.

**Several projects on one PC:** each copy needs its own Docker name and ports in `.env`, or they clash:

| `.env` | LaunchKit | Client 1 | Client 2 |
|---|---|---|---|
| `COMPOSE_PROJECT_NAME` | `launchkit` | `client-florist` | `client-school` |
| `APP_PORT` | 8090 | 8100 | 8110 |
| `REVERB_PORT` | 8091 | 8101 | 8111 |
| `FORWARD_DB_PORT` | 3307 | 3317 | 3327 |
| `FORWARD_PMA_PORT` / `FORWARD_MAILPIT_PORT` / `VITE_PORT` | 8082 / 8025 / 5173 | 8102 / 8026 / 5174 | 8112 / 8027 / 5175 |

---

## 1. Start a new client project

**Don't** use GitHub's "Use this template" button or download a zip: both lose the git history, and then
LaunchKit updates can't be merged.

```bash
# 1. Clone LaunchKit with its history
git clone git@github.com:v-IJU/dhina-tech-launchkit-l13.git client-florist
cd client-florist

# 2. LaunchKit becomes "upstream" (fetch only), the client repo becomes "origin"
git remote rename origin upstream
git remote set-url --push upstream no-push          # nobody can push client code into LaunchKit by mistake
git remote add origin git@gitlab.com:client-group/client-florist.git    # or a GitHub URL

# 3. Start from the latest release, not unfinished work
git fetch upstream --tags
git checkout -B main v1.3.0                          # the newest LaunchKit tag
git push -u origin main
git push origin --tags                               # keeps LaunchKit version tags in the client repo too

git remote -v                                        # check: origin = client, upstream = LaunchKit (push: no-push)
```

Then set the project up as usual (README.md: Docker, `.env`, `php artisan migrate --seed`, `npm run build`)
and record it in the [client register](#8-client-register).

### First things to change for the client (no code)

| What | Where |
|---|---|
| Name, logo, colours, contact details, social links | Admin › Settings |
| Which modules are on (Blog, FAQs, Tickets, Customers…) | Admin › Modules |
| Website pages, menus, sliders, services | Admin › CMS |
| Email, chat widget, chat bot, mailboxes | Admin › Integrations |
| Server, mail, storage, Reverb, SaaS on/off | `.env` |

Everything in this table is data or configuration: it never conflicts with LaunchKit updates.

---

## 2. Rules for client changes (this is what keeps updates easy)

A LaunchKit update only causes conflicts where **both** LaunchKit and the client changed the same lines.
Follow these and most updates merge with zero conflicts.

1. **Client features go in their own module.** `php artisan make:module FloristOrders` →
   `app/Modules/FloristOrders/` (routes, models, views, migrations, permissions, menu). Don't add client
   features inside LaunchKit's modules.
2. **Settings and config before code.** If something can be a setting, `.env` value or admin option, do that.
3. **Bugs in LaunchKit get fixed in LaunchKit.** Found a bug while working on a client? Fix it in the
   LaunchKit repo, release a patch (`v1.3.1`), then merge that into the client (section 4). Fixing it only in
   the client repo means it conflicts later and the other clients never get the fix.
4. **Website design is expected to differ.** Theme views, CSS and images under `resources/views/web/` and
   `resources/web/` may be changed per client; conflicts there are normal and quick to resolve.
5. **Must change a LaunchKit core file?** Keep it small and mark it, so the next merge is easy to understand:
   ```php
   // CLIENT(florist): branch is required on orders. Remove if LaunchKit adds branch support.
   ```
   Find them all with `git grep -n "CLIENT("`. If the same change is needed for a second client, move it into
   LaunchKit as a setting instead.
6. **Migrations: only add.** Client migrations live in the client module. Never edit or rename a migration that
   came from LaunchKit; add a new one instead.
7. **Client-only packages** (`composer require …`, `npm install …`) are fine. Note them in the client
   register: they matter when resolving lock-file conflicts.

---

## 3. Which LaunchKit version is a client on?

```bash
git describe --tags --abbrev=0 --match "v*"     # e.g. v1.3.0
git log --oneline v1.3.0..upstream/main         # what's new in LaunchKit since then (after git fetch upstream)
```

Read `UPDATE.md` in LaunchKit for what each release changes and the upgrade steps it needs.

---

## 4. Update a client project to a new LaunchKit release

Do it on a branch, test on staging, then merge, like any other change.

```bash
git fetch upstream --tags
git checkout main && git pull
git checkout -b update/launchkit-v1.4.0

git merge v1.4.0                                 # the release tag, never upstream/main
```

**No conflicts?** Go to "After merging" below.

**Conflicts?** Git lists the files. For each one:

| File | How to resolve |
|---|---|
| A LaunchKit file you didn't change on purpose | Take LaunchKit's version: `git checkout --theirs path/to/file` |
| A file with a `CLIENT(` mark | Keep both: LaunchKit's new code + your marked change |
| Theme views / CSS | Keep the client's design, add LaunchKit's new bits if needed |
| `composer.lock` | `git checkout --theirs composer.lock`, then `composer update --lock` (plus `composer require` for any client-only packages listed in the register) |
| `package-lock.json` | `git checkout --theirs package-lock.json`, then `npm install` |
| `composer.json` / `package.json` | Merge by hand: keep LaunchKit's versions plus the client's extra packages |

```bash
git add -A && git commit                         # finish the merge
```

**After merging** (also listed in `UPDATE.md` for that release):

```bash
composer install
php artisan migrate
npm install && npm run build
php artisan optimize:clear
php artisan test                                  # all green before pushing
```

Then:

```bash
git push origin update/launchkit-v1.4.0
```

1. Open a Pull Request (GitHub) or Merge Request (GitLab).
2. Deploy the branch to the client's **staging**.
3. Run the QA Lab smoke test: `npm run lab -- smoke <client-staging>`.
4. Check the new features' settings (see `UPDATE.md`).
5. Merge, deploy to production, and update the client register.

**Skip releases?** Fine: merge the newest tag directly (e.g. v1.3.0 → v1.6.0). Read the `UPDATE.md` notes of
every release in between.

### Only one fix, not the whole release

```bash
git fetch upstream
git log --oneline upstream/main -20              # find the commit
git cherry-pick <commit-sha>
```

Use this for urgent fixes; still merge the full release later (git recognises the picked commit).

---

## 5. Contribute a client feature back to LaunchKit

When a feature built for one client is useful to others:

1. Make it generic **in the LaunchKit repo** (settings instead of client-specific values, its own module).
2. Release it in LaunchKit (section 7).
3. In the original client repo, merge that release and delete the client-only version, so it isn't kept twice.

---

## 6. Client repo on GitLab

Nothing changes: `origin` is a GitLab URL, `upstream` stays on GitHub. Your machine needs an SSH key on
**both** GitHub and GitLab (one key can be added to both).

- The client's own developers don't need access to LaunchKit. You (or your lead) do the LaunchKit merge and push
  the branch to GitLab; they review and merge the Merge Request.
- The client's GitLab CI/CD is unaffected: an update is just a normal Merge Request.

**Optional: keep a copy of LaunchKit on GitLab.** If most client projects are on GitLab, mirror LaunchKit into
your GitLab group automatically, and use it as `upstream`:

```yaml
# .github/workflows/mirror-to-gitlab.yml   (in the LaunchKit GitHub repo; secret GITLAB_TOKEN = GitLab write token)
name: Mirror to GitLab
on:
  push: { branches: [main], tags: ['v*'] }
jobs:
  mirror:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
        with: { fetch-depth: 0 }
      - run: |
          git remote add gitlab "https://oauth2:${{ secrets.GITLAB_TOKEN }}@gitlab.com/dhina/launchkit.git"
          git push gitlab main --force
          git push gitlab --tags --force
```

```bash
git remote set-url upstream git@gitlab.com:dhina/launchkit.git     # in client repos that should use the mirror
```

---

## 7. Releasing LaunchKit (maintainer side)

Client projects only ever merge **tags**, so every release follows the same routine:

1. Work on branches in the LaunchKit repo, merge into `main` when finished and tested.
2. Keep changes **additive**: new columns with defaults, new settings with defaults, new modules off by default
   when they change behaviour. Breaking changes need a clear note.
3. Add the release to `UPDATE.md`: what's new, the upgrade steps (migrate, build, settings), and breaking changes.
4. All checks green: `php artisan test`, Pint, Larastan, QA Lab smoke on LaunchKit's staging.
5. Tag and push:
   ```bash
   git tag -a v1.4.0 -m "v1.4.0: WhatsApp channel, …"
   git push origin main --tags
   ```

Version numbers: `v1.4.0` = new features, `v1.4.1` = fixes only (safe to merge any time), `v2.0.0` = breaking
changes (plan the client updates).

---

## 8. Client register

Keep one table (in this file, a sheet, or your project tool) so you always know who is on what:

| Client | Repo | Host | LaunchKit version | Last updated | Client-only packages | `CLIENT(` changes | Notes |
|---|---|---|---|---|---|---|---|
| School uniform | client-school-uniform | GitLab | v1.3.0 | 2026-12-05 | maatwebsite/excel | 2 | School-wise processing module |
| Florist | client-florist | GitHub | v1.3.0 | 2026-12-05 | - | 0 | |

---

## 9. Problems and fixes

| Problem | Cause | Fix |
|---|---|---|
| `fatal: refusing to merge unrelated histories` | Project was created with "Use this template" or a zip | One-time: `git merge v1.4.0 --allow-unrelated-histories`, resolve everything carefully, then follow this guide from now on |
| Hundreds of conflicts | Files reformatted, or LaunchKit code edited widely | Take LaunchKit's version for untouched files (`git checkout --theirs …`), re-apply real client changes as a module |
| `git push upstream` fails with "no-push" | Working as intended | Push to `origin` |
| Migration error after merging | A client migration depends on a table LaunchKit changed | Fix the client migration with a new migration; never edit LaunchKit's |
| New feature missing after merge | Its module or setting is off by default | Check `UPDATE.md` for that release; Admin › Modules / Settings |
| Assets look old | Not rebuilt | `npm run build`, then Ctrl+F5 |
| Merged the wrong thing | - | `git merge --abort` (during the merge) or reset the update branch: `git reset --hard main` |

---

## 10. Client repo: only the client's README

A client repo keeps **only its own `README.md`** (how to set up and run their project). Delete LaunchKit's other
guides right after cloning; they stay in LaunchKit, where we read them. Deleting them causes no problems later,
as long as you run the cleanup line after each LaunchKit merge.

Once, right after starting the client project:

```bash
git rm -q $(ls *.md | grep -v '^README.md$')        # LaunchKit's guides out
# write the client's README.md (setup, run, deploy)
printf '\nREADME.md merge=ours\n' >> .gitattributes   # their README always wins on LaunchKit merges
git config merge.ours.driver true                     # once per clone
git add -A && git commit -m "Client README only"
```

Every LaunchKit update (section 4): after `git merge <tag>`, before committing:

```bash
git rm -q -f --ignore-unmatch $(ls *.md | grep -v '^README.md$')   # guides that came back or are new
git checkout --ours README.md 2>/dev/null; git add README.md
```

---

## Quick reference

```bash
# New client project
git clone git@github.com:v-IJU/dhina-tech-launchkit-l13.git <client> && cd <client>
git remote rename origin upstream && git remote set-url --push upstream no-push
git remote add origin <client repo URL>
git fetch upstream --tags && git checkout -B main <latest tag> && git push -u origin main

# Update to a new release
git fetch upstream --tags && git checkout -b update/launchkit-<tag>
git merge <tag>           # resolve → composer install, migrate, npm run build, test → PR/MR → staging → QA smoke → merge

# One fix only
git cherry-pick <sha>

# Where am I?
git describe --tags --abbrev=0 --match "v*"
```
