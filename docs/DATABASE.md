# Database design

MySQL 8, InnoDB, `utf8mb4_0900_ai_ci`. Tables marked **P1** exist now as migrations. The others are the agreed design and are migrated by the phase that uses them.

## Conventions

- `id` bigint primary key. `ulid` char(26) unique on anything that appears in a URL or API.
- Tenant tables have `tenant_id` and `UNIQUE (tenant_id, id)`, so children reference `(tenant_id, parent_id)`. Below, **T** marks a tenant table.
- Tenant indexes start with `tenant_id`. Business codes are unique per tenant.
- Money `DECIMAL(19,4)` with `currency CHAR(3)`. Rates `DECIMAL(20,10)`. Weight `DECIMAL(10,3)` kg. Size `DECIMAL(10,2)` cm.
- Times are UTC. Display uses the tenant's time zone.
- Append-only tables have `created_at` and no `updated_at`.
- Foreign keys use `RESTRICT` for business and financial data, `CASCADE` only for pure join rows.

## Core relationships

```mermaid
erDiagram
  tenants ||--o{ tenant_domains : "is reached by"
  tenants ||--o{ subscriptions : has
  plans ||--o{ subscriptions : "sold as"
  plans ||--o{ plan_prices : "priced by"
  plans ||--o{ plan_features : limits
  tenants ||--o{ users : employs
  users }o--o{ roles : holds
  roles }o--o{ permissions : grants
  tenants ||--o{ branches : operates
  branches ||--o{ shipments : "origin / destination"
  merchants ||--o{ shipments : books
  shipments ||--|{ shipment_pieces : contains
  shipments ||--|{ shipment_events : "history of"
  shipments ||--o{ delivery_attempts : "attempted in"
  delivery_attempts ||--o| proofs_of_delivery : "proven by"
  bags ||--o{ bag_items : holds
  manifests ||--o{ manifest_items : lists
  trips ||--o{ manifests : carries
  shipments ||--o| cod_collections : "cash for"
  cod_collections ||--o| settlement_items : "settled in"
  settlements ||--|{ settlement_items : groups
  settlements ||--o{ payouts : "paid by"
  journal_entries ||--|{ journal_lines : "balanced by"
  ledger_accounts ||--o{ journal_lines : "posted to"
```

## Platform and billing

