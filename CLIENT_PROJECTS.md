# New client project: the complete runbook

Follow this file top to bottom for every new client. It covers starting the client repo from LaunchKit, giving
the client a clean repo (only their own README, no company name), daily work, and pulling LaunchKit updates later.
Works the same whether the client repo is on GitHub or GitLab.

```
LaunchKit (GitHub, private) = "upstream"   ← features & fixes are built here, released as tags v1.3.1, v1.4.0…
        │  git fetch + git merge <tag>   (only when YOU decide a client needs it)
        ├──▶ client-acme        (GitHub)  = "origin" of that project
        ├──▶ client-florist     (GitHub)
        └──▶ client-school      (GitLab)
```

Every client repo has two remotes:

| Remote     | Points to             | Used for                                               |
| ---------- | --------------------- | ------------------------------------------------------ |
| `origin`   | The client's own repo | Everyday work, pushes, CI/CD, deploys                  |
| `upstream` | LaunchKit             | Only **fetching** LaunchKit releases. Push is disabled |

The `upstream` link lives only in your local `.git/config`. It is never pushed, so nobody looking at the client
repo sees the LaunchKit address.

**Contents**

| Step                                                          | What                                                   |
| ------------------------------------------------------------- | ------------------------------------------------------ |
| [0](#0-before-you-start)                                      | Before you start (once per PC / per LaunchKit release) |
| [1](#1-create-the-client-repo-on-github-or-gitlab)            | Create the empty client repo                           |
| [2](#2-clone-launchkit-and-set-the-remotes)                   | Clone LaunchKit, set the remotes                       |
| [3](#3-make-the-repo-the-clients-readme-only-no-company-name) | Make it the client's: README only, no company name     |
| [4](#4-set-the-project-up-and-run-it)                         | Set it up and run it                                   |
| [5](#5-push-and-hand-out-access)                              | Push, hand out access                                  |
| [6](#6-daily-work-rules-that-keep-updates-easy)               | Daily work: rules that keep updates easy               |
| [7](#7-pull-a-launchkit-update-into-the-client)               | Pull a LaunchKit update into the client                |
| [8](#8-releasing-launchkit-maintainer-side)                   | Releasing LaunchKit (maintainer side)                  |
| [9](#9-client-register)                                       | Client register                                        |
| [10](#10-problems-and-fixes)                                  | Problems and fixes                                     |

---

## 0. Before you start

**Use HTTPS addresses** (`https://github.com/...`). They work with the Git for Windows sign-in window and need no
SSH key. (SSH addresses `git@github.com:...` only work after you add an SSH key to GitHub/GitLab.)

**LaunchKit must have a release tag.** Clients always start from a tag, never from unfinished work. Check the
newest one:

```bash
cd /d/<your-launchkit-folder>
git fetch --tags && git tag -l "v*" --sort=-v:refname | head -3       # e.g. v1.3.1
```

If you just applied an update zip to LaunchKit, tag it first:

```bash
docker compose exec app php artisan test                               # all green
git add -A && git commit -m "v1.3.1: …"
git tag -a v1.3.1 -m "v1.3.1"
git push origin main --tags
```

> **Zips only ever go into LaunchKit.** Client repos receive changes only through `git merge <tag>` (step 7).
> Unzipping into a client repo makes every later merge conflict.

**Several projects on one PC** need their own Docker name and ports, or they clash. Pick the next free column:

| `.env`                 | LaunchKit   | Client 1 | Client 2  | Client 3 |
| ---------------------- | ----------- | -------- | --------- | -------- |
| `COMPOSE_PROJECT_NAME` | `launchkit` | `acme`   | `florist` | `school` |
| `APP_PORT`             | 8090        | 8100     | 8110      | 8120     |
| `REVERB_PORT`          | 8091        | 8101     | 8111      | 8121     |
| `FORWARD_DB_PORT`      | 3307        | 3317     | 3327      | 3337     |
| `FORWARD_PMA_PORT`     | 8082        | 8102     | 8112      | 8122     |
| `FORWARD_MAILPIT_PORT` | 8025        | 8026     | 8027      | 8028     |
| `VITE_PORT`            | 5173        | 5174     | 5175      | 5176     |

---

## 1. Create the client repo on GitHub or GitLab

Create a **private, empty** repository: no README, no .gitignore, no licence (otherwise the first push is
refused). Example: `https://github.com/v-IJU/client-acme.git`.

---

## 2. Clone LaunchKit and set the remotes

**Don't** use GitHub's "Use this template" button or download a zip: both lose the git history, and then
LaunchKit updates can't be merged.

```bash
cd /d/Projects/<client>
git clone https://github.com/v-IJU/dhina-tech-launchkit-l13.git backend-<client>
cd backend-<client>

# LaunchKit becomes "upstream" (fetch only); the client repo becomes "origin"
git remote rename origin upstream
git remote set-url --push upstream no-push
git remote add origin https://github.com/v-IJU/client-<client>.git

# start from the newest release tag
git fetch upstream --tags
git checkout -B main v1.3.1
```

**Check before going on.** It must look exactly like this:

```bash
git remote -v
# origin    https://github.com/v-IJU/client-<client>.git (fetch)
# origin    https://github.com/v-IJU/client-<client>.git (push)
# upstream  https://github.com/v-IJU/dhina-tech-launchkit-l13.git (fetch)
# upstream  no-push (push)
```

If `origin` shows LaunchKit's address, you skipped the rename: fix it now (section 10) before any push.

---

## 3. Make the repo the client's: README only, no company name

A client repo keeps **only its own `README.md`**. LaunchKit's other guides (`UPDATE.md`, this file, `HEADLESS.md`,
`AI.md`…) stay in LaunchKit, where we read them.

```bash
# 1. remove LaunchKit's guides
git rm -q $(ls *.md | grep -v '^README.md$')

# 2. the client's README (how to set up, run and deploy their project)
#    copy the template below into README.md and fill it in
code README.md                                       # or any editor

# 3. on every future LaunchKit merge, the client's README wins automatically
printf '\nREADME.md merge=ours\n' >> .gitattributes
git config merge.ours.driver true                    # once per clone (every developer who merges LaunchKit)

git add -A && git commit -m "Client README only"
```

**Check: no company name anywhere.** Both commands must print nothing:

```bash
grep -rIl -i "dhina" --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=.git .
git log --all --format='%an <%ae> %s' | grep -i dhina
```

- First command prints files: those lines still mention the company. Fix them in **LaunchKit** (not in the
  client), release a patch tag, and merge it (step 7).
- Second command prints commits: the git history names the company (for example an `@dhinatech.com` author).
  Tell the tech lead before the client gets access to the repo.

### Client README template

````markdown
# <Project name>

<One paragraph: what the system does and for whom.>

|         |                                                                   |
| ------- | ----------------------------------------------------------------- |
| Stack   | Laravel 13, PHP 8.4, MySQL 8, Redis, Horizon, Blade + Bootstrap 5 |
| Hosting | <AWS / server details>                                            |

## Run it locally (Docker Desktop)

```bash
git clone <repository-url> <project>
cd <project>
cp .env.example .env
```

In `.env`: `APP_NAME`, `COMPOSE_PROJECT_NAME` and the ports (`APP_PORT`, `REVERB_PORT`, `FORWARD_DB_PORT`…).

```bash
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
docker compose run --rm node sh -c "npm install && npm run build"
```

Open http://localhost:<APP_PORT>/admin.

## Modules

| On     | Off    |
| ------ | ------ |
| <list> | <list> |

Project modules: `php artisan make:module <Name>`.

## Rules for every pull request

<project rules: tests, code style, branch names>

## Environments

| Env        | URL                         | Deploys                                 |
| ---------- | --------------------------- | --------------------------------------- |
| Local      | http://localhost:<APP_PORT> | Docker                                  |
| Staging    |                             | every merge into `main`                 |
| Production |                             | a release tag, after staging is checked |
````

Never write the company name, "LaunchKit" or a LaunchKit repo link in the client README.

---

## 4. Set the project up and run it

```bash
cp .env.example .env
```

In `.env`: `APP_NAME`, and the Docker name and ports from the table in step 0. Single business is the default
(`STARTER_TENANCY=false`); SaaS mode only if the client needs it (`SAAS.md` in LaunchKit).

```bash
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
docker compose run --rm node sh -c "npm install && npm run build"
docker compose exec app php artisan test             # all green
```

**Switch off the modules the client doesn't use.** Their on/off state is saved in each `module.json` and is
committed, so every environment matches. Never switch modules on a server.

```bash
docker compose exec app php artisan module:list
docker compose exec app php artisan module:disable blog        # one per module
```

Example: an admin-panel product with no public website switches off
`pages blog faqs services sliders testimonials inbox customers tickets integrations chat ai`.
(With `pages` off, `/` shows 404: add `Route::redirect('/', '/'.config('starter.admin_path'));` in the client's
first module.)

**First things to set for the client (no code):**

| What                                    | Where                                                        |
| --------------------------------------- | ------------------------------------------------------------ |
| Name, logo, colours, contact details    | Admin › Settings                                             |
| Which modules are on                    | Admin › Modules (locally) → commit the `module.json` changes |
| Website pages, menus, sliders, services | Admin › CMS                                                  |
| Email, chat widget, chat bot, mailboxes | Admin › Integrations                                         |
| Server, mail, storage, Reverb           | `.env`                                                       |

```bash
git add -A && git commit -m "<Client>: modules"
```

---

## 5. Push and hand out access

```bash
git push -u origin main
git branch -vv                                       # main → origin/main
```

The first time, Git for Windows opens a GitHub/GitLab sign-in window; it remembers you after that.

| Who                                    | Access                                                               |
| -------------------------------------- | -------------------------------------------------------------------- |
| Client project team                    | `client-<client>` (write)                                            |
| The client                             | `client-<client>` only, if the contract says so. **Never** LaunchKit |
| Developer who merges LaunchKit updates | LaunchKit (read) + `client-<client>` (write)                         |

Add the project to the [client register](#9-client-register).

---

## 6. Daily work: rules that keep updates easy

A LaunchKit update only conflicts where **both** LaunchKit and the client changed the same lines.

1. **Client features go in their own module:** `php artisan make:module <Name>` → `app/Modules/<Name>/`.
   Don't add client features inside LaunchKit's modules.
2. **Settings and config before code.** If something can be a setting, `.env` value or admin option, do that.
3. **Bugs in LaunchKit get fixed in LaunchKit**, released as a patch tag, then merged (step 7). Fixing them only in
   the client means a conflict later, and other clients never get the fix.
4. **Website design may differ per client.** Theme views, CSS and images (`resources/views/web/`,
   `resources/web/`) can change; conflicts there are normal and quick.
5. **Must change a LaunchKit core file?** Keep it small and mark it:
    ```php
    // CLIENT(florist): branch is required on orders. Remove if LaunchKit adds branch support.
    ```
    Find them with `git grep -n "CLIENT("`. Needed by a second client → move it into LaunchKit as a setting.
6. **Migrations: only add.** Never edit or rename a migration that came from LaunchKit.
7. **Client-only packages** (`composer require`, `npm install`) are fine; note them in the client register.
8. **Never write the company name, "LaunchKit" or LaunchKit links** in client files.

Branches: work on `feature/…` / `fix/…`, open a PR (GitHub) or MR (GitLab) into `main`.

---

## 7. Pull a LaunchKit update into the client

Only when the client needs a LaunchKit fix or feature. Do it on a branch, like any other change.

```bash
cd /d/Projects/<client>/backend-<client>
git checkout main && git pull
git fetch upstream --tags
git tag -l "v*" --sort=-v:refname | head -3          # newest LaunchKit releases
git checkout -b update/launchkit-v1.4.0

git merge v1.4.0                                     # a tag, never upstream/main
```

**Always run the cleanup next.** LaunchKit's guides come back with every merge (as "deleted by us" conflicts
or as new files); this removes them again and keeps the client's README:

```bash
git rm -q -f --ignore-unmatch $(ls *.md | grep -v '^README.md$')
git checkout --ours README.md 2>/dev/null; git add README.md
```

**Other conflicts?** `git status` lists them. For each file:

| File                                          | How to resolve                                                                                                       |
| --------------------------------------------- | -------------------------------------------------------------------------------------------------------------------- |
| A LaunchKit file you didn't change on purpose | Take LaunchKit's: `git checkout --theirs path/to/file`                                                               |
| A file with a `CLIENT(` mark                  | Keep both: LaunchKit's new code + your marked change                                                                 |
| `module.json` of a module you switched off    | Take LaunchKit's, then `php artisan module:disable <slug>` again                                                     |
| Theme views / CSS                             | Keep the client's design, add LaunchKit's new bits if needed                                                         |
| `composer.lock`                               | `git checkout --theirs composer.lock`, then `composer update --lock` (+ `composer require` for client-only packages) |
| `package-lock.json`                           | `git checkout --theirs package-lock.json`, then `npm install`                                                        |
| `composer.json` / `package.json`              | By hand: LaunchKit's versions + the client's extra packages                                                          |

Then finish and check (read that release's notes in LaunchKit's `UPDATE.md` for extra steps):

```bash
git add -A && git commit -m "Update LaunchKit v1.4.0"

docker compose exec app composer install
docker compose exec app php artisan migrate
docker compose exec app php artisan module:sync
docker compose exec app php artisan optimize:clear
docker compose run --rm node sh -c "npm install && npm run build"
docker compose exec app php artisan test             # all green

ls *.md                                              # only README.md
grep -rIl -i "dhina" --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=.git .   # nothing

git push -u origin update/launchkit-v1.4.0
```

Then: PR/MR → deploy the branch to staging → QA smoke test → merge → production → update the client register.

**Skipping releases** is fine: merge the newest tag directly (v1.3.1 → v1.6.0), and read the `UPDATE.md` notes
of every release in between.

**Only one urgent fix:**

```bash
git fetch upstream
git log --oneline upstream/main -20                  # find the commit
git cherry-pick <commit-sha>
git rm -q -f --ignore-unmatch $(ls *.md | grep -v '^README.md$')   # if the fix touched a guide
```

Merge the full release later; git recognises the picked commit.

**Which LaunchKit version is a client on?**

```bash
git describe --tags --abbrev=0 --match "v*"          # e.g. v1.3.1
git log --oneline v1.3.1..upstream/main              # what's new in LaunchKit since (after git fetch upstream)
```

---

## 8. Releasing LaunchKit (maintainer side)

Clients only merge **tags**, so every release follows the same routine:

1. Work on branches in LaunchKit; merge into `main` when finished and tested.
2. Keep changes **additive**: new columns with defaults, new settings with defaults, new modules off by default
   when they change behaviour. Breaking changes need a clear note.
3. Never write the company name or repo links in code, comments, test data or `README_DEVELOPER.md`,
   `README_SAAS.md`, `HEADLESS.md` (`grep -rIl -i dhina … | grep -v '\.md$'` must stay empty).
4. Add the release to `UPDATE.md`: what's new, upgrade steps (migrate, build, settings), breaking changes.
5. All checks green: `php artisan test`, Pint, Larastan, QA Lab smoke on LaunchKit's staging.
6. Tag and push, **from `main`** (check the `*` in `git branch` first; a tag made on another branch leaves
   `main` behind):
    ```bash
    git checkout main
    git add -A && git commit -m "Short description"
    git tag -a v1.4.0 -m "v1.4.0: WhatsApp channel, …"
    git push origin main --tags
    ```

**Guide-only changes** (`.md` files) need no tag: commit and push to `main`. Client repos delete those files anyway.

`v1.4.0` = new features, `v1.4.1` = fixes only (safe to merge any time), `v2.0.0` = breaking changes.

**Contribute a client feature back:** make it generic in LaunchKit (settings instead of client values, its own
module), release it, then merge that release into the original client and delete the client-only version.

---

## 9. Client register

Keep one table (here, a sheet or your project tool) so you always know who is on what:

| Client    | Repo        | Host   | LaunchKit version | Last updated | Ports | Client-only packages | `CLIENT(` changes | Notes                                 |
| --------- | ----------- | ------ | ----------------- | ------------ | ----- | -------------------- | ----------------- | ------------------------------------- |
| Acme Corp | client-acme | GitHub | v1.3.1            | 2026-12-05   | 8100  | -                    | 0                 | Admin panel only; website modules off |

---

## 10. Problems and fixes

| Problem                                  | Cause                                                 | Fix                                                                                                                             |
| ---------------------------------------- | ----------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| `Permission denied (publickey)` on push  | SSH address, no SSH key on this PC                    | Use HTTPS: `git remote set-url origin https://github.com/<owner>/<repo>.git`                                                    |
| `remote origin already exists`           | Clone still calls LaunchKit `origin`                  | `git remote -v`, then step 2's rename, or `git remote set-url origin <client URL>`                                              |
| `origin` points to LaunchKit             | Rename skipped                                        | `git remote set-url origin <client URL>` **before** pushing. Check LaunchKit is untouched: `git log upstream/main --oneline -5` |
| `git push upstream` fails with "no-push" | Working as intended                                   | Push to `origin`                                                                                                                |
| First push rejected (`fetch first`)      | Client repo was created with a README                 | Brand-new repo only: `git push -u origin main --force`                                                                          |
| `Repository not found`                   | Repo missing, misspelt, or no access                  | Create it / check the name / ask for access                                                                                     |
| `refusing to merge unrelated histories`  | Started from "Use this template" or a zip             | One time: `git merge <tag> --allow-unrelated-histories`, resolve carefully                                                      |
| LaunchKit guides back after a merge      | Normal                                                | Run step 7's cleanup line                                                                                                       |
| README conflict                          | `merge.ours.driver` not set on this PC                | `git checkout --ours README.md && git add README.md`, then `git config merge.ours.driver true`                                  |
| Hundreds of conflicts                    | Files reformatted, or LaunchKit code edited widely    | Take LaunchKit's version for untouched files, re-apply real client changes as a module                                          |
| Migration error after merging            | Client migration depends on a table LaunchKit changed | New client migration; never edit LaunchKit's                                                                                    |
| New feature missing after merge          | Its module or setting is off by default               | `UPDATE.md` for that release; Admin › Modules / Settings                                                                        |
| Pages / JS look old                      | Assets not rebuilt                                    | `npm run build`, delete `public/hot`, Ctrl+F5                                                                                   |
| Merged the wrong thing                   | -                                                     | `git merge --abort` (during the merge) or `git reset --hard main` on the update branch                                          |

---

## Quick reference

```bash
# New client (steps 2-5)
git clone https://github.com/v-IJU/dhina-tech-launchkit-l13.git backend-<client> && cd backend-<client>
git remote rename origin upstream && git remote set-url --push upstream no-push
git remote add origin https://github.com/v-IJU/client-<client>.git
git fetch upstream --tags && git checkout -B main <latest tag>
git rm -q $(ls *.md | grep -v '^README.md$')          # + write README.md
printf '\nREADME.md merge=ours\n' >> .gitattributes && git config merge.ours.driver true
git add -A && git commit -m "Client README only" && git push -u origin main

# LaunchKit update (step 7)
git fetch upstream --tags && git checkout -b update/launchkit-<tag> && git merge <tag>
git rm -q -f --ignore-unmatch $(ls *.md | grep -v '^README.md$')
git checkout --ours README.md 2>/dev/null; git add README.md
git add -A && git commit -m "Update LaunchKit <tag>"   # then install, migrate, build, test, push, PR

# Where am I?
git remote -v
git describe --tags --abbrev=0 --match "v*"
```
