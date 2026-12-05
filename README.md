# Blueverse: Release 1

Invite-only uniform ordering platform for Blueverse GmbH: client employees order uniforms they are entitled to,
approval runs line manager → client procurement, each order is split into one purchase order per vendor, and
vendors see only their own POs. First client: Air India (4 sites, 5,000 wearers, 2 vendors).

**Specification:** Blueverse Release 1, Business Requirements and Technical Build Specification v1.0 (05.12.2026),
12 workstreams. Where it and the Release 1 Scope for Quotation (21.09.2026) differ, the scope document wins.

|         |                                                                                                                                                                              |
| ------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Stack   | Laravel 13, PHP 8.4, MySQL 8, Redis, Horizon, Blade + Bootstrap 5 (Livewire only where needed)                                                                               |
| Hosting | AWS: ALB, EC2 Auto Scaling (web + worker), RDS MySQL, ElastiCache Redis, S3, SES                                                                                             |
| Base    | Modular Laravel admin platform: roles and permissions, module generator, queues, activity log, Docker                                                                        |
| Tenancy | **Data-level** scoping inside one database (`TenantScope` on every client-owned model, BRD §12). The platform's database-per-tenant mode is **off**: `STARTER_TENANCY=false` |

---

## 1. Run it locally (Windows + Docker Desktop)

```bash
git clone <repository-url> blueverse
cd blueverse
cp .env.example .env
```

In `.env` (own name and ports, so it runs next to other projects):

```env
APP_NAME=Blueverse
COMPOSE_PROJECT_NAME=blueverse
APP_PORT=8100
REVERB_PORT=8101
FORWARD_DB_PORT=3317
FORWARD_PMA_PORT=8102
FORWARD_MAILPIT_PORT=8026
VITE_PORT=5174
STARTER_TENANCY=false
```

```bash
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
docker compose run --rm node sh -c "npm install && npm run build"
```

Open http://localhost:8100/admin. Mail goes to Mailpit: http://localhost:8026.

> Tip: keep the project inside WSL2 (`\\wsl$\Ubuntu\home\...`) rather than on `D:`. Docker on a Windows drive is
> 5 to 10 times slower.

---

## 2. Modules

### Platform modules: what Blueverse uses

Blueverse is an admin-panel product with no public website and no self-registration (BR-01), so the website
modules are switched off. Their state lives in each `app/Modules/*/module.json` and is **committed**, so every
environment is the same. Change it locally with `php artisan module:disable <slug>` and commit; never switch
modules on a server.

| On                                                                                      | Off (not in Release 1)                                                                                |
| --------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------- |
| dashboard, users, roles, menus, modules, settings, activity, monitoring, backups, media | pages, blog, faqs, services, sliders, testimonials, inbox, customers, tickets, integrations, chat, ai |

`saas` and `billing` show as enabled but do nothing while `STARTER_TENANCY=false`.

### Blueverse modules (one per workstream, BRD §11.3)

Create each with the generator, never by copying folders:

```bash
php artisan make:module Catalogue
```

| Module          | Owns                                                                                       |
| --------------- | ------------------------------------------------------------------------------------------ |
| `Tenancy`       | `TenantContext`, `ResolveTenantContext` middleware, `TenantScope`, `accessibleClientIds()` |
| `Identity`      | Invitations (single-use, 72 h, hashed), the six roles, `user_org_roles`, `UserHierarchy`   |
| `Organisations` | Organizations, OrgLocations (sites), Vendors                                               |
| `Catalogue`     | Categories, Products, Variants (SKUs), Materials, SizeSystems                              |
| `Contracts`     | Contracts, ContractVendors, category → vendor map, ContractVariants, allowances            |
| `Ordering`      | Basket (value object), `BasketService`, Orders, `ApprovalPolicy::decide()`, `POSplitter`   |
| `Fulfilment`    | PurchaseOrders, PO lines, Receipts, Stock                                                  |
| `Returns`       | Returns, ReturnLines, `ExchangeService`                                                    |
| `Reporting`     | The seven reports and exports                                                              |
| `Audit`         | `AuditRecorder`, `audit_logs`, `status_events` (append-only)                               |
| `Notifications` | The four emails (BR-19)                                                                    |
| `Portal`        | `/` → sign-in redirect, wearer and vendor home screens                                     |

---

## 3. Rules every pull request follows

From the BRD (§4, §12, §20.1). Reviewers reject a PR that breaks one.

1. **Tenant safety:** every client-owned model uses the `TenantScope` trait. No `DB::table()` on tenant tables.
   Vendors are reached only through `contract_vendors`; there is never a vendor-to-client link.
2. **Logic in Actions:** controllers, Blade views and Livewire components hold no business rules. Approval is
   decided only in `ApprovalPolicy::decide()`.
3. **No hard deletes:** deactivate. `audit_logs` and `status_events` are append-only. Every state change on orders,
   POs and returns goes through one Action that writes a status event.
4. **Variant level:** stock, prices, order, PO and return lines point to a variant (SKU), never only a product.
5. **Nothing hardcoded:** no currency code or symbol, size label or role name in views.
6. **Future columns stay unused:** nullable Release 2 columns (CO2, `parent_org_id`, `external_ref`…) are created
   but never read or written in Release 1.
7. **Tests with the code:** each module ships feature tests for all six roles (allowed and refused). The
   **isolation test** (two clients, every route, every role) must pass; CI blocks the merge otherwise.

### Branches

- `main` = what's on staging; release tags (`r1.0.0`, `r1.0.1`…) = what's on production.
- Work on `feature/WS5-po-split`, `fix/...`; open a PR into `main`; one approval + green CI to merge.
- Never commit `.env`, keys or real client data. Seeded data only (BRD workstream 12).

### Checks (run before pushing; CI runs the same)

```bash
docker compose exec app php artisan test        # including the isolation test
docker compose exec app ./vendor/bin/pint --test
docker compose exec app ./vendor/bin/phpstan analyse
```

---

## 4. Environments

| Env        | URL                   | Deploys                                                  |
| ---------- | --------------------- | -------------------------------------------------------- |
| Local      | http://localhost:8100 | Docker                                                   |
| Staging    | _(fill in)_           | every merge into `main`                                  |
| Production | _(fill in)_           | a release tag, after the staging smoke test and approval |