| Table | Phase | Main columns | Keys and rules |
|---|---|---|---|
| tenants | **P1** | ulid, name, slug, status, email, phone, address, city, country, currency, timezone, locale, brand_color, accent_color, logo_file_id, onboarding, approved_at, suspended_at, terminated_at | unique slug |
| tenant_domains | **P1** | tenant_id, host, type (subdomain, custom), is_primary, verified_at; P3: token, points_here, checked_at, verified_host (generated) | unique (tenant, host); unique verified_host, so many may claim a domain and one can hold it |
| platform_admins | **P1** | name, email, password, is_active, last_login_at | unique email |
| platform_settings | **P1** | key, value (JSON) | unique key |
| plans | **P1** | ulid, name, slug, description, trial_days, grace_days, is_public, is_active, sort_order | unique slug |
| plan_prices | **P1** | plan_id, currency, billing_interval, amount | unique (plan, currency, interval) |
| plan_features | **P1** | plan_id, feature_key, value (null = unlimited) | unique (plan, feature) |
| subscriptions **T** | **P1** | plan_id, status, billing_interval, currency, amount, trial_ends_at, current_period_start/end, grace_ends_at, cancel_at_period_end, ended_at | one row per tenant; history in subscription_events |
| subscription_events **T** | **P1** | subscription_id, event, from/to status, plan, amount, reference, note, actor | append-only |
| tenant_feature_overrides **T** | **P1** | feature_key, value, reason, expires_at | unique (tenant, feature) |
| announcements, announcement_dismissals | **P1** | title, body, level, starts_at, ends_at, published_at | dismissal unique (announcement, user) |
| support_access_grants **T** | **P1** | platform_admin_id, reason, access_level, status, requested_minutes, decided_by, expires_at, entry_token_hash | entry token single use, one minute |
| stored_files **T** | **P1** | ulid, kind, path, mime_type, size | storage usage is the sum of size |
| audit_logs | **P1** | tenant_id (null = platform), actor type/id/name, action, subject, old/new values, ip, support_grant_id | append-only; index (tenant, created_at) |
| billing_profiles **T** | P9 | name, email, address, country, tax_number, tax_exempt, auto_pay, gateway customer and card (last four digits) | one per tenant |
| addons, addon_prices | P9 | ulid, name, kind (feature, carrier, credits, metered, service), feature_key, feature_value, carrier, credits, validity_days; price_type (one_time, monthly, annual, usage), currency, amount | unique (addon, currency, type); unlimited add-ons |
| addon_costs | P9 | addon_id, provider, basis (use, month, sale), currency, amount, effective_from | drives margins |
| plan_addons | P9 | plan_id, addon_id, quantity | bundles, read at each check |
| tenant_addons **T** | P9 | addon_id, source (purchased, complimentary), status, quantity, price snapshot, usage price, starts_at, current_period_end, auto_renew, ended_at | |
| coupons, coupon_items | P9 | code (null = applies by itself), percent or amount, currency, duration, limits, validity; plans and add-ons it is for | unique code |
| tenant_coupons **T**, coupon_redemptions **T** | P9 | invoices left; invoice, amount | unique (tenant, coupon); unique (coupon, invoice) |
| usage_records **T** | P9 | metric, source, quantity, unit price, addon, invoice line | unique (tenant, metric, source): counted once |
| shipment_credits **T** | P9 | tenant_addon_id, granted, remaining, expires_at | remaining is unsigned |
| shipment_credit_entries **T** | P9 | credit lot, type (purchase, use, expire, adjust), quantity, balance_after, shipment_id | append-only; unique (shipment) for use |
| platform_invoices **T**, platform_invoice_lines **T** | P9 | number, status, currency, totals, buyer and seller as they were; line kind, effect, period, discount, tax | unique number; unique effect_key while not void |
| platform_payments **T**, platform_refunds **T**, platform_refund_lines **T** | P9 | invoice, method, reference, amount | append-only; unique (method, reference) |
| payment_attempts **T** | P9 | invoice, number, state (asking, paid, failed, unsure), reference, message | unique (invoice, number) |
| tenant_credit_entries **T** | P9 | amount, balance_after, reason, invoice | append-only |
| payment_gateways, gateway_events | P9 | encrypted credentials, checked_at; event id | unique (gateway, event) |
| platform_costs | P9 | kind (provider, typed), category, addon_id, tenant_id, amount, incurred_on, reverses_id | unique source_key |
| tenant_usage_days **T** | P9 | day, shipments, API requests, staff, riders, branches, merchants, storage, people active | unique (tenant, day) |
| platform_tickets **T**, platform_ticket_messages **T** | P9 | number, subject, topic, priority, state, admin; internal notes | |
| retention_rules **T** | P9 | subject, days | unique (tenant, subject) |
| backups | P9 | state, disk, path, size, checksum, is_encrypted, contents (totals), files, problem, checked_at, check_result | the copy itself carries the same, so a restore does not need this table |
| system_issues, route_hours | P9 | error or slow query with fingerprint, count, first and last time; requests, time and spread per route and hour | unique fingerprint; unique (route, hour) |

## Identity

| Table | Phase | Main columns | Keys and rules |
|---|---|---|---|
| users **T** | **P1** | ulid, type (staff, support, merchant, customer), name, email, phone, job_title, password, is_active, platform_admin_id, last_login_at; P9: two_factor_secret (encrypted), two_factor_at, recovery code hashes, last code used | unique (tenant, type, email) |
| account_tokens | **P1** | tenant_id (null = platform admin), account type/id, purpose (invite, password_reset), token_hash, expires_at, used_at | unique hash; single use; tenant checked on every lookup |
| permissions | **P1** | key, module, label, description | synced from code |
| roles **T** | **P1** | ulid, key, name, description, audience, is_system | unique (tenant, name), (tenant, key) |
| role_permissions **T** | **P1** | role_id, permission_id | composite keys |
| role_user **T** | **P1** | role_id, user_id | composite keys to both sides |
| api_keys **T** | P7 | merchant_id, user_id (service account), name, prefix, key_hash, scopes, last_used_at, expires_at, revoked_at | unique key_hash |
| api_request_logs **T** | P7 | api_key_id, method, route, status, duration, request_id | no bodies; deleted after 30 days, in steps |
| idempotency_keys **T** | P7 | key, request_hash, status, response, expires_at | unique (tenant, api key, key); deleted after 24 hours |
| rider_devices **T** | P6 | user_id, installation, name, platform, app version, token_hash, push_token, last_seen_at, signed_out_at | unique token hash; one row per installation and rider; staff can sign it out |

