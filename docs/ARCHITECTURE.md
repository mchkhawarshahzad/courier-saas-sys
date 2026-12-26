# Architecture

A multi-tenant courier management platform for domestic and international couriers. One Laravel application serves four audiences, each on its own host or path, from one MySQL 8 database.

Related documents: [database design](DATABASE.md) · [modules and workflows](MODULES.md) · [feature checklist](FEATURES.md) · [roadmap and acceptance criteria](ROADMAP.md) · [progress](PROGRESS.md) · [installation](INSTALLATION.md) · [deployment](DEPLOYMENT.md)

## 1. Shape of the system

```mermaid
flowchart LR
  subgraph Clients
    V[Public visitors]:::c
    S[Courier staff]:::c
    M[Merchants]:::c
    R[Rider app - Flutter]:::c
    A[Platform admins]:::c
    E[Shops and API clients]:::c
  end
  subgraph App[Laravel modular monolith]
    H[Host resolver<br/>central / platform / tenant] --> T[Tenant context]
    T --> Mod[Modules]
  end
  V & S & M & R & A & E --> N[NGINX + PHP-FPM] --> H
  Mod --> DB[(MySQL 8)]
  Mod --> RD[(Redis: cache, sessions, queues)]
  Mod --> O[(S3-compatible storage)]
  RD --> W[Queue workers] --> P[Email, SMS, WhatsApp, push, carriers, shops]
  Mod --> WS[Reverb WebSockets] --> S
```

### Hosts and entry points

| Host | Path | Audience | Guard | Route file |
|---|---|---|---|---|
| `{central}` | `/` | Prospective courier companies: product site, sign-up | none | `routes/central.php` |
| `admin.{central}` | `/` | Platform super admins | `platform` | `routes/platform.php` |
| `{tenant}.{central}` or a verified custom domain | `/` | The courier's public website (Phase 3) | none / `customer` | `routes/tenant.php` |
| same | `/app` | Courier staff | `web` | `routes/tenant.php` |
| same | `/merchant` | Merchants (Phase 3) | `web`, audience `merchant` | `routes/tenant.php` |
| same | `/api/rider/v1` | Rider app | token of one phone, kept as a hash | `routes/rider-api.php` |
| same | `/api/v1` | Integrations (Phase 7) | API key | `routes/api_v1.php` |

Session cookies are host-only. A browser signed in to one courier never sends that cookie to another courier or to the platform panel.

## 2. Modular monolith

```
app/
├── Core/           Audit, money, settings, health, mail and UI helpers shared by all modules.
├── Tenancy/        Tenant model, context, scopes, host resolution, queue and storage isolation.
└── Modules/
    ├── Platform/   Super admin panel, tenant lifecycle, announcements, support access
    ├── Billing/    Plans, features, limits, subscriptions, add-ons, invoices, credits
    ├── Privacy/    Retention, export, erasure, deletion of a company
    ├── Operations/ Backups, faults, speed, system page
    ├── Identity/   Users, roles, permissions, sign-in
    ├── Onboarding/ Company sign-up and provisioning
    ├── Company/    A company's own panel: dashboard, first-run setup, settings, brand
    └── …           Shipments, Tracking, Branches, Merchants, Riders, Dispatch, Manifests,
                    Pricing, COD, Accounting, Integrations, Reports (added by their phases)
```

Rules:

1. A module owns its tables. Another module reads or changes them through that module's service classes, not by writing its models.
2. State changes that matter live in a service or action class (`TenantLifecycle`, `SubscriptionManager`), never in a controller. Web, API, import and queue entry points call the same class.
3. A module folder is created when it has working code. There are no empty folders.
4. No microservices. If one workload needs its own scaling, it gets its own queue and workers first.

## 3. Tenant isolation

Shared database, `tenant_id` on every tenant-owned row. Isolation is layered so one mistake does not leak data.

| Layer | Mechanism |
|---|---|
| Request | `ResolveTenant` maps the host to a tenant through `tenant_domains` before route binding, authentication or any controller runs |
| Context | `TenantContext` is in one of three modes: **none**, **tenant** or **platform**. Platform mode is entered explicitly |
| Queries | Models using `BelongsToTenant` get a global scope. In mode *none* a query **throws**; it never returns unscoped rows |
| Writes | `tenant_id` is filled from context. Supplying another tenant's id, or changing it later, throws |
| Database | Composite foreign keys `(tenant_id, parent_id) → parent(tenant_id, id)`, so MySQL rejects a row that points across tenants, even from raw SQL |
| Authentication | The user provider queries inside the tenant scope and the session is stamped with its tenant id, so a copied cookie does not work on another tenant |
| Jobs | The tenant id is written into every queue payload and restored before the job runs, then cleared |
| Cache | `TenantCache` prefixes keys by tenant |
| Files | `TenantStorage` confines paths to `tenants/{ulid}/` and rejects traversal |
| Realtime | Private channels named `tenants.{ulid}.…`, authorised against the user's tenant (Phase 4) |

**Platform code** runs in platform mode and may read across tenants. It is reachable only from the `admin.` host behind the `platform` guard, or from console commands.

### Path to dedicated databases

