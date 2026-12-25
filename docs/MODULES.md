# Modules and workflows

Each module lists its responsibility, the phase that delivers it, and what it depends on.

| Module | Responsibility | Phase | Depends on |
|---|---|---|---|
| Core | Audit log, money, settings, UI support | 1 | – |
| Tenancy | Tenant context, scoping, hosts, files, queues | 1 | Core |
| Identity | Users, roles, permissions, sign-in, invitations | 1 | Tenancy |
| Billing | Plans, limits, subscriptions; add-ons, credits, invoices | 1, 9 | Tenancy |
| Platform | Super admin panel, tenant lifecycle, support access, announcements | 1, 9 | Billing, Identity |
| Onboarding | Sign-up, provisioning, first-run setup | 1, 9 | Platform |
| Branches | Offices, hubs, franchises, staff scope, coverage | 2, 8 | Identity |
| Merchants | Business accounts, stores, warehouses, address book | 2, 3 | Branches |
| Shipments | Booking, pieces, labels, imports, status workflow | 2 | Branches, Merchants |
| Tracking | Events, timeline, public tracking | 2 | Shipments |
| Reports | Queries, exports, queued generation | 2 → 8 | all |
| Website | Tenant site, CMS, domains, quote, public booking, customer accounts | 3 | Shipments, Pricing |
| Portal | Merchant portal: team, address book, bulk booking, requests | 3 | Merchants, Shipments, Reports |
| Riders | Riders, vehicles, shifts, assignments | 4 | Branches |
| Dispatch | Pickups, delivery runs, attempts, routes | 4, 8 | Riders, Shipments |
| Manifests | Bags, manifests, trips, reconciliation | 4 | Shipments, Branches |
| Returns | RTO, reverse pickup, partial return | 4 | Dispatch |
| Pricing | Basic weight-slab rates and charge breakdown (2); zones, rate cards (5) | 2, 5 | Shipments |
| COD | Collection, handover, settlement, payout | 5 | Riders, Accounting |
| Accounting | Ledger, invoices, payments, wallets | 5 | Merchants |
| Rider app | Flutter client and its sync API | 6 | Riders, COD |
| Notifications | Templates, channels, delivery log | 1 (platform email), 7 | all |
| Integrations | Public API, webhooks, shops, carriers | 7, 8 | Shipments |
| International | Customs, HS codes, incoterms, FX | 8 | Pricing |
| Support | Tickets, complaints, claims | 8 | Shipments |

## Workflows

### Company sign-up to working tenant

```mermaid
stateDiagram-v2
  [*] --> pending: sign-up form
  pending --> active: approve (or auto-approve)
  pending --> rejected: reject with reason
  active --> suspended: suspend with reason
  suspended --> active: reactivate
  active --> terminated: terminate
  suspended --> terminated: terminate
  rejected --> [*]
  terminated --> [*]
```

1. Sign-up creates the tenant, its subdomain, its default roles and the owner account without a password.
2. Approval starts the subscription (trial or paid) and emails the owner a single-use link to set a password. The link proves the email address.
3. The owner completes setup: company profile, branding, regional settings, team.
4. Termination blocks access and keeps data until the retention period ends. Purging is a separate, audited operation (Phase 9).

### Subscription

```mermaid
stateDiagram-v2
  [*] --> trialing
  [*] --> active
  trialing --> active: activate
  trialing --> grace: trial ends
  active --> grace: period ends unpaid
  grace --> active: renew
  grace --> expired: grace ends
  expired --> active: renew
  active --> cancelled: cancel at period end
  trialing --> cancelled: cancel
  cancelled --> active: renew
```

Grace keeps full access and shows a notice. Expired and cancelled subscriptions lock the staff panel to the subscription page. Data is never deleted by expiry.

### Shipment status (Phase 2, configurable per tenant)

| From | Allowed next |
|---|---|
| Booking created | Pickup requested, Received at origin, On hold, Cancelled |
| Pickup requested | Pickup assigned, Received at origin, Cancelled |
| Pickup assigned | Picked up, Pickup requested, Cancelled |
| Picked up | Received at origin, Lost, Damaged |
| Received at origin | Sorting, Out for delivery (same branch), On hold, Return initiated |
| Sorting | Bagged, Dispatched from origin, On hold, Damaged, Lost |
| Bagged | Dispatched from origin, Sorting |
| Dispatched from origin | In transit, Received at destination hub, Received at destination branch, Lost |
| In transit | Received at destination hub, Received at destination branch, Lost, Damaged |
| Received at destination hub | Sorting, In transit, Received at destination branch, On hold, Damaged |
| Received at destination branch | Out for delivery, On hold, Return initiated, Damaged, Lost |
| Out for delivery | Delivered, Delivery attempted, Delivery failed, Lost, Damaged |
| Delivery attempted | Out for delivery, On hold, Delivery failed, Received at destination branch |
| Delivery failed | Out for delivery, On hold, Return initiated |
| On hold | the status before the hold, Return initiated, Cancelled |
| Return initiated | Returning to sender, On hold |
| Returning to sender | Returned to sender, Lost, Damaged |
| Damaged | Return initiated, Returned to sender, Delivered |
| Delivered, Returned to sender, Cancelled, Lost | terminal; correction only by an authorised, audited reversal |