## Network, customers and vehicles

| Table | Phase | Main columns | Keys and rules |
|---|---|---|---|
| countries | – | not a table: ISO codes and names come from ICU, which PHP ships | state, city and postcode are text, because no complete city list is free to redistribute |
| branches **T** | P2 | code, name, type, parent_id, manager_id, address, lat/lng, operating_hours, is_active | unique (tenant, code) |
| branch_user **T** | P2 | branch_id, user_id, scope (branch, region) | staff data scope; "region" adds every branch below this one |
| branch_coverage **T** | P2 | branch_id, country, city, postal prefix, pickup, delivery | suggests the destination branch |
| partners **T** | P8 | ulid, code, name, kind (franchise, delivery partner), contact, currency, status, owner user | unique (tenant, code). A branch points to its franchise, a carrier account to its partner |
| partner_agreements **T** | P8 | partner, number, starts_on, ends_on, file, ended_at | no two in force on the same day |
| commission_rules **T** | P8 | agreement, event (booking, delivery, revenue), service or all, type (fixed, percent), value | unique (agreement, event, service) |
| commission_entries **T** | P8 | partner, rule, shipment, event, base amount, amount, currency, statement, is_reversed | one live entry per partner, shipment and event, kept by a generated column |
| partner_statements **T** | P8 | number, partner, currency, period, commissions, charges, cash held for us, net, state, preparer, approver, how paid, operation_id | an entry is in one statement |
| merchants **T** | P2 | code, business name, contact, tax no., address, status, billing_type, home branch; P5 adds credit limit, settlement cycle and encrypted bank details | unique (tenant, code) |
| users.merchant_id | P3 | on users | an account of type `merchant` belongs to exactly one merchant; checked by MySQL |
| merchant_documents **T** | P3 | type, file, status, note, reviewed_by, reviewed_at | verification |
| (customers) | P3 | a customer is a row in users with type `customer`; `shipments.customer_id` points to it | no second table to keep in step |
| addresses **T** | P3 | merchant_id or user_id, kind (store, warehouse, pickup, recipient), label, contact, address, is_default, is_active | stores and warehouses are the places shipments start from: `shipments.address_id` |
| vehicles **T** | P4 | registration, type, capacity kg and pieces, branch_id, is_active | unique (tenant, registration) |
| riders **T** | P4 | user_id, employee_code, branch_id, vehicle_id, licence no. and expiry, on_break, last position | unique (tenant, user), (tenant, employee_code); counts toward the plan |
| rider_shifts **T** | P4 | rider_id, starts_at, ends_at, checked_in_at, checked_out_at | attendance is worked out from planned and real times |
| rider_breaks **T** | P6 | rider_shift_id, started_at, ended_at | no position is kept in a break |
| delivery_zones, rider_zone **T** | P4 | name, branch_id, postcodes, cities, polygon; which riders serve it | |
| delivery_settings **T** | P4 | required proof, maximum attempts, stops per rider | one row per tenant |
| rider_locations **T** | P6 | rider_id, rider_shift_id, lat/lng, accuracy, recorded_at | unique (rider, recorded_at); only within a shift; deleted after 30 days, in steps |
| rider_uploads **T** | P6 | rider_id, uuid, kind (signature, photo), file | unique (tenant, uuid); deleted when never used |
| rider_actions **T** | P6 | uuid, rider, device, kind, run, stop, payload, happened_at, received_at, status (done, refused, settled), message, who settled it and how | unique (tenant, uuid): each action once |

