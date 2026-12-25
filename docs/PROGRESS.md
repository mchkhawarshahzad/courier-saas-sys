# Progress

| Phase | State | Features |
|---|---|---|
| 1. Foundation | **Complete** | 79 of 79 |
| 2. Courier operations | Next | 0 of 64 |
| 3. Customer website | Not started | 0 of 58 |
| 4. Network operations | Not started | 0 of 89 |
| 5. Financial management | Not started | 0 of 110 |
| 6. Mobile application | Not started | 0 of 27 |
| 7. Integrations | Not started | 0 of 69 |
| 8. Advanced logistics | Not started | 0 of 62 |
| 9. Commercial SaaS | Not started | 0 of 39 |

## Phase 1

### How each criterion was checked

| Criterion | Evidence |
|---|---|
| Queries without a tenant throw; tenant A cannot reach tenant B | `TenantIsolationTest`: every model, route binding, jobs, cache, files, sessions, links, search, audit log. One test finds new tables by itself, so later phases are covered |
| MySQL rejects raw cross-tenant writes | `TenantIsolationTest`, plain SQL against composite foreign keys |
| Sign-up to finished setup | `SignupAndLifecycleTest` and the browser test `company-life.flow` |
| Suspension, expiry and termination act on the next request | `SignupAndLifecycleTest`, `SubscriptionTest`, browser test |
| Plans and limits are data | `PlatformPanelTest`, `LimitsTest`, browser test |
| Limits hold under concurrent requests | `ConcurrencyTest` starts real parallel processes |
| Roles, escalation, last owner | `PermissionsTest`. Every default role is tried on every page, and every panel route must check a permission |
| Support access | `SupportAccessTest`, browser test |
| Dashboard figures | `PlatformPanelTest`, `SubscriptionTest` |
| Screens at 360, 768, 1024 and 1440 px, light and dark | `pages.spec` opens every page and checks width, script errors and WCAG 2.2 AA rules with axe |

Installation and deployment guides were followed on a fresh clone in production mode, behind NGINX with TLS and PHP-FPM, with a worker and the scheduler.

### Defects found by these checks and fixed

- Six simultaneous invitations could pass a limit of two free places, because MySQL's default isolation level showed each request an old count. Connections now use `READ COMMITTED`.
- `TRUSTED_PROXIES` was ignored once configuration was cached.
- Some brand colours gave text or selected menu items too little contrast.
- The NGINX file used a directive that Ubuntu 24.04's version does not know.

### Known limits

- Email, S3 storage and DNS were not tried against live providers. Email was checked in the log. S3 uses Laravel's own driver and needs your bucket to be tested.
- Axe finds many accessibility problems, not all. No screen reader test by a person has been done.
- Subscriptions are renewed by an admin who enters a payment reference. Online payment, invoices, coupons and add-ons are Phase 9.
- Two-factor sign-in is Phase 9. Turn on extra protection for the admin host (VPN or IP list) until then.
- The interface is in English. Text shown to companies is ready for translation; languages come in Phase 3.
- Limits for later features (shipments, branches, riders and so on) can be set now and say on screen from which phase they apply.
- Only tables used by Phase 1 are migrated. The rest are designed in [DATABASE.md](DATABASE.md) and arrive with their phase.

## Next: Phase 2

Branches and departments, merchants, services and basic rates, the shipment and its state machine, tracking numbers, labels, CSV import, public tracking, basic reports. What is needed from the product owner is listed in [ROADMAP.md](ROADMAP.md).