The transition runs under a row lock: check the operation id → check rule → check permission and branch → check required remarks or recipient → write event → update shipment. Notifications join in Phase 7 and live updates in Phase 4, both after commit.

Every status belongs to a fixed category (at a facility, in transit, delivered and so on). Companies change labels, add statuses and edit the allowed steps; reports and counters use the category, so they keep working.

### Booking and import (Phase 2)

The panel form, the branch counter and the CSV or Excel import build the same input and call `ShipmentBooker`. The counter also records arrival at the origin branch. An import has two steps: rows are read and checked in the queue, then the user confirms and the valid rows are booked in chunks. Each row remembers its shipment, so a retried chunk skips what is already booked.

### Which branches a person sees (Phase 2)

`all_branches.view` opens every branch. Without it a person sees the branches they are assigned to, plus those below them when assigned to a region. No assignment means no shipments. A shipment is visible to its origin, destination and current branch.

### Website and portal (Phase 3)

One host serves four areas. `/` is the courier's public website, `/account` its customers, `/merchant` its merchants, `/app` its staff. The last three share the `web` guard and one session, and each checks the account type on every request.

- **Pages.** Every page is a row with a `kind`. Kinds such as `rates` or `branches` put a working tool on the page; the words around it belong to the tenant. Sections come from `SectionCatalogue`, which defines the fields of each type; the builder, the validation and the templates all read it.
- **Languages.** The default language has plain addresses, others start with their code: `/ur/services`. A page without a translation shows the default language and says so to search engines. Interface words come from `lang/`, content from the tenant.
- **Safe HTML.** Rich text and custom HTML pass through one allow-list when saved and again when shown. The content security policy blocks inline scripts as a second barrier.
- **Links.** Sections store a page reference or an address. Only `https`, `http`, `mailto`, `tel` and local paths are accepted.

```mermaid
stateDiagram-v2
  [*] --> claimed: add domain
  claimed --> verified: TXT record found
  claimed --> [*]: remove
  verified --> primary: make main address
  primary --> verified: another becomes main
  verified --> claimed: another tenant proves control, and our record is gone
```

### Who may book (Phase 3)

`ShipmentBooker` receives a `Booker`: staff, a merchant's user, a customer or a visitor. The booker decides which branches, merchants and prices are allowed; the rest of the path is the same for all. For everyone but staff the origin branch is found, not chosen: the merchant's home branch, else the branch that collects in the sender's city, else the branch named in the website settings. Without one, booking is refused with the company's phone number.

### Merchant account (Phase 3)

Registration creates a pending merchant and sends an email link; choosing a password confirms the address. A pending merchant can complete the profile and upload documents. Booking opens when staff approve. Only decided merchants count toward the plan, so sign-ups by strangers cannot use up its places.

### Merchant requests (Phase 3)

A merchant cannot change a status. It asks, and staff accept or decline. Accepting a pickup moves the booked shipments to "Pickup requested"; accepting a cancellation or return makes the same status change a member of staff would make, under the same rules.

### Hub and linehaul (Phase 4)

Scan into bag → seal bag → add bags and loose parcels to manifest → assign trip, vehicle, driver → dispatch → scan at destination → reconcile. Reconciliation gives every item one result: received, **missing**, **extra** or **damaged**. A manifest cannot close with unresolved items.

### Cash on delivery (Phase 5)

| Step | Custody after | Journal entry |
|---|---|---|
| Rider collects | Rider | Dr Rider cash · Cr COD payable to merchant |
| Rider hands over | Branch, unverified | Dr Handover clearing · Cr Rider cash |
| Branch verifies | Branch | Dr Branch cash (± shortage/excess) · Cr Handover clearing |
| Branch remits | In transit | Dr Cash in transit · Cr Branch cash |
| Head office receives | Head office or bank | Dr Bank · Cr Cash in transit |
| Settlement approved | – | Dr COD payable · Cr Shipping charges receivable · Cr Merchant payable |
| Payout | – | Dr Merchant payable · Cr Bank |

One COD collection per shipment is enforced by a unique key, not only by code. A shipment can appear in one non-void settlement. The person who prepares a settlement cannot approve it.

### Pricing (Phase 5)

Chargeable weight = max(actual, volumetric), rounded up to the configured step → select the rate card (merchant contract → promotion → tenant default) valid on the date → match the most specific rule (city → zone → country) → base charge by slab → extra pieces → surcharges in order → minimum charge → discount → insurance → tax → rounding. The full breakdown and rate card version are stored with the shipment and never recalculated.

### Offline sync (Phase 6)

The app stores each action with a UUID, device time and proof files, and uploads them in order. The server records each UUID once. A repeated UUID returns the original result. A conflicting action (for example, delivering a shipment already returned) is rejected into a review list, never silently dropped.