## Shipments and operations

Phase 9 adds `erased_at` to shipments and tickets: names, numbers and addresses were replaced, amounts and dates were not.

| Table | Phase | Main columns | Keys and rules |
|---|---|---|---|
| service_types **T** | P2 | code, name, scope, transit hours, volumetric divisor | unique (tenant, code) |
| parcel_categories **T** | P2 | name, is_active | unique (tenant, name) |
| shipping_settings **T** | P2 | number patterns, weight step, fuel, insurance, COD fee, tax; P3: online_branch_id | one row per tenant |
| basic_rates **T** | P2 | service, domestic or international, weight up to, amount, per extra kg, currency | replaced by rate cards in P5 |
| usage_counters **T** | P2 | feature, period, used | one atomic update enforces the monthly limit |
| saved_filters **T** | P2 | user, page, name, query | unique (user, page, name) |
| report_exports **T** | P2 | report, format, filters, status, file, expires_at | |
| tracking_sequences **T** | P2 | scope, next_value | atomic increment; never reset, so a number is never reused |
| shipments **T** | P2 | ulid, tracking_no, awb_no, source, merchant, store, sender/receiver snapshot, origin/destination branch, current branch, service, status, payment method, pieces, weights, declared value, cod_amount, charges, currency, order_ref, scheduled pickup, expected delivery, rider | unique (tenant, tracking_no), (tenant, awb_no); index (tenant, status, created_at) |
| shipment_pieces **T** | P2 | shipment_id, piece_no, barcode, weight, l/w/h, contents | unique (tenant, barcode) |
| shipment_charges **T** | P2/P5 | shipment_id, kind, description, amount, rate_card_version_id | permanent breakdown |
| shipment_statuses, shipment_status_rules **T** | P2 | code, label, public label, category, permission, customer visible, remarks required; from, to, same-branch only | unique (tenant, code), (tenant, from, to) |
| shipment_events **T** | P2 | shipment_id, from/to status, branch, user, rider, lat/lng, remarks, is_public, notification_status, occurred_at, operation_id | append-only; unique (tenant, operation_id) |
| shipment_attachments **T** | P2 | shipment_id, event_id, kind, path, size | counts toward storage |
| imports, import_rows **T** | P2 | type, file, status, counts; row no., payload, errors, result id | unique (import, row) makes retry safe |
| (shipments, P4) | P4 | parent_id and relation (part, reverse, exchange), is_priority, delivery_date, delivery_window, receiver position | on shipments |
| shipment_requests, shipment_request_items **T** | P3 | kind (pickup, cancellation, return), merchant, address, date, window, parcels, reason, status, reply, decided_by; shipment_id | one open cancellation or return per shipment; a pickup gets its rider through run_stops |
| runs **T** | P4 | number, rider, vehicle, branch, date, status, started/finished | one open run per rider and day |
| run_stops **T** | P4 | run_id, kind (delivery, pickup, return), shipment_id, shipment_request_id, sequence, status | one open stop per shipment, by a unique generated column |
| delivery_attempts **T** | P4 | shipment, stop, rider, outcome, reason, note, new date, lat/lng, operation_id | unique (tenant, operation_id) |
| proofs_of_delivery **T** | P4 | attempt_id, recipient, relation, signature, photo, code_verified_at, lat/lng, amount_collected, pieces, voided_at | unique (attempt) |
| delivery_codes **T** | P4 | shipment_id, code_hash, expires_at, tries, sent_to | |
| bags, bag_items, bag_events **T** | P4 | number, seal_no, kind, origin, destination, status; piece, added/removed; what happened, by whom, why | one open bag per piece, by a unique generated column |
| manifests, manifest_items **T** | P4 | number, kind (forward, return), trip, from/to, status; piece, bag, result (pending, received, missing, extra, damaged), settlement, note, person | one open line per piece |
| trips, trip_stops **T** | P4 | number, vehicle, driver, status; branch, order, planned and real times | |
| custody_events **T** | P4 | shipment_id, piece_id, from/to holder (type, id, name), cause, user, lat/lng, note | append-only; the present holder is also on shipment_pieces |
| returns, return_items **T** | P4 | number, shipment, kind, reason, status, authorised_by, charge, reverse and exchange shipment, handover, merchant answer; piece | one open return per shipment |
| (routes) | P8 | optimised order, distance and arrival times are added to runs and run_stops | |