The shared schema already carries what a move needs: public ULIDs, no cross-tenant foreign keys, and one trait that all tenant models use.

1. Add `tenants.db_connection` (null = shared).
2. Override `getConnectionName()` in `BelongsToTenant` to return the connection from `TenantContext`.
3. Copy one tenant's rows by `tenant_id`, verify counts and ledger balances, then switch the column during a maintenance window.
4. Foreign keys from tenant tables to `tenants` are dropped on dedicated databases. A one-row local copy of `tenants` replaces them.

Tenant scopes stay active after the move, so application code does not change.

## 4. Identity and permissions

- `platform_admins` and `users` are separate tables with separate guards. No tenant account can ever become a platform account.
- An email address is unique **within a tenant**. The same person can work for two couriers.
- Permissions are defined in code (`PermissionCatalogue`) because code enforces them. They are synced to a table so roles can reference them.
- Default roles are created per tenant and are editable, except the Owner role, which always has every permission. Tenants can add their own roles.
- When a release adds a permission, `permissions:sync` grants it to the default roles whose template includes it. It does not undo a tenant's own changes to existing permissions.
- Nobody can grant a permission they do not hold themselves.
- Branch and region scoping of data arrives with branches in Phase 2, as a second scope on top of the role.

### Support access

Platform staff cannot open a tenant's panel by default. They file a request with a reason, access level and duration. A tenant user with `support_access.manage` approves it. Every request during the session re-checks the grant, so revoking takes effect at once. Read-only grants block every write. Each action is logged with the admin's name and the grant id, in a log the tenant can read.

## 5. Money

- Stored as `DECIMAL(19,4)` beside a `CHAR(3)` currency. Exchange rates are `DECIMAL(20,10)`.
- Handled in PHP as strings through `App\Core\Money\Money` (`brick/math`). Floats are rejected.
- Amounts in different currencies are never added. Totals are shown per currency until exchange rates exist (Phase 5/8).
- From Phase 5, every financial change is a balanced journal entry. Posted entries are immutable and corrected by reversal.

## 6. Consistency and duplicate prevention

- Multi-step changes run in one transaction. The row being changed is locked with `SELECT … FOR UPDATE`. Connections use `READ COMMITTED`, so a check made after taking a lock sees what the previous holder committed; under MySQL's default it could decide from an older snapshot and let two people pass the same limit.
- Status fields change only through a state machine that checks the current state under lock.
- API writes accept an `Idempotency-Key` (Phase 7). The rider app gives each action a UUID, unique in the database (Phase 6).
- Notifications and webhooks are dispatched after commit, so a rollback never emails anyone.
- History tables (audit, subscription events, shipment events, journals) are append-only.

## 7. Background work

Redis queues, by priority: `critical` (financial postings, OTP), `default`, `notifications`, `integrations`, `imports`, `reports`. Jobs define retries and backoff; exhausted jobs land in `failed_jobs`. `reports` has its own connection, `redis-long`, whose jobs may run for ten minutes before Redis hands them out again. Imports run in short steps that each queue the next, so a large file never blocks a worker. The scheduler runs subscription expiry, support-access expiry and reminders.

## 8. Frontend

Server-rendered Blade with a purpose-built Bootstrap 5 theme and small vanilla JS modules. Vue is introduced for the screens whose state justifies it: the shipment booking form (Phase 2), website builder (Phase 3) and dispatch board (Phases 4 and 8). Fonts and icons are self-hosted; there is no third-party CDN.

Brand colours are CSS variables set per tenant. Text on a brand colour is chosen by computed contrast, so any colour a tenant picks stays readable.

## 9. External providers

Carriers, shops, SMS, WhatsApp, payments and email each sit behind an interface with one adapter per provider. An adapter without credentials reports **not configured** and refuses to act. No adapter returns invented success data, in any environment.

## 10. Decisions

| # | Decision | Alternative rejected | Reason |
|---|---|---|---|
| 1 | Modular monolith | Microservices | COD, pricing and ledger need shared transactions; one team, one deploy |
| 2 | Own tenancy layer, about 400 lines | A tenancy package | Must fail closed and use composite keys; small enough to audit |
| 3 | Own role tables | A permissions package | Tenant-owned roles with composite keys, and template sync on release |
| 4 | ULIDs in URLs, bigint keys inside | UUID primary keys | Unguessable ids without the index cost on tables with millions of rows |
| 5 | Tests run on MySQL 8 | SQLite in memory | Isolation relies on MySQL foreign keys, locks and decimals |
| 6 | Each phase migrates its own tables | All tables up front | A table with no code using it is untested design; [DATABASE.md](DATABASE.md) holds the full design until then |
| 7 | Support access needs tenant consent | Silent impersonation | "Controlled and audited" is only true if the tenant can see and stop it |

## 11. Functional reference

Public product material for CourierManager, Shipday, Track-POD and similar products was used to check scope only. Common ground was found in hub sorting, linehaul, last-mile, COD settlement, invoicing, separate client/courier/manager portals, route optimisation, live tracking and electronic proof of delivery. All of it is in the roadmap. Little public detail was found for iCargos, MERP Courier, Shiptriva and LiveCourier. No code, branding or design was copied.
