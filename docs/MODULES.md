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

### Custody (Phase 4)

A status says how far a shipment is. Custody says who has each piece now: the **sender**, a **person** (rider or staff), a **branch**, a **manifest** on the road, the **receiver**, or nobody because it is **lost**. "Transit" is used when a company moves parcels without manifests.

- Every change adds a row to `custody_events` with the holder before and after, the person, the time and, when known, the position. Rows are never changed.
- Scans move custody piece by piece. The status of the shipment follows its last piece: it leaves when no piece is left at the branch, and arrives when every piece that is not lost has arrived.
- A status changed by hand moves custody too, so the history has no gaps whichever way staff work.
- While a parcel is on a run, in a bag or on a manifest, its status cannot be changed by hand. The message names the run, bag or manifest.

Actions such as "dispatch this manifest" check their own permission once. The status steps they cause still follow the company's workflow. When a step is missing in between (for example "Sorting" before "Bagged"), it is recorded as well.

### Riders and runs (Phase 4)

A rider is an account of type `rider` with its own area at `/rider`: a light set of pages for a phone browser, until the app of Phase 6. Riders have no staff rights. What they may do comes from the work assigned to them.

```mermaid
stateDiagram-v2
  [*] --> assigned: dispatcher assigns
  assigned --> loaded: every piece scanned
  assigned --> dropped: taken off the run
  loaded --> done: delivered or collected
  loaded --> failed: reason recorded
  loaded --> dropped: brought back without a visit
  assigned --> done: pickup collected
  assigned --> failed: pickup not possible
```

A **run** is one rider's work for one day. Starting it moves the loaded parcels to "Out for delivery". It closes when every stop has a result and the rider holds nothing from it any more.

| Result at the door | Shipment status | Then |
|---|---|---|
| Delivered | Delivered | custody to the receiver, proof stored |
| Part delivered | Delivered, for the pieces taken | the rest becomes its own shipment `…-R1`, which returns |
| Nobody there, closed, wrong address, other day wanted | Delivery attempted; after the company's maximum, Delivery failed | back to the branch, new try or return |
| Refused | Delivery failed | back to the branch, decision by staff |
| Damaged | Damaged | back to the branch, decision by staff |

**Proof of delivery** holds the name, relation, signature, photo, code check, position, note, time, rider and the amount collected. The company decides which of signature, photo, code and position are required. The code has six digits, is stored as a keyed hash, allows five tries and lasts a day. It goes to the receiver by email; without an email address, staff create it and read it out by phone. SMS follows in Phase 7. Amounts are recorded here; the cash ledger is Phase 5.

**Automatic assignment** proposes, a person confirms. Priority parcels come first, then early delivery windows, then the oldest. A rider qualifies when active, allowed to deliver, on duty or planned for that day, at the same branch, in the right zone, and with room for the weight and number of pieces. Among those the one with the fewest stops wins. A parcel without a rider shows the reason.

### Hub and linehaul (Phase 4)

Scan into bag → seal → add bags and loose parcels to a manifest → give it a trip with vehicle and driver → dispatch → scan at the destination → reconcile.

A manifest lists pieces; a bag puts all its pieces on the list, and scanning an intact bag receives them together. With a broken seal every piece is scanned. Each line ends with one result:

| Result | How it is settled |
|---|---|
| Received | nothing to do |
| Missing | found (scanned later), never sent (back to the sending branch), or lost |
| Extra | kept here and sent on from here |
| Damaged | continues its journey, or is stopped with the status "Damaged" |

A manifest closes when no line is open. Return parcels travel on return manifests, never mixed with forward ones. A trip has two or more stops; leaving a stop dispatches the manifests that start there.

### Returns (Phase 4)

| Kind | What happens |
|---|---|
| Return to origin | an undelivered parcel goes back to the sender, for a reason: refused, wrong address, nobody there, damaged, asked for |
| Partial | some pieces were delivered, or the merchant wants some back; the others become a shipment of their own |
| Reverse pickup | after delivery, a new linked shipment collects from the receiver and brings it to the sender |
| Exchange | a new parcel goes out and the old one is collected at the same door, on the same run |

Returns need authorisation, which can carry a charge. The parcel then travels on return manifests to its origin branch and is handed to the merchant at the counter or by a rider, with a name and signature. The merchant confirms in the portal or reports a problem. Return stock lists what waits at each branch.

### Live updates (Phase 4)

After commit, a change is announced on the private channel `tenants.{ulid}.operations` through Laravel Reverb. The message only says what kind of thing changed; the page then asks the server for data, so all permission checks apply. Without a WebSocket server the page asks every 20 seconds. The map shows where each rider last scanned or finished a stop. Continuous location comes with the app in Phase 6.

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