## Pricing

| Table | Phase | Main columns | Keys and rules |
|---|---|---|---|
| exchange_rates **T** | P5 | base_currency, currency, rate, effective_on | a new rate is a new row |
| price_zones, price_zone_places **T** | P5 | name; country, city, postcode prefix | unique (tenant, name) |
| rate_cards **T** | P5 | name, merchant (empty: the company's own list), currency | one in use per owner and currency |
| rate_card_versions **T** | P5 | version, status (draft, published), effective_from/to, weight step, who published it | unique (list, version); one draft per list; a published version is immutable |
| rate_rules, rate_slabs **T** | P5 | service, scope, from and to (country, city or area), free km, per km, extra piece, minimum; weight up to, amount, step, per step | the most exact rule wins |
| rate_surcharges **T** | P5 | kind (fuel, remote, COD, insurance, return, other), basis, value, minimum, maximum, area, service, taxable | |
| tax_rates **T** | P5 | percent, applies to, country, valid from/to | |
| promotions **T** | P5 | code, kind, value, maximum, minimum order, service, merchant, dates, limit, used | unique (tenant, code) |
| shipments (added) | P5 | rate_card_version, promotion, exchange_rate, is_reserved | the price lines stay in shipment_charges |

## COD and accounting

Columns named `live_…` are computed by MySQL and empty once a row is reversed or void. A unique key on them allows one valid row and any number of undone ones.

| Table | Phase | Main columns | Keys and rules |
|---|---|---|---|
| finance_settings **T** | P5 | settle after (counted or received), days to pay, tax number, closed through | one row per company |
| ledger_accounts **T** | P5 | code, name, type, purpose, party (branch, rider, merchant, supplier, bank) | unique (tenant, code) and (tenant, purpose) |
| ledger_heads **T** | P5 | last number, last hash | the lock that keeps postings of a company in order |
| journal_entries **T** | P5 | number, date, description, source type and id, purpose, reversal_of, previous hash, hash | unique (tenant, source type, source id, purpose): posts once; no updates or deletes |
| journal_lines **T** | P5 | account, party, branch, service, currency, debit, credit, both in the base currency | |
| ledger_balances **T** | P5 | account, party, currency, amount, base amount | unique per account, party and currency; recomputed by the check |
| bank_accounts, merchant_bank_accounts **T** | P5 | bank, account number (encrypted), currency; merchant, status, who checked it | |
| cash_collections **T** | P5 | shipment, kind (delivery, sender, return), merchant, rider, branch, COD and charge amounts, state, handover, remittance | one valid per shipment and kind |
| cash_transfers **T** | P5 | number, kind (handover, remittance), from, to, amount, counted, reference | unique (tenant, operation) |
| cash_differences **T** | P5 | transfer, rider, branch, amount, decision, note, who decided | |
| merchant_charges **T** | P5 | merchant, shipment, kind, net, tax, invoice | one valid per shipment and kind; on one invoice |
| invoices, invoice_items **T** | P5 | kind (invoice, credit note, debit note), number, related invoice, dates, totals, settled | unique (tenant, number); one per merchant, currency and period |
| payments, payment_allocations **T** | P5 | number, method, amount, allocated, reference; invoice, payment or credit note | unique valid reference per method |
| settlements, settlement_items **T** | P5 | number, batch, gross, deductions, net, paid, status, prepared by, approved by; collection, charge, invoice or adjustment | a collection and a charge in one valid settlement |
| payouts **T** | P5 | kind (settlement, sender, rider, refund), payee, amount, status, account, reference | unique valid reference; one per sender's collection |
| rider_earnings **T** | P5 | rider, shipment, kind, amount, payout | one valid per shipment and kind |
| suppliers, expenses **T** | P5 | name; account, branch, supplier, net, tax, paid from, receipt | corrected by a reversal |

The prepaid wallet has no table of its own: it is the ledger balance "Merchant credit".

## Website, communication, integrations, support

| Table | Phase | Main columns | Keys and rules |
|---|---|---|---|
| website_settings **T** | P3 | default locale, locales, contact, social, texts per locale, switches, favicon | one row per tenant |
| website_pages, website_sections **T** | P3 | locale, slug, kind, title, SEO, status, is_starter, version; type, content (JSON checked against the section catalogue), position, is_visible | unique (tenant, locale, slug) and (tenant, locale, kind) |
| website_menus, website_banners, testimonials, faqs, contact_messages **T** | P3 | menu tree per place and locale; content, order and dates; messages from the contact form | |
| happenings **T** | P7 | ulid, kind, merchant, subject, data, spread_at | written with the change itself; the log of what messages, webhooks and shops are told |
| messages **T** | P7 | event, audience, channel, user or recipient, locale, subject, body, link, state, attempts, provider id, error, next try, read_at | unique per happening, channel and recipient; also the messages in the panel; the text of a delivery code is not kept; deleted after 90 days |
| message_channels, message_rules, message_texts **T** | P7 | provider and credentials (encrypted), checked_at; event, audience, channel, on or off; own text per event, audience, channel and locale | unique per tenant and those columns |
| message_preferences, message_optouts **T** | P7 | what a person switched off; addresses of receivers that want nothing more | |
| push_subscriptions **T** | P7 | user, endpoint, keys | unique endpoint; deleted when the browser no longer answers |
| webhook_endpoints, webhook_deliveries **T** | P7 | merchant, url, secret (encrypted), events, is_active, failing_since; content, state, attempts, last answer, next try | unique (endpoint, happening); deliveries are deleted after 30 days |
| integrations, integration_orders, integration_logs **T** | P7 | merchant, provider, address, credentials (encrypted), settings; order number of the shop, content, state, reason, shipment, what the shop was told; calls without content | unique (integration, external order id), and one shipment per order |
| carrier_accounts **T** | P7 | carrier, credentials (encrypted), checked_at | |
| carrier_shipments **T** | P8 | shipment, account, key, number, service, agreed price, state, label file, last asked, error | one open handover per shipment |
| carrier_events **T** | P8 | handover, their code and text, place, time, our status | unique (handover, fingerprint) |
| carrier_invoices, carrier_invoice_lines **T** | P8 | account, number, date, file; number, charged, agreed, result, decision | unique (account, number); a handover is accepted for payment once |
| customs_declarations, customs_items **T** | P8 | shipment, Incoterm, reason, invoice number, currency (duties are estimated when shown, never stored); description, HS code, origin, quantity, weight, value | one declaration per shipment |
| duty_rates **T** | P8 | country, HS prefix, duty, tax, allowance | unique (country, prefix) |
| restricted_commodities **T** | P8 | country, HS prefix or keyword, action | |
| tickets, ticket_messages, ticket_events **T** | P8 | number, opener, shipment, subject, priority, state, assignee, due times, paused minutes; author, body, is_internal, files; what changed | |
| ticket_policies **T** | P8 | priority, hours to answer and to solve, escalation steps | unique (tenant, priority) |
| claims **T** | P8 | number, ticket, shipment, kind, claimed, approved, state, decided by, paid by | one open claim per shipment and kind |
| sla_policies, shipment_slas **T** | P8 | kind, service, merchant, from and to country, start, hours, what does not count; the promise of each shipment with due, held, end and breach time | unique (shipment, kind) |
| saved_reports, report_exports **T** | P2 → P8 | definition; status, file, expires_at | |

## Growth

- `shipments`, `shipment_events`, `rider_locations`, `api_request_logs` and `notification_logs` grow without bound. Lists on them use keyset pagination.
- MySQL cannot combine foreign keys with partitioning. Tables that need partitions (locations, API logs) have no foreign keys and hold no business truth. Old shipment events move to an archive table by retention policy.
- Dashboard totals are read from `shipments` through covering indexes and cached for a minute. This keeps them equal to the reports by construction. Daily summary tables are added when these queries become slow on real volumes; measured times are in [PROGRESS.md](PROGRESS.md).
